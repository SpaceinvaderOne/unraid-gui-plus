// Package main reconstructs raster banners with bounded image dimensions and work.
package main

import (
	"bytes"
	"compress/zlib"
	"encoding/binary"
	"encoding/hex"
	"fmt"
	"hash/crc32"
	"image"
	"image/color"
	"image/draw"
	"image/jpeg"
	"image/png"
	"math"
)

const MaxBytes = 8 * 1024 * 1024
const MaxDimension = 8192
const MaxPixels = 100000000
const MaxFrames = 500
const bannerWidth, bannerHeight = 1920, 90

var signature = []byte{137, 80, 78, 71, 13, 10, 26, 10}

type Crop struct {
	X float64 `json:"x"`
	Y float64 `json:"y"`
	W float64 `json:"w"`
	H float64 `json:"h"`
}
type Request struct {
	Mode       string `json:"mode"`
	Crop       *Crop  `json:"crop,omitempty"`
	Background string `json:"background,omitempty"`
}
type Control struct {
	W, H, X, Y     uint32
	Num, Den       uint16
	Dispose, Blend byte
}
type Frame struct {
	C    Control
	Data []byte
}
type Animation struct {
	Header        []byte
	Extras        []chunk
	Frames        []Frame
	Default       []byte
	Width, Height int
	Plays         uint32
	Animated      bool
}
type chunk struct {
	Type string
	Data []byte
}
type Result struct {
	SourceWidth  int                 `json:"source_width"`
	SourceHeight int                 `json:"source_height"`
	Width        int                 `json:"width"`
	Height       int                 `json:"height"`
	Frames       int                 `json:"frames"`
	Animated     bool                `json:"animated"`
	Plays        uint32              `json:"plays"`
	Delays       []Delay             `json:"delays"`
	DurationMS   float64             `json:"duration_ms"`
	InputFormat  string              `json:"input_format"`
	Outputs      map[string]FileInfo `json:"outputs"`
}
type Delay struct {
	Numerator   uint16 `json:"numerator"`
	Denominator uint16 `json:"denominator"`
}
type FileInfo struct {
	File   string `json:"file"`
	Bytes  int    `json:"bytes"`
	SHA256 string `json:"sha256"`
}

func u32(b []byte) uint32      { return binary.BigEndian.Uint32(b) }
func put32(b []byte, v uint32) { binary.BigEndian.PutUint32(b, v) }
func validDimensions(w, h int) error {
	if w < 1 || h < 1 || w > MaxDimension || h > MaxDimension || int64(w)*int64(h) > MaxPixels {
		return fmt.Errorf("image dimensions exceed limits")
	}
	return nil
}
func appendChunk(out *bytes.Buffer, typ string, data []byte) error {
	if out.Len()+len(data)+12 > MaxBytes {
		return fmt.Errorf("encoded output exceeds 8 MiB")
	}
	var n [4]byte
	put32(n[:], uint32(len(data)))
	out.Write(n[:])
	out.WriteString(typ)
	out.Write(data)
	crc := crc32.NewIEEE()
	crc.Write([]byte(typ))
	crc.Write(data)
	put32(n[:], crc.Sum32())
	out.Write(n[:])
	return nil
}

