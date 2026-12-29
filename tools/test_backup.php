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
	$ins->execute(array('', str_repeat(random_bytes(1024), 2048), '-0.0001', '2001-01-01 00:00:00', '1999-12-31 23:59:59.999'));
	$before = $read($src);

	list($rc, $o) = tool(array('backup', "--dir=$tmp", "--source=$src"));
	ok('backup succeeds and verifies', $rc === 0, $o);
	$f = folders($tmp); $f = isset($f[0]) ? $f[0] : '';
	ok('one final folder, no .partial left', count(folders($tmp)) === 1 && strpos($f, 'partial') === FALSE);
	ok('dump, manifest, env and uploads are there', is_file("$f/db.sql") && is_file("$f/manifest.json") && is_file("$f/env") && is_dir("$f/uploads"));

	list($rc, $o) = tool(array('restore', $f, "--target=$dst"));
	ok('restore into a new database', $rc === 0, $o);
	ok('accents, emoji, binary, NULLs, 2 MB blob, timestamps identical', $read($dst) === $before);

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
}
finally {
	@unlink($mark);
	rm($tmp);
	$pdo->exec("DROP DATABASE IF EXISTS `$dst`");
	$pdo->exec("DROP DATABASE IF EXISTS `$src`");
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
