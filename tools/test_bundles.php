<?php
/**
 * S4 "selling packs" (migration 037): a product that is a BUNDLE of another (Six-pack = 6 x Toña) takes its base's stock.
 * Model level (sends, mixed carts, voids, partial voids, swaps, snapshot after the pack changes, paid bills, free sale / internal use
 * stock, PARALLEL sends) and real HTTP (product form validation, order-screen pre-check, purchases, manual stock, pickers).
 *
 *   C:\xampp\php\php.exe tools\test_bundles.php
 */
$worker = getenv('BUNDLE_WORKER') !== FALSE && getenv('BUNDLE_WORKER') !== '' ? getenv('BUNDLE_WORKER') : NULL;

require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
$CI->load->model('kitchen_mdl');
$CI->load->model('products_mdl');
$CI->load->model('bills_mdl');
$K = $CI->kitchen_mdl;
$P = $CI->products_mdl;

if( $worker !== NULL ){
	list($tab, $pid, $qty) = array_map('intval', explode(',', $worker));
	while( microtime(TRUE) < (float) getenv('BUNDLE_START') ){ usleep(200); }
	echo (int) $K->createOrder($tab, 1, array(fx_line($pid, $qty)), 0);
	exit(0);
}

function parallel_specs($specs){
	$procs = array(); $start = microtime(TRUE) + 2.5 + count($specs) * 0.15;
	foreach( $specs as $spec ){
		$p = proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, array_merge(getenv(), array('BUNDLE_WORKER' => $spec, 'BUNDLE_START' => (string) $start)));
		$procs[] = array($p, $pipes);
	}
	$out = array();
	foreach( $procs as $pr ){ $out[] = trim(stream_get_contents($pr[1][1])); stream_get_contents($pr[1][2]); proc_close($pr[0]); }
	return $out;
}

fx_reset();
t_login('administrador', 1, 'ZZTEST admin');

function bundle($base, $units, $name = 'ZZTEST Six-pack', $price = 300){
	global $CI;
	$id = fx_product($name, $price, 0);
	$CI->db->where('id_product', $id)->update('products', array('bundle_of' => $base, 'bundle_units' => $units));
	return $id;
}
function menu_row($id){ global $K; foreach( $K->menu() as $m ){ if( $m->id === (int) $id ){ return $m; } } return NULL; }
function item_of($order){ global $CI; return $CI->db->order_by('id_order_item', 'DESC')->get_where('order_items', array('id_order' => $order))->row(); }

// ================= menu / availability =================
$tona = fx_product('ZZTEST Toña', 55, 20);
$six  = bundle($tona, 6);
$m = menu_row($six);
t_ok('menu: pack is stocked, sk = base, mu = 6, su = 20, available = 3', $m && $m->stocked && $m->sk === $tona && $m->mu === 6 && $m->su === 20 && $m->available === 3 && $m->base === 3, json_encode($m));
$mb = menu_row($tona);
t_ok('menu: plain product sk = itself, mu = 1', $mb->sk === $tona && $mb->mu === 1 && $mb->su === 20);
t_eq('available(): whole packs', 3, $K->available($six));
t_eq('sellableStock(): whole packs', 3, $P->sellableStock($P->getProduct($six)));

// ================= sends =================
list($tab, $bill) = fx_tab('ZZTEST-B1');
$o = $K->createOrder($tab, 1, array(fx_line($six, 2, 300, 'ZZTEST Six-pack')), $bill);
t_ok('send 2 packs succeeds', $o > 0, $o);
t_eq('base 20 -> 8 (2 x 6)', 8, fx_stock($tona));
t_eq('the pack keeps 0 stock of its own', 0, fx_stock($six));
$it = item_of($o);
t_ok('line snapshot: stock_product = base, stock_mult = 6', (int) $it->stock_product === $tona && (int) $it->stock_mult === 6);
$n = fx_count('orders_kitchen');
t_eq('2 more packs (12) with 8 left refused', -1, $K->createOrder($tab, 1, array(fx_line($six, 2)), $bill));
t_ok('...untouched', fx_stock($tona) === 8 && fx_count('orders_kitchen') === $n);
t_eq('mixed order 3 Toña + 1 pack = 9 > 8 refused', -1, $K->createOrder($tab, 1, array(fx_line($tona, 3), fx_line($six, 1)), $bill));
t_eq('...untouched', 8, fx_stock($tona));
$o2 = $K->createOrder($tab, 1, array(fx_line($tona, 2), fx_line($six, 1)), $bill);
t_ok('mixed order 2 Toña + 1 pack = exactly 8 succeeds', $o2 > 0);
t_eq('base hits exactly 0', 0, fx_stock($tona));
$plain = $CI->db->get_where('order_items', array('id_order' => $o2, 'id_product' => $tona))->row();
t_ok('plain line snapshot: itself x 1', (int) $plain->stock_product === $tona && (int) $plain->stock_mult === 1);
t_eq('menu: pack Agotado at 0', 0, menu_row($six)->available);

