# HiderBlog

[Türkçe](README.md) · **English**

**A fast, secure blog engine that runs on shared hosting and needs no plugins.**

The SEO, caching, backup, security and migration tools that take a dozen plugins on WordPress are built into HiderBlog. Installing it means uploading a ZIP: no Composer, no Node, no root access, no dedicated server. It runs on a single database file (SQLite) or on MySQL/MariaDB.

The admin panel and the default content are in Turkish; the front end and content support Turkish and English (TR/EN).

![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-777bb4)
![No dependencies](https://img.shields.io/badge/production%20dependencies-none-2f6b3a)
![Database](https://img.shields.io/badge/database-SQLite%20%7C%20MariaDB-a8361a)
![Version](https://img.shields.io/badge/version-2.4.0-1c1b19)
![License: MIT](https://img.shields.io/badge/license-MIT-5f5b54)

<p>
  <img src="docs/screenshots/ana-sayfa.png" alt="HiderBlog home page: large lead story, most-read and editor's picks in the right column" width="74%">
  <img src="docs/screenshots/mobil.png" alt="HiderBlog home page on a phone" width="24%">
</p>

---

## Contents

- [Why HiderBlog?](#why-hiderblog)
- [Features](#features)
- [Screenshots](#screenshots)
- [Requirements](#requirements)
- [Quick start (on your computer)](#quick-start-on-your-computer)
- [Going live](#going-live)
- [Configuration](#configuration)
- [Migrating from WordPress](#migrating-from-wordpress)
- [Updates and backups](#updates-and-backups)
- [Command-line tools](#command-line-tools)
- [Development](#development)
- [Project layout](#project-layout)
- [License](#license)

---

## Why HiderBlog?

| Need | Usually on WordPress | In HiderBlog |
|---|---|---|
| SEO tags, structured data, sitemap | Yoast / Rank Math plugin | Built in, for every page type |
| Page cache | WP Rocket, W3 Total Cache | Built-in static page cache + LiteSpeed tags |
| WebP/AVIF images | A separate optimisation plugin | Automatic on upload, with `srcset` |
| Backup and restore | UpdraftPlus etc. | `backup.php` + panel, safety backup before every restore |
| 301 redirects, 404 log | Redirection plugin | Built in |
| Two-factor login, audit log | Security plugins | Built in |
| Visitor statistics | Google Analytics + cookie banner | Built-in analytics with no cookies and no stored IPs |
| Moving from WordPress | — | URL-preserving importer + migration report |

On top of that:
- **Zero production dependencies:** no downloaded libraries, no plugin you forget to update.
- **Small attack surface:** the front end ships one small script (light/dark toggle, code copy, table of contents); the mobile menu works without JavaScript. User-supplied HTML is sanitised on the server.
- **Built for shared hosting:** without cron, long jobs can be advanced step by step from the panel, and the package can be unzipped straight into `public_html`.

## Features

### Writing
- Markdown editor: toolbar, edit / split / preview views, autosave.
- Custom blocks: tip, warning, info, important, summary, FAQ, steps, pros/cons (`:::tip Title` … `:::`).
- **Conflict protection:** if the same post is edited in two tabs, one never silently overwrites the other.
- Full revision history with rollback, scheduled publishing.
- Post series, categories, tags, menu management.
- Multilingual content (TR/EN) with linked translations.
- Author → editor review → publish workflow; monthly **editorial calendar** and internal editor notes.
- **Editor's pick:** a checkbox in the post editor puts the post in the home page's right column.
- **SEO panel in the editor:** Google preview, character counters and a live checklist (title/description length, subheadings, images without alt text, internal links, featured image).

### Front-end design
- **Magazine layout:** sticky top bar (logo, wide search box, language, light/dark toggle) with the menu row below it; the current page's menu link is highlighted. Headings use a modern sans-serif, body text a serif.
- **Home page with a right column:** a large lead story and card grid on the left; "Most read this week" (from the analytics module), "Editor's picks", topics and the newsletter box on the right. With nothing to show on the right, the page falls back to one column.
- **Post page:**
  - share buttons under the title (X, LinkedIn, WhatsApp, email)
  - on wide screens a sticky table of contents on the left, with the current section highlighted and a "read %" bar under it
  - "Short answer" box, author initial badge
  - related posts and previous/next links at the end
- **Category and tag pages:** the header shows the archive type and post count; posts appear in a card grid.
- **Colour mode:** Light / Dark / Auto from the panel; a toggle that remembers the visitor's choice.
- **Mobile and accessibility:**
  - no horizontal overflow on a 360 px phone
  - keyboard navigable
  - WCAG AA colour contrast (checked by tests)

### Admin panel
- **Dark "command centre":** the panel opens dark by default; a light theme toggle is there and the choice is remembered.
- **Five-group icon rail:** Panel, Content, Audience, Site, System. Hovering or clicking a group opens its pages beside the rail; on phones it becomes a list inside a drawer. Plugin menu items find their group from their section.
- **Command box (⌘K / Ctrl+K):** jump to screens, search posts, run commands.
- **Dashboard:**
  - status lights: site live/maintenance/hidden, cron, last backup, email, security/2FA; each one links to its screen
  - "Today" card: page views, unique visitors, change since yesterday, 7-day line
  - "Up next" list: comments awaiting approval, posts in review, unread messages, scheduled posts, drafts
- Lists turn into cards on phones.

### SEO and visibility
- Canonical, robots and sitemap decisions all come from a single policy.
- **Structured data for every page type:**
  - post: Article, BreadcrumbList, FAQPage, HowTo
  - home page: WebSite + sitelinks search box
  - category and series: CollectionPage
  - author: ProfilePage
- Open Graph and Twitter cards, `hreflang`.
- Automatic descriptions for pages without one.
- **Feeds and pings:** RSS and JSON Feed, instant IndexNow notification.
- **For AI search engines:** `llms.txt`, and clean Markdown for `Accept: text/markdown` requests.
- **Hide before launch:** while "Hide the site from search engines" is on in the SEO settings, `robots.txt` blocks everything, pages are `noindex` and the sitemap is empty; a warning stays at the top of the panel.
- **Link health:**
  - 301/410 redirect management and a 404 log (turn a 404 into a redirect in one click)
  - broken link scanner with bulk repair
  - internal link suggestions

### Performance
- **Static page cache:**
  - related pages refresh on their own when a post is saved
  - old pages drop out on their own when theme files change
  - works with LiteSpeed Cache tags
- Images in WebP/AVIF, `srcset`, explicit `width`/`height`; `fetchpriority` on the largest image.
- Versioned CSS/JS URLs: visitors never get a stale file after an update.
- SQLite in WAL mode; indexes for the frequent queries.

### Security
- **Content and permissions:**
  - server-side HTML sanitiser
  - central authorisation and content access policies
  - every SQL query parameterised; `%`/`_` escaped in searches
- **Browser and network:**
  - CSP: nonces in the panel, origins and SHA-256 hashes on the cached front end
  - SSRF-protected HTTP client for outbound requests
  - open-redirect protection
- **Accounts and secrets:**
  - encrypted key vault
  - TOTP two-factor authentication, re-authentication for sensitive actions
  - audit log
  - unguessable admin URL
- **Installation:** the wizard only runs with a setup key written to the server, and locks itself when done.
- **Risky features start switched off:** outbound network access and sending email, for example (see [Configuration](#configuration); `php doctor.php` reminds you).

### Optional modules
Switched on and off from the panel; a disabled module loads no routes, menu items or queries.

| Module | What it does |
|---|---|
| Ads | In-content and sidebar ad slots, AdSense/Auto Ads `<head>` code, excluding posts/categories; ad sources are added to the CSP automatically, works with the page cache |
| Affiliate | `/go/` short links, click counts, `nofollow sponsored`, disclosure box, CSV export, broken target scan |
| Newsletter | Subscriber list, double opt-in, queued sending (SMTP/Resend/SES), automatic weekly digest |
| Contact | `:::contact-form` block, spam-protected form, inbox in the panel and email notification |
| Reactions | Cookie-free reaction buttons under posts, copy link, reading progress bar |
| Code and embeds | Server-side syntax highlighting + copy, YouTube/Vimeo/CodePen `:::embed`, image lightbox |
| WordPress import | Posts, pages, images, comments and redirects from a WXR file |
| Cookie-free analytics | Page views and reading time; no cookies and no raw IPs. Feeds the "most read" list on the home page |

**Frozen** features such as the AI assistant, REST API, webhooks and one-click updater stay in the repository but are off by default; some of them are left out of the release package entirely.

## Screenshots

**Post page (dark mode):** sticky table of contents and reading progress on the left, text on the right.

![Post page in dark mode](docs/screenshots/yazi-koyu.png)

**Dashboard:** status lights, today's traffic and what's up next.

![Admin dashboard](docs/screenshots/panel.png)

**Menu:** the five-group icon rail with the "Audience" group open.

![Admin menu](docs/screenshots/menu.png)

**Editor**

![Post editor](docs/screenshots/editor.png)

## Requirements

- **PHP 8.4 or later**
- **PHP extensions:**
  - `pdo_sqlite` (or `pdo_mysql`)
  - `mbstring`, `openssl`, `fileinfo`, `json`
  - recommended: `gd`, `zip`, `xmlreader`, `curl`, `sodium`
- **Database:** SQLite (recommended, no separate server) or MySQL / MariaDB (tested in CI with MariaDB 10.11)
- **Web server:** Apache/LiteSpeed (`.htaccess` included) or Nginx (`deploy/nginx-hiderblog.conf.example`)

## Quick start (on your computer)

1. Clone the repository:
   ```bash
   git clone git@github.com:Boydaksu/hiderblog.git
   ```
2. Enter the folder:
   ```bash
   cd hiderblog
   ```
3. Start PHP's built-in server:
   ```bash
   php -S 127.0.0.1:8080 -t public public/index.php
   ```
4. Open `http://127.0.0.1:8080/install.php` in your browser. The setup key it asks for is in `storage/kurulum-anahtari.txt`. The wizard checks the requirements, sets up the database, writes `config.php` and creates the admin account, then locks itself.

## Going live

Step-by-step guide (in Turkish): **[deploy/CANLIYA-CIKIS.md](deploy/CANLIYA-CIKIS.md)**

In short:
1. **Build a clean package:** `php tools/build_clean_release.php`. It produces `dist/hiderblog-release-clean.zip`, which contains no database, `config.php`, backups or frozen module code.
2. **Upload the files:**
   - Easiest: unzip the package as-is into `public_html` (Apache/LiteSpeed). The root `.htaccess` sends every request to `public/`; `core/`, `modules/`, `storage/` and `config.php` stay closed to the web. If `mod_rewrite` is off, the site locks itself and shows a page explaining what to do.
   - Stricter layout: only `public/` is the web root and everything else sits one folder above it: [deploy/cpanel-sibling-bootstrap.md](deploy/cpanel-sibling-bootstrap.md).
3. **Run the installer:** open `https://yourdomain.com/install.php`. The setup key is in `storage/kurulum-anahtari.txt` (valid for 2 hours; deleted once installation finishes). You can also supply your own key with the `HIDERBLOG_INSTALL_TOKEN` environment variable.
4. **Optionally hide the site:** keep **SEO → Hide the site from search engines** on until your content is ready.
5. **Health check:** run `php doctor.php`. Don't announce the site until every ✗ line in the report is fixed.
6. **Set up cron:** run `php cron.php` every 5 minutes. Without cron, scheduled jobs only move forward when the site gets visitors; long jobs can also be advanced step by step from the panel.

## Configuration

Most settings live in the admin panel. Server-specific ones are in `config.php`, which the installer writes (template: [config.example.php](config.example.php)). This file never goes into git or the release package.

| Key | Purpose |
|---|---|
| `app.url`, `app.timezone`, `app.locales` | Site URL, time zone (dates are stored in UTC), languages (`tr`, `en`) |
| `db.driver` | `sqlite` (default, a single file in WAL mode) or `mysql` |
| `cache.enabled`, `cache.page_ttl` | Page cache and its lifetime; `litespeed_enabled` turns on LiteSpeed tags |
| `security.admin_path` | URL of the admin panel; the installer generates an unguessable value |
| `security.app_key` | Master key for the encrypted vault and signatures; when rotating, the old one moves to `previous_app_keys` |
| `modules.<id>` | Locks a module on or off (`true`/`false`); when absent, the panel setting applies |

**Safety flags (`safety`)** keep risky features off until you turn them on. When going live you normally only need the first two:

| Flag | When on |
|---|---|
| `allow_outbound_dispatches` | Email (password reset, newsletter, contact notifications) and IndexNow pings are sent. While off, **no email is sent at all**, and the panel shows a warning |
| `allow_outbound_http` | Outbound HTTP requests (broken link scan, remote media) |
| `allow_raw_html_preview` | Raw HTML preview in the panel (still sanitised) |
| `allow_locked_private_exports` | Markdown/API output for locked content |
| `allow_unverified_plugins` | Third-party plugins run (only code you trust) |
| `allow_unsigned_updates` | Unsigned one-click updates (not recommended) |

**Module on/off precedence:** `config.php` `modules.<id>` > panel setting > default.

## Migrating from WordPress

Export a `.xml` file in WordPress under **Tools → Export** and upload it on the **Admin → WP Göç** (WP migration) screen. The import runs in chunks and resumes where it stopped if interrupted. Uploading the same file again creates no duplicates.

**What gets moved:** posts, pages, categories, tags, comments, featured and inline images (converted to WebP), Yoast / Rank Math SEO titles and descriptions.

**Every old URL keeps working:**
- Post URLs (including ones with Turkish characters) → 301 to the new URL
- `/category/...` and `/tag/...` archives, including nested categories
- `/wp-content/uploads/...` image URLs → the new file
- `/?p=123` and `/?page_id=123` short links
- Links between posts are rewritten to point straight at the new URLs; there are no redirect chains.

When the import finishes, the **migration report** shows whether each old URL lands on the right page of the new site. The report can also be downloaded as CSV.

## Updates and backups

1. **Take a backup:**
   ```bash
   php backup.php create
   ```
   Or from the panel: **System → Yedekler** (Backups).
2. **Upload the new version:** copy the files from the new ZIP over the ones on the server. Leave `config.php` and the `storage/` folder alone.
3. **Update the database:**
   ```bash
   php migrate.php
   ```
   Without SSH, use **Veritabanı → Yedek al ve güncelle** (Database → Back up and update) in the panel. It takes its own backup first, then clears the page cache.
4. **Check:** `php doctor.php`.

**Restore:**
```bash
php backup.php restore <file> --yes
```
A safety backup of the current site is taken automatically before restoring.

## Command-line tools

| Command | What it does |
|---|---|
| `php migrate.php` | Applies pending database updates (takes a backup first) |
| `php migrate.php --status` | Shows applied and pending updates |
| `php backup.php create` | New backup (database + uploaded files) |
| `php backup.php list` | Lists backups |
| `php backup.php verify <file>` | Tests a backup by opening it into a temporary database; doesn't touch the site |
| `php backup.php restore <file> --yes` | Takes a safety backup, then restores |
| `php doctor.php` | Health report after installing or updating |
| `php user.php reset-password <user>` | Resets an admin password (asked for with hidden input) |
| `php cron.php` | Scheduled tasks and the job queue (run by cron) |

## Development

**Run all tests:**
```bash
php tools/test_runner.php
```
The tests cover security, content, SEO, backup/restore, the job queue, WordPress migration, the theme, the admin panel and the release package. Everything must be green before a commit. MariaDB migration tests run in CI on every push.

**UI check** (desktop and 360 px mobile, light and dark; screenshots and an overflow report go to `storage/test-output/ui/`; needs Chrome or Edge):
```bash
php tools/ui/capture.php
```

**Release package:**
1. Build:
   ```bash
   php tools/build_clean_release.php
   ```
2. Verify:
   ```bash
   php tools/verify_release_zip.php
   ```

**Rules:**
- **Code:**
  - no external dependencies in production code
  - SQL always through the QueryBuilder or parameterised queries
  - HTML output always escaped
  - outbound HTTP only through `SafeHttpClient`, email only through `TransactionalMailer`
- **Admin screens:** written as templates (`core/Admin/views/`); no HTML in controllers.
- **Database schema:** changes only through numbered files in `core/Database/migrations/`. An applied file is never edited; a new file is added.
- **Release package:** every new root file that should ship must be added to `build/release-allowlist.json`.
- **Changelog:** changes are recorded in [CHANGELOG.md](CHANGELOG.md) (in Turkish).

Detailed developer notes (in Turkish): [CLAUDE.md](CLAUDE.md).

## Project layout

```text
core/                  Core: router, database, auth and permissions, content, SEO, cache, media, job queue
  Admin/views/         Admin panel templates
  Bootstrap/           Service, route and hook registration
  Database/migrations/ Numbered schema updates (SQLite + MySQL)
  Installer/views/     Installation wizard templates
modules/               Optional modules (ads, affiliate, newsletter, contact, analytics, WordPress import…)
themes/default/        Front-end theme (templates, one CSS and one JS file)
public/                Web root: index.php, install.php, admin CSS/JS, uploads
storage/               Runtime data: database, cache, sessions, logs, backups (not in git)
deploy/                Go-live guides and server examples
build/                 Release allowlist and manifests
tests/                 Acceptance and feature tests
tools/                 Test runner, release builder, secret scan, UI check
```

## License

HiderBlog is released under the [MIT license](LICENSE). You may use, modify and distribute the code for personal or commercial purposes, provided the copyright and license notice is kept in copies. The software is provided "as is", without warranty of any kind.

Copyright © 2026 Boydaksu

---

See [CHANGELOG.md](CHANGELOG.md) for release notes.
