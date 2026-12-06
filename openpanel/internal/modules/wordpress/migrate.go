package wordpress

import (
	"archive/zip"
	"bytes"
	"context"
	"crypto/rand"
	"crypto/sha256"
	_ "embed"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	appctx "gist.github.com/stefanpejcic/openpanel/internal/app"
	"gist.github.com/stefanpejcic/openpanel/internal/auth"
	"gist.github.com/stefanpejcic/openpanel/internal/core/appkit"
	"gist.github.com/stefanpejcic/openpanel/internal/core/logger"
	"gist.github.com/stefanpejcic/openpanel/internal/core/mysqlmanager"
	"gist.github.com/stefanpejcic/openpanel/internal/core/paths"
	"gist.github.com/stefanpejcic/openpanel/internal/core/podmanmanager"
	"gist.github.com/stefanpejcic/openpanel/internal/core/reqip"
	"gist.github.com/stefanpejcic/openpanel/internal/core/safenet"
	"gist.github.com/stefanpejcic/openpanel/internal/core/tenantfs"
	"gist.github.com/stefanpejcic/openpanel/internal/core/webserver"
	"gist.github.com/stefanpejcic/openpanel/internal/modules/dashboard"
	"gist.github.com/stefanpejcic/openpanel/internal/modules/docker"
	"gist.github.com/stefanpejcic/openpanel/internal/modules/mysql"
	"gist.github.com/stefanpejcic/openpanel/internal/web"
)

//go:embed migrate_assets/agent.php
var migrateAgentPHP string

//go:embed migrate_assets/worker.php
var migrateWorkerPHP []byte

const (
	migrateDirName      = ".openpanel-migrate"
	migrateContainerDir = "/var/www/html/" + migrateDirName
	migrateAgentTTL     = 7 * 24 * time.Hour
	migrateAgentFile    = "openpanel-migrate/openpanel-migrate.php"
)

var (
	migrateIDRE     = regexp.MustCompile(`^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$`)
	migrateHostRE   = regexp.MustCompile(`^(?i)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$`)
	migrateLookupIP = net.DefaultResolver.LookupIP
	migrateAdminRE  = regexp.MustCompile(`^[A-Za-z0-9._@-]{1,60}$`)
	migrateEmailRE  = regexp.MustCompile(`^[^\s@<>"']{1,64}@[A-Za-z0-9.-]{1,190}\.[A-Za-z]{2,}$`)
)

type migrateDB struct {
	Name string `json:"name"`
	User string `json:"user"`
	Pass string `json:"pass"`
	Host string `json:"host"`
}

// migrateJob is job.json, what the worker reads; it sits in the account's own files, so anything the panel acts on is checked again
type migrateJob struct {
	ID        string            `json:"id"`
	SourceURL string            `json:"source_url"`
	Pins      map[string]string `json:"pins"`
	Ports     []int             `json:"ports"`
	Mode      string            `json:"mode"`
	AdminUser string            `json:"admin_user"`
	Token     string            `json:"token"`
	Insecure  bool              `json:"insecure"`
	TryHTTP   bool              `json:"try_http"`
	// AuthUser is for an old site behind HTTP basic auth, the password is in the job folder's auth file
	AuthUser    string `json:"auth_user,omitempty"`
	Slow        bool   `json:"slow,omitempty"`
	Maintenance bool   `json:"maintenance,omitempty"`
	// QuotaFree and InodesFree are what the plan still allows, -1 when there's no quota
	QuotaFree  int64 `json:"quota_free"`
	InodesFree int64 `json:"inodes_free"`
	// Patience is how many seconds the worker keeps waiting on an old host that throttles or went quiet
	Patience int       `json:"patience"`
	Domain   string    `json:"domain"`
	DomainID int       `json:"domain_id"`
	Subdir   string    `json:"subdir"`
	Docroot  string    `json:"docroot"`
	DB       migrateDB `json:"db"`
	Expires  int64     `json:"expires"`
	Created  int64     `json:"created"`
	// Source is "" for a live site, "wxr" for a Tools > Export file, "archive" for a backup; File is a path in the container, FileURL a link to download
	Source     string `json:"source,omitempty"`
	File       string `json:"file,omitempty"`
	FileURL    string `json:"file_url,omitempty"`
	AdminEmail string `json:"admin_email,omitempty"`
	// Replace is extra find and replace pairs, run like the address change
	Replace [][2]string `json:"replace,omitempty"`
	// Subsite picks the site of a multisite network to move, by address or number
	Subsite string `json:"subsite,omitempty"`
}

// migrateState is the part of the worker's state.json the panel shows
type migrateState struct {
	Status    string `json:"status"`
	Step      string `json:"step"`
	Message   string `json:"message"`
	Error     string `json:"error"`
	Heartbeat int64  `json:"heartbeat"`
	Waiting   string `json:"waiting"`
	// Diag is why the run stopped and what the user can pick next, written by the worker
	Diag  json.RawMessage `json:"diag"`
	Notes []string        `json:"notes"`
	Pace  struct {
		Level int `json:"level"`
		Pause int `json:"pause"`
	} `json:"pace"`
	AgentOK      bool  `json:"agent_ok"`
	AgentRemoved *bool `json:"agent_removed"`
	Info         *struct {
		WP         string `json:"wp"`
		PHP        string `json:"php"`
		Home       string `json:"home"`
		AdminEmail string `json:"admin_email"`
	} `json:"info"`
	DB struct {
		Tables []json.RawMessage `json:"tables"`
		I      int               `json:"i"`
		Rows   int64             `json:"rows"`
		Done   bool              `json:"done"`
	} `json:"db"`
	Files struct {
		Listed    bool     `json:"listed"`
		Count     int64    `json:"count"`
		Bytes     int64    `json:"bytes"`
		DoneCount int64    `json:"done_count"`
		DoneBytes int64    `json:"done_bytes"`
		Links     int      `json:"links"`
		Missing   int      `json:"missing"`
		Nested    []string `json:"nested"`
		Done      bool     `json:"done"`
	} `json:"files"`
	URLFrom string `json:"url_from"`
	URLTo   string `json:"url_to"`
	// Finalized means the site is in place, so a stop or cancel from here on must leave it alone
	Finalized bool   `json:"finalized"`
	AgentKept bool   `json:"agent_kept"`
	Hold      string `json:"hold"`
	// ContentRel is where wp-content ended up under the docroot, wp/wp-content when WordPress sits in its own folder
	ContentRel string `json:"content_rel"`
	Sync       *struct {
		Phase  string   `json:"phase"`
		N      int      `json:"n"`
		Last   int64    `json:"last"`
		Tables []string `json:"tables"`
		Files  int      `json:"files"`
		Gone   int      `json:"gone"`
	} `json:"sync"`
}

