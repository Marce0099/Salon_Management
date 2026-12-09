<?php
/**
 * S4 per-product detail of equal-split shares in reports (migration 039 sale_split_lines), over REAL HTTP on the scratch DB:
 * split a bill, pay the shares out of order (one with a discount), check the snapshot rows, the reports page/CSV
 * figures against independent sums, replays, parallel payments, later voids, legacy shares without detail, the
 * migration's backfill SQL, and the apportioning maths on hostile amounts.
 *
 *   C:\xampp\php\php.exe tools\test_split_report.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

$PASS = 'zz-pass-'.mt_rand(1000, 9999);   // test-only value, exists only in the scratch DB
fx_reset();
$CI->db->query('SET time_zone = @@global.time_zone');
$CI->db->query('TRUNCATE TABLE ci_sessions');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM clients WHERE name_client LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM service_category WHERE name_category LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM cash');
$adm = fx_admin('administrador'); $adm2 = fx_admin('administrador'); $adm3 = fx_admin('administrador'); $wai = fx_admin('trabajador');
$CI->db->where_in('id_admin', array($adm, $adm2, $adm3, $wai))->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$uname = function($id) use ($CI){ return $CI->db->get_where('admins', array('id_admin' => $id))->row()->username; };
$CI->db->insert('employees', array('name' => 'ZZTEST mesero', 'active' => 1)); $emp = (int) $CI->db->insert_id();
$CI->db->insert('clients', array('id_card_client' => 'ZZTEST'.mt_rand(1000, 9999), 'name_client' => 'ZZTEST', 'surname_client' => 'cliente', 'registered_client' => date('Y-m-d'), 'active' => 1)); $client = (int) $CI->db->insert_id();
$CI->db->insert('cash', array('open_date_time' => date('Y-m-d H:i:s', time() - 3600), 'open_quantity' => '0', 'open_quantity_dollar' => '0', 'open_id_admin' => $adm));
fx_setting('tip_enabled', '1'); fx_setting('tip_rate', '10'); fx_setting('tax_rate_iva', '15');

$CI->db->insert('service_category', array('name_category' => 'ZZTEST Platos')); $catA = (int) $CI->db->insert_id();
$CI->db->insert('service_category', array('name_category' => 'ZZTEST Bebidas')); $catB = (int) $CI->db->insert_id();
$A = fx_product('ZZTEST Pizza', 100, 0, 1);  $CI->db->where('id_product', $A)->update('products', array('id_service_category' => $catA));
$B = fx_product('ZZTEST Jugo', 33.33, 50);   $CI->db->where('id_product', $B)->update('products', array('id_service_category' => $catB));
$C = fx_product('ZZTEST Pan', 0.01, 50);     $CI->db->where('id_product', $C)->update('products', array('id_service_category' => $catA));
$D = fx_product('ZZTEST Agua cortesía', 0, 50);
$ph = $CI->db->get_where('products', array('barcode' => 'SPLIT-CONSUMO'))->row(); $PH = (int) $ph->id_product;
$CI->load->model('bills_mdl'); $CI->load->model('reports_mdl');

$S = http_start(3);
$J = array(http_login($S[0], $uname($adm), $PASS), http_login($S[1], $uname($adm2), $PASS), http_login($S[2], $uname($adm3), $PASS));
$W = http_login($S[0], $uname($wai), $PASS);
t_ok('three admins and a waiter logged in', isset($J[0]['ckcoco2'], $J[1]['ckcoco2'], $J[2]['ckcoco2'], $W['ckcoco2']));

function ajson($r){ $j = json_decode($r[1], TRUE); return is_array($j) ? $j : array('type' => 'NOT-JSON:'.$r[0].':'.substr(strip_tags($r[1]), 0, 80)); }
/** Exact amount due for a bill with a line discount (same maths as Sales::register: tip and IVA follow the discounted subtotal). */
function due($bill, $disc = 0){
	global $CI;
	$t = $CI->bills_mdl->totals($CI->bills_mdl->get($bill));
	if( !$disc ){ return $t['total']; }
	$ds = round($t['subtotal'] * (1 - $disc / 100), 2); $k = $ds / $t['subtotal'];
	return round($ds + round($t['tip'] * $k, 2) + round($t['iva'] * $k, 2), 2);
}
function pay_post($tk, $bill, $extra = array()){
	global $client, $emp;
	$disc = isset($extra['discounts'][0]) ? (float) $extra['discounts'][0] : 0;
	return http_build_query(array_merge(array('tk' => $tk, 'id_bill' => $bill, 'id_client' => $client, 'id_employee' => $emp, 'date_time' => date('d/m/Y'),
		'payment_method' => array('cash'), 'cordobas_input' => array(due($bill, $disc)), 'dolar_input' => array(''), 'account_number' => array(''),
		'cupon_code' => array(''), 'cupon_amount' => array(''), 'cupon_discount_rate' => array('')), $extra));
}
function form_tk($S, $bill, &$jar){ $r = http_req($S, 'GET', '/sales/register?bill='.$bill, NULL, $jar); return http_tk($r[1]); }
function pay($S, &$jar, $bill, $extra = array()){ return ajson(http_ajax($S, 'POST', '/sales/register', pay_post(form_tk($S, $bill, $jar), $bill, $extra), $jar)); }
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
/** Tab with 3 Pizza @100, 2 Jugo @33.33, 1 Pan @0.01, 1 Agua @0 (subtotal 366.67), split in $parts through the real endpoint. */
function split_tab($parts){
	global $CI, $S, $W, $A, $B, $C, $D, $emp;
	list($tab, $bill) = fx_tab('ZZTEST-'.mt_rand(100000, 999999));
	$CI->db->where('id_tab', $tab)->update('tabs', array('id_employee' => $emp));
	fx_item($tab, $bill, $A, 2, 100, 'ZZTEST Pizza'); fx_item($tab, $bill, $A, 1, 100, 'ZZTEST Pizza');
	fx_item($tab, $bill, $B, 2, 33.33, 'ZZTEST Jugo'); fx_item($tab, $bill, $C, 1, 0.01, 'ZZTEST Pan'); fx_item($tab, $bill, $D, 1, 0, 'ZZTEST Agua cortesía');
	$pg = http_req($S[0], 'GET', '/bills/tab/'.$tab, NULL, $W);
	$r = ajson(http_ajax($S[0], 'POST', '/bills/split_equal', http_build_query(array('tk' => http_tk($pg[1]), 'id_bill' => $bill, 'parts' => $parts)), $W));
	$kids = array_map(function($b){ return (int) $b->id_bill; }, $CI->db->where('parent_bill', $bill)->order_by('id_bill')->get('bills')->result());
	return array($tab, $bill, $kids, $r);
}
function sale_of($bill){ global $CI; return $CI->db->get_where('sales', array('id_bill' => $bill))->row(); }
function line_of($id_sale){ global $CI; return $CI->db->get_where('sale_products', array('id_sale' => $id_sale))->row(); }
function lines_of($id_sale){ global $CI; return $CI->db->order_by('id_split_line')->get_where('sale_split_lines', array('id_sale' => $id_sale))->result(); }
function line_cents($sp){ return (int) round(round($sp->quantity * $sp->price * (1 - $sp->discount / 100), 2) * 100); }
function sum_cents($rows){ $t = 0; foreach( $rows as $r ){ $t += cents($r->amount); } return $t; }
$made = array();
function keep_file($s){ global $made; if( $s && $s->file ){ $made[] = $s->file; } }