// ================= voids =================
$r = $K->voidItem($it->id_order_item, 'ZZTEST', 1, 1, TRUE);
t_ok('partial void 1 of 2 packs', $r[0]);
t_eq('base +6', 6, fx_stock($tona));
$clone = $CI->db->query('SELECT * FROM order_items WHERE id_order = ? AND status = "void" ORDER BY id_order_item DESC LIMIT 1', array($o))->row();
t_ok('void clone keeps the snapshot', (int) $clone->stock_product === $tona && (int) $clone->stock_mult === 6);
// the pack definition changes AFTER the send: the void must give back what was really taken (6), not the new 12
$CI->db->where('id_product', $six)->update('products', array('bundle_units' => 12));
$r = $K->voidItem($it->id_order_item, 'ZZTEST', 1, 0, TRUE);
t_ok('void the remaining pack after the pack became 12 units', $r[0]);
t_eq('restocks the 6 it took (snapshot), not 12', 12, fx_stock($tona));
$CI->db->where('id_product', $six)->update('products', array('bundle_units' => 6));

// legacy line (sent before migration 037): restocks its own product x 1
$CI->db->insert('order_items', array('id_order' => $o2, 'id_tab' => $tab, 'id_bill' => $bill, 'id_product' => $tona, 'product_name' => 'legacy', 'quantity' => 2, 'unit_price' => 55, 'stock_snapshot' => 1));
$leg = (int) $CI->db->insert_id();
$K->voidItem($leg, 'ZZTEST', 1, 0, TRUE);
t_eq('legacy line (no snapshot) restocks itself x 1', 14, fx_stock($tona));

// paid bill: no restock (sold)
list($tab2, $bill2) = fx_tab('ZZTEST-B2');
$o3 = $K->createOrder($tab2, 1, array(fx_line($six, 1)), $bill2);
t_eq('send 1 pack: 14 -> 8', 8, fx_stock($tona));
$CI->db->where('id_bill', $bill2)->update('bills', array('status' => 'paid'));
$r = $K->voidItem(item_of($o3)->id_order_item, 'ZZTEST', 1, 0, TRUE);
t_ok('admin voids a pack on a PAID bill: base not restocked', $r[0] && fx_stock($tona) === 8);

// ================= swaps =================
list($tab3, $bill3) = fx_tab('ZZTEST-B3');
$CI->db->where('id_product', $tona)->update('products', array('stock' => 6));
$o4 = $K->createOrder($tab3, 1, array(fx_line($tona, 6)), $bill3);
t_eq('6 Toña sent: base 0', 0, fx_stock($tona));
$six_row = $CI->db->get_where('products', array('id_product' => $six))->row();
$r = $K->replaceItem(item_of($o4)->id_order_item, 0, $six_row, 1, '', 'ZZTEST', 1, TRUE);
t_ok('swap 6 Toña -> 1 pack with base 0 works (the 6 come back first)', $r[0], $r[1]);
t_eq('...base stays 0', 0, fx_stock($tona));
$new_item = $CI->db->query('SELECT * FROM order_items WHERE id_tab = ? AND status = "active"', array($tab3))->row();
$tona_row = $CI->db->get_where('products', array('id_product' => $tona))->row();
$r = $K->replaceItem($new_item->id_order_item, 0, $tona_row, 7, '', 'ZZTEST', 1, TRUE);
t_ok('swap 1 pack -> 7 Toña refused (only 6 come back)', !$r[0]);
t_ok('...untouched: pack line still active, base 0', fx_stock($tona) === 0 && $CI->db->get_where('order_items', array('id_order_item' => $new_item->id_order_item))->row()->status === 'active');