type migrateErr struct {
	code int
	msg  string
}

func (e *migrateErr) Error() string { return e.msg }

func migrateUserErr(msg string) error { return &migrateErr{http.StatusBadRequest, msg} }

func writeMigrateError(w http.ResponseWriter, err error) {
	var me *migrateErr
	if errors.As(err, &me) {
		web.WriteJSON(w, me.code, map[string]string{"error": me.msg})
		return
	}
	web.WriteJSON(w, http.StatusInternalServerError, map[string]string{"error": err.Error()})
}

func htmlVolume(userContext string) string {
	return "/home/" + userContext + "/docker-data/volumes/" + userContext + "_html_data/_data"
}

func migrateRoot(userContext string) string {
	return filepath.Join(htmlVolume(userContext), migrateDirName)
}

func migrateJobDir(userContext, id string) string { return filepath.Join(migrateRoot(userContext), id) }

func newMigrateID() string {
	b := make([]byte, 3)
	_, _ = rand.Read(b)
	return time.Now().UTC().Format("20060102-150405") + "-" + hex.EncodeToString(b)
}

func randomHex(n int) string {
	b := make([]byte, n)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

// parseSourceURL takes what the user typed for the old site and returns it as a clean http(s) URL
func parseSourceURL(raw string) (*url.URL, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" || len(raw) > 2000 {
		return nil, migrateUserErr("Enter the address of the site to move.")
	}
	if !strings.Contains(raw, "://") {
		raw = "https://" + raw
	}
	u, err := url.Parse(raw)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.User != nil || u.Hostname() == "" {
		return nil, migrateUserErr("The site address must look like https://example.com.")
	}
	host := strings.ToLower(u.Hostname())
	if net.ParseIP(host) == nil && !migrateHostRE.MatchString(host) {
		return nil, migrateUserErr("The site address has an invalid host name.")
	}
	if p := u.Port(); p != "" {
		if n, perr := strconv.Atoi(p); perr != nil || n < 1 || n > 65535 {
			return nil, migrateUserErr("The site address has an invalid port.")
		}
	}
	return &url.URL{Scheme: u.Scheme, Host: strings.ToLower(u.Host), Path: strings.TrimRight(u.EscapedPath(), "/")}, nil
}

// migratePins resolves the old site once, so the worker only ever connects to these addresses
func migratePins(ctx context.Context, host string, allowPrivate bool) (map[string]string, error) {
	pick := func(h string) (string, error) {
		var ips []net.IP
		if ip := net.ParseIP(h); ip != nil {
			ips = []net.IP{ip}
		} else {
			lctx, cancel := context.WithTimeout(ctx, 5*time.Second)
			defer cancel()
			found, err := migrateLookupIP(lctx, "ip", h)
			if err != nil || len(found) == 0 {
				return "", migrateUserErr("Could not resolve " + h + ".")
			}
			ips = found
		}
		var picked net.IP
		for _, ip := range ips {
			if !allowPrivate && !safenet.IsPublicIP(ip) {
				return "", migrateUserErr(h + " resolves to a private or reserved address, which is not allowed.")
			}
			// rootless container networking doesn't always have IPv6
			if picked == nil || (picked.To4() == nil && ip.To4() != nil) {
				picked = ip
			}
		}
		return picked.String(), nil
	}
	pins := map[string]string{}
	ip, err := pick(host)
	if err != nil {
		return nil, err
	}
	pins[host] = ip
	// sites often redirect between example.com and www.example.com
	if net.ParseIP(host) == nil {
		other := "www." + host
		if strings.HasPrefix(host, "www.") {
			other = strings.TrimPrefix(host, "www.")
		}
		if strings.Contains(other, ".") {
			if oip, oerr := pick(other); oerr == nil {
				pins[other] = oip
			}
		}
	}
	return pins, nil
}

func migratePorts(u *url.URL) []int {
	ports := []int{80, 443}
	if p, err := strconv.Atoi(u.Port()); err == nil && p != 80 && p != 443 {
		ports = append(ports, p)
	}
	return ports
}

// buildAgentZip makes the plugin the old site runs, with this migration's key hash and expiry baked in
func buildAgentZip(token string, expires time.Time) ([]byte, error) {
	sum := sha256.Sum256([]byte(token))
	src := strings.NewReplacer(
		"__TOKEN_HASH__", hex.EncodeToString(sum[:]),
		"__EXPIRES__", strconv.FormatInt(expires.Unix(), 10),
		"__EXPIRES_DATE__", expires.UTC().Format("2 January 2006"),
	).Replace(migrateAgentPHP)
	var buf bytes.Buffer
	zw := zip.NewWriter(&buf)
	for _, d := range []string{"openpanel-migrate/"} {
		if _, err := zw.CreateHeader(&zip.FileHeader{Name: d, Method: zip.Store, Modified: time.Now()}); err != nil {
			return nil, err
		}
	}
	f, err := zw.CreateHeader(&zip.FileHeader{Name: migrateAgentFile, Method: zip.Deflate, Modified: time.Now()})
	if err != nil {
		return nil, err
	}
	if _, err := f.Write([]byte(src)); err != nil {
		return nil, err
	}
	if err := zw.Close(); err != nil {
		return nil, err
	}
	return buf.Bytes(), nil
}

// writeMigrateFile writes a job file owned by the account, which is root inside its own containers
func writeMigrateFile(dir, name string, data []byte, uid int) error {
	p := filepath.Join(dir, name)
	if err := tenantfs.WriteFile(p, data, 0o600); err != nil {
		return err
	}
	if err := tenantfs.Chmod(p, 0o600); err != nil {
		return err
	}
	return tenantfs.Lchown(p, uid, uid)
}

func migrateMkdir(p string, uid int) error {
	if err := tenantfs.MkdirAll(p, 0o700); err != nil {
		return err
	}
	if err := tenantfs.Chmod(p, 0o700); err != nil {
		return err
	}
	return tenantfs.Lchown(p, uid, uid)
}

