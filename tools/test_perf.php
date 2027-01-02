<?php
/**
 * S3 performance with realistic volume, on the scratch DB: 500 products, 3 areas / 40 tables, 2,000 sales (about 5,000 lines) over 120 days,
 * 400 closed tabs with kitchen orders, 30,000 audit rows. Then times the screens a pilot uses over real HTTP as admin and as waiter.
 * Budget per request: 1500 ms for pages / JSON (override: PERF_BUDGET_MS). Prints every timing so a slow screen is visible even when it passes.
 *
 *   C:\xampp\php\php.exe tools\test_perf.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

$BUDGET = (int) (getenv('PERF_BUDGET_MS') ?: 1500);
$PASS = 'zz-pass-'.mt_rand(1000, 9999);
fx_reset();
$db = $CI->db;
$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach( array('order_items', 'orders_kitchen', 'bills', 'tabs', 'sale_payments', 'sale_products', 'sales', 'audit_log', 'ci_sessions', 'cash') as $t ){ $db->query('TRUNCATE TABLE `'.$t.'`'); }
$db->query('DELETE FROM products WHERE name LIKE "ZZPERF%"');
$db->query('DELETE FROM dining_tables WHERE label LIKE "ZZPERF%"');
$db->query('DELETE FROM clients WHERE name_client LIKE "ZZPERF%"');
$db->query('DELETE FROM employees WHERE name LIKE "ZZPERF%"');

// ---- seed (set-based SQL: a 10x10x10x10 number generator) ----
$t0 = microtime(TRUE);
$db->query('CREATE TEMPORARY TABLE zz_n (n INT PRIMARY KEY)');
$db->query('INSERT INTO zz_n SELECT a.d + b.d*10 + c.d*100 + e.d*1000 + 1 FROM (SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) a,
	(SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) b,
	(SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) c,
	(SELECT 0 d UNION SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9) e');
$cats = array_map(function($r){ return (int) $r->id_service_category; }, $db->get('service_category')->result());
if( !$cats ){ $db->insert('service_category', array('name_category' => 'ZZPERF cat')); $cats = array((int) $db->insert_id()); }
$catList = implode(',', $cats);
$db->query("INSERT INTO products (barcode, name, price_cost_cor, price_sell_cor, stock, is_service, id_service_category, active, prints_kitchen)
	SELECT CONCAT('ZZPERF', n), CONCAT('ZZPERF producto ', n), 20 + (n % 50), 50 + (n % 300), 200, IF(n % 3 = 0, 1, 0), ELT(1 + (n % ".count($cats)."), $catList), 1, 1 FROM zz_n WHERE n <= 500");
$pids = array_map(function($r){ return (int) $r->id_product; }, $db->query('SELECT id_product FROM products WHERE name LIKE "ZZPERF%"')->result());
$area = $db->get('table_areas')->row();
if( !$area ){ $db->insert('table_areas', array('name' => 'ZZPERF area')); $area = (object) array('id_area' => $db->insert_id()); }
$db->query("INSERT INTO dining_tables (id_area, label, seats, x, y) SELECT {$area->id_area}, CONCAT('ZZPERF', n), 4, (n % 8) * 11, FLOOR(n / 8) * 14 FROM zz_n WHERE n <= 40");
$db->insert('employees', array('name' => 'ZZPERF mesero', 'active' => 1)); $emp = (int) $db->insert_id();
$db->insert('clients', array('id_card_client' => 'ZZPERF1', 'name_client' => 'ZZPERF', 'surname_client' => 'cliente', 'registered_client' => date('Y-m-d'))); $client = (int) $db->insert_id();
$adm = fx_admin('administrador'); $wtr = fx_admin('trabajador');
$db->where_in('id_admin', array($adm, $wtr))->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$db->query("INSERT INTO sales (id_employee, client, date_time, dollar_ex_buy, dollar_ex_sell, tip, iva, id_admin)
	SELECT $emp, $client, DATE_SUB(NOW(), INTERVAL (n * 1440 DIV 17) MINUTE), 36.4, 37.1, ROUND(n % 40, 2), 0, $adm FROM zz_n WHERE n <= 2000");
$db->query("INSERT INTO sale_products (id_sale, id_product, quantity, price, discount) SELECT s.id_sale, ".$pids[0]." + (s.id_sale % 400), 1 + (s.id_sale % 3), 50 + (s.id_sale % 200), 0 FROM sales s");
$db->query("INSERT INTO sale_products (id_sale, id_product, quantity, price, discount) SELECT s.id_sale, ".$pids[0]." + ((s.id_sale * 7) % 400), 1, 80, 0 FROM sales s WHERE s.id_sale % 2 = 0");
$db->query("INSERT INTO sale_payments (id_sale, payment_method, cordoba, dolar) SELECT id_sale, ELT(1 + (id_sale % 3), 'cash', 'pos', 'transfer'), 300, 0 FROM sales");
$db->query("INSERT INTO tabs (id_table, id_employee, guests, status, opened_at, closed_at, id_admin) SELECT (SELECT MIN(id_table) FROM dining_tables WHERE label LIKE 'ZZPERF%') + (n % 40), $emp, 2, 'paid', DATE_SUB(NOW(), INTERVAL n HOUR), DATE_SUB(NOW(), INTERVAL n HOUR), $adm FROM zz_n WHERE n <= 400");
$db->query("INSERT INTO bills (id_tab, label, status) SELECT id_tab, 'Cuenta 1', 'paid' FROM tabs");
$db->query("INSERT INTO orders_kitchen (id_tab, id_admin, print_status) SELECT id_tab, $adm, 'printed' FROM tabs");
$db->query("INSERT INTO order_items (id_order, id_tab, id_bill, id_product, product_name, quantity, unit_price, stock_snapshot) SELECT o.id_order, o.id_tab, b.id_bill, ".$pids[0]." + (o.id_order % 400), 'ZZPERF item', 1 + (o.id_order % 4), 90, 1 FROM orders_kitchen o JOIN bills b ON b.id_tab = o.id_tab");
$db->query("INSERT INTO audit_log (occurred_at, request_id, id_admin, admin_name, role, action, result, entity_type, entity_id, summary)
	SELECT DATE_SUB(NOW(3), INTERVAL n MINUTE), CONCAT('perf', n), $adm, 'ZZPERF', 'administrador', ELT(1 + (n % 4), 'order.send', 'sale.create', 'order_item.void', 'tab.open'), 'ok', 'order', n, 'ZZPERF fila' FROM zz_n WHERE n <= 10000");
$db->query("INSERT INTO audit_log (occurred_at, request_id, id_admin, admin_name, role, action, result, entity_type, entity_id, summary)
	SELECT DATE_SUB(NOW(3), INTERVAL (n + 10000) MINUTE), CONCAT('perf2_', n), $adm, 'ZZPERF', 'administrador', 'sale.create', 'ok', 'sale', n, 'ZZPERF fila' FROM zz_n WHERE n <= 10000");
$db->query("INSERT INTO audit_log (occurred_at, request_id, id_admin, admin_name, role, action, result, entity_type, entity_id, summary)
	SELECT DATE_SUB(NOW(3), INTERVAL (n + 20000) MINUTE), CONCAT('perf3_', n), $adm, 'ZZPERF', 'administrador', 'tab.open', 'ok', 'tab', n, 'ZZPERF fila' FROM zz_n WHERE n <= 10000");
$db->insert('cash', array('open_date_time' => gmdate('Y-m-d H:i:s', time() - 86400 * 3), 'open_quantity' => '0', 'open_quantity_dollar' => '0', 'open_id_admin' => $adm));
// two open tabs so the floor/kitchen screens have live data
list($tabOpen, $billOpen) = fx_tab('ZZPERF-open');
foreach( array_slice($pids, 0, 12) as $i => $p ){ fx_item($tabOpen, $billOpen, $p, 1 + $i % 3, 90); }
$db->query('SET FOREIGN_KEY_CHECKS = 1');
printf("seeded in %.1fs: %d products, %d sales, %d sale lines, %d order lines, %d audit rows\n", microtime(TRUE) - $t0, fx_count('products'), fx_count('sales'), fx_count('sale_products'), fx_count('order_items'), fx_count('audit_log'));

$S = http_start(1);
$ua = http_login($S[0], $db->get_where('admins', array('id_admin' => $adm))->row()->username, $PASS);
$uw = http_login($S[0], $db->get_where('admins', array('id_admin' => $wtr))->row()->username, $PASS);
t_ok('admin and waiter logged in on the big data set', isset($ua['ckcoco2']) && isset($uw['ckcoco2']));

function timed($label, $call){
	global $BUDGET;
	if( getenv('PERF_ONLY') && !preg_match('#'.getenv('PERF_ONLY').'#', $label) ){ return array(0, ''); }
	$best = NULL; $r = NULL;
	for( $i = 0; $i < 2; $i++ ){   // two runs, keep the faster (the first pays for cold caches)
		$t = microtime(TRUE); $r = $call(); $ms = (microtime(TRUE) - $t) * 1000;
		$best = $best === NULL ? $ms : min($best, $ms);
	}
	printf("      %-46s %6.0f ms  (%s, %d KB)\n", $label, $best, $r[0], strlen($r[1]) / 1024);
	t_ok($label.' under '.$BUDGET.' ms and 200', $best <= $BUDGET && $r[0] === 200, round($best).' ms, status '.$r[0]);
	return $r;
}
$b = $S[0];
$from = date('Y-m-d', strtotime('-120 days')); $to = date('Y-m-d');
echo "-- admin --\n";
timed('GET /panel (dashboard)', function() use ($b, &$ua){ return http_req($b, 'GET', '/panel', NULL, $ua); });
timed('POST /panel/showSalesGraph', function() use ($b, &$ua){ return http_ajax($b, 'POST', '/panel/showSalesGraph', '', $ua); });
timed('POST /panel/showTopSoldGraph', function() use ($b, &$ua){ return http_ajax($b, 'POST', '/panel/showTopSoldGraph', '', $ua); });
timed('POST /panel/showPaymentMethodGraph', function() use ($b, &$ua){ return http_ajax($b, 'POST', '/panel/showPaymentMethodGraph', '', $ua); });
timed('GET /products (500 products)', function() use ($b, &$ua){ return http_req($b, 'GET', '/products', NULL, $ua); });
timed('POST /products/searchProducts (name filter)', function() use ($b, &$ua){ return http_ajax($b, 'POST', '/products/searchProducts', array('barcode' => '', 'name' => 'ZZPERF producto 4', 'type' => 'all'), $ua); });
timed('GET /sales/historial (2,000 sales)', function() use ($b, &$ua){ return http_req($b, 'GET', '/sales/historial', NULL, $ua); });
timed('GET /reports (120 days)', function() use ($b, &$ua, $from, $to){ return http_req($b, 'GET', '/reports?from='.$from.'&to='.$to, NULL, $ua); });
timed('GET /reports (today only)', function() use ($b, &$ua, $to){ return http_req($b, 'GET', '/reports?from='.$to.'&to='.$to, NULL, $ua); });
timed('GET /reports/export ventas CSV (120 days)', function() use ($b, &$ua, $from, $to){ return http_req($b, 'GET', '/reports/export?section=ventas&from='.$from.'&to='.$to, NULL, $ua); });
timed('GET /reports/export productos CSV (120 days)', function() use ($b, &$ua, $from, $to){ return http_req($b, 'GET', '/reports/export?section=productos&from='.$from.'&to='.$to, NULL, $ua); });
timed('GET /sales_report (120 days)', function() use ($b, &$ua){ return http_req($b, 'GET', '/sales_report', NULL, $ua); });
timed('GET /audit (30,000 rows)', function() use ($b, &$ua){ return http_req($b, 'GET', '/audit', NULL, $ua); });
timed('GET /audit?action=sale.create', function() use ($b, &$ua){ return http_req($b, 'GET', '/audit?action=sale.create', NULL, $ua); });
timed('GET /ingredients', function() use ($b, &$ua){ return http_req($b, 'GET', '/ingredients', NULL, $ua); });
timed('GET /services (dish list)', function() use ($b, &$ua){ return http_req($b, 'GET', '/services', NULL, $ua); });
echo "-- waiter --\n";
timed('GET /floor', function() use ($b, &$uw){ return http_req($b, 'GET', '/floor', NULL, $uw); });
timed('GET /floor/state/{area} (polling)', function() use ($b, &$uw, $area){ return http_ajax($b, 'GET', '/floor/state/'.$area->id_area, NULL, $uw); });
timed('GET /kitchen/tab/{open} (menu of 500)', function() use ($b, &$uw, $tabOpen){ return http_req($b, 'GET', '/kitchen/tab/'.$tabOpen, NULL, $uw); });
timed('GET /bills/tab/{open}', function() use ($b, &$uw, $tabOpen){ return http_req($b, 'GET', '/bills/tab/'.$tabOpen, NULL, $uw); });
timed('GET /products/lowStockCount (bell, every page)', function() use ($b, &$uw){ return http_ajax($b, 'GET', '/products/lowStockCount', NULL, $uw); });

echo "-- write path with the big data set --\n";
$pg = http_req($b, 'GET', '/kitchen/tab/'.$tabOpen, NULL, $uw); $tk = http_tk($pg[1]);
$items = json_encode(array(array('id_product' => $pids[1], 'quantity' => 1, 'notes' => '', 'course' => 1, 'modifiers' => array())));
$t = microtime(TRUE);
$r = http_ajax($b, 'POST', '/kitchen/send', array('tk' => $tk, 'rid' => 'perf'.mt_rand(1e6, 9e6), 'id_tab' => $tabOpen, 'id_bill' => 0, 'items' => $items), $uw);
$ms = (microtime(TRUE) - $t) * 1000;
printf("      %-46s %6.0f ms\n", 'POST /kitchen/send', $ms);
t_ok('POST /kitchen/send succeeds under '.$BUDGET.' ms', strpos($r[1], '"success"') !== FALSE && $ms <= $BUDGET, round($ms).' ms '.substr($r[1], 0, 80));

// indexes: the hot queries must not scan the big tables
$plans = array(
	'sales by date' => 'EXPLAIN SELECT id_sale FROM sales WHERE date_time >= DATE_SUB(NOW(), INTERVAL 7 DAY)',
	'open tabs' => 'EXPLAIN SELECT id_tab FROM tabs WHERE status = "open"',
	'order lines of a tab' => 'EXPLAIN SELECT id_order_item FROM order_items WHERE id_tab = '.$tabOpen.' AND status = "active"',
	'audit by entity' => 'EXPLAIN SELECT id FROM audit_log WHERE entity_type = "tab" AND entity_id = "5"',
	'audit by time' => 'EXPLAIN SELECT id FROM audit_log ORDER BY occurred_at DESC LIMIT 50',
	'sale lines of a sale' => 'EXPLAIN SELECT id_sale_product FROM sale_products WHERE id_sale = 100',
);
foreach( $plans as $name => $sql ){
	$row = $db->query($sql)->row();
	t_ok('index used: '.$name, $row && $row->type !== 'ALL', $row ? 'type='.$row->type.' key='.var_export($row->key, TRUE) : 'no plan');
}

$db->query('SET FOREIGN_KEY_CHECKS = 0');
foreach( array('order_item_ingredients', 'order_item_modifiers', 'order_items', 'orders_kitchen', 'bills', 'tabs', 'sale_payments', 'sale_products', 'sales', 'audit_log', 'cash') as $t ){ $db->query('TRUNCATE TABLE `'.$t.'`'); }
$db->query('SET FOREIGN_KEY_CHECKS = 1');
$db->query('DELETE FROM products WHERE name LIKE "ZZPERF%"'); $db->query('DELETE FROM dining_tables WHERE label LIKE "ZZPERF%"');
$db->query('DELETE FROM clients WHERE name_client LIKE "ZZPERF%"'); $db->query('DELETE FROM employees WHERE name LIKE "ZZPERF%"');
fx_reset();
t_done();
