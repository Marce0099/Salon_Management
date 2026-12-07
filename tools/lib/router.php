<?php
/** Router script for `php -S` (tools/lib/http.php): same effect as the Apache rewrite rules in .htaccess, minus the allow list. */
$root = dirname(__DIR__, 2);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if( preg_match('#^/(assets|uploads)/#', $path) && is_file($root.$path) ){ return FALSE; }   // static file
chdir($root);
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root.'/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require $root.'/index.php';