// currentMigration returns the account's migration, there's only ever one
func currentMigration(userContext string) (migrateJob, migrateState, bool) {
	var job migrateJob
	var st migrateState
	raw, err := tenantfs.ReadFile(filepath.Join(migrateRoot(userContext), "current"))
	id := strings.TrimSpace(string(raw))
	if err != nil || !migrateIDRE.MatchString(id) {
		return job, st, false
	}
	data, err := tenantfs.ReadFile(filepath.Join(migrateJobDir(userContext, id), "job.json"))
	if err != nil || len(data) > 1<<20 || json.Unmarshal(data, &job) != nil || job.ID != id {
		return job, st, false
	}
	if data, err := tenantfs.ReadFile(filepath.Join(migrateJobDir(userContext, id), "state.json")); err == nil && len(data) < 8<<20 {
		_ = json.Unmarshal(data, &st)
	}
	if st.Status == "" {
		st.Status = "starting"
	}
	return job, st, true
}

// migrateAlive says whether a worker is still writing its heartbeat; search-replace on a big site can run quiet for a while
func migrateAlive(st migrateState, now time.Time) bool {
	if st.Status != "running" {
		return false
	}
	quiet := 120 * time.Second
	if st.Step == "finalize" {
		quiet = 15 * time.Minute
	}
	return now.Sub(time.Unix(st.Heartbeat, 0)) < quiet
}

func migrateTail(userContext, id string) string {
	data, err := tenantfs.ReadFile(filepath.Join(migrateJobDir(userContext, id), "log.txt"))
	if err != nil {
		return ""
	}
	if len(data) > 16384 {
		data = data[len(data)-16384:]
		if i := bytes.IndexByte(data, '\n'); i >= 0 {
			data = data[i+1:]
		}
	}
	return string(data)
}

func migratePHPContainer(ctx context.Context, a *appctx.App, job migrateJob) (string, error) {
	dom, found, err := appkit.LookupDomainByID(ctx, a, strconv.Itoa(job.DomainID))
	if err != nil || !found {
		return "", migrateUserErr("The domain of this migration is gone.")
	}
	return "php-fpm-" + dom.PHPVersion.String, nil
}

// launchMigrateWorker (re)writes worker.php and starts it detached in the account's php-fpm container
func launchMigrateWorker(ctx context.Context, a *appctx.App, userContext string, job migrateJob) error {
	uid, err := podmanmanager.GetUID(userContext)
	if err != nil {
		return err
	}
	phpContainer, err := migratePHPContainer(ctx, a, job)
	if err != nil {
		return err
	}
	if !docker.IsServiceRunning(ctx, userContext, phpContainer) {
		docker.StartOrStopContainer(ctx, userContext, phpContainer, "activate", "detached")
	}
	if err := writeMigrateFile(migrateJobDir(userContext, job.ID), "worker.php", migrateWorkerPHP, uid); err != nil {
		return err
	}
	argv := podmanmanager.PodmanArgv(userContext, "exec", "-d", phpContainer, "php",
		"-d", "memory_limit=512M", "-d", "max_execution_time=0", "-d", "disable_functions=",
		"-d", "open_basedir=none", "-d", "display_errors=0", "-d", "error_log=/dev/null",
		migrateContainerDir+"/"+job.ID+"/worker.php")
	cctx, cancel := context.WithTimeout(ctx, 60*time.Second)
	defer cancel()
	if out, err := podmanmanager.Command(cctx, userContext, argv).CombinedOutput(); err != nil {
		return fmt.Errorf("could not start the migration in %s: %s", phpContainer, strings.TrimSpace(string(out)))
	}
	return nil
}

func migrateDBOwned(a *appctx.App, userContext, name string) bool {
	return validateDB(name) && strings.HasPrefix(name, mysqlmanager.WithPrefix(a.Config, userContext, ""))
}

// discardMigration drops what a cancelled migration made; the docroot is only written at the very end, so it's left alone
func discardMigration(ctx context.Context, a *appctx.App, userContext, username string, job migrateJob) {
	if migrateDBOwned(a, userContext, job.DB.Name) {
		_, _ = mysqlmanager.Exec(ctx, userContext, "DROP DATABASE IF EXISTS `"+job.DB.Name+"`", "")
	}
	if migrateDBOwned(a, userContext, job.DB.User) {
		_, _ = mysqlmanager.Exec(ctx, userContext, "DROP USER IF EXISTS '"+job.DB.User+"'@'%'", "")
	}
	appkit.InvalidateMySQLCaches(ctx, a, userContext, username)
	_ = tenantfs.RemoveAll(migrateJobDir(userContext, job.ID))
	_ = tenantfs.Remove(filepath.Join(migrateRoot(userContext), "current"))
}

// registerMigratedSite adds the finished site to the WordPress list, once
func registerMigratedSite(ctx context.Context, a *appctx.App, userID int, username, userContext string, job migrateJob, st migrateState) error {
	marker := filepath.Join(migrateJobDir(userContext, job.ID), "registered")
	if _, err := tenantfs.Stat(marker); err == nil {
		return nil
	}
	dom, found, err := appkit.LookupDomainByID(ctx, a, strconv.Itoa(job.DomainID))
	if err != nil || !found || !a.CheckDomainBelongsToUser(ctx, userID, dom.DomainURL) {
		return migrateUserErr("The domain of this migration is gone.")
	}
	subdir, err := paths.CleanSubdir(job.Subdir)
	if err != nil || subdir != job.Subdir {
		return migrateUserErr("Invalid subfolder in the migration.")
	}
	siteName := cloneTargetName(dom.DomainURL, subdir)
	adminEmail := "admin@" + dom.DomainURL
	version := "latest"
	if st.Info != nil {
		if e := strings.TrimSpace(st.Info.AdminEmail); e != "" && len(e) < 255 && strings.Contains(e, "@") && !strings.ContainsAny(e, " <>\"'") {
			adminEmail = e
		}
		if v := strings.TrimSpace(st.Info.WP); v != "" && len(v) < 32 {
			version = v
		}
	}
	if _, err := a.DB.ExecContext(ctx, `
		INSERT INTO sites (site_name, domain_id, admin_email, version, type)
		VALUES (?, ?, ?, ?, ?)
		ON DUPLICATE KEY UPDATE domain_id = VALUES(domain_id), admin_email = VALUES(admin_email), version = VALUES(version), type = VALUES(type)`,
		siteName, job.DomainID, adminEmail, version, "wordpress"); err != nil {
		return err
	}
	_ = a.Cache.Delete(ctx, fmt.Sprintf("get_user_websites:%d", userID))

	// same HTTPS-behind-Varnish helper a fresh install gets
	installPath := dom.Docroot.String
	if subdir != "" {
		installPath += "/" + subdir
	}
	hostPath := filepath.Join(htmlVolume(userContext), strings.TrimPrefix(installPath, "/var/www/html/"))
	muSrc := "/etc/openpanel/wordpress/mu-plugin.php"
	content := "wp-content"
	if rel := path.Clean(st.ContentRel); st.ContentRel != "" && !path.IsAbs(rel) && rel != "." && rel != ".." && !strings.HasPrefix(rel, "../") {
		content = rel
	}
	muDir := filepath.Join(hostPath, filepath.FromSlash(content), "mu-plugins")
	// only into a wp-content that's there, a wrong guess would leave a stray folder in the site
	if fi, err := tenantfs.Stat(filepath.Join(hostPath, filepath.FromSlash(content))); err != nil || !fi.IsDir() {
		muSrc = ""
	}
	if _, err := tenantfs.Stat(muSrc); muSrc != "" && err == nil {
		if uid, uidErr := podmanmanager.GetUID(userContext); uidErr == nil && tenantfs.MkdirAll(muDir, 0o755) == nil {
			_ = tenantfs.Lchown(muDir, uid, uid)
			if copyFile(muSrc, filepath.Join(muDir, "mu-plugin.php")) == nil {
				_ = tenantfs.Lchown(filepath.Join(muDir, "mu-plugin.php"), uid, uid)
			}
		}
	}
	if uid, err := podmanmanager.GetUID(userContext); err == nil {
		_ = writeMigrateFile(migrateJobDir(userContext, job.ID), "registered", []byte("1"), uid)
	}
	_ = logger.RecordUserAction(a.Config, username, "migrated WordPress website "+job.SourceURL+" to "+siteName, "")
	return nil
}

