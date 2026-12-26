# Server configuration

Copies of the config files that run the site on a single Ubuntu 24.04 VPS
(Nginx 1.24, PHP-FPM 8.3, MariaDB 10.11, WordPress 7.2). Secrets are not stored here.

| File in this folder | Path on the server | What it does |
|---|---|---|
| `nginx/kestrel.conf` | `/etc/nginx/sites-available/kestrel.conf` | Site vhost: HTTPS, page cache, compression, expiry of static files, login throttle, limits of the chat addresses, separate PHP pool for the chat endpoint. The site has no password in front of it and is closed to search engines by `X-Robots-Tag` |
| `php-fpm/kestrel.conf` | `/etc/php/8.3/fpm/pool.d/kestrel.conf` | Main PHP pool (site and wp-admin), on demand, 4 workers |
| `php-fpm/kestrel-chat.conf` | `/etc/php/8.3/fpm/pool.d/kestrel-chat.conf` | Chat PHP pool, on demand, 3 workers |
| `php-fpm/90-kestrel.ini` | `/etc/php/8.3/fpm/conf.d/90-kestrel.ini` | PHP limits, `expose_php` off, OPcache on |
| `mariadb/60-kestrel.cnf` | `/etc/mysql/mariadb.conf.d/60-kestrel.cnf` | MariaDB listens on localhost only, 256M buffer pool |
| `sysctl/60-kestrel-swappiness.conf` | `/etc/sysctl.d/60-kestrel-swappiness.conf` | `vm.swappiness=10` for the 2 GB swap file |
| `cron/kestrel-wp-cron` | `/etc/cron.d/kestrel-wp-cron` | Runs due WordPress cron events every 5 minutes |
| `cron/kestrel-db-backup` | `/etc/cron.d/kestrel-db-backup` | Starts the nightly database dump |
| `cron/kestrel-assistant-queue` | `/etc/cron.d/kestrel-assistant-queue` | Sends stored requests to the CRM and Slack once a minute, one run at a time |
| `scripts/kestrel-db-backup` | `/usr/local/sbin/kestrel-db-backup` | Dumps the database to `/var/backups/kestrel`, keeps 7 files |
| `scripts/kestrel-secret` | `/usr/local/sbin/kestrel-secret` | Stores an API key in `secrets.php` from hidden terminal input |
| `mu-plugins/kestrel-hardening.php` | `wp-content/mu-plugins/` | Hides user names from visitors who are not logged in; one answer to every failed login and to every request for a new password |
| `mu-plugins/kestrel-cache.php` | `wp-content/mu-plugins/` | Marks the pages Nginx may keep and empties the page cache |

Layout on the server:

- `/var/www/kestrel/public` — WordPress (web root), owned by the `kestrel` system user
- `/var/www/kestrel/wp-config.php` — one level above the web root
- `/var/www/kestrel/secrets.php` — API keys, loaded by `wp-config.php` if present
- `/var/cache/kestrel` — the page cache, see below

Not in the repository: `wp-config.php`, `secrets.php`, database passwords.

## Page cache

Nginx keeps the pages of the site and gives them to visitors without starting PHP. The answer
says which way it went: `X-Kestrel-Cache: HIT`, `MISS` or `BYPASS`.

**What is kept.** Only an answer PHP marks with `X-Accel-Expires`, and `kestrel-cache.php` marks
only a published page opened at its own address by GET, without a query string, by a visitor who
is not signed in. It is kept for a day at most. The REST API, the console, the login page, feeds,
404 and errors are never kept. A browser gets `Cache-Control: no-cache` and asks each time.

**What empties it.** WordPress deletes the files of the cache, all pages at once, when

- a page, a template, a menu or a global style is saved, unpublished or deleted;
- an option that shows on the pages changes: the texts of the Assistant page, the site name, the icon and so on;
- the theme, a plugin or WordPress itself is updated;
- `scripts/deploy-theme.sh`, `scripts/deploy-plugin.sh` or `scripts/build-site.sh` has run.

Files changed in any other way need `wp kestrel-cache purge`, run as `kestrel`. There is no address
for it, so nobody outside can empty the cache.

**Who goes past it.** A query string, and a signed-in browser: it carries the cookie `kestrel_editor`
with the random name of an empty file in `/var/cache/kestrel/editors`. An invented cookie names no
file and changes nothing. The cookie opens nothing else.

The folders on a new server, before the vhost is switched on:

```
sudo install -d -o kestrel  -g kestrel -m 755 /var/cache/kestrel
sudo install -d -o www-data -g kestrel -m 770 /var/cache/kestrel/pages
sudo install -d -o kestrel  -g kestrel -m 711 /var/cache/kestrel/editors
```

## Compression and static files

Nginx compresses CSS, JavaScript, JSON and SVG of 512 bytes and more; HTML too. WebP and
woff2 are compressed formats already and go as they are. A browser keeps a file with `?ver=` in its
address for a year, and other styles, scripts, photos and fonts for 30 days.

## Mail

The server has no mail program, so WordPress cannot send letters, the one for a new password
included. A letter that was not sent leaves a line `Kestrel:` in the system log.

## API keys

Keys are PHP constants in `/var/www/kestrel/secrets.php` (mode 640, `root:kestrel`), not
options in the database: the nightly database dump must not contain them.

```
ssh -t <server> sudo kestrel-secret ANTHROPIC_API_KEY
```

The script asks for the value with hidden input and writes or replaces one `define()` line.
The value is not passed in arguments, so it does not reach the shell history, the process
list or the sudo log. Accepted names: `ANTHROPIC_API_KEY`, `GOOGLE_API_KEY`,
`KESTREL_GHL_TOKEN`, `KESTREL_SLACK_WEBHOOK_URL`. Empty values and values with a quote,
a backslash, a space or a line break are rejected.

- `sudo kestrel-secret check NAME` prints `true` if the constant is defined and longer than 20 characters.
- `sudo kestrel-secret verify` checks syntax, owner, mode and that no name is defined twice.
- `sudo kestrel-secret selftest` writes, replaces, checks and deletes a throwaway constant.
