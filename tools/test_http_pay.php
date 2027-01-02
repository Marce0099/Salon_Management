<?php
/**
 * S3 pilot hardening, checkout over REAL HTTP on the scratch DB: double tap on "Cobrar", replay after payment (back button),
 * 4 parallel payments of one bill, paying while another phone edits the bill, token and amount abuse.
 *
 *   C:\xampp\php\php.exe tools\test_http_pay.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

$PASS = 'zz-pass-'.mt_rand(1000, 9999);   // test-only value, exists only in the scratch DB
fx_reset();
$CI->db->query('TRUNCATE TABLE ci_sessions');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM clients WHERE name_client LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM cash');
$cashier = fx_admin('administrador'); $waiter = fx_admin('trabajador');
$CI->db->where_in('id_admin', array($cashier, $waiter))->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$ucash = $CI->db->get_where('admins', array('id_admin' => $cashier))->row()->username;
$uw = $CI->db->get_where('admins', array('id_admin' => $waiter))->row()->username;
$CI->db->insert('employees', array('name' => 'ZZTEST mesero', 'active' => 1)); $emp = (int) $CI->db->insert_id();
$CI->db->insert('clients', array('id_card_client' => 'ZZTEST'.mt_rand(1000, 9999), 'name_client' => 'ZZTEST', 'surname_client' => 'cliente', 'registered_client' => date('Y-m-d'), 'active' => 1)); $client = (int) $CI->db->insert_id();
$CI->db->insert('cash', array('open_date_time' => gmdate('Y-m-d H:i:s', time() - 3600), 'open_quantity' => '0', 'open_quantity_dollar' => '0', 'open_id_admin' => $cashier));
fx_setting('tip_enabled', '1'); fx_setting('tip_rate', '10'); fx_setting('tax_rate_iva', '15');

$S = http_start(4);
$C = http_login($S[0], $ucash, $PASS);
$W = http_login($S[1], $uw, $PASS);
t_ok('cashier and waiter logged in', isset($C['ckcoco2']) && isset($W['ckcoco2']));

function ajson($r){ $j = json_decode($r[1], TRUE); return is_array($j) ? $j : array('type' => 'NOT-JSON:'.$r[0].':'.substr(strip_tags($r[1]), 0, 80)); }
function http_parallel($reqs){
	$mh = curl_multi_init(); $hs = array();
	foreach( $reqs as $i => $q ){
		$h = curl_init($q[0].$q[2]);
		$c = array(); foreach( $q[4] as $k => $v ){ $c[] = $k.'='.$v; }
		curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_TIMEOUT => 90, CURLOPT_HTTPHEADER => array('X-Requested-With: XMLHttpRequest', 'Cookie: '.implode('; ', $c)), CURLOPT_POST => TRUE, CURLOPT_POSTFIELDS => $q[3]));
		curl_multi_add_handle($mh, $h); $hs[$i] = $h;
	}
	do{ $st = curl_multi_exec($mh, $running); if( $running ){ curl_multi_select($mh, 0.05); } }while( $running && $st === CURLM_OK );
	$out = array();
	foreach( $hs as $i => $h ){ $out[$i] = array((int) curl_getinfo($h, CURLINFO_HTTP_CODE), curl_multi_getcontent($h)); curl_multi_remove_handle($mh, $h); curl_close($h); }
	curl_multi_close($mh);
	return $out;
}

/** A tab with one bill of $qty x C$100 (+10% tip +15% IVA = 125 per unit) */
function new_bill($qty = 2){
	list($tab, $bill) = fx_tab('ZZTEST-'.mt_rand(100000, 999999));
	global $emp, $CI;
	$CI->db->where('id_tab', $tab)->update('tabs', array('id_employee' => $emp));
	$p = fx_product('ZZTEST dish', 100, 50);
	fx_item($tab, $bill, $p, $qty, 100);
	return array($tab, $bill, $p);
}
function pay_post($tk, $bill, $amount, $extra = array()){
	global $client, $emp;
	return http_build_query(array_merge(array('tk' => $tk, 'id_bill' => $bill, 'id_client' => $client, 'id_employee' => $emp, 'date_time' => date('d/m/Y'),
		'payment_method' => array('cash'), 'cordobas_input' => array($amount), 'dolar_input' => array(''), 'account_number' => array(''),
		'cupon_code' => array(''), 'cupon_amount' => array(''), 'cupon_discount_rate' => array('')), $extra));
}
function form_tk($S, $bill, &$jar){ $r = http_req($S, 'GET', '/sales/register?bill='.$bill, NULL, $jar); return array(http_tk($r[1]), $r[0]); }
$made = array();
/** One payment attempt with a FRESH token (a refused POST that falls through to the form re-renders it and rotates the token). */
function try_pay($S, &$jar, $bill, $amount, $extra = array(), $tk = NULL){
	if( $tk === NULL ){ list($tk) = form_tk($S, $bill, $jar); }
	return ajson(http_ajax($S, 'POST', '/sales/register', pay_post($tk, $bill, $amount, $extra), $jar));
}

