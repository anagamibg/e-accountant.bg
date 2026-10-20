<?php

use Illuminate\Http\Request;

/**
 * Front controller for a fixed document root.
 *
 * The hosting panel fixes the document root at ~/e-accountant.bg, and it
 * cannot be pointed at the application's public/ directory. So the
 * application lives one level up, in ~/e-accountant-app, where the web server
 * cannot reach it at all, and only this file plus the static assets sit in
 * the document root.
 *
 * The important part is that nothing sensitive depends on rewrite rules being
 * applied: .env, the source and the logs are outside the served tree, so they
 * stay unreachable even if .htaccess is ignored.
 *
 * Copy to ~/e-accountant.bg/index.php.
 */
define('LARAVEL_START', microtime(true));

$base = dirname(__DIR__).'/e-accountant-app';

if (file_exists($maintenance = $base.'/storage/framework/maintenance.php')) {
    require $maintenance;
}

require $base.'/vendor/autoload.php';

(require_once $base.'/bootstrap/app.php')
    ->handleRequest(Request::capture());
