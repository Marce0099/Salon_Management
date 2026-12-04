<?php
/**
 * Stress and abuse tests for login sessions (see "Sessions" in CLAUDE.md). Run with Apache and MySQL started:
 *
 *   set TEST_USER=...   set TEST_PASS=...
 *   C:\xampp\php\php.exe tools\test_sessions.php
 *
 * Talks to 127.0.0.1 AND [::1] on purpose (the same browser cookie reaches both through "localhost"). Creates two
 * temporary users and removes them, and the session rows it opened, when it ends. Logins stay in the audit log.
 */

if( PHP_SAPI !== 'cli' ){ exit("CLI only\n"); }

define('BASEPATH', 1);
define('FCPATH', dirname(__DIR__).DIRECTORY_SEPARATOR);
require FCPATH.'application/config/env.php';

$V4 = 'http://127.0.0.1';
$V6 = 'http://[::1]';
$COOKIE = 'ckcoco2';
$PROBE = '/products/lowStockCount';

$user = getenv('TEST_USER');
$pass = getenv('TEST_PASS');
if( !$user || !$pass ){ exit("Set TEST_USER and TEST_PASS\n"); }

$db = new PDO('mysql:host='.app_env('DB_HOSTNAME', app_env('DB_HOST', 'localhost')).';port='.app_env('DB_PORT', '3306').';dbname='.app_env('DB_NAME'),
	app_env('DB_USERNAME'), app_env('DB_PASSWORD'), array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

$opened = array();   // session ids seen, deleted at the end
$failed = 0;
$passed = 0;

function ok($name, $cond, $detail = ''){

	global $failed, $passed;
	$cond ? $passed++ : $failed++;
	echo ($cond ? 'PASS ' : 'FAIL ').$name.($cond || $detail === '' ? '' : '  -> '.$detail)."\n";
}

function handle($url, $opt = array()){

	global $COOKIE;
	$h = curl_init($url);
	$headers = isset($opt['headers']) ? $opt['headers'] : array();
	if( isset($opt['sid']) ){ $headers[] = 'Cookie: '.$COOKIE.'='.$opt['sid']; }
	if( isset($opt['cookie']) ){ $headers[] = 'Cookie: '.$opt['cookie']; }
	if( !empty($opt['ajax']) ){ $headers[] = 'X-Requested-With: XMLHttpRequest'; }
	curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_HEADER => TRUE, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $headers));
	if( isset($opt['post']) ){ curl_setopt($h, CURLOPT_POSTFIELDS, http_build_query($opt['post'])); }
	return $h;
}

function parse($h, $raw){

	global $COOKIE, $opened;
	$size = curl_getinfo($h, CURLINFO_HEADER_SIZE);
	$head = substr((string) $raw, 0, $size);
	$sid = NULL;
	// the browser keeps the LAST Set-Cookie of a response
	if( preg_match_all('/^Set-Cookie:\s*'.$COOKIE.'=([^;\r\n]*)/mi', $head, $m) ){
		$sid = urldecode(end($m[1]));
		if( preg_match('/^[a-zA-Z0-9,-]{22,40}$/', $sid) ){ $opened[$sid] = TRUE; }
	}
	return array('code' => curl_getinfo($h, CURLINFO_HTTP_CODE), 'head' => $head, 'body' => substr((string) $raw, $size), 'sid' => $sid);
}

function req($url, $opt = array()){

	$h = handle($url, $opt);
	return parse($h, curl_exec($h));
}

function burst($requests, $parallel = 20){

	$out = array();
	foreach( array_chunk($requests, $parallel) as $chunk ){
		$mh = curl_multi_init();
		$hs = array();
		foreach( $chunk as $r ){ $h = handle($r[0], $r[1]); curl_multi_add_handle($mh, $h); $hs[] = $h; }
		do{ curl_multi_exec($mh, $running); curl_multi_select($mh, 0.2); } while( $running );
		foreach( $hs as $h ){ $out[] = parse($h, curl_multi_getcontent($h)); curl_multi_remove_handle($mh, $h); }
		curl_multi_close($mh);
	}
	return $out;
}

