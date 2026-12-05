# pdocu – Installation & Operation

pdocu is a flat-file documentation system: Markdown pages and XML descriptors in a
folder tree, wiki-style history, edit locks, full-text search, HTML/PDF export, and
roles mapped from web-server authentication and optionally Active Directory groups.

## Requirements

- PHP 8.3 (8.2 works) with `mbstring`, `dom`, `simplexml`, `fileinfo`, `zip`, `gd`
  (images in PDFs) and optionally `ldap` (AD groups) and `intl` (better slugs)
- Composer
- IIS 10 with URL Rewrite + FastCGI, **or** Apache 2.4 with mod_rewrite, **or** nginx + PHP-FPM

## Layout

```
config/                    config.php (defaults), config.local.php (your overrides), roles.xml, sites.xml
data/sites/<id>/content/   the documentation of a site: folders, page.md + page.xml, _folder.xml, _media/
data/sites/<id>/history/   one snapshot per saved revision (path "/" → "~")
data/sites/<id>/index/     search index (rebuilt automatically / from the admin page)
data/sites/<id>/locks/     edit locks
public/                    web root (index.php, assets, web.config, .htaccess, login/)
themes/<id>/               themes: theme.json, theme.css, templates/, assets/ (outside the web root)
```

## Sites

A **site** is an independent documentation space for a project, product or piece of software.
Each site has its own folder tree, history, search index, edit locks, default language and
optionally its own access rules and role mapping. Sites are defined in `config/sites.xml`
(or under **Admin → Sites**, which only superadmins can see).

A request is assigned to a site in this order:

1. **Path prefix**: `/s/<id>/…` works on every host, e.g. `https://docs.example.com/s/erp/p/install`.
2. **Host name**: a `<host>` of the site (`erp.docs.example.com`, or a wildcard such as `erp.*`),
   or a global `<host-pattern>{site}.docs.example.com</host-pattern>` that maps every subdomain
   to the site with the same id.
3. **Default site**: `<sites default="docs">`, or the only site if there is just one.
4. Otherwise the visitor gets a neutral start page at `/start` with sign-in and an all-sites
   search box.

So `https://erp.docs.example.com/p/install` opens the article directly in the ERP site.

**No site list:** pdocu never lists the sites. There is no site switcher and no overview page,
so people reach a site only through the address they were given (its host name or
`/s/<id>/`). Only superadmins see all sites, under Admin → Sites.

**Isolation:** a site opened through its own host name shows only itself. All-sites search is
hidden there, and `/s/<other>/` returns 404.

```xml
<sites default="docs">
  <host-pattern>{site}.docs.example.com</host-pattern>
  <site id="docs" title="Documentation"/>
  <site id="erp" title="ERP Suite" lang="de" read="reader">
    <host>erp.example.com</host>
    <roles default="reader">
      <user name="jdoe" role="editor"/>
      <group name="ERP-Editors" role="editor"/>
    </roles>
  </site>
</sites>
```