// partial move to another bill keeps the snapshot (void of the moved part restocks the base)
$CI->db->where('id_product', $tona)->update('products', array('stock' => 12));
$o5 = $K->createOrder($tab3, 1, array(fx_line($six, 2)), $bill3);
$b3b = $CI->bills_mdl->create($tab3);
$mv = $CI->bills_mdl->moveItem(item_of($o5)->id_order_item, $b3b, 1);
$moved = $CI->db->query('SELECT * FROM order_items WHERE id_bill = ? AND status = "active"', array($b3b))->row();
t_ok('partial move clones the snapshot', $moved && (int) $moved->stock_product === $tona && (int) $moved->stock_mult === 6, json_encode($mv));
$K->voidItem($moved->id_order_item, 'ZZTEST', 1, 0, TRUE);
t_eq('void of the moved pack restocks 6', 6, fx_stock($tona));

// inactive base: pack unavailable and refused
$CI->db->where('id_product', $tona)->update('products', array('active' => 0));
t_eq('inactive base: pack available 0', 0, menu_row($six)->available);
t_eq('inactive base: send refused', -1, $K->createOrder($tab3, 1, array(fx_line($six, 1)), $bill3));
$CI->db->where('id_product', $tona)->update('products', array('active' => 1));

// ================= free sale / internal use stock (Products_mdl::takeStock) =================
$CI->db->where('id_product', $tona)->update('products', array('stock' => 13));
$CI->db->trans_begin(); $short = $P->takeStock(array($six => 2, $tona => 1)); $CI->db->trans_commit();
t_ok('takeStock: 2 packs + 1 = 13 taken', $short === NULL && fx_stock($tona) === 0);
$CI->db->where('id_product', $tona)->update('products', array('stock' => 11));
$CI->db->trans_begin(); $short = $P->takeStock(array($six => 2)); $CI->db->trans_rollback();
t_ok('takeStock short: names the base "(para Six-pack)", nothing taken', $short && strpos($short->name, 'ZZTEST Toña (para ZZTEST Six-pack)') === 0 && fx_stock($tona) === 11, $short ? $short->name : 'null');
t_eq('sellableStock 11 / 6 = 1', 1, $P->sellableStock($P->getProduct($six)));

// ================= parallel =================
$CI->db->where('id_product', $tona)->update('products', array('stock' => 30));
list($tab4, $bill4) = fx_tab('ZZTEST-B4');
$res = parallel_specs(array_fill(0, 12, $tab4.','.$six.',1'));
$won = count(array_filter($res, function($v){ return (int) $v > 0; }));
t_eq('12 parallel pack sends against 30 units: exactly 5 win', 5, $won);
t_eq('...base exactly 0, never negative', 0, fx_stock($tona));
$CI->db->where('id_product', $tona)->update('products', array('stock' => 20));
$specs = array(); for( $i = 0; $i < 12; $i++ ){ $specs[] = $i % 2 ? $tab4.','.$six.',1' : $tab4.','.$tona.',4'; }
$res = parallel_specs($specs);
$taken = 0; foreach( $res as $i => $v ){ if( (int) $v > 0 ){ $taken += $i % 2 ? 6 : 4; } }
t_ok('12 parallel mixed sends (packs of 6 and 4 units) against 20: stock = 20 - what the winners took, >= 0', fx_stock($tona) === 20 - $taken && fx_stock($tona) >= 0, 'taken '.$taken.' stock '.fx_stock($tona).' '.implode(',', $res));
$snap = (int) $CI->db->query('SELECT IFNULL(SUM(quantity * stock_mult), 0) n FROM order_items WHERE id_tab = ? AND status = "active" AND stock_product = ?', array($tab4, $tona))->row()->n;
t_eq('...and the line snapshots add up to everything taken (30 + that)', 30 + $taken, $snap);

