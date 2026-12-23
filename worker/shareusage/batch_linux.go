// GPL-3.0
package main

import (
	"os/exec"
	"syscall"
)

// Unraid may kill the worker abruptly to release storage before array stop.
func protectZFSChild(cmd *exec.Cmd) {
	cmd.SysProcAttr = &syscall.SysProcAttr{Pdeathsig: syscall.SIGKILL}
}
