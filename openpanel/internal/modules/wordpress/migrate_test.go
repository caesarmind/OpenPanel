package wordpress

import (
	"archive/zip"
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"net"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestParseSourceURL(t *testing.T) {
	good := map[string]string{
		"example.com":                  "https://example.com",
		" https://Example.com/ ":       "https://example.com",
		"http://example.com/blog/":     "http://example.com/blog",
		"https://www.example.com:8443": "https://www.example.com:8443",
		"https://example.com/?x=1#a":   "https://example.com",
		"http://203.0.113.5/wp":        "http://203.0.113.5/wp",
	}
	for in, want := range good {
		u, err := parseSourceURL(in)
		if err != nil || u.String() != want {
			t.Errorf("%q: got %v, %v want %s", in, u, err, want)
		}
	}
	for _, in := range []string{"", "ftp://example.com", "https://user:pw@example.com", "https://exa mple.com", "https://-bad.com", "https://example.com:99999", "javascript:alert(1)", "https://localhost"} {
		if u, err := parseSourceURL(in); err == nil {
			t.Errorf("%q should be refused, got %v", in, u)
		}
	}
}

func TestMigratePins(t *testing.T) {
	defer func(old func(context.Context, string, string) ([]net.IP, error)) { migrateLookupIP = old }(migrateLookupIP)
	table := map[string][]net.IP{
		"example.com":       {net.ParseIP("2606:4700::1111"), net.ParseIP("93.184.216.34")},
		"www.example.com":   {net.ParseIP("93.184.216.35")},
		"internal.test":     {net.ParseIP("10.0.0.5")},
		"www.internal.test": {net.ParseIP("93.184.216.36")},
	}
	migrateLookupIP = func(_ context.Context, _ string, h string) ([]net.IP, error) {
		if ips, ok := table[h]; ok {
			return ips, nil
		}
		return nil, errors.New("no such host")
	}
	pins, err := migratePins(context.Background(), "example.com", false)
	if err != nil || pins["example.com"] != "93.184.216.34" || pins["www.example.com"] != "93.184.216.35" {
		t.Errorf("got %v, %v", pins, err)
	}
	// an unresolvable www twin is fine
	table["solo.com"] = []net.IP{net.ParseIP("93.184.216.40")}
	if pins, err := migratePins(context.Background(), "solo.com", false); err != nil || len(pins) != 1 {
		t.Errorf("solo: %v, %v", pins, err)
	}
	if _, err := migratePins(context.Background(), "internal.test", false); err == nil {
		t.Error("a private address must be refused")
	}
	if pins, err := migratePins(context.Background(), "internal.test", true); err != nil || pins["internal.test"] != "10.0.0.5" {
		t.Errorf("allow private: %v, %v", pins, err)
	}
	// a private www twin is dropped, not pinned
	table["www.example.org"] = []net.IP{net.ParseIP("127.0.0.1")}
	table["example.org"] = []net.IP{net.ParseIP("93.184.216.50")}
	if pins, err := migratePins(context.Background(), "example.org", false); err != nil || len(pins) != 1 {
		t.Errorf("private twin: %v, %v", pins, err)
	}
	if _, err := migratePins(context.Background(), "127.0.0.1", false); err == nil {
		t.Error("a loopback IP must be refused")
	}
}

func TestBuildAgentZip(t *testing.T) {
	exp := time.Date(2026, 12, 12, 10, 0, 0, 0, time.UTC)
	data, err := buildAgentZip("abc123", exp)
	if err != nil {
		t.Fatal(err)
	}
	zr, err := zip.NewReader(bytes.NewReader(data), int64(len(data)))
	if err != nil {
		t.Fatal(err)
	}
	var src string
	for _, f := range zr.File {
		if f.Name == migrateAgentFile {
			rc, _ := f.Open()
			b, _ := io.ReadAll(rc)
			rc.Close()
			src = string(b)
		}
	}
	sum := sha256.Sum256([]byte("abc123"))
	if !strings.Contains(src, "define('OPM_HASH', '"+hex.EncodeToString(sum[:])+"')") || !strings.Contains(src, "define('OPM_EXPIRES', 1797069600)") || !strings.Contains(src, "12 December 2026") {
		t.Errorf("placeholders not filled in:\n%.600s", src)
	}
	if strings.Contains(src, "__TOKEN_HASH__") || strings.Contains(src, "__EXPIRES") || strings.Contains(src, "abc123") {
		t.Error("the zip must carry the hash only")
	}
}

func TestMigrateAlive(t *testing.T) {
	now := time.Unix(10000, 0)
	cases := []struct {
		st   migrateState
		want bool
	}{
		{migrateState{Status: "running", Heartbeat: 9950}, true},
		{migrateState{Status: "running", Heartbeat: 9800}, false},
		{migrateState{Status: "running", Step: "finalize", Heartbeat: 9800}, true},
		{migrateState{Status: "failed", Heartbeat: 9999}, false},
	}
	for i, c := range cases {
		if got := migrateAlive(c.st, now); got != c.want {
			t.Errorf("case %d: got %v", i, got)
		}
	}
	if id := newMigrateID(); !migrateIDRE.MatchString(id) {
		t.Errorf("new id %q doesn't match the id check", id)
	}
	for _, bad := range []string{"../x", "20261205-101010-abcdeg", ""} {
		if migrateIDRE.MatchString(bad) {
			t.Errorf("%q passed the id check", bad)
		}
	}
}

func TestMigrateReplacePairs(t *testing.T) {
	got, err := migrateReplacePairs("cdn.old.com => cdn.new.com\r\n\n  /home/old/public_html=>/var/www/html/example.com \nsame => same\n")
	if err != nil || len(got) != 2 || got[0] != [2]string{"cdn.old.com", "cdn.new.com"} || got[1] != [2]string{"/home/old/public_html", "/var/www/html/example.com"} {
		t.Fatalf("got %v, %v", got, err)
	}
	if got, err := migrateReplacePairs("  \n"); err != nil || len(got) != 0 {
		t.Errorf("empty input: %v, %v", got, err)
	}
	for _, bad := range []string{"abc => x", "no arrow here", strings.Repeat("a", 501) + " => b", strings.Repeat("aaaa=>b\n", 11)} {
		if _, err := migrateReplacePairs(bad); err == nil {
			t.Errorf("%q was accepted", bad)
		}
	}
	// one that only deletes text is fine
	if got, err := migrateReplacePairs("?ver=1.2 =>"); err != nil || len(got) != 1 || got[0][1] != "" {
		t.Errorf("delete pair: %v, %v", got, err)
	}
}

func TestMigrateHoldPath(t *testing.T) {
	host, ok := migrateHoldPath("ctx", "/var/www/html/example.com/wp-content/mu-plugins/openpanel-hold-cron.php")
	if !ok || !strings.HasSuffix(filepath.ToSlash(host), "/ctx_html_data/_data/example.com/wp-content/mu-plugins/openpanel-hold-cron.php") {
		t.Errorf("got %q, %v", host, ok)
	}
	for _, bad := range []string{
		"",
		"/var/www/html/example.com/wp-content/mu-plugins/other.php",
		"/var/www/html/../etc/mu-plugins/openpanel-hold-cron.php",
		"/etc/mu-plugins/openpanel-hold-cron.php",
		"/var/www/html/example.com/wp-content/openpanel-hold-cron.php",
		"/var/www/html/x//mu-plugins/openpanel-hold-cron.php",
	} {
		if _, ok := migrateHoldPath("ctx", bad); ok {
			t.Errorf("%q was accepted", bad)
		}
	}
}

func TestMigrateFileURL(t *testing.T) {
	if got, err := migrateFileURL(" https://example.com/backup.zip?key=1 "); err != nil || got != "https://example.com/backup.zip?key=1" {
		t.Errorf("got %q, %v", got, err)
	}
	for _, bad := range []string{"", "ftp://example.com/a.zip", "file:///etc/passwd", "https:///nohost", "https://example.com/a b.zip"} {
		if _, err := migrateFileURL(bad); err == nil {
			t.Errorf("%q was accepted", bad)
		}
	}
}
