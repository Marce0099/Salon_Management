<?php
/** tools/backup.php against throwaway databases (never restores into the live one). */
if( PHP_SAPI !== 'cli' ){ exit; }
define('BASEPATH', TRUE);
$root = dirname(__DIR__);
define('FCPATH', $root.'/');
require_once $root.'/application/config/env.php';
require_once $root.'/tools/lib/scratch_db.php';

$pass = 0; $fail = 0;
function ok($name, $cond, $extra = ''){ global $pass, $fail; if( $cond ){ $pass++; echo "PASS $name\n"; } else { $fail++; echo "FAIL $name $extra\n"; } }

$src = 'backup_src_test'; $dst = 'backup_dst_test';
$tmp = str_replace('\\', '/', sys_get_temp_dir()).'/bk_test_'.getmypid();
$mark = $root.'/uploads/receipts/ZZTEST_backup_'.getmypid().'.pdf';

/** Runs the tool; returns array(exit code, output). */
function tool($args, $env = array()){
	global $root;
	$out = tmpfile();
	$p = proc_open(array_merge(array(PHP_BINARY, $root.'/tools/backup.php'), $args), array(1 => $out, 2 => $out), $pipes, $root, $env + getenv());
	$rc = proc_close($p);
	rewind($out);
	return array($rc, stream_get_contents($out));
}
function folders($dir){ return glob($dir.'/*', GLOB_ONLYDIR); }
function rm($d){
	if( is_dir($d) ){ foreach( array_diff(scandir($d), array('.', '..')) as $f ){ rm("$d/$f"); } rmdir($d); }
	elseif( is_file($d) ){ unlink($d); }
}