// ---------- checkout permissions ----------
list($tab, $bill, $p) = new_bill(2);
$r = http_req($S[1], 'GET', '/sales/register?bill='.$bill, NULL, $W);
t_ok('a waiter cannot open the checkout form', strpos($r[1], 'No se encontro resultado') !== FALSE);
list($tk, $st) = form_tk($S[0], $bill, $C);
t_ok('the cashier gets the checkout form with a token', $st === 200 && $tk);

// ---------- abuse ----------
$r = try_pay($S[0], $C, $bill, 250, array(), 'wrong');
t_eq('wrong token is refused', 'error', $r['type']);
$r = try_pay($S[0], $C, $bill, 100);
t_eq('underpayment (C$100 for a C$250 bill) is refused', 'error', $r['type']);
$r = try_pay($S[0], $C, $bill, '-250');
t_eq('negative tender is refused', 'error', $r['type']);
$r = try_pay($S[0], $C, $bill, 250, array('tip_amount' => '999999'));
t_eq('a tip larger than the subtotal is refused', 'error', $r['type']);
$r = try_pay($S[0], $C, $bill, 250, array('payment_method' => array('bitcoin')));
t_eq('unknown payment method is refused', 'error', $r['type']);
$r = try_pay($S[0], $C, 999999, 250);
t_eq('a bill that does not exist is refused', 'error', $r['type']);
list($tkgood) = form_tk($S[0], $bill, $C);
$r = try_pay($S[0], $C, $bill, 250, array('id_products' => array(999), 'prices' => array('0.01'), 'quantities' => array(1)), $tkgood);
t_ok('prices/lines posted by the browser are ignored in bill mode (the bill decides)', $r['type'] === 'success', json_encode($r));
$sale = $CI->db->get('sales')->row();
if( $sale && $sale->file ){ $made[] = $sale->file; }
t_eq('...exactly one sale', 1, fx_count('sales'));
$sp = $CI->db->get('sale_products')->result();
t_ok('...with the BILL line (2 x 100), not the tampered one', count($sp) === 1 && (int) $sp[0]->quantity === 2 && (float) $sp[0]->price === 100.0, json_encode($sp));
t_eq('...tip 20.00 (10% of 200)', '20.00', $sale->tip);
t_eq('...IVA 30.00 (15% of 200)', '30.00', $sale->iva);
t_eq('bill is paid', 'paid', $CI->db->get_where('bills', array('id_bill' => $bill))->row()->status);
t_eq('stock was NOT deducted again at checkout (taken when sent)', 50, fx_stock($p));
t_eq('the tab closed (nothing left)', 'paid', $CI->db->get_where('tabs', array('id_tab' => $tab))->row()->status);

// ---------- replay / back button ----------
$r = try_pay($S[0], $C, $bill, 250, array(), $tkgood);
t_eq('replaying the same payment (old token) is refused', 'error', $r['type']);
t_ok('...with JSON that tells the screen to reload (not a generic error)', !empty($r['reload']) && strpos($r['message'], 'vigente') !== FALSE, json_encode($r));
$r = try_pay($S[0], $C, $bill, 250);
t_eq('...and so is a fresh token on an already paid bill', 'error', $r['type']);
t_eq('still exactly one sale', 1, fx_count('sales'));
$r = http_ajax($S[1], 'POST', '/bills/move_item', array('tk' => 'x', 'id_order_item' => 1, 'id_bill' => $bill, 'quantity' => 1), $W);
t_ok('editing a paid bill is refused', strpos($r[1], '"type":"success"') === FALSE);

