# pdocu

[![Latest release](https://img.shields.io/github/v/release/ploplu/pdocu)](https://github.com/ploplu/pdocu/releases/latest)
![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)
![No database](https://img.shields.io/badge/database-none-2ea44f)

**A flat-file documentation system for teams.** Pages are plain Markdown files with a small XML
descriptor, organised in folders. There is no database: the documentation is a folder you can back
up, copy, diff or keep in Git.

pdocu runs on **Windows/IIS** as well as **Linux with Apache or nginx**, and on shared hosting. It
picks up the user name from the web server's authentication (Windows authentication, Kerberos, a
proxy header), so people sign in with their organisation account. Roles can come from Active
Directory groups; single sign-on (OpenID Connect, SAML) and local accounts with two-step
verification are available too.

![Reading a page](docs/screenshots/page.png)

## Features

### Writing

- **Markdown editor with live preview**, switchable to WYSIWYG. Title, tags, version, status and
  access rules sit next to the editor on wide screens.
- **Images:** paste or drop screenshots and they are uploaded automatically. The **image gallery**
  next to the editor shows the folder's images with where they are used; insert, change the alt
  text, replace, remove from the text or delete unused files.
- **Attachments**, **callouts** (`> [!NOTE]`), **Mermaid**, **PlantUML** and **draw.io** diagrams,
  **math formulas** (KaTeX), `[TOC]`, `{{include}}` of other pages, reusable **snippets** and page
  **templates** (how-to, runbook, meeting notes, release notes …).
- **Wiki-style history:** every save is a revision (optionally marked as a *minor edit*); compare
  any two side by side and restore old ones. **Edit locks** keep people from overwriting each other.
- **Optional review and approval** per site; sensitive folders can require two or three approvals.

### Organising and finding

- **Several sites in one installation**, each with its own content tree, host name, theme, language
  and access rules.
- **Full-text search** with tag filters (`tag:network`), checked against each reader's rights.
- **Documentation versions:** freeze a site as "2.1" and keep editing the next one; readers switch
  with a version picker.
- **Translations** of pages, linked to each other, with an "outdated" marker when the original changes.
- **Move and rename** with automatic link updates and redirects, **drag-and-drop ordering**,
  a **recycle bin**, **find & replace**, **favorites** and **recently viewed** pages.
- **Export** of pages and folders as HTML, ZIP or PDF (with PDF layouts), and a **static export**
  of a whole site with navigation and offline search.
- **Imports** from Word, PDF, Confluence, DokuWiki and Typemill.

### Access and sign-in

- **Roles:** public, reader, editor and admin, from users, AD groups, SSO groups or local accounts,
  raised per folder or page.
- **Sign-in:** Windows / web server, Active Directory with password, OpenID Connect (Entra ID,
  Keycloak, Google …), SAML 2.0 and local accounts with two-step verification.
- **Sessions:** set when people must sign in again (inactivity, maximum length, stay signed in after
  closing the browser) and sign everyone out with one click.
- **Guest links:** read access without an account, e.g. from helpdesk articles; they expire and can
  be revoked.

### Insight and operations

- **Reports:** broken links, orphan pages, unused files, pages due for review, anonymous **page
  views and searches**, and **contributions per user** (created, edits, minor edits, deleted,
  reverted).
- **Audit log** with filters and CSV export.
- **Admin menus in the sidebar:** one for the current site, one for the whole installation.
- **Feature switches** for guest links, the REST API, Git sync and the health check.
- **REST API** with tokens, **Git sync** of a site to a repository, **backups** on demand or on a
  schedule, a **storage overview** with history cleanup rules and a **health check** for monitoring.
- **Themes and light/dark mode:** eleven built-in themes (including a high-contrast one); users can
  pick their own theme, colour scheme and language (English, German, French).
- **Built-in updater:** installs new versions from GitHub on the command line or with one click in
  the browser (also on shared hosting), keeps a backup and can roll back.

## Screenshots

| | |
|---|---|
| ![Editor](docs/screenshots/editor.png) **Editor** with live preview and the page settings next to it | ![Image gallery](docs/screenshots/gallery.png) **Image gallery:** the folder's images and where they are used |
| ![Compare revisions](docs/screenshots/diff.png) **History:** compare two revisions | ![Search](docs/screenshots/search.png) **Search** with tag filter |
| ![Admin](docs/screenshots/admin.png) **Admin** menu in the sidebar, contributions per user | ![Themes](docs/screenshots/themes.png) **Themes** chosen per installation, site or user |
| ![Dark mode](docs/screenshots/dark.png) **Dark mode** | |

## Requirements

- PHP 8.2 or newer with `mbstring`, `dom`, `simplexml`, `fileinfo` and `zip`. `gd` is optional
  (images in PDFs), and so is `ldap` (Active Directory).
- Composer (not needed with the release package)
- IIS 10 with URL Rewrite and FastCGI, Apache 2.4 with mod_rewrite, or nginx with PHP-FPM

## Quick start

```bash
git clone https://github.com/ploplu/pdocu.git
cd pdocu
composer install --no-dev --optimize-autoloader
php bin/pdocu.php check                            # PHP version, extensions, write access
```

Point the web server's document root at `public/`. The web server account needs write access to
`data/`. A fresh installation opens a **setup wizard** in the browser: it asks for the name, the
first site, who may read it, the administrator account and the update settings.

Put your own settings in `config/config.local.php`, never in `config/config.php`. Most settings can
also be changed in the browser under **General** (superadmins) and **This site** (site admins).

To try it locally, run `composer serve` and open http://localhost:8080.

### Shared hosting (no shell, no Composer)

1. Upload the one-file installer `pdocu-install.php` from
   [Releases](https://github.com/ploplu/pdocu/releases/latest) into an empty folder and open it
   in the browser. It downloads and unpacks the release package, which includes `vendor/`.
2. The setup wizard takes over.
3. Later updates are one click in General → Update.

pdocu can live in a sub-folder of the web space; its `.htaccess` files keep everything except
`public/` unreachable. See
[docs/INSTALL.md → Shared hosting](docs/INSTALL.md#shared-hosting-no-shell-no-composer).

## Updating

```bash
php bin/pdocu.php update:check     # newest version and its changes
php bin/pdocu.php update           # install it (backup included)
php bin/pdocu.php update:rollback  # back to the previous version
```

Or use **General → Update** in the browser. The updater only replaces program files; content,
users and settings stay untouched. Changes per version are listed in [CHANGELOG.md](CHANGELOG.md).

## Documentation

[docs/INSTALL.md](docs/INSTALL.md) covers web server setup (IIS, Apache, nginx), authentication,
Active Directory and single sign-on, sites, roles, sessions, the editor and image gallery, themes,
PDF layouts, reports, security, imports, the REST API, Git sync, updating and backup.

## Development

```bash
composer install
vendor/bin/phpunit
```

The current version is in [`VERSION`](VERSION). Each release is tagged `vX.Y.Z`.
