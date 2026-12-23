// GPL-3.0
// GUI Plus external address check. The caller resolves the approved service before entering
// the selected network namespace. No user-supplied URL, DNS or proxies here.
package main

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"mime"
	"net"
	"net/http"
	"net/http/httptrace"
	"net/netip"
	"os"
	"regexp"
	"strings"
	"sync/atomic"
	"syscall"
	"time"
	"unicode"
	"unicode/utf8"
)

const (
	service   = "ipinfo.io"
	alternate = "api.ipify.org"
	maxBody   = 16 << 10
	timeout   = 7 * time.Second
)

type report struct {
	V4Error  string  `json:"v4Error,omitempty"`
	V6Error  string  `json:"v6Error,omitempty"`
	V4       *string `json:"v4"`
	V6       *string `json:"v6"`
	Country  string  `json:"country"`
	Provider string  `json:"provider"`
	Ms       int64   `json:"ms"`
}

type result struct{ ip, country, provider, failure string }

// Global unicast includes documentation, special use and shared address space.
// Reject these both as dial destinations and as purported public results.
var special = []netip.Prefix{
	netip.MustParsePrefix("0.0.0.0/8"), netip.PrefixFrom(netip.AddrFrom4([4]byte{100, 64, 0, 0}), 10),
	netip.MustParsePrefix("192.0.0.0/24"), netip.MustParsePrefix("192.0.2.0/24"),
	netip.MustParsePrefix("192.88.99.0/24"), netip.MustParsePrefix("198.18.0.0/15"),
	netip.MustParsePrefix("198.51.100.0/24"), netip.MustParsePrefix("203.0.113.0/24"),
	netip.MustParsePrefix("240.0.0.0/4"), netip.MustParsePrefix("2001::/23"),
	netip.MustParsePrefix("2001:db8::/32"), netip.MustParsePrefix("2002::/16"),
	netip.MustParsePrefix("3fff::/20"),
}
var global6 = netip.MustParsePrefix("2000::/3")

func public(raw string, v6 bool) (netip.Addr, bool) {
	a, err := netip.ParseAddr(raw)
	if err != nil || a.Zone() != "" || a.Is6() != v6 || a.Is4In6() || !a.IsGlobalUnicast() || a.IsPrivate() || (v6 && !global6.Contains(a)) {
		return netip.Addr{}, false
	}
	for _, block := range special {
		if block.Contains(a) {
			return netip.Addr{}, false
		}
	}
	return a, true
}

// Read a single JSON object. Never relay a response body or remote error text.
func parse(body io.Reader, v6 bool) result {
	raw, err := io.ReadAll(io.LimitReader(body, maxBody+1))
	if err != nil || len(raw) > maxBody || !utf8.Valid(raw) {
		return result{}
	}
	d := json.NewDecoder(bytes.NewReader(raw))
	if first, err := d.Token(); err != nil || first != json.Delim('{') {
		return result{}
	}
	seen := make(map[string]bool)
	var r result
	for d.More() {
		k, err := d.Token()
		key, ok := k.(string)
		if err != nil || !ok || seen[key] {
			return result{}
		}
		seen[key] = true
		var field json.RawMessage
		if d.Decode(&field) != nil {
			return result{}
		}
		var target *string
		switch key {
		case "ip":
			target = &r.ip
		case "country":
			target = &r.country
		case "org":
			target = &r.provider
		case "error", "bogon":
			return result{}
		default:
			continue
		}
		if len(field) == 0 || field[0] != '"' || json.Unmarshal(field, target) != nil {
			return result{}
		}
	}
	if last, err := d.Token(); err != nil || last != json.Delim('}') {
		return result{}
	}
	if _, err := d.Token(); err != io.EOF {
		return result{}
	}
	a, ok := public(r.ip, v6)
	if !ok {
		return result{}
	}
	r.ip = a.String()
	if len(r.country) != 2 || strings.Trim(r.country, "ABCDEFGHIJKLMNOPQRSTUVWXYZ") != "" {
		r.country = ""
	}
	if len(r.provider) > 160 || strings.IndexFunc(r.provider, func(c rune) bool { return !unicode.IsPrint(c) || strings.ContainsRune("<>`", c) }) >= 0 {
		r.provider = ""
	}
	r.provider = strings.TrimSpace(r.provider)
	return r
}

type dialer func(context.Context, string, string) (net.Conn, error)

