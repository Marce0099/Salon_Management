<?php
/**
 * Stock / ingredient atomicity regression net: sends, voids, swaps, exact restock, boundaries and PARALLEL sends/voids
 * (real concurrent PHP processes against the scratch DB).
 *
 *   C:\xampp\php\php.exe tools\test_stock.php
 */
$worker = getenv('STOCK_WORKER') !== FALSE && getenv('STOCK_WORKER') !== '' ? getenv('STOCK_WORKER') : NULL;   // env, not argv: CI's URI class parses argv

require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
$CI->load->model('kitchen_mdl');
$K = $CI->kitchen_mdl;

// ---- worker mode (spawned by the parallel tests below): prints the result code and exits ----
if( $worker !== NULL ){
	list($kind, $a1, $a2, $a3) = array_pad(explode(',', $worker), 4, 0);
	while( microtime(TRUE) < (float) getenv('STOCK_START') ){ usleep(200); }   // barrier: all workers fire together
	if( $kind === 'send' ){ echo (int) $K->createOrder((int) $a1, 1, array(fx_line((int) $a2, (int) $a3)), 0); }
	if( $kind === 'void' ){ $r = $K->voidItem((int) $a1, 'ZZTEST parallel', 1, 0, TRUE); echo $r[0] ? 'OK' : 'NO'; }
	exit(0);
}

/** Runs $n workers at the same time and returns their outputs. */
function parallel($spec, $n){

	$procs = array();
	$start = microtime(TRUE) + 2.5 + $n * 0.15;
	for( $i = 0; $i < $n; $i++ ){
		$p = proc_open(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, array_merge(getenv(), array('STOCK_WORKER' => $spec, 'STOCK_START' => (string) $start)));
		$procs[] = array($p, $pipes);
	}
	$out = array();
	foreach( $procs as $pr ){
		$out[] = trim(stream_get_contents($pr[1][1]));
		stream_get_contents($pr[1][2]);
		proc_close($pr[0]);
	}
	return $out;
}

fx_reset();
t_login('administrador', 1, 'ZZTEST admin');

// ===== product stock =====
list($tab, $bill) = fx_tab();
$p = fx_product('ZZTEST beer', 5, 3);
$id = $K->createOrder($tab, 1, array(fx_line($p, 2)), $bill);
t_ok('send 2 of 3 succeeds', $id > 0, "got $id");
t_eq('stock 3 -> 1', 1, fx_stock($p));

$before = fx_count('orders_kitchen');
$r = $K->createOrder($tab, 1, array(fx_line($p, 2)), $bill);
t_eq('asking 2 with 1 left is refused (-1)', -1, $r);
t_eq('refused send leaves stock untouched', 1, fx_stock($p));
t_eq('refused send creates no order batch', $before, fx_count('orders_kitchen'));

$r = $K->createOrder($tab, 1, array(fx_line($p, 1)), $bill);
t_ok('exact remaining stock (1 of 1) succeeds', $r > 0);
t_eq('stock hits exactly 0, never negative', 0, fx_stock($p));
t_eq('asking 1 more at 0 is refused', -1, $K->createOrder($tab, 1, array(fx_line($p, 1)), $bill));

// same product on two lines is checked as ONE total
$p2 = fx_product('ZZTEST wine', 5, 3);
$before = fx_count('order_items');
$r = $K->createOrder($tab, 1, array(fx_line($p2, 2), fx_line($p2, 2)), $bill);
t_eq('two lines of 2 against stock 3 are refused together', -1, $r);
t_eq('...and nothing was written', $before, fx_count('order_items'));
t_eq('...and stock is intact', 3, fx_stock($p2));

// a mixed order where only the LAST line fails must roll everything back (atomic)
$pa = fx_product('ZZTEST a', 5, 5); $pb = fx_product('ZZTEST b', 5, 1);
$r = $K->createOrder($tab, 1, array(fx_line($pa, 2), fx_line($pb, 2)), $bill);
t_eq('order with one short line is refused', -1, $r);
t_eq('the good line did not take stock either (atomic)', 5, fx_stock($pa));

// services never use stock
$svc = fx_product('ZZTEST service dish', 5, 0, 1);
$r = $K->createOrder($tab, 1, array(fx_line($svc, 50)), $bill);
t_ok('service product orders without stock', $r > 0);
t_eq('service stock stays 0', 0, fx_stock($svc));

// ===== void / restock =====
fx_reset(); list($tab, $bill) = fx_tab();
$p = fx_product('ZZTEST void', 5, 10);
$K->createOrder($tab, 1, array(fx_line($p, 4)), $bill);
$item = $CI->db->get('order_items')->row()->id_order_item;
t_eq('stock after send', 6, fx_stock($p));

$r = $K->voidItem($item, 'ZZTEST', 1, 5, TRUE);
t_ok('void more units than the line has is refused', $r[0] === FALSE);
$r = $K->voidItem($item, 'ZZTEST', 1, -1, TRUE);
t_ok('negative void quantity is refused', $r[0] === FALSE);
t_eq('refused voids changed nothing', 6, fx_stock($p));