// ---------- double tap = same session (the session row lock serialises it) ----------
$CI->db->query('DELETE FROM sale_payments'); $CI->db->query('DELETE FROM sale_products'); $CI->db->query('DELETE FROM sales');
list($tab, $bill, $p) = new_bill(2);
list($tkp) = form_tk($S[0], $bill, $C);
$post = pay_post($tkp, $bill, 250);
$res = http_parallel(array(array($S[0], 'POST', '/sales/register', $post, $C), array($S[1], 'POST', '/sales/register', $post, $C),
	array($S[2], 'POST', '/sales/register', $post, $C), array($S[3], 'POST', '/sales/register', $post, $C)));
$ok = 0; foreach( $res as $x ){ $j = json_decode($x[1], TRUE); if( $j && $j['type'] === 'success' ){ $ok++; } }
t_eq('4 simultaneous identical payments from ONE phone: exactly one succeeds', 1, $ok);
t_eq('...exactly one sale row', 1, fx_count('sales'));

// ---------- 4 DIFFERENT cashier sessions pay the same bill at the same instant (no shared session lock: the bill row lock decides; 8 rounds) ----------
$bad = array();
for( $round = 0; $round < 8; $round++ ){
	$CI->db->query('DELETE FROM sale_payments'); $CI->db->query('DELETE FROM sale_products'); $CI->db->query('DELETE FROM sales');
	list($tab, $bill, $p) = new_bill(2);
	$reqs = array();
	foreach( $S as $i => $srv ){
		$jar = http_login($srv, $ucash, $PASS);
		list($tki) = form_tk($srv, $bill, $jar);
		$reqs[] = array($srv, 'POST', '/sales/register', pay_post($tki, $bill, 250), $jar);
	}
	$res = http_parallel($reqs);
	$ok = 0; foreach( $res as $x ){ $j = json_decode($x[1], TRUE); if( $j && $j['type'] === 'success' ){ $ok++; } }
	$n = fx_count('sales'); $np = fx_count('sale_payments');
	if( $ok !== 1 || $n !== 1 || $np !== 1 ){ $bad[] = "round $round: $ok successes, $n sales, $np payment rows"; }
	$sale = $CI->db->get('sales')->row(); if( $sale && $sale->file ){ $made[] = $sale->file; }
}
t_ok('8 rounds of 4 cashiers (4 sessions) paying one bill at once: exactly one sale and one payment each time', !$bad, implode(' | ', array_slice($bad, 0, 3)));
t_eq('...the last bill is paid once', 'paid', $CI->db->get_where('bills', array('id_bill' => $bill))->row()->status);

