// GPL-3.0
package main

import (
	"bytes"
	"reflect"
	"strings"
	"unicode/utf8"
)

type batchValue struct {
	Method    string `json:"method"`
	Space     int64  `json:"space"`
	Snapshots int64  `json:"snapshots"`
	GUID      string `json:"guid"`
	Hidden    bool   `json:"hidden,omitempty"`
}
type batchResults map[string]batchValue

// The scheduler first verifies the pool's member devices and spin state.
// This mode reads only mount metadata and ZFS properties, never share paths.
func batchRun(root string, inventory func(string, string) (mounts, error), query func(string) ([]byte, error)) (batchResults, error) {
	if err := validate(root, "batch", "zfs"); err != nil {
		return nil, err
	}
	before, err := inventory(root, root)
	if err != nil || before[root].FS != "zfs" || before[root].Root != "/" || before[root].Source == "" {
		return nil, invalid
	}
	raw, err := query(before[root].Source)
	if err != nil {
		return nil, err
	}
	out, err := batchTotals(raw, before, root)
	if err != nil {
		return nil, err
	}
	after, err := inventory(root, root)
	if err != nil || !reflect.DeepEqual(before, after) {
		return nil, invalid
	}
	return out, nil
}

// Partition by dataset ancestry, not by reported mountpoint. A child mounted
// elsewhere or an unmounted volume still contributes to its parent's used.
// Omitted keys are unknown, never proof that the share is absent.
func batchTotals(raw []byte, table mounts, root string) (batchResults, error) {
	base := table[root]
	byShare := map[string]mounts{}
	rows := map[string]*bytes.Buffer{}
	for path, m := range table {
		if path == root {
			continue
		}
		key, _, _ := strings.Cut(strings.TrimPrefix(path, root+"/"), "/")
		if !validName(key) || !utf8.ValidString(key) || key == ".zfs" {
			continue
		}
		if byShare[key] == nil {
			byShare[key] = mounts{root: base}
		}
		byShare[key][path] = m
	}
	found := false
	for _, line := range bytes.Split(bytes.TrimSuffix(raw, []byte("\n")), []byte("\n")) {
		cols := bytes.SplitN(line, []byte("\t"), 8)
		if len(cols) != 7 {
			return nil, invalid
		}
		ds := string(cols[0])
		if ds == base.Source {
			if found || string(cols[1]) != "filesystem" || string(cols[4]) != "yes" || string(cols[5]) != root {
				return nil, invalid
			}
			found = true
			continue
		}
		relative, ok := strings.CutPrefix(ds, base.Source+"/")
		if !ok || relative == "" {
			return nil, invalid
		}
		key, _, _ := strings.Cut(relative, "/")
		if byShare[key] == nil {
			continue
		}
		if rows[key] == nil {
			rows[key] = new(bytes.Buffer)
		}
		rows[key].Write(line)
		rows[key].WriteByte('\n')
	}
	if !found {
		return nil, invalid
	}
	out := batchResults{}
	for key, data := range rows {
		subset := byShare[key]
		if checkChildren(subset, root) != nil {
			continue
		}
		r, err := zfsTotals(data.Bytes(), subset, root+"/"+key, true)
		if err != nil {
			continue
		}
		out[key] = batchValue{Method: r.Method, Space: *r.Space, Snapshots: *r.Snapshots, GUID: r.GUID, Hidden: r.Hidden}
	}
	return out, nil
}
