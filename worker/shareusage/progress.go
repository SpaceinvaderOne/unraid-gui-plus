// GPL-3.0
package main

import (
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"reflect"
	"strings"
	"sync/atomic"
	"syscall"
	"time"
	"unicode/utf8"
)

type walkProgress struct {
	files, directories atomic.Uint64
	stop, done         chan struct{}
}

// Keep progress separate from the authoritative stdout result. A missing,
// full or closed progress pipe must never hold up measurement or cancellation.
func startProgress(fd int, interval time.Duration) *walkProgress {
	var st syscall.Stat_t
	if syscall.Fstat(fd, &st) != nil || st.Mode&syscall.S_IFMT != syscall.S_IFIFO || syscall.SetNonblock(fd, true) != nil {
		return nil
	}
	syscall.CloseOnExec(fd)
	p := &walkProgress{stop: make(chan struct{}), done: make(chan struct{})}
	go func() {
		defer close(p.done)
		ticker := time.NewTicker(interval)
		defer ticker.Stop()
		for {
			final := false
			select {
			case <-ticker.C:
			case <-p.stop:
				final = true
			}
			line := fmt.Sprintf("{\"files\":%d,\"directories\":%d}\n", p.files.Load(), p.directories.Load())
			// A single write smaller than PIPE_BUF is atomic.
			_, err := syscall.Write(fd, []byte(line))
			if final || (err != nil && err != syscall.EAGAIN && err != syscall.EINTR) {
				return
			}
		}
	}()
	return p
}

func (p *walkProgress) finish() {
	close(p.stop)
	<-p.done
}

func presenceNames(in io.Reader) ([]string, error) {
	const maxInput = 1 << 20
	raw, err := io.ReadAll(io.LimitReader(in, maxInput+1))
	var names []string
	if err != nil || len(raw) > maxInput || !utf8.Valid(raw) || json.Unmarshal(raw, &names) != nil || names == nil || len(names) > 4096 {
		return nil, invalid
	}
	return names, nil
}

// The controller checks drive state before starting this command. Only open
// the physical root. Never descend into shares or follow a top-level link.
func checkPresence(root string, in io.Reader) (map[string]bool, error) {
	if validate(root, "presence", "both") != nil {
		return nil, invalid
	}
	names, err := presenceNames(in)
	if err != nil {
		return nil, err
	}
	return presenceAt(root, names, readMounts)
}

func presenceAt(root string, names []string, inventory func(string, string) (mounts, error)) (map[string]bool, error) {
	before, err := inventory(root, root)
	if err != nil || before[root].ID == "" {
		return nil, invalid
	}
	blocked := map[string]bool{}
	for path := range before {
		if path != root {
			name, _, _ := strings.Cut(strings.TrimPrefix(path, root+"/"), "/")
			blocked[name] = true
		}
	}
	dir, err := os.OpenFile(root, os.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, invalid
	}
	defer dir.Close()
	if checkMount(dir, before[root]) != nil {
		return nil, invalid
	}
	base, err := dir.Stat()
	if err != nil {
		return nil, invalid
	}
	results := make(map[string]bool)
	for _, name := range names {
		if blocked[name] || !validName(name) || name == ".zfs" || strings.ContainsRune(name, utf8.RuneError) || strings.ContainsAny(name, "\\\x7f") || strings.IndexFunc(name, func(r rune) bool { return r < 32 }) >= 0 {
			continue
		}
		info, err := statAt(dir, name)
		if errors.Is(err, os.ErrNotExist) {
			results[name] = false
		} else if err == nil && info.IsDir() && info.Sys().(*syscall.Stat_t).Dev == base.Sys().(*syscall.Stat_t).Dev {
			results[name] = true
		}
	}
	after, err := inventory(root, root)
	if err != nil || !reflect.DeepEqual(before, after) || checkMount(dir, after[root]) != nil {
		return nil, invalid
	}
	return results, nil
}