// ---------- lock order (deterministic): checkout must queue behind whoever holds the TAB row ----------
// Every writer of a tab's bills takes the tab row first, then the bills (Bills_mdl::lockTab). If checkout skipped the tab row it could grab a
// bill while a merge holds another and deadlock. Here a second connection holds the tab row; the payment must NOT complete until it lets go.
$CI->db->query('DELETE FROM sale_payments'); $CI->db->query('DELETE FROM sale_products'); $CI->db->query('DELETE FROM sales');
list($tab, $bill, $p) = new_bill(2);
$jl = http_login($S[0], $ucash, $PASS); list($tkl) = form_tk($S[0], $bill, $jl);
$CI->db->trans_begin();
$CI->db->query('SELECT id_tab FROM tabs WHERE id_tab = ? FOR UPDATE', array($tab));
$mh = curl_multi_init(); $h = curl_init($S[0].'/sales/register'); $c = array(); foreach( $jl as $k => $v ){ $c[] = $k.'='.$v; }
curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => array('X-Requested-With: XMLHttpRequest', 'Cookie: '.implode('; ', $c)), CURLOPT_POST => TRUE, CURLOPT_POSTFIELDS => pay_post($tkl, $bill, 250)));
curl_multi_add_handle($mh, $h);
$until = microtime(TRUE) + 2.5; $running = 1;
while( microtime(TRUE) < $until ){ curl_multi_exec($mh, $running); usleep(20000); }
$during = fx_count('sales');
t_eq('while another transaction holds the tab row, the payment waits (no sale yet)', 0, $during);
// ...and it waits BEFORE taking any bill row: a third connection can still lock the bill at once (otherwise a merge holding the tab and wanting this bill would deadlock)
$probe = $CI->load->database('', TRUE);
$probe->query('SET SESSION innodb_lock_wait_timeout = 1');
$probe->trans_begin(); $free = TRUE;
try{ $probe->query('SELECT id_bill FROM bills WHERE id_bill = ? FOR UPDATE', array($bill)); }catch( Exception $e ){ $free = FALSE; }
try{ $probe->trans_rollback(); }catch( Exception $e ){}
t_ok('...without holding the bill row while it waits (tab row is taken first)', $free);
$CI->db->trans_commit();
do{ $st = curl_multi_exec($mh, $running); if( $running ){ curl_multi_select($mh, 0.05); } }while( $running && $st === CURLM_OK );
$late = json_decode(curl_multi_getcontent($h), TRUE);
curl_multi_remove_handle($mh, $h); curl_close($h); curl_multi_close($mh);
t_ok('...and completes once the tab row is released', $late && $late['type'] === 'success' && fx_count('sales') === 1, json_encode($late));
$sale = $CI->db->get('sales')->row(); if( $sale && $sale->file ){ $made[] = $sale->file; }

// ---------- another phone edits the bill while the cashier pays (move / merge / split, 8 trials each) ----------
$bad = array(); $paidN = 0; $editedN = 0;
foreach( array('move', 'merge', 'split') as $kind ){
	for( $trial = 0; $trial < 8; $trial++ ){
		$CI->db->query('DELETE FROM sale_payments'); $CI->db->query('DELETE FROM sale_products'); $CI->db->query('DELETE FROM sales');
		list($tab, $bill, $p) = new_bill(2);
		$CI->db->insert('bills', array('id_tab' => $tab, 'label' => 'Cuenta 2')); $bill2 = (int) $CI->db->insert_id();
		$item = (int) $CI->db->get_where('order_items', array('id_bill' => $bill))->row()->id_order_item;
		$jc = http_login($S[0], $ucash, $PASS); list($tkq) = form_tk($S[0], $bill, $jc);
		$jw = http_login($S[1], $uw, $PASS); $pg = http_req($S[1], 'GET', '/bills/tab/'.$tab, NULL, $jw); $tkw = http_tk($pg[1]);
		if( $kind === 'move' ){ $wr = array($S[1], 'POST', '/bills/move_item', http_build_query(array('tk' => $tkw, 'id_order_item' => $item, 'id_target' => $bill2, 'quantity' => 1)), $jw); }
		elseif( $kind === 'merge' ){ $wr = array($S[1], 'POST', '/bills/merge', http_build_query(array('tk' => $tkw, 'id_from' => $bill, 'id_into' => $bill2)), $jw); }
		else{ $wr = array($S[1], 'POST', '/bills/split_equal', http_build_query(array('tk' => $tkw, 'id_bill' => $bill, 'parts' => 3)), $jw); }
		$res = http_parallel(array(array($S[0], 'POST', '/sales/register', pay_post($tkq, $bill, 250), $jc), $wr));
		$paid = json_decode($res[0][1], TRUE); $edit = json_decode($res[1][1], TRUE);
		$nSales = fx_count('sales');
		if( !$paid || !$edit ){ $bad[] = "$kind#$trial: unreadable answer ".trim(preg_replace('/\s+/', ' ', strip_tags($res[0][1]))).' | '.substr($res[1][1], 0, 40); continue; }
		$paidOk = $paid['type'] === 'success'; $editOk = $edit['type'] === 'success';
		if( $paidOk ){ $paidN++; } if( $editOk ){ $editedN++; }
		if( $nSales > 1 ){ $bad[] = "$kind#$trial: $nSales sales"; }
		if( $paidOk !== ($nSales === 1) ){ $bad[] = "$kind#$trial: answer '{$paid['type']}' but $nSales sale rows"; }
		if( $paidOk && $editOk && $kind !== 'move' ){ $bad[] = "$kind#$trial: BOTH the payment and the $kind succeeded"; }
		if( $paidOk ){
			// what was charged must equal what the paid bill holds (nothing slipped out after the money was taken)
			$sold = $CI->db->query('SELECT SUM(quantity * price) s FROM sale_products')->row()->s;
			$held = $CI->db->query('SELECT SUM(quantity * unit_price) s FROM order_items WHERE id_bill = ? AND status = "active"', array($bill))->row()->s;
			if( abs($sold - $held) > 0.001 ){ $bad[] = "$kind#$trial: charged $sold but the paid bill holds $held"; }
			$st = $CI->db->get_where('bills', array('id_bill' => $bill))->row()->status;
			if( $st !== 'paid' ){ $bad[] = "$kind#$trial: sale exists but bill is $st"; }
		}
		$sale = $CI->db->get('sales')->row(); if( $sale && $sale->file ){ $made[] = $sale->file; }
	}
}
t_ok('pay vs move/merge/split at the same instant (24 trials: '.$paidN.' paid, '.$editedN.' edits won): charged = held, never both', !$bad, implode(' | ', array_slice($bad, 0, 4)));