type migrateStartReq struct {
	SourceURL   string
	DomainID    string
	Subdir      string
	Mode        string
	AdminUser   string
	AdminPass   string
	Insecure    bool
	AuthUser    string
	AuthPass    string
	Slow        bool
	Maintenance bool
	Source      string
	FilePath    string
	FileURL     string
	AdminEmail  string
	Replace     string
	Subsite     string
}

// migrateFilePath checks a file or folder the user picked in their files and returns its path inside the containers
func migrateFilePath(userContext, raw string) (string, error) {
	raw = strings.TrimSpace(raw)
	if raw == "" || len(raw) > 1000 || strings.ContainsAny(raw, "\x00\r\n") {
		return "", migrateUserErr("Enter where the file is in your files, for example /var/www/html/backup.wpress.")
	}
	clean := path.Clean("/" + strings.TrimPrefix(strings.TrimPrefix(raw, "/var/www/html"), "/"))
	if clean == "/" || clean == "/"+migrateDirName || strings.HasPrefix(clean, "/"+migrateDirName+"/") {
		return "", migrateUserErr("Pick a file or a folder inside /var/www/html.")
	}
	fi, err := tenantfs.Lstat(filepath.Join(htmlVolume(userContext), filepath.FromSlash(clean)))
	if err != nil {
		return "", migrateUserErr("There is no file at /var/www/html" + clean + ". Upload it with the File Manager or FTP first.")
	}
	if fi.Mode()&os.ModeSymlink != 0 || (!fi.Mode().IsRegular() && !fi.IsDir()) {
		return "", migrateUserErr("/var/www/html" + clean + " is not a file or a folder.")
	}
	return "/var/www/html" + clean, nil
}

func migrateFileURL(raw string) (string, error) {
	raw = strings.TrimSpace(raw)
	u, err := url.Parse(raw)
	if raw == "" || len(raw) > 2000 || err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Hostname() == "" || strings.ContainsAny(raw, " \r\n") {
		return "", migrateUserErr("The download link must look like https://example.com/backup.zip.")
	}
	return u.String(), nil
}

// migrateReplacePairs reads "old => new", one pair a line; short finds are refused, they would hit too much
func migrateReplacePairs(raw string) ([][2]string, error) {
	var out [][2]string
	for _, line := range strings.Split(strings.ReplaceAll(raw, "\r", ""), "\n") {
		if strings.TrimSpace(line) == "" {
			continue
		}
		from, to, ok := strings.Cut(line, "=>")
		from, to = strings.TrimSpace(from), strings.TrimSpace(to)
		if !ok || len(from) < 4 || len(from) > 500 || len(to) > 500 || strings.ContainsRune(from+to, 0) {
			return nil, migrateUserErr("Write each replacement as old => new, the old text at least 4 characters long.")
		}
		if from != to {
			out = append(out, [2]string{from, to})
		}
	}
	if len(out) > 10 {
		return nil, migrateUserErr("At most 10 replacements.")
	}
	return out, nil
}

// migrateQuotaFree is what the plan still allows in bytes and files, -1 for either when it isn't limited
func migrateQuotaFree(ctx context.Context, a *appctx.App, userContext string) (int64, int64) {
	free, inodes := int64(-1), int64(-1)
	q, err := dashboard.DiskAndInodesForUser(a, ctx, userContext)
	if err != nil || q == nil {
		return free, inodes
	}
	if q.DiskSoft > 0 {
		free = max((q.DiskSoft-q.DiskUsed)*1024, 0)
	}
	if q.InodesSoft > 0 {
		inodes = max(q.InodesSoft-q.InodesUsed, 0)
	}
	return free, inodes
}

func validMigrateLogin(user, pass string) bool {
	return user != "" && len(user) <= 255 && pass != "" && len(pass) <= 1024 && !strings.ContainsAny(user+pass, "\r\n\x00")
}

