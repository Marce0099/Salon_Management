<?php
/**
 * Backup / restore of the restaurant database, uploads/ and .env (CLI only).
 *
 *   php tools/backup.php backup              new backup folder, then verified
 *   php tools/backup.php verify <folder>     prove an existing backup restores exactly
 *   php tools/backup.php restore <folder> --target=<database> [--yes]
 *
 * Options: --dir=<backups folder> (default: ..\backups\restaurant, outside the web root),
 * --source=<database> (default: DB_NAME from .env).
 * Restoring over an existing database needs --yes and takes a safety backup of it first.
 * Stop Apache before restoring the live database.
 */
if( PHP_SAPI !== 'cli' ){ exit; }

define('BASEPATH', TRUE);
date_default_timezone_set('America/Managua');
$root = dirname(__DIR__);
define('FCPATH', $root.'/');
require_once $root.'/application/config/env.php';

function fail($msg){ fwrite(STDERR, "FAILED: $msg\n"); exit(1); }

$args = array(); $opt = array();
foreach( array_slice($argv, 1) as $a ){
	if( preg_match('/^--([a-z]+)(?:=(.*))?$/s', $a, $m) ){ $opt[$m[1]] = isset($m[2]) ? $m[2] : TRUE; } else { $args[] = $a; }
}
$live   = app_env('DB_NAME', 'restaurant');
$source = isset($opt['source']) ? $opt['source'] : $live;
$dir    = isset($opt['dir']) ? $opt['dir'] : dirname($root).'/backups/restaurant';

function db_name($name){
	if( !is_string($name) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) ){ fail('bad database name'); }
	if( in_array(strtolower($name), array('mysql', 'information_schema', 'performance_schema', 'phpmyadmin'), TRUE) ){ fail("refusing system database $name"); }
	return $name;
}

