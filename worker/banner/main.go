package main

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"flag"
	"fmt"
	"io"
	"os"
	"path/filepath"
)

func fail(err error) {
	b, _ := json.Marshal(map[string]string{"error": err.Error()})
	fmt.Fprintln(os.Stderr, string(b))
	os.Exit(1)
}
func main() {
	input := flag.String("input", "", "input PNG/APNG or JPEG file")
	output := flag.String("output", "", "empty existing output directory")
	request := flag.String("request", "", "JSON request file")
	flag.Parse()
	if *input == "" || *output == "" || *request == "" || flag.NArg() != 0 {
		fail(fmt.Errorf("usage: banner-worker -input FILE -output DIRECTORY -request JSONFILE"))
	}
	f, e := os.Open(*input)
	if e != nil {
		fail(e)
	}
	raw, e := io.ReadAll(io.LimitReader(f, MaxBytes+1))
	f.Close()
	if e != nil {
		fail(e)
	}
	rf, e := os.Open(*request)
	if e != nil {
		fail(e)
	}
	decoder := json.NewDecoder(io.LimitReader(rf, 16385))
	decoder.DisallowUnknownFields()
	var r Request
	e = decoder.Decode(&r)
	if e == nil {
		var extra any
		if decoder.Decode(&extra) != io.EOF {
			e = fmt.Errorf("request must contain one JSON object")
		}
	}
	rf.Close()
	if e != nil {
		fail(e)
	}
	entries, e := os.ReadDir(*output)
	if e != nil {
		fail(e)
	}
	if len(entries) != 0 {
		fail(fmt.Errorf("output directory must be empty"))
	}
	files, meta, e := Process(raw, r)
	if e != nil {
		fail(e)
	}
	for name, data := range files {
		sum := sha256.Sum256(data)
		meta.Outputs[name] = FileInfo{File: name, Bytes: len(data), SHA256: hex.EncodeToString(sum[:])}
	}
	for name, data := range files {
		dest := filepath.Join(*output, name)
		f, e := os.OpenFile(dest, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0600)
		if e != nil {
			fail(e)
		}
		_, e = f.Write(data)
		ce := f.Close()
		if e != nil {
			fail(e)
		}
		if ce != nil {
			fail(ce)
		}
	}
	b, e := json.Marshal(meta)
	if e != nil {
		fail(e)
	}
	if e = os.WriteFile(filepath.Join(*output, "meta.json"), append(b, '\n'), 0600); e != nil {
		fail(e)
	}
	fmt.Println(string(b))
}
