<?php
/**
 * Runs every regression script that needs only PHP + the scratch DB (no Apache, no printer, no login) and prints one summary.
 *
 *   C:\xampp\php\php.exe tools\test_all.php          all
 *   C:\xampp\php\php.exe tools\test_all.php --fast   skip test_roles (about 80 s) and test_perf
 *
 * Needs MySQL running. The scratch database `restaurant_test` is created/refreshed automatically from the live schema
 * (rebuild by hand: set TEST_REBUILD=1). Live data is never touched. Not included: test_sessions.php / test_web_access.php (need Apache + a login).
 */
if( PHP_SAPI !== 'cli' ){ exit("CLI only\n"); }

$scripts = array('test_env', 'test_mail', 'test_money', 'test_stock', 'test_cash', 'test_http_flow', 'test_http_pay', 'test_reports_csv', 'test_waiter_tips', 'test_bundles', 'test_product_printer', 'test_paper_width', 'test_print_resilience', 'test_split_report', 'test_top_sold', 'test_backup', 'test_perf', 'test_roles');
if( in_array('--fast', $argv, TRUE) ){ $scripts = array_diff($scripts, array('test_roles', 'test_perf')); }

$fail = 0;
foreach( $scripts as $s ){
	$t = microtime(TRUE);
	$out = array();
	exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/'.$s.'.php').' 2>&1', $out, $rc);
	$last = trim(end($out));
	printf("%-6s %-12s %5.1fs  %s\n", $rc === 0 ? 'PASS' : 'FAIL', $s, microtime(TRUE) - $t, $last);
	if( $rc !== 0 ){
		$fail++;
		foreach( $out as $line ){ if( strpos($line, 'FAIL') === 0 || strpos($line, '      ') === 0 ){ echo '       '.$line."\n"; } }
	}
}
echo $fail ? "\n$fail script(s) FAILED\n" : "\nAll regression scripts passed\n";
exit($fail ? 1 : 0);