func startMigration(ctx context.Context, a *appctx.App, userID int, username, userContext string, req migrateStartReq) (migrateJob, error) {
	var job migrateJob
	if old, st, ok := currentMigration(userContext); ok {
		if st.Status != "done" {
			return job, &migrateErr{http.StatusConflict, "A migration is already in progress, finish or cancel it first."}
		}
		_ = tenantfs.RemoveAll(migrateJobDir(userContext, old.ID))
	}
	if err := a.WebsitesLimitError(ctx, userID); err != nil {
		return job, migrateUserErr(err.Error())
	}
	var src *url.URL
	var pins map[string]string
	var tryHTTP bool
	var filePath, fileURL, adminEmail, authUser string
	switch req.Source {
	case "":
		var err error
		if src, err = parseSourceURL(req.SourceURL); err != nil {
			return job, err
		}
		// no scheme typed, so https is a guess and plain http is worth a try
		tryHTTP = !strings.Contains(req.SourceURL, "://")
		switch req.Mode {
		case "login":
			if !validMigrateLogin(strings.TrimSpace(req.AdminUser), req.AdminPass) {
				return job, migrateUserErr("Enter the wp-admin username and password of the old site.")
			}
		case "manual":
		default:
			return job, migrateUserErr("Pick how to connect to the old site.")
		}
		authUser = strings.TrimSpace(req.AuthUser)
		if (authUser != "" || req.AuthPass != "") && !validMigrateLogin(authUser, req.AuthPass) {
			return job, migrateUserErr("Enter both the username and the password that protect the old site.")
		}
	case "wxr", "archive":
		var err error
		if strings.TrimSpace(req.FileURL) != "" {
			if fileURL, err = migrateFileURL(req.FileURL); err != nil {
				return job, err
			}
		} else if filePath, err = migrateFilePath(userContext, req.FilePath); err != nil {
			return job, err
		}
		if req.Source == "wxr" {
			adminEmail = strings.TrimSpace(req.AdminEmail)
			if !validMigrateLogin(strings.TrimSpace(req.AdminUser), req.AdminPass) || !migrateAdminRE.MatchString(strings.TrimSpace(req.AdminUser)) {
				return job, migrateUserErr("Pick a username (letters, digits, . _ @ -) and a password for the new site's admin.")
			}
			if len(req.AdminPass) < 8 {
				return job, migrateUserErr("The admin password needs at least 8 characters.")
			}
			if !migrateEmailRE.MatchString(adminEmail) {
				return job, migrateUserErr("Enter the email address for the new site's admin.")
			}
		}
	default:
		return job, migrateUserErr("Pick what to move the site from.")
	}
	replace, err := migrateReplacePairs(req.Replace)
	if err != nil {
		return job, err
	}
	subsite := strings.TrimSpace(req.Subsite)
	if len(subsite) > 255 || strings.ContainsAny(subsite, " \r\n\x00\"'<>") {
		return job, migrateUserErr("Enter the site of the network by its address or number.")
	}
	dom, found, err := appkit.LookupDomainByID(ctx, a, req.DomainID)
	if err != nil || !found || !a.CheckDomainBelongsToUser(ctx, userID, dom.DomainURL) {
		return job, migrateUserErr("Select one of your domains.")
	}
	subdir, err := paths.CleanSubdir(strings.ToLower(strings.TrimSpace(req.Subdir)))
	if err != nil {
		return job, migrateUserErr(err.Error())
	}
	if siteNameTaken(ctx, a, cloneTargetName(dom.DomainURL, subdir)) {
		return job, &migrateErr{http.StatusConflict, "A website is already installed at " + cloneTargetName(dom.DomainURL, subdir) + "."}
	}
	webServer := webserver.GetEnvFileValue(userContext, "WEB_SERVER")
	if strings.Contains(strings.ToLower(webServer), "litespeed") {
		return job, migrateUserErr("Moving sites into accounts that use LiteSpeed isn't supported yet.")
	}
	docroot := dom.Docroot.String
	if !strings.HasPrefix(docroot, "/var/www/html/") {
		return job, migrateUserErr("The domain's document root is outside /var/www/html.")
	}
	if subdir != "" {
		docroot += "/" + subdir
	}
	hostPath := filepath.Join(htmlVolume(userContext), strings.TrimPrefix(docroot, "/var/www/html/"))
	for _, name := range []string{".htaccess", "wp-config.php", "index.php"} {
		if _, err := tenantfs.Stat(filepath.Join(hostPath, name)); err == nil {
			return job, &migrateErr{http.StatusConflict, name + " already exists in " + docroot + ", pick an empty folder."}
		}
	}
	allowPrivate := a.Config.Get("wp_migrate_allow_private", "no") == "yes"
	sourceURL := ""
	switch {
	case src != nil:
		if pins, err = migratePins(ctx, strings.ToLower(src.Hostname()), allowPrivate); err != nil {
			return job, err
		}
		sourceURL = src.String()
	case fileURL != "":
		// download links redirect to CDNs, so no pins; the worker runs in the account's own container anyway
		fu, _ := url.Parse(fileURL)
		// signed links carry their key in the query, keep it out of the log and the page
		sourceURL = (&url.URL{Scheme: fu.Scheme, Host: fu.Host, Path: fu.Path}).String()
	default:
		sourceURL = filePath
	}
	mysqlVersion := webserver.GetEnvFileValue(userContext, "MYSQL_TYPE")
	if !docker.IsServiceRunning(ctx, userContext, mysqlVersion) {
		docker.StartOrStopContainer(ctx, userContext, mysqlVersion, "activate", "detached")
	}
	if !mysql.CheckMySQLInsideContainer(ctx, userContext, true) && !mysql.CheckMySQLNotTemporary(ctx, userContext, mysqlVersion) {
		return job, migrateUserErr("The " + mysqlVersion + " service isn't running or is still starting, try again in a minute.")
	}
	if mysql.DatabaseLimitReached(ctx, a, userID, username, userContext) {
		return job, migrateUserErr("You have reached the maximum number of databases allowed on your plan." + a.UpgradeMessageForUser(ctx, userID))
	}
	uid, err := podmanmanager.GetUID(userContext)
	if err != nil {
		return job, err
	}

	dbName := mysqlmanager.WithPrefix(a.Config, userContext, "wpm_"+strings.ToLower(generateRandomString(6)))
	ports := []int{80, 443}
	if src != nil {
		ports = migratePorts(src)
	}
	job = migrateJob{
		ID: newMigrateID(), SourceURL: sourceURL, Pins: pins, Ports: ports, Mode: req.Mode,
		AdminUser: strings.TrimSpace(req.AdminUser), Token: randomHex(32), Insecure: req.Insecure, TryHTTP: tryHTTP,
		Domain: dom.DomainURL, Subdir: subdir, Docroot: docroot,
		DB:      migrateDB{Name: dbName, User: dbName, Pass: generateRandomString(20), Host: mysql.AppDBHost(userContext, mysqlVersion)},
		Expires: time.Now().Add(migrateAgentTTL).Unix(), Created: time.Now().Unix(),
		AuthUser: authUser, Slow: req.Slow, Maintenance: req.Maintenance,
		Source: req.Source, File: filePath, FileURL: fileURL, AdminEmail: adminEmail, Replace: replace, Subsite: subsite,
	}
	if req.Source != "" {
		job.Mode, job.Slow, job.Maintenance = "", false, false
		if req.Source != "wxr" {
			job.AdminUser = ""
		}
	}
	job.QuotaFree, job.InodesFree = migrateQuotaFree(ctx, a, userContext)
	if job.Patience, _ = strconv.Atoi(a.Config.Get("wp_migrate_patience", "1800")); job.Patience < 30 {
		job.Patience = 1800
	}
	if job.DomainID, err = strconv.Atoi(req.DomainID); err != nil {
		return job, migrateUserErr("Select one of your domains.")
	}
	if !validateDB(job.DB.Name) {
		return job, migrateUserErr("Could not pick a database name.")
	}

	for _, q := range []string{
		"CREATE DATABASE IF NOT EXISTS `" + job.DB.Name + "`",
		"CREATE USER IF NOT EXISTS '" + job.DB.User + "'@'%' IDENTIFIED BY '" + escapeMySQLString(job.DB.Pass) + "'",
		"GRANT ALL PRIVILEGES ON `" + job.DB.Name + "`.* TO '" + job.DB.User + "'@'%'",
		"FLUSH PRIVILEGES",
	} {
		if _, err := mysqlmanager.Exec(ctx, userContext, q, ""); err != nil {
			discardMigration(ctx, a, userContext, username, job)
			return job, fmt.Errorf("creating the database failed: %w", err)
		}
	}
	appkit.InvalidateMySQLCaches(ctx, a, userContext, username)

	fail := func(err error) (migrateJob, error) {
		discardMigration(ctx, a, userContext, username, job)
		return job, err
	}
	dir := migrateJobDir(userContext, job.ID)
	if err := migrateMkdir(migrateRoot(userContext), uid); err != nil {
		return fail(err)
	}
	if err := migrateMkdir(dir, uid); err != nil {
		return fail(err)
	}
	zipData, err := buildAgentZip(job.Token, time.Unix(job.Expires, 0))
	if err != nil {
		return fail(err)
	}
	jobData, _ := json.Marshal(job)
	files := map[string][]byte{"job.json": jobData}
	if req.Source == "" {
		files["agent.zip"] = zipData
	}
	if job.Mode == "login" || job.Source == "wxr" {
		files["secret"] = []byte(req.AdminPass)
	}
	if authUser != "" {
		files["auth"] = []byte(req.AuthPass)
	}
	for name, data := range files {
		if err := writeMigrateFile(dir, name, data, uid); err != nil {
			return fail(err)
		}
	}
	if err := writeMigrateFile(migrateRoot(userContext), "current", []byte(job.ID), uid); err != nil {
		return fail(err)
	}
	if err := launchMigrateWorker(ctx, a, userContext, job); err != nil {
		return fail(err)
	}
	return job, nil
}

