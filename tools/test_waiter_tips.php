<?php
/**
 * S4 "waiters see their own tips" over REAL HTTP on the scratch DB: linking a login to a mesero (employees.id_admin, migration 036)
 * and the /my_tips page + dashboard tile. Tries to break it: duplicate links, bad / inactive accounts, rollback of a refused create,
 * parallel admins linking one account, tampering with URL params, unlinked accounts, XSS names, date edges, roles.
 *
 *   C:\xampp\php\php.exe tools\test_waiter_tips.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

$PASS = 'zz-pass-'.mt_rand(1000, 9999);   // test-only value, exists only in the scratch DB
fx_reset();
// boot.php sets the CLI connection to UTC; the app reads TIMESTAMPs in the server zone, so seed in that zone
$CI->db->query('SET time_zone = @@global.time_zone');
$CI->db->query('TRUNCATE TABLE ci_sessions');
$CI->db->query('UPDATE employees SET id_admin = NULL');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%" OR name LIKE "<%"');

$w1 = fx_admin('trabajador'); $w2 = fx_admin('trabajador'); $w3 = fx_admin('trabajador'); $wu = fx_admin('trabajador');
$adm = array(fx_admin('administrador'), fx_admin('administrador'), fx_admin('administrador'), fx_admin('administrador'));
$off = fx_admin('trabajador', 0);
$CI->db->where('username LIKE', 'zztest%')->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$uname = function($id) use ($CI){ return $CI->db->get_where('admins', array('id_admin' => $id))->row()->username; };

$emp = function($name) use ($CI){ $CI->db->insert('employees', array('name' => $name, 'active' => 1)); return (int) $CI->db->insert_id(); };
$e1 = $emp('ZZTEST Ana'); $e2 = $emp('ZZTEST Beto'); $e3 = $emp('ZZTEST Carla'); $e4 = $emp('ZZTEST Dani'); $e5 = $emp('ZZTEST Eva');
$ex = $emp('<script>alert(1)</script>ZZTEST');
$link_of = function($e) use ($CI){ $r = $CI->db->get_where('employees', array('id_employee' => $e))->row(); return $r->id_admin === NULL ? NULL : (int) $r->id_admin; };

function sale_at($at, $emp, $tip, $total, $bill = NULL){
	global $CI;
	$CI->db->insert('sales', array('date_time' => $at, 'dollar_ex_buy' => 36.4, 'dollar_ex_sell' => 37.1, 'tip' => $tip, 'iva' => 0, 'id_employee' => $emp, 'id_bill' => $bill));
	$id = (int) $CI->db->insert_id();
	$CI->db->insert('sale_products', array('id_sale' => $id, 'id_product' => 1, 'quantity' => 1, 'price' => $total, 'discount' => 0));
	return $id;
}
list($tab, $bill) = fx_tab('<b>ZZTEST-9</b>');
$today = date('Y-m-d');
sale_at('2026-03-09 23:59:59', $e1, 1000, 10);      // day before range
sale_at('2026-03-10 00:00:00', $e1, 12.34, 123.40, $bill);
sale_at('2026-03-11 13:00:00', $e1, 0.01, 0.10);
sale_at('2026-03-12 23:59:59', $e1, 7.50, 75);
sale_at('2026-03-13 00:00:00', $e1, 2000, 10);      // day after range
sale_at('2026-03-11 14:00:00', $e2, 500, 5000);     // other waiter, same day
sale_at($today.' '.date('H:i:s', time() - 60), $e1, 3.21, 32.10);
sale_at($today.' 00:00:00', $e1, 1.00, 10);
sale_at($today.' 00:00:01', $e2, 99, 990);          // other waiter today

$S = http_start(4);
$A = array(); foreach( $adm as $i => $id ){ $A[$i] = http_login($S[$i], $uname($id), $PASS); }
$W1 = http_login($S[0], $uname($w1), $PASS); $WU = http_login($S[0], $uname($wu), $PASS);
t_ok('logins', isset($A[0]['ckcoco2'], $A[3]['ckcoco2'], $W1['ckcoco2'], $WU['ckcoco2']));

function form_tk($S, $path, &$jar){ $r = http_req($S, 'GET', $path, NULL, $jar); return preg_match('/id="tk" value="([a-f0-9]{32})"/', $r[1], $m) ? $m[1] : (preg_match('/\?tk=([a-f0-9]{32})/', $r[1], $m) ? $m[1] : NULL); }
function aj($r){ $j = json_decode($r[1], TRUE); return is_array($j) ? $j : array('type' => 'NOT-JSON:'.$r[0], 'message' => substr(strip_tags($r[1]), 0, 80)); }
function edit($S, &$jar, $e, $acc, $name = NULL){
	$tk = form_tk($S, '/employees/edit/'.$e, $jar);
	$post = array('tk' => $tk, 'name' => $name ?: 'ZZTEST edited '.$e, 'phone' => '');
	if( $acc !== '__absent__' ){ $post['id_admin'] = $acc; }
	return aj(http_ajax($S, 'POST', '/employees/edit/'.$e, $post, $jar));
}

// ================= linking =================
$r = http_req($S[0], 'GET', '/employees/edit/'.$e1, NULL, $A[0]);
t_ok('edit form offers the account select with the waiter account', strpos($r[1], 'name="id_admin"') !== FALSE && strpos($r[1], 'value="'.$w1.'"') !== FALSE);
t_ok('inactive account is NOT offered', strpos($r[1], 'value="'.$off.'"') === FALSE);
$j = edit($S[0], $A[0], $e1, (string) $w1, 'ZZTEST Ana');
t_eq('admin links Ana -> w1', 'success', $j['type']);
t_eq('...stored', $w1, $link_of($e1));
$au = $CI->db->query('SELECT after_json FROM audit_log WHERE action = "employee.update" AND entity_id = ? ORDER BY id DESC LIMIT 1', array((string) $e1))->row();
t_ok('...audited (employee.update after has id_admin)', $au && strpos($au->after_json, '"id_admin":'.$w1) !== FALSE || ($au && strpos($au->after_json, '"id_admin":"'.$w1.'"') !== FALSE), $au ? $au->after_json : 'no row');
$r = http_req($S[0], 'GET', '/employees/edit/'.$e2, NULL, $A[0]);
t_ok('account already linked to Ana is not offered for Beto', strpos($r[1], 'value="'.$w1.'"') === FALSE);
$j = edit($S[0], $A[0], $e2, (string) $w1);
t_ok('linking the same account to a 2nd mesero is refused (names the holder)', $j['type'] === 'error' && strpos($j['message'], 'ZZTEST Ana') !== FALSE, $j['message']);
t_eq('...Beto untouched', NULL, $link_of($e2));
t_ok('...and the refused edit did not rename Beto (rolled back)', $CI->db->get_where('employees', array('id_employee' => $e2))->row()->name === 'ZZTEST Beto');
$j = edit($S[0], $A[0], $e1, (string) $w1, 'ZZTEST Ana');
t_eq('re-saving Ana with her own account is fine', 'success', $j['type']);
$n0 = fx_count('employees');
$tk = form_tk($S[0], '/employees/register', $A[0]);
$j = aj(http_ajax($S[0], 'POST', '/employees/register', array('tk' => $tk, 'name' => 'ZZTEST dup', 'phone' => '', 'id_admin' => (string) $w1), $A[0]));
t_ok('register with an account already taken is refused', $j['type'] === 'error', $j['message']);
t_eq('...and creates NO mesero (insert rolled back)', $n0, fx_count('employees'));
$tk = form_tk($S[0], '/employees/register', $A[0]);
$j = aj(http_ajax($S[0], 'POST', '/employees/register', array('tk' => $tk, 'name' => 'ZZTEST nuevo', 'phone' => '', 'id_admin' => (string) $w2), $A[0]));
t_eq('register with a free account links it', 'success', $j['type']);
$new = (int) $CI->db->get_where('employees', array('name' => 'ZZTEST nuevo'))->row()->id_employee;
t_eq('...stored on the new mesero', $w2, $link_of($new));
foreach( array('abc', '1 OR 1=1', '-1', '1.5', '999999', (string) $off) as $bad ){
	$j = edit($S[0], $A[0], $e3, $bad);
	t_ok('bad account "'.$bad.'" refused', $j['type'] === 'error', $j['type'].' '.$j['message']);
}
$tk = form_tk($S[0], '/employees/edit/'.$e3, $A[0]);
$j = aj(http_ajax($S[0], 'POST', '/employees/edit/'.$e3, 'tk='.$tk.'&name=ZZTEST+Carla&phone=&id_admin[]='.$w3, $A[0]));
t_ok('array account refused', $j['type'] === 'error');
t_eq('...Carla still unlinked after all bad attempts', NULL, $link_of($e3));
$j = edit($S[0], $A[0], $e1, '__absent__', 'ZZTEST Ana');
t_ok('a post without the field leaves the link alone', $j['type'] === 'success' && $link_of($e1) === $w1);
$j = aj(http_ajax($S[0], 'POST', '/employees/edit/'.$e3, array('tk' => 'nope', 'name' => 'ZZTEST Carla', 'id_admin' => (string) $w3), $A[0]));
t_ok('wrong token refused', $j['type'] === 'error' && $link_of($e3) === NULL);
$r = http_ajax($S[0], 'POST', '/employees/edit/'.$e3, array('tk' => 'x', 'name' => 'ZZTEST Carla', 'id_admin' => (string) $w1), $W1);
t_ok('waiter cannot link (employees is admin-only)', strpos($r[1], 'No se encontro') !== FALSE && $link_of($e3) === NULL);

// four admins, four meseros, ONE account, same instant: exactly one link
$bad = 0;
for( $round = 0; $round < 6; $round++ ){
	$CI->db->query('UPDATE employees SET id_admin = NULL WHERE id_admin = ?', array($w3));
	$targets = array($e2, $e3, $e4, $e5);
	$mh = curl_multi_init(); $hs = array();
	foreach( $targets as $i => $e ){
		$tk = form_tk($S[$i], '/employees/edit/'.$e, $A[$i]);
		$c = array(); foreach( $A[$i] as $k => $v ){ $c[] = $k.'='.$v; }
		$h = curl_init($S[$i].'/employees/edit/'.$e);
		curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_TIMEOUT => 60, CURLOPT_POST => TRUE,
			CURLOPT_POSTFIELDS => http_build_query(array('tk' => $tk, 'name' => 'ZZTEST p'.$e, 'phone' => '', 'id_admin' => (string) $w3)),
			CURLOPT_HTTPHEADER => array('X-Requested-With: XMLHttpRequest', 'Cookie: '.implode('; ', $c))));
		curl_multi_add_handle($mh, $h); $hs[] = $h;
	}
	do { curl_multi_exec($mh, $run); curl_multi_select($mh, 0.05); } while( $run );
	$ok = 0; foreach( $hs as $h ){ $j = json_decode(curl_multi_getcontent($h), TRUE); if( $j && $j['type'] === 'success' ){ $ok++; } curl_multi_remove_handle($mh, $h); }
	$held = (int) $CI->db->query('SELECT COUNT(*) n FROM employees WHERE id_admin = ?', array($w3))->row()->n;
	if( $ok !== 1 || $held !== 1 ){ $bad++; echo "      round $round: $ok successes, $held meseros hold the account\n"; }
}
t_eq('parallel: 6 rounds x 4 admins linking one account -> always exactly one winner', 0, $bad);

// unlink, deactivate frees the account
$holder = (int) $CI->db->query('SELECT id_employee FROM employees WHERE id_admin = ?', array($w3))->row()->id_employee;
$j = edit($S[0], $A[0], $holder, '');
t_ok('"(ninguno)" unlinks', $j['type'] === 'success' && $link_of($holder) === NULL);
$j = edit($S[0], $A[0], $e5, (string) $w3);
$tk = form_tk($S[0], '/employees', $A[0]);
http_req($S[0], 'GET', '/employees/delete/'.$e5.'?tk='.$tk, NULL, $A[0]);
t_ok('deactivating a mesero frees its account', (int) $CI->db->get_where('employees', array('id_employee' => $e5))->row()->active === 0 && $link_of($e5) === NULL);
$j = edit($S[0], $A[0], $e4, (string) $w3);
t_eq('...which can then be linked to another mesero', 'success', $j['type']);
$r = http_req($S[0], 'GET', '/employees', NULL, $A[0]);
t_ok('list shows the linked username', strpos($r[1], htmlspecialchars($uname($w1))) !== FALSE);
t_ok('list escapes a hostile mesero name', strpos($r[1], '<script>alert(1)</script>') === FALSE);

// ================= /my_tips =================
$num = function($html, $id){ return preg_match('/id="'.$id.'">([^<]*)</', $html, $m) ? (float) str_replace(array('C$&nbsp;', ','), '', $m[1]) : NULL; };
$r = http_req($S[0], 'GET', '/my_tips?from=2026-03-10&to=2026-03-12', NULL, $W1);
t_eq('waiter sees own tips in range (12.34 + 0.01 + 7.50; edges in, day before/after and other waiter out)', 19.85, $num($r[1], 'mt-total-tip'));
t_eq('...3 cuentas', 3.0, $num($r[1], 'mt-total-sales'));
t_ok('...mesero name shown', strpos($r[1], 'ZZTEST Ana') !== FALSE);
t_ok('...per-day table (3 days)', substr_count(substr($r[1], strpos($r[1], 'id="mt-days"')), '<tr>') >= 4);
t_ok('...table label escaped', strpos($r[1], '<b>ZZTEST-9</b>') === FALSE && strpos($r[1], '&lt;b&gt;ZZTEST-9') !== FALSE);
$r = http_req($S[0], 'GET', '/my_tips?from=2026-03-10&to=2026-03-12&id_employee='.$e2.'&employee='.$e2.'&id_admin='.$w2, NULL, $W1);
t_eq('URL params cannot switch to another waiter', 19.85, $num($r[1], 'mt-total-tip'));
$r = http_req($S[0], 'GET', '/my_tips?from=2026-03-12&to=2026-03-10', NULL, $W1);
t_eq('reversed range swapped', 19.85, $num($r[1], 'mt-total-tip'));
$r = http_req($S[0], 'GET', '/my_tips', NULL, $W1);
t_eq('default = today (3.21 + 1.00 at 00:00:00, other waiter out)', 4.21, $num($r[1], 'mt-total-tip'));
$r = http_req($S[0], 'GET', '/my_tips?from=2026-02-30&to=nope', NULL, $W1);
t_eq('invalid dates fall back to today', 4.21, $num($r[1], 'mt-total-tip'));
$r = http_req($S[0], 'GET', '/my_tips?from='.rawurlencode("2026-03-10' OR '1'='1").'&to=2026-03-12', NULL, $W1);
t_ok('SQL in a date is not used', $r[0] === 200 && $num($r[1], 'mt-total-tip') !== 1000.0 + 19.85);
$r = http_req($S[0], 'GET', '/my_tips?from=2000-01-01&to=2099-12-31', NULL, $W1);
t_ok('huge range clamped to a year with a notice', strpos($r[1], 'como máximo un año') !== FALSE && $r[0] === 200);
$r = http_req($S[0], 'GET', '/my_tips?from=2026-04-01&to=2026-04-30', NULL, $W1);
t_ok('empty period message', strpos($r[1], 'No hay cuentas cobradas') !== FALSE && $num($r[1], 'mt-total-tip') === 0.0);
$r = http_req($S[0], 'GET', '/my_tips?from=2026-03-10&to=2026-03-12', NULL, $WU);
t_ok('unlinked waiter: explanation, no amounts', strpos($r[1], 'id="mt-unlinked"') !== FALSE && strpos($r[1], 'mt-total-tip') === FALSE);
$r = http_req($S[0], 'GET', '/my_tips', NULL, $A[0]);
t_ok('admin without a link gets the same explanation', $r[0] === 200 && strpos($r[1], 'id="mt-unlinked"') !== FALSE);
$none = array();
$r = http_req($S[0], 'GET', '/my_tips', NULL, $none);
t_ok('no login: redirected', $r[0] >= 300 && $r[0] < 400);
$r = http_ajax($S[0], 'GET', '/my_tips', NULL, $none);
t_eq('no login, background request: 401', 401, $r[0]);
$CI->db->where('id_admin', $w1)->update('admins', array('active' => 0));
$r = http_req($S[0], 'GET', '/my_tips', NULL, $W1);
t_ok('deactivated account is logged out, sees nothing', strpos($r[1], 'mt-total-tip') === FALSE);
$CI->db->where('id_admin', $w1)->update('admins', array('active' => 1));
$W1 = http_login($S[0], $uname($w1), $PASS);

// ================= dashboard tile + menu =================
$r = http_req($S[0], 'GET', '/panel', NULL, $W1);
t_ok('linked waiter dashboard: "Mis propinas hoy" tile with today\'s total', strpos($r[1], 'id="panel-my-tips"') !== FALSE && strpos($r[1], 'C$&nbsp;4.21') !== FALSE);
t_ok('waiter menu has "Mis propinas"', substr_count($r[1], base_url_path('my_tips')) >= 2);
$r = http_req($S[0], 'GET', '/panel', NULL, $WU);
t_ok('unlinked waiter dashboard: no tile', strpos($r[1], 'id="panel-my-tips"') === FALSE && $r[0] === 200);
$r = http_req($S[0], 'GET', '/panel', NULL, $A[0]);
t_ok('admin dashboard still renders, no tile, no menu entry', $r[0] === 200 && strpos($r[1], 'id="panel-my-tips"') === FALSE && strpos($r[1], 'Mis propinas</a>') === FALSE);

function base_url_path($p){ return '/'.$p.'"'; }

http_stop();
$CI->db->query('UPDATE employees SET id_admin = NULL');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%" OR name LIKE "<%"');
fx_reset();
t_done();