function pdo(){
	static $pdo;
	if( !$pdo ){
		$pdo = new PDO('mysql:host='.app_env('DB_HOSTNAME', 'localhost').';port='.app_env('DB_PORT', '3306'), app_env('DB_USERNAME'), app_env('DB_PASSWORD'),
			array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
	}
	return $pdo;
}

function db_exists($name){
	return pdo()->query('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '.pdo()->quote($name))->fetchColumn() > 0;
}

/** Runs mysql / mysqldump without a shell; the password travels in the child's environment, not on the command line. */
function run($tool, $params, $stdin = NULL){
	$bin = 'C:/xampp/mysql/bin/'.$tool.'.exe';
	$cmd = array_merge(array($bin, '--host='.app_env('DB_HOSTNAME', 'localhost'), '--port='.app_env('DB_PORT', '3306'),
		'--user='.app_env('DB_USERNAME'), '--default-character-set=utf8mb4'), $params);
	$env = getenv();
	if( app_env('DB_PASSWORD') !== '' ){ $env['MYSQL_PWD'] = app_env('DB_PASSWORD'); }
	$err = tmpfile();
	$spec = array(0 => $stdin === NULL ? array('pipe', 'r') : array('file', $stdin, 'rb'), 1 => array('file', 'NUL', 'w'), 2 => $err);
	$p = proc_open($cmd, $spec, $pipes, NULL, $env);
	if( !$p ){ return "could not start $bin"; }
	if( $stdin === NULL ){ fclose($pipes[0]); }
	$rc = proc_close($p);
	rewind($err);
	return $rc === 0 ? '' : trim($tool.' exit '.$rc.': '.stream_get_contents($err));
}

/** Deterministic dump: no dump date, rows by primary key, blobs as hex, so two dumps of equal data are equal files. */
function dump($db, $file){
	$e = run('mysqldump', array('--single-transaction', '--routines', '--triggers', '--events', '--hex-blob', '--order-by-primary', '--skip-dump-date', '--result-file='.$file, $db));
	if( $e !== '' ){ return $e; }
	$tail = (string)file_get_contents($file, FALSE, NULL, max(0, filesize($file) - 200));
	return strpos($tail, '-- Dump completed') === FALSE ? 'dump is incomplete' : '';
}

/** Hash of a dump ignoring the comment lines that name the source database. */
function dump_hash($file){
	$h = hash_init('sha256'); $f = fopen($file, 'rb');
	while( ($line = fgets($f)) !== FALSE ){
		if( preg_match('/^-- (Host:|Dumping (events|routines) for database)/', $line) ){ continue; }
		hash_update($h, $line);
	}
	fclose($f);
	return hash_final($h);
}

function load($file, $db){
	pdo()->exec("DROP DATABASE IF EXISTS `$db`");
	pdo()->exec("CREATE DATABASE `$db` CHARACTER SET utf8 COLLATE utf8_general_ci");
	return run('mysql', array($db), $file);
}

function files_under($base){
	$out = array();
	if( !is_dir($base) ){ return $out; }
	foreach( new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $f ){
		if( $f->isFile() ){ $out[str_replace('\\', '/', substr($f->getPathname(), strlen($base) + 1))] = $f->getPathname(); }
	}
	ksort($out);
	return $out;
}

function copy_to($from, $to){
	if( !is_dir(dirname($to)) && !mkdir(dirname($to), 0777, TRUE) ){ fail('cannot create '.dirname($to)); }
	if( !copy($from, $to) ){ fail("cannot copy $from"); }
}

/** Checks the folder against its manifest (damaged, edited or half-copied backups are refused). */
function check_files($folder){
	$m = json_decode((string)@file_get_contents($folder.'/manifest.json'), TRUE);
	if( !is_array($m) || !isset($m['files']['db.sql']) ){ fail("$folder is not a backup (no manifest.json)"); }
	foreach( $m['files'] as $rel => $sha ){
		if( !is_file($folder.'/'.$rel) || hash_file('sha256', $folder.'/'.$rel) !== $sha ){ fail("backup is damaged: $rel is missing or changed"); }
	}
	return $m;
}

/** Loads the backup into a throwaway database and dumps it again: both dumps must match. */
function verify($folder){
	check_files($folder);
	$tmpDb = 'restore_check_'.getmypid().'_test';
	$again = $folder.'/check_'.getmypid().'.tmp';
	$e = load($folder.'/db.sql', $tmpDb);
	if( $e === '' ){ $e = dump($tmpDb, $again); }
	if( $e === '' && dump_hash($again) !== dump_hash($folder.'/db.sql') ){ $e = 'the restored data differs from the backup'; }
	@unlink($again);
	pdo()->exec("DROP DATABASE IF EXISTS `$tmpDb`");
	if( $e !== '' ){ fail($e); }
}

function backup($root, $db, $dir){
	if( !db_exists($db) ){ fail("database $db does not exist"); }
	if( !is_dir($dir) && !@mkdir($dir, 0777, TRUE) ){ fail("cannot create $dir"); }
	$real = str_replace('\\', '/', realpath($dir)).'/';
	if( stripos($real, str_replace('\\', '/', $root).'/') === 0 ){ fail('the backup folder must be outside the web root'); }
	$name = date('Ymd_His').'_'.$db;
	$final = rtrim($real, '/')."/$name";
	for( $i = 2; file_exists($final); $i++ ){ $final = rtrim($real, '/')."/{$name}_$i"; }
	$part = $final.'.partial'.getmypid();   // only a complete backup gets the final name
	if( !mkdir($part) ){ fail("cannot create $part"); }
	$e = dump($db, "$part/db.sql");
	if( $e !== '' ){ @unlink("$part/db.sql"); @rmdir($part); fail($e); }
	foreach( files_under($root.'/uploads') as $rel => $path ){ copy_to($path, "$part/uploads/$rel"); }
	if( is_file($root.'/.env') ){ copy_to($root.'/.env', "$part/env"); }
	$files = array();
	foreach( files_under($part) as $rel => $path ){ $files[$rel] = hash_file('sha256', $path); }
	file_put_contents("$part/manifest.json", json_encode(array('database' => $db, 'created_at' => date('c'), 'files' => $files), JSON_PRETTY_PRINT));
	verify($part);   // a backup that does not restore keeps its .partial name
	if( !rename($part, $final) ){ fail("cannot rename $part"); }
	return $final;
}

$cmd = isset($args[0]) ? $args[0] : '';
if( $cmd === 'backup' ){
	$folder = backup($root, db_name($source), $dir);
	$m = check_files($folder);
	echo "OK backup verified: $folder\n(".count($m['files'])." files, database dump ".number_format(filesize("$folder/db.sql"))." bytes)\n";
}
elseif( $cmd === 'verify' && isset($args[1]) ){
	verify(rtrim($args[1], '/\\'));
	echo "OK the backup restores exactly\n";
}
elseif( $cmd === 'restore' && isset($args[1]) && isset($opt['target']) ){
	$folder = rtrim($args[1], '/\\');
	$target = db_name($opt['target']);
	verify($folder);   // never touch the target with a backup that does not load
	if( db_exists($target) ){
		if( empty($opt['yes']) ){ fail("database $target exists and would be REPLACED. Stop Apache and add --yes"); }
		echo "Safety backup of $target: ".backup($root, $target, $dir)."\n";
	}
	$e = load("$folder/db.sql", $target);
	if( $e !== '' ){ fail("$e\nThe database $target is incomplete: restore the safety backup above."); }
	$copied = 0;
	if( $target === $live ){   // put back missing uploads; never overwrite newer files or .env
		foreach( files_under("$folder/uploads") as $rel => $path ){
			if( !file_exists("$root/uploads/$rel") ){ copy_to($path, "$root/uploads/$rel"); $copied++; }
		}
	}
	echo "OK restored into $target ($copied missing upload files put back). .env is not overwritten; a copy is in $folder/env\n";
}
else {
	fail("usage: php tools/backup.php backup | verify <folder> | restore <folder> --target=<database> [--yes]");
}
