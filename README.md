<p align="center">
  <img src="docs/icon.svg" alt="" width="72" height="72">
</p>

<h1 align="center">ip_logger</h1>

<p align="center">
  <strong>Self-hosted analytics for your email newsletters and shared links.</strong><br>
  Compare image loads with link clicks, inspect redirect paths and get Telegram alerts.
</p>

<p align="center">
  <strong>English</strong> · <a href="README.ru.md">Русский</a><br>
  <a href="#features">Features</a> · <a href="#screenshots">Screenshots</a> ·
  <a href="#getting-started">Getting started</a> · <a href="#documentation">Documentation</a>
</p>

[![Visit log with image requests in blue and link requests in orange for the Amber Bay newsletter](docs/screenshots/visits.png)](docs/screenshots/visits.png)

*The [gallery](docs/screenshots/README.md) follows the fictional Amber Bay newsletter. All six screenshots show the real admin interface with sample data.*

**What counts as a visit?** Each row represents a request to your server. In the example above, a mail proxy fetched the image at 10:12. Six minutes later, a browser requested `/guide`. Those two rows alone cannot tell you who read the email or clicked the link. Mail clients can cache images, and link previews can trigger requests automatically.

## Features

- **Email pixels.** Add a transparent 1×1 GIF to an HTML message. Give each issue a marker such as `issue=may` so you can recognize it in the visit details and Telegram alert.
- **Short links.** Choose a name or let ip_logger generate one. Keep a private label for the admin panel and alerts. Set a separate title and description for public link previews.
- **Route inspection.** Check which links depend on a destination before disabling it. Inspecting a route leaves the visit count unchanged. The app rejects loops between local links.
- **Visit log.** Filter by request type, short name, country, IPv4 or IPv6 address and time range. Open a row to see headers, browser, operating system and local DB-IP estimates for the city and network.
- **Browser details.** The redirect page can send a JavaScript fingerprint with screen size, time zone, languages, graphics information and automation signals. The link still works with JavaScript disabled.
- **Telegram alerts.** Receive a summary for each request. A follow-up can include browser details for the same visit. Delivery is best effort.

## Screenshots

Select an image to view it at full size. The admin interface is in English.

| **Create a short link** | **Check dependencies** |
| :---: | :---: |
| <a href="docs/screenshots/slugs.png"><img src="docs/screenshots/slugs.png" alt="A lighthouse walk with a private newsletter label and public preview text" width="640"></a> | <a href="docs/screenshots/route.png"><img src="docs/screenshots/route.png" alt="Route for the guide showing that may and weekend depend on it" width="640"></a> |
| **Email image request** | **Link request and fingerprint** |
| <a href="docs/screenshots/pixel.png"><img src="docs/screenshots/pixel.png" alt="Visit 421 shows the May marker, a proxy warning and the Via header" width="640"></a> | <a href="docs/screenshots/click.png"><img src="docs/screenshots/click.png" alt="Visit 422 shows the guide destination, screen, time zone and browser data" width="640"></a> |

### One newsletter, three requests for the guide

In **slugs**, create `guide` with `https://example.org/bay/guide` as the destination. Use your own domain in place of `go.example.org` in the email.

```html
<a href="https://go.example.org/guide">Explore Amber Bay</a>
<img src="https://go.example.org/i.gif?issue=may" width="1" height="1" alt="">
```

Select **view** beside `guide`. The filter covers all dates (`days = 0`). Three of the ten requests match. The image loads and requests for the map and tide times stay out of this view.

[![Filtered visit log with three requests for the guide from the ten entries above](docs/screenshots/filtered.png)](docs/screenshots/filtered.png)

**matched** counts every result. **shown** includes up to the latest 500. **total (all)** and **today (all)** cover the entire log. Each hop through a chain of tracked links counts separately.

Select an IP, country or slug to see its history. You can save a private note on a visit. **Mute my browser (1h)** excludes requests carrying the signed cookie from visits, counts and notifications. Cross-site images in webmail may omit the cookie. **Open destination directly** skips the selected short link.

## Privacy and retention

Use ip_logger for your own communications. Explain the tracking to recipients and obtain any required consent. IP addresses, headers and browser fingerprints can contain personal data. Use issue names as markers and keep personal details and credentials out of URLs.