// ================= 1. split in 3, pay share 3 (the positionally last) first with a 10% discount =================
list($tab, $parent, $kids, $r) = split_tab(3);
t_ok('waiter splits the bill in 3 through /bills/split_equal', $r['type'] === 'success' && count($kids) === 3, json_encode($r));
$ao = array_map(function($k) use ($CI){ return (float) $CI->db->get_where('bills', array('id_bill' => $k))->row()->amount_override; }, $kids);
t_eq('shares 122.22 / 122.22 / 122.23 (last takes the cent)', '122.22|122.22|122.23', implode('|', array_map(function($x){ return number_format($x, 2, '.', ''); }, $ao)));

$r = pay($S[0], $J[0], $kids[2], array('discounts' => array('10')));
t_ok('share 3/3 paid with a 10% discount', $r['type'] === 'success', json_encode($r));
$s3 = sale_of($kids[2]); keep_file($s3);
$sp3 = line_of($s3->id_sale); $l3 = lines_of($s3->id_sale);
t_ok('the sale has the placeholder line (receipt unchanged)', $sp3 && (int) $sp3->id_product === $PH && (float) $sp3->discount == 10);
t_eq('4 detail rows (one per product of the parent bill)', 4, count($l3));
t_eq('detail C$ adds up to the discounted share line to the cent (110.01)', line_cents($sp3), sum_cents($l3));
t_eq('...which is 110.01', 11001, sum_cents($l3));
$by = array(); foreach( $l3 as $x ){ $by[(int) $x->id_product] = $x; }
t_ok('rows point at the parent (split) bill and the sale line', (int) $l3[0]->id_bill === $parent && (int) $l3[0]->id_sale_product === (int) $sp3->id_sale_product);
t_eq('free product gets C$ 0.00', 0, cents($by[$D]->amount));
t_ok('no negative amount or quantity', min(array_map(function($x){ return (float) $x->amount; }, $l3)) >= 0 && min(array_map(function($x){ return (float) $x->quantity; }, $l3)) > 0);
t_eq('Pizza C$ = 110.01 x 300/366.67 rounded by largest remainder (90.01)', 9001, cents($by[$A]->amount));

