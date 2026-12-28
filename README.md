# SCPT Link Server

Meeting point for the secure chat of [ScreepT](https://github.com/AlessioMoraschini): optional, off by default in the app.

- **Directory**: who is online, and at which address: the address is encrypted by the app for each contact, the server never keeps a readable IP.
- **Live relay**: two people behind routers that cannot be reached chat through the server; the session is end-to-end
  encrypted by the apps, the server only passes bytes.
- **Letters**: sealed messages for contacts who are away, deleted as soon as they are received.
- **Dashboard**: online users, traffic, connections, messages, with charts (inline SVG, no external library).

It cannot read anything: no keys, no plain text. Each chat in ScreepT chooses pure peer to peer or "also through the server". See [docs/PROTOCOL.md](docs/PROTOCOL.md) and, for operators in the EU, [PRIVACY.md](PRIVACY.md).

PHP 7.2+, OpenSSL extension, MySQL/MariaDB (WordPress) or SQLite/MySQL (standalone). No Composer, no dependencies.

## As a WordPress plugin
Upload this folder (without `tests/` and `docs/` if you like) as `wp-content/plugins/scpt-link-server`, activate it, open
**SCPT Link > Settings** (set an access code if the server should not be open, or give each person their own in **SCPT Link > People**) and put
`https://your-site/wp-json/scpt-link/v1` in the app. Tables are created on activation and removed when the plugin is deleted.

## Standalone
Copy `core/` and `standalone/` to the host, copy `standalone/config.sample.php` to `config.php`, set the database and
`admin_key`, point the app at `https://host/path/standalone/index.php/v1`. Dashboard: `admin.php`. Housekeeping: run
`php standalone/cron.php` every 10-15 minutes (the server also tidies up by itself now and then).

## Tests
```
php -d extension=openssl tests/run.php                                      # SQLite
SCPT_TEST_WPDB=1 php -d extension=openssl tests/run.php                     # through the WordPress adapter (fake $wpdb)
SCPT_TEST_MYSQL=127.0.0.1:3306:root:pass:scpt_test php -d extension=openssl -d extension=pdo_mysql tests/run.php
php -d extension=openssl tests/demo_dashboard.php out.html                  # sample dashboard with made-up data
```
The MySQL run drops and recreates the database it is given.

## Not done yet
Brute-force protection beyond the rate limits; push notifications (the apps poll); group-event storage; i18n of the
dashboard; WordPress.org readme and screenshots. Never tested inside a real WordPress (only through a stand-in `$wpdb`).

GPL-2.0-or-later.
