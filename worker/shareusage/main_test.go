package main

import (
	"fmt"
	"os"
	"path/filepath"
	"testing"
	"time"
)

func noZFS(mounts, string) (result, error) { return result{}, invalid }

// Files come and go in a share while it is measured.
func TestMeasureWhileFilesDisappear(t *testing.T) {
	root := t.TempDir()
	share := filepath.Join(root, "s")
	if err := os.Mkdir(share, 0755); err != nil {
		t.Fatal(err)
	}
	for i := 0; i < 1000; i++ {
		if err := os.WriteFile(filepath.Join(share, fmt.Sprintf("f%d", i)), make([]byte, 1024), 0644); err != nil {
			t.Fatal(err)
		}
	}
	table := mounts{root: {ID: "1", FS: "xfs", Source: "/dev/md1p1", Root: "/", Device: "9:1"}}
	static, err := measure(root, "s", "both", table, noZFS)
	if err != nil {
		t.Fatalf("static share: %v", err)
	}
	stop, done := make(chan struct{}), make(chan struct{})
	go func() {
		defer close(done)
		for i := 0; ; i++ {
			select {
			case <-stop:
				return
			default:
			}
			file := filepath.Join(share, fmt.Sprintf("tmp%d", i%50))
			dir := filepath.Join(share, fmt.Sprintf("dir%d", i%50))
			os.WriteFile(file, nil, 0644)
			os.MkdirAll(filepath.Join(dir, "sub"), 0755)
			time.Sleep(200 * time.Microsecond)
			os.Remove(file)
			os.RemoveAll(dir)
		}
	}()
	defer func() { close(stop); <-done }()
	for end, n := time.Now().Add(3*time.Second), 1; time.Now().Before(end); n++ {
		r, err := measure(root, "s", "both", table, noZFS)
		if err != nil {
			t.Fatalf("measurement %d failed: %v", n, err)
		}
		// Every file that stays must still be counted. Directory entries can
		// change the total slightly, so allow for less than a tenth of them.
		if *r.Size < *static.Size-100*1024 {
			t.Fatalf("measurement %d counted %d bytes, static total %d", n, *r.Size, *static.Size)
		}
	}
}

// Only a missing entry may be skipped. Other errors would hide real data.
func TestUnreadableDirectoryStillFails(t *testing.T) {
	if os.Geteuid() == 0 {
		t.Skip("root can read every directory")
	}
	// Mode 0 fails when the directory is opened. Mode 0400 lists the names, then
	// fails when each entry is inspected.
	for _, mode := range []os.FileMode{0, 0400} {
		t.Run(mode.String(), func(t *testing.T) {
			root := t.TempDir()
			locked := filepath.Join(root, "s", "locked")
			if err := os.MkdirAll(locked, 0755); err != nil {
				t.Fatal(err)
			}
			if err := os.WriteFile(filepath.Join(locked, "f"), []byte("x"), 0644); err != nil {
				t.Fatal(err)
			}
			if err := os.Chmod(locked, mode); err != nil {
				t.Fatal(err)
			}
			defer os.Chmod(locked, 0755)
			table := mounts{root: {ID: "1", FS: "xfs", Source: "/dev/md1p1", Root: "/", Device: "9:1"}}
			if r, err := measure(root, "s", "both", table, noZFS); err == nil {
				t.Fatalf("unreadable directory was ignored: %+v", r)
			}
		})
	}
}

func TestZFSChildren(t *testing.T) {
	const dir = "/mnt/tank/domains"
	const share = "tank/domains\tfilesystem\t100\t0\tyes\t/mnt/tank/domains\t5\n"
	table := func(extra mounts) mounts {
		m := mounts{"/mnt/tank": {ID: "1", FS: "zfs", Source: "tank", Root: "/"}, dir: {ID: "2", FS: "zfs", Source: "tank/domains", Root: "/"}}
		for path, entry := range extra {
			m[path] = entry
		}
		return m
	}
	child := mounts{dir + "/vm": {ID: "3", FS: "zfs", Source: "tank/domains/vm", Root: "/"}}
	for _, c := range []struct {
		name, rows string
		extra      mounts
		ok, hidden bool
	}{
		{"no children", share, nil, true, false},
		{"mounted child", share + "tank/domains/vm\tfilesystem\t60\t0\tyes\t/mnt/tank/domains/vm\t6\n", child, true, false},
		{"volume", share + "tank/domains/vm\tvolume\t60\t0\t-\t-\t6\n", nil, true, false},
		{"unmounted child", share + "tank/domains/old\tfilesystem\t60\t0\tno\t/mnt/tank/domains/old\t6\n", nil, true, true},
		{"legacy child", share + "tank/domains/old\tfilesystem\t60\t0\tno\tlegacy\t6\n", nil, true, true},
		{"mounted child missing from the mount table", share + "tank/domains/vm\tfilesystem\t60\t0\tyes\t/mnt/tank/domains/vm\t6\n", nil, false, false},
		{"mount without a dataset row", share, child, false, false},
		{"dataset outside the share", share + "tank/other\tfilesystem\t60\t0\tno\tlegacy\t6\n", nil, false, false},
		{"share not mounted", "tank/domains\tfilesystem\t100\t0\tno\t/mnt/tank/domains\t5\n", nil, false, false},
	} {
		t.Run(c.name, func(t *testing.T) {
			r, err := zfsTotals([]byte(c.rows), table(c.extra), dir, true)
			if (err == nil) != c.ok {
				t.Fatalf("result %+v, error %v, want accepted %v", r, err, c.ok)
			}
			if c.ok && (*r.Space != 100 || r.GUID != "5" || r.Hidden != c.hidden) {
				t.Fatalf("space %d, guid %s, hidden %v; want 100, 5, %v", *r.Space, r.GUID, r.Hidden, c.hidden)
			}
			if !c.ok {
				return
			}
			// A pool update must report the same values.
			batch, err := batchTotals([]byte("tank\tfilesystem\t500\t0\tyes\t/mnt/tank\t4\n"+c.rows), table(c.extra), "/mnt/tank")
			if err != nil {
				t.Fatal(err)
			}
			if b := batch["domains"]; b.Space != 100 || b.GUID != "5" || b.Hidden != c.hidden {
				t.Fatalf("batch %+v, want space 100, guid 5, hidden %v", b, c.hidden)
			}
		})
	}
}
