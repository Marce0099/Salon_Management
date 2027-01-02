<?php
/**
 * Test harness bootstrap: boots the REAL CodeIgniter (models, libraries, helpers) from the command line against a
 * SCRATCH database (`restaurant_test`), never against the live `restaurant` one.
 *
 *   require __DIR__.'/lib/boot.php';   // gives $CI (the controller instance), helpers t_ok()/t_done()
 *
 * The scratch DB is (re)built from the live schema + reference rows by tools/lib/scratch_db.php; set TEST_DB to use another name.
 * Refuses to run when the target database is not the scratch one.
 */

if( PHP_SAPI !== 'cli' ){ exit("CLI only\n"); }

$root = dirname(__DIR__, 2);
$testDb = getenv('TEST_DB') ?: 'restaurant_test';
if( !preg_match('/_test$/', $testDb) ){ exit("TEST_DB must end in _test (got $testDb)\n"); }

// process environment wins over .env (see application/config/env.php), so every connection of this process hits the scratch DB
$_SERVER['REQUEST_URI'] = '/print_agent/harness';   // autoload.php then skips the session library (CLI has no cookie)
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_USER_AGENT'] = 'harness';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['HTTP_HOST'] = 'localhost';

define('ENVIRONMENT', 'development');
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_STRICT);
ini_set('display_errors', 1);
chdir($root);
define('SELF', 'index.php');
define('BASEPATH', str_replace('\\', '/', realpath($root.'/system')).'/');
define('FCPATH', $root.'/');
define('SYSDIR', 'system');
define('APPPATH', realpath($root.'/application').DIRECTORY_SEPARATOR);
define('VIEWPATH', APPPATH.'views'.DIRECTORY_SEPARATOR);

require __DIR__.'/scratch_db.php';
require $root.'/application/config/env.php';
$liveDb = app_env('DB_NAME');   // read BEFORE overriding
if( $liveDb === $testDb ){ $liveDb = NULL; }   // child process of a test: the scratch DB already exists
putenv('DB_NAME='.$testDb);
if( $liveDb !== NULL ){ scratch_db_ensure($root, $testDb, $liveDb); }

require BASEPATH.'core/Common.php';
require APPPATH.'config/constants.php';

define('CI_VERSION', '3.0.0');
define('MB_ENABLED', extension_loaded('mbstring'));
define('ICONV_ENABLED', extension_loaded('iconv'));
$BM =& load_class('Benchmark', 'core');
$EXT =& load_class('Hooks', 'core');
$CFG =& load_class('Config', 'core');
$UNI =& load_class('Utf8', 'core');
$URI =& load_class('URI', 'core');
$RTR =& load_class('Router', 'core');
$OUT =& load_class('Output', 'core');
$SEC =& load_class('Security', 'core');
$IN  =& load_class('Input', 'core');
$LANG =& load_class('Lang', 'core');

require BASEPATH.'core/Controller.php';
function &get_instance(){ return CI_Controller::get_instance(); }
if( file_exists(APPPATH.'core/'.$CFG->config['subclass_prefix'].'Controller.php') ){
	require APPPATH.'core/'.$CFG->config['subclass_prefix'].'Controller.php';
}

$CI = class_exists('CI', FALSE) && isset(CI::$APP) ? CI::$APP : new CI_Controller();   // MX/Base.php already created the application object
$CI->db = $CI->load->database('', TRUE);
foreach( array('url','data','misc','date','cash','money') as $h ){ $CI->load->helper($h); }

require __DIR__.'/Harness_session.php';
// register the stand-in as the framework's `session` library so EVERY controller constructed later gets it as $this->session
load_class('Harness_session', '../tools/lib');
$loaded =& is_loaded(); $loaded['session'] = 'Harness_session';
$CI->session = load_class('Harness_session', '../tools/lib');
if( getenv('HARNESS_SESSION') ){ $CI->session->data = json_decode(getenv('HARNESS_SESSION'), TRUE); }
/** Act as another role in the rest of the script. */
function t_login($role = 'super', $id = 1, $name = 'harness'){ global $CI; $CI->session->data = array('id_admin' => $id, 'admin_name' => $name, 'role' => $role); }
$CI->load->library('form_validation');
$CI->load->library('audit');
$CI->db->query("SET time_zone = '+00:00'");

$GLOBALS['t_pass'] = 0;
$GLOBALS['t_fail'] = 0;

/** One PASS/FAIL row. */
function t_ok($name, $cond, $detail = ''){

	$cond ? $GLOBALS['t_pass']++ : $GLOBALS['t_fail']++;
	echo ($cond ? 'PASS ' : 'FAIL ').$name.($cond || $detail === '' ? '' : '  -> '.$detail)."\n";
}

/** Equality row that prints both sides on failure. */
function t_eq($name, $expect, $got){

	t_ok($name, $expect == $got && (is_null($expect) === is_null($got)), 'expected '.var_export($expect, TRUE).' got '.var_export($got, TRUE));
}

function t_done(){

	echo "\n".$GLOBALS['t_pass'].' passed, '.$GLOBALS['t_fail']." failed\n";
	exit($GLOBALS['t_fail'] ? 1 : 0);
}