func migrateStatusJSON(ctx context.Context, a *appctx.App, userID int, username, userContext string) map[string]any {
	job, st, ok := currentMigration(userContext)
	if !ok {
		return map[string]any{"status": "none"}
	}
	status := st.Status
	alive := migrateAlive(st, time.Now())
	if status == "running" && !alive {
		status = "stalled"
		// a worker that died with its container gets started again twice before the user is asked
		if migrateAutoResume(ctx, a, userContext, job) {
			status = "starting"
		}
	}
	out := map[string]any{
		"id": job.ID, "source_url": job.SourceURL, "mode": job.Mode, "domain": job.Domain,
		"site": cloneTargetName(job.Domain, job.Subdir), "step": st.Step, "message": st.Message, "error": st.Error,
		"alive": alive, "agent_removed": st.AgentRemoved, "url_from": st.URLFrom, "url_to": st.URLTo,
		"db":      map[string]any{"tables_done": st.DB.I, "tables": len(st.DB.Tables), "rows": st.DB.Rows, "done": st.DB.Done},
		"files":   map[string]any{"listed": st.Files.Listed, "count": st.Files.Count, "bytes": st.Files.Bytes, "done_count": st.Files.DoneCount, "done_bytes": st.Files.DoneBytes, "links": st.Files.Links, "missing": st.Files.Missing, "nested": st.Files.Nested, "done": st.Files.Done},
		"log":     migrateTail(userContext, job.ID),
		"waiting": st.Waiting, "notes": st.Notes, "slow": st.Pace.Level >= 3 || st.Pace.Pause > 0,
	}
	if len(st.Diag) > 0 && json.Valid(st.Diag) && status != "running" && status != "starting" {
		out["diag"] = st.Diag
	}
	if st.Info != nil {
		out["wp"] = st.Info.WP
		out["home"] = st.Info.Home
	}
	out["source"] = job.Source
	out["finalized"] = st.Finalized
	out["agent_kept"] = st.AgentKept && job.Expires > time.Now().Unix()
	if st.Sync != nil {
		out["sync"] = st.Sync
	}
	if host, ok := migrateHoldPath(userContext, st.Hold); ok && st.Finalized {
		if fi, err := tenantfs.Lstat(host); err == nil && fi.Mode().IsRegular() {
			out["hold"] = true
			// once the domain points here the copy is the real site, so its scheduled tasks start
			if status == "done" && migrateDomainHere(ctx, a, username, job.Domain) && tenantfs.Remove(host) == nil {
				out["hold"] = false
				out["hold_released"] = true
			}
		}
	}
	switch status {
	case "done":
		if err := registerMigratedSite(ctx, a, userID, username, userContext, job, st); err != nil {
			out["error"] = "The site was moved but could not be added to the list: " + err.Error()
		}
	case "cancelled":
		if !st.Finalized {
			discardMigration(ctx, a, userContext, username, job)
		}
	}
	out["status"] = status
	return out
}

// migrateHoldPath maps the cron hold mu-plugin the worker wrote to its place on the host, refusing anything else
func migrateHoldPath(userContext, container string) (string, bool) {
	clean := path.Clean(container)
	if container == "" || clean != container || !strings.HasPrefix(clean, "/var/www/html/") || path.Base(clean) != "openpanel-hold-cron.php" || path.Base(path.Dir(clean)) != "mu-plugins" {
		return "", false
	}
	return filepath.Join(htmlVolume(userContext), filepath.FromSlash(strings.TrimPrefix(clean, "/var/www/html/"))), true
}

// migrateDomainHere says whether the domain already resolves to this server
func migrateDomainHere(ctx context.Context, a *appctx.App, username, domain string) bool {
	ip := strings.TrimSpace(a.GetCachedIPForUserOrPublicIPv4(ctx, username))
	if net.ParseIP(ip) == nil || domain == "" {
		return false
	}
	lctx, cancel := context.WithTimeout(ctx, 3*time.Second)
	defer cancel()
	found, err := migrateLookupIP(lctx, "ip4", domain)
	if err != nil {
		return false
	}
	for _, f := range found {
		if f.String() == ip {
			return true
		}
	}
	return false
}

