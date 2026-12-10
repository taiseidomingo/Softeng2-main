<?php
/**
 * Vercel entry point for the McSchedulEase PHP system.
 *
 * Every request for a .php page under /Softeng2-main/Softeng2-main/... is
 * routed here (see vercel.json). This file works out which real PHP file was
 * asked for, makes the request look exactly like it would under XAMPP
 * (same URL, same working folder), and then runs that file.
 */

$__mcseAppRoot = realpath(__DIR__ . '/../Softeng2-main');
$__mcseUrlPrefix = '/Softeng2-main/Softeng2-main';

// Sessions are kept in the database because Vercel has no shared disk.
require_once $__mcseAppRoot . '/src/shared/config/db_session_handler.php';
session_set_save_handler(new McseDbSessionHandler(), true);

$__mcsePath = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/');

// vercel.json passes the originally requested page as ?__mcse_route=...
// Use it when the runtime reports the rewritten URL, then hide it from the page.
if (isset($_GET['__mcse_route']) && is_string($_GET['__mcse_route'])) {
    if (strpos($__mcsePath, $__mcseUrlPrefix) !== 0) {
        $__mcsePath = rawurldecode($_GET['__mcse_route']);
    }
    unset($_GET['__mcse_route'], $_REQUEST['__mcse_route']);
    $_SERVER['QUERY_STRING'] = http_build_query($_GET);
    $_SERVER['REQUEST_URI'] = str_replace('%2F', '/', rawurlencode($__mcsePath))
        . ($_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
}

if (strpos($__mcsePath, $__mcseUrlPrefix) === 0) {
    $__mcsePath = substr($__mcsePath, strlen($__mcseUrlPrefix));
}

$__mcseRelative = ltrim($__mcsePath, '/');
if ($__mcseRelative === '' || substr($__mcseRelative, -1) === '/') {
    $__mcseRelative .= 'index.php';
}

$__mcseFile = realpath($__mcseAppRoot . '/' . $__mcseRelative);

$__mcseBlocked = $__mcseFile === false
    || strpos($__mcseFile, $__mcseAppRoot . DIRECTORY_SEPARATOR) !== 0
    || !is_file($__mcseFile)
    || substr($__mcseFile, -4) !== '.php'
    // Never expose libraries, DB scripts or test pages.
    || preg_match('#/(vendor|database)/#', $__mcseFile)
    || preg_match('#/(test[^/]*|[^/]*_test|[^/]*backup[^/]*|[^/]*before_restore)\.php$#i', $__mcseFile);

if ($__mcseBlocked) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<h1>404 - Page not found</h1>';
    exit;
}

$__mcseScriptName = $__mcseUrlPrefix . substr($__mcseFile, strlen($__mcseAppRoot));
$_SERVER['SCRIPT_NAME'] = $__mcseScriptName;
$_SERVER['PHP_SELF'] = $__mcseScriptName;
$_SERVER['SCRIPT_FILENAME'] = $__mcseFile;
$_SERVER['DOCUMENT_ROOT'] = dirname($__mcseAppRoot);

// Relative includes such as '../../shared/config/connect.php' are resolved
// from the page's own folder, just like on Apache.
chdir(dirname($__mcseFile));

unset($__mcsePath, $__mcseRelative, $__mcseBlocked, $__mcseScriptName, $__mcseUrlPrefix);

require $__mcseFile;
