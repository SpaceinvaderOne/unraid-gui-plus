package main

import (
	"os"
	"strconv"
	"strings"
	"syscall"
)

func statAt(parent *os.File, name string) (os.FileInfo, error) {
	return os.Lstat("/proc/self/fd/" + strconv.FormatUint(uint64(parent.Fd()), 10) + "/" + name)
}
func openAt(parent *os.File, name string) (*os.File, error) {
	fd, err := syscall.Openat(int(parent.Fd()), name, syscall.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW|syscall.O_CLOEXEC, 0)
	if err != nil {
		return nil, err
	}
	return os.NewFile(uintptr(fd), name), nil
}

// Mount IDs identify bind mounts even where device numbers are shared.
func checkMount(f *os.File, expected mount) error {
	if expected.ID == "" {
		return invalid
	}
	info, e := os.ReadFile("/proc/self/fdinfo/" + strconv.FormatUint(uint64(f.Fd()), 10))
	if e != nil {
		return e
	}
	for _, line := range strings.Split(string(info), "\n") {
		if strings.HasPrefix(line, "mnt_id:") && strings.TrimSpace(strings.TrimPrefix(line, "mnt_id:")) == expected.ID {
			return nil
		}
	}
	return invalid
}
