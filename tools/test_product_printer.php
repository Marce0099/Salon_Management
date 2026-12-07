<?php
/**
 * S4 per-product kitchen printer (migration 038 products.id_printer) over REAL HTTP on the scratch DB:
 * routing precedence product > category > default (inactive / non-kitchen printers skipped), one comanda per printer on a real
 * send, the ANULADO slip follows the product, product form validation (never trusts a raw post), audit, /printers list.
 *
 *   C:\xampp\php\php.exe tools\test_product_printer.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

fx_reset();
$CI->db->query('TRUNCATE TABLE ci_sessions');
$CI->db->query('SET FOREIGN_KEY_CHECKS = 0');
$CI->db->query('DELETE FROM printers'); $CI->db->query('UPDATE service_category SET id_printer = NULL');
$CI->db->query('SET FOREIGN_KEY_CHECKS = 1');
$CI->db->query('DELETE FROM service_category WHERE name_category LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%"');

// printers on a closed local port: delivery fails at once, but every job records WHICH printer it was routed to
function printer($name, $role = 'kitchen', $active = 1){
	global $CI;
	$CI->db->insert('printers', array('name' => $name, 'role' => $role, 'conn_type' => 'network', 'address' => '127.0.0.1', 'port' => 1, 'active' => $active));
	return (int) $CI->db->insert_id();
}
$KIT = printer('ZZTEST Cocina');            // first active kitchen printer = default
$BAR = printer('ZZTEST Bar');
$OFF = printer('ZZTEST Apagada', 'kitchen', 0);
$REC = printer('ZZTEST Caja', 'receipt');
$CI->db->insert('service_category', array('name_category' => 'ZZTEST Bebidas', 'id_printer' => $BAR)); $cat_bar = (int) $CI->db->insert_id();
$CI->db->insert('service_category', array('name_category' => 'ZZTEST Platos', 'id_printer' => $KIT)); $cat_kit = (int) $CI->db->insert_id();

$set = function($id, $data) use ($CI){ $CI->db->where('id_product', $id)->update('products', $data); };
$plain   = fx_product('ZZTEST plain', 10, 50);                                                   // nothing set -> default
$by_cat  = fx_product('ZZTEST by cat', 10, 50, 1);   $set($by_cat, array('id_service_category' => $cat_bar));
$override= fx_product('ZZTEST override', 10, 50, 1); $set($override, array('id_service_category' => $cat_kit, 'id_printer' => $BAR));
$beer    = fx_product('ZZTEST beer', 10, 50);         $set($beer, array('id_printer' => $BAR));   // stocked product: no category at all
$dead    = fx_product('ZZTEST dead', 10, 50, 1);      $set($dead, array('id_service_category' => $cat_bar, 'id_printer' => $OFF));
$dead2   = fx_product('ZZTEST dead2', 10, 50);        $set($dead2, array('id_printer' => $OFF));
$rec     = fx_product('ZZTEST rec', 10, 50);          $set($rec, array('id_printer' => $REC));

$CI->load->library('printing');
$route = $CI->printing->routeProducts(array($plain, $by_cat, $override, $beer, $dead, $dead2, $rec, 999999));
$to = function($id) use ($route){ return (int) $route[$id]->id_printer; };
t_eq('no printer, no category -> default kitchen', $KIT, $to($plain));
t_eq('category printer used', $BAR, $to($by_cat));
t_eq('product printer OVERRIDES its category', $BAR, $to($override));
t_eq('stocked product (no category) reaches the bar via its own printer', $BAR, $to($beer));
t_eq('inactive product printer -> falls back to the CATEGORY printer', $BAR, $to($dead));
t_eq('inactive product printer, no category -> default', $KIT, $to($dead2));
t_eq('a receipt printer is never used for comandas -> default', $KIT, $to($rec));
t_eq('unknown product -> default', $KIT, $to(999999));

// ================= HTTP =================
$PASS = 'zz-pass-'.mt_rand(1000, 9999);
$sup = fx_admin('super'); $wai = fx_admin('trabajador');
$CI->db->where_in('id_admin', array($sup, $wai))->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$S = http_start(1);
$U = http_login($S[0], $CI->db->get_where('admins', array('id_admin' => $sup))->row()->username, $PASS);
$W = http_login($S[0], $CI->db->get_where('admins', array('id_admin' => $wai))->row()->username, $PASS);
function js($r){ $j = json_decode($r[1], TRUE); return is_array($j) ? $j : array('type' => 'NOT-JSON:'.$r[0], 'message' => substr(strip_tags($r[1]), 0, 120)); }
function pr_of($id){ global $CI; $v = $CI->db->get_where('products', array('id_product' => $id))->row()->id_printer; return $v === NULL ? NULL : (int) $v; }

// sends: one comanda per printer
list($tab, $bill) = fx_tab('ZZTEST-P1');
$CI->db->insert('employees', array('name' => 'ZZTEST mesero', 'active' => 1));
$send = function($items) use ($S, &$W, $tab){
	$page = http_req($S[0], 'GET', '/kitchen/tab/'.$tab, NULL, $W);
	return js(http_ajax($S[0], 'POST', '/kitchen/send', array('tk' => http_tk($page[1]), 'id_tab' => $tab, 'id_bill' => 0, 'rid' => 'zzrid'.mt_rand(1000000, 9999999), 'items' => json_encode($items)), $W));
};
$line = function($id, $q = 1){ return array('id_product' => $id, 'quantity' => $q, 'notes' => '', 'course' => 1, 'modifiers' => array()); };
$j = $send(array($line($plain), $line($beer, 2), $line($override), $line($by_cat)));
t_eq('send with lines for two printers succeeds', 'success', $j['type']);
$id_order = (int) $CI->db->query('SELECT MAX(id_order) n FROM orders_kitchen')->row()->n;
$jobs = $CI->db->query('SELECT id_printer, title, kind FROM print_jobs WHERE ref_type = "order" AND ref_id = ? ORDER BY id_printer', array($id_order))->result();
t_eq('exactly two comandas: kitchen + bar', array($KIT, $BAR), array_map(function($x){ return (int) $x->id_printer; }, $jobs));
$bar_job = $CI->db->query('SELECT payload FROM print_jobs WHERE ref_type = "order" AND ref_id = ? AND id_printer = ?', array($id_order, $BAR))->row();
$kit_job = $CI->db->query('SELECT payload FROM print_jobs WHERE ref_type = "order" AND ref_id = ? AND id_printer = ?', array($id_order, $KIT))->row();
t_ok('bar comanda holds beer + override + by-cat, not plain', $bar_job && strpos($bar_job->payload, 'ZZTEST beer') !== FALSE && strpos($bar_job->payload, 'ZZTEST override') !== FALSE && strpos($bar_job->payload, 'ZZTEST by cat') !== FALSE && strpos($bar_job->payload, 'ZZTEST plain') === FALSE);
t_ok('kitchen comanda holds only plain', $kit_job && strpos($kit_job->payload, 'ZZTEST plain') !== FALSE && strpos($kit_job->payload, 'ZZTEST beer') === FALSE);

// void slip follows the product's printer
$beer_item = $CI->db->get_where('order_items', array('id_order' => $id_order, 'id_product' => $beer))->row();
$page = http_req($S[0], 'GET', '/kitchen/tab/'.$tab, NULL, $W);
$j = js(http_ajax($S[0], 'POST', '/kitchen/void_item', array('tk' => http_tk($page[1]), 'id_order_item' => $beer_item->id_order_item, 'reason' => 'ZZTEST', 'quantity' => 1), $W));
$slip = $CI->db->query('SELECT id_printer FROM print_jobs WHERE ref_type = "void" ORDER BY id_job DESC LIMIT 1')->row();
t_ok('ANULADO slip of the beer goes to the bar', $j['type'] === 'success' && $slip && (int) $slip->id_printer === $BAR, $j['message']);

// product form
$base_post = array('barcode' => '', 'description' => '', 'price_cost' => '0', 'price_sell' => '25', 'id_provider' => '', 'stock_alert_threshold' => '', 'commisssion_rate' => '0', 'prints_kitchen' => '1');
$edit = function($id, $printer) use ($S, &$U, $base_post){
	$post = array_merge($base_post, array('name' => 'ZZTEST plain'));
	if( $printer !== '__absent__' ){ $post['id_printer'] = $printer; }
	return js(http_ajax($S[0], 'POST', '/products/edit/'.$id, $post, $U));
};
$page = http_req($S[0], 'GET', '/products/edit/'.$plain, NULL, $U);
t_ok('form offers active kitchen printers only', strpos($page[1], 'name="id_printer"') !== FALSE && strpos($page[1], '>ZZTEST Bar<') !== FALSE && strpos($page[1], '>ZZTEST Apagada<') === FALSE && strpos($page[1], '>ZZTEST Caja<') === FALSE);
$j = $edit($plain, (string) $BAR);
t_ok('set plain -> bar', $j['type'] === 'success' && pr_of($plain) === $BAR, $j['message']);
$au = $CI->db->query('SELECT after_json FROM audit_log WHERE action = "product.update" ORDER BY id DESC LIMIT 1')->row();
t_ok('...audited (product.update shows id_printer)', $au && preg_match('/"id_printer":"?'.$BAR.'"?/', $au->after_json), $au ? $au->after_json : '');
foreach( array('receipt printer' => (string) $REC, 'inactive printer' => (string) $OFF, 'abc' => 'abc', 'SQL' => '1 OR 1=1', '-1' => '-1', '999999' => '999999') as $label => $v ){
	$j = $edit($plain, $v);
	t_ok('refused: '.$label, $j['type'] === 'error' && pr_of($plain) === $BAR, $j['type'].' '.$j['message']);
}
$r = js(http_ajax($S[0], 'POST', '/products/edit/'.$plain, array_merge($base_post, array('name' => 'ZZTEST plain', 'id_printer' => array($KIT))), $U));
t_ok('refused: array', $r['type'] === 'error' && pr_of($plain) === $BAR);
$j = $edit($plain, '');
t_ok('"Según la categoría" clears it', $j['type'] === 'success' && pr_of($plain) === NULL);
$j = $edit($plain, (string) $BAR);
$j = $edit($plain, '__absent__');
t_ok('a post without the field clears it too (the form always sends it; no stale override)', $j['type'] === 'success' && pr_of($plain) === NULL);
$page = http_req($S[0], 'GET', '/products/register', NULL, $U);
preg_match('/name="tk" value="([a-f0-9]{32})"/', $page[1], $m);
$j = js(http_ajax($S[0], 'POST', '/products/register', array_merge($base_post, array('tk' => $m[1], 'name' => 'ZZTEST new bar', 'stock' => '0', 'id_printer' => (string) $BAR)), $U));
$nb = $CI->db->get_where('products', array('name' => 'ZZTEST new bar'))->row();
t_ok('register with a printer', $j['type'] === 'success' && $nb && (int) $nb->id_printer === $BAR, $j['message']);
$page = http_req($S[0], 'GET', '/products/register', NULL, $U);
preg_match('/name="tk" value="([a-f0-9]{32})"/', $page[1], $m);
$n0 = fx_count('products');
$j = js(http_ajax($S[0], 'POST', '/products/register', array_merge($base_post, array('tk' => $m[1], 'name' => 'ZZTEST bad', 'stock' => '0', 'id_printer' => (string) $REC)), $U));
t_ok('register with a receipt printer refused, nothing created', $j['type'] === 'error' && fx_count('products') === $n0);
$r = http_ajax($S[0], 'POST', '/products/edit/'.$beer, array_merge($base_post, array('name' => 'ZZTEST beer', 'id_printer' => '')), $W);
t_ok('waiter cannot change a product printer', pr_of($beer) === $BAR);

// printer deactivated later: routing falls back, form shows the notice, /printers lists products
$CI->db->where('id_printer', $BAR)->update('printers', array('active' => 0));
$route = $CI->printing->routeProducts(array($beer, $by_cat));
t_ok('bar switched off: beer -> default, by-cat -> default', (int) $route[$beer]->id_printer === $KIT && (int) $route[$by_cat]->id_printer === $KIT);
$page = http_req($S[0], 'GET', '/products/edit/'.$beer, NULL, $U);
t_ok('form explains the assigned printer is no longer active', strpos($page[1], 'ya no está activa') !== FALSE);
$CI->db->where('id_printer', $BAR)->update('printers', array('active' => 1));
$page = http_req($S[0], 'GET', '/printers', NULL, $U);
t_ok('/printers lists the products routed to the bar', strpos($page[1], 'Productos: ') !== FALSE && strpos($page[1], 'ZZTEST beer') !== FALSE);
$CI->db->insert('products', array('barcode' => 'ZZTEST<x>', 'name' => '<script>ZZTEST</script>', 'price_cost_cor' => 0, 'price_sell_cor' => 1, 'stock' => 0, 'is_service' => 0, 'active' => 1, 'id_printer' => $BAR));
$page = http_req($S[0], 'GET', '/printers', NULL, $U);
t_ok('/printers escapes product names', strpos($page[1], '<script>ZZTEST</script>') === FALSE);

http_stop();
$CI->db->query('SET FOREIGN_KEY_CHECKS = 0');
fx_reset();
$CI->db->query('DELETE FROM products WHERE name LIKE "%ZZTEST%"');
$CI->db->query('DELETE FROM service_category WHERE name_category LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM printers');
$CI->db->query('SET FOREIGN_KEY_CHECKS = 1');
t_done();