// Only these locally generated codes cross the process boundary. A dial or
// transport error can contain the caller’s address, URL or server response.
func dialFailure(err error) string {
	switch {
	case errors.Is(err, syscall.ECONNREFUSED):
		return "refused"
	case errors.Is(err, syscall.ENETUNREACH), errors.Is(err, syscall.EHOSTUNREACH):
		return "unreachable"
	case errors.Is(err, context.DeadlineExceeded), os.IsTimeout(err):
		return "tcpTimeout"
	}
	return "tcp"
}
func lookup(ctx context.Context, roots *x509.CertPool, pin netip.Addr, dial dialer, ipify bool) result {
	host, path, content := service, "/json", "application/json"
	if ipify {
		if pin.Is6() {
			return result{failure: "invalid"}
		}
		host, path, content = alternate, "/", "text/plain"
	}
	network := "tcp4"
	if pin.Is6() {
		network = "tcp6"
	}
	var called atomic.Bool
	var failure atomic.Value
	failure.Store("tcpTimeout")
	trace := &httptrace.ClientTrace{
		TLSHandshakeStart: func() { failure.Store("tls") },
		TLSHandshakeDone: func(_ tls.ConnectionState, err error) {
			if err == nil {
				failure.Store("response")
			}
		},
	}
	tr := &http.Transport{DisableCompression: true, DisableKeepAlives: true, MaxResponseHeaderBytes: maxBody,
		TLSClientConfig: &tls.Config{RootCAs: roots, ServerName: host, MinVersion: tls.VersionTLS12},
		DialContext: func(_ context.Context, _, addr string) (net.Conn, error) {
			if addr != host+":443" || called.Swap(true) {
				return nil, errors.New("unexpected request")
			}
			c, err := dial(ctx, network, net.JoinHostPort(pin.String(), "443"))
			if err != nil {
				failure.Store(dialFailure(err))
			}
			return c, err
		},
	}
	defer tr.CloseIdleConnections()
	req, err := http.NewRequestWithContext(httptrace.WithClientTrace(ctx, trace), http.MethodGet, "https://"+host+path, nil)
	if err != nil {
		return result{failure: "invalid"}
	}
	req.Header.Set("Accept", content)
	req.Header.Set("User-Agent", "GUI Plus")
	// RoundTrip issues exactly one request and never follows redirects.
	resp, err := tr.RoundTrip(req)
	if err != nil {
		code := failure.Load().(string)
		if code == "response" && ctx.Err() != nil {
			code = "responseTimeout"
		}
		return result{failure: code}
	}
	defer resp.Body.Close()
	switch resp.StatusCode {
	case http.StatusForbidden:
		return result{failure: "forbidden"}
	case http.StatusTooManyRequests:
		return result{failure: "limited"}
	case http.StatusOK:
	default:
		return result{failure: "http"}
	}
	mt, _, err := mime.ParseMediaType(resp.Header.Get("Content-Type"))
	if err != nil || mt != content || resp.ContentLength > maxBody || resp.Header.Get("Content-Encoding") != "" {
		return result{failure: "invalid"}
	}
	var r result
	if ipify {
		raw, e := io.ReadAll(io.LimitReader(resp.Body, 33))
		if e == nil && len(raw) <= 32 {
			if a, ok := public(strings.TrimSpace(string(raw)), false); ok {
				r.ip = a.String()
			}
		}
	} else {
		r = parse(resp.Body, pin.Is6())
	}
	if r.ip == "" {
		r.failure = "invalid"
		if ctx.Err() != nil {
			r.failure = "responseTimeout"
		}
	}
	return r
}

type options struct {
	pins              []netip.Addr
	path, namespace   string
	await, ipify, vpn bool
}

var netNS = regexp.MustCompile(`^net:\[[1-9][0-9]{0,19}\]$`)

func arguments(args []string) (options, bool) {
	var opts options
	seen := map[string]bool{}
	for len(args) > 0 {
		key := args[0]
		args = args[1:]
		if seen[key] {
			return options{}, false
		}
		seen[key] = true
		if key == "-vpn" {
			opts.vpn = true
			continue
		}
		if key == "-await" {
			opts.await = true
			continue
		}
		if len(args) == 0 {
			return options{}, false
		}
		value := args[0]
		args = args[1:]
		switch key {
		case "-v4", "-v6":
			if value == "" {
				continue
			}
			a, ok := public(value, key == "-v6")
			if !ok {
				return options{}, false
			}
			opts.pins = append(opts.pins, a)
		case "-service":
			if value != "ipify" && value != "ipinfo" {
				return options{}, false
			}
			opts.ipify = value == "ipify"
		case "-ca":
			if value != "/etc/ssl/certs/ca-certificates.crt" && value != "/etc/ssl/cert.pem" && value != "/gp-ca.pem" {
				return options{}, false
			}
			opts.path = value
		case "-expect-net":
			if !netNS.MatchString(value) {
				return options{}, false
			}
			opts.namespace = value
		default:
			return options{}, false
		}
	}
	if opts.vpn && !opts.await {
		return options{}, false
	}
	if (opts.ipify || opts.vpn) && (len(opts.pins) != 1 || !opts.pins[0].Is4()) {
		return options{}, false
	}
	return opts, len(opts.pins) > 0 && opts.path != ""
}

