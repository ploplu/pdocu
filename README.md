# pdocu

**A flat-file documentation system for teams.** Pages are plain Markdown files with a small XML
descriptor, organised in folders. There is no database: the documentation is a folder you can back
up, copy, diff or keep in git.

pdocu runs on **Windows/IIS** as well as **Linux with Apache or nginx**. It picks up the user name
from the web server's authentication (Windows authentication, Kerberos, a proxy header), so people
sign in with their organisation account. Roles can come from Active Directory groups. Local
accounts with a sign-in form are available too.

![Reading a page](docs/screenshots/page.png)

## Features

- **Markdown editor with live preview.** Switch between Markdown and WYSIWYG. Pasted or dropped
  screenshots are uploaded automatically, and files can be attached to pages.
- **Wiki-style history.** Every save keeps a revision. You can compare any two revisions
  side by side and restore old ones.
- **Edit locks**, so two people don't overwrite each other's changes.
- **Full-text search** with tag filters (`tag:network`), checked against each reader's access
  rights.
- **Several sites in one installation.** Each product or project gets its own content tree,
  host name, theme, language and access rules.
- **Guest links:** magic links that let people without an account read a site (as reader only),
  e.g. from helpdesk articles. They can expire and be revoked at any time.
- **Roles:** public, reader, editor and admin. They are mapped from users, AD groups or local
  accounts and can be raised per folder or page.
- **Export** of a page or a whole folder as HTML, ZIP or PDF, with PDF layouts you configure, and a
  **static export** of a whole site (navigation and offline search included) for a plain web server.
- **Documentation versions:** freeze a site as "2.1" and keep editing the next version; readers
  switch with a version picker.
- **Translations:** language versions of a page, linked to each other, with an "outdated" marker
  when the original changes.
- **Themes and light/dark mode.** Eleven built-in themes (including a high-contrast one), and users can choose their own theme,
  colour scheme and language (English, German, French).
- **Callouts, diagrams, formulas and snippets:** `> [!NOTE]` boxes, Mermaid and PlantUML diagrams,
  draw.io diagrams edited in the editor, math formulas (KaTeX), `[TOC]`, reusable text snippets,
  `{{include}}` of other pages and page templates (how-to, runbook, meeting notes, release notes …).
- **Optional review and approval** per site: editors' changes wait until an admin publishes them;
  sensitive folders can require approvals by two or three other admins.
- **Favorites and recently viewed** pages, and **drag-and-drop ordering** of the navigation.
- **Move and rename** with automatic link updates and redirects; a **recycle bin**; **find &
  replace** across a site; **review-by dates**.
- **Reports:** broken links, orphan pages, unused files, pages due for review, anonymous usage
  statistics; an **audit log** with CSV export.
- **Imports** from Word, PDF, Confluence, DokuWiki and Typemill.
- **Single sign-on** with OpenID Connect (Entra ID, Keycloak, Google …) or SAML 2.0, besides
  Windows / AD / local accounts with MFA.
- **REST API** with tokens, **Git sync** of a site to a repository, **backups** on demand or on a
  schedule, **storage overview** with history cleanup rules, and a **health check** for monitoring.
- **Built-in updater.** It installs new versions from GitHub on the command line or with one click in the browser (also on shared hosting), keeps a backup and can roll back.

## Screenshots

| | |
|---|---|
| ![Editor](docs/screenshots/editor.png) **Editor** with live preview, tags, version and access rules | ![Compare revisions](docs/screenshots/diff.png) **History:** compare two revisions |
| ![Search](docs/screenshots/search.png) **Search** with tag filter | ![Themes](docs/screenshots/themes.png) **Themes** chosen per installation, site or user |
| ![Dark mode](docs/screenshots/dark.png) **Dark mode** | |

## Requirements

- PHP 8.2 or newer with `mbstring`, `dom`, `simplexml`, `fileinfo` and `zip`. `gd` is optional
  (images in PDFs), and so is `ldap` (Active Directory groups).
- Composer
- IIS 10 with URL Rewrite and FastCGI, Apache 2.4 with mod_rewrite, or nginx with PHP-FPM

## Quick start

```bash
git clone https://github.com/ploplu/pdocu.git
cd pdocu
composer install --no-dev --optimize-autoloader
cp config/roles.example.xml config/roles.xml        # add yourself as superadmin
php bin/pdocu.php user:add admin --superadmin      # or use web-server / Windows authentication
php bin/pdocu.php check                            # PHP version, extensions, write access
```

Point the web server's document root at `public/`. The web server account needs write access to
`data/`. Put your own settings in `config/config.local.php`, never in `config/config.php`.

To try it locally, run `composer serve` and open http://localhost:8080.

A fresh installation without configuration opens a **setup wizard** in the browser. It asks
for the name, the first site, who may read it, the administrator account and the update
settings.

## Updating

```bash
php bin/pdocu.php update:check     # newest version and its changes
php bin/pdocu.php update           # install it (backup included)
php bin/pdocu.php update:rollback  # back to the previous version
```

The updater only replaces program files. Content, users and settings stay untouched.

**Shared hosting** without shell access or Composer is supported too:

1. Upload the one-file installer `pdocu-install.php` from
   [Releases](https://github.com/ploplu/pdocu/releases/latest) into an empty folder and open it
   in the browser. It downloads and unpacks the release package, which includes `vendor/`.
2. The setup wizard takes over.
3. Later updates are one click in Admin → Update.

pdocu can live in a sub-folder of the web space; its `.htaccess` files keep everything except
`public/` unreachable. See
[docs/INSTALL.md → Shared hosting](docs/INSTALL.md#shared-hosting-no-shell-no-composer).

Changes per version are listed in [CHANGELOG.md](CHANGELOG.md).

## Documentation

[docs/INSTALL.md](docs/INSTALL.md) covers web server setup (IIS, Apache, nginx), authentication
and Active Directory, sites, roles, themes, PDF layouts, security, Typemill import, updating and
backup.

## Development

```bash
composer install
vendor/bin/phpunit
```

The current version is in [`VERSION`](VERSION). Each release is tagged `vX.Y.Z`.