- `read` / `edit` raise the minimum role for the whole site. Folder and page ACLs can raise it further.
- Within a site, roles are resolved in this order (see [Roles](#roles-superadmins-and-site-roles)):
  1. superadmins are admins on every site;
  2. the site's `<user>` entry;
  3. the highest matching site `<group>`;
  4. the site `default`, else the default in `roles.xml`.
- Superadmins manage the sites, local accounts and the General settings. Site admins manage their
  own site: settings, roles & access, guest links, deleting pages, ACLs, the search index and locks.
- Removing a site in the UI only unregisters it. Its files stay in `data/sites/<id>/`.
- Upgrading from a version without sites: either move `data/content` to `data/sites/<id>/content`,
  or keep it in place with `<site id="docs" dir="">`. Without any `sites.xml`, everything is a
  single implicit site that uses the old layout.

**Subdomains on the web server.** Add DNS records (or a wildcard `*.docs.example.com`) that point to the server.
- **IIS:** add host-name bindings for each subdomain to the same site. IIS 10 also supports a
  wildcard host binding `*.docs.example.com`. Use a matching (wildcard) certificate.
- **Apache:** `ServerAlias *.docs.example.com`.
- **nginx:** `server_name docs.example.com *.docs.example.com;`.

**One sign-in for all sites:** by default (`'session_domain' => 'auto'`), the session cookie is
shared across the common parent domain of the site hosts. For example,
`erp.docs.example.com` and `hr.docs.example.com` share `docs.example.com`, so switching sites
doesn't ask you to sign in again, and signing out ends the session everywhere.

- Hosts that share no parent domain with another site keep a cookie of their own. This also
  applies to IP addresses, `localhost` and public suffixes such as `co.uk`.
- To pick the domain yourself, set `'session_domain' => 'docs.example.com'`.
- To give every host its own sign-in, set `'session_domain' => null`.

Every host below the shared domain receives the cookie, so only use a domain whose subdomains
you control.

Only `public/` may be the web root. The web server account needs **write** access
to `data/`, `config/sites.xml` (site settings and roles) and `config/roles.xml` (superadmins) if they
are changed in the admin UI.

## Setup

```bash
composer install --no-dev --optimize-autoloader
```

Create `config/config.local.php` with only the settings you change:

```php
<?php
return [
    'app_name' => 'Company Docs',
    'auth' => ['trusted_proxies' => []],
    'ldap' => [
        'enabled' => true,
        'uri' => 'ldaps://dc01.corp.example',
        'base_dn' => 'DC=corp,DC=example',
        'bind_dn' => 'CN=svc-pdocu,OU=Service,DC=corp,DC=example',
        'bind_password' => '…',
    ],
];
```

**Paths:** pdocu uses forward slashes for every filesystem path, on Windows too:
`D:/pdocu/data/sites/lgs`, not `D:\pdocu/data/sites/lgs`. PHP on Windows accepts them everywhere.
Paths in the config (`*_dir` and `*_file` settings) are converted automatically, so either spelling
works there. UNC shares become `//server/share/…`.

Copy `config/roles.example.xml` to `config/roles.xml` and add yourself as superadmin (the setup
wizard instead creates a local superadmin account). Later changes are made in
**Admin → Superadmins**. For several sites, `config/sites.example.xml` is a starting point for
`config/sites.xml`, or create them in **Admin → Sites**.

```xml
<roles default="reader" anonymous="public">
  <user name="jdoe" role="superadmin"/>
  <group name="Docs-Admins" role="superadmin"/>
</roles>
```

### Roles: superadmins and site roles

- **Superadmin:** manages the whole installation and is admin on every site. That covers the
  General menu: sites, local accounts, superadmins, sign-in & security, appearance, PDF layouts
  and updates. Directory users and groups become superadmins in `roles.xml`
  (Admin → Superadmins), local accounts on the account itself (Admin → Users → Role).
- **Every other role is set per site.** Under **Admin → Roles & access**, a site's admins set:
  - who may read and who may edit the site;
  - the default role for signed-in users and the role for anonymous visitors;
  - which users (local accounts or directory users, by user name) and which directory groups are
    reader, editor or admin of that site.

  A site admin can't take away their own admin role there.
- **Defaults:** a site that leaves its default roles on "(inherit)" uses `default` and `anonymous`
  from `roles.xml` (Admin → Superadmins → Defaults for sites).
- **Upgrading from 1.4 or earlier:**
  - `admin` entries in `roles.xml`, and local accounts with the role admin, become superadmins
    automatically.
  - Reader / editor entries in `roles.xml`, and local accounts with reader or editor, keep
    applying to every site. **Move into every site** under Admin → Superadmins (or
    `php bin/pdocu.php roles:migrate`) copies them into the role mapping of each site, so access
    stays the same and each site's admins can then change it.
- **Locked out?** Run `php bin/pdocu.php user:superadmin <local-account>`, or add
  `<user name="you" role="superadmin"/>` to `config/roles.xml`.

## Admin menu

**This site** and **General** in the header open the administration (superadmins see both).

**This site** (admins of the current site):

- **Overview:** identity check, search index, edit locks, deleted pages and recent activity.
- **Site settings:**
  - name, description, language and theme;
  - **PDF export:** on or off for this site. Turned off, the Export menu only offers HTML, and
    PDF addresses answer with 404. The default PDF layout is set here too.
  - **History:** who may see the page history (older revisions, differences, restore). The
    choices are everyone who can read the page, signed-in readers, editors and admins, or admins
    only. Revisions are still recorded on every save; only access is limited.
  - **Review and approval** (optional, see [Review](#review-and-approval)).
  - **Usage statistics:** on or off.
- **Roles & access:** who may read and edit the site, and its role mapping (see
  [Roles](#roles-superadmins-and-site-roles)).
- **Guest links.**
- **Templates & snippets** (see [Page templates and snippets](#page-templates-and-snippets)).
- **Find & replace** across all pages of the site.
- **Import:** Word, PDF, Markdown, HTML, Confluence, DokuWiki (see [Importing](#importing-word-pdf-confluence-dokuwiki)).
- **Reports:** broken links, pages nothing links to, unused files, review dates, usage.
- **Reviews:** changes waiting for approval.
- **Recycle bin:** deleted pages and folders.
- **Versions:** frozen documentation versions (see [Documentation versions](#documentation-versions)).
- **Static export:** the whole site as static HTML (see [Static export](#static-export)).
- **Storage:** disk usage and history cleanup (see [Storage](#storage-and-history-cleanup)).
- **API tokens** (see [REST API](#rest-api)).
- **Audit log** of the site, with filters and CSV export.
- **Git sync** (superadmins only, see [Git sync](#git-sync)).

**General** (superadmins):

- **Sites:** addresses and storage.
- **Local users.**
- **Superadmins.**
- **Sign-in & security** (see below).
- **Features:** switch guest links, the REST API, Git sync and the health check on or off for all
  sites (plus the health check token). Turned off, a feature disappears from the menus and its
  addresses answer 404; its settings are kept.
- **Appearance:** theme, branding, custom CSS, the PlantUML server and the draw.io editor.
- **PDF layouts.**
- **Backups** (see [Backup](#backup)).
- **Audit log** of the whole installation.
- **Update.**

In `sites.xml`, the site settings are the attributes `pdf-export="off"`,
`history="reader|editor|admin"`, `review="on"` and `stats="off"`.

## Username detection

The username comes from the web server, so pdocu has no login form. Sources are tried
in the order of `auth.sources`:

| Source    | Where it comes from |
|-----------|--------------------|
| `server`  | `REMOTE_USER`, `AUTH_USER`, `LOGON_USER` (IIS Windows auth, Apache Kerberos/basic, nginx `$remote_user`) |
| `proxy`   | `X-Remote-User` header, **only** from IPs listed in `auth.trusted_proxies` |
| `session` | the name remembered after visiting `/login/` |

`CORP\jdoe` and `jdoe@CORP.EXAMPLE` both become `jdoe`. Set `strip_domain => false`
to keep `corp\jdoe`. **Admin → Your identity** shows what the server delivers.

### IIS

1. Install URL Rewrite and PHP (FastCGI), then point the site to `public/`.
2. Choose one:
   - **All users signed in:** disable Anonymous, enable Windows Authentication.
   - **Public reading, optional sign-in:** keep Anonymous on. Unlock the auth sections once
     (see the comment in `public/web.config`). `/login/` then requires Windows auth and remembers
     the user in the session.
3. Grant `IIS AppPool\<pool>` modify rights on `data\`.

### Apache

Set `DocumentRoot` to `public/` with `AllowOverride All`. For Kerberos SSO use
`mod_auth_gssapi`, either for the whole site or only for `/login/` (see `public/.htaccess`).

### nginx

See `nginx.conf.example`, which covers basic auth on `/login/` and an `auth_request` / SSO proxy header.

## Local users

Local accounts are for people without a directory or Windows account: external partners,
installations without integrated authentication, or an emergency admin. They sign in with
user name and password at `/signin`. If Windows sign-in is also enabled, the same page offers
"Sign in with your organisation account".

- **Manage accounts** under **Admin → Users** (superadmins only). You can create, edit, disable
  or delete accounts, reset passwords, and generate a random password. A generated password is
  shown once and must be changed at first sign-in.
- **Users manage their own account** under **My account** in the user menu: password and display name.
- **Create the first admin** (or recover access) from the command line:

  ```bash
  php bin/pdocu.php user:add admin --superadmin --name="Administrator"   # asks for the password
  php bin/pdocu.php user:add jdoe --generate             # prints a one-time password; role per site
  php bin/pdocu.php user:superadmin admin                # make an existing account superadmin (--off)
  php bin/pdocu.php user:passwd admin
  php bin/pdocu.php user:list | user:disable <u> | user:enable <u> | user:delete <u> | user:unlock
  ```

- **Roles:** a local account is either a superadmin or gets its role per site: from a user entry
  with its name under the site's Roles & access, else the site's default role. `roles.xml`
  entries and directory groups do **not** apply to local accounts. A new local account can't use
  a name that `roles.xml` already lists.
- **Web-server sign-in wins:** if the web server authenticates the whole site (Windows auth),
  that identity is used.
- **Storage:** accounts are kept in `data/auth/users.json`, outside the web root and readable
  only by the server account. Passwords are hashed with Argon2id, or bcrypt where Argon2 isn't
  available, and re-hashed automatically when the algorithm changes.
- **Security:**
  - **Brute force:** after 5 failed attempts per account and IP the account is locked for 15 minutes.
    The lock doubles on each repeat, up to 2 hours, and there's an IP-wide limit too.
  - **No user enumeration:** the error message is the same whether or not the user exists, and so is the response time.
  - **Sessions:** a new session id on every sign-in. Changing the password, or disabling or deleting
    the account, ends all of that user's other sessions immediately.
  - **Password policy:** at least 10 characters with 3 of 4 character classes, and it must not
    contain the user name.
  - **Audit:** every sign-in, failure, lockout and password change is written to the audit log.
- **Configuration** is in Admin → Sign-in & security, or `config.php` → `local_users`. With local
  accounts and AD sign-in both off, the sign-in link goes straight to `/login/`.
- **Two-step verification** for local accounts: see [Sign-in & security](#sign-in--security).

## Sign-in & security

**Admin → Sign-in & security** (superadmins) sets how people sign in and how strict pdocu is.
The values are saved in `config/security.json` and take precedence over `config.php` and
`config.local.php`. **Locked out?** Delete `config/security.json` on the server; the values from
the config files apply again.

**Sign-in methods** (any combination):

| Method | What it does |
|---|---|
| Local accounts | User name and password managed in pdocu (Admin → Local users). |
| Active Directory with user name and password | The sign-in form checks the password against AD over LDAP. Works on any web server, including shared hosting with network access to a domain controller, and needs no Windows sign-in. A local account with the same name takes precedence. People can type `jdoe`, `CORP\jdoe` or `jdoe@corp.example`. |
| Windows / web server sign-in | Single sign-on through IIS Windows authentication, Kerberos or a reverse proxy (see [Username detection](#username-detection)). |

Guest links (read access without an account) are switched on and off under **Admin → Features**.

The page refuses changes that would lock you out: at least one of local, AD or Windows sign-in
stays on, and you can't turn off the method you're signed in with.

**Active Directory connection:**

- **Directory server:** `ldaps://dc01.corp.example:636`, or `ldap://` with **StartTLS**. Without
  either, passwords travel unencrypted to the directory (the protection overview warns).
- **With a service account** (recommended): pdocu finds the user below the *Base DN* with the
  *User filter*, then checks the password by binding as that user. The service account also reads
  group memberships for the role mapping.
- **Without a service account:** set the *UPN suffix*; `jdoe` then binds as `jdoe@corp.example`.
- The service account's password is stored encrypted. Leave the field empty to keep it.
- **Use AD group memberships for the role mapping** turns on the group lookup (`ldap.enabled`).
  Signed-in AD users get their role from each site's Roles & access, like Windows users.
- **Test the AD connection** checks the saved settings: server, service account and, if you give
  a name, the user search. It never checks a password.
- A wrong password counts toward the lockout. If the directory is unreachable, people see
  "cannot be reached right now"; that isn't counted, and the audit log records the cause.

**Two-step verification (MFA)** with authenticator apps (TOTP: Microsoft Authenticator, Google
Authenticator, FreeOTP, 1Password, Bitwarden …):

| Policy | Effect |
|---|---|
| Off | No second step, even for people who set it up. |
| Optional (default) | Everyone who uses the sign-in form can turn it on under **My account**. |
| Required for administrators | Admins of any site, and superadmins, must use it. |
| Required for everyone | Every sign-in with the form needs it. |

- It applies to the sign-in form: local accounts and AD sign-in. Windows / web server sign-in is
  secured by the directory and isn't asked.
- **Setting it up:** My account → Two-step verification → scan the QR code → enter a code. When
  MFA is required, people without it are guided through the set-up right after their password.
  If the policy becomes required while they're signed in, they're signed out once and set it up
  at the next sign-in.
- **Recovery codes:** 10 single-use codes are shown once after set-up. New ones can be created
  under My account.
- **Lost phone:** an admin resets it under Admin → Sign-in & security → *Accounts with two-step
  verification*, or on the server:

  ```bash
  php bin/pdocu.php mfa:list
  php bin/pdocu.php mfa:reset alice          # local account
  php bin/pdocu.php mfa:reset ad:jdoe        # AD account
  ```

- **Protection:** each code works only once. Wrong codes count toward the lockout. The keys are
  stored encrypted in `data/auth/mfa.json`, and recovery codes only as hashes.
- You can only make MFA required after you've set it up for your own account.

**Passwords and lockout:** minimum password length and character types (local accounts); failed
attempts before lockout and the lockout time.

**Sessions: when people must sign in again** (one setting for all sites):

- **Sign out after inactivity** (default 480 minutes): nothing clicked for this long means signing in again.
- **Maximum session length** (default 1440 minutes = one day, up to 30 days): after this long
  people sign in again even if they were active.
- **Stay signed in after closing the browser** (default off): the session cookie then lasts until
  the maximum session length, also across browser restarts.
- **Sign out everyone now** ends all sessions except your own, e.g. after role changes or a lost device.

This applies to sign-ins that pdocu remembers in a session: local accounts, AD, OpenID Connect,
SAML, Windows sign-in through `/login` and guest links. Users that the web server signs in on every
request (IIS Windows authentication, Kerberos) are recognized again right away. pdocu sets PHP's
`session.gc_maxlifetime` to the inactivity limit; if other PHP applications share the same session
folder, their cleanup can still end pdocu sessions early, so set `'session_dir'` in `config.php`
to a folder of its own (for example `dirname(__DIR__) . '/data/sessions'`).

**Content protection:**

- **Images from other web sites:** turn this off to show only uploaded images, so external
  servers can't see who reads which page.
- **SVG uploads.**
- **HSTS** on HTTPS.
- **Allowed host names** (`security.trusted_hosts`).

**Protection overview:** the top of the page lists what's in place and what needs attention:

- HTTPS and HSTS
- Content-Security-Policy and HTML sanitizing (XSS)
- CSRF protection and the session cookie
- SVG uploads and allowed host names
- the MFA policy, and local admins without MFA
- lockout and password rules
- AD encryption
- debug mode
- whether `data/` sits inside the web space
- the encryption key

**Encryption key:** `config/secret.key` is created on first use. It encrypts the MFA keys and the
AD service password. Back it up together with `config/`, and don't hand it out with copies of
`data/`. Without it, everyone has to set up MFA again and the AD password has to be entered again.

## Guest links (magic links)

A guest link lets people **without an account** read a site, for example colleagues who come
from an article on your helpdesk site. Whoever opens the link gets the role **reader** on that
one site until the browser session ends.

- A link never gives more than reader. It never makes anyone editor or admin, and it doesn't
  count on other sites.
- Folders and pages whose ACL requires a higher role stay hidden.
- Someone who is signed in keeps their own role. The link only matters when their role is lower
  than reader.

**Create links:** site admins do this under **Admin → Guest links**. Give each link a name,
such as the helpdesk or team it is meant for. You can also set:

- **Opens:** the page that opens first;
- **Expires:** an expiry date.

The list shows how often each link was used and when it was last used.

**Link to a specific page:** add `?to=<page path>`, e.g.
`https://docs.example.com/access/Xy…?to=network/vpn`. Or use **Link to a page** next to the link,
which builds the URL and copies it.

**Withdraw access:** *Revoke* (or the expiry date) ends access **immediately**, also for
people who opened the link earlier. Access is checked again on every request. *Delete* removes
the link from the list.

**How it works:**

- The link is `/access/<token>`, with a random 32-character token (192 bits).
- Opening it starts a new session and stores the grant there. It then redirects to the page,
  which also removes the token from the address bar. The response carries `Referrer-Policy:
  no-referrer`.
- Visitors see **Guest access** in the header, with **End guest access**.
- Links are stored in `data/auth/magic-links.json`, with the token in clear text so admins can
  copy a link again later. Creating, revoking and deleting links are written to the audit log.
- The site must require **reader** to read (`read="reader"`). On a public site the links are
  not needed. On a site that requires editor, they don't open it. Admin → Guest links warns
  about both cases.
- To turn the feature off, use **Admin → Features** or set `'magic_links' => ['enabled' => false]`.

Anyone who has the link can use it, so post it only where your audience is. A helpdesk site that
is itself only reachable internally is a good place.

## Roles and permissions

| Role   | Can |
|--------|-----|
| public | read public content (anonymous visitors) |
| reader | read content restricted to readers |
| editor | create/edit pages and folders, upload images, restore revisions |
| admin  | delete, set folder/page ACLs, site settings, roles & access, guest links, rebuild index, break locks |
| superadmin | admin on every site, plus the General menu (sites, accounts, sign-in & security, updates …) |

Within a site, the role is resolved in this order:

1. Superadmin → admin.
2. The site's `<user>` entry.
3. The highest role among the site's matching AD groups. Nested groups count, and a group can be given as a full DN or just its CN.
4. The site's `default`, else `default` in `roles.xml`.

Folder settings (`_folder.xml`) and page settings (`<acl>`) can only **raise** the
minimum read/edit role, and they apply to everything below that folder. Drafts are
visible to editors only.

## Content format

`guides/install.md` + `guides/install.xml`:

```xml
<page>
  <title>Install guide</title>
  <tags><tag>setup</tag></tags>
  <version major="1" minor="3" revision="12"/>
  <status>published</status>            <!-- draft | published | archived -->
  <created by="jdoe" at="2026-11-24T10:00:00Z"/>
  <modified by="jdoe" at="2026-11-24T11:00:00Z"/>
  <comment>last change summary</comment>
  <acl><read>reader</read><edit>editor</edit></acl>   <!-- optional -->
  <review due="2027-03-01"/>                          <!-- optional: check the page again by then -->
  <attachments>                                     <!-- optional -->
    <file name="network-plan.pdf" size="48213" by="jdoe" at="2026-11-28T10:00:00Z">Network plan (v2).pdf</file>
  </attachments>
</page>
```

- `revision` increases on every save; major/minor are set by the editor.
- `index.md` is the folder's introduction page.
- Images live in the folder's `_media/` and are referenced relatively (`_media/x.png`).
- Attachments are stored in the same `_media/` under a readable name (`network-plan.pdf`).
  The descriptor lists them with the original file name, which is shown on the page.
- Names are lowercase `a-z 0-9 - _`, which behaves the same on NTFS and Linux.

You can also add or edit files directly on disk. Then use **Admin → Rebuild search index**.

### Writing pages

Besides standard Markdown (GitHub flavour: tables, task lists, strikethrough):

| Write | You get |
|-------|---------|
| `> [!NOTE]` / `[!TIP]` / `[!IMPORTANT]` / `[!WARNING]` / `[!CAUTION]` on the first line of a quote | a coloured callout box |
| `[TOC]` on a line of its own | a table of contents of the page's headings |
| ` ```mermaid ` code block | a Mermaid diagram, drawn in the browser |
| ` ```plantuml ` code block | a PlantUML diagram (needs a PlantUML server, Admin → Appearance) |
| `{{snippet name}}` on a line of its own | the text of a reusable snippet (Admin → Templates & snippets) |
| `{{include path}}` on a line of its own | the text of another page (relative or `/absolute` path; only for readers who may read it) |
| `$E = mc^2$` inline, `$$ … $$` or a ` ```math ` block | a math formula (KaTeX, bundled) |
| `[text](other-page)`, `[text](../folder/page#section)`, `[text](/folder/page)` | links to other pages (relative, or from the site root) |

Every heading gets a `#` permalink on hover; clicking it copies the address of that section.

**Includes:** the included page's leading `# title` is left out and its relative links and images
are adjusted to the including page. Readers who may not read the included page see a "page not
found" box instead (the same as for a missing page). Includes follow when the page is moved, and
the link report counts them.

**Math:** `$…$` is a formula only when no space follows the opening and none precedes the closing
`$`, and the closing `$` is not followed by a digit — "costs $5 and $10" stays text. Formulas
are drawn in the browser with KaTeX; in PDF and HTML exports they appear as their TeX source
(the static export draws them).

**draw.io diagrams:** the editor's **◇ Diagram** button opens draw.io. The diagram is saved as a
PNG in `_media/` that contains the drawing itself, so it shows everywhere like an image (also in
PDF exports) and the same button opens it again for editing (it lists the diagrams of the page).
By default the editor is loaded from `https://embed.diagrams.net`; it runs in the browser and the
diagram is not sent to that server. **Admin → Appearance → Diagrams** sets your own server
(e.g. `docker run -d -p 8443:8443 jgraph/drawio`) or `off`.

PlantUML: pdocu (not the reader's browser) sends the diagram text to the configured server and
caches the image in `data/cache/diagrams`. For internal documentation run your own server, e.g.
`docker run -d -p 8080:8080 plantuml/plantuml-server:jetty`. In PDF and HTML exports Mermaid and
PlantUML diagrams appear as their source text (the static export draws Mermaid diagrams).

### Page templates and snippets

**Admin → Templates & snippets** (site admins):

- **Page templates** are offered in the *Create* form of every folder. Four come built in (how-to
  guide, runbook, meeting notes, release notes, in the user's language); they can be changed, and
  deleting the change brings the original back. Placeholders: `{{title}}`, `{{date}}`, `{{user}}`.
- **Snippets** are text blocks that pages include with `{{snippet name}}` — a support contact,
  a disclaimer, a version table. Change the snippet once and every page shows the new text.

Stored as Markdown in `data/sites/<site>/templates/` and `…/snippets/`.

### Moving and renaming

**⋯ → Move / rename** on a page (editors of the page and the target folder) or a folder (admins):

- links to it in every other page are rewritten (each changed page gets a new revision),
- the moved page's own relative links and images are adjusted; the images it uses are copied into
  the new folder's `_media/`,
- the history, a pending review and the search index move along,
- the old address answers with a redirect to the new one (`data/sites/<site>/redirects.json`).

### Recycle bin

Deleting a page or a folder (admins; folders may now contain pages) moves it to the site's
recycle bin (`data/sites/<site>/trash/`). **Admin → Recycle bin** restores items to their old
place or deletes them for good. `php bin/pdocu.php trash:purge --days=90` empties old items, e.g.
from cron. Pages deleted with earlier versions are listed there too, with a link to their history.

### Find & replace

**Admin → Find & replace** searches the Markdown of all pages (optionally one folder; plain text or
a regular expression, with or without case). It shows the matches first; you choose the pages, and
each changed page gets a new revision that can be undone in its history. Pages that are being
edited are skipped.

### Review and approval

Optional per site (**Admin → Site settings → Review and approval**). When on:

- changes by editors — including new pages, API writes and edits of the start page — wait in
  **Reviews** instead of being published. Readers keep seeing the published version;
- the author can keep editing the pending version or withdraw it; editors see a notice on the page;
- site admins open the change (preview and differences), then **approve** (published as a new
  revision under the author's name) or **reject** it, with an optional note the author sees;
- admins' own changes are published directly.

Pending changes live in `data/sites/<site>/review/`.

### Several approvals (four-eyes principle)

In a folder's settings (admins), **Approvals required** (1–3) applies to the folder and everything
below it. Every change there — also by admins, also through the API — waits in **Reviews** until
that many admins other than the author have approved it. Approvals are counted per pending
version: when the author changes the pending text, the approvals start again. Moving, importing
and find & replace (admin tools) are not held back.

### Translations

Pages can exist in several languages:

- **⋯ → Translate** on a page copies it as a draft in another language (a page next to it, e.g.
  `install-de`, or in another folder) and opens the editor. In the editor, **Language** and
  **Translation of** can also be set by hand.
- Readers see the languages of a page as a bar under the title, and a hint when the page exists in
  their interface language. Translations in the same folder as their original are not listed
  separately in the navigation.
- When the original changes, its translations show **outdated** until a translator ticks
  *This translation is up to date with the original* in the editor.
- Moving the original keeps its translations linked.

Stored in the page's XML descriptor: `<language>de</language>` and
`<translation of="guides/install" rev="7"/>`.

### Review dates

The editor has an optional **Review by** date. When it has passed, editors see a notice on the
page, and **Admin → Reports → Review dates** lists due pages together with pages that were not
changed for a chosen number of months.

### Navigation order

Editors click **Reorder** below the navigation, drag pages and folders within their folder and
click **Done**; the order is saved right away. It is the *sort position* of the folder settings
and page metadata (no new page revision). Items with the same position are listed folders first,
then by title.

## Editor

Toast UI Editor (bundled, no CDN):

- Toggle between Markdown and WYSIWYG at the bottom right. The last mode is remembered.
- Paste or drop an image and it is uploaded to `_media/`.
- Formatted text pasted from a web page or Word is converted to Markdown.
- Embedded `data:` images are uploaded when you save.
- While you edit, the page is locked (15 min, renewed automatically). If someone saved
  in the meantime, the save is refused with a conflict message and your text is kept.
- **Ctrl+S** saves.
- On screens 1000 px and wider, the page settings sit right of the editor; on smaller screens
  above it.

### Image gallery

The **Images** tab next to the editor (below the editor on small screens) shows the images in the
folder's `_media/`, newest first, filtered to *In this text* or *All in the folder*:

- Badges: **in text** (used in what you are editing), **N other page(s)** (hover for the list; pages
  you may not read are only counted) and **unused**.
- **Click an image** (or *Insert*) to insert it at the cursor, in Markdown and WYSIWYG mode.
- For images in the text: **Alt text** changes the description of every occurrence, **Replace**
  uploads a new image and points every occurrence to it, **Remove from text** takes it out.
- **Delete** removes the file; only offered and allowed when no page uses it.
- **Upload** adds images (several at once); pasted and dropped images appear right away too.

Text changes take effect when you save; deleting a file happens immediately. Older revisions in
the history are not checked, so a deleted image is missing there.

### Reading

- **Favorites and recently viewed:** the ☆ button next to a page or folder adds it to the
  favorites in the user menu, which also lists the pages viewed last (signed-in users, across all
  sites). Stored per person in `data/auth/lists/`.
- **Breadcrumbs** above the page, **previous / next** page of the folder below it, and
  **related pages** (pages that share tags).
- **⋯ menu:** copy the page's address, print (a print stylesheet leaves out navigation and
  buttons), move / rename, delete.
- **Keyboard shortcuts:** `/` search, `e` edit, `h` history, `[` and `]` previous / next page,
  `g h` start page, `?` shows the list.
- Light / dark mode and the theme are chosen per user (header menu and **My account**).

### Attachments

Below the editor, **Attachments** takes files from the file picker or by drag and drop. Several
files can be added at once.

- **Saving:** files are uploaded right away and appear on the page, in a list below the text,
  once you save. The list is part of the page's history, so restoring an older revision brings
  its attachments back.
- **Name and link:** the name shown on the page can be changed. The link button also inserts a
  link to the file into the text.
- **Removing:** removing an attachment takes it off the page. The file itself stays in
  `_media/`, because older revisions may still list it.
- **Opening:** PDFs open in the browser's viewer, with a separate download button. All other
  types are always downloaded and never shown by the browser.
- **Access:** an attachment can be opened by anyone who may read a page that lists it. On a page
  with stricter read rights than its folder, other folder readers can't download it.
- **Search and export:** attachment names are searchable. Exports add an "Attachments" list:
  the ZIP export includes the files, while single-page HTML and PDF exports link to the site.

**Allowed types:** PDF, Office and OpenOffice files, text, CSV, Markdown, JSON, XML, YAML, archives
(zip, 7z, gz, tar), images, audio and video, Visio, Project, Outlook (msg/eml), draw.io, CAD
(dwg/dxf/step). Scripts, programs and web pages (`.php`, `.exe`, `.js`, `.html`, `.svg` …) are
always refused, whatever the configuration says. The same applies to files whose *content* is a
program or HTML, whatever their name.

```php
// config/config.local.php
'attachments' => [
    'enabled' => true,                     // false: no new uploads (existing ones stay)
    'max_bytes' => 50 * 1024 * 1024,
    'types' => ['pdf', 'docx', 'xlsx', 'pptx', 'zip', 'dwg'],   // replaces the built-in list
],
```

**Size limit:** an upload must pass four limits. The editor shows the smallest of pdocu's and
PHP's.

| Limit | Default | Where |
|---|---|---|
| pdocu | 20 MB | `attachments.max_bytes` |
| PHP | 2 MB / 8 MB | `upload_max_filesize`, `post_max_size` in php.ini |
| IIS | 20 MB here (30 MB IIS default) | `maxAllowedContentLength` in `public/web.config` |
| nginx | 20 MB here (1 MB nginx default) | `client_max_body_size` |

To allow larger files, raise all four.

## Search

- The search box searches the current site. On the search page you can switch between
  **this site** and **all sites**. The start page `/start` always searches all sites.
- Results only include pages the user may read. Each site is checked with that site's own
  ACL and the user's role on that site.
- If a site is opened through its own host name, search stays within that site.

## Branding

**Admin → Appearance** (superadmins only) sets:
- the **theme** (see below);
- the **application name** shown in the header, page titles and PDF exports;
- an optional accent colour (otherwise the theme's own);
- a tagline and a footer text;
- **custom CSS**, loaded after the theme on every page. `<` and `@import` are removed, so it
  can't close the `<style>` element or load remote stylesheets.

Each site's own name is set under **Admin → Sites**. Settings are stored in `config/settings.json`.

## Themes

A theme sets the look and layout of every page. It is a folder in `themes/`:

```
themes/<id>/theme.json          name, description, author, version, scheme, preview colours
themes/<id>/theme.css           loaded after the base styles (optional)
themes/<id>/templates/*.twig    replaces any template of templates/ (optional)
themes/<id>/assets/…            images and fonts for theme.css (optional)
```

Included themes:

| Theme | Look |
|---|---|
| `default` (Modern) | the standard look |
| `corporate` | coloured header bar, square corners, full-width footer (overrides one template block) |
| `book` | serif type, narrow centred reading column, paper colours |
| `compact` | small type, narrow navigation, full-width content |
| `handbook` | navigation on the right, large centred search |
| `midnight` | always dark |
| `dusk` | between light and dark: slate greys with light text, always this mid tone |
| `forest` | calm greens, rounded shapes, light mint navigation |
| `harbor` | dark navy header and navigation next to a bright reading area, teal accent |
| `contrast` | high contrast for accessibility: black on white / yellow on black, larger text, underlined links, strong focus outlines |
| `console` | always dark, terminal style: monospaced type, phosphor green, square corners |

**Choosing a theme**

- Admin → Settings sets the global theme.
- Admin → Sites → edit can give one site its own theme, stored as `theme="…"` in `sites.xml`.
- Signed-in users, both local accounts and Windows/directory users, can pick a personal theme
  under **My account**. It applies to them on every site, and "Site default" goes back to the
  administrators' choice. Choices are stored in `data/auth/preferences.json`, per identity,
  so a local `jdoe` and `CORP\jdoe` are separate. To turn personal themes off, untick
  "Let users choose their own theme" in Admin → Settings.
- *Preview* on a theme card (or `?theme_preview=<id>` on any URL) shows a theme to you only,
  while you browse. `?theme_preview=off` ends the preview.

The order of precedence is: admin preview, then the user's own theme, then the site theme, then
the global theme, then Modern.

**Light / dark:** readers choose System, Light or Dark with the sun/moon button in the header.
The choice is kept in a cookie. Signed-in users can also set it under **My account → Appearance**,
and the header button saves into the account as well. That choice is stored in
`data/auth/preferences.json` and follows the user to every site and device. A theme with `"scheme": "dark"` or `"light"` in `theme.json`
is fixed, and the button is hidden.

**Language:** the UI language is chosen in this order: the language menu in the header (`?lang=`),
then the signed-in user's language from **My account → Language**, then the language picked
earlier in this session, then the site's default language, then the browser's `Accept-Language`,
then `default_lang` in the config. "Automatic" in the account removes the saved language. Once a
user has saved a language, the header's language menu updates it too.

**Writing a theme**

1. Copy an included theme, e.g. `themes/compact` to `themes/acme`, and edit `theme.json`.
   The folder name is the id: `a-z 0-9 _ -`.
2. In `theme.css`, override the design tokens from `public/assets/css/app.css`, for example
   `--accent`, `--bg`, `--bg-side`, `--fg`, `--border`, `--font`, `--radius` and `--header-h`.
   Set dark-mode values under `:root[data-scheme="dark"] { … }`.
3. Refer to files in `assets/` with relative URLs, e.g. `url(assets/logo.svg)` or
   `url(assets/fonts/inter.woff2)`. Only css, png, jpg, gif, webp, svg, ico, woff and woff2 are
   served. Remote fonts and stylesheets are blocked by the Content-Security-Policy, so bundle
   them.
4. To change the markup, put a template with the same name in `templates/`. The easiest way is
   to extend the original and replace single blocks:

   ```twig
   {% extends '@base/layout.twig' %}
   {% block footer %}{% endblock %}
   {% block after_shell %}<footer class="my-footer">{{ footer_text }}</footer>{% endblock %}
   ```

   Blocks of `layout.twig`:
   - `head_extra`, `body_class`
   - `topbar`, `brand`, `search`, `userbar`
   - `sidebar`
   - `before_content`, `after_content`
   - `footer`
   - `after_shell` (full width, below everything)
   - `body_end`

   Any other template, such as `page.twig` or `start.twig`, can be overridden in the same way.

Theme templates run with the same rights as pdocu itself, so only install themes you trust.
Themes can't be uploaded through the UI. In production, Twig caches compiled templates in
`data/cache/twig`; empty that folder after changing a theme's templates. A different themes
folder can be set with `'themes_dir'` in `config.php`.

## PDF layouts

**Admin → PDF layouts** manages named layouts (`config/pdf-layouts.xml`, logos in `data/pdf/`).
Each layout has:
- paper size and orientation, and the four margins;
- custom **header HTML**, **footer HTML** and **CSS**;
- an optional logo, cover page, and table of contents for folder exports.

The export menu lists all layouts. Each site can set a default layout in its site settings.
**Preview** renders a sample document with the layout.

Placeholders for header and footer:

| Placeholder | Value |
|---|---|
| `{app}` `{site}` `{title}` `{path}` | application name, site name, document title, path |
| `{version}` `{revision}` `{status}` `{author}` `{modified}` | taken from the page descriptor |
| `{date}` `{datetime}` | export date |
| `{page}` `{pages}` | current page number, total page count |
| `{logo}` | the uploaded logo |

Header and footer HTML are rendered into the page margins (`#pdf-header`, `#pdf-footer`),
so make the top and bottom margins large enough. Placeholder values are HTML-escaped. Scripts,
event handlers, frames and external URLs are removed, and so are `@import` and `url()` in the CSS.
dompdf runs with JavaScript, PHP and remote loading disabled, inside a chroot.

## Security

Defaults that need no configuration:

| Threat | Protection |
|---|---|
| XSS in content | Markdown is rendered and then sanitized (allow-list of tags and attributes, only http/https/mailto links, `rel="noopener noreferrer"`). All templates auto-escape. |
| XSS / injection, defence in depth | Strict **Content-Security-Policy**: scripts from the site itself only, no inline scripts, no plugins, `frame-ancestors 'self'`, `base-uri` and `form-action` restricted. |
| CSRF | Per-session token on every POST, plus an `Origin` / `Sec-Fetch-Site` same-origin check. Session cookie is `SameSite=Lax`. |
| Session hijacking / fixation | HttpOnly cookie, Secure on HTTPS, strict mode, new id at sign-in and sign-out, idle and absolute timeout. |
| Clickjacking, MIME sniffing | `X-Frame-Options: SAMEORIGIN`, `X-Content-Type-Options: nosniff`. Also `Referrer-Policy`, `Permissions-Policy`, COOP/CORP. HSTS is sent on HTTPS. |
| Path traversal | Every path is validated: lowercase names only, no `..`, no Windows reserved names, `_media` paths are checked. |
| Malicious uploads | MIME type sniffed from content, image decoded, pixel limit (decompression bombs), generated file names. SVG is off by default; if enabled, active content is rejected and the file is served sandboxed. |
| XXE / entity expansion | XML containing a DOCTYPE is rejected; no network access while parsing. |
| SQL injection | Not applicable: pdocu uses no database, so there are no queries to inject into. |
| Host header injection | Optional `security.trusted_hosts` allow-list. |
| Information leakage | No error details unless `debug`; `X-Powered-By` is removed; HTML pages are `Cache-Control: no-store`. |
| Spoofed identity | Proxy user headers are accepted only from `trusted_proxies`. `dev_user` only works with PHP's built-in development server. |
| Password attacks (local accounts) | Argon2id/bcrypt hashes, lockout after repeated failures, no user enumeration, password policy, sessions end when the password changes. |
| Stolen passwords | Optional or required two-step verification (TOTP) for form sign-ins, single-use codes, hashed recovery codes, keys encrypted at rest. |
| AD sign-in | Empty passwords are refused before any bind (LDAP would treat them as anonymous), user input is LDAP-escaped, only "invalid credentials" counts as a wrong password. |
| Traceability | The audit log `data/audit.log` records saves, deletes, restores, uploads, and role, site, layout and settings changes. The site admin page shows recent activity. |

Admin → Sign-in & security shows these protections as a check list.

For production:
- Use HTTPS.
- Set `security.trusted_hosts`.
- Keep `debug` off.
- Make sure only `public/` is the web root.

## Importing: Word, PDF, Confluence, DokuWiki

**Admin → Import** (site admins), or on the command line for large imports:

| Source | Result |
|---|---|
| Word `.docx` | one page: headings, bold / italic / strike, lists, links, tables, images |
| PDF | one page with the text, page by page (check headings and lists afterwards) |
| Markdown, HTML | one page |
| ZIP of a **Confluence** space export (Space tools → Content tools → Export → HTML) | the page tree; images and attachments into `_media/`, links between pages rewritten, info / tip / note / warning macros as callouts, code macros as code blocks |
| ZIP of a **DokuWiki** `data/` folder (with `pages/` and `media/`) | namespaces as folders, `start` pages as folder introductions; DokuWiki syntax converted (headings, emphasis, links, images, lists, tables, `<code>` / `<file>`) |

Existing pages are kept (listed as skipped) unless *Overwrite* is ticked; the same source gives the
same addresses, so an import can be repeated.

```sh
php bin/pdocu.php import:file      handbook.docx       --site=erp --into=manuals
php bin/pdocu.php import:file      ./exported-pdfs/    --site=erp --into=archive
php bin/pdocu.php import:confluence Confluence-space-ERP.zip --site=erp [--overwrite] [--dry-run]
php bin/pdocu.php import:dokuwiki  /var/www/dokuwiki   --site=wiki --into=old-wiki
```

## Importing from Typemill

`bin/pdocu.php import:typemill` copies a Typemill site (v1 or v2) into a pdocu site. Point it
at the Typemill folder that contains `content/`, `media/` and `settings/`:

```
php bin/pdocu.php import:typemill /var/www/typemill --site=handbook --dry-run
php bin/pdocu.php import:typemill /var/www/typemill --site=handbook --host=handbook.docs.example.com \
    --base-url=https://old-docs.example.com --users
```

| Option | Meaning |
|---|---|
| `--site=<id>` | target site; created if it does not exist (title and language from Typemill's settings) |
| `--title`, `--host` | title / host name for a newly created site |
| `--into=<folder>` | import below a folder of the site instead of its root |
| `--base-url=<url>` | the old public URL (comma-separated list allowed); absolute links to it become internal links |
| `--author=<name>` | author for pages without `author` meta |
| `--overwrite` | replace existing pages (default: existing pages are kept and reported) |
| `--users` | import Typemill accounts as local users |
| `--no-attachments` | don't import linked files as attachments (their links point to the old site) |
| `--dry-run` | report only, write nothing |

What is converted:

- **Structure:** folders and pages keep Typemill's order (`01-`, `02-` prefixes) and get clean
  names (`01-Getting Started` becomes `getting-started`). A folder's `index.md` becomes its
  landing page.
- **Metadata:** `navtitle`/`title` becomes the page title (or the first `# heading`, which is
  removed because pdocu shows the title itself). `author`, `created`/`time` and `tags` are
  kept. Version 1.0, revision 1.
- **Drafts:** pages that only exist as `.txt` are imported with status *draft*. Unpublished
  changes of published pages are not imported; the report lists them.
- **Images:** images under `media/live|original/…` are copied into the page folder's `_media/`
  and checked like uploads.
- **Files:** files a page links to (`media/files/manual.pdf`, Typemill's download links) become
  [attachments](#attachments) of that page. The link in the text points to the copy. A file
  linked from several pages in a folder is stored once and listed on each of them. The same
  rules as for uploads apply: allowed types, content check and `attachments.max_bytes`. Files
  that are refused (e.g. `.exe`, `.ps1`) are reported, and with `--base-url` their links keep
  pointing to the old site. Files that no page links to are not imported.
- **Links:** `/folder/page` and `<base-url>/folder/page` links are rewritten to the new paths.
  Links that can't be resolved are reported.
- **Typemill syntax:**
  - notices (`! text`) become blockquotes;
  - `{.class}`/`{#id}` attributes and `[TOC]` are removed;
  - shortcodes `[:name …:]` are removed and reported;
  - code blocks are left untouched.
- **Users** (`--users`): `settings/users/*.yaml` become local accounts. administrator becomes
  admin; manager, editor, author and contributor become editor; everyone else becomes reader.
  Typemill stores normal PHP password hashes, so existing passwords keep working. Existing
  pdocu accounts are never changed.

The search index of the site is rebuilt at the end. Running the import again skips pages that
already exist, unless you pass `--overwrite`.

## Updating

An update replaces the **program files** and keeps the **installation's own files**.

| Replace (program) | Keep (this installation) |
|---|---|
| `bin/` `src/` `templates/` `lang/` `public/` `docs/` | `data/` (all content, history, users, preferences, audit log) |
| `themes/` (the bundled themes) | `config/config.local.php` |
| `config/config.php` (defaults only) | `config/sites.xml`, `roles.xml`, `settings.json`, `pdf-layouts.xml` |
| `composer.json`, `composer.lock`, `vendor/` | your own themes in `themes/<id>/`, and `public/web.config` if you changed it |

Put every change of your own in `config.local.php`, never in `config.php`, so updates don't
overwrite it. Give your own themes ids that aren't used by the bundled ones. The file formats
stay compatible, so there is no migration step.

### Version number

The program version is kept in the file `VERSION` (for example `1.0.0`). It appears in the page
footer as *pdocu 1.0.0*. Superadmins see the exact commit when they hover over it, and the
number links to Admin → Update. To show the number to superadmins only, set
`'show_version' => false` in `config.local.php`. `php bin/pdocu.php version` prints the
version and the commit.

**Releasing a version:**

1. Raise the number in `VERSION` (`1.2.0` for new features, `1.1.1` for fixes).
2. Move the *Unreleased* entries in `CHANGELOG.md` under the new version.
3. Commit, tag and push: `git tag v1.2.0 && git push && git push --tags`.
4. Publish a GitHub release for the tag (*Releases → Draft a new release*, or
   `gh release create v1.2.0 --notes-file …`).

Publishing the release starts the GitHub Action *Release package*. It builds the release
package and attaches it to the release (see [Release packages](#release-packages)).
Installations with `updater.ref = 'release'` only get published releases. With `'main'`, they
follow every push.

### Built-in updater (recommended)

pdocu updates itself from the GitHub repository set in `config.php → updater` (`repo`, `ref`).
On the server, in the installation folder, run it with an account that may write the program files:

```bash
php bin/pdocu.php update:check            # installed vs. newest version, list of changes (exit code 10 = update available)
php bin/pdocu.php update --dry-run        # what would be added / changed / deleted
php bin/pdocu.php update                  # install it
php bin/pdocu.php update:rollback         # back to the version before the last update
```

What `update` does:

1. It asks GitHub which commit `ref` points to. That can be a branch (`main`), a tag (`v1.2.0`)
   or `release` (the newest published release). `--ref=…` overrides it for one run, and
   `--force` reinstalls the current version.
2. It downloads that version and checks that it really is pdocu. When the release has a
   **release package** (`pdocu-x.y.z.zip`, with `vendor/`), it downloads that and checks its
   SHA-256 digest. Otherwise it downloads the source archive of the commit. `updater.source`
   controls this: `'auto'` (default), `'package'` (packages only) or `'archive'` (never
   packages).
3. It writes **program files only**. It never touches `data/` (except `data/web.config`),
   `config.local.php`, `sites.xml`, `roles.xml`, `settings.json` or `pdf-layouts.xml`. It
   writes `vendor/` only from a release package. Files that the new version no longer contains
   are deleted.
4. It treats **server configuration that you changed** (`public/web.config`,
   `public/.htaccess`, `config/`/`bin/`/`data/` `web.config` and `.htaccess`) separately: it
   keeps your copy and writes the new one beside it as `*.new` for you to compare. On the very
   first update there is no record yet of what was installed, so every differing copy of these
   files is treated as changed.
5. From a source archive, it runs **`composer install --no-dev`** when `composer.lock` changed
   (release packages need no Composer). Before any file is
   replaced, it checks that Composer runs. Set `updater.composer` (for example
   `'php C:/tools/composer.phar'`), or put `composer.phar` into the installation folder. If
   Composer is not available, use `--skip-composer` and copy `vendor/` yourself.
6. It **backs up** every file it replaces or deletes to `data/update/backups/`, keeping the
   last 5. If something fails halfway, it restores the previous files automatically.
   `update:rollback` does the same later.
7. While files are being replaced, visitors get a short *"being updated"* page with status 503.
   Afterwards it clears the caches.

**GitHub token (optional):** the repository is public, so no token is needed. Set one only for
a private fork, or if the server hits GitHub's limit of 60 anonymous API requests per hour.
Create a fine-grained token (*Contents: read-only*) and put it in `config.local.php`:

```php
'updater' => ['token' => 'github_pat_…'],
```

You can also set the environment variable `PDOCU_GITHUB_TOKEN` for the shell that runs the
update. The **Admin → Update** page reads `config.local.php` only, so put the token there if
you want that page to check for updates too.

**Admin → Update** (superadmins) shows the installed version and checks GitHub for a newer
one, with the list of changes. On a normal server you install with the command above, because
the web server account normally may not write the program files, and it shouldn't. On shared
hosting, the page can install updates itself (see the next section).

**Git checkouts:** if the installation folder contains `.git`, `update` runs
`git pull --ff-only` instead of downloading. It also runs Composer when `composer.lock`
changed and clears the caches. Git uses its own credentials. To go back, use
`git reset --hard <commit>`.

### Shared hosting (no shell, no Composer)

Many hosting plans only offer FTP and a web panel. There is no SSH, Composer or git, and often
PHP's `proc_open()` is disabled. pdocu still works there. It comes with a one-file installer, a
setup wizard in the browser and updates from **Admin → Update**.

**Install with the one-file installer (recommended):**

1. Choose **PHP 8.2 or newer** in the hosting panel.
2. Download `pdocu-install.php` from the
   [newest release](https://github.com/ploplu/pdocu/releases/latest).
3. Upload **only this file** into the empty folder that should hold pdocu, e.g.
   `public_html/docs/`. Then open it in the browser: `https://example.com/docs/pdocu-install.php`.
4. Check the requirements it lists, then click **Download and install**.
   - The installer downloads the newest release package, which includes `vendor/`, and checks
     its SHA-256 digest.
   - It unpacks the package into the folder and deletes itself.
5. Open the folder (`https://example.com/docs/`). The **setup wizard** starts.
   - To prove that the installation is yours, enter the one-time code from
     `data/setup-code.txt`. Open that file with FTP or the panel's file manager. After five
     wrong attempts the file gets a new code.
   - Then enter the name of the documentation, the first site, who may read it (everybody, or
     signed-in users and guest links) and the language.
   - Next, create the administrator account and choose whether updates may be installed
     from the browser.
   - **Install** writes `config/config.local.php`, `config/sites.xml` and `config/roles.xml`
     and creates the first site with a home page and the admin account. It then signs you in.

The wizard only appears on a fresh installation: no `config.local.php`, `roles.xml`,
`sites.xml` or local accounts yet. Existing installations are never redirected to it.

**Installing without the installer:** download `pdocu-x.y.z.zip` (the package, not "Source
code"). Upload it, unpack it with the panel's file manager, and open the folder. The setup
wizard starts the same way.

**Sub-folders are safe.** pdocu can sit inside the web space, e.g. `public_html/docs/`, without
the document root pointing at `public/`:

- The `.htaccess` in the pdocu folder routes every request into `public/`.
- `config/`, `data/`, `src/`, `vendor/`, `templates/`, `lang/`, `themes/`, `bin/` and `docs/`
  carry their own `Require all denied` in case the routing is ever bypassed.
- pdocu detects the sub-folder by itself and builds clean addresses such as
  `example.com/docs/p/…`, without `/public`. No `base_path` setting is needed.
- The installer keeps what the host had in an existing `.htaccess`, such as the line that
  selects the PHP version.

On hosts without Apache `.htaccess` support (nginx, IIS), point the domain or sub-domain at
`public/`.

After installing, check that `https://example.com/docs/data/setup-code.txt` and
`…/config/config.php` answer with 403 or 404.

**Updates from the browser:** if you enabled them in the wizard, Admin → Update shows
**Install x.y.z** when a newer release exists. Otherwise, set them in
`config/config.local.php`:

```php
'updater' => [
    'ref' => 'release',       // published releases only
    'source' => 'package',    // always the package with vendor/: Composer is not needed
    'web' => true,            // "Install" and "Restore previous version" buttons in Admin → Update
],
```

The update runs in the browser request:

- It downloads the package and checks its digest.
- It saves the files it replaces to `data/update/backups/` and puts the new ones in place.
  Visitors see a short "being updated" page meanwhile.
- It clears the caches and resets OPcache.
- It usually takes a few seconds and needs about 10 MB of memory.

**Restore previous version** undoes the last update.

The page lists anything that stands in the way, such as files that aren't writable for PHP or a
git checkout. On shared hosting PHP normally runs as your own account, so it may write the
program files. On a server where it may not, keep `web` off and use the command line.

### Release packages

A release package `pdocu-x.y.z.zip` contains the program files of a release plus `vendor/` (the
PHP libraries, installed with `composer install --no-dev`). It doesn't contain tests or the
screenshots. Everything is in one folder `pdocu-x.y.z/`.

- **Built automatically:** when a GitHub release is published, the workflow
  `.github/workflows/release-package.yml` builds the package and attaches it to the release,
  together with the one-file installer `pdocu-install.php`.
  It refuses to run when `VERSION` doesn't match the tag. For an existing release, run it by
  hand: *Actions → Release package → Run workflow*, with the tag.
- **Built by hand** (in a git checkout, with Composer):
  ```bash
  php bin/pdocu.php release:package [--ref=v1.2.0] [--out=build]
  gh release upload v1.2.0 build/pdocu-1.2.0.zip
  ```

### Manual update

**1. Back up** `data/` and `config/` (see [Backup](#backup)).

**2. Copy the new program files.** Choose one of these:

- **Git:** on the server, `git clone` once, then `git pull` for each update.
  The repository contains the program only. Its `.gitignore` leaves out everything the
  installation keeps (all of `data/`, `config.local.php`, `sites.xml`, `roles.xml`,
  `settings.json`, `pdf-layouts.xml`, `vendor/`), so a pull never touches content or what
  the admins changed. Line endings are LF on Windows and Linux (`.gitattributes`).
- **Linux, from your machine:**
  ```bash
  rsync -av --exclude=/data/ --exclude=/config/config.local.php --exclude=/config/sites.xml \
        --exclude=/config/roles.xml --exclude=/config/settings.json --exclude=/config/pdf-layouts.xml \
        --exclude=/.idea/ --exclude=/tests/ --exclude=/vendor/ ./ user@server:/srv/pdocu/
  ```
  Without `--delete`, files you added on the server (your own themes) are never removed.
- **Windows / IIS:** copy the new files into a folder (`C:\pdocu-new`), then:
  ```bat
  robocopy C:\pdocu-new D:\sites\pdocu /E /XD data .idea tests vendor ^
           /XF config.local.php sites.xml roles.xml settings.json pdf-layouts.xml
  ```
  `/E` copies subfolders and never deletes. Avoid `/MIR`, because it would delete `data/`.
- **PhpStorm:** Tools → Deployment → Configuration (SFTP/FTP/a mapped share). Under
  *Excluded Paths*, add `data`, `vendor`, `tests`, `.idea` and the config files from the table.
  Then use *Upload to …* on the project folder.

**3. On the server, in the installation folder:**

```bash
composer install --no-dev --optimize-autoloader   # only needed when composer.lock changed
php bin/pdocu.php cache:clear
php bin/pdocu.php check
```

If the server can't reach Packagist, run the same `composer install --no-dev` locally and copy
`vendor/` along.

**4. Reload PHP** if OPcache is set to `opcache.validate_timestamps=0`. On IIS, recycle the
application pool; with nginx/Apache + PHP-FPM, run `systemctl reload php8.3-fpm`. With the
default OPcache settings, changes are picked up within seconds anyway.

Compiled templates are checked against the template files on every request, so a forgotten
`cache:clear` doesn't leave old pages behind. Still, clearing the cache after an update is good
practice.

## Reports, statistics and audit log

**Admin → Reports** (site admins):

- **Links:** broken links to pages and files (with the new place when the target was moved),
  pages that no other page links to, and files in `_media/` that no page uses (can be deleted).
- **Review dates:** see above.
- **Usage:** page views per day, the most read pages, what people searched for and which searches
  found nothing. Collected only when the site setting *Count page views and searches* is on;
  stored anonymously in `data/sites/<site>/stats/` (page, day, search words — no user names, IP
  addresses or cookies; bots are skipped). **Show all** lists the views of every page.
- **Contributions:** per user, how many pages they created, edited, edited as a *minor edit*,
  deleted and reverted (restored an older revision), and the sum of those as *contributions*;
  plus the most changed pages. Periods: 7, 30, 90, 365 days or all time. Counted are published
  changes from the editor and the API, approved reviews (for the author), deleted pages and
  restores; moves and automatic link updates are not. Stored in `data/sites/<site>/stats/contrib/`
  (always on, as the same names are in the page history anyway).

**Minor edits:** the editor has a *Minor edit* checkbox next to the change comment (for typos and
formatting). Minor edits are marked “m” in the page history and counted separately; through the
API send `"minor": true`.

**Admin → Audit log** shows the security-relevant events of the site (saves, deletions, moves,
reviews, imports, role and setting changes, API tokens, sign-ins); superadmins see every site under
General → Audit log. Filter by user, event, date and text; **Export CSV** downloads the selection.
The log itself is `data/audit.log` (JSON lines).

## Documentation versions

**Admin → Versions** (site admins) freezes the current content as a read-only version, e.g. `2.1`
when it is released, and the live content continues as the next version:

- Readers switch with the version picker above the navigation; it keeps the page when it exists in
  the other version. Old versions show a notice with a link to the current one.
- Version addresses: `/v/2.1/p/guides/install` (with a site prefix: `/s/erp/v/2.1/…`). Nobody can
  change a version; edit buttons are hidden and changes are refused.
- Each version has its own search. Page histories are not copied.
- Stored in `data/sites/<site>/versions/<slug>/` (content and search index) and `versions.json`
  (names, and the name of the live content, e.g. "2.2 (next)").
- `php bin/pdocu.php version:create --site=<id> --slug=2.1 --label="Version 2.1"`, `version:list`,
  `version:delete`.

## Static export

**Admin → Static export** downloads the whole site as static HTML in a ZIP file: one file per page
(`guides/install.html`, `guides/index.html`), the navigation tree, breadcrumbs, previous / next,
a search over all pages (works offline, no server needed), images and attachments, and the
Mermaid / KaTeX scripts when pages use them. Choose whose view it is — *public* for publishing on
the internet — and whether drafts are included. From the command line, e.g. nightly:

    php bin/pdocu.php export:static --site=<id> --out=/var/www/docs-public --role=public [--drafts] [--force]

## Storage and history cleanup

**Admin → Storage** shows the disk usage of the site: pages, images and attachments, page history,
frozen versions, recycle bin, pending reviews, search index and statistics, Git sync — and, for
superadmins, the backups and the free disk space.

The **history cleanup rules** keep the newest *N* revisions of every page and/or remove revisions
older than *D* days (with both, a revision is removed only when it is beyond the newest *N* and
older than *D* days; the current version always stays). The page shows what the rules would
remove; **Clean up now** applies them, or switch on the daily automatic cleanup.
`php bin/pdocu.php history:prune [--site=<id>] [--keep=N] [--days=N] [--dry-run]` does the same
from cron. Rules: `data/sites/<site>/history-rules.json`.

## Health check

`GET /health` answers `{"status":"ok"}` (or `"warn"`, or `"fail"` with HTTP 503) for
monitoring. It is answered before sessions and sign-in, so probes leave no traces. It checks that
the data folder is writable, the free disk space (warn below 1 GB or 5 %, fail below 100 MB), the
PHP extensions, that the configuration is readable and that scheduled backups are not overdue.

With a token (Admin → Features, or `'health' => ['token' => '…']`) and
`Authorization: Bearer <token>` (or `?token=<token>`), every check is listed with its details and
the version. `'health' => ['enabled' => false]` switches it off.

## REST API

**Admin → API tokens** (site admins) creates tokens for scripts and CI pipelines. A token belongs to
one site, is shown once and stored only as a hash; it can expire and be revoked.

The API can be switched off for the whole installation under **Admin → Features** (or `'api' => ['enabled' => false]` in `config.local.php`): `/api/v1` then answers 404
and the API tokens page is hidden.

| Request | |
|---|---|
| `GET /api/v1/pages` | all pages the token may read |
| `GET /api/v1/pages/<path>` | Markdown and metadata (`?format=html` adds the rendered HTML) |
| `PUT /api/v1/pages/<path>` | create or update a page — JSON `{"markdown": "…", "title", "tags", "status", "comment", "minor", "review_due", "base_revision"}` |
| `GET /api/v1/search?q=…` | full-text search |

Send the token as `Authorization: Bearer pdocu_…`. A *read* token acts as a reader, a *write*
token as an editor: folder rights and edit locks apply, and on sites with review the change waits
for approval (`"state": "review"`). `base_revision` makes the request fail with 409 if the page
changed in the meantime. On a site with its own host name use that host; otherwise prefix the
path with `/s/<site>`.

```sh
curl -X PUT -H "Authorization: Bearer $PDOCU_TOKEN" -H "Content-Type: application/json" \
     -d '{"markdown":"# Release 2.1\n\n- …","tags":["release"],"comment":"CI"}' \
     https://docs.example.com/api/v1/pages/releases/2-1
```

## Single sign-on (OpenID Connect, SAML)

**Admin → Sign-in & security** (superadmins) adds a *Sign in with …* button to the sign-in page.
The identity provider takes care of passwords and MFA. Groups it sends map to roles exactly like
directory groups do (site **Roles & access** and superadmin groups).

**OpenID Connect** — Microsoft Entra ID, Keycloak, Google, Okta, Authentik …

1. Register a web application at the provider with the redirect URI
   `https://<your-host>/signin/oidc/callback` (shown on the settings page).
2. Enter the **issuer** (e.g. `https://login.microsoftonline.com/<tenant>/v2.0`,
   `https://keycloak.example.com/realms/<realm>`, `https://accounts.google.com`), client ID and
   client secret (stored encrypted).
3. Optional: user name claim (default `preferred_username`), groups claim (default `groups`;
   Entra ID sends group object IDs unless you configure group names), scopes.

pdocu uses the authorization code flow with PKCE and checks the ID token's signature (from the
provider's JWKS), issuer, audience, expiry and nonce.

**SAML 2.0** — AD FS, Entra ID, Okta, Shibboleth …

1. Give the identity provider pdocu's metadata: `https://<your-host>/saml/metadata`
   (entity ID = this address, assertion consumer service = `/saml/acs`, HTTP-POST).
2. Enter the identity provider's entity ID, its single sign-on URL (HTTP-Redirect binding) and
   its signing certificate.
3. Optional: the attribute with the user name (empty = NameID) and the groups attribute
   (default `http://schemas.microsoft.com/ws/2008/06/identity/claims/groups`).

Assertions must be signed, and every response must answer a sign-in request pdocu started within
the last 10 minutes (unsolicited or replayed responses are refused).

Behind a reverse proxy that changes scheme or host, set **Address of this installation** so the
redirect and metadata addresses are right.

## Git sync

**Admin → Git sync** (superadmins; needs `git` on the server) mirrors a site's content folder —
Markdown, XML descriptors and `_media/` — to a Git repository:

- **pdocu → Git:** every change is committed and pushed (after each change, or only by
  *Sync now* / `php bin/pdocu.php git:sync [--site=<id>]` from cron).
- **Both ways:** additionally fetches the branch and merges it. Pages changed in Git get a history
  entry and are re-indexed; when the same file changed on both sides, pdocu's version wins.

Repository addresses: `https://…` (with a personal access token, stored encrypted),
`ssh://…` / `git@host:path` (the web server account needs an SSH key) or `file:///…`.
The Git directory is `data/sites/<site>/git/repo.git`; the work tree is the content folder.

Git sync can be switched off for the whole installation under **Admin → Features** (or `'git_sync' => ['enabled' => false]` in `config.local.php`): no sync runs and the
page is hidden; the settings of each site are kept.

## Backup

**Admin → Backups** (superadmins) creates a ZIP of everything needed for a restore: the data folder
(all sites with pages, history, review queue and recycle bin; accounts, MFA, audit log) and the
configuration files (`sites.xml`, `roles.xml`, settings, sign-in & security, PDF layouts,
`secret.key`, `config.local.php`). Caches and edit locks are left out. Backups are stored in
`data/backups/`; download them and keep copies elsewhere — they contain `secret.key`.

- **Automatic backups:** daily or weekly, keeping the newest *n*. They run after a page request
  when due. For large installations, or to run at night, use cron / Task Scheduler instead:

  ```sh
  php bin/pdocu.php backup:create --keep=7      # also: backup:list, backup:restore <file>
  ```

- **Restore** replaces the data and configuration with the backup; the current state is backed up
  first (`…-before-restore.zip`). A backup from another server can be uploaded and restored.

Without the admin page: copy `data/` and `config/` — everything is plain files.
`config/secret.key` decrypts the MFA keys and stored passwords: keep it with the backup.

## Development

```bash
composer install
php -S localhost:8080 -t public public/router.php
vendor/bin/phpunit
```

`config/config.local.php` can set `'auth' => ['dev_user' => 'DEV\\admin']` to simulate a
signed-in user. For safety this only works with PHP's built-in development server and is
ignored under IIS, Apache and nginx.