// ================= HTTP: product form, order screen, purchases, pickers =================
require __DIR__.'/lib/http.php';
$PASS = 'zz-pass-'.mt_rand(1000, 9999);
$CI->db->query('TRUNCATE TABLE ci_sessions');
$sup = fx_admin('super'); $wai = fx_admin('trabajador');
$CI->db->where_in('id_admin', array($sup, $wai))->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$S = http_start(1);
$U = http_login($S[0], $CI->db->get_where('admins', array('id_admin' => $sup))->row()->username, $PASS);
$W = http_login($S[0], $CI->db->get_where('admins', array('id_admin' => $wai))->row()->username, $PASS);
function tk_of($html){ return preg_match('/name="tk" value="([a-f0-9]{32})"/', $html, $m) || preg_match('/tk["\']?\s*[:=]\s*["\']([a-f0-9]{32})/', $html, $m) || preg_match('/value="([a-f0-9]{32})"/', $html, $m) ? $m[1] : NULL; }
function js($r){ $j = json_decode($r[1], TRUE); return is_array($j) ? $j : array('type' => 'NOT-JSON:'.$r[0], 'message' => substr(strip_tags($r[1]), 0, 120)); }
$base_post = array('barcode' => '', 'description' => '', 'price_cost' => '0', 'price_sell' => '250', 'stock' => '0', 'id_provider' => '', 'stock_alert_threshold' => '', 'commisssion_rate' => '0');
$reg = function($extra) use ($S, &$U, $base_post){
	$page = http_req($S[0], 'GET', '/products/register', NULL, $U);
	return js(http_ajax($S[0], 'POST', '/products/register', array_merge($base_post, array('tk' => tk_of($page[1])), $extra), $U));
};
$edit = function($id, $extra) use ($S, &$U, $base_post){
	$b = $base_post; unset($b['stock']);
	return js(http_ajax($S[0], 'POST', '/products/edit/'.$id, array_merge($b, $extra), $U));
};
$CI->db->where('id_product', $tona)->update('products', array('stock' => 24));

$page = http_req($S[0], 'GET', '/products/register', NULL, $U);
t_ok('form shows the pack section with the base product listed', strpos($page[1], 'id="is_bundle"') !== FALSE && strpos($page[1], 'value="'.(int) $tona.'"') !== FALSE);
t_ok('a pack is not offered as a base (one level)', !preg_match('/<option value="'.(int) $six.'"[^>]*>[^<]*\(stock/', $page[1]));
$j = $reg(array('name' => 'ZZTEST Caja 24', 'is_bundle' => '1', 'bundle_base' => (string) $tona, 'bundle_qty' => '24', 'stock' => '50', 'stock_alert_threshold' => '5',
	'pack_names' => array('Caja'), 'pack_units' => array('2'), 'pack_costs' => array(''), 'pack_barcodes' => array(''), 'pack_ids' => array('')));
t_eq('create a 24-pack via the form', 'success', $j['type']);
$c24 = $CI->db->get_where('products', array('name' => 'ZZTEST Caja 24'))->row();
t_ok('...bundle_of/units saved; stock forced 0, alert NULL, no purchase presentations', $c24 && (int) $c24->bundle_of === $tona && (int) $c24->bundle_units === 24 && (int) $c24->stock === 0 && $c24->stock_alert_threshold === NULL && fx_count('product_packs', array('id_product' => $c24->id_product)) === 0);
foreach( array(
	array('units 1', array('bundle_base' => (string) $tona, 'bundle_qty' => '1')),
	array('units 1001', array('bundle_base' => (string) $tona, 'bundle_qty' => '1001')),
	array('units abc', array('bundle_base' => (string) $tona, 'bundle_qty' => 'abc')),
	array('units 2.5', array('bundle_base' => (string) $tona, 'bundle_qty' => '2.5')),
	array('no base', array('bundle_base' => '', 'bundle_qty' => '6')),
	array('base = another pack', array('bundle_base' => (string) $six, 'bundle_qty' => '2')),
	array('base = SQL', array('bundle_base' => '1 OR 1=1', 'bundle_qty' => '6')),
	array('base = array', array('bundle_base' => array($tona), 'bundle_qty' => '6')),
	array('base = 999999', array('bundle_base' => '999999', 'bundle_qty' => '6')),
	array('pack that is a dish', array('bundle_base' => (string) $tona, 'bundle_qty' => '6', 'is_service' => '1')),
) as $case ){
	$n0 = fx_count('products');
	$j = $reg(array_merge(array('name' => 'ZZTEST bad '.$case[0], 'is_bundle' => '1'), $case[1]));
	t_ok('create refused: '.$case[0], $j['type'] === 'error' && fx_count('products') === $n0, $j['type'].' '.$j['message']);
}
$dish = fx_product('ZZTEST dish', 100, 0, 1);
$j = $reg(array('name' => 'ZZTEST bad dish base', 'is_bundle' => '1', 'bundle_base' => (string) $dish, 'bundle_qty' => '2'));
t_eq('base = a dish refused', 'error', $j['type']);
$off = fx_product('ZZTEST off', 10, 5); $CI->db->where('id_product', $off)->update('products', array('active' => 0));
$j = $reg(array('name' => 'ZZTEST bad off base', 'is_bundle' => '1', 'bundle_base' => (string) $off, 'bundle_qty' => '2'));
t_eq('base = inactive product refused', 'error', $j['type']);
$j = $reg(array('name' => 'ZZTEST raw', 'bundle_of' => (string) $tona, 'bundle_units' => '6'));
$raw = $CI->db->get_where('products', array('name' => 'ZZTEST raw'))->row();
t_ok('raw bundle_of / bundle_units posted without the checkbox are ignored', $raw && $raw->bundle_of === NULL && $raw->bundle_units === NULL);

