// GPL-3.0
package main

import (
	"os"
	"reflect"
	"strconv"
	"strings"
	"syscall"
)

func currentPersistenceMounts(root string) (mounts, error) {
	f, err := os.Open("/proc/self/mountinfo")
	if err != nil {
		return nil, err
	}
	defer f.Close()
	return persistMounts(f, root)
}

func pinnedRoot(f *os.File) (*os.Root, error) {
	return os.OpenRoot("/proc/self/fd/" + strconv.FormatUint(uint64(f.Fd()), 10))
}

func persistPool(root string, body []byte) ([]byte, error) {
	table, err := currentPersistenceMounts(root)
	if err != nil {
		return nil, err
	}
	mnt, err := os.OpenFile("/mnt", os.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, err
	}
	defer mnt.Close()
	user, err := openAt(mnt, "user")
	if err != nil {
		return nil, err
	}
	defer user.Close()
	if checkMount(user, table["/mnt/user"]) != nil {
		return nil, invalid
	}
	shfs, err := pinnedRoot(user)
	if err != nil {
		return nil, err
	}
	defer shfs.Close()
	linkOK := func() bool {
		info, e := shfs.Lstat("system")
		if e != nil {
			return false
		}
		if info.IsDir() {
			return root == "/mnt/user"
		}
		target, e := shfs.Readlink("system")
		return root != "/mnt/user" && e == nil && exclusiveLink(target, root)
	}
	if !linkOK() {
		return nil, invalid
	}
	pool, err := openAt(mnt, strings.TrimPrefix(root, "/mnt/"))
	if err != nil {
		return nil, err
	}
	defer pool.Close()
	if checkMount(pool, table[root]) != nil {
		return nil, invalid
	}
	system, err := openAt(pool, "system")
	if err != nil {
		return nil, err
	}
	defer system.Close()
	m := table[root+"/system"]
	if checkMount(system, m) != nil {
		return nil, invalid
	}
	type edge struct {
		parent, child *os.File
		name          string
	}
	var edges []edge
	stillCurrent := func() bool {
		now, e := currentPersistenceMounts(root)
		if e != nil || !reflect.DeepEqual(table, now) || !linkOK() {
			return false
		}
		current, err := statAt(pool, "system")
		opened, statErr := system.Stat()
		if err != nil || statErr != nil || !current.IsDir() || !os.SameFile(current, opened) {
			return false
		}
		for _, step := range edges {
			path, err := statAt(step.parent, step.name)
			if err != nil || !privateEntry(path, true) {
				return false
			}
			info, err := step.child.Stat()
			if err != nil || !os.SameFile(path, info) {
				return false
			}
		}
		return true
	}
	parent := system
	for _, name := range []string{"gui.plus", "share-usage"} {
		if !stillCurrent() {
			return nil, invalid
		}
		child, e := openAt(parent, name)
		if os.IsNotExist(e) {
			if body == nil {
				if !stillCurrent() {
					return nil, invalid
				}
				return nil, noSnapshot
			}
			if e = syscall.Mkdirat(int(parent.Fd()), name, 0700); e != nil {
				return nil, e
			}
			child, e = openAt(parent, name)
		}
		if e != nil {
			return nil, e
		}
		defer child.Close()
		info, e := child.Stat()
		if e != nil || !privateEntry(info, true) || checkMount(child, m) != nil {
			return nil, invalid
		}
		edges = append(edges, edge{parent, child, name})
		parent = child
	}
	dir, err := pinnedRoot(parent)
	if err != nil {
		return nil, err
	}
	defer dir.Close()
	if body != nil {
		return nil, checkpoint(dir, m, body, stillCurrent)
	}
	data, err := readSnapshot(dir, snapshotName, m)
	if !stillCurrent() {
		return nil, invalid
	}
	return data, err
}