// page/CSV now (only share 3 paid): fractional units
$today = date('Y-m-d');
$rep = $CI->reports_mdl->report($today, $today);
$names = array_map(function($p){ return $p->name; }, $rep['top']);
t_ok('report: placeholder "'.$ph->name.'" not listed, products are', !in_array($ph->name, $names, TRUE) && in_array('ZZTEST Pizza', $names, TRUE));
$x = http_req($S[0], 'GET', '/reports/export?section=productos&from='.$today.'&to='.$today, NULL, $J[0]);
t_ok('CSV productos shows Jugo 0.67 units (2 x 1/3)', strpos($x[1], '"ZZTEST Jugo","ZZTEST Bebidas",0.67,') !== FALSE || strpos($x[1], 'ZZTEST Jugo,ZZTEST Bebidas,0.67,') !== FALSE, substr($x[1], 0, 400));
$pg = http_req($S[0], 'GET', '/reports?from='.$today.'&to='.$today, NULL, $J[0]);
t_ok('report page renders 0.67 for Jugo', $pg[0] === 200 && preg_match('/ZZTEST Jugo<\/td><td class="text-right">0\.67</', $pg[1]), $pg[0]);

// ================= 2. replay of the same share (back button) =================
$r = pay($S[0], $J[0], $kids[2]);
t_ok('paying share 3 again is refused', $r['type'] !== 'success', json_encode($r));
t_eq('...still 4 detail rows for that bill (no duplicates)', 4, fx_count('sale_split_lines', array('id_sale' => $s3->id_sale)));