function clean($r){ return !preg_match('/Duplicate entry|A PHP Error|Severity:|Fatal error|<b>Warning<\/b>|<b>Deprecated<\/b>|SQLSTATE/i', $r['body']); }
function authed($r){ return $r['code'] === 200 && clean($r) && strpos($r['body'], '"count"') !== FALSE; }
function refused($r){ return in_array($r['code'], array(301, 302, 303, 307, 401), TRUE) && clean($r); }

function summary($rs, $test){

	$bad = array();
	foreach( $rs as $r ){ if( !$test($r) ){ $k = $r['code'].(clean($r) ? '' : ' error-in-body'); $bad[$k] = isset($bad[$k]) ? $bad[$k] + 1 : 1; } }
	return $bad ? count($rs).' requests, bad: '.json_encode($bad) : '';
}

function login($u, $p, $base, $sid = NULL){

	$opt = array('post' => array('username' => $u, 'password' => $p));
	if( $sid !== NULL ){ $opt['sid'] = $sid; }
	return req($base.'/login/check', $opt);
}

function row($sid){

	global $db;
	$q = $db->prepare('SELECT * FROM ci_sessions WHERE id = ?');
	$q->execute(array($sid));
	return $q->fetch(PDO::FETCH_ASSOC);
}

function age($sid, $seconds){

	global $db;
	$db->prepare('UPDATE ci_sessions SET timestamp = UNIX_TIMESTAMP() - ? WHERE id = ?')->execute(array($seconds, $sid));
}

function log_errors(){

	// every file: the web server and the CLI may not agree on today's date
	clearstatcache();
	$n = 0;
	foreach( glob(FCPATH.'application/logs/log-*.php') as $f ){
		$n += preg_match_all('/^ERROR - (?!.*(404 Page|sendOpenCash|print job))/m', file_get_contents($f));
	}
	return $n;
}

$errorsBefore = log_errors();
$tmp = array();
foreach( array('administrador', 'trabajador') as $role ){
	$name = 'zz_sess_'.substr($role, 0, 5).'_'.bin2hex(random_bytes(3));
	$pw = bin2hex(random_bytes(8));
	$db->prepare('INSERT INTO admins (username, password, role, active, name) VALUES (?, ?, ?, 1, ?)')
		->execute(array($name, password_hash($pw, PASSWORD_DEFAULT), $role, 'Prueba de sesiones'));
	$tmp[$role] = array('id' => (int) $db->lastInsertId(), 'user' => $name, 'pass' => $pw);
}