// migrateAutoResume restarts a stalled worker, at most twice per migration
func migrateAutoResume(ctx context.Context, a *appctx.App, userContext string, job migrateJob) bool {
	dir := migrateJobDir(userContext, job.ID)
	if _, err := tenantfs.Stat(filepath.Join(dir, "cancel")); err == nil {
		return false
	}
	raw, _ := tenantfs.ReadFile(filepath.Join(dir, "autoresume"))
	n, _ := strconv.Atoi(strings.TrimSpace(string(raw)))
	if n >= 2 {
		return false
	}
	uid, err := podmanmanager.GetUID(userContext)
	if err != nil || writeMigrateFile(dir, "autoresume", []byte(strconv.Itoa(n+1)), uid) != nil {
		return false
	}
	return launchMigrateWorker(ctx, a, userContext, job) == nil
}

func handleMigratePage(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	ctx := r.Context()
	userID, _, _, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	domains, _ := a.AllDomainsForUser(ctx, userID)
	renderMigratePage(a, w, r, domains)
}

func handleMigrateStart(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	ctx := r.Context()
	userID, username, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	if err := appkit.CreateLockFile(username); err != nil {
		writeMigrateError(w, err)
		return
	}
	defer appkit.RemoveLockFile(username)
	job, err := startMigration(ctx, a, userID, username, userContext, migrateStartReq{
		SourceURL: r.FormValue("source_url"), DomainID: r.FormValue("domain_id"), Subdir: r.FormValue("subdirectory"),
		Mode: r.FormValue("mode"), AdminUser: r.FormValue("admin_user"), AdminPass: r.FormValue("admin_password"),
		Insecure: r.FormValue("insecure") == "1", AuthUser: r.FormValue("auth_user"), AuthPass: r.FormValue("auth_password"),
		Slow: r.FormValue("slow") == "1", Maintenance: r.FormValue("maintenance") == "1",
		Source: r.FormValue("source"), FilePath: r.FormValue("file_path"), FileURL: r.FormValue("file_url"),
		AdminEmail: r.FormValue("admin_email"), Replace: r.FormValue("replace"), Subsite: r.FormValue("subsite"),
	})
	if err != nil {
		writeMigrateError(w, err)
		return
	}
	_ = logger.RecordUserAction(a.Config, username, "started migrating WordPress website "+job.SourceURL+" to "+cloneTargetName(job.Domain, job.Subdir), reqip.ClientIP(r))
	web.WriteJSON(w, http.StatusOK, map[string]string{"status": "started", "id": job.ID})
}

func handleMigrateStatus(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	userID, username, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	web.WriteJSON(w, http.StatusOK, migrateStatusJSON(r.Context(), a, userID, username, userContext))
}

func handleMigrateResume(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	ctx := r.Context()
	_, username, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	job, st, ok := currentMigration(userContext)
	if !ok {
		writeMigrateError(w, migrateUserErr("There is no migration to continue."))
		return
	}
	if st.Status == "done" || st.Status == "cancelled" || migrateAlive(st, time.Now()) {
		writeMigrateError(w, &migrateErr{http.StatusConflict, "This migration is not stopped."})
		return
	}
	uid, err := podmanmanager.GetUID(userContext)
	if err != nil {
		writeMigrateError(w, err)
		return
	}
	dir := migrateJobDir(userContext, job.ID)
	if mode := r.FormValue("mode"); mode == "login" || mode == "manual" {
		job.Mode = mode
	}
	if user, pass := strings.TrimSpace(r.FormValue("admin_user")), r.FormValue("admin_password"); pass != "" {
		if !validMigrateLogin(user, pass) {
			writeMigrateError(w, migrateUserErr("Enter the wp-admin username and password of the old site."))
			return
		}
		job.AdminUser = user
		job.Mode = "login"
		if err := writeMigrateFile(dir, "secret", []byte(pass), uid); err != nil {
			writeMigrateError(w, err)
			return
		}
	}
	// what the user picked from the options the worker offered when it stopped
	option := r.FormValue("option")
	switch option {
	case "insecure":
		job.Insecure = true
	case "auth":
		user, pass := strings.TrimSpace(r.FormValue("auth_user")), r.FormValue("auth_password")
		if !validMigrateLogin(user, pass) {
			writeMigrateError(w, migrateUserErr("Enter both the username and the password that protect the old site."))
			return
		}
		job.AuthUser = user
		if err := writeMigrateFile(dir, "auth", []byte(pass), uid); err != nil {
			writeMigrateError(w, err)
			return
		}
	case "subsite":
		sub := strings.TrimSpace(r.FormValue("subsite"))
		if sub == "" || len(sub) > 255 || strings.ContainsAny(sub, " \r\n\x00\"'<>") {
			writeMigrateError(w, migrateUserErr("Pick the site of the network to move."))
			return
		}
		job.Subsite = sub
	case "slow", "skip", "update":
		data, _ := json.Marshal(map[string]string{"option": option})
		if err := writeMigrateFile(dir, "resume.json", data, uid); err != nil {
			writeMigrateError(w, err)
			return
		}
	}
	jobData, _ := json.Marshal(job)
	if err := writeMigrateFile(dir, "job.json", jobData, uid); err != nil {
		writeMigrateError(w, err)
		return
	}
	_ = tenantfs.Remove(filepath.Join(dir, "autoresume"))
	if err := launchMigrateWorker(ctx, a, userContext, job); err != nil {
		writeMigrateError(w, err)
		return
	}
	_ = logger.RecordUserAction(a.Config, username, "resumed migrating WordPress website "+job.SourceURL, reqip.ClientIP(r))
	web.WriteJSON(w, http.StatusOK, map[string]string{"status": "resumed"})
}