// ================= 3. shares 1 and 2 paid AT THE SAME TIME by two cashiers =================
$tk1 = form_tk($S[1], $kids[0], $J[1]); $tk2 = form_tk($S[2], $kids[1], $J[2]);
$res = http_parallel(array(array($S[1], 'POST', '/sales/register', pay_post($tk1, $kids[0]), $J[1]), array($S[2], 'POST', '/sales/register', pay_post($tk2, $kids[1]), $J[2])));
t_ok('both parallel share payments succeed', ajson($res[0])['type'] === 'success' && ajson($res[1])['type'] === 'success', substr($res[0][1], 0, 120).' | '.substr($res[1][1], 0, 120));
$s1 = sale_of($kids[0]); $s2 = sale_of($kids[1]); keep_file($s1); keep_file($s2);
foreach( array($s1, $s2) as $k => $s ){
	t_eq('share '.($k + 1).': detail adds up to its line (122.22)', line_cents(line_of($s->id_sale)), sum_cents(lines_of($s->id_sale)));
}
t_eq('parent bill is now paid', 'paid', $CI->db->get_where('bills', array('id_bill' => $parent))->row()->status);

$q = array();
foreach( $CI->db->query('SELECT l.id_product, SUM(l.quantity) q FROM sale_split_lines l JOIN sales s ON s.id_sale = l.id_sale WHERE s.id_bill IN ('.implode(',', $kids).') GROUP BY l.id_product')->result() as $row ){ $q[(int) $row->id_product] = (float) $row->q; }
t_ok('units over the 3 shares = the bill exactly (Pizza 3, Jugo 2, Pan 1, Agua 1)', $q[$A] == 3 && $q[$B] == 2 && $q[$C] == 1 && $q[$D] == 1, json_encode($q));

// ================= 4. report figures vs independent sums =================
$rep = $CI->reports_mdl->report($today, $today);
$cat_c = 0; foreach( $rep['categories'] as $c ){ $cat_c += cents($c->cor); }
$all = $CI->reports_mdl->products($today, $today); $prod_c = 0; foreach( $all as $p ){ $prod_c += cents($p->cor); }
t_eq('categorías total = summary ventas', cents($rep['summary']['ventas_cor']), $cat_c);
t_eq('productos total = summary ventas', cents($rep['summary']['ventas_cor']), $prod_c);
t_eq('summary ventas = 122.22 + 122.22 + 110.01', 35445, cents($rep['summary']['ventas_cor']));
$pz = NULL; foreach( $all as $p ){ if( $p->name === 'ZZTEST Pizza' ){ $pz = $p; } }
t_eq('Pizza: 3 units in the report', '3', Reports_mdl::qty($pz->qty));
$cats = array(); foreach( $rep['categories'] as $c ){ $cats[$c->cat_name] = $c; }
t_ok('Platos (Pizza + Pan) and Bebidas (Jugo) categories present, Sin categoría holds the free Agua', isset($cats['ZZTEST Platos'], $cats['ZZTEST Bebidas'], $cats['Sin categoría']) && cents($cats['Sin categoría']->cor) === 0);
t_eq('Platos units = 4 (3 pizza + 1 pan)', '4', Reports_mdl::qty($cats['ZZTEST Platos']->qty));
$x = http_req($S[0], 'GET', '/reports/export?section=categorias&from='.$today.'&to='.$today, NULL, $J[0]);
t_ok('CSV categorias: Bebidas 2 units, whole numbers printed without decimals', preg_match('/ZZTEST Bebidas"?,2,/', $x[1]) === 1, substr($x[1], 0, 300));

// ================= 5. normal bill: no detail rows; detail is a snapshot =================
list($tabN, $billN) = fx_tab('ZZTEST-N'.mt_rand(1000, 9999));
$CI->db->where('id_tab', $tabN)->update('tabs', array('id_employee' => $emp));
fx_item($tabN, $billN, $A, 1, 100, 'ZZTEST Pizza');
$r = pay($S[0], $J[0], $billN); $sN = sale_of($billN); keep_file($sN);
t_ok('a normal bill pays and writes NO detail rows', $r['type'] === 'success' && fx_count('sale_split_lines', array('id_sale' => $sN->id_sale)) === 0);