scratch_db_ensure($root, $src, app_env('DB_NAME', 'restaurant'));
$pdo = new PDO('mysql:host='.app_env('DB_HOSTNAME', 'localhost').';port='.app_env('DB_PORT', '3306').';charset=utf8mb4', app_env('DB_USERNAME'), app_env('DB_PASSWORD'),
	array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$exists = function($db) use ($pdo){ return $pdo->query('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '.$pdo->quote($db))->fetchColumn() > 0; };

/** Every column of the hostile rows, byte for byte. */
$read = function($db) use ($pdo){
	return array($pdo->query("SELECT * FROM `$db`.zz_bk ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
		$pdo->query("SHOW CREATE TABLE `$db`.zz_bk")->fetchColumn(1));
};

try {
	$pdo->exec("DROP DATABASE IF EXISTS `$dst`");
	$pdo->exec("DROP TABLE IF EXISTS `$src`.zz_bk");
	$pdo->exec("CREATE TABLE `$src`.zz_bk (id INT AUTO_INCREMENT PRIMARY KEY, t TEXT CHARACTER SET utf8mb4, b MEDIUMBLOB, d DECIMAL(14,4), ts TIMESTAMP NULL, dt DATETIME(3)) ENGINE=InnoDB");
	$ins = $pdo->prepare("INSERT INTO `$src`.zz_bk (t,b,d,ts,dt) VALUES (?,?,?,?,?)");
	$ins->execute(array("Toña ñ á 🍺 'q' \"dq\" \\ ; -- x\r\nline", "\0\x1b@\x1a\xff\r\n", '9999999999.9999', '2026-12-31 23:59:59', '2026-01-01 00:00:00.123'));
	$ins->execute(array(NULL, NULL, NULL, NULL, NULL));
	$ins->execute(array('', str_repeat(random_bytes(1024), 256), '-0.0001', '2001-01-01 00:00:00', '1999-12-31 23:59:59.999'));
	$before = $read($src);

	list($rc, $o) = tool(array('backup', "--dir=$tmp", "--source=$src"));
	ok('backup succeeds and verifies', $rc === 0, $o);
	$f = folders($tmp); $f = isset($f[0]) ? $f[0] : '';
	ok('one final folder, no .partial left', count(folders($tmp)) === 1 && strpos($f, 'partial') === FALSE);
	ok('dump, manifest, env and uploads are there', is_file("$f/db.sql") && is_file("$f/manifest.json") && is_file("$f/env") && is_dir("$f/uploads"));

	list($rc, $o) = tool(array('restore', $f, "--target=$dst"));
	ok('restore into a new database', $rc === 0, $o);
	ok('accents, emoji, binary, NULLs, 256 KB blob, timestamps identical', $read($dst) === $before);

	$pdo->exec("DELETE FROM `$dst`.zz_bk");
	list($rc, $o) = tool(array('restore', $f, "--target=$dst", "--dir=$tmp"));
	ok('existing database is refused without --yes', $rc !== 0 && $pdo->query("SELECT COUNT(*) FROM `$dst`.zz_bk")->fetchColumn() == 0, $o);
	list($rc, $o) = tool(array('restore', $f, "--target=$dst", "--dir=$tmp", '--yes'));
	ok('--yes replaces it', $rc === 0 && $read($dst) === $before, $o);
	$safety = array_values(array_diff(folders($tmp), array($f)));
	ok('a safety backup of the replaced database was taken', count($safety) === 1 && strpos($safety[0], $dst) !== FALSE && strpos(file_get_contents($safety[0].'/db.sql'), 'INSERT INTO `zz_bk`') === FALSE && strpos($sql = file_get_contents($f.'/db.sql'), 'INSERT INTO `zz_bk`') !== FALSE);

	// damaged backups must never reach the target
	$sql = file_get_contents("$f/db.sql"); $man = file_get_contents("$f/manifest.json");
	$damage = function($label, $newSql, $resign) use ($f, $sql, $man, $dst, $tmp, $pdo, $read, $before){
		file_put_contents("$f/db.sql", $newSql);
		if( $resign ){ $m = json_decode($man, TRUE); $m['files']['db.sql'] = hash('sha256', $newSql); file_put_contents("$f/manifest.json", json_encode($m)); }
		list($rc, $o) = tool(array('restore', $f, "--target=$dst", "--dir=$tmp", '--yes'));
		ok("$label is refused, target untouched", $rc !== 0 && $read($dst) === $before, $o);
		file_put_contents("$f/db.sql", $sql); file_put_contents("$f/manifest.json", $man);
	};
	$damage('truncated dump', substr($sql, 0, (int)(strlen($sql) / 2)), FALSE);
	$damage('edited dump', str_replace('9999999999.9999', '1.0000', $sql), FALSE);
	$damage('half dump with a matching checksum (SQL error)', substr($sql, 0, strpos($sql, 'CREATE TABLE') + 30), TRUE);
	list($rc, $o) = tool(array('verify', $f));
	ok('the repaired backup verifies again', $rc === 0, $o);
	$env = file_get_contents("$f/env"); unlink("$f/env");
	list($rc, $o) = tool(array('verify', $f));
	ok('a missing file is detected', $rc !== 0 && strpos($o, 'env') !== FALSE, $o);
	file_put_contents("$f/env", $env);

	$n = count(folders($tmp));
	list($rc) = tool(array('backup', "--dir=$tmp", '--source=no_such_db_test'));
	ok('missing source database fails, leaves nothing', $rc !== 0 && count(folders($tmp)) === $n);
	list($rc) = tool(array('backup', "--dir=$root/uploads/zz_bk", "--source=$src"));
	ok('backup folder inside the web root refused', $rc !== 0 && !glob("$root/uploads/zz_bk/*"));
	@rmdir("$root/uploads/zz_bk");
	foreach( array('mysql', 'x`; DROP DATABASE '.$src, '../x', '') as $bad ){
		list($rc) = tool(array('restore', $f, "--target=$bad", '--yes'));
		ok('bad target refused: '.var_export($bad, TRUE), $rc !== 0 && $exists($src));
	}
	list($rc) = tool(array('restore', $tmp.'/nothing', "--target=$dst", '--yes'));
	ok('folder that is not a backup refused', $rc !== 0 && $read($dst) === $before);
	list($rc) = tool(array('backup', "--dir=$tmp", "--source=$src"), array('DB_PASSWORD' => 'wrong-password'));
	ok('wrong database password fails, no new folder', $rc !== 0 && count(folders($tmp)) === $n);

	// uploads: a lost file comes back, a newer one is kept (the "live" database here is the throwaway one)
	file_put_contents($mark, 'original');
	list($rc, $o) = tool(array('backup', "--dir=$tmp/up", "--source=$src"));
	$u = folders("$tmp/up"); $u = $u[0];
	unlink($mark);
	list($rc, $o) = tool(array('restore', $u, "--target=$dst", "--dir=$tmp", '--yes'), array('DB_NAME' => $dst));
	ok('a deleted upload is put back', $rc === 0 && @file_get_contents($mark) === 'original', $o);
	file_put_contents($mark, 'newer');
	list($rc, $o) = tool(array('restore', $u, "--target=$dst", "--dir=$tmp", '--yes'), array('DB_NAME' => $dst));
	ok('a newer upload is not overwritten', $rc === 0 && file_get_contents($mark) === 'newer', $o);

	// --copy / --keep / --log (nightly use)
	$d = "$tmp/n"; $c = "$tmp/c"; $log = "$tmp/n.log"; mkdir($c, 0777, TRUE);
	$names = function($dir){ return array_map('basename', folders($dir)); };
	$run = function($extra) use ($d, $src, $log){ return tool(array_merge(array('backup', "--dir=$d", "--source=$src", "--log=$log"), $extra)); };
	list($rc, $o) = $run(array("--copy=$c"));
	ok('backup with --copy puts an identical folder in both places', $rc === 0 && count($names($d)) === 1 && $names($d) === $names($c), $o);
	list($rc, $o) = tool(array('verify', folders($c)[0]));
	ok('the copy restores exactly', $rc === 0, $o);
	list($rc, $o) = $run(array("--copy=$tmp/unplugged", '--keep=1'));
	ok('copy folder missing: local backup kept, exit 1, nothing pruned', $rc !== 0 && count($names($d)) === 2 && !file_exists("$tmp/unplugged"), $o);
	ok('the failure is in the log', strpos(file_get_contents($log), 'FAILED: local backup') !== FALSE);
	list($rc, $o) = $run(array("--copy=$c"));
	ok('the next run also sends the one that was missed', $rc === 0 && count($names($c)) === 3 && $names($c) === $names($d), $o);
	$old = folders($c)[0]; file_put_contents("$old/db.sql", 'damaged');
	list($rc, $o) = $run(array("--copy=$c"));
	list($vrc) = tool(array('verify', $old));
	ok('a damaged copy is replaced by a good one', $rc === 0 && $vrc === 0, $o);
	mkdir("$d/keep_me"); mkdir("$d/20000101_000000_otherdb_test"); mkdir("$d/20000101_000000_{$src}.partial1");
	list($rc, $o) = $run(array("--copy=$c", '--keep=2'));
	$mine = function($dir) use ($src){ return array_values(preg_grep('/^\d{8}_\d{6}_'.$src.'(_\d+)?$/D', array_map('basename', folders($dir)))); };
	ok('--keep=2 leaves the 2 newest in both places', $rc === 0 && count($mine($d)) === 2 && $mine($d) === $mine($c), $o);
	ok('--keep never deletes other folders, other databases or partials', is_dir("$d/keep_me") && is_dir("$d/20000101_000000_otherdb_test") && is_dir("$d/20000101_000000_{$src}.partial1"));
	$before_bad = $mine($d);
	foreach( array('--keep=0', '--keep=-1', '--keep=abc', '--keep', '--keep=1.5', '--copy=') as $bad ){
		list($rc) = $run(array($bad));
		ok("bad option $bad refused, nothing written or deleted", $rc !== 0 && $mine($d) === $before_bad);
	}
	foreach( array("$root/uploads" => 'web root', $d => 'the backup folder itself') as $bad => $label ){
		list($rc, $o) = $run(array("--copy=$bad"));
		ok("copy into $label refused", $rc !== 0 && !glob("$root/uploads/*_$src"), $o);
	}
	$lock = fopen("$d/.lock", 'c'); flock($lock, LOCK_EX);
	$n = $mine($d);
	list($rc, $o) = $run(array('--keep=1'));
	ok('a second run while one holds the lock is refused, nothing written or deleted', $rc !== 0 && strpos($o, 'already running') !== FALSE && $mine($d) === $n, $o);
	flock($lock, LOCK_UN); fclose($lock);
	ok('success lines are logged', preg_match('/ OK .+ \+ copy$/m', file_get_contents($log)) === 1);

	// the database is not up (PC just booted): nothing may fail silently, and --wait sits it out
	$free = function(){ $s = stream_socket_server('tcp://127.0.0.1:0'); $p = (int)substr(strrchr(stream_socket_get_name($s, FALSE), ':'), 1); fclose($s); return $p; };
	$port = $free();
	$down = array('DB_HOSTNAME' => '127.0.0.1', 'DB_PORT' => (string)$port);
	$dw = "$tmp/w"; $wlog = "$tmp/w.log";
	$go = function($extra, $env) use ($dw, $src, $wlog){ @unlink($wlog); return tool(array_merge(array('backup', "--dir=$dw", "--source=$src", "--log=$wlog"), $extra), $env); };
	$logged = function($re) use ($wlog){ return preg_match($re, (string)@file_get_contents($wlog)) === 1; };
	list($rc, $o) = $go(array(), $down);
	ok('database down: exit 1 and a FAILED line in the log', $rc === 1 && $logged('/ FAILED: .*2002/') && strpos($o, 'Stack trace') === FALSE, $o);
	$t = microtime(TRUE);
	list($rc, $o) = $go(array('--wait=6'), $down);
	ok('--wait gives up after the time, logging both the wait and the failure', $rc === 1 && microtime(TRUE) - $t >= 6 && $logged('/ WAITING up to 6 s/') && $logged('/ FAILED: the database did not answer/') && !folders($dw), $o);
	$t = microtime(TRUE);
	list($rc, $o) = $go(array('--wait=60'), array('DB_PASSWORD' => 'wrong-password'));
	ok('a wrong password is not waited for, and is logged', $rc === 1 && microtime(TRUE) - $t < 20 && $logged('/ FAILED: .*1045/') && !$logged('/WAITING/'), $o);
	foreach( array('--wait', '--wait=-1', '--wait=abc', '--wait=1.5', '--wait=86401', '--wait=999999') as $bad ){
		list($rc) = $go(array($bad), array());
		ok("bad option $bad refused and logged", $rc === 1 && $logged('/FAILED: --wait/') && !folders($dw));
	}
	$fwd = proc_open(array(PHP_BINARY, $root.'/tools/lib/tcp_forward.php', (string)$port, app_env('DB_PORT', '3306'), '8'), array(), $fp);
	list($rc, $o) = $go(array('--wait=60'), $down);
	ok('database that comes up late: the backup waits, then succeeds and verifies', $rc === 0 && count(folders($dw)) === 1 && $logged('/WAITING/') && $logged('/ OK /') && !$logged('/FAILED/'), $o);
	proc_terminate($fwd); proc_close($fwd);
}
finally {
	@unlink($mark);
	rm($tmp);
	$pdo->exec("DROP DATABASE IF EXISTS `$dst`");
	$pdo->exec("DROP DATABASE IF EXISTS `$src`");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
