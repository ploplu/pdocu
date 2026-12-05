# Changelog

All notable changes to pdocu. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and version numbers follow [Semantic Versioning](https://semver.org/): 1.**2**.0 adds features,
1.1.**1** fixes bugs, and **2**.0.0 needs manual steps when updating.

## [Unreleased]

## [1.8.0] – 2026-12-05

### Added
- **Sessions** card in General → Sign-in & security: inactivity and maximum session length for all
  sites, **stay signed in after closing the browser**, and **sign out everyone now**.
- **Contribution statistics** (Admin → Reports → Contributions): per user the pages created, edits,
  minor edits, deletions and reverts, their sum, and the most changed pages.
- **Minor edit** checkbox in the editor (and `"minor"` in the API); marked “m” in the history.
- Reports → Usage: **Show all** lists the views of every page, not only the top 25.
- **Image gallery** in the editor: the images of the folder with where they are used; insert,
  change the alt text, replace, remove from the text, delete unused files, upload.

### Changed
- The admin menus (this site / general) are now in the left sidebar instead of across the top of the
  page; while a menu is shown there, the folder tree is hidden. A link at the top leads back to the
  documentation.
- Feature switches (guest links, REST API, Git sync, health check) moved from Sign-in & security to
  their own page, **General → Features**.
- Edit page: on screens 1000 px and wider, title, tags, version, status and the other page settings
  sit in a column right of the editor instead of above it.

### Fixed
- Sessions could end after 24 minutes of inactivity although a longer limit was set: PHP's session
  cleanup now follows the inactivity limit.
- After an update, browsers could keep using the old stylesheet and scripts (for example the admin
  menu links ran side by side in the sidebar). Asset URLs now carry a version (`app.css?v=…`).
- Browser tab titles with special characters were escaped twice ("Sign-in &amp;amp; security").

## [1.7.1] – 2026-12-01

### Fixed
- Admin → Reports failed with "Invalid path segment: '_media'" as soon as a page contained an image;
  links to invalid page names (e.g. `_x`, `CON`) are now listed as broken instead of failing too.

## [1.7.0] – 2026-12-01

### Added
- **Documentation versions** (Admin → Versions): freeze the content as a read-only version
  (`/v/2.1/…`) with its own search; a version picker for readers; `version:create|list|delete`.
- **Translations:** ⋯ → Translate, language and "translation of" in the editor, a language bar on
  the page, a hint when the page exists in the reader's language, "outdated" when the original changed.
- **`{{include path}}`** inserts another page (only for readers who may read it); followed on moves.
- **Math formulas** with KaTeX (bundled): `$…$`, `$$…$$`, ` ```math `.
- **draw.io diagrams** in the editor, stored as editable PNG images (Admin → Appearance: server or off).
- **Favorites and recently viewed** pages in the user menu.
- **Drag-and-drop ordering** of the navigation for editors.
- **Static export** of a whole site (Admin → Static export, `export:static`): navigation, offline
  search, images, diagrams and formulas.
- **Storage** page (disk usage per part) and **history cleanup rules** (keep N revisions, remove
  older than D days; on demand, daily or `history:prune`).
- **Health check** `GET /health` for monitoring, with details behind a token.
- **Several approvals:** folders can require 1–3 approvals by other admins for every change.

- **Image gallery** in the editor: the images of the folder with where they are used; insert,
  change the alt text, replace, remove from the text, delete unused files, upload.

### Changed
- The sort position of pages and folders now applies across both (folders still come first when
  positions are equal). Pages with a sort position below 100 may now appear before folders.
- The Reviews entry of the user menu also appears when changes wait for approval while the site's
  review setting is off (folder approvals).

## [1.6.0] – 2026-12-01

### Added
- **Page templates** (Admin → Templates & snippets): how-to, runbook, meeting notes and release
  notes built in (EN/DE/FR), own templates per site, chosen when a page is created.
- **Reusable snippets:** `{{snippet name}}` includes a text block maintained in one place.
- **Callouts** (`> [!NOTE]`, `[!TIP]`, `[!IMPORTANT]`, `[!WARNING]`, `[!CAUTION]`), an inline
  table of contents (`[TOC]`), **Mermaid** diagrams (bundled, drawn in the browser) and
  **PlantUML** diagrams (through a configurable PlantUML server, cached).
- **Review and approval** (optional, per site): editors' changes wait in a review queue; admins see
  a preview and the differences, then approve or reject with a note.
- **Move / rename** pages and folders: links in all pages are rewritten, images copied along,
  history moves, the old address redirects.
- **Recycle bin** for deleted pages and folders (folders no longer need to be empty to be deleted).
- **Find & replace** across a site, with preview, regular expressions and one revision per page.
- **Review-by date** per page, with a notice when due.
- **Navigation:** previous / next page of the folder and related pages (shared tags).
- **Reports:** broken links, orphan pages, unused files (deletable), due and stale pages,
  anonymous usage statistics (page views, searches, searches without results).
- **Audit log** pages for site admins and superadmins, with filters and CSV export.
- **Backups** of data and configuration (Admin → Backups, `backup:create|list|restore`), daily or
  weekly schedule, upload and restore with an automatic safety backup.
- **REST API** with per-site tokens (read / write): list, read, create / update pages, search.
- **Single sign-on** with OpenID Connect (PKCE, signed ID tokens) and SAML 2.0; groups map to roles.
- **Git sync** of a site's content to a repository (push, or both ways), after every change or by
  `git:sync`.
- **Imports** from Word (.docx), PDF, Markdown / HTML files, Confluence HTML exports and DokuWiki
  (Admin → Import, `import:file|confluence|dokuwiki`).
- **Keyboard shortcuts** (`/`, `e`, `h`, `[`, `]`, `g h`, `?`, Ctrl+S), `#` permalinks on headings,
  *Copy link* and *Print* in the page menu, a print stylesheet.
- `trash:purge` command.

- **Image gallery** in the editor: the images of the folder with where they are used; insert,
  change the alt text, replace, remove from the text, delete unused files, upload.

### Changed
- Deleting a page or folder moves it to the recycle bin.
- The page actions *Delete* (and the new *Move / rename*, *Copy link*, *Print*) are in a ⋯ menu.
- The top bar has *This site* and *General* buttons instead of *Admin*; the admin menu shows the entries of one of them at a time.
- Phones: the whole top bar stays visible (search shrinks to an icon that expands when tapped), wide tables scroll inside their box and long paths wrap.
- The REST API and Git sync can be switched off for the whole installation (Admin → Sign-in & security → Features).
- New dependencies: `smalot/pdfparser`, `league/html-to-markdown`, `onelogin/php-saml`.

## [1.5.0] – 2026-12-01

### Added
- **Admin menu in two parts:** *This site* (overview, site settings, roles & access, guest links)
  for site admins, and *General* (sites, users, superadmins, sign-in & security, appearance, PDF
  layouts, update) for superadmins.
- **Superadmin role:** manages the whole installation and is admin on every site. Granted in
  `roles.xml` / Admin → Superadmins (directory users and groups) or on a local account.
- **Roles per site** (Admin → Roles & access) for site admins: who may read and edit, the default
  and anonymous roles, and which users and directory groups are reader, editor or admin.
- `bin/pdocu.php user:superadmin <account> [--off]` and `roles:migrate`.
- **Site settings** (Admin → Site settings) for site admins: name, description, language, theme,
  **PDF export on/off** and **who may see the page history** (everyone who can read, signed-in
  readers, editors, or admins only).
- **Admin → Sign-in & security:**
  - choose the sign-in methods: local accounts, **Active Directory with user name and password**
    (LDAP, new), Windows / web server sign-in and guest links;
  - the AD connection settings, with a connection test;
  - password, lockout and session rules, and content protection;
  - a protection overview (HTTPS, CSP/XSS, CSRF, cookies, MFA, debug, data folder …).
- **Two-step verification (MFA)** with authenticator apps (TOTP) for local and AD sign-in:
  - policy off / optional / required for administrators / required for everyone;
  - QR code set-up and 10 single-use recovery codes;
  - reset by admins or with `bin/pdocu.php mfa:reset`.
- Secrets (MFA keys, AD service password) are stored encrypted with `config/secret.key`.

### Security
- Updated symfony/html-sanitizer (7.4.25) and twig/twig (3.31.1) for published advisories.

- **Image gallery** in the editor: the images of the folder with where they are used; insert,
  change the alt text, replace, remove from the text, delete unused files, upload.

### Changed
- **Role mapping is per site.** `roles.xml` now lists the superadmins (plus the default roles for
  sites without their own). On update:
  - `admin` entries in `roles.xml` and local accounts with the role admin become superadmins;
  - reader / editor entries in `roles.xml` and on local accounts keep applying to every site until
    they are moved into the sites (Admin → Superadmins → *Move into every site*, or
    `bin/pdocu.php roles:migrate`), which keeps access the same.
- Local accounts are either superadmin or get their role per site. `user:add --role=…` is
  replaced by `--superadmin`.
- Admin → Sites no longer edits access roles; they moved to each site's Roles & access.
- The Typemill import puts the imported users' roles into the site's role mapping.
- The repository is public: the installer and the setup wizard no longer ask for a GitHub
  token. `updater.token` still works for private forks or GitHub's rate limit.

## [1.4.0] – 2026-11-29

### Added
- **One-file installer** `pdocu-install.php` (attached to every release). Upload it into an empty
  folder and open it: it checks PHP, downloads the newest release package (SHA-256 checked),
  unpacks it and deletes itself.
- **Setup wizard** (`/setup`) for fresh installations:
  - protected by a one-time code from `data/setup-code.txt`, which gets a new code after five
    wrong attempts;
  - checks the requirements;
  - asks for the name, the first site and its read access, the language, the administrator
    account, a GitHub token and browser updates;
  - writes `config.local.php`, `sites.xml` and `roles.xml`, creates the site with a home page
    and signs the admin in.
  - Existing installations are never redirected to it.

### Fixed
- **Installations inside the web space** (e.g. `public_html/docs/`) no longer expose internal
  files:
  - a root `.htaccess` routes every request into `public/`;
  - `data/`, `src/`, `vendor/`, `templates/`, `lang/`, `themes/`, `tests/` and `docs/` carry
    their own `Require all denied`. Before, only `config/` and `bin/` did, so `data/` could be
    downloaded when the document root wasn't `public/`.
- The base path is detected in such sub-folders (`/docs`, not `/docs/public`).

## [1.3.0] – 2026-11-29

### Added
- **Guest links (magic links):** `/access/<token>` lets people without an account read a site as
  *reader* for the browser session, e.g. from helpdesk articles.
  - Never more than reader, and only on the link's own site.
  - Optional expiry date and landing page; deep links with `?to=page/path`.
  - Revoking a link ends access immediately.
  - Managed by site admins under Admin → Guest links, with usage counts, copy buttons and a
    page-link builder.
- Four themes: **Forest**, **Harbor** (dark navigation next to light content), **Contrast**
  (high contrast for accessibility) and **Console** (terminal style, always dark).
- Copy buttons (`data-copy`) and date fields with the same styling as other inputs.

## [1.2.0] – 2026-11-29

### Added
- **Updates on shared hosting** (no shell, no Composer, `proc_open()` disabled):
  - **Release packages** `pdocu-x.y.z.zip` contain the program and `vendor/`. A GitHub Action
    builds them and attaches them to every published release.
    `php bin/pdocu.php release:package` builds one by hand.
  - The updater installs release packages when available (`updater.source`: `auto` |
    `package` | `archive`). It checks the SHA-256 digest, writes `vendor/` from the package and
    needs no Composer.
  - **Admin → Update** can install an update and restore the previous version from the browser
    (`updater.web = true`). It lists anything that stands in the way, such as files PHP may not
    write, and resets OPcache afterwards.
- `CHANGELOG.md`.

- **Image gallery** in the editor: the images of the folder with where they are used; insert,
  change the alt text, replace, remove from the text, delete unused files, upload.

### Changed
- The updater reads downloads entry by entry, so a package with thousands of files needs about
  10 MB of memory.
- GitHub downloads follow redirects themselves, and the token is never sent to the download
  hosts.

## [1.1.0] – 2026-11-29

### Added
- **Built-in updater** from GitHub: `php bin/pdocu.php update:check | update | update:rollback`.
  - Writes program files only and deletes files the new version no longer has.
  - Keeps locally changed `web.config` / `.htaccess` and writes the new copies as `*.new`.
  - Runs Composer when `composer.lock` changed.
  - Backs up every replaced file and restores it automatically if something fails.
  - Shows a maintenance page (503) while files are replaced.
  - In git checkouts it runs `git pull --ff-only` instead.
- **Admin → Update**: installed version, check for a newer version, list of changes.
- **Version number** in the page footer (`VERSION` file). Global admins see the commit and a
  link to Admin → Update. `show_version = false` shows it to global admins only.
  `php bin/pdocu.php version` prints it.
- README with screenshots.

### Fixed
- Windows: files that are open, such as the running CLI script, can now be replaced. They are
  moved aside instead of failing.

## [1.0.0] – 2026-11-28

First version.

- Flat-file pages: Markdown plus an XML descriptor (title, tags, version, status, ACL), in
  folders that make up the structure. No database.
- Markdown/WYSIWYG editor (Toast UI). Pasted and dropped images are uploaded, and files can be
  attached to pages.
- Wiki-style history with diff and restore. Edit locks.
- Full-text search with tag filter, limited to what each reader may see.
- Multiple sites per installation (host name or `/s/<id>/`), each with its own theme,
  language, access rules and role mapping.
- Roles public < reader < editor < admin:
  - from web-server authentication (IIS Windows auth, Kerberos, proxy header), Active Directory
    groups (LDAP, nested) or local accounts;
  - raised per folder or page.
- Export of pages and folders as HTML, ZIP and PDF, with configurable PDF layouts.
- Seven themes with light/dark mode. Users choose their own theme, colour scheme and language
  (EN/DE/FR).
- Typemill import: pages, images, attachments and users.
- Runs on IIS, Apache and nginx. Paths use forward slashes on Windows and Linux.

[Unreleased]: https://github.com/ploplu/pdocu/compare/v1.8.0...HEAD
[1.8.0]: https://github.com/ploplu/pdocu/compare/v1.7.1...v1.8.0
[1.7.1]: https://github.com/ploplu/pdocu/compare/v1.7.0...v1.7.1
[1.7.0]: https://github.com/ploplu/pdocu/compare/v1.6.0...v1.7.0
[1.6.0]: https://github.com/ploplu/pdocu/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/ploplu/pdocu/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/ploplu/pdocu/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/ploplu/pdocu/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/ploplu/pdocu/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/ploplu/pdocu/compare/81d0833...v1.1.0
[1.0.0]: https://github.com/ploplu/pdocu/commit/81d0833