$before = sum_cents($CI->db->get('sale_split_lines')->result());
$CI->db->where('id_bill', $parent)->where('id_product', $B)->update('order_items', array('status' => 'void'));   // admin voids on the paid parent later
$rep2 = $CI->reports_mdl->products($today, $today); $j2 = NULL; foreach( $rep2 as $p ){ if( $p->name === 'ZZTEST Jugo' ){ $j2 = $p; } }
t_ok('voiding a line of the paid parent later changes nothing in the report (snapshot)', $j2 && Reports_mdl::qty($j2->qty) === '2' && sum_cents($CI->db->get('sale_split_lines')->result()) === $before);
$CI->db->where('id_bill', $parent)->where('id_product', $B)->update('order_items', array('status' => 'active'));

// ================= 6. legacy share without detail stays as the placeholder =================
$CI->db->insert('sales', array('date_time' => date('Y-m-d H:i:s'), 'dollar_ex_buy' => 36.4, 'dollar_ex_sell' => 37.1, 'tip' => 0, 'iva' => 0, 'id_employee' => $emp, 'id_admin' => $adm));
$sL = (int) $CI->db->insert_id();
$CI->db->insert('sale_products', array('id_sale' => $sL, 'id_product' => $PH, 'quantity' => 1, 'price' => 50, 'discount' => 0));
$rep = $CI->reports_mdl->report($today, $today); $cat_c = 0; foreach( $rep['categories'] as $c ){ $cat_c += cents($c->cor); }
$all = $CI->reports_mdl->products($today, $today); $hasPh = FALSE; foreach( $all as $p ){ if( $p->name === $ph->name ){ $hasPh = cents($p->cor) === 5000; } }
t_ok('a share line without detail is listed as "'.$ph->name.'" C$ 50', $hasPh);
t_eq('...so categorías still add up to ventas', cents($rep['summary']['ventas_cor']), $cat_c);
$CI->db->where('id_sale', $sL)->delete('sales');

// ================= 7. the migration backfill reproduces the checkout snapshot =================
$snap = array(); foreach( $CI->db->get('sale_split_lines')->result() as $l ){ $snap[$l->id_sale_product.'-'.(int) $l->id_product] = $l; }
$sql = file_get_contents(FCPATH.'migrations/restaurant_039_sale_split_lines.sql');
$sql = substr($sql, strpos($sql, '-- Backfill'));
$CI->db->query('DELETE FROM sale_split_lines');
$sql = preg_replace('/^\s*--[^
]*$/m', '', $sql);   // comments first: they contain ';'
foreach( array_filter(array_map('trim', explode(';', $sql))) as $st ){ $CI->db->query($st); }
$bf = $CI->db->get('sale_split_lines')->result();
t_eq('backfill rebuilds the same number of rows', count($snap), count($bf));
$okq = TRUE; $badsum = array();
foreach( $bf as $l ){ $k = $l->id_sale_product.'-'.(int) $l->id_product; if( !isset($snap[$k]) || abs($snap[$k]->quantity - $l->quantity) > 0.00011 ){ $okq = FALSE; } }
foreach( $CI->db->query('SELECT sp.*, (SELECT SUM(amount) FROM sale_split_lines l WHERE l.id_sale_product = sp.id_sale_product) a FROM sale_products sp WHERE sp.id_product = ?', array($PH))->result() as $sp ){
	if( line_cents($sp) !== cents($sp->a) ){ $badsum[] = $sp->id_sale_product; }
}
t_ok('backfill units match the checkout snapshot (within 0.0001)', $okq);
t_ok('backfill C$ of each share line adds up exactly (cent fix-up)', !$badsum, implode(',', $badsum));
$CI->db->query('DELETE FROM sale_split_lines');
foreach( $snap as $l ){ $CI->db->insert('sale_split_lines', (array) $l); }