// parsePNG validates checksums and APNG sequencing before any frame is decoded.
// Only palette/transparency data is carried into the isolated per-frame decoder.
func parsePNG(raw []byte) (*Animation, error) {
	if len(raw) > MaxBytes || len(raw) < 8 || !bytes.Equal(raw[:8], signature) {
		return nil, fmt.Errorf("not a supported PNG")
	}
	a := &Animation{}
	pos := 8
	seenEnd := false
	seenIDAT := false
	closedIDAT := false
	seenACTL := false
	defaultIncluded := false
	var declared uint32
	var sequence uint64
	current := -1
	palette := false
	transparency := false
	for pos < len(raw) {
		if len(raw)-pos < 12 {
			return nil, fmt.Errorf("truncated PNG chunk")
		}
		size := uint64(u32(raw[pos : pos+4]))
		if size > uint64(len(raw)-pos-12) {
			return nil, fmt.Errorf("truncated PNG data")
		}
		n := int(size)
		typ := string(raw[pos+4 : pos+8])
		data := raw[pos+8 : pos+8+n]
		for _, c := range []byte(typ) {
			if !(c >= 'A' && c <= 'Z' || c >= 'a' && c <= 'z') {
				return nil, fmt.Errorf("invalid PNG chunk type")
			}
		}
		if typ[2] >= 'a' && typ[2] <= 'z' {
			return nil, fmt.Errorf("invalid PNG reserved bit")
		}
		if crc32.ChecksumIEEE(raw[pos+4:pos+8+n]) != u32(raw[pos+8+n:pos+12+n]) {
			return nil, fmt.Errorf("PNG checksum mismatch")
		}
		pos += 12 + n
		if len(a.Header) == 0 && typ != "IHDR" {
			return nil, fmt.Errorf("IHDR must be first")
		}
		if seenIDAT && typ != "IDAT" {
			closedIDAT = true
		}
		switch typ {
		case "IHDR":
			if len(a.Header) != 0 || n != 13 {
				return nil, fmt.Errorf("invalid IHDR")
			}
			a.Header = append([]byte{}, data...)
			a.Width = int(u32(data))
			a.Height = int(u32(data[4:]))
			if err := validDimensions(a.Width, a.Height); err != nil {
				return nil, err
			}
		case "PLTE":
			if palette || seenIDAT || n == 0 || n > 768 || n%3 != 0 {
				return nil, fmt.Errorf("invalid palette")
			}
			palette = true
			a.Extras = append(a.Extras, chunk{typ, append([]byte{}, data...)})
		case "tRNS":
			if transparency || seenIDAT {
				return nil, fmt.Errorf("invalid transparency")
			}
			transparency = true
			a.Extras = append(a.Extras, chunk{typ, append([]byte{}, data...)})
		case "acTL":
			if seenACTL || seenIDAT || n != 8 {
				return nil, fmt.Errorf("invalid APNG animation control")
			}
			seenACTL = true
			a.Animated = true
			declared = u32(data)
			a.Plays = u32(data[4:])
			if declared < 1 || declared > MaxFrames || int64(a.Width)*int64(a.Height)*int64(declared) > MaxPixels {
				return nil, fmt.Errorf("animation workload exceeds limits")
			}
		case "fcTL":
			if !seenACTL || n != 26 || uint64(u32(data)) != sequence {
				return nil, fmt.Errorf("invalid APNG frame sequence")
			}
			sequence++
			if current >= 0 && len(a.Frames[current].Data) == 0 {
				return nil, fmt.Errorf("frame without data")
			}
			c := Control{W: u32(data[4:]), H: u32(data[8:]), X: u32(data[12:]), Y: u32(data[16:]), Num: binary.BigEndian.Uint16(data[20:]), Den: binary.BigEndian.Uint16(data[22:]), Dispose: data[24], Blend: data[25]}
			if c.W == 0 || c.H == 0 || uint64(c.X)+uint64(c.W) > uint64(a.Width) || uint64(c.Y)+uint64(c.H) > uint64(a.Height) || c.Dispose > 2 || c.Blend > 1 {
				return nil, fmt.Errorf("invalid APNG frame bounds or operation")
			}
			if !seenIDAT && (len(a.Frames) != 0 || c.X != 0 || c.Y != 0 || int(c.W) != a.Width || int(c.H) != a.Height) {
				return nil, fmt.Errorf("default frame must cover PNG canvas")
			}
			if len(a.Frames) >= int(declared) {
				return nil, fmt.Errorf("too many APNG frames")
			}
			a.Frames = append(a.Frames, Frame{C: c})
			current = len(a.Frames) - 1
		case "IDAT":
			if closedIDAT {
				return nil, fmt.Errorf("nonconsecutive PNG image data")
			}
			seenIDAT = true
			a.Default = append(a.Default, data...)
			if current == 0 {
				defaultIncluded = true
				a.Frames[0].Data = append(a.Frames[0].Data, data...)
			}
		case "fdAT":
			if !seenACTL || !seenIDAT || current < 0 || n < 4 || uint64(u32(data)) != sequence {
				return nil, fmt.Errorf("invalid APNG frame data sequence")
			}
			sequence++
			// The IDAT-backed frame cannot also contain fdAT data.
			if current == 0 && defaultIncluded {
				return nil, fmt.Errorf("mixed default frame data")
			}
			a.Frames[current].Data = append(a.Frames[current].Data, data[4:]...)
		case "IEND":
			if n != 0 || !seenIDAT || pos != len(raw) {
				return nil, fmt.Errorf("invalid end or trailing PNG data")
			}
			seenEnd = true
		default:
			if typ[0] >= 'A' && typ[0] <= 'Z' {
				return nil, fmt.Errorf("unknown critical PNG chunk %s", typ)
			}
		}
		if seenEnd {
			break
		}
	}
	if !seenEnd || len(a.Default) == 0 {
		return nil, fmt.Errorf("incomplete PNG")
	}
	if a.Animated {
		budgetFrames := len(a.Frames)
		if !defaultIncluded {
			budgetFrames++
		}
		if int64(a.Width)*int64(a.Height)*int64(budgetFrames) > MaxPixels {
			return nil, fmt.Errorf("animation decode budget exceeded")
		}
		if len(a.Frames) != int(declared) || len(a.Frames[len(a.Frames)-1].Data) == 0 {
			return nil, fmt.Errorf("APNG frame count mismatch")
		}
	} else {
		a.Frames = []Frame{{C: Control{W: uint32(a.Width), H: uint32(a.Height)}, Data: a.Default}}
	}
	return a, nil
}

