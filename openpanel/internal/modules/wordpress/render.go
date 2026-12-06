package wordpress

import (
	"log"
	"net/http"

	appctx "gist.github.com/stefanpejcic/openpanel/internal/app"
	"gist.github.com/stefanpejcic/openpanel/internal/web"
)

var (
	listPage    = web.LoadPage("manager/wp/list.html")
	installPage = web.LoadPage("manager/_install_wizard.html", "manager/wp/install.html")
	migratePage = web.LoadPage("manager/wp/migrate.html")
)

// ListPageData is manager/wp/list.html's template context.
type ListPageData struct {
	web.LayoutData
	Domains  []appctx.Domain
	Sites    []SiteRow
	ViewMode string
}

func renderListPage(a *appctx.App, w http.ResponseWriter, r *http.Request, domains []appctx.Domain, sites []SiteRow, viewMode string) {
	layout, _, err := web.BuildLayoutData(a, w, r, "WordPress manager")
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	layout.BulkActions = wordpressBulkActions(layout.T)
	data := ListPageData{LayoutData: layout, Domains: domains, Sites: sites, ViewMode: viewMode}
	if err := listPage.Render(w, http.StatusOK, data); err != nil {
		log.Printf("WORDPRESS - list template render error: %v", err)
	}
}

// InstallPageData is manager/wp/install.html's template context.
type InstallPageData struct {
	web.LayoutData
	Domains    []appctx.Domain
	WPProfiles []WPProfile
}

func renderInstallPage(a *appctx.App, w http.ResponseWriter, r *http.Request, domains []appctx.Domain) {
	layout, _, err := web.BuildLayoutData(a, w, r, "Install WordPress")
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	data := InstallPageData{LayoutData: layout, Domains: domains, WPProfiles: listWPProfiles()}
	if err := installPage.Render(w, http.StatusOK, data); err != nil {
		log.Printf("WORDPRESS - install template render error: %v", err)
	}
}

// MigratePageData is manager/wp/migrate.html's template context.
type MigratePageData struct {
	web.LayoutData
	Domains []appctx.Domain
}

func renderMigratePage(a *appctx.App, w http.ResponseWriter, r *http.Request, domains []appctx.Domain) {
	layout, _, err := web.BuildLayoutData(a, w, r, "Migrate a WordPress site")
	if err != nil {
		http.Error(w, "internal error", http.StatusInternalServerError)
		return
	}
	if err := migratePage.Render(w, http.StatusOK, MigratePageData{LayoutData: layout, Domains: domains}); err != nil {
		log.Printf("WORDPRESS - migrate template render error: %v", err)
	}
}
