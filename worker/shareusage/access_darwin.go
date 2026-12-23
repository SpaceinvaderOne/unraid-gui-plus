package main

import (
	"os"
	"path/filepath"
	"syscall"
)

// Fixture support on macOS. Production requires Linux mountinfo and openat.
func statAt(parent *os.File, name string) (os.FileInfo, error) {
	return os.Lstat(filepath.Join(parent.Name(), name))
}
func openAt(parent *os.File, name string) (*os.File, error) {
	return os.OpenFile(filepath.Join(parent.Name(), name), os.O_RDONLY|syscall.O_DIRECTORY|syscall.O_NOFOLLOW, 0)
}

func checkMount(f *os.File, expected mount) error { return nil }