// ================= 8. apportioning maths on hostile amounts (model) =================
list($tabX, $billX) = fx_tab('ZZTEST-X'.mt_rand(1000, 9999));
$CI->db->where('id_bill', $billX)->update('bills', array('status' => 'split'));
$P = array(); for( $i = 0; $i < 6; $i++ ){ $P[$i] = fx_product('ZZTEST m'.$i, 1, 50); }
fx_item($tabX, $billX, $P[0], 1, 0.01); fx_item($tabX, $billX, $P[1], 7, 0.03); fx_item($tabX, $billX, $P[2], 1, 999.99);
fx_item($tabX, $billX, $P[3], 3, 0.02); fx_item($tabX, $billX, $P[4], 1, 0); fx_item($tabX, $billX, $P[5], 13, 1.11);
$sub = 0.01 + 0.21 + 999.99 + 0.06 + 0 + 14.43;   // 1014.70
$n = 20; $share = floor(round($sub * 100) / $n) / 100; $kidsX = array();
for( $k = 1; $k <= $n; $k++ ){
	$CI->db->insert('bills', array('id_tab' => $tabX, 'label' => 'p'.$k, 'parent_bill' => $billX, 'amount_override' => $k < $n ? $share : round($sub - $share * ($n - 1), 2)));
	$kidsX[] = (int) $CI->db->insert_id();
}
$ok = TRUE; $neg = FALSE; $qsum = array();
foreach( $kidsX as $k => $kb ){
	$b = $CI->bills_mdl->get($kb);
	foreach( array(0, 0.01, (float) $b->amount_override, round($b->amount_override * 0.33, 2)) as $line ){
		$rows = $CI->bills_mdl->shareBreakdown($b, $line);
		$c = 0; foreach( $rows as $rw ){ $c += (int) round($rw['amount'] * 100); if( $rw['amount'] < 0 || $rw['quantity'] < 0 ){ $neg = TRUE; } }
		if( $c !== (int) round($line * 100) ){ $ok = FALSE; }
		if( $line == $b->amount_override ){ foreach( $rows as $rw ){ $qsum[$rw['id_product']] = (isset($qsum[$rw['id_product']]) ? $qsum[$rw['id_product']] : 0) + $rw['quantity']; } }
	}
}
t_ok('20 shares x lines 0 / 0.01 / full / 33%: every breakdown adds up to its line exactly', $ok);
t_ok('...never a negative amount or unit', !$neg);
t_ok('...units over the 20 shares = the bill exactly (1, 7, 1, 3, 1, 13)', round($qsum[$P[0]], 4) == 1 && round($qsum[$P[1]], 4) == 7 && round($qsum[$P[5]], 4) == 13 && round($qsum[$P[4]], 4) == 1, json_encode($qsum));
t_eq('a normal (not split) bill has no breakdown', 0, count($CI->bills_mdl->shareBreakdown($CI->bills_mdl->get($billN), 100)));
t_eq('a NULL bill has no breakdown', 0, count($CI->bills_mdl->shareBreakdown(NULL, 100)));
$CI->db->where('id_bill', $billX)->update('order_items', array('status' => 'void'));
t_eq('a share whose parent has no active lines has no breakdown (stays as placeholder)', 0, count($CI->bills_mdl->shareBreakdown($CI->bills_mdl->get($kidsX[0]), 50)));

// ================= 9. roles =================
$x = http_req($S[0], 'GET', '/reports/export?section=productos&from='.$today.'&to='.$today, NULL, $W);
t_ok('waiter cannot export the product report', $x[0] !== 200 || strpos($x[1], 'ZZTEST Pizza') === FALSE, $x[0]);
t_eq('Reports_mdl::qty formats 2 / 0.6667 / 1.5 / 0.004', '2|0.67|1.5|0', implode('|', array(Reports_mdl::qty(2), Reports_mdl::qty(0.6667), Reports_mdl::qty(1.5), Reports_mdl::qty(0.004))));

foreach( $made as $f ){ foreach( glob(FCPATH.'uploads/receipts/'.pathinfo($f, PATHINFO_FILENAME).'*') as $g ){ @unlink($g); } }
fx_reset();
$CI->db->query('DELETE FROM clients WHERE name_client LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM service_category WHERE name_category LIKE "ZZTEST%"');
t_done();
