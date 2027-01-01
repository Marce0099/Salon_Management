<?php
/**
 * Backup / restore of the restaurant database, uploads/ and .env (CLI only).
 *
 *   php tools/backup.php backup              new backup folder, then verified
 *     --copy=<folder>   also keep a checked copy there (USB, network, synced folder; must exist).
 *                       Backups it is missing (drive was unplugged) are copied on the next run.
 *     --keep=<n>        then delete all but the newest n backups of this database, in both places
 *     --log=<file>      append one line per result (for unattended runs)
 *     --wait=<seconds>  if the database is not answering yet, keep trying that long before failing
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

$logFile = NULL;
function note($line){ global $logFile; if( $logFile ){ @file_put_contents($logFile, date('Y-m-d H:i:s').' '.str_replace(array("\r", "\n"), ' ', $line)."\n", FILE_APPEND | LOCK_EX); } }
function fail($msg){ note("FAILED: $msg"); fwrite(STDERR, "FAILED: $msg\n"); exit(1); }

$args = array(); $opt = array();
foreach( array_slice($argv, 1) as $a ){
	if( preg_match('/^--([a-z]+)(?:=(.*))?$/s', $a, $m) ){ $opt[$m[1]] = isset($m[2]) ? $m[2] : TRUE; } else { $args[] = $a; }
}
if( isset($opt['log']) && is_string($opt['log']) ){ $logFile = $opt['log']; }
// Nothing may die without a log line: the scheduled task hides the exit code (conhost --headless always returns 0).
set_exception_handler(function($e){ fail($e->getMessage()); });
register_shutdown_function(function(){
	$e = error_get_last();
	if( $e && ($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR)) ){ note('FAILED: '.$e['message']); }
});
$live  = app_env('DB_NAME', 'restaurant');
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

/** Keeps trying while the server is not answering (PC just booted, MySQL not started yet). Other errors fail at once. */
function wait_for_db($seconds){
	$until = time() + $seconds;
	for( $tries = 0; ; $tries++ ){
		try{ pdo(); return; }
		catch( PDOException $e ){
			if( !in_array((int)$e->getCode(), array(2002, 2003, 2006), TRUE) ){ throw $e; }
			$left = $until - time();
			if( $left <= 0 ){ fail("the database did not answer after waiting $seconds s: ".$e->getMessage()); }
			if( $tries === 0 ){ note("WAITING up to $seconds s for the database: ".$e->getMessage()); }
			sleep(min(10, $left));
		}
	}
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

/** '' when the folder matches its manifest, else what is wrong. */
function damage($folder){
	$m = json_decode((string)@file_get_contents($folder.'/manifest.json'), TRUE);
	if( !is_array($m) || !isset($m['files']['db.sql']) ){ return "$folder is not a backup (no manifest.json)"; }
	foreach( $m['files'] as $rel => $sha ){
		if( !is_file($folder.'/'.$rel) || hash_file('sha256', $folder.'/'.$rel) !== $sha ){ return "backup is damaged: $rel is missing or changed"; }
	}
	return '';
}

/** Checks the folder against its manifest (damaged, edited or half-copied backups are refused). */
function check_files($folder){
	$e = damage($folder);
	if( $e !== '' ){ fail($e); }
	return json_decode(file_get_contents($folder.'/manifest.json'), TRUE);
}

/** Finished backups of one database in a folder, newest first (never .partial or foreign folders). */
function backups_of($dir, $db){
	$out = array();
	foreach( (array)@scandir($dir) as $n ){
		if( preg_match('/^\d{8}_\d{6}_'.preg_quote($db, '/').'(_\d+)?$/D', $n) && is_dir("$dir/$n") ){ $out[] = $n; }
	}
	natsort($out);
	return array_reverse($out);
}

function remove_tree($d){
	if( is_link($d) || is_file($d) ){ return @unlink($d); }
	foreach( array_diff((array)@scandir($d), array('.', '..')) as $f ){ remove_tree("$d/$f"); }
	return @rmdir($d);
}

/** Copies one backup folder; it gets its final name only after every checksum matches. */
function mirror($from, $to){
	$part = $to.'.partial';
	if( file_exists($part) ){ remove_tree($part); }
	if( !@mkdir($part) ){ return "cannot create $part"; }
	foreach( files_under($from) as $rel => $path ){
		if( !is_dir(dirname("$part/$rel")) && !@mkdir(dirname("$part/$rel"), 0777, TRUE) ){ return "cannot create a folder in $part"; }
		if( !@copy($path, "$part/$rel") ){ return "cannot copy $rel to $part (disk full or removed?)"; }
	}
	$e = damage($part);
	if( $e !== '' ){ return $e; }
	if( file_exists($to) && !remove_tree($to) ){ return "cannot replace the damaged copy $to"; }
	return @rename($part, $to) ? '' : "cannot rename $part";
}

/** Sends to $copy every backup it is missing (only those --keep would retain). Returns the error or ''. */
function copy_missing($root, $db, $dir, $copy, $keep){
	$real = realpath($copy);
	if( $real === FALSE || !is_dir($real) ){ return "copy folder $copy is not available"; }
	$real = str_replace('\\', '/', $real);
	if( stripos($real.'/', str_replace('\\', '/', $root).'/') === 0 ){ return 'the copy folder must be outside the web root'; }
	if( strcasecmp($real, str_replace('\\', '/', realpath($dir))) === 0 ){ return 'the copy folder must not be the backup folder'; }
	$all = backups_of($dir, $db);
	if( $keep ){ $all = array_slice($all, 0, $keep); }
	$errors = array();
	foreach( $all as $n ){
		if( is_dir("$real/$n") && damage("$real/$n") === '' ){ continue; }
		$e = damage("$dir/$n");   // never spread a damaged original
		if( $e === '' ){ $e = mirror("$dir/$n", "$real/$n"); }
		if( $e !== '' ){ $errors[] = $e; }
	}
	return implode('; ', $errors);
}

function prune($dir, $db, $keep){
	foreach( array_slice(backups_of($dir, $db), $keep) as $n ){
		if( !remove_tree("$dir/$n") ){ note("WARNING: could not delete old backup $dir/$n"); }
	}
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
	$keep = 0;
	if( isset($opt['keep']) ){   // checked before anything is written or deleted
		if( !is_string($opt['keep']) || !preg_match('/^[1-9]\d{0,3}$/D', $opt['keep']) ){ fail('--keep must be a whole number from 1 to 9999'); }
		$keep = (int)$opt['keep'];
	}
	if( isset($opt['copy']) && (!is_string($opt['copy']) || $opt['copy'] === '') ){ fail('--copy needs a folder'); }
	$wait = 0;
	if( isset($opt['wait']) ){
		if( !is_string($opt['wait']) || !preg_match('/^(0|[1-9]\d{0,4})$/D', $opt['wait']) || $opt['wait'] > 86400 ){ fail('--wait must be a whole number of seconds from 0 to 86400'); }
		$wait = (int)$opt['wait'];
	}
	if( $wait ){ wait_for_db($wait); }
	if( !is_dir($dir) && !@mkdir($dir, 0777, TRUE) ){ fail("cannot create $dir"); }
	$lock =@fopen("$dir/.lock", 'c');   // released when the process ends
	if( !$lock || !flock($lock, LOCK_EX | LOCK_NB) ){ fail('another backup is already running'); }
	$folder = backup($root, db_name($source), $dir);
	$m = check_files($folder);
	echo "OK backup verified: $folder\n(".count($m['files'])." files, database dump ".number_format(filesize("$folder/db.sql"))." bytes)\n";
	if( isset($opt['copy']) ){
		$copy = rtrim($opt['copy'], '/\\').'/';
		$e = copy_missing($root, $source, $dir, $copy, $keep);
		if( $e !== '' ){ fail("local backup $folder is OK, but the second copy failed: $e"); }   // nothing is pruned
		if( $keep ){ prune(rtrim($copy, '/'), $source, $keep); }
		echo "OK second copy in $copy\n";
	}
	if( $keep ){ prune($dir, $source, $keep); }
	note("OK $folder".(isset($opt['copy']) ? ' + copy' : ''));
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