// ---------- big amounts: sale_payments was DECIMAL(7,2) and silently clamped anything above 99,999.99 (migration 041) ----------
$CI->db->query('DELETE FROM sale_payments'); $CI->db->query('DELETE FROM sale_products'); $CI->db->query('DELETE FROM sales');
list($tab, $bill, $p) = new_bill(1);
$CI->db->where('id_bill', $bill)->update('order_items', array('unit_price' => '150000.00'));
$CI->db->query('UPDATE cash SET open_quantity = "500000" WHERE close_date_time IS NULL');
$r = try_pay($S[0], $C, $bill, '200000', array('change_cordoba_given' => '12500', 'change_dollar_given' => '0'));
t_ok('a C$187,500 bill paid with C$200,000 cash is accepted', $r['type'] === 'success', json_encode($r));
$pay = $CI->db->get('sale_payments')->row();
t_ok('...the payment row keeps the real amount, not 99,999.99', $pay && (float) $pay->cordoba >= 187500 && (float) $pay->cordoba <= 200000 && (float) $pay->cordoba != 99999.99, json_encode($pay));
$sale = $CI->db->get('sales')->row(); if( $sale && $sale->file ){ $made[] = $sale->file; }
$ct = $CI->db->query('SELECT column_name, column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = "sale_payments" AND column_name IN ("cordoba","dolar","change_cordoba_given","change_dollar_given","change_rounding_cordoba")')->result();
$narrow = array(); foreach( $ct as $c2 ){ if( $c2->column_type !== 'decimal(12,2)' ){ $narrow[] = $c2->column_name.' '.$c2->column_type; } }
t_ok('all five sale_payments money columns are DECIMAL(12,2)', count($ct) === 5 && !$narrow, implode(', ', $narrow));