func (a *Animation) decodeFrame(c Control, data []byte) (image.Image, error) {
	var out bytes.Buffer
	out.Write(signature)
	h := append([]byte{}, a.Header...)
	put32(h, c.W)
	put32(h[4:], c.H)
	if err := appendChunk(&out, "IHDR", h); err != nil {
		return nil, err
	}
	for _, x := range a.Extras {
		if err := appendChunk(&out, x.Type, x.Data); err != nil {
			return nil, err
		}
	}
	if err := appendChunk(&out, "IDAT", data); err != nil {
		return nil, err
	}
	_ = appendChunk(&out, "IEND", nil)
	return png.Decode(bytes.NewReader(out.Bytes()))
}

type boundedBuffer struct{ bytes.Buffer }

func (b *boundedBuffer) Write(p []byte) (int, error) {
	if b.Len()+len(p) > MaxBytes {
		return 0, fmt.Errorf("encoded output exceeds 8 MiB")
	}
	return b.Buffer.Write(p)
}
func encodePNG(im image.Image) ([]byte, error) {
	var b boundedBuffer
	err := png.Encode(&b, im)
	return b.Bytes(), err
}
func rgbaStream(im image.Image) ([]byte, error) {
	var out boundedBuffer
	z := zlib.NewWriter(&out)
	bounds := im.Bounds()
	row := make([]byte, 1+4*bounds.Dx())
	for y := bounds.Min.Y; y < bounds.Max.Y; y++ {
		for x := bounds.Min.X; x < bounds.Max.X; x++ {
			p := color.NRGBAModel.Convert(im.At(x, y)).(color.NRGBA)
			i := 1 + 4*(x-bounds.Min.X)
			row[i] = p.R
			row[i+1] = p.G
			row[i+2] = p.B
			row[i+3] = p.A
		}
		if _, e := z.Write(row); e != nil {
			return nil, e
		}
	}
	if e := z.Close(); e != nil {
		return nil, e
	}
	return out.Bytes(), nil
}

func dataChunks(raw []byte) []byte {
	var data []byte
	for p := 8; p < len(raw); {
		n := int(u32(raw[p:]))
		if string(raw[p+4:p+8]) == "IDAT" {
			data = append(data, raw[p+8:p+8+n]...)
		}
		p += n + 12
	}
	return data
}