$j = $edit($tona, array('name' => 'ZZTEST Toña', 'is_bundle' => '1', 'bundle_base' => (string) $raw->id_product, 'bundle_qty' => '2'));
t_ok('a base of packs cannot become a pack', $j['type'] === 'error' && strpos($j['message'], 'base del paquete') !== FALSE, $j['message']);
$j = $edit($tona, array('name' => 'ZZTEST Toña', 'is_service' => '1'));
t_ok('a base of packs cannot become a dish', $j['type'] === 'error' && $CI->db->get_where('products', array('id_product' => $tona))->row()->is_service == 0, $j['message']);
$j = $edit($c24->id_product, array('name' => 'ZZTEST Caja 24', 'is_bundle' => '1', 'bundle_base' => (string) $c24->id_product, 'bundle_qty' => '24'));
t_eq('a pack of itself refused', 'error', $j['type']);
$stocked = fx_product('ZZTEST has stock', 10, 7);
$j = $edit($stocked, array('name' => 'ZZTEST has stock', 'is_bundle' => '1', 'bundle_base' => (string) $tona, 'bundle_qty' => '2'));
t_ok('a product with stock cannot become a pack (nothing stranded)', $j['type'] === 'error' && strpos($j['message'], '7 en stock') !== FALSE, $j['message']);
$j = $edit($c24->id_product, array('name' => 'ZZTEST Caja 24', 'is_bundle' => '1', 'bundle_base' => (string) $tona, 'bundle_qty' => '12'));
t_ok('edit a pack: units 24 -> 12', $j['type'] === 'success' && (int) $CI->db->get_where('products', array('id_product' => $c24->id_product))->row()->bundle_units === 12);
$j = $edit($c24->id_product, array('name' => 'ZZTEST Caja 24'));
t_ok('unchecking turns it back into a plain product', $j['type'] === 'success' && $CI->db->get_where('products', array('id_product' => $c24->id_product))->row()->bundle_of === NULL);
$r = http_ajax($S[0], 'POST', '/products/register', array_merge($base_post, array('tk' => 'x', 'name' => 'ZZTEST waiter pack', 'is_bundle' => '1', 'bundle_base' => (string) $tona, 'bundle_qty' => '6')), $W);
t_ok('waiter cannot create products/packs', fx_count('products', array('name' => 'ZZTEST waiter pack')) === 0);

// manual stock and purchases refuse packs
$j = js(http_ajax($S[0], 'POST', '/products/addStock', array('id_product' => $six, 'quantity' => '10'), $U));
t_ok('manual stock adjust on a pack refused', $j['type'] !== 'success' && fx_stock($six) === 0, $j['message']);
$page = http_req($S[0], 'GET', '/invoices/quick', NULL, $U);
$j = js(http_ajax($S[0], 'POST', '/invoices/save', array('tk' => tk_of($page[1]), 'invoice_no' => 'ZZTEST-'.mt_rand(1000, 9999), 'id_provider' => '', 'date_time' => date('d/m/Y'),
	'id_products' => array($six), 'quantities' => array('2'), 'prices_cost' => array(''), 'prices_sell' => array('300'), 'id_packs' => array(''), 'quick' => '1'), $U));
