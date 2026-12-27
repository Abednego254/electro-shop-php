# Electro Shop (PHP)

The PHP version of the Electro Shop sales and stock prototype. Same screens, same API and same shop rules as the Python one. Plain PHP 8 with SQLite: no framework and no Composer.

## Run it

    .\start.bat            # http://127.0.0.1:8000
    .\start.bat lan        # also reachable from a phone on the same Wi-Fi
    .\start.bat reset      # wipe and reload the demo data
    .\start.bat stop

Demo logins: `owner / owner123`, `brian / brian123`, `faith / faith123`.

Needs PHP 8.0 or newer with `pdo_sqlite` (`winget install PHP.PHP.8.3`).

## Test it

If `pdo_sqlite` is not enabled in your `php.ini`:

    php -d extension_dir="<php folder>\ext" -d extension=pdo_sqlite tests\smoke_test.php

## Layout

    public/    the only folder the web server exposes: front controller, HTML, JS, CSS
    src/       database, rules (services.php) and one file per group of routes
    data/      the database and the login secret, created on first run (never commit)
    seed.php   demo data

## Settings (environment variables, all optional)

`JWT_SECRET_KEY`, `TZ_OFFSET_HOURS` (default 3, Kenya), `SHOP_DATA` (where the database lives).

## Before real use

The built-in PHP server is for demos. For a live shop use Apache or nginx with HTTPS, point the document root at `public/`, change the demo passwords and add login rate limiting.
