// Command share-worker measures one share on one physical storage location.
// GPL-3.0
package main

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"io"
	"math"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"strconv"
	"strings"
	"syscall"
	"time"
)

type result struct {
	Space     *int64 `json:"space"`
	Size      *int64 `json:"size"`
	Snapshots *int64 `json:"snapshots"`
	Method    string `json:"method"`
	Absent    bool   `json:"absent"`
	GUID      string `json:"guid,omitempty"`
	// Space counts a child filesystem that a walk of the share cannot reach.
	Hidden bool `json:"hidden,omitempty"`
}
type mount struct{ ID, FS, Source, Root, Device string }
type mounts map[string]mount

var invalid = errors.New("inconsistent mount or dataset metadata")

func validName(s string) bool {
	return len(s) > 0 && len(s) <= 255 && s != "." && s != ".." && !strings.ContainsAny(s, "/\x00\n\r\t")
}
func validate(root, share, mode string) error {
	name := strings.TrimPrefix(root, "/mnt/")
	if name == root || !validName(name) || !validName(share) || (mode != "both" && mode != "zfs") {
		return errors.New("invalid storage location, share or mode")
	}
	switch name {
	case "user", "user0", "rootshare", "disks", "remotes", "addons":
		return errors.New("not an array disk or pool")
	}
	return nil
}