t_ok('purchase of a pack refused (buy the base)', $j['type'] === 'error' && strpos($j['message'], 'paquete de venta') !== FALSE && fx_stock($six) === 0, $j['message']);
$CI->db->where('id_product', $six)->update('products', array('barcode' => 'ZZTESTSIX'));
$j = js(http_ajax($S[0], 'POST', '/products/scan', array('code' => 'ZZTESTSIX'), $U));
t_ok('scanning a pack barcode at receiving finds nothing', empty($j['product']), json_encode($j));
$j = json_decode(http_ajax($S[0], 'POST', '/products/searchProducts', array('name' => 'ZZTEST Six', 'barcode' => '', 'type' => 'products'), $U)[1], TRUE);
t_ok('receiving / count picker excludes packs', is_array($j) && !preg_match('/Six-pack/', json_encode($j)), substr(json_encode($j), 0, 120));
$j = http_ajax($S[0], 'POST', '/products/searchAvailableProducts', array('name' => 'ZZTEST Six', 'barcode' => '', 'type' => 'all'), $U);
t_ok('free-sale search offers the pack while the base covers it', strpos($j[1], 'ZZTEST Six-pack') !== FALSE);
$CI->db->where('id_product', $tona)->update('products', array('stock' => 5));
$j = http_ajax($S[0], 'POST', '/products/searchAvailableProducts', array('name' => 'ZZTEST Six', 'barcode' => '', 'type' => 'all'), $U);
t_ok('...and hides it when the base is short (5 < 6)', strpos($j[1], 'ZZTEST Six-pack') === FALSE);
$CI->db->where('id_product', $six)->update('products', array('stock_alert_threshold' => 5));
$lc = $CI->products_mdl->getLowStockCount(); $ll = json_encode($CI->products_mdl->getLowStockProducts());
t_ok('low-stock bell ignores packs', strpos($ll, 'ZZTEST Six-pack') === FALSE);
$r = http_req($S[0], 'GET', '/products?name=ZZTEST', NULL, $U);
t_ok('products list shows "Paquete 6 x base"', strpos($r[1], 'Paquete</span> <small>6 x ZZTEST Toña') !== FALSE);
$j = js(http_ajax($S[0], 'POST', '/products/validateQuantities', array('id_products' => array($six), 'quantities' => array('1')), $U));
t_eq('sale-form quantity check: 1 pack with 5 units refused', 'error', $j['type']);

// order screen (waiter): pre-check sums units per base across lines
$CI->db->where('id_product', $tona)->update('products', array('stock' => 10));
list($tab5, $bill5) = fx_tab('ZZTEST-B5');
$page = http_req($S[0], 'GET', '/kitchen/tab/'.$tab5, NULL, $W);
t_ok('order screen menu carries sk/mu/su for the pack', preg_match('/"id":'.(int) $six.',[^}]*"sk":'.(int) $tona.',"mu":6,"su":10/', $page[1]) === 1);
$send = function($items) use ($S, &$W, $tab5){
	$page = http_req($S[0], 'GET', '/kitchen/tab/'.$tab5, NULL, $W);
	return js(http_ajax($S[0], 'POST', '/kitchen/send', array('tk' => http_tk($page[1]), 'id_tab' => $tab5, 'id_bill' => 0, 'rid' => 'zzrid'.mt_rand(1000000, 9999999), 'items' => json_encode($items)), $W));
};
$line = function($id, $q){ return array('id_product' => $id, 'quantity' => $q, 'notes' => '', 'course' => 1, 'modifiers' => array()); };
$j = $send(array($line($tona, 5), $line($six, 1)));
t_ok('waiter: 5 Toña + 1 pack (11 > 10) refused with the base explanation + fresh availability', $j['type'] === 'error' && strpos($j['message'], 'necesita 11 unidades') !== FALSE && isset($j['stock'][$six]['su']) && fx_stock($tona) === 10, $j['message']);
$j = $send(array($line($tona, 4), $line($six, 1)));
t_ok('waiter: 4 Toña + 1 pack (10) sent', $j['type'] === 'success' && fx_stock($tona) === 0, $j['message']);
$j = $send(array($line($six, 1)));
t_ok('waiter: pack with base 0 refused', $j['type'] === 'error' && fx_stock($tona) === 0);

http_stop();
fx_reset();
$CI->db->query('DELETE FROM product_packs WHERE id_product NOT IN (SELECT id_product FROM products)');
t_done();
