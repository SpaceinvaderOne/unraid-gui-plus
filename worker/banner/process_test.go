package main

import (
	"bytes"
	"image"
	"image/color"
	"image/jpeg"
	"math/rand"
	"testing"
)

// A lossless copy of a detailed photo is far larger than its JPEG upload.
func TestInspectAcceptsPhotoWithinUploadLimit(t *testing.T) {
	rng := rand.New(rand.NewSource(1))
	im := image.NewRGBA(image.Rect(0, 0, 2560, 1440))
	for y := 0; y < 1440; y++ {
		for x := 0; x < 2560; x++ {
			n := rng.Intn(48)
			im.SetRGBA(x, y, color.RGBA{uint8(x/12 + n), uint8(y/8 + n), uint8(n * 4), 255})
		}
	}
	var raw bytes.Buffer
	if err := jpeg.Encode(&raw, im, &jpeg.Options{Quality: 90}); err != nil {
		t.Fatal(err)
	}
	if raw.Len() > MaxBytes {
		t.Fatalf("fixture is over the upload limit: %d", raw.Len())
	}
	files, meta, err := Process(raw.Bytes(), Request{Mode: "inspect"})
	if err != nil {
		t.Fatalf("inspect rejected a %d byte JPEG: %v", raw.Len(), err)
	}
	if meta.SourceWidth != 2560 || meta.SourceHeight != 1440 {
		t.Fatalf("crop coordinates need the original size, got %dx%d", meta.SourceWidth, meta.SourceHeight)
	}
	preview, err := parsePNG(files["first.png"])
	if err != nil {
		t.Fatal(err)
	}
	if got, want := float64(preview.Width)/float64(preview.Height), 2560.0/1440; got < want*0.99 || got > want*1.01 {
		t.Fatalf("preview aspect ratio %f, want %f", got, want)
	}
	// The caller keeps the upload for the final crop. A reduced copy would not
	// match coordinates based on the original size.
	if _, ok := files["source.png"]; ok {
		t.Fatal("inspect returned a replacement for the original upload")
	}
	corner := Crop{X: 2560 - 1920, Y: 1440 - 90, W: 1920, H: 90}
	if _, _, err := Process(raw.Bytes(), Request{Mode: "crop", Crop: &corner}); err != nil {
		t.Fatalf("crop of the original at its reported size: %v", err)
	}
}