var unescape = strings.NewReplacer(`\040`, " ", `\011`, "\t", `\012`, "\n", `\134`, `\`)

func mountTable(in io.Reader, root, dir string) (mounts, error) {
	table := mounts{}
	scan := bufio.NewScanner(in)
	scan.Buffer(make([]byte, 4096), 1<<20)
	for scan.Scan() {
		a, b, ok := strings.Cut(scan.Text(), " - ")
		f, g := strings.Fields(a), strings.Fields(b)
		if !ok || len(f) < 6 || len(g) < 3 {
			return nil, invalid
		}
		path := unescape.Replace(f[4])
		if path != root && path != dir && !strings.HasPrefix(path, dir+"/") {
			continue
		}
		if _, ok := table[path]; ok {
			return nil, invalid
		}
		table[path] = mount{f[0], g[0], unescape.Replace(g[1]), unescape.Replace(f[3]), f[2]}
	}
	if err := scan.Err(); err != nil {
		return nil, err
	}
	base, ok := table[root]
	if !ok {
		return nil, errors.New("storage location is not mounted")
	}
	switch base.FS {
	case "xfs", "btrfs", "ext4", "reiserfs", "zfs":
	default:
		return nil, errors.New("unsupported filesystem")
	}
	if base.Root != "/" && base.FS != "btrfs" {
		return nil, invalid
	}
	// Pool inventory validates nested mounts separately for each share.
	if dir == root {
		return table, nil
	}
	return table, checkChildren(table, root)
}
func checkChildren(table mounts, root string) error {
	base := table[root]
	for path, m := range table {
		if path == root {
			continue
		}
		if m.FS != "zfs" || base.FS != "zfs" || m.Root != "/" || m.Source != base.Source+strings.TrimPrefix(path, root) {
			return errors.New("foreign or nonstandard nested mount")
		}
	}
	return nil
}
func readMounts(root, dir string) (mounts, error) {
	f, err := os.Open("/proc/self/mountinfo")
	if err != nil {
		return nil, err
	}
	defer f.Close()
	return mountTable(f, root, dir)
}
func add(a *int64, b int64) error {
	if b < 0 || *a > math.MaxInt64-b {
		return errors.New("usage overflow")
	}
	*a += b
	return nil
}

// Check every mounted child against the mount table. Volumes, unmounted and
// legacy children have no path here, but still count in their parent's used.
func zfsTotals(raw []byte, table mounts, dir string, withGUID ...bool) (result, error) {
	var guid string
	fields := 6
	if len(withGUID) > 0 && withGUID[0] {
		fields = 7
	}
	seen := map[string]bool{}
	source := table[dir].Source
	found, hidden := false, false
	var snapshots, used int64
	for _, line := range strings.Split(strings.TrimSuffix(string(raw), "\n"), "\n") {
		cols := strings.Split(line, "\t")
		if len(cols) != fields || seen[cols[0]] || (cols[1] != "filesystem" && cols[1] != "volume") {
			return result{}, invalid
		}
		name, path, mounted := cols[0], cols[5], cols[1] == "filesystem" && cols[4] == "yes"
		if name == source {
			if !mounted || path != dir {
				return result{}, invalid
			}
			found = true
		} else if !strings.HasPrefix(name, source+"/") {
			return result{}, invalid
		}
		if fields == 7 {
			id, err := strconv.ParseUint(cols[6], 10, 64)
			if err != nil || id == 0 {
				return result{}, invalid
			}
			if name == source {
				guid = cols[6]
			}
		}
		if mounted && (path == dir || strings.HasPrefix(path, dir+"/")) {
			if m, ok := table[path]; !ok || name != m.Source {
				return result{}, invalid
			}
		} else if cols[1] == "filesystem" {
			hidden = true
		}
		seen[name] = true
		u, e := strconv.ParseInt(cols[2], 10, 64)
		ss, e2 := strconv.ParseInt(cols[3], 10, 64)
		if e != nil || e2 != nil || u < 0 || ss > u || add(&snapshots, ss) != nil {
			return result{}, invalid
		}
		// Parent used already includes descendants, snapshots and reservations.
		if name == source {
			used = u
		}
	}
	if !found || snapshots > used {
		return result{}, invalid
	}
	// Every mount below the share must belong to a dataset that was listed.
	for path, m := range table {
		if strings.HasPrefix(path+"/", dir+"/") && !seen[m.Source] {
			return result{}, invalid
		}
	}
	return result{Space: &used, Snapshots: &snapshots, Method: "zfs", GUID: guid, Hidden: hidden}, nil
}

const maxZFSOutput = 8 << 20

// Embedding bytes.Buffer would expose ReadFrom and let io.Copy bypass Write.
type limitedBuffer struct{ buf bytes.Buffer }

func (b *limitedBuffer) Write(p []byte) (int, error) {
	if len(p) > maxZFSOutput-b.buf.Len() {
		return 0, invalid
	}
	return b.buf.Write(p)
}
func zfsUsage(table mounts, dir string) (result, error) {
	raw, err := zfsList(table[dir].Source)
	if err != nil {
		return result{}, err
	}
	return zfsTotals(raw, table, dir, true)
}
func zfsList(ds string) ([]byte, error) {
	if ds == "" || strings.HasPrefix(ds, "-") || strings.ContainsAny(ds, "\t\r\n@#") {
		return nil, invalid
	}
	var tool string
	for _, candidate := range []string{"/usr/sbin/zfs", "/sbin/zfs", "/usr/bin/zfs"} {
		if st, e := os.Stat(candidate); e == nil && st.Mode().IsRegular() {
			tool = candidate
			break
		}
	}
	if tool == "" {
		return nil, errors.New("ZFS tool unavailable")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, tool, "list", "-Hpr", "-t", "filesystem,volume", "-o", "name,type,used,usedbysnapshots,mounted,mountpoint,guid", ds)
	protectZFSChild(cmd)
	cmd.Env = []string{"LC_ALL=C", "PATH=/usr/sbin:/usr/bin:/sbin:/bin"}
	var b limitedBuffer
	cmd.Stdout = &b
	if err := cmd.Run(); err != nil {
		return nil, errors.New("ZFS accounting unavailable")
	}
	return b.buf.Bytes(), nil
}

// Bound the only map that grows with file count. Never silently double-count
// when the limit is reached: reject this location and retain its last figures.
const maxLinkedInodes = 1000000

var errLinkLimit = errors.New("hard-link tracking limit reached")

type inode struct{ dev, ino uint64 }
type counter struct {
	size, space int64
	seen        map[inode]bool
	limit       int
	progress    *walkProgress
}

func (c *counter) count(info os.FileInfo) error {
	st, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		return invalid
	}
	if c.progress != nil {
		// Report entries examined. Hard links still count once for byte totals.
		if info.IsDir() {
			c.progress.directories.Add(1)
		} else if info.Mode().IsRegular() {
			c.progress.files.Add(1)
		}
	}
	if !info.IsDir() && st.Nlink > 1 {
		key := inode{uint64(st.Dev), uint64(st.Ino)}
		if c.seen[key] {
			return nil
		}
		if len(c.seen) >= c.limit {
			return errLinkLimit
		}
		c.seen[key] = true
	}
	if info.Mode().IsRegular() || info.IsDir() || info.Mode()&os.ModeSymlink != 0 {
		if err := add(&c.size, info.Size()); err != nil {
			return err
		}
	}
	if st.Blocks < 0 || st.Blocks > math.MaxInt64/512 {
		return invalid
	}
	return add(&c.space, st.Blocks*512)
}

// Hold a directory descriptor across each operation. Never open data files,
// follow symlinks or rely on an untrusted entry's declared directory type.
func (c *counter) walk(f *os.File, info os.FileInfo, dir string, table mounts, depth int, expected mount) error {
	if m, ok := table[dir]; ok {
		expected = m
	}
	if err := checkMount(f, expected); err != nil {
		return err
	}
	if depth > 512 {
		return errors.New("directory nesting limit")
	}
	if err := c.count(info); err != nil {
		return err
	}
	for {
		names, err := f.Readdirnames(256)
		// Linux returns ENOENT when the open directory itself has been deleted.
		if err == io.EOF || (depth > 0 && errors.Is(err, os.ErrNotExist)) {
			return nil
		}
		if err != nil {
			return err
		}
		for _, name := range names {
			// A busy share deletes files while it is being counted. Like du,
			// carry on without an entry that has gone.
			child, err := statAt(f, name)
			if errors.Is(err, os.ErrNotExist) {
				continue
			}
			if err != nil {
				return err
			}
			path := dir + "/" + name
			if _, mounted := table[path]; !mounted && !(expected.FS == "btrfs" && child.IsDir()) && child.Sys().(*syscall.Stat_t).Dev != info.Sys().(*syscall.Stat_t).Dev {
				return invalid
			}
			if !child.IsDir() {
				if err = c.count(child); err != nil {
					return err
				}
				continue
			}
			sub, err := openAt(f, name)
			if errors.Is(err, os.ErrNotExist) {
				continue
			}
			if err != nil {
				return err
			}
			actual, err := sub.Stat()
			if err == nil && !os.SameFile(child, actual) {
				err = invalid
			}
			if err == nil {
				err = c.walk(sub, actual, path, table, depth+1, expected)
			}
			sub.Close()
			if err != nil {
				return err
			}
		}
	}
}
func measure(root, share, mode string, table mounts, zfs func(mounts, string) (result, error)) (result, error) {
	return measureWithProgress(root, share, mode, table, zfs, nil)
}
func measureWithProgress(root, share, mode string, table mounts, zfs func(mounts, string) (result, error), progress *walkProgress) (result, error) {
	dir := root + "/" + share
	_, dataset := table[dir]
	if mode == "zfs" && !dataset {
		return result{Method: "skipped"}, nil
	}
	var out result
	var err error
	if dataset {
		out, err = zfs(table, dir)
		if err != nil || mode == "zfs" {
			return out, err
		}
	}
	base, err := os.OpenFile(root, os.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return result{}, err
	}
	defer base.Close()
	if err := checkMount(base, table[root]); err != nil {
		return result{}, err
	}
	f, err := openAt(base, share)
	if errors.Is(err, os.ErrNotExist) && len(table) == 1 {
		var zero int64
		return result{Method: "du", Absent: true, Space: &zero, Size: &zero}, nil
	}
	if err != nil {
		return result{}, err
	}
	defer f.Close()
	info, err := f.Stat()
	if err != nil {
		return result{}, err
	}
	c := counter{seen: map[inode]bool{}, limit: maxLinkedInodes, progress: progress}
	if err = c.walk(f, info, dir, table, 0, table[root]); err != nil {
		return result{}, err
	}
	out.Size = &c.size
	if !dataset {
		out.Method = "du"
		out.Space = &c.space
	}
	return out, nil
}
func run(root, share, mode string, progress *walkProgress) (result, error) {
	if err := validate(root, share, mode); err != nil {
		return result{}, err
	}
	dir := filepath.Join(root, share)
	before, err := readMounts(root, dir)
	if err != nil {
		return result{}, err
	}
	out, err := measureWithProgress(root, share, mode, before, zfsUsage, progress)
	if err != nil {
		return result{}, err
	}
	after, err := readMounts(root, dir)
	if err != nil || !reflect.DeepEqual(before, after) {
		return result{}, invalid
	}
	return out, nil
}
func main() {
	if len(os.Args) > 1 && os.Args[1] == "persist" {
		os.Exit(persistCLI(os.Args[2:]))
	}
	batch := flag.Bool("batch", false, "account for mounted share datasets on one ZFS pool")
	presence := flag.Bool("presence", false, "check top-level share names from stdin without traversal")
	report := flag.Bool("progress", false, "send periodic file and directory counts to pipe fd 3")
	root := flag.String("root", "", "mounted physical location")
	share := flag.String("share", "", "share name")
	mode := flag.String("mode", "both", "both or zfs")
	flag.Parse()
	if flag.NArg() != 0 || (*batch && *presence) || (*batch || *presence) && (*report || *share != "" || *mode != "both") {
		os.Exit(2)
	}
	if *presence {
		out, err := checkPresence(*root, os.Stdin)
		if err != nil || json.NewEncoder(os.Stdout).Encode(out) != nil {
			os.Exit(1)
		}
		return
	}
	if *batch {
		out, err := batchRun(*root, readMounts, zfsList)
		if err != nil {
			fmt.Fprintln(os.Stderr, "ZFS pool accounting unavailable")
			os.Exit(1)
		}
		if json.NewEncoder(os.Stdout).Encode(out) != nil {
			os.Exit(1)
		}
		return
	}
	var progress *walkProgress
	if *report {
		progress = startProgress(3, 2*time.Second)
	}
	out, err := run(*root, *share, *mode, progress)
	if progress != nil {
		progress.finish()
	}
	if err != nil {
		var pe *os.PathError
		if errors.As(err, &pe) {
			err = pe.Err
		}
		if errors.Is(err, errLinkLimit) {
			os.Exit(3)
		}
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
	if json.NewEncoder(os.Stdout).Encode(out) != nil {
		os.Exit(1)
	}
}
