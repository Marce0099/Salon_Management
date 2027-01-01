<?php
/**
 * Cash report mail (MY_PHPMailer): the owner comes from .env, missing settings send nothing, a silent mail server cannot hang the request.
 * No database, no Apache, no real mail. Usage: C:\xampp\php\php.exe tools\test_mail.php
 */
if( PHP_SAPI !== 'cli' ){ exit("CLI only\n"); }

define('BASEPATH', 'x');
define('FCPATH', sys_get_temp_dir().DIRECTORY_SEPARATOR.'zzmail_'.getmypid().DIRECTORY_SEPARATOR);

foreach( array('OWNER_EMAIL', 'EMAIL_HOST', 'EMAIL_PORT', 'EMAIL_USERNAME', 'EMAIL_PASSWORD') as $k ){
	if( getenv($k) !== FALSE ){ exit("FAIL $k is set in the real environment; unset it to run this test\n"); }
}
mkdir(FCPATH);
register_shutdown_function(function(){ @unlink(FCPATH.'.env'); @rmdir(FCPATH); });

// app_env() caches the file on first use, so the owner is written before anything reads it
file_put_contents(FCPATH.'.env', "OWNER_EMAIL=\"zztest-owner@example.com\"\n");

require __DIR__.'/../application/config/env.php';
require __DIR__.'/../application/libraries/MY_PHPMailer.php';

class Stub_config{
	public $items = array();
	public function load($f){}
	public function item($k){ return isset($this->items[$k]) ? $this->items[$k] : NULL; }
}
$CI = new stdClass;
$CI->config = new Stub_config;
function &get_instance(){ global $CI; return $CI; }

$fail = 0; $n = 0;
function check($label, $ok){ global $fail, $n; $n++; if( !$ok ){ $fail++; echo "FAIL $label\n"; } else { echo "ok   $label\n"; } }

function mailer($items){
	global $CI;
	$CI->config->items = $items + array('from_email' => 'zztest-from@example.com', 'from_name' => 'ZZTEST');
	return new MY_PHPMailer();
}
function inner($m){ $p = new ReflectionProperty('MY_PHPMailer', 'phpmailer'); $p->setAccessible(TRUE); return $p->getValue($m); }
function attempt($m, $method){
	$t = microtime(TRUE); $err = '';
	try{ $m->$method('<p>ZZTEST</p>'); } catch( \Throwable $e ){ $err = $e->getMessage(); }
	return array($err, microtime(TRUE) - $t);
}

// a server that accepts the connection and never says a word
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$port = (int) substr(strrchr(stream_socket_get_name($srv, FALSE), ':'), 1);
$full = array('smtp_host' => '127.0.0.1', 'smtp_port' => $port, 'smtp_user' => 'u', 'smtp_pass' => 'p');

foreach( array('smtp_host' => 'EMAIL_HOST', 'smtp_user' => 'EMAIL_USERNAME', 'smtp_pass' => 'EMAIL_PASSWORD') as $item => $key ){
	foreach( array('sendOpenCash', 'sendCloseCash') as $method ){
		list($err, $secs) = attempt(mailer(array($item => '  ') + $full), $method);
		check("$method without $key: refused by name, no connection", strpos($err, 'not configured') !== FALSE && strpos($err, $key) !== FALSE && $secs < 1);
	}
}
$r = array($srv); $w = $x = NULL;
check('nothing connected while unconfigured', stream_select($r, $w, $x, 0) === 0);

$m = mailer($full);
list($err, $secs) = attempt($m, 'sendOpenCash');
$to = inner($m)->getToAddresses();
check('owner taken from .env', count($to) === 1 && $to[0][0] === 'zztest-owner@example.com');
check('silent server ends in an error, not a hang ('.round($secs, 1).' s)', $err !== '' && $secs < 25);
check('timeouts are 10 s', inner($m)->Timeout === 10 && inner($m)->getSMTPInstance()->Timelimit === 10);

list($err, $secs) = attempt(mailer(array('smtp_port' => 1) + $full), 'sendCloseCash');
check('closed port ends in an error quickly ('.round($secs, 1).' s)', $err !== '' && $secs < 25);

echo "\n".($n - $fail)."/$n passed\n";
exit($fail ? 1 : 0);
