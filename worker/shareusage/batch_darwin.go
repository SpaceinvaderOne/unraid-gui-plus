// GPL-3.0
package main

import "os/exec"

// Local fixture tests only. The deployed worker runs on Linux.
func protectZFSChild(cmd *exec.Cmd) {}