try{

	echo "== login\n";
	$r = login($user, $pass, $V4);
	$sid = $r['sid'];
	ok('login redirects and sets a cookie', refused($r) && $sid, $r['code']);
	ok('session works', authed(req($V4.$PROBE, array('sid' => $sid))));
	$r = login($user, 'wrong-'.$pass, $V4);
	ok('wrong password gives no session', $r['code'] === 200 && clean($r) && refused(req($V4.$PROBE, array('sid' => (string) $r['sid']))));

	echo "== same cookie from another address\n";
	$r = req($V6.$PROBE, array('sid' => $sid));
	ok('cookie created on 127.0.0.1 works on ::1', authed($r), $r['code'].' '.substr(strip_tags($r['body']), 0, 150));
	ok('and still works on 127.0.0.1', authed(req($V4.$PROBE, array('sid' => $sid))));
	$s6 = login($user, $pass, $V6)['sid'];
	ok('cookie created on ::1 works on 127.0.0.1', authed(req($V4.$PROBE, array('sid' => $s6))));

	echo "== parallel requests\n";
	$list = array();
	for( $i = 0; $i < 300; $i++ ){ $list[] = array(($i % 2 ? $V4 : $V6).$PROBE, array('sid' => $sid, 'ajax' => $i % 3 === 0)); }
	$rs = burst($list, 30);
	ok('300 parallel requests, mixed addresses', summary($rs, 'authed') === '', summary($rs, 'authed'));
	$db->prepare("UPDATE ci_sessions SET data = REGEXP_REPLACE(data, '__ci_last_regenerate\\\\|i:[0-9]+;', '__ci_last_regenerate|i:1000;') WHERE id = ?")->execute(array($sid));
	$list = array();
	for( $i = 0; $i < 100; $i++ ){ $list[] = array($V4.($i % 2 ? $PROBE : '/floor'), array('sid' => $sid, 'ajax' => (bool) ($i % 2))); }
	$rs = burst($list, 25);
	ok('100 parallel pages + AJAX on an old session', summary($rs, function($r){ return $r['code'] === 200 && clean($r); }) === '', summary($rs, function($r){ return $r['code'] === 200 && clean($r); }));
	$list = array();
	for( $i = 0; $i < 60; $i++ ){ $list[] = array($V4.'/login/check', array('post' => array('username' => $tmp['trabajador']['user'], 'password' => $tmp['trabajador']['pass']))); }
	$rs = burst($list, 20);
	ok('60 simultaneous logins', summary($rs, 'refused') === '', summary($rs, 'refused'));
	$ids = array_filter(array_map(function($r){ return $r['sid']; }, $rs));
	ok('each login got its own session', count(array_unique($ids)) === 60, count(array_unique($ids)).' distinct');

	echo "== session id handling\n";
	$anon = req($V4.'/login')['sid'];
	$r = login($user, $pass, $V4, $anon);
	ok('login issues a new session id', $r['sid'] && $r['sid'] !== $anon);
	ok('the pre-login id is not logged in', refused(req($V4.$PROBE, array('sid' => (string) $anon))));
	ok('the new id is logged in', authed(req($V4.$PROBE, array('sid' => (string) $r['sid']))));
	$planted = str_repeat('a', 26);
	$r = login($user, $pass, $V4, $planted);
	ok('a planted id is never logged in', refused(req($V4.$PROBE, array('sid' => $planted))));
	$a = login($user, $pass, $V4)['sid'];
	$b = login($tmp['trabajador']['user'], $tmp['trabajador']['pass'], $V4, $a)['sid'];
	ok('logging in over a session retires the old id', $b && $b !== $a && refused(req($V4.$PROBE, array('sid' => (string) $a))));
	ok('unknown well-formed id is refused', refused(req($V4.$PROBE, array('sid' => 'abcdefghijklmnopqrstuv0123'))));

	echo "== login while other requests are in flight\n";
	$kept = 0; $stale = 0; $dirty = 0; $doubles = 0;
	$form = array('username' => $user, 'password' => $pass);
	for( $round = 0; $round < 5; $round++ ){
		$old = login($user, $pass, $V4)['sid'];
		$list = array();
		for( $i = 0; $i < 24; $i++ ){ $list[] = $i === 4 ? array($V4.'/login/check', array('sid' => $old, 'post' => $form)) : array($V4.$PROBE, array('sid' => $old, 'ajax' => TRUE)); }
		$rs = burst($list, 24);
		if( authed(req($V4.$PROBE, array('sid' => (string) $rs[4]['sid']))) ){ $kept++; }
		foreach( $rs as $i => $r ){
			if( !clean($r) || $r['code'] >= 500 ){ $dirty++; }
			if( $i !== 4 && $r['code'] === 401 && $r['sid'] !== NULL ){ $stale++; }
		}
		$s = login($user, $pass, $V4)['sid'];
		foreach( burst(array_fill(0, 6, array($V4.'/login/check', array('sid' => $s, 'post' => $form))), 6) as $r ){
			if( clean($r) && authed(req($V4.$PROBE, array('sid' => (string) $r['sid']))) ){ $doubles++; }
		}
	}
	ok('the new session survives', $kept === 5, "$kept/5");
	ok('no errors', $dirty === 0, "$dirty");
	ok('refused requests never put the old cookie back', $stale === 0, "$stale responses did");
	ok('double-submitted logins all give a working session', $doubles === 30, "$doubles/30");

	echo "== hostile login fields\n";
	$fields = array(
		'array username' => array('username' => array('a'), 'password' => 'x'),
		'array password' => array('username' => $user, 'password' => array('x')),
		'nested arrays' => array('username' => array('a' => array('b')), 'password' => array('c')),
		'no fields' => array('other' => 1),
		'100 KB values' => array('username' => str_repeat('u', 100000), 'password' => str_repeat('p', 100000)),
		'SQL text' => array('username' => "' OR 1=1 -- ", 'password' => 'x'),
		'emoji' => array('username' => "\xF0\x9F\x98\x80", 'password' => 'x'),
		'invalid UTF-8' => array('username' => "\xff\xfe", 'password' => 'x'),
		'NUL password' => array('username' => $user, 'password' => "\0"),
	);
	foreach( $fields as $name => $post ){
		$r = req($V4.'/login/check', array('post' => $post));
		ok('login: '.$name, $r['code'] === 200 && clean($r) && refused(req($V4.$PROBE, array('sid' => (string) $r['sid']))), $r['code']);
	}

	echo "== hostile cookies\n";
	$long = str_repeat('b', 40);
	$bad = array(
		'200 characters' => $COOKIE.'='.str_repeat('a', 200),
		'41 chars sharing a prefix' => $COOKIE.'='.$long.'1',
		'41 chars sharing a prefix (2nd)' => $COOKIE.'='.$long.'2',
		'4000 characters' => $COOKIE.'='.str_repeat('z', 4000),
		'array' => $COOKIE.'[]=abc',
		'empty' => $COOKIE.'=',
		'SQL text' => $COOKIE.'=abc%27%29%3BDROP--%20x',
		'backslash' => $COOKIE.'=abcdefghijklmnopqrstuv%5C',
		'non-ASCII' => $COOKIE.'=%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1%C3%B1',
		'NUL byte' => $COOKIE.'=abc%00def',
		'path traversal' => $COOKIE.'=..%2F..%2F..%2Fetc%2Fpasswd',
		'too short' => $COOKIE.'=a',
	);
	foreach( $bad as $name => $c ){
		$x = req($V4.$PROBE, array('cookie' => $c));
		$y = req($V4.'/login', array('cookie' => $c));
		ok('cookie: '.$name, refused($x) && $y['code'] === 200 && clean($y), $x['code'].'/'.$y['code'].' '.substr(strip_tags($y['body']), 0, 120));
	}

	echo "== expiry\n";
	$s = login($user, $pass, $V4)['sid'];
	age($s, 2 * 3600);
	ok('idle 2 hours: still logged in', authed(req($V4.$PROBE, array('sid' => $s))));
	ok('activity refreshes the row', time() - (int) row($s)['timestamp'] < 60);
	age($s, 11 * 3600);
	$r = req($V4.$PROBE, array('sid' => $s));
	ok('idle 11 hours: still logged in', authed($r));
	ok('the cookie lifetime is renewed (12 h)', (bool) preg_match('/Set-Cookie:\s*'.$COOKIE.'=[^\r\n]*Max-Age=43[12]\d\d/i', $r['head']));
	age($s, 13 * 3600);
	ok('idle 13 hours: refused', refused(req($V4.$PROBE, array('sid' => $s))));
	ok('and stays refused', refused(req($V4.$PROBE, array('sid' => $s))));
	$s = login($user, $pass, $V4)['sid'];
	age($s, 13 * 3600);
	$list = array();
	for( $i = 0; $i < 40; $i++ ){ $list[] = array(($i % 2 ? $V4 : $V6).$PROBE, array('sid' => $s)); }
	$rs = burst($list, 20);
	ok('40 parallel requests on an expired session', summary($rs, 'refused') === '', summary($rs, 'refused'));

	echo "== logout\n";
	$s = login($user, $pass, $V4)['sid'];
	$r = req($V4.'/login/out', array('sid' => $s));
	ok('logout redirects cleanly', refused($r), $r['code']);
	ok('logout deletes the row', row($s) === FALSE);
	ok('the old cookie is dead', refused(req($V4.$PROBE, array('sid' => $s))));
	ok('logout twice / without session', refused(req($V4.'/login/out', array('sid' => $s))) && refused(req($V4.'/login/out')));
	$s = login($user, $pass, $V4)['sid'];
	$list = array();
	for( $i = 0; $i < 60; $i++ ){ $list[] = array($V4.($i === 20 ? '/login/out' : $PROBE), array('sid' => $s)); }
	$rs = burst($list, 20);
	ok('logout in the middle of a burst: no errors', summary($rs, function($r){ return clean($r) && $r['code'] < 500; }) === '', summary($rs, function($r){ return clean($r) && $r['code'] < 500; }));
	ok('and the session stays closed', refused(req($V4.$PROBE, array('sid' => $s))));

	echo "== accounts changed while logged in\n";
	$adm = $tmp['administrador'];
	$s = login($adm['user'], $adm['pass'], $V4)['sid'];
	$r = req($V4.'/reports', array('sid' => $s));
	ok('administrator opens /reports', $r['code'] === 200 && clean($r) && strpos($r['body'], 'No se encontr') === FALSE, $r['code']);
	$db->exec("UPDATE admins SET role = 'trabajador' WHERE id_admin = ".$adm['id']);
	$r = req($V4.'/reports', array('sid' => $s));
	ok('role downgrade applies on the next request', $r['code'] !== 200 || strpos($r['body'], 'No se encontr') !== FALSE, $r['code']);
	$db->exec('UPDATE admins SET active = 0 WHERE id_admin = '.$adm['id']);
	ok('deactivated user is thrown out', refused(req($V4.$PROBE, array('sid' => $s))));
	$db->exec('UPDATE admins SET active = 1 WHERE id_admin = '.$adm['id']);
	ok('reactivating does not revive that session', refused(req($V4.$PROBE, array('sid' => $s))));
	$w = $tmp['trabajador'];
	$s = login($w['user'], $w['pass'], $V4)['sid'];
	$db->exec('DELETE FROM admins WHERE id_admin = '.$w['id']);
	ok('deleted user is thrown out', refused(req($V4.$PROBE, array('sid' => $s))));

	echo "== AJAX without a session\n";
	$r = req($V4.$PROBE, array('ajax' => TRUE));
	$j = json_decode($r['body'], TRUE);
	ok('answers 401 JSON, not the login page', $r['code'] === 401 && isset($j['type'], $j['message']) && $j['type'] === 'error', $r['code']);

	$count = function() use ($db){ return (int) $db->query('SELECT COUNT(*) FROM ci_sessions')->fetchColumn(); };
	$n = $count();
	for( $i = 0; $i < 20; $i++ ){ req($V4.$PROBE, array('ajax' => (bool) ($i % 2))); }
	ok('refused requests leave no session rows', $count() <= $n, ($count() - $n).' rows added');

	echo "== log\n";
	$new = log_errors() - $errorsBefore;
	ok('no new errors in application/logs', $new === 0, $new.' new');

} finally {

	foreach( $tmp as $t ){ $db->exec('DELETE FROM admins WHERE id_admin = '.(int) $t['id']); }
	$del = $db->prepare('DELETE FROM ci_sessions WHERE id = ?');
	foreach( array_keys($opened) as $id ){ $del->execute(array($id)); }
}

echo "\n$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
