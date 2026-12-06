<?php
/**
 * Locator: finds the private app home (the folder with private/ + src/)
 * and loads the real bootstrap. This is the ONLY path wiring to edit if the
 * Hostinger layout differs from the README's recommended one.
 *
 * Search order:
 *   1. Environment variable GFS_ADS_HOME (if the host allows setting it).
 *   2. A sibling folder "gfs-ads" next to the web root's parent —
 *      e.g. ~/domains/<domain>/gfs-ads  or  ~/gfs-ads  beside public_html.
 *   3. Local repo layout: this file's parent's parent (app/public → app/).
 */
declare(strict_types=1);

$candidates = [];
if ($env = getenv('GFS_ADS_HOME')) {
    $candidates[] = $env;
}
$docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
if ($docRoot !== '') {
    $candidates[] = dirname($docRoot) . '/gfs-ads';       // beside public_html
    $candidates[] = dirname(dirname($docRoot)) . '/gfs-ads';
}
$candidates[] = dirname(__DIR__);                          // local layout

foreach ($candidates as $home) {
    if (is_file($home . '/src/bootstrap.php')) {
        define('GFS_ADS_HOME', $home);
        break;
    }
}
if (!defined('GFS_ADS_HOME')) {
    http_response_code(500);
    exit('App configuration not found. See README.md (deployment layout).');
}

require GFS_ADS_HOME . '/src/bootstrap.php';
send_security_headers();
