<?php
/**
 * Real HTTP against the REAL app code on the SCRATCH database: starts N `php -S` servers (Windows PHP has no worker pool, so one
 * server = one request at a time; N servers = N truly parallel requests), all with DB_NAME=restaurant_test.
 *
 *   require __DIR__.'/lib/http.php';  $s = http_start(3);  $c = http_login($s[0], 'user', 'pass');  http_post($s[1], '/kitchen/send', $post, $c);
 *   ... http_stop();
 * A client "browser" is an array holding its cookies ($c), updated by every call.
 */
$GLOBALS['http_procs'] = array();

function http_start($n = 1, $base = 18090){

	$root = dirname(__DIR__, 2);
	$env = array_merge(getenv(), array('DB_NAME' => getenv('TEST_DB') ?: 'restaurant_test'));
	$urls = array();
	for( $i = 0; $i < $n; $i++ ){
		$port = $base + $i;
		$p = proc_open(escapeshellarg(PHP_BINARY).' -S 127.0.0.1:'.$port.' '.escapeshellarg(__DIR__.'/router.php'), array(1 => array('file', 'NUL', 'w'), 2 => array('file', 'NUL', 'w')), $pipes, $root, $env);   // php -S logs every request to stderr: an undrained pipe fills up and wedges the server
		$GLOBALS['http_procs'][] = array($p, $pipes);
		$urls[] = 'http://127.0.0.1:'.$port;
	}
	register_shutdown_function('http_stop');
	foreach( $urls as $u ){
		for( $k = 0; $k < 100; $k++ ){
			$h = @fsockopen(parse_url($u, PHP_URL_HOST), parse_url($u, PHP_URL_PORT), $e, $m, 0.2);
			if( $h ){ fclose($h); break; }
			usleep(100000);
		}
	}
	return $urls;
}

function http_stop(){

	foreach( $GLOBALS['http_procs'] as $pr ){
		$st = proc_get_status($pr[0]);
		if( $st['running'] ){ exec('taskkill /F /T /PID '.(int) $st['pid'].' >NUL 2>&1'); }
		@proc_close($pr[0]);
	}
	$GLOBALS['http_procs'] = array();
}

/** One request. $jar = array(name => value) of cookies, updated. Returns array(status, body, redirect_location|NULL). */
function http_req($base, $method, $path, $post = NULL, &$jar = array(), $headers = array()){

	$h = curl_init($base.$path);
	$hdr = $headers;
	if( $jar ){ $c = array(); foreach( $jar as $k => $v ){ $c[] = $k.'='.$v; } $hdr[] = 'Cookie: '.implode('; ', $c); }
	curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_HEADER => TRUE, CURLOPT_TIMEOUT => (int) (getenv("HTTP_TIMEOUT") ?: 60), CURLOPT_FOLLOWLOCATION => FALSE, CURLOPT_HTTPHEADER => $hdr, CURLOPT_CUSTOMREQUEST => $method));
	if( $post !== NULL ){ curl_setopt($h, CURLOPT_POSTFIELDS, is_array($post) ? http_build_query($post) : $post); }
	$raw = curl_exec($h);
	$status = (int) curl_getinfo($h, CURLINFO_HTTP_CODE);
	$hs = (int) curl_getinfo($h, CURLINFO_HEADER_SIZE);
	curl_close($h);
	$head = substr((string) $raw, 0, $hs); $body = substr((string) $raw, $hs);
	if( preg_match_all('/^Set-Cookie:\s*([^=;]+)=([^;]*)/mi', $head, $m, PREG_SET_ORDER) ){
		foreach( $m as $c ){ if( $c[2] === 'deleted' ){ unset($jar[$c[1]]); } else{ $jar[$c[1]] = $c[2]; } }
	}
	return array($status, $body, preg_match('/^Location:\s*(\S+)/mi', $head, $l) ? $l[1] : NULL);
}

function http_ajax($base, $method, $path, $post = NULL, &$jar = array()){

	return http_req($base, $method, $path, $post, $jar, array('X-Requested-With: XMLHttpRequest'));
}

/** Logs in through the real form; returns the cookie jar. */
function http_login($base, $user, $pass){

	$jar = array();
	http_req($base, 'GET', '/login', NULL, $jar);
	$r = http_req($base, 'POST', '/login/check', array('username' => $user, 'password' => $pass), $jar);
	return $jar;
}

/** The single-use form token the page embeds as tk (the order screen puts it in a JS variable / hidden input). */
function http_tk($body){

	if( preg_match('/TK\s*=\s*"([a-f0-9]{32})"/', $body, $m) ){ return $m[1]; }
	if( preg_match('/name="tk"\s+value="([^"]+)"/', $body, $m) ){ return $m[1]; }
	if( preg_match('/value="([a-f0-9]{32})"\s+name="tk"/', $body, $m) ){ return $m[1]; }
	if( preg_match('/tk["\']?\s*[:=]\s*["\']([a-f0-9]{32})["\']/', $body, $m) ){ return $m[1]; }
	return NULL;
}