func background(s string) (color.RGBA, error) {
	if s == "" {
		return color.RGBA{0, 0, 0, 255}, nil
	}
	if len(s) != 7 || s[0] != '#' {
		return color.RGBA{}, fmt.Errorf("background must be #RRGGBB")
	}
	b, e := hex.DecodeString(s[1:])
	if e != nil {
		return color.RGBA{}, fmt.Errorf("invalid background")
	}
	return color.RGBA{b[0], b[1], b[2], 255}, nil
}
func cropFor(r Request, w, h int) (Crop, error) {
	if r.Mode != "" && r.Mode != "crop" && r.Mode != "fit" && r.Mode != "inspect" {
		return Crop{}, fmt.Errorf("mode must be inspect, crop or fit")
	}
	c := Crop{0, 0, float64(w), float64(h)}
	if r.Mode != "fit" && r.Mode != "inspect" {
		if r.Crop != nil {
			c = *r.Crop
		} else if float64(w)/float64(h) > float64(bannerWidth)/bannerHeight {
			c.W = float64(h) * bannerWidth / bannerHeight
			c.X = (float64(w) - c.W) / 2
		} else {
			c.H = float64(w) * bannerHeight / bannerWidth
			c.Y = (float64(h) - c.H) / 2
		}
	}
	for _, v := range []float64{c.X, c.Y, c.W, c.H} {
		if math.IsNaN(v) || math.IsInf(v, 0) {
			return Crop{}, fmt.Errorf("invalid crop")
		}
	}
	if c.X < 0 || c.Y < 0 || c.W < 1 || c.H < 1 || c.X+c.W > float64(w)+1e-7 || c.Y+c.H > float64(h)+1e-7 {
		return Crop{}, fmt.Errorf("crop outside image")
	}
	if r.Mode != "fit" && r.Mode != "inspect" && math.Abs(c.W/c.H-float64(bannerWidth)/bannerHeight) > 0.001 {
		return Crop{}, fmt.Errorf("crop must use 64:3 ratio")
	}
	return c, nil
}

// Bilinear samples use premultiplied channels, avoiding coloured transparent edges.
func scaleInto(dst *image.RGBA, src image.Image, c Crop, rect image.Rectangle) {
	bounds := src.Bounds()
	for y := rect.Min.Y; y < rect.Max.Y; y++ {
		sy := c.Y + (float64(y-rect.Min.Y)+0.5)*c.H/float64(rect.Dy()) - 0.5
		sy = math.Max(c.Y, math.Min(c.Y+c.H-1, sy))
		y0 := int(math.Floor(sy))
		fy := sy - float64(y0)
		y1 := min(y0+1, bounds.Max.Y-1)
		for x := rect.Min.X; x < rect.Max.X; x++ {
			sx := c.X + (float64(x-rect.Min.X)+0.5)*c.W/float64(rect.Dx()) - 0.5
			sx = math.Max(c.X, math.Min(c.X+c.W-1, sx))
			x0 := int(math.Floor(sx))
			fx := sx - float64(x0)
			x1 := min(x0+1, bounds.Max.X-1)
			coords := [][2]int{{x0, y0}, {x1, y0}, {x0, y1}, {x1, y1}}
			weights := []float64{(1 - fx) * (1 - fy), fx * (1 - fy), (1 - fx) * fy, fx * fy}
			var v [4]float64
			for i, p := range coords {
				r, g, b, a := src.At(p[0], p[1]).RGBA()
				for k, n := range []uint32{r, g, b, a} {
					v[k] += float64(n) * weights[i]
				}
			}
			dst.SetRGBA(x, y, color.RGBA{uint8(math.Round(v[0] / 257)), uint8(math.Round(v[1] / 257)), uint8(math.Round(v[2] / 257)), uint8(math.Round(v[3] / 257))})
		}
	}
}
func transform(src image.Image, r Request, c Crop, bg color.RGBA) *image.RGBA {
	dst := image.NewRGBA(image.Rect(0, 0, bannerWidth, bannerHeight))
	if r.Mode == "fit" {
		draw.Draw(dst, dst.Bounds(), &image.Uniform{bg}, image.Point{}, draw.Src)
		ratio := math.Min(float64(bannerWidth)/c.W, float64(bannerHeight)/c.H)
		w := max(1, int(math.Round(c.W*ratio)))
		h := max(1, int(math.Round(c.H*ratio)))
		rect := image.Rect((bannerWidth-w)/2, (bannerHeight-h)/2, (bannerWidth-w)/2+w, (bannerHeight-h)/2+h)
		tmp := image.NewRGBA(dst.Bounds())
		scaleInto(tmp, src, c, rect)
		draw.Draw(dst, rect, tmp, rect.Min, draw.Over)
	} else {
		scaleInto(dst, src, c, dst.Bounds())
	}
	return dst
}