// The parent sends the release line only after its final attachment check.
// Read from stdin, never from a Docker label or a browser-provided address.
func release(reader io.Reader, limit time.Duration, vpn bool) (netip.Addr, bool) {
	ch := make(chan string, 1)
	go func() {
		// A line may end before EOF on an attached Docker stdin stream.
		var line [20]byte
		for i := range line {
			if _, err := io.ReadFull(reader, line[i:i+1]); err != nil {
				break
			}
			if line[i] == '\n' {
				ch <- string(line[:i])
				return
			}
		}
		ch <- ""
	}()
	select {
	case line := <-ch:
		if !vpn {
			return netip.Addr{}, line == "GO"
		}
		raw, ok := strings.CutPrefix(line, "GO ")
		if !ok {
			return netip.Addr{}, false
		}
		ip, err := netip.ParseAddr(raw)
		if err != nil || !ip.Is4() {
			return netip.Addr{}, false
		}
		octets := ip.As4()
		return ip, octets[0] == 172 && octets[1] == 31 && octets[2] >= 200 && octets[2] <= 252 && octets[3] > 1 && octets[3] < 255
	case <-time.After(limit):
		return netip.Addr{}, false
	}
}

// Binding the socket also prevents a removed address from silently falling
// back to an unrelated interface. Reject stale addresses even with nonlocal bind.
func boundDialer(source netip.Addr, addresses func() ([]net.Addr, error)) (net.Dialer, bool) {
	if !source.IsValid() {
		return net.Dialer{}, true
	}
	list, err := addresses()
	if err != nil {
		return net.Dialer{}, false
	}
	for _, entry := range list {
		if a, ok := entry.(*net.IPNet); ok && a.IP.Equal(net.IP(source.AsSlice())) {
			return net.Dialer{LocalAddr: &net.TCPAddr{IP: net.IP(source.AsSlice())}}, true
		}
	}
	return net.Dialer{}, false
}

func probe(ctx context.Context, pins []netip.Addr, roots *x509.CertPool, dial dialer, ipify bool) (out report) {
	type answer struct {
		six bool
		result
	}
	answers := make(chan answer, len(pins))
	for _, pin := range pins {
		go func() { answers <- answer{pin.Is6(), lookup(ctx, roots, pin, dial, ipify)} }()
	}
	// Each request has the same hard context deadline. Read each final status
	// even on timeout rather than discarding where the check stopped.
	for range pins {
		r := <-answers
		if r.six {
			out.V6Error = r.failure
		} else {
			out.V4Error = r.failure
		}
		if r.ip == "" {
			continue
		}
		if !r.six || out.V4 == nil {
			out.Country = r.country
			out.Provider = r.provider
		}
		if r.six {
			out.V6 = &r.ip
		} else {
			out.V4 = &r.ip
		}
	}
	return
}
func run(args []string) (report, int) {
	opts, ok := arguments(args)
	if !ok {
		return report{}, 2
	}
	var source netip.Addr
	if opts.await {
		source, ok = release(os.Stdin, 12*time.Second, opts.vpn)
		if !ok {
			return report{}, 2
		}
	}
	if opts.namespace != "" {
		actual, err := os.Readlink("/proc/self/ns/net")
		if err != nil || actual != opts.namespace {
			return report{}, 2
		}
	}
	start := time.Now()
	ctx, cancel := context.WithTimeout(context.Background(), timeout)
	defer cancel()
	file, err := os.Open(opts.path)
	if err != nil {
		return report{}, 2
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil || !info.Mode().IsRegular() || info.Size() > 4<<20 {
		return report{}, 2
	}
	pem, err := io.ReadAll(io.LimitReader(file, 4<<20))
	roots := x509.NewCertPool()
	if err != nil || !roots.AppendCertsFromPEM(pem) {
		return report{}, 2
	}
	dial, ok := boundDialer(source, net.InterfaceAddrs)
	if !ok {
		return report{}, 2
	}
	out := probe(ctx, opts.pins, roots, dial.DialContext, opts.ipify)
	out.Ms = time.Since(start).Milliseconds()
	if out.V4 == nil && out.V6 == nil {
		return out, 1
	}
	return out, 0
}
func main() {
	out, status := run(os.Args[1:])
	raw, _ := json.Marshal(out)
	fmt.Println(string(raw))
	os.Exit(status)
}
