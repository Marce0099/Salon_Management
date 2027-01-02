<?php
/**
 * S3 pilot hardening over REAL HTTP (php -S servers on the scratch DB, see tools/lib/http.php): flaky Wi-Fi and floor concurrency.
 * Double sends, stale / reused tokens, expired session mid-order, two waiters on one table, parallel requests from several "phones".
 *
 *   C:\xampp\php\php.exe tools\test_http_flow.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

$PASS = 'zz-pass-'.mt_rand(1000, 9999);   // test-only value, exists only in the scratch DB
fx_reset();
$CI->db->query('TRUNCATE TABLE ci_sessions');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM cash');
$w1 = fx_admin('trabajador'); $w2 = fx_admin('trabajador');
foreach( array($w1, $w2) as $id ){ $CI->db->where('id_admin', $id)->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT))); }
$u1 = $CI->db->get_where('admins', array('id_admin' => $w1))->row()->username;
$u2 = $CI->db->get_where('admins', array('id_admin' => $w2))->row()->username;
$CI->db->insert('employees', array('name' => 'ZZTEST mesero', 'active' => 1)); $emp = (int) $CI->db->insert_id();
$CI->db->insert('cash', array('open_date_time' => gmdate('Y-m-d H:i:s', time() - 3600), 'open_quantity' => '0', 'open_quantity_dollar' => '0', 'open_id_admin' => $w1));

$S = http_start(4);
$A = http_login($S[0], $u1, $PASS);   // phone 1
$B = http_login($S[1], $u2, $PASS);   // phone 2
t_ok('both waiters logged in', isset($A['ckcoco2']) && isset($B['ckcoco2']));

function ajson($r){ $j = json_decode($r[1], TRUE); return is_array($j) ? $j : array('type' => 'NOT-JSON:'.$r[0]); }
function page_tk($S, $path, &$jar){ $r = http_req($S, 'GET', $path, NULL, $jar); return http_tk($r[1]); }

// ================= a PHP notice must never corrupt a background (JSON) answer =================
$r = http_ajax($S[0], 'POST', '/products/searchProducts', 'barcode[]=1&name[]=x&type=all', $A);
t_ok('AJAX answer stays valid JSON even when the input makes PHP warn (display_errors is off for background requests)', is_array(json_decode($r[1], TRUE)), substr(trim(strip_tags($r[1])), 0, 100));

// ================= tab opening =================
$t1 = fx_table('ZZTEST-A'); $t2 = fx_table('ZZTEST-B');
$tkA = page_tk($S[0], '/floor', $A);
t_ok('floor page carries a form token', (bool) $tkA);
$r = ajson(http_ajax($S[0], 'POST', '/floor/open_tab', array('tk' => 'wrong', 'id_table' => $t1, 'guests' => 2, 'id_employee' => $emp), $A));
t_eq('open_tab with a wrong token is refused', 'error', $r['type']);
t_eq('...and opened nothing', 0, fx_count('tabs'));
$r = ajson(http_ajax($S[0], 'POST', '/floor/open_tab', array('tk' => $tkA, 'id_table' => $t1, 'guests' => 0, 'id_employee' => $emp), $A));
t_eq('0 guests refused', 'error', $r['type']);
$r = ajson(http_ajax($S[0], 'POST', '/floor/open_tab', array('tk' => $tkA, 'id_table' => $t1, 'guests' => '2; DROP TABLE tabs', 'id_employee' => $emp), $A));
t_ok('non-numeric guests is cast, never reaches SQL', fx_count('tabs') <= 1 && $CI->db->table_exists('tabs'));
$CI->db->query('DELETE FROM bills'); $CI->db->query('DELETE FROM tabs');

// two phones, same table, same instant: exactly one tab (12 rounds: a race is probabilistic, so one round proves little)
$bad = array();
for( $round = 0; $round < 12; $round++ ){
	$t2 = fx_table('ZZTEST-B'.$round);
	$tkA = page_tk($S[0], '/floor', $A); $tkB = page_tk($S[1], '/floor', $B);
	$post = function($tk) use ($t2, $emp){ return array('tk' => $tk, 'id_table' => $t2, 'guests' => 3, 'id_employee' => $emp); };
	$res = http_parallel(array(
		array($S[0], 'POST', '/floor/open_tab', $post($tkA), $A), array($S[1], 'POST', '/floor/open_tab', $post($tkB), $B),
		array($S[2], 'POST', '/floor/open_tab', $post($tkB), $B), array($S[3], 'POST', '/floor/open_tab', $post($tkA), $A),
	));
	$ok = 0; foreach( $res as $r ){ $j = json_decode($r[1], TRUE); if( $j && $j['type'] === 'success' ){ $ok++; } }
	$rows = fx_count('tabs', array('id_table' => $t2, 'status' => 'open'));
	if( $ok !== 1 || $rows !== 1 ){ $bad[] = "round $round: $ok successes, $rows open tab rows"; }
	if( $round < 11 ){ $CI->db->query('DELETE FROM bills WHERE id_tab IN (SELECT id_tab FROM tabs WHERE id_table = '.(int) $t2.')'); $CI->db->query('DELETE FROM tabs WHERE id_table = '.(int) $t2); }
}
t_ok('12 rounds of 4 simultaneous open_tab on one table (2 phones): exactly one wins each time', !$bad, implode(' | ', array_slice($bad, 0, 3)));
t_eq('...exactly one bill on the last table', 1, fx_count('bills'));
$tab = (int) $CI->db->get('tabs')->row()->id_tab;

// ================= kitchen send =================
$beer = fx_product('ZZTEST beer', 50, 4);
$page = http_req($S[0], 'GET', '/kitchen/tab/'.$tab, NULL, $A);
$tk = http_tk($page[1]);
t_ok('order screen renders for the waiter', $page[0] === 200 && $tk);
$items = json_encode(array(array('id_product' => $beer, 'quantity' => 1, 'notes' => '', 'course' => 1, 'modifiers' => array())));
$RID = 'ridtest'.mt_rand(100000, 999999);
$send = function($S, &$jar, $tk, $items, $rid = NULL) use ($tab, $RID){
	$post = array('tk' => $tk, 'id_tab' => $tab, 'id_bill' => 0, 'items' => $items);
	if( $rid !== FALSE ){ $post['rid'] = $rid === NULL ? $RID : $rid; }
	return ajson(http_ajax($S, 'POST', '/kitchen/send', $post, $jar));
};

$r = $send($S[0], $A, 'stale-token', $items);
t_eq('send with a wrong token is refused', 'error', $r['type']);
t_eq('stock untouched by the refused send', 4, fx_stock($beer));
$r = $send($S[0], $A, '', $items);
t_eq('send with an empty token is refused', 'error', $r['type']);
$r = $send($S[0], $A, $tk, '{not json');
t_eq('malformed items JSON is refused', 'error', $r['type']);
$r = $send($S[0], $A, $tk, json_encode(array(array('id_product' => $beer, 'quantity' => -1))));
t_eq('negative quantity is refused', 'error', $r['type']);
$r = $send($S[0], $A, $tk, json_encode(array(array('id_product' => $beer, 'quantity' => 100))));
t_eq('quantity 100 is refused', 'error', $r['type']);
$r = $send($S[0], $A, $tk, json_encode(array(array('id_product' => '1 OR 1=1', 'quantity' => 1))));
t_eq('SQL-ish product id is refused', 'error', $r['type']);
$r = $send($S[0], $A, $tk, $items, "bad rid; DROP TABLE x");
t_ok('a hostile request id is ignored (treated as no key), never reaches SQL', $CI->db->table_exists('orders_kitchen'));
$CI->db->query('DELETE FROM order_items'); $CI->db->query('DELETE FROM orders_kitchen'); $CI->db->where('id_product', $beer)->update('products', array('stock' => 4));

// another phone's token does not work for this session (tokens live in the session)
$r = $send($S[1], $B, $tk, $items);
t_eq("phone 2 cannot reuse phone 1's token", 'error', $r['type']);
t_eq('...and took no stock', 4, fx_stock($beer));

// ---- idempotent send (migration 035) ----
$r = $send($S[0], $A, $tk, $items);
t_eq('a good send succeeds', 'success', $r['type']);
t_eq('stock 4 -> 3', 3, fx_stock($beer));
$first = (int) $r['id_order'];

$r = $send($S[0], $A, $tk, $items);
t_eq('lost-response retry (same screen id + payload): answers success', 'success', $r['type']);
t_ok('...flagged as duplicate and pointing at the SAME order', !empty($r['duplicate']) && (int) $r['id_order'] === $first, json_encode($r));
t_eq('...no second order batch', 1, fx_count('orders_kitchen'));
t_eq('...no second line', 1, fx_count('order_items'));
t_eq('...stock still 3', 3, fx_stock($beer));

// same screen, DIFFERENT payload = a legitimate new order
$items2 = json_encode(array(array('id_product' => $beer, 'quantity' => 2, 'notes' => '', 'course' => 1, 'modifiers' => array())));
$r = $send($S[0], $A, $tk, $items2);
t_eq('same screen id but a different cart is a NEW order', 'success', $r['type']);
t_ok('...with its own id', empty($r['duplicate']) && (int) $r['id_order'] !== $first);
t_eq('...stock 3 -> 1', 1, fx_stock($beer));

// the retry of the order that took the last stock still answers "already sent", not "out of stock"
$r = $send($S[0], $A, $tk, $items2);
t_ok('retry after its own first attempt emptied the stock says "already sent", not out of stock', $r['type'] === 'success' && !empty($r['duplicate']), json_encode($r));

// without an id (old cached page) the old behaviour stays: no dedupe, no crash
$r = $send($S[0], $A, $tk, $items, FALSE);
t_eq('request without an id still works (no dedupe)', 'success', $r['type']);
$CI->db->query('DELETE FROM order_items'); $CI->db->query('DELETE FROM orders_kitchen'); $CI->db->where('id_product', $beer)->update('products', array('stock' => 4));

// parallel identical retries from 4 connections: exactly one order
$tkP = $tk; $rid = 'parallel'.mt_rand(100000, 999999);
$post = array('tk' => $tk, 'rid' => $rid, 'id_tab' => $tab, 'id_bill' => 0, 'items' => $items);
$res = http_parallel(array(array($S[0], 'POST', '/kitchen/send', $post, $A), array($S[1], 'POST', '/kitchen/send', $post, $A),
	array($S[2], 'POST', '/kitchen/send', $post, $A), array($S[3], 'POST', '/kitchen/send', $post, $A)));
$ok = 0; $dup = 0;
foreach( $res as $x ){ $j = json_decode($x[1], TRUE); if( $j && $j['type'] === 'success' ){ $ok++; if( !empty($j['duplicate']) ){ $dup++; } } }
t_eq('4 simultaneous identical sends: all answer success', 4, $ok);
t_eq('...exactly ONE order batch', 1, fx_count('orders_kitchen'));
t_eq('...exactly one line, stock 4 -> 3', 3, fx_stock($beer));
t_eq('...three of them were recognised as duplicates', 3, $dup);

fx_reset();
t_done();

/** Fires several requests at once: each element = array(base, method, path, post, jar). Returns array(array(status, body)). */
function http_parallel($reqs){

	$mh = curl_multi_init(); $hs = array();
	foreach( $reqs as $i => $q ){
		$h = curl_init($q[0].$q[2]);
		$hdr = array('X-Requested-With: XMLHttpRequest');
		$jar = $q[4]; $c = array(); foreach( $jar as $k => $v ){ $c[] = $k.'='.$v; } $hdr[] = 'Cookie: '.implode('; ', $c);
		curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $hdr, CURLOPT_POST => TRUE, CURLOPT_POSTFIELDS => http_build_query($q[3])));
		curl_multi_add_handle($mh, $h); $hs[$i] = $h;
	}
	do{ $st = curl_multi_exec($mh, $running); if( $running ){ curl_multi_select($mh, 0.05); } }while( $running && $st === CURLM_OK );
	$out = array();
	foreach( $hs as $i => $h ){ $out[$i] = array((int) curl_getinfo($h, CURLINFO_HTTP_CODE), curl_multi_getcontent($h)); curl_multi_remove_handle($mh, $h); curl_close($h); }
	curl_multi_close($mh);
	return $out;
}