func Process(raw []byte, r Request) (map[string][]byte, Result, error) {
	result := Result{Width: bannerWidth, Height: bannerHeight, Outputs: map[string]FileInfo{}}
	files := map[string][]byte{}
	if len(raw) == 0 || len(raw) > MaxBytes {
		return nil, result, fmt.Errorf("input must be at most 8 MiB")
	}
	bg, err := background(r.Background)
	if err != nil {
		return nil, result, err
	}
	var a *Animation
	var static image.Image
	if bytes.HasPrefix(raw, signature) {
		a, err = parsePNG(raw)
		if err != nil {
			return nil, result, err
		}
		result.InputFormat = "PNG"
	} else if len(raw) > 2 && raw[0] == 255 && raw[1] == 216 {
		conf, e := jpeg.DecodeConfig(bytes.NewReader(raw))
		if e != nil {
			return nil, result, e
		}
		if e = validDimensions(conf.Width, conf.Height); e != nil {
			return nil, result, e
		}
		static, err = jpeg.Decode(bytes.NewReader(raw))
		if err != nil {
			return nil, result, err
		}
		a = &Animation{Width: conf.Width, Height: conf.Height, Frames: []Frame{{C: Control{W: uint32(conf.Width), H: uint32(conf.Height)}}}}
		result.InputFormat = "JPEG"
	} else {
		return nil, result, fmt.Errorf("only PNG/APNG and JPEG are supported")
	}
	result.SourceWidth = a.Width
	result.SourceHeight = a.Height
	c, err := cropFor(r, a.Width, a.Height)
	if err != nil {
		return nil, result, err
	}
	result.Frames = len(a.Frames)
	result.Animated = a.Animated
	result.Plays = a.Plays
	// Validate even the fallback image when it is not one of the animation frames.
	if a.Header != nil {
		if _, err = a.decodeFrame(Control{W: uint32(a.Width), H: uint32(a.Height)}, a.Default); err != nil {
			return nil, result, err
		}
	}
	canvas := image.NewRGBA(image.Rect(0, 0, a.Width, a.Height))
	var output bytes.Buffer
	var source bytes.Buffer
	var seq uint32
	if a.Animated {
		output.Write(signature)
		h := []byte{0, 0, 7, 128, 0, 0, 0, 90, 8, 6, 0, 0, 0}
		if err = appendChunk(&output, "IHDR", h); err != nil {
			return nil, result, err
		}
		act := make([]byte, 8)
		put32(act, uint32(len(a.Frames)))
		put32(act[4:], a.Plays)
		_ = appendChunk(&output, "acTL", act)
	}
	if r.Mode == "inspect" && a.Animated {
		source.Write(signature)
		h := []byte{0, 0, 0, 0, 0, 0, 0, 0, 8, 6, 0, 0, 0}
		put32(h, uint32(a.Width))
		put32(h[4:], uint32(a.Height))
		if err = appendChunk(&source, "IHDR", h); err != nil {
			return nil, result, err
		}
		act := make([]byte, 8)
		put32(act, uint32(len(a.Frames)))
		put32(act[4:], a.Plays)
		if err = appendChunk(&source, "acTL", act); err != nil {
			return nil, result, err
		}
	}
	for i, f := range a.Frames {
		var img image.Image = static
		if img == nil {
			img, err = a.decodeFrame(f.C, f.Data)
			if err != nil {
				return nil, result, fmt.Errorf("frame %d: %w", i, err)
			}
		}
		var saved *image.RGBA
		if f.C.Dispose == 2 {
			saved = image.NewRGBA(canvas.Bounds())
			copy(saved.Pix, canvas.Pix)
		}
		rect := image.Rect(int(f.C.X), int(f.C.Y), int(f.C.X+f.C.W), int(f.C.Y+f.C.H))
		op := draw.Src
		if f.C.Blend == 1 {
			op = draw.Over
		}
		draw.Draw(canvas, rect, img, img.Bounds().Min, op)
		if r.Mode == "inspect" && !a.Animated && a.Width*a.Height > 1920*1024 {
			// A compressed upload can expand beyond the output ceiling when
			// re-encoded as RGBA. Only the crop UI needs a reduced image.
			scale := math.Min(1920/float64(a.Width), 1024/float64(a.Height))
			w := max(1, int(math.Round(scale*float64(a.Width))))
			h := max(1, int(math.Round(scale*float64(a.Height))))
			preview := image.NewRGBA(image.Rect(0, 0, w, h))
			scaleInto(preview, canvas, Crop{0, 0, float64(a.Width), float64(a.Height)}, preview.Bounds())
			files["first.png"], err = encodePNG(preview)
			if err != nil {
				return nil, result, err
			}
			// Never serve or publish this file. Decode it again for the crop.
			files["source.bin"] = raw
		} else if r.Mode == "inspect" {
			enc, e := encodePNG(canvas)
			if e != nil {
				return nil, result, e
			}
			if i == 0 {
				files["first.png"] = enc
			}
			if !a.Animated {
				files["source.png"] = enc
			} else {
				ctl := make([]byte, 26)
				put32(ctl, uint32(i*2))
				if i > 0 {
					put32(ctl, uint32(i*2-1))
				}
				put32(ctl[4:], uint32(a.Width))
				put32(ctl[8:], uint32(a.Height))
				binary.BigEndian.PutUint16(ctl[20:], f.C.Num)
				binary.BigEndian.PutUint16(ctl[22:], f.C.Den)
				if e = appendChunk(&source, "fcTL", ctl); e != nil {
					return nil, result, e
				}
				data, e := rgbaStream(canvas)
				if e != nil {
					return nil, result, e
				}
				if i == 0 {
					e = appendChunk(&source, "IDAT", data)
				} else {
					fd := make([]byte, 4, len(data)+4)
					put32(fd, uint32(i*2))
					fd = append(fd, data...)
					e = appendChunk(&source, "fdAT", fd)
				}
				if e != nil {
					return nil, result, e
				}
			}
		}
		renderRequest := r
		renderCrop := c
		if r.Mode == "inspect" {
			renderRequest.Mode = "fit"
			renderCrop = Crop{0, 0, float64(a.Width), float64(a.Height)}
		}
		banner := transform(canvas, renderRequest, renderCrop, bg)
		encoded, e := encodePNG(banner)
		if e != nil {
			return nil, result, e
		}
		if i == 0 {
			files["still.png"] = encoded
			thumb := image.NewRGBA(image.Rect(0, 0, 640, 30))
			scaleInto(thumb, banner, Crop{0, 0, bannerWidth, bannerHeight}, thumb.Bounds())
			files["thumbnail.png"], err = encodePNG(thumb)
			if err != nil {
				return nil, result, err
			}
		}
		den := f.C.Den
		if den == 0 {
			den = 100
		}
		result.Delays = append(result.Delays, Delay{f.C.Num, den})
		result.DurationMS += 1000 * float64(f.C.Num) / float64(den)
		if a.Animated {
			ctl := make([]byte, 26)
			put32(ctl, seq)
			seq++
			put32(ctl[4:], bannerWidth)
			put32(ctl[8:], bannerHeight)
			binary.BigEndian.PutUint16(ctl[20:], f.C.Num)
			binary.BigEndian.PutUint16(ctl[22:], f.C.Den)
			if err = appendChunk(&output, "fcTL", ctl); err != nil {
				return nil, result, err
			}
			data, e := rgbaStream(banner)
			if e != nil {
				return nil, result, e
			}
			if i == 0 {
				err = appendChunk(&output, "IDAT", data)
			} else {
				fd := make([]byte, 4, len(data)+4)
				put32(fd, seq)
				seq++
				fd = append(fd, data...)
				err = appendChunk(&output, "fdAT", fd)
			}
			if err != nil {
				return nil, result, err
			}
		} else {
			files["image.png"] = encoded
		}
		switch f.C.Dispose {
		case 1:
			draw.Draw(canvas, rect, image.Transparent, image.Point{}, draw.Src)
		case 2:
			if i == 0 {
				draw.Draw(canvas, rect, image.Transparent, image.Point{}, draw.Src)
			} else {
				copy(canvas.Pix, saved.Pix)
			}
		}
	}
	if a.Animated {
		if err = appendChunk(&output, "IEND", nil); err != nil {
			return nil, result, err
		}
		files["image.png"] = output.Bytes()
	}
	if r.Mode == "inspect" && a.Animated {
		if err = appendChunk(&source, "IEND", nil); err != nil {
			return nil, result, err
		}
		files["source.png"] = source.Bytes()
	}
	return files, result, nil
}
