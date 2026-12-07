<?php
/**
 * Proves the regression scripts have teeth: re-injects known bugs into the app code one at a time and requires the
 * matching tools/test_*.php to FAIL. The original file is always restored (also on Ctrl+C / fatal error).
 *
 *   C:\xampp\php\php.exe tools\mutation_check.php          all mutations
 *   C:\xampp\php\php.exe tools\mutation_check.php money    only mutations whose test name contains "money"
 *
 * Do not run while someone else is editing the mutated files.
 */
if( PHP_SAPI !== 'cli' ){ exit("CLI only\n"); }

$root = dirname(__DIR__);
$php  = PHP_BINARY;
$M = require __DIR__.'/lib/mutations.php';
$filter = isset($argv[1]) ? $argv[1] : '';

$current = NULL; $original = NULL;
function restore(){ global $current, $original; if( $current !== NULL && $original !== NULL ){ file_put_contents($current, $original); $original = NULL; } }
register_shutdown_function('restore');
if( function_exists('sapi_windows_set_ctrl_handler') ){ sapi_windows_set_ctrl_handler(function(){ restore(); exit(130); }); }

$survived = 0; $killed = 0;
foreach( $M as $m ){
	if( $filter !== '' && strpos($m['test'], $filter) === FALSE ){ continue; }
	$file = $root.'/'.$m['file'];
	$current = $file;
	$original = file_get_contents($file);
	if( strpos($original, "
") !== FALSE ){ $m['search'] = str_replace("
", "
", $m['search']); $m['replace'] = str_replace("
", "
", $m['replace']); }   // CRLF files
	if( substr_count($original, $m['search']) !== 1 ){ echo 'SKIP  '.$m['name']." (search text not found exactly once)\n"; $original = NULL; continue; }
	file_put_contents($file, str_replace($m['search'], $m['replace'], $original));
	$out = array();
	exec(escapeshellarg($php).' '.escapeshellarg($root.'/tools/'.$m['test'].'.php').' 2>&1', $out, $rc);
	restore();
	if( $rc === 0 ){ $survived++; echo 'ALIVE '.$m['name']."  <- the test did NOT notice this bug\n"; }
	else{ $killed++; echo 'KILLED '.$m['name']."\n"; }
}
echo "\n$killed killed, $survived survived\n";
exit($survived ? 1 : 0);