$r = $K->voidItem($item, 'ZZTEST partial', 1, 1, TRUE);
t_ok('partial void of 1 unit', $r[0] === TRUE, json_encode($r));
t_eq('partial void restocks 1', 7, fx_stock($p));
t_eq('the line shrinks to 3', 3, (int) $CI->db->get_where('order_items', array('id_order_item' => $item))->row()->quantity);
t_eq('a void clone line (1 unit) exists', 1, fx_count('order_items', array('status' => 'void', 'quantity' => 1)));

$r = $K->voidItem($item, 'ZZTEST rest', 1, 0, TRUE);
t_ok('void the rest (qty 0 = whole line)', $r[0] === TRUE);
t_eq('stock back to 10', 10, fx_stock($p));
$r = $K->voidItem($item, 'ZZTEST again', 1, 0, TRUE);
t_ok('voiding an already void line is refused', $r[0] === FALSE);
t_eq('double void does not restock twice', 10, fx_stock($p));

// voiding inside a paid bill: admin allowed, NO restock (the goods were sold); waiter refused
fx_reset(); list($tab, $bill) = fx_tab();
$p = fx_product('ZZTEST paid', 5, 10);
$K->createOrder($tab, 1, array(fx_line($p, 2)), $bill);
$item = $CI->db->get('order_items')->row()->id_order_item;
$CI->db->where('id_bill', $bill)->update('bills', array('status' => 'paid'));
$r = $K->voidItem($item, 'ZZTEST', 2, 0, FALSE);
t_ok('waiter cannot void a collected bill', $r[0] === FALSE);
t_eq('...stock unchanged', 8, fx_stock($p));
$r = $K->voidItem($item, 'ZZTEST', 1, 0, TRUE);
t_ok('admin can void a collected line', $r[0] === TRUE);
t_eq('...but paid goods are NOT restocked', 8, fx_stock($p));

// split bill: nobody voids
fx_reset(); list($tab, $bill) = fx_tab();
$p = fx_product('ZZTEST split', 5, 10);
$K->createOrder($tab, 1, array(fx_line($p, 2)), $bill);
$item = $CI->db->get('order_items')->row()->id_order_item;
$CI->db->where('id_bill', $bill)->update('bills', array('status' => 'split'));
$r = $K->voidItem($item, 'ZZTEST', 1, 0, TRUE);
t_ok('nobody (not even admin) can void inside a split bill', $r[0] === FALSE);
t_eq('...stock unchanged', 8, fx_stock($p));

// ===== replace (swap) =====
fx_reset(); list($tab, $bill) = fx_tab();
$old = fx_product('ZZTEST old', 5, 10); $new = fx_product('ZZTEST new', 7, 2);
$K->createOrder($tab, 1, array(fx_line($old, 3)), $bill);
$item = $CI->db->get('order_items')->row()->id_order_item;
$newP = $CI->db->get_where('products', array('id_product' => $new))->row();
$r = $K->replaceItem($item, 3, $newP, 3, '', 'ZZTEST swap', 1, TRUE);
t_ok('swap to a product without enough stock is refused', $r[0] === FALSE, json_encode($r));
t_eq('...old product stock untouched (atomic)', 7, fx_stock($old));
t_eq('...new product stock untouched', 2, fx_stock($new));
t_eq('...old line still active', 'active', $CI->db->get_where('order_items', array('id_order_item' => $item))->row()->status);
$r = $K->replaceItem($item, 3, $newP, 2, '', 'ZZTEST swap', 1, TRUE);
t_ok('swap 3 old -> 2 new succeeds', $r[0] === TRUE, json_encode($r));
t_eq('old restocked', 10, fx_stock($old));
t_eq('new taken', 0, fx_stock($new));

// ===== ingredients =====
fx_reset(); list($tab, $bill) = fx_tab();
$dish = fx_product('ZZTEST burger', 50, 0, 1);
$meat = fx_ingredient('meat', 1000); $bun = fx_ingredient('bun', 10, 'u');
fx_recipe($dish, $meat, 150); fx_recipe($dish, $bun, 1);
$id = $K->createOrder($tab, 1, array(fx_line($dish, 3)), $bill);
t_ok('recipe dish sends', $id > 0);
t_eq('meat 1000 - 3x150', 550, fx_ing_stock($meat));
t_eq('bun 10 - 3', 7, fx_ing_stock($bun));
$item = $CI->db->get('order_items')->row()->id_order_item;
t_eq('snapshot rows written (one per ingredient)', 2, fx_count('order_item_ingredients', array('id_order_item' => $item)));