The app masks known sensitive query parameters in the log and alerts. It keeps the full redirect destination in the link table. **Visits and fingerprints have no automatic expiry.** Deleting a visit removes its associated fingerprints in one transaction. The cumulative link counter and messages already delivered to Telegram remain.

## Getting started

The bundled scripts target a **single administrator on Debian**. Review the paths, groups and [host permissions](docs/operations.ru.md#безопасность) before using them on another server.

| Component | Requirements |
| --- | --- |
| Web | Apache with HTTPS, `mod_rewrite` and [`.htaccess`](www/.htaccess) enabled |
| Runtime | PHP 8.4, Composer, the [required extensions](www/composer.json) and POSIX for setup |
| Database | MariaDB with a dedicated database and user allowed to create and migrate its tables |
| Host | `/var/www/ip_logger`, `www-data`, group `adm`, cron and logrotate |
| Services | Local DB-IP Lite City and ASN files, a Telegram bot token and a chat ID |

1. Deploy only the **contents of [`www/`](www/)**, including `.htaccess`, to `/var/www/ip_logger`. Point Apache there. Keep the repository root outside the web server's document root.
2. On the server, copy [`inc/config.php.example`](www/inc/config.php.example) to `inc/config.php`. Set `site.base`, `site.tz`, the database connection and Telegram settings. The bot can also read `IP_LOGGER_TG_TOKEN` and `IP_LOGGER_TG_CHAT` from the PHP environment.
3. Put the database password in the file configured by `db.pass_file`. Restrict access to both files and check that `www-data` can read them. Verify that private directories and hidden files are inaccessible over HTTP.
4. On a fresh host, run Composer as your unprivileged user in a temporary directory. Copy the dependencies into the root-owned site, initialize the schema and fetch both GeoIP databases.

```bash
set -e
build=$(mktemp -d)
cp /var/www/ip_logger/composer.json "$build/"
composer install --no-dev --working-dir="$build"
chmod -R a+rX "$build/vendor"
sudo cp -R "$build/vendor" /var/www/ip_logger/
sudo bash /var/www/ip_logger/lib/setup.sh
sudo runuser -u www-data -- /bin/bash /var/www/ip_logger/lib/mmdb_update.sh
```

With the default password placeholder, setup saves the initial password in `/etc/ip_logger/admin_pass`. Store the password securely and remove that file. Sign in at `/admin/` over HTTPS. Create a test link and try the [newsletter example](#one-newsletter-three-requests-for-the-guide). When enabled, Telegram also reports successful sign-ins and new login blocks.

### Development

From the repository root, with PHP, Composer, Node.js, Bash, `timeout`, `gzip`, `gunzip` and `openssl` available, run the offline checks after installing dependencies. Use Git Bash on Windows.

```bash
composer install --working-dir=www
php tests/smoke.php
```

The suite checks PHP syntax, parsing and redaction, redirect JavaScript, notifications and maintenance scripts. MariaDB, browser redirects and Telegram delivery have [separate checks](docs/operations.ru.md#тесты).
The success markers are `ALL PASS` for smoke and `INTEGRATION PASS` for MariaDB.

## Architecture

```mermaid
flowchart LR
    Email["Email image"] --> Router["Apache + PHP"]
    Link["Short link"] --> Router
    Router -->|Pixel| GIF["1×1 GIF"]
    Router -->|Link| Page["Redirect page"]
    Page --> Target["Destination"]
    Page -->|Browser data| FP["fp.php"]
    Router --> Geo["Local DB-IP files"]
    Router --> DB[("MariaDB")]
    FP --> DB
    Admin["Admin panel"] <--> DB
    Router --> TG["Telegram"]
    FP --> TG
```

## Documentation

| Resource | Contents |
| --- | --- |
| [Русское описание](README.ru.md) | Full overview in Russian |
| [Screenshot gallery](docs/screenshots/README.md) | Six screens from the sample newsletter, with English and Russian captions |
| [Administrator guide (Russian)](docs/operations.ru.md) | Installation, updates, access, retention and troubleshooting |
| [Configuration example](www/inc/config.php.example) | Database, Telegram, time zone and trusted proxy settings |
| [Database schema](www/inc/db.php) | Links, visits, browser fingerprints and login attempt counters |

## Contributors

[Codex](https://github.com/codex) and [Claude](https://github.com/claude) assist with this project.
