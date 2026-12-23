// GPL-3.0. Only the lifecycle coordinator may request persistence. It checks
// share eligibility, exports, array state, drive activity and snapshot contents.
package main

import (
	"bufio"
	"bytes"
	"crypto/rand"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"strings"
	"syscall"
	"unicode/utf8"
)

const snapshotName = "measurements-v2.json"
const snapshotLimit = 8 << 20

var noSnapshot = errors.New("no snapshot")

// Bound the transport envelope; the caller owns record and server validation.
func snapshotBytes(r io.Reader) ([]byte, error) {
	b, err := io.ReadAll(io.LimitReader(r, snapshotLimit+1))
	if err != nil || len(b) > snapshotLimit || !utf8.Valid(b) || !json.Valid(b) {
		return nil, invalid
	}
	d := json.NewDecoder(bytes.NewReader(b))
	d.UseNumber()
	first, _ := d.Token()
	if first != json.Delim('{') {
		return nil, invalid
	}
	if !snapshotContainer(d, true, 1) {
		return nil, invalid
	}
	return b, nil
}

func snapshotContainer(d *json.Decoder, object bool, depth int) bool {
	if depth > 32 {
		return false
	}
	seen := map[string]bool{}
	for d.More() {
		var key string
		if object {
			k, err := d.Token()
			if err != nil {
				return false
			}
			key = k.(string)
			if seen[key] {
				return false
			}
			seen[key] = true
		}
		v, err := d.Token()
		if err != nil {
			return false
		}
		if depth == 1 && key == "schema" && v != json.Number("2") {
			return false
		}
		if open, ok := v.(json.Delim); ok && !snapshotContainer(d, open == '{', depth+1) {
			return false
		}
	}
	_, err := d.Token()
	return err == nil && (depth != 1 || seen["schema"])
}

// A pool-only share can be a directory or a dedicated dataset. For a share
// spanning devices use the existing shfs directory and let Unraid select storage.
// The coordinator admits this mode only when all physical roots are awake.
func persistMounts(in io.Reader, root string) (mounts, error) {
	if root != "/mnt/user" && validate(root, "system", "both") != nil {
		return nil, invalid
	}
	pool := strings.TrimPrefix(root, "/mnt/")
	dir := root + "/system"
	private := dir + "/gui.plus"
	table := mounts{}
	s := bufio.NewScanner(in)
	s.Buffer(make([]byte, 4096), 1<<20)
	for s.Scan() {
		a, b, ok := strings.Cut(s.Text(), " - ")
		f, g := strings.Fields(a), strings.Fields(b)
		if !ok || len(f) < 6 || len(g) < 3 {
			return nil, invalid
		}
		path := unescape.Replace(f[4])
		if path == private || strings.HasPrefix(path, private+"/") || path == "/mnt/user/system" || strings.HasPrefix(path, "/mnt/user/system/") || strings.Contains(path+"/", "/system/gui.plus/") {
			return nil, invalid
		}
		if path != "/mnt/user" && path != root && path != dir {
			continue
		}
		if _, dup := table[path]; dup || f[3] != "/" || !strings.Contains(","+f[5]+",", ",rw,") || !strings.Contains(","+g[2]+",", ",rw,") {
			return nil, invalid
		}
		m := mount{f[0], g[0], unescape.Replace(g[1]), f[3], f[2]}
		if path == "/mnt/user" {
			if m.FS != "fuse.shfs" || m.Source != "shfs" {
				return nil, invalid
			}
		} else if path == root && (m.FS == "xfs" || m.FS == "btrfs" || m.FS == "ext4" || m.FS == "reiserfs") {
			if !strings.HasPrefix(m.Source, "/dev/") {
				return nil, invalid
			}
		} else if m.FS != "zfs" || m.Source != pool+strings.TrimPrefix(path, root) {
			return nil, invalid
		}
		table[path] = m
	}
	if s.Err() != nil || table[root].ID == "" || table["/mnt/user"].ID == "" {
		return nil, invalid
	}
	if table[dir].ID == "" {
		table[dir] = table[root]
	} else if table[root].FS != "zfs" {
		return nil, invalid
	}
	return table, nil
}

