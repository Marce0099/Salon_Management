<?php
/**
 * Cash sessions regression net (migration 034 time-window model): one open at a time (also under parallel opens),
 * multi-day sessions, several per day, window boundaries (start inclusive, closed end EXCLUSIVE), open tabs block closing.
 *
 *   C:\xampp\php\php.exe tools\test_cash.php
 */
$worker = getenv('CASH_WORKER') ? getenv('CASH_WORKER') : NULL;
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
$CI->load->model('cash_mdl');
$CI->load->model('floor_mdl');
$C = $CI->cash_mdl;

function open_data($admin, $at = NULL){
	return array('open_date_time' => $at ?: gmdate('Y-m-d H:i:s'), 'open_quantity' => '100', 'open_quantity_dollar' => '0', 'open_id_admin' => $admin);
}
function try_open($C, $admin, $at = NULL){
	try{ $C->save_open(open_data($admin, $at)); return TRUE; }catch( Exception $e ){ return $e->getMessage(); }
}
function close_data($admin, $at){
	return array('close_date_time' => $at, 'close_user_quantity_cordobas' => '100', 'close_user_quantity_dollar' => '0', 'close_id_admin' => $admin,
		'close_quantity_cordobas' => '100', 'close_quantity_dollar' => '0', 'close_quantity_pos' => '0', 'close_quantity_transfer' => '0', 'close_quantity_cupon' => '0');
}
function outcome($admin, $at, $qty){
	global $CI;
	$CI->db->insert('outcomes', array('id_admin' => $admin, 'quantity' => (string) $qty, 'description' => 'ZZTEST', 'date_time' => $at));
}
function sale_at($at){
	global $CI;
	$CI->db->insert('sales', array('date_time' => $at, 'dollar_ex_buy' => 36.4, 'dollar_ex_sell' => 37.1, 'tip' => 0, 'iva' => 0));
	$id = $CI->db->insert_id();
	$CI->db->insert('sale_payments', array('id_sale' => $id, 'payment_method' => 'cash', 'cordoba' => 10, 'dolar' => 0));
	return $id;
}

if( $worker === 'open' ){
	while( microtime(TRUE) < (float) getenv('CASH_START') ){ usleep(200); }
	$r = try_open($C, (int) getenv('CASH_ADMIN')); echo $r === TRUE ? 'OK' : 'NO:'.$r;
	exit(0);
}

fx_reset();
$admin = fx_admin('administrador');
$H = 3600; $now = time();
$t = function($off) use ($now){ return gmdate('Y-m-d H:i:s', $now + $off); };

// ----- one open session at a time -----
t_ok('no open session at the start', $C->getOpenedCash() === NULL || !$C->getOpenedCash());
t_eq('first open works', TRUE, try_open($C, $admin, $t(-10 * $H)));
$r = try_open($C, $admin, $t(-9 * $H));
t_eq('a second open while one is open is refused', 'cash already open', $r);
t_eq('still exactly one session', 1, fx_count('cash'));
$R = $C->getOpenedCash();
t_eq('getOpenedCash returns the open one', 1, (int) $R->id_cash);

// ----- window membership: start inclusive, open end = now -----
outcome($admin, $t(-10 * $H - 1), 5);     // one second BEFORE the session
outcome($admin, $t(-10 * $H), 7);         // exactly at the start
outcome($admin, $t(-5 * $H), 11);
$m = $C->getCashMovements($R);
t_eq('outcome 1s before opening is NOT in the session', 18, (float) $m['outcomes_total']);
t_eq('outcome at the exact start IS in the session', 2, count($m['outcomes']));
$tomorrow = gmdate('Y-m-d H:i:s', $now + 2 * $H);
outcome($admin, $tomorrow, 99);
$m = $C->getCashMovements($R);
t_eq('a future-dated movement is not in an open session yet', 18, (float) $m['outcomes_total']);

// ----- closing -----
$closeAt = $t(-2 * $H);
$C->save_close(close_data($admin, $closeAt));
t_ok('after closing nothing is open', !$C->getOpenedCash());
try{ $C->save_close(close_data($admin, $closeAt)); $again = 'closed twice'; }catch( Exception $e ){ $again = $e->getMessage(); }
t_eq('closing with no open session throws', 'no open cash', $again);

// closed session end is EXCLUSIVE; a movement in the closing second belongs to the next session
outcome($admin, $closeAt, 1000);
$s1 = $C->getCash(1);
t_eq('outcome stamped exactly at close is NOT in the closed session', 18, (float) $C->getCashMovements($s1)['outcomes_total']);
t_eq('...and the session after (opened at the same second) takes it', TRUE, try_open($C, $admin, $closeAt));
$s2 = $C->getOpenedCash();
t_eq('...the new session counts it', 1000, (float) $C->getCashMovements($s2)['outcomes_total']);
t_eq('a second session the same day was allowed', 2, fx_count('cash'));

// a sale exactly at the boundary is counted ONCE across the two sessions
sale_at($closeAt);
$cnt1 = $C->getCashMovements($C->getCash(1))['sales_cash_num'];
$cnt2 = $C->getCashMovements($C->getOpenedCash())['sales_cash_num'];
t_eq('boundary-second sale counted in exactly one session', 1, $cnt1 + $cnt2);
t_eq('...in the later one', 1, $cnt2);

// ----- sessions spanning midnight -----
fx_reset(); $admin = fx_admin();
$C->save_open(open_data($admin, '2026-03-10 23:00:00'));
outcome($admin, '2026-03-10 23:59:59', 1);
outcome($admin, '2026-03-11 00:00:00', 2);
outcome($admin, '2026-03-11 01:59:59', 4);
outcome($admin, '2026-03-11 02:00:00', 8);       // = close instant, excluded
$C->save_close(close_data($admin, '2026-03-11 02:00:00'));
$m = $C->getCashMovements($C->getCash(1));
t_eq('session 23:00 -> 02:00 next day holds both sides of midnight', 7, (float) $m['outcomes_total']);
t_eq('...and not the movement stamped at the closing instant', 3, count($m['outcomes']));

// ----- parallel "abrir caja": exactly one wins -----
fx_reset(); $admin = fx_admin();
$procs = array();
$startAt = microtime(TRUE) + 4;
for( $i = 0; $i < 10; $i++ ){
	$procs[] = proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pp, NULL, array_merge(getenv(), array('CASH_WORKER' => 'open', 'CASH_ADMIN' => $admin, 'CASH_START' => (string) $startAt)));
	$pipes[] = $pp;
}
$res = array();
foreach( $procs as $i => $p ){ $res[] = trim(stream_get_contents($pipes[$i][1])); stream_get_contents($pipes[$i][2]); proc_close($p); }
t_eq('10 parallel opens: exactly one OK', 1, count(array_filter($res, function($v){ return $v === 'OK'; })));
t_eq('...exactly one open session row', 1, fx_count('cash'));

// ----- close refused while a tab is open (model the controller relies on) -----
fx_reset();
t_eq('no open tabs -> list empty', 0, count($CI->floor_mdl->openTabTables()));
list($tab, $bill) = fx_tab('ZZTEST-cash');
$ot = $CI->floor_mdl->openTabTables();
t_eq('an open tab is reported (blocks closing)', 1, count($ot));
t_eq('...with its table label', 'ZZTEST-cash', $ot[0]['label']);
$CI->db->where('id_tab', $tab)->update('tabs', array('status' => 'void'));
t_eq('a voided tab no longer blocks', 0, count($CI->floor_mdl->openTabTables()));

fx_reset();
t_done();
