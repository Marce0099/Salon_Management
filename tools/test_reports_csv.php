<?php
/**
 * S4 CSV export of reports over REAL HTTP on the scratch DB: every section's figures against independent DB sums,
 * date-range edges (23:59:59 / 00:00:00), formula injection, commas/quotes/accents, roles, bad input.
 *
 *   C:\xampp\php\php.exe tools\test_reports_csv.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

$PASS = 'zz-pass-'.mt_rand(1000, 9999);   // test-only value, exists only in the scratch DB
fx_reset();
// boot.php sets the CLI connection to UTC; the app reads TIMESTAMPs in the server zone, so seed in that zone (local wall-clock edges)
$CI->db->query('SET time_zone = @@global.time_zone');
$CI->db->query('TRUNCATE TABLE ci_sessions');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%" OR name LIKE "=%"');
$CI->db->query('DELETE FROM service_category WHERE name_category LIKE "ZZTEST%"');

$adm = fx_admin('administrador'); $sup = fx_admin('super'); $wai = fx_admin('trabajador');
$CI->db->where_in('id_admin', array($adm, $sup, $wai))->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$CI->db->where('id_admin', $adm)->update('admins', array('name' => 'ZZTEST Cajera Ñ'));
$uname = function($id) use ($CI){ return $CI->db->get_where('admins', array('id_admin' => $id))->row()->username; };

// waiters with hostile names: a spreadsheet formula, and comma + quote + accents
$CI->db->insert('employees', array('name' => '=HYPERLINK("http://x","clic")', 'active' => 1)); $e1 = (int) $CI->db->insert_id();
$CI->db->insert('employees', array('name' => 'ZZTEST Ñandú, "el rápido"', 'active' => 1)); $e2 = (int) $CI->db->insert_id();
$CI->db->insert('service_category', array('name_category' => 'ZZTEST Bebidas')); $cat = (int) $CI->db->insert_id();

// 12 products (page top shows 10, CSV must list all); one named like a formula; one split-share placeholder that must be excluded
$P = array();
for( $i = 1; $i <= 12; $i++ ){ $P[$i] = fx_product('ZZTEST plato '.sprintf('%02d', $i), 10 * $i, 50, 1); }
$evil = fx_product('+SUM(1,2)', 33.33, 50, 1);
$CI->db->where('id_product', $P[1])->update('products', array('id_service_category' => $cat));
$sp = $CI->db->get_where('products', array('barcode' => 'SPLIT-CONSUMO'))->row(); $split = (int) $sp->id_product; $split_name = $sp->name;

list($tab, $bill) = fx_tab('ZZTEST-1');

function sale($at, $emp, $bill, $tip, $iva, $lines, $admin){
	global $CI;
	$CI->db->insert('sales', array('date_time' => $at, 'dollar_ex_buy' => 36.4, 'dollar_ex_sell' => 37.1, 'tip' => $tip, 'iva' => $iva, 'id_employee' => $emp, 'id_bill' => $bill, 'id_admin' => $admin));
	$id = (int) $CI->db->insert_id();
	foreach( $lines as $l ){ $CI->db->insert('sale_products', array('id_sale' => $id, 'id_product' => $l[0], 'quantity' => $l[1], 'price' => $l[2], 'discount' => isset($l[3]) ? $l[3] : 0)); }
	return $id;
}

$FROM = '2026-03-10'; $TO = '2026-03-12';
$s_out1 = sale('2026-03-09 23:59:59', $e1, NULL, 5, 5, array(array($P[2], 1, 20)), $adm);            // day before: excluded
$s1 = sale('2026-03-10 00:00:00', $e1, $bill, 18.09, 27.14, array(array($P[1], 2, 100.50, 10), array($P[3], 1, 30)), $adm); // Mañana, first second
$s2 = sale('2026-03-11 13:00:00', $e2, NULL, 0, 5, array(array($evil, 1, 33.33), array($split, 1, 250)), $adm);          // Tarde, counter
$s3 = sale('2026-03-12 23:59:59', $e2, NULL, 1.11, 2.22, array(array($P[4], 3, 0.01)), $sup);                          // Noche, last second
// the share line's per-product detail (migration 039, written at checkout): 250 = P1 0.5 x 150 + P3 0.5 x 100
$spl = (int) $CI->db->get_where('sale_products', array('id_sale' => $s2, 'id_product' => $split))->row()->id_sale_product;
$CI->db->insert('sale_split_lines', array('id_sale' => $s2, 'id_sale_product' => $spl, 'id_product' => $P[1], 'product_name' => 'x', 'quantity' => 0.5, 'amount' => 150));
$CI->db->insert('sale_split_lines', array('id_sale' => $s2, 'id_sale_product' => $spl, 'id_product' => $P[3], 'product_name' => 'y', 'quantity' => 0.5, 'amount' => 100));
for( $i = 5; $i <= 12; $i++ ){ sale('2026-03-11 19:30:00', NULL, NULL, 0, 0, array(array($P[$i], 1, 10 * $i)), $adm); } // no waiter
$s_out2 = sale('2026-03-13 00:00:00', $e1, NULL, 7, 7, array(array($P[2], 1, 20)), $adm);            // day after: excluded

// kitchen tickets: one with a formula-looking print error, one voided line
$CI->db->insert('orders_kitchen', array('id_tab' => $tab, 'created_at' => '2026-03-10 12:00:00', 'print_status' => 'failed', 'print_error' => "=cmd|' /C calc'!A0"));
$ord = (int) $CI->db->insert_id();
$CI->db->insert('order_items', array('id_order' => $ord, 'id_tab' => $tab, 'id_bill' => $bill, 'id_product' => $P[1], 'product_name' => 'x', 'quantity' => 2, 'unit_price' => 100.50, 'status' => 'void'));
$CI->db->insert('order_items', array('id_order' => $ord, 'id_tab' => $tab, 'id_bill' => $bill, 'id_product' => $P[3], 'product_name' => 'y', 'quantity' => 1, 'unit_price' => 30));

// independent expectations straight from SQL (2-decimal cents)
$exp = $CI->db->query('SELECT COUNT(*) n, SUM(t.l) v, SUM(s.tip) tip, SUM(s.iva) iva FROM sales s JOIN (SELECT id_sale, ROUND(SUM(quantity*price*(1-IFNULL(discount,0)/100)),2) l FROM sale_products GROUP BY id_sale) t ON t.id_sale = s.id_sale WHERE DATE(s.date_time) BETWEEN ? AND ?', array($FROM, $TO))->row();
$exp_total = cents($exp->v) + cents($exp->tip) + cents($exp->iva);

$S = http_start(1);
$A = http_login($S[0], $uname($adm), $PASS);
$W = http_login($S[0], $uname($wai), $PASS);
t_ok('admin and waiter logged in', isset($A['ckcoco2']) && isset($W['ckcoco2']));

function csv_get($S, $sec, $from, $to, &$jar){
	$r = http_req($S, 'GET', '/reports/export?section='.$sec.'&from='.$from.'&to='.$to, NULL, $jar);
	$body = $r[1];
	$bom = substr($body, 0, 3) === "\xEF\xBB\xBF";
	$f = fopen('php://memory', 'r+'); fwrite($f, $bom ? substr($body, 3) : $body); rewind($f);
	$rows = array(); while( ($l = fgetcsv($f)) !== FALSE ){ $rows[] = $l; }
	return array('status' => $r[0], 'bom' => $bom, 'rows' => $rows, 'raw' => $body);
}
function col($rows, $name){ return array_search($name, $rows[0], TRUE); }
function sum_col($rows, $name){ $c = col($rows, $name); $t = 0; foreach( array_slice($rows, 1) as $r ){ $t += cents($r[$c]); } return $t; }

// ================= headers =================
$h = curl_init($S[0].'/reports/export?section=ventas&from='.$FROM.'&to='.$TO);
$ck = array(); foreach( $A as $k => $v ){ $ck[] = $k.'='.$v; }
curl_setopt_array($h, array(CURLOPT_RETURNTRANSFER => TRUE, CURLOPT_HEADER => TRUE, CURLOPT_NOBODY => FALSE, CURLOPT_HTTPHEADER => array('Cookie: '.implode('; ', $ck))));
$raw = curl_exec($h); $head = substr($raw, 0, curl_getinfo($h, CURLINFO_HEADER_SIZE)); curl_close($h);
t_ok('Content-Type text/csv utf-8', (bool) preg_match('#^Content-Type: text/csv; charset=utf-8#mi', $head));
t_ok('download file name carries section and range', (bool) preg_match('#filename="reporte_ventas_detalle_2026-03-10_2026-03-12\.csv"#', $head));

// ================= ventas (detail) =================
$v = csv_get($S[0], 'ventas', $FROM, $TO, $A);
t_eq('ventas: HTTP 200', 200, $v['status']);
t_ok('ventas: UTF-8 BOM first', $v['bom']);
t_eq('ventas: one row per sale in range (edges 00:00:00 and 23:59:59 in, day before/after out)', (int) $exp->n, count($v['rows']) - 1);
$ids = array(); foreach( array_slice($v['rows'], 1) as $r ){ $ids[] = (int) $r[0]; }
t_ok('ventas: first/last second of range included', in_array($s1, $ids) && in_array($s3, $ids));
t_ok('ventas: outside sales excluded', !in_array($s_out1, $ids) && !in_array($s_out2, $ids));
t_eq('ventas: Ventas column = DB sum', cents($exp->v), sum_col($v['rows'], 'Ventas C$'));
t_eq('ventas: Propina column = DB sum', cents($exp->tip), sum_col($v['rows'], 'Propina C$'));
t_eq('ventas: IVA column = DB sum', cents($exp->iva), sum_col($v['rows'], 'IVA C$'));
t_eq('ventas: Total column = DB sum', $exp_total, sum_col($v['rows'], 'Total C$'));
$byid = array(); foreach( array_slice($v['rows'], 1) as $r ){ $byid[(int) $r[0]] = array_combine($v['rows'][0], $r); }
t_eq('ventas: discounted line maths (2 x 100.50 -10% + 30 = 210.90)', '210.90', $byid[$s1]['Ventas C$']);
t_eq('ventas: total of s1 = 210.90 + 18.09 + 27.14', '256.13', $byid[$s1]['Total C$']);
t_eq('ventas: table label of a bill sale', 'ZZTEST-1', $byid[$s1]['Mesa']);
t_eq('ventas: counter sale has empty table', '', $byid[$s2]['Mesa']);
t_eq('ventas: formula waiter name neutralised with a quote', "'".'=HYPERLINK("http://x","clic")', $byid[$s1]['Mesero']);
t_eq('ventas: comma/quote/accents survive round-trip', 'ZZTEST Ñandú, "el rápido"', $byid[$s2]['Mesero']);
t_eq('ventas: cashier name (accent)', 'ZZTEST Cajera Ñ', $byid[$s1]['Cajero']);
t_eq('ventas: shift Mañana at 00:00', 'Mañana (antes de 12:00)', $byid[$s1]['Turno']);
t_eq('ventas: shift Noche at 23:59', 'Noche (desde 18:00)', $byid[$s3]['Turno']);
t_eq('ventas: 0.01 prices keep cents (3 x 0.01)', '0.03', $byid[$s3]['Ventas C$']);
t_eq('ventas: bill id only for bill sales', array((string) $bill, ''), array($byid[$s1]['Cuenta'], $byid[$s2]['Cuenta']));

// ================= resumen =================
$r = csv_get($S[0], 'resumen', $FROM, $TO, $A);
$kv = array(); foreach( array_slice($r['rows'], 1) as $x ){ $kv[$x[0]] = $x[1]; }
t_eq('resumen: cuentas', (string) $exp->n, $kv['Cuentas cobradas']);
t_eq('resumen: total = sum of detail totals', $exp_total, cents($kv['Total cobrado C$']));
t_eq('resumen: ventas', cents($exp->v), cents($kv['Ventas C$']));
t_eq('resumen: anulados count', '1', $kv['Productos anulados']);
t_eq('resumen: anulado C$ = 2 x 100.50', '201.00', $kv['Anulado C$']);
t_eq('resumen: range echoed', array($FROM, $TO), array($kv['Desde'], $kv['Hasta']));

// ================= meseros / mesas / turnos: each partitions the total =================
foreach( array('meseros' => 'Mesero', 'mesas' => 'Mesa', 'turnos' => 'Turno') as $sec => $first ){
	$x = csv_get($S[0], $sec, $FROM, $TO, $A);
	t_eq($sec.': header', $first, $x['rows'][0][0]);
	t_eq($sec.': totals add up to the summary total', $exp_total, sum_col($x['rows'], 'Total C$'));
	$n = 0; foreach( array_slice($x['rows'], 1) as $row ){ $n += (int) $row[1]; }
	t_eq($sec.': cuentas add up', (int) $exp->n, $n);
}
$x = csv_get($S[0], 'meseros', $FROM, $TO, $A);
$names = array_column(array_slice($x['rows'], 1), 0);
t_ok('meseros: formula name neutralised, "Sin mesero" present', in_array("'".'=HYPERLINK("http://x","clic")', $names, TRUE) && in_array('Sin mesero', $names, TRUE));

// ================= categorias / productos =================
$x = csv_get($S[0], 'categorias', $FROM, $TO, $A);
t_ok('categorias: own category listed', in_array('ZZTEST Bebidas', array_column(array_slice($x['rows'], 1), 0), TRUE));
$cat_cents = sum_col($x['rows'], 'Ventas C$');
$x = csv_get($S[0], 'productos', $FROM, $TO, $A);
$pn = array_column(array_slice($x['rows'], 1), 0);
t_eq('productos: ALL products sold in range (12), not the top 10', 12, count($pn));
t_ok('productos: split-share placeholder replaced by its detail', !in_array($split_name, $pn, TRUE));
$pr = array(); foreach( array_slice($x['rows'], 1) as $row ){ $pr[$row[0]] = $row; }
t_ok('productos: plato 01 = 2 sold + 0.5 of the share (2.5 units)', isset($pr['ZZTEST plato 01']) && $pr['ZZTEST plato 01'][2] === '2.5', json_encode(isset($pr['ZZTEST plato 01']) ? $pr['ZZTEST plato 01'] : NULL));
t_ok('productos: "+SUM(1,2)" neutralised', in_array("'+SUM(1,2)", $pn, TRUE));
t_eq('productos: sales = categorias sales (same rows, share counted per product)', $cat_cents, sum_col($x['rows'], 'Ventas C$'));
t_eq('productos: = detail ventas (the share line is in, as its products)', cents($exp->v), sum_col($x['rows'], 'Ventas C$'));

// ================= comandas =================
$x = csv_get($S[0], 'comandas', $FROM, $TO, $A);
t_eq('comandas: one ticket', 2, count($x['rows']));
$c = array_combine($x['rows'][0], $x['rows'][1]);
t_eq('comandas: status in Spanish', 'No impresa', $c['Estado']);
t_eq('comandas: active / void counts', array('1', '1'), array($c['Productos'], $c['Anulados']));
t_eq('comandas: formula print error neutralised', "'=cmd|' /C calc'!A0", $c['Error de impresión']);

// ================= range handling =================
$x = csv_get($S[0], 'ventas', $TO, $FROM, $A);
t_eq('reversed range is swapped', (int) $exp->n, count($x['rows']) - 1);
$x = csv_get($S[0], 'ventas', '2026-03-12', '2026-03-12', $A);
t_eq('single day (only the 23:59:59 sale)', 2, count($x['rows']));
$x = csv_get($S[0], 'ventas', '2000-01-01', '2099-12-31', $A);
t_eq('huge range = every sale', (int) fx_count('sales'), count($x['rows']) - 1);
$x = csv_get($S[0], 'resumen', '2026-02-30', '2026-03-31', $A);
$kv = array(); foreach( array_slice($x['rows'], 1) as $y ){ $kv[$y[0]] = $y[1]; }
t_ok('impossible date 2026-02-30 falls back to the default (not sent to SQL)', $kv['Desde'] !== '2026-02-30', $kv['Desde']);
$x = csv_get($S[0], 'resumen', rawurlencode("2026-03-10' OR 1=1 -- "), $TO, $A);
$kv = array(); foreach( array_slice($x['rows'], 1) as $y ){ $kv[$y[0]] = $y[1]; }
t_ok('SQL string in from falls back to default', $x['status'] === 200 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $kv['Desde']));
$x = csv_get($S[0], 'ventas', '2026-04-01', '2026-04-30', $A);
t_eq('empty period = header only', 1, count($x['rows']));

// ================= bad input / roles =================
$x = csv_get($S[0], 'nope', $FROM, $TO, $A);
t_eq('unknown section = 400', 400, $x['status']);
$x = csv_get($S[0], '', $FROM, $TO, $A);
t_eq('missing section = 400', 400, $x['status']);
$r = http_req($S[0], 'GET', '/reports/export?section[]=ventas&from='.$FROM.'&to='.$TO, NULL, $A);
t_ok('array section = 400, no PHP error text', $r[0] === 400 && stripos($r[1], 'PHP') === FALSE && stripos($r[1], 'Severity') === FALSE, $r[0]);
$r = http_req($S[0], 'GET', '/reports/export?section=__construct', NULL, $A);
t_eq('magic section name = 400', 400, $r[0]);
$r = http_req($S[0], 'GET', '/reports/export?section=ventas&from='.$FROM.'&to='.$TO, NULL, $W);
t_ok('waiter refused (no CSV data)', strpos($r[1], 'ZZTEST') === FALSE && strpos($r[1], 'Venta,') === FALSE && strpos($r[1], 'No se encontro') !== FALSE, substr($r[1], 0, 60));
$none = array();
$r = http_req($S[0], 'GET', '/reports/export?section=ventas&from='.$FROM.'&to='.$TO, NULL, $none);
t_ok('no login: redirected to login, no data', $r[0] >= 300 && $r[0] < 400 && strpos($r[1], 'ZZTEST') === FALSE, $r[0].' '.$r[2]);
$r = http_ajax($S[0], 'GET', '/reports/export?section=ventas&from='.$FROM.'&to='.$TO, NULL, $none);
t_ok('no login, background request: 401, no data', $r[0] === 401 && strpos($r[1], 'ZZTEST') === FALSE, $r[0]);
$Su = http_login($S[0], $uname($sup), $PASS);
$x = csv_get($S[0], 'ventas', $FROM, $TO, $Su);
t_eq('super can export too', (int) $exp->n, count($x['rows']) - 1);

// ================= page links =================
$r = http_req($S[0], 'GET', '/reports?from='.$FROM.'&to='.$TO, NULL, $A);
t_ok('reports page offers all 8 exports for the shown range', substr_count($r[1], 'reports/export?section=') === 8 && strpos($r[1], 'section=ventas&from=2026-03-10&to=2026-03-12') !== FALSE);

http_stop();
fx_reset();
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%" OR name LIKE "=%"');
$CI->db->query('DELETE FROM service_category WHERE name_category LIKE "ZZTEST%"');
t_done();
