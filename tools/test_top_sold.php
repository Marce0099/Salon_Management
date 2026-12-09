<?php
/**
 * Dashboard "Top sold" chart (Statistics_mdl::getTopSold, all-time): equal-split share lines (placeholder SPLIT-CONSUMO)
 * must be counted per real product through sale_split_lines (migration 039), never as a product of their own; a share
 * without detail is left out. Model-level, on the scratch DB.
 *
 *   C:\xampp\php\php.exe tools\test_top_sold.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';

fx_reset();
$CI->load->model('statistics_mdl');
$PH = (int) $CI->db->get_where('products', array('barcode' => 'SPLIT-CONSUMO'))->row()->id_product;
t_ok('placeholder product SPLIT-CONSUMO exists', $PH > 0);

$A = fx_product('ZZTEST Pizza', 100, 0, 1);
$B = fx_product('ZZTEST Jugo', 30, 50);
$C = fx_product('ZZTEST Pan', 5, 50);
$D = fx_product('ZZTEST Nunca vendido', 5, 50);

function sale_with($lines){   // lines: array(id_product, qty, price)
	global $CI;
	$CI->db->insert('sales', array('date_time' => date('Y-m-d H:i:s'), 'dollar_ex_buy' => 36, 'dollar_ex_sell' => 37, 'tip' => 0, 'iva' => 0));
	$id = (int) $CI->db->insert_id(); $sp = array();
	foreach( $lines as $l ){
		$CI->db->insert('sale_products', array('id_sale' => $id, 'id_product' => $l[0], 'quantity' => $l[1], 'price' => $l[2], 'discount' => 0));
		$sp[] = (int) $CI->db->insert_id();
	}
	return array($id, $sp);
}
function detail($sale, $sp, $product, $qty, $amount){
	global $CI;
	$CI->db->insert('sale_split_lines', array('id_sale' => $sale, 'id_sale_product' => $sp, 'id_bill' => NULL, 'id_product' => $product,
		'product_name' => 'ZZTEST', 'quantity' => $qty, 'amount' => $amount));
}
function top($limit = 10){
	global $CI; $out = array();
	foreach( $CI->statistics_mdl->getTopSold($limit) as $r ){ $out[$r->name] = (float) $r->units_sold; }
	return $out;
}

// normal sales: Pizza 2, Jugo 1 + 1 (two sales, grouped)
sale_with(array(array($A, 2, 100), array($B, 1, 30)));
sale_with(array(array($B, 1, 30)));
// 3 equal-split shares of a bill with Pizza 1 + Jugo 2 + Pan 1 (parent units split 1/3 each, last takes the remainder)
for( $k = 0; $k < 3; $k++ ){
	list($s, $sp) = sale_with(array(array($PH, 1, 45)));
	$last = $k === 2;
	detail($s, $sp[0], $A, $last ? 0.3334 : 0.3333, 33.33);
	detail($s, $sp[0], $B, $last ? 0.6666 : 0.6667, 10);
	detail($s, $sp[0], $C, $last ? 0.3334 : 0.3333, 1.67);
}
// a share without detail (parent had no items): names no product
sale_with(array(array($PH, 1, 12)));

$t = top();
t_ok('placeholder never listed as a product', !isset($t[$CI->db->get_where('products', array('id_product' => $PH))->row()->name]), json_encode($t));
t_eq('Pizza = 2 sold + 1 across the shares', 3.0, $t['ZZTEST Pizza'] ?? NULL);
t_eq('Jugo = 2 sold + 2 across the shares', 4.0, $t['ZZTEST Jugo'] ?? NULL);
t_eq('Pan = only from the shares', 1.0, $t['ZZTEST Pan'] ?? NULL);
t_ok('unsold product absent', !isset($t['ZZTEST Nunca vendido']));
t_eq('ordered by units: Jugo first', 'ZZTEST Jugo', array_keys($t)[0] ?? NULL);
t_eq('limit honoured', 2, count(top(2)));
t_eq('limit 0/garbage cast to int stays a valid query', TRUE, is_array($CI->statistics_mdl->getTopSold('1; DROP TABLE sales')));
t_ok('sales table still there', $CI->db->table_exists('sales'));

// one share only paid so far: fractional units shown rounded to 2 decimals
fx_reset();
$A = fx_product('ZZTEST Pizza', 100, 0, 1);
list($s, $sp) = sale_with(array(array($PH, 1, 33.33)));
detail($s, $sp[0], $A, 0.3333, 33.33);
$t = top();
t_eq('one third of a pizza shown as 0.33', 0.33, $t['ZZTEST Pizza'] ?? NULL);
t_eq('only that product listed', 1, count($t));

// two products with the same name stay separate rows (grouped by id, not name)
$A2 = fx_product('ZZTEST Pizza', 100, 0, 1);
sale_with(array(array($A2, 5, 100)));
$rows = $CI->statistics_mdl->getTopSold(10);
t_eq('same-name products are two rows', 2, count($rows));

fx_reset();
t_done();