func handleMigrateCancel(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	ctx := r.Context()
	_, username, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	job, st, ok := currentMigration(userContext)
	if !ok {
		web.WriteJSON(w, http.StatusOK, map[string]string{"status": "none"})
		return
	}
	alive := migrateAlive(st, time.Now())
	uid, err := podmanmanager.GetUID(userContext)
	if err != nil {
		writeMigrateError(w, err)
		return
	}
	// a finished site only ever has a sync to stop, the worker leaves the site as it was
	if st.Finalized {
		if st.Status == "done" {
			writeMigrateError(w, &migrateErr{http.StatusConflict, "Nothing is running."})
			return
		}
		_ = writeMigrateFile(migrateJobDir(userContext, job.ID), "cancel", []byte("1"), uid)
		_ = logger.RecordUserAction(a.Config, username, "stopped syncing WordPress website "+job.SourceURL, reqip.ClientIP(r))
		if !alive {
			_ = launchMigrateWorker(ctx, a, userContext, job)
		}
		web.WriteJSON(w, http.StatusOK, map[string]string{"status": "cancelling"})
		return
	}
	if st.Status == "done" || (alive && st.Step == "finalize") {
		writeMigrateError(w, &migrateErr{http.StatusConflict, "The site is already being put in place, it can't be cancelled now."})
		return
	}
	_ = writeMigrateFile(migrateJobDir(userContext, job.ID), "cancel", []byte("1"), uid)
	_ = logger.RecordUserAction(a.Config, username, "cancelled migrating WordPress website "+job.SourceURL, reqip.ClientIP(r))
	if alive {
		web.WriteJSON(w, http.StatusOK, map[string]string{"status": "cancelling"})
		return
	}
	// nothing is running, start the worker just to take the plugin off the old site
	if st.AgentOK {
		if err := launchMigrateWorker(ctx, a, userContext, job); err == nil {
			web.WriteJSON(w, http.StatusOK, map[string]string{"status": "cancelling"})
			return
		}
	}
	discardMigration(ctx, a, userContext, username, job)
	web.WriteJSON(w, http.StatusOK, map[string]string{"status": "cancelled"})
}

func handleMigrateDismiss(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	_, _, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	job, st, ok := currentMigration(userContext)
	if ok && st.Status == "done" {
		// the plugin still on the old site is taken off first, the job folder goes on the next dismiss
		if st.AgentKept && job.Expires > time.Now().Unix() {
			if err := migrateRequest(r.Context(), a, userContext, job, "finish", map[string]any{"release": false}); err != nil {
				writeMigrateError(w, err)
				return
			}
			web.WriteJSON(w, http.StatusOK, map[string]string{"status": "finishing"})
			return
		}
		_ = tenantfs.RemoveAll(migrateJobDir(userContext, job.ID))
		_ = tenantfs.Remove(filepath.Join(migrateRoot(userContext), "current"))
	}
	web.WriteJSON(w, http.StatusOK, map[string]string{"status": "ok"})
}

// migrateRequest leaves sync.json or finish.json for the worker and starts it
func migrateRequest(ctx context.Context, a *appctx.App, userContext string, job migrateJob, kind string, body map[string]any) error {
	uid, err := podmanmanager.GetUID(userContext)
	if err != nil {
		return err
	}
	dir := migrateJobDir(userContext, job.ID)
	data, _ := json.Marshal(body)
	if err := writeMigrateFile(dir, kind+".json", data, uid); err != nil {
		return err
	}
	_ = tenantfs.Remove(filepath.Join(dir, "cancel"))
	_ = tenantfs.Remove(filepath.Join(dir, "autoresume"))
	return launchMigrateWorker(ctx, a, userContext, job)
}

// migrateFinished returns the current migration when its site is in place and nothing runs
func migrateFinished(userContext string) (migrateJob, migrateState, error) {
	job, st, ok := currentMigration(userContext)
	if !ok {
		return job, st, migrateUserErr("There is no moved site to work on.")
	}
	if st.Status != "done" || !st.Finalized || migrateAlive(st, time.Now()) {
		return job, st, &migrateErr{http.StatusConflict, "Wait until the migration has finished."}
	}
	return job, st, nil
}

func handleMigrateSync(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	_, username, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	job, st, err := migrateFinished(userContext)
	if err != nil {
		writeMigrateError(w, err)
		return
	}
	if job.Source != "" || !st.AgentKept || job.Expires <= time.Now().Unix() {
		writeMigrateError(w, migrateUserErr("The plugin is no longer on the old site, so there is nothing to sync from."))
		return
	}
	if err := migrateRequest(r.Context(), a, userContext, job, "sync", map[string]any{"maintenance": r.FormValue("maintenance") == "1"}); err != nil {
		writeMigrateError(w, err)
		return
	}
	_ = logger.RecordUserAction(a.Config, username, "synced WordPress website "+job.SourceURL+" to "+cloneTargetName(job.Domain, job.Subdir), reqip.ClientIP(r))
	web.WriteJSON(w, http.StatusOK, map[string]string{"status": "started"})
}

func handleMigrateFinish(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	_, username, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	job, _, err := migrateFinished(userContext)
	if err != nil {
		writeMigrateError(w, err)
		return
	}
	if err := migrateRequest(r.Context(), a, userContext, job, "finish", map[string]any{"release": r.FormValue("release") == "1"}); err != nil {
		writeMigrateError(w, err)
		return
	}
	_ = logger.RecordUserAction(a.Config, username, "finished migrating WordPress website "+job.SourceURL, reqip.ClientIP(r))
	web.WriteJSON(w, http.StatusOK, map[string]string{"status": "started"})
}

// handleMigrateRelease turns scheduled tasks on in the moved site by removing the hold
func handleMigrateRelease(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	_, username, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	job, st, err := migrateFinished(userContext)
	if err != nil {
		writeMigrateError(w, err)
		return
	}
	if host, ok := migrateHoldPath(userContext, st.Hold); ok {
		if fi, lerr := tenantfs.Lstat(host); lerr == nil && fi.Mode().IsRegular() {
			if err := tenantfs.Remove(host); err != nil {
				writeMigrateError(w, err)
				return
			}
		}
	}
	_ = logger.RecordUserAction(a.Config, username, "turned on scheduled tasks for "+cloneTargetName(job.Domain, job.Subdir), reqip.ClientIP(r))
	web.WriteJSON(w, http.StatusOK, map[string]string{"status": "ok"})
}

func handleMigrateAgent(a *appctx.App, w http.ResponseWriter, r *http.Request) {
	_, _, userContext, err := auth.Injected(a, r)
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	job, _, ok := currentMigration(userContext)
	if !ok {
		http.Error(w, "no migration", http.StatusNotFound)
		return
	}
	data, err := tenantfs.ReadFile(filepath.Join(migrateJobDir(userContext, job.ID), "agent.zip"))
	if err != nil || len(data) > 1<<20 {
		http.Error(w, "the plugin for this migration is gone", http.StatusNotFound)
		return
	}
	w.Header().Set("Content-Type", "application/zip")
	w.Header().Set("Content-Disposition", `attachment; filename="openpanel-migrate.zip"`)
	w.Header().Set("Cache-Control", "no-store")
	_, _ = w.Write(data)
}
