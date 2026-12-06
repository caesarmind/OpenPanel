package wordpress

import (
	"net/http"

	appctx "gist.github.com/stefanpejcic/openpanel/internal/app"
	"gist.github.com/stefanpejcic/openpanel/internal/auth"
)

// Register wires the WordPress list + install routes onto mux - backups, clone/remove/detach/reload/scan and wp-cli passthrough are added to this same Register separately.
func Register(mux *http.ServeMux, a *appctx.App) {
	requireLogin := auth.RequireLogin(a, "wordpress")
	startAutoUpdater(a)

	mux.Handle("GET /wordpress", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleListWordPress(a, w, r)
	})))
	mux.Handle("/wordpress/install", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleInstallPage(a, w, r)
	})))
	mux.Handle("GET /wordpress/migrate", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigratePage(a, w, r)
	})))
	mux.Handle("POST /wordpress/migrate/start", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateStart(a, w, r)
	})))
	mux.Handle("GET /wordpress/migrate/status", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateStatus(a, w, r)
	})))
	mux.Handle("POST /wordpress/migrate/resume", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateResume(a, w, r)
	})))
	mux.Handle("POST /wordpress/migrate/cancel", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateCancel(a, w, r)
	})))
	mux.Handle("POST /wordpress/migrate/dismiss", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateDismiss(a, w, r)
	})))
	mux.Handle("GET /wordpress/migrate/agent", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateAgent(a, w, r)
	})))
	mux.Handle("POST /wordpress/migrate/sync", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateSync(a, w, r)
	})))
	mux.Handle("POST /wordpress/migrate/finish", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateFinish(a, w, r)
	})))
	mux.Handle("POST /wordpress/migrate/release", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleMigrateRelease(a, w, r)
	})))
	mux.Handle("POST /wordpress/bulk", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleWordPressBulk(a, mux, w, r)
	})))

	mux.Handle("GET /wordpress/backup/get_dates/{selected_domain...}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleGetBackupDates(a, w, r)
	})))
	mux.Handle("POST /wordpress/backup/restore/{selected_domain...}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleRestoreBackup(a, w, r)
	})))
	mux.Handle("POST /wordpress/backup/run/{selected_domain...}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleRunBackup(a, w, r)
	})))

	mux.Handle("GET /wordpress/backup/download/{selected_domain...}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleDownloadBackup(a, w, r)
	})))
	mux.Handle("POST /wordpress/backup/delete/{selected_domain...}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleDeleteBackup(a, w, r)
	})))
	mux.Handle("/wordpress/tools/{action}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleWPTools(a, w, r)
	})))

	mux.Handle("POST /wordpress/clone", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleCloneWordPress(a, w, r)
	})))
	mux.Handle("POST /wordpress/remove", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleRemoveWordPress(a, w, r)
	})))
	mux.Handle("POST /wordpress/detach", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleDetachWordPress(a, w, r)
	})))
	mux.Handle("POST /wordpress/reload_data", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleReloadWordPressData(a, w, r)
	})))
	mux.Handle("POST /wordpress/scan", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleScanWordPress(a, w, r)
	})))
	mux.Handle("/wordpress/secure/{provided_domain...}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleWordPressSecure(a, w, r)
	})))
	mux.Handle("/wp-cli/{action}", requireLogin(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		handleWPCLI(a, w, r)
	})))
}