// recipe edited AFTER the send: void returns exactly what was taken
$CI->db->where(array('id_product' => $dish, 'id_ingredient' => $meat))->update('recipe_items', array('quantity' => 999));
$K->voidItem($item, 'ZZTEST', 1, 1, TRUE);
t_eq('partial void gives back the SNAPSHOT amount (150, not 999)', 700, fx_ing_stock($meat));
t_eq('bun back 1', 8, fx_ing_stock($bun));
$K->voidItem($item, 'ZZTEST', 1, 0, TRUE);
t_eq('full void: meat fully restored', 1000, fx_ing_stock($meat));
t_eq('full void: bun fully restored', 10, fx_ing_stock($bun));

// short ingredient: -2, nothing changes
$CI->db->where(array('id_product' => $dish, 'id_ingredient' => $meat))->update('recipe_items', array('quantity' => 150));
$CI->db->where('id_ingredient', $meat)->update('ingredients', array('stock' => 299.999));
$before = fx_count('order_items');
$r = $K->createOrder($tab, 1, array(fx_line($dish, 2)), $bill);
t_eq('299.999 g for 2x150 g is refused (-2)', -2, $r);
t_eq('...bun not taken (atomic)', 10, fx_ing_stock($bun));
t_eq('...no lines written', $before, fx_count('order_items'));
$CI->db->where('id_ingredient', $meat)->update('ingredients', array('stock' => 300));
$r = $K->createOrder($tab, 1, array(fx_line($dish, 2)), $bill);
t_ok('exactly 300 g for 2x150 g succeeds (boundary)', $r > 0);
t_eq('...meat is exactly 0', 0, fx_ing_stock($meat));

// two dishes sharing one ingredient are summed
fx_reset(); list($tab, $bill) = fx_tab();
$d1 = fx_product('ZZTEST d1', 5, 0, 1); $d2 = fx_product('ZZTEST d2', 5, 0, 1);
$sauce = fx_ingredient('sauce', 100);
fx_recipe($d1, $sauce, 30); fx_recipe($d2, $sauce, 30);
$r = $K->createOrder($tab, 1, array(fx_line($d1, 2), fx_line($d2, 2)), $bill);
t_eq('shared ingredient: 4x30 > 100? no (120>100) -> refused', -2, $r);
t_eq('...sauce untouched', 100, fx_ing_stock($sauce));

// legacy line (no snapshot) uses the CURRENT recipe
fx_reset(); list($tab, $bill) = fx_tab();
$d = fx_product('ZZTEST legacy', 5, 0, 1); $ing = fx_ingredient('legacy ing', 100);
fx_recipe($d, $ing, 10);
$K->createOrder($tab, 1, array(fx_line($d, 2)), $bill);
$item = $CI->db->get('order_items')->row()->id_order_item;
$CI->db->where('id_order_item', $item)->update('order_items', array('stock_snapshot' => 0));
$CI->db->where('id_order_item', $item)->delete('order_item_ingredients');
$K->voidItem($item, 'ZZTEST', 1, 0, TRUE);
t_eq('legacy void restores by current recipe (2x10)', 100, fx_ing_stock($ing));

// ===== PARALLEL =====
fx_reset(); list($tab, $bill) = fx_tab();
$p = fx_product('ZZTEST race', 5, 5);
$res = parallel('send,'.$tab.','.$p.',1', 12);
$won = count(array_filter($res, function($v){ return (int) $v > 0; }));
$refused = count(array_filter($res, function($v){ return (int) $v === -1; }));
t_eq('12 parallel sends of 1 against stock 5: exactly 5 win', 5, $won);
t_eq('...the other 7 are cleanly refused (-1), none errored/-3', 7, $refused);
t_eq('...stock is exactly 0 (no oversell, no negative)', 0, fx_stock($p));
t_eq('...5 active lines exist', 5, fx_count('order_items', array('status' => 'active', 'id_product' => $p)));

// parallel send on a recipe dish
fx_reset(); list($tab, $bill) = fx_tab();
$d = fx_product('ZZTEST race dish', 5, 0, 1); $ing = fx_ingredient('race ing', 100);
fx_recipe($d, $ing, 30);
$res = parallel('send,'.$tab.','.$d.',1', 8);
$won = count(array_filter($res, function($v){ return (int) $v > 0; }));
t_eq('8 parallel sends of 30 g against 100 g: exactly 3 win', 3, $won);
t_eq('...ingredient left 10 g, never negative', 10, fx_ing_stock($ing));

// parallel void of ONE line: exactly one wins, restocked once
fx_reset(); list($tab, $bill) = fx_tab();
$p = fx_product('ZZTEST race void', 5, 10);
$K->createOrder($tab, 1, array(fx_line($p, 4)), $bill);
$item = $CI->db->get('order_items')->row()->id_order_item;
$res = parallel('void,'.$item, 8);
t_eq('8 parallel voids of the same line: exactly one OK', 1, count(array_filter($res, function($v){ return $v === 'OK'; })));
t_eq('...stock restored exactly once (10)', 10, fx_stock($p));

fx_reset();
t_done();
