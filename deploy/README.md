# Server files

Copies of the host-specific files that live outside version control on the
server, kept here so a rebuild of the box does not depend on anyone
remembering what was configured by hand.

## Layout on the server

The hosting panel fixes the document root at `~/e-accountant.bg` and will not
point it at the application's `public/` directory, so the application sits one
level up:

```
~/e-accountant-app/     the application — code, .env, storage, vendor
~/e-accountant.bg/      the document root — front controller and static assets
~/backups/              nightly database dumps and file archives
```

Nothing sensitive is inside the served tree. That is deliberate: on this host
`.htaccess` is not always honoured, so the layout must not rely on rewrite
rules to keep `.env` or the logs unreachable. A missing rewrite breaks links;
it can never expose a file.

| File                  | Goes to                       | Purpose                                                                   |
| --------------------- | ----------------------------- | ------------------------------------------------------------------------- |
| `docroot-index.php`   | `~/e-accountant.bg/index.php` | Front controller pointing at the application one level up                 |
| `.htaccess`           | `~/e-accountant.bg/.htaccess` | Pretty URLs and 404 deny rules for dotfiles, `*.ini`, `*.log`, `storage/` |
| `php.ini`             | `~/e-accountant.bg/.user.ini` | Upload and memory limits for LSPHP (blocked from HTTP by `.htaccess`)     |
| `check-env.sh`        | run on bootstrap and deploy   | Fail-closed validation of `APP_ENV`, `APP_DEBUG`, `SESSION_SECURE_COOKIE` |
| `bootstrap-server.sh` | run once on the server        | First-time setup                                                          |

## OpenLiteSpeed and `.htaccess`

Laravel's stock `public/.htaccess` wraps its rules in `<IfModule mod_rewrite.c>`.
OpenLiteSpeed implements rewriting natively and does not answer to that module
name, so it skips the whole block. The copy here drops the guard.

If pretty URLs still 404 while `/index.php/login` works, the vhost is not
reading `.htaccess` at all. That is a panel-side setting: enable rewrite or
`.htaccess` override for the domain, then have the panel rebuild the vhost.
Adding `litespeed.conf` to the document root does not help, because the change
needs a LiteSpeed reload that a shell account cannot trigger.

## Cron

One entry drives everything; see `routes/console.php` for what it runs.

```
* * * * * cd ~/e-accountant-app && /usr/bin/php85 artisan schedule:run >> /dev/null 2>&1
```
