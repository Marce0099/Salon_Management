<?php
/**
 * Role matrix regression net: every controller x every public method x {no login, deactivated, trabajador, administrador, super}.
 * Each combination boots a child process (scratch DB, fake session) and constructs the controller with the router pointing at
 * that method; ALLOWED = the constructor-level gate let the request through, BLOCKED = it ended the request (redirect/401/exit).
 * Gates that live INSIDE a method body are not reached here (the method is not executed): those are listed under "inline gates"
 * and need the HTTP/browser pass of the stage gate.
 *
 *   C:\xampp\php\php.exe tools\test_roles.php            check against tools/lib/roles_expected.php
 *   C:\xampp\php\php.exe tools\test_roles.php --dump     print the observed matrix (to review before encoding it)
 */
$child = getenv('ROLE_CASE');
if( $child !== FALSE && $child !== '' ){

	// ---- child: one (controller, method, role) ----
	list($ctl, $method, $role) = explode('|', $child);
	$ids = json_decode(getenv('ROLE_ADMIN_IDS'), TRUE);
	$sess = array('id_admin' => NULL, 'admin_name' => NULL, 'role' => NULL);
	if( $role !== 'none' ){
		$sess = array('id_admin' => $ids[$role], 'admin_name' => 'ZZTEST '.($role === 'inactive' ? 'administrador' : $role), 'role' => $role === 'inactive' ? 'administrador' : $role);
	}
	ob_start();   // anything the app prints stays buffered so headers/redirects behave; results go straight to STDOUT
	putenv('HARNESS_SESSION='.json_encode($sess));
	require __DIR__.'/lib/boot.php';
	register_shutdown_function(function(){ global $reached; if( empty($reached) ){ fwrite(STDOUT, "
ROLE_RESULT:BLOCKED
"); } });
	$RTR->class = strtolower($ctl); $RTR->method = $method;
	require_once APPPATH.'controllers/'.$ctl.'.php';
	$obj = new $ctl();
	$reached = TRUE;
	fwrite(STDOUT, "
ROLE_RESULT:ALLOWED
");
	if( getenv('ROLE_RUN') && $role !== 'none' && $role !== 'inactive' ){
		// run the method with empty input; classify HOW it ended (gates that live inside method bodies show up here)
		$_GET = $_POST = array();
		$GLOBALS['ran'] = TRUE;
		ob_start();
		register_shutdown_function(function(){
			if( empty($GLOBALS['ran']) ){ return; }
			$o = ''; while( ob_get_level() ){ $o = ob_get_clean().$o; }
			fwrite(STDOUT, "
ROLE_RUN:".(trim($o) === '' ? 'EXIT-EMPTY' : 'EXIT-TEXT:'.substr(preg_replace('/\s+/', ' ', strip_tags($o)), 0, 70))."
");
		});
		try{ $obj->$method(); $o = ob_get_clean(); $GLOBALS['ran'] = FALSE; fwrite(STDOUT, "
ROLE_RUN:RETURN:".substr(preg_replace('/\s+/', ' ', strip_tags($o)), 0, 70)."
"); }
		catch( Throwable $e ){ $o = ob_get_clean(); $GLOBALS['ran'] = FALSE; fwrite(STDOUT, "
ROLE_RUN:THROW:".substr($e->getMessage(), 0, 60)."
"); }
	}
	exit(0);
}

$root = dirname(__DIR__);
$dump = in_array('--dump', $argv, TRUE);
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
fx_reset();

// controllers that are not session-gated by design
$skip = array('Login', 'Print_agent');
$roles = array('none', 'inactive', 'trabajador', 'administrador', 'super');

$cases = array();
foreach( glob($root.'/application/controllers/*.php') as $f ){
	$ctl = basename($f, '.php');
	if( $ctl === 'index' || in_array($ctl, $skip, TRUE) ){ continue; }
	$src = file_get_contents($f);
	if( !preg_match('/class\s+'.$ctl.'\s+extends\s+(\w+)/i', $src, $mm) ){ continue; }
	preg_match_all('/public function\s+(\w+)\s*\(/', $src, $ms);
	foreach( array_unique($ms[1]) as $m ){
		if( $m === '__construct' || $m[0] === '_' ){ continue; }
		$cases[] = array($ctl, $m);
	}
}

$observed = array(); $ran = array(); $errors = array();
$pending = array();
$mk = function($ctl, $m, $role) use ($root){
	$env = array_merge(getenv(), array('ROLE_CASE' => $ctl.'|'.$m.'|'.$role, 'ROLE_ADMIN_IDS' => json_encode($GLOBALS['ids'])));
	return proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, $env) ? array($pipes) : NULL;
};

$GLOBALS['ids'] = array('trabajador' => fx_admin('trabajador'), 'administrador' => fx_admin('administrador'), 'super' => fx_admin('super'), 'inactive' => fx_admin('administrador', 0));

$jobs = array();
foreach( $cases as $c ){ foreach( $roles as $r ){ $jobs[] = array($c[0], $c[1], $r); } }
$running = array(); $i = 0; $max = 8;
while( $i < count($jobs) || $running ){
	while( $i < count($jobs) && count($running) < $max ){
		$j = $jobs[$i++];
		$env = array_merge(getenv(), array('ROLE_CASE' => implode('|', $j), 'ROLE_ADMIN_IDS' => json_encode($GLOBALS['ids']), 'ROLE_RUN' => '1'));
		$p = proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, $env);
		stream_set_blocking($pipes[1], FALSE); stream_set_blocking($pipes[2], FALSE);
		$running[] = array($p, $pipes, $j, '');
	}
	foreach( $running as $k => &$r ){
		$r[3] .= stream_get_contents($r[1][1]); stream_get_contents($r[1][2]);
		$st = proc_get_status($r[0]);
		if( !$st['running'] ){
			$r[3] .= stream_get_contents($r[1][1]);
			proc_close($r[0]);
			$out = $r[3];
			$res = strpos($out, 'ROLE_RESULT:ALLOWED') !== FALSE ? 'ALLOWED' : (strpos($out, 'ROLE_RESULT:BLOCKED') !== FALSE ? 'BLOCKED' : 'ERROR');
			$observed[$r[2][0]][$r[2][1]][$r[2][2]] = $res;
			$ran[$r[2][0]][$r[2][1]][$r[2][2]] = preg_match('/ROLE_RUN:(.*)/', $out, $mr) ? trim($mr[1]) : '-';
			if( $res === 'ERROR' ){ $errors[] = implode('|', $r[2]).': '.substr(trim($out), 0, 150); }
			unset($running[$k]);
		}
	}
	unset($r);
	usleep(20000);
}

// ---- a silent exit is only believed when it repeats: a child that was starved/killed under load also prints nothing ----
foreach( $ran as $ctl => $ms ){
	foreach( $ms as $m => $rs ){
		foreach( $rs as $role => $tag ){
			if( $tag !== 'EXIT-EMPTY' ){ continue; }
			for( $again = 0; $again < 2 && $ran[$ctl][$m][$role] === 'EXIT-EMPTY'; $again++ ){
				$env = array_merge(getenv(), array('ROLE_CASE' => $ctl.'|'.$m.'|'.$role, 'ROLE_ADMIN_IDS' => json_encode($GLOBALS['ids']), 'ROLE_RUN' => '1'));
				$p = proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, $env);
				$out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($p);
				if( preg_match('/ROLE_RUN:(.*)/', $out, $mr) ){ $ran[$ctl][$m][$role] = trim($mr[1]); }
			}
		}
	}
}

// ---- inline gates: `if( !$this->is_admin() ) ...` within the first lines of a method body (static scan) ----
function inline_gate($root, $ctl, $method){
	static $src = array();
	if( !isset($src[$ctl]) ){ $src[$ctl] = file_get_contents($root.'/application/controllers/'.$ctl.'.php'); }
	if( !preg_match('/public function\s+'.preg_quote($method, '/').'\s*\([^)]*\)\s*\{(.{0,1400})/s', $src[$ctl], $m) ){ return 'trabajador'; }
	$m[1] = preg_split('/\n\s*(public|private|protected)\s+function\s/', $m[1])[0];   // stop at the next method
	$head = implode("
", array_slice(preg_split('/\R/', $m[1]), 0, 22));
	if( preg_match('/!\s*\$this->is_super\(\)/', $head) ){ return 'super'; }
	if( preg_match('/(requireAdmin|denyUnlessAdmin)\(\)/', $head) ){ return 'administrador'; }
	if( preg_match('/!\s*\$this->is_admin\(\)/', $head) ){ return 'administrador'; }
	return 'trabajador';
}

/** Lowest role that gets past BOTH the constructor gate (observed) and the inline gate (scanned); 'nobody' = blocked for all. */
$effective = array();
$rank = array('trabajador' => 1, 'administrador' => 2, 'super' => 3);
foreach( $observed as $ctl => $ms ){
	foreach( $ms as $m => $rs ){
		$ctor = $rs['trabajador'] === 'ALLOWED' ? 'trabajador' : ($rs['administrador'] === 'ALLOWED' ? 'administrador' : ($rs['super'] === 'ALLOWED' ? 'super' : 'nobody'));
		$in = inline_gate($root, $ctl, $m);
		// dynamic inline gate: the lowest role whose run did NOT end with a permission message / silent redirect that a higher role avoided
		$tags = $ran[$ctl][$m];
		$msg = function($t){ return $t !== '-' && preg_match('/No se encontro resultado|No tiene permiso|sin permiso|no autorizado/i', $t); };
		// differential: a role is gated when it gets a permission message (or a silent exit) that the next higher role does NOT get;
		// identical output for two roles means the message is a plain "not found" for empty input, not a gate (the static scan covers those)
		$gated = function($t, $higher) use ($msg){ return $t !== '-' && $higher !== '-' && $t !== $higher && ($msg($t) || ($t === 'EXIT-EMPTY' && $higher !== 'EXIT-EMPTY')); };
		$dyn = 'trabajador';
		if( $gated($tags['trabajador'], $tags['administrador']) ){ $dyn = 'administrador'; }
		if( $gated($tags['administrador'], $tags['super']) ){ $dyn = 'super'; }
		if( $rank[$dyn] > $rank[$in] ){ $in = $dyn; }
		$effective[$ctl.'::'.$m] = $ctor === 'nobody' ? 'nobody' : ($rank[$in] > $rank[$ctor] ? $in : $ctor);
		// an unauthenticated or deactivated account must never pass the constructor
		if( $rs['none'] !== 'BLOCKED' || $rs['inactive'] !== 'BLOCKED' ){ $effective[$ctl.'::'.$m] = 'OPEN-TO-ANONYMOUS'; }
	}
}

if( $dump ){
	foreach( array('trabajador', 'administrador', 'super', 'nobody', 'OPEN-TO-ANONYMOUS') as $lvl ){
		$names = array_keys(array_filter($effective, function($v) use ($lvl){ return $v === $lvl; }));
		echo "== $lvl (".count($names).") ==
  ".implode("
  ", $names)."
";
	}
	if( getenv('ROLE_TAGS') ){
		foreach( $ran as $c => $ms ){ foreach( $ms as $m => $t ){ echo str_pad($c.'::'.$m, 40).' T='.$t['trabajador'].' | A='.$t['administrador']."
"; } }
	}
	fx_reset();
	exit(0);
}

$exp = require __DIR__.'/lib/roles_expected.php';
foreach( isset($errors) ? $errors : array() as $e ){ t_ok('child ran: '.$e, FALSE); }

$anon = array_keys(array_filter($effective, function($v){ return $v === 'OPEN-TO-ANONYMOUS'; }));
t_ok('no controller method lets an anonymous or deactivated account through', !$anon, implode(', ', $anon));

$bad = array();
foreach( $effective as $name => $lvl ){
	$want = isset($exp[$name]) ? $exp[$name] : (isset($exp['*'.strstr($name, '::', TRUE)]) ? $exp['*'.strstr($name, '::', TRUE)] : NULL);
	if( $want === NULL ){ $bad[] = "$name has no expectation (new method? add it to tools/lib/roles_expected.php); observed $lvl"; }
	elseif( $want !== $lvl ){ $bad[] = "$name expected $want, observed $lvl"; }
}
t_ok(count($effective).' controller methods match the expected minimum role', !$bad, implode(' | ', array_slice($bad, 0, 6)).(count($bad) > 6 ? ' ... +'.(count($bad) - 6) : ''));
foreach( $bad as $b ){ echo "      $b
"; }
$stale = array_diff(array_filter(array_keys($exp), function($k){ return $k[0] !== '*'; }), array_keys($effective));
t_ok('expectation file has no stale entries', !$stale, implode(', ', $stale));
fx_reset();
t_done();