func exclusiveLink(target, root string) bool {
	target = strings.TrimSuffix(target, "/")
	return target == root+"/system" || target == "../"+strings.TrimPrefix(root, "/mnt/")+"/system"
}

func privateEntry(info os.FileInfo, dir bool) bool {
	st, ok := info.Sys().(*syscall.Stat_t)
	if !ok || int(st.Uid) != os.Geteuid() {
		return false
	}
	if dir {
		return info.Mode() == os.ModeDir|0700
	}
	return info.Mode() == 0600 && st.Nlink == 1 && info.Size() <= snapshotLimit
}

// Only single-component names are used under a pinned 0700 directory. Neither
// the snapshot nor its temporary replacement may be a link or special file.
func readSnapshot(dir *os.Root, name string, m mount) ([]byte, error) {
	info, err := dir.Lstat(name)
	if os.IsNotExist(err) {
		return nil, noSnapshot
	}
	if err != nil || !privateEntry(info, false) {
		return nil, invalid
	}
	f, err := dir.OpenFile(name, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer f.Close()
	after, err := f.Stat()
	if err != nil || !privateEntry(after, false) || !os.SameFile(info, after) || checkMount(f, m) != nil {
		return nil, invalid
	}
	return snapshotBytes(f)
}

func checkpoint(dir *os.Root, m mount, body []byte, stillCurrent func() bool) error {
	old, err := readSnapshot(dir, snapshotName, m)
	if err != nil && err != noSnapshot {
		return err
	}
	if !stillCurrent() {
		return invalid
	}
	if bytes.Equal(old, body) {
		return nil
	}
	var nonce [16]byte
	if _, err = rand.Read(nonce[:]); err != nil {
		return err
	}
	tmp := fmt.Sprintf(".cache-%x.tmp", nonce)
	f, err := dir.OpenFile(tmp, os.O_WRONLY|os.O_CREATE|os.O_EXCL|syscall.O_NOFOLLOW, 0600)
	if err != nil {
		return err
	}
	defer dir.Remove(tmp)
	info, err := f.Stat()
	if err != nil || !privateEntry(info, false) || checkMount(f, m) != nil {
		f.Close()
		return invalid
	}
	n, err := f.Write(body)
	if err == nil {
		err = f.Sync()
	}
	closeErr := f.Close()
	if err != nil || n != len(body) || closeErr != nil {
		return invalid
	}
	data, err := readSnapshot(dir, tmp, m)
	if err != nil || !bytes.Equal(data, body) {
		return invalid
	}
	current, err := readSnapshot(dir, snapshotName, m)
	if (err != nil && err != noSnapshot) || !bytes.Equal(old, current) || !stillCurrent() {
		return invalid
	}
	if err = dir.Rename(tmp, snapshotName); err != nil {
		return err
	}
	parent, err := dir.Open(".")
	if err != nil {
		return err
	}
	defer parent.Close()
	return parent.Sync()
}

func persistCLI(args []string) int {
	if len(args) != 2 || (args[0] != "read" && args[0] != "write") || (args[1] != "/mnt/user" && validate(args[1], "system", "both") != nil) || os.Geteuid() != 0 {
		return 1
	}
	var body []byte
	var err error
	if args[0] == "write" {
		body, err = snapshotBytes(os.Stdin)
		if err != nil {
			return 1
		}
	}
	data, err := persistPool(args[1], body)
	if err == noSnapshot {
		return 4
	}
	if err != nil {
		return 1
	}
	if body == nil {
		if n, e := os.Stdout.Write(data); e != nil || n != len(data) {
			return 1
		}
	}
	return 0
}