// ---------- empty / missing amount fields: a currency not used must be stored as a number (strict-mode servers refuse '') ----------
$CI->db->query('DELETE FROM sale_payments'); $CI->db->query('DELETE FROM sale_products'); $CI->db->query('DELETE FROM sales');
$CI->db->query('DELETE FROM bank_account WHERE token_account LIKE "ZZ%"');
$acc = array();
foreach( array('cordobas', 'dolares') as $type ){
	$token = 'ZZ'.mt_rand(100000, 999999);
	$CI->db->insert('bank_account', array('token_account' => $token, 'name_account' => 'ZZTEST '.$type, 'type' => $type, 'buy_rate' => 36, 'sell_rate' => 37, 'active' => 1));
	$acc[$type] = $token;
}
$sell = (float) $CI->db->get('dollar_exchange')->row()->sell_price;
$usd = ceil(125 / $sell * 100) / 100;
$cases = array( // label => (posted fields, expected payment rows)
	'cash, cordobas only'            => array(array('cordobas_input' => array('125'), 'dolar_input' => array('')), 1),
	'cash, dollars only'             => array(array('cordobas_input' => array(''), 'dolar_input' => array((string) $usd), 'change_cordoba_given' => (string) round($usd * $sell - 125, 2), 'change_dollar_given' => '0'), 1),
	'POS'                            => array(array('payment_method' => array('pos'), 'cordobas_input' => array('125'), 'dolar_input' => array('')), 1),
	'transfer to a cordoba account'  => array(array('payment_method' => array('transfer'), 'cordobas_input' => array('125'), 'dolar_input' => array(''), 'account_number' => array($acc['cordobas'])), 1),
	'transfer to a dollar account'   => array(array('payment_method' => array('transfer'), 'cordobas_input' => array('125'), 'dolar_input' => array(''), 'account_number' => array($acc['dolares'])), 1),
	'split cash + POS'               => array(array('payment_method' => array('cash', 'pos'), 'cordobas_input' => array('100', '25'), 'dolar_input' => array('', ''), 'account_number' => array('', '')), 2),
	'coupon'                         => array(array('payment_method' => array('cupon'), 'cordobas_input' => array(''), 'cupon_code' => array('ZZC'.mt_rand(1000, 9999)), 'cupon_amount' => array('125'), 'cupon_discount_rate' => array('')), 1),
	'dollar field not sent at all'   => array(array('dolar_input' => NULL), 1),
);
foreach( $cases as $label => $case ){
	list($tab, $bill, $p) = new_bill(1);
	$r = try_pay($S[0], $C, $bill, 125, $case[0]);
	$sale = $CI->db->get_where('sales', array('id_bill' => $bill))->row();
	$rows = $sale ? $CI->db->get_where('sale_payments', array('id_sale' => $sale->id_sale))->result() : array();
	t_ok($label.': accepted, '.$case[1].' payment row(s)', $r['type'] === 'success' && count($rows) === $case[1], json_encode($r).' rows '.count($rows));
	$log = $sale ? $CI->db->get_where('audit_log', array('action' => 'sale.checkout', 'id_sale' => $sale->id_sale))->row() : NULL;
	$after = $log ? json_decode($log->after_json, TRUE) : array();
	$text = array();
	foreach( isset($after['payments']) ? $after['payments'] : array() as $pm ){ foreach( array('cordoba', 'dolar') as $k ){ if( is_string($pm[$k]) ){ $text[] = $k.'="'.$pm[$k].'"'; } } }
	t_ok('...amounts reach the database as numbers, not typed text', !empty($after['payments']) && !$text, implode(' ', $text));
	if( $sale && $sale->file ){ $made[] = $sale->file; }
}
$CI->db->query('DELETE FROM sale_payments'); $CI->db->query('DELETE FROM bank_account WHERE token_account LIKE "ZZ%"');

// ---------- expired session mid-checkout ----------
list($tab, $bill, $p) = new_bill(1);
list($tkx) = form_tk($S[0], $bill, $C);
$CI->db->query('UPDATE ci_sessions SET timestamp = timestamp - 50000');
$r = http_ajax($S[0], 'POST', '/sales/register', pay_post($tkx, $bill, 125), $C);
t_eq('an idle session (>12 h) gets 401 JSON on a background request', 401, $r[0]);
t_ok('...with a Spanish message the screen can show', strpos($r[1], 'termin') !== FALSE);
t_eq('...and paid nothing', 0, fx_count('sales', array('id_bill' => $bill)));
$r = http_req($S[0], 'GET', '/panel', NULL, $C);
t_ok('...a page request is redirected to the login', in_array($r[0], array(301, 302, 303, 307)) && strpos((string) $r[2], 'login') !== FALSE, $r[0].' '.$r[2]);

// cleanup receipts written under uploads/receipts by the scratch sales
foreach( $made as $f ){ foreach( glob(FCPATH.'uploads/receipts/'.pathinfo($f, PATHINFO_FILENAME).'*') as $g ){ @unlink($g); } }
fx_reset();
$CI->db->query('DELETE FROM clients WHERE name_client LIKE "ZZTEST%"');
t_done();
