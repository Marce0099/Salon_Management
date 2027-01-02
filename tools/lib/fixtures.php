<?php
/** Fixtures for the regression scripts. Everything lives in the scratch DB and is prefixed ZZTEST. */

function fx_reset(){

	global $CI;
	$CI->db->query('SET FOREIGN_KEY_CHECKS = 0');
	foreach( array('order_item_ingredients', 'order_item_modifiers', 'order_items', 'orders_kitchen', 'bills', 'tabs', 'table_reservations',
		'sale_payments', 'sale_split_lines', 'sale_products', 'sales', 'ingredient_movements', 'recipe_items', 'ingredients', 'ingredient_packs', 'ingredient_components',
		'cash', 'outcomes', 'audit_log', 'print_jobs') as $t ){
		if( $CI->db->table_exists($t) ){ $CI->db->query('TRUNCATE TABLE `'.$t.'`'); }
	}
	$CI->db->query('DELETE FROM admins WHERE username LIKE "zztest%"');
	$CI->db->query('DELETE FROM dining_tables WHERE label LIKE "ZZTEST%"');
	$CI->db->query('DELETE FROM products WHERE name LIKE "ZZTEST%"');
	$CI->db->query('SET FOREIGN_KEY_CHECKS = 1');
}

function fx_setting($key, $value){

	global $CI;
	$CI->db->where('setting_key', $key)->update('settings', array('setting_value' => (string) $value));
}

function fx_table($label = 'ZZTEST-1'){

	global $CI;
	$area = $CI->db->get('table_areas')->row();
	if( !$area ){ $CI->db->insert('table_areas', array('name' => 'ZZTEST area')); $area = (object) array('id_area' => $CI->db->insert_id()); }
	$CI->db->insert('dining_tables', array('id_area' => $area->id_area, 'label' => $label));
	return (int) $CI->db->insert_id();
}

/** Opens a tab (with its "Cuenta 1" bill) directly; returns array(id_tab, id_bill). */
function fx_tab($label = 'ZZTEST-1'){

	global $CI;
	$CI->db->insert('tabs', array('id_table' => fx_table($label), 'guests' => 2));
	$tab = (int) $CI->db->insert_id();
	$CI->db->insert('bills', array('id_tab' => $tab, 'label' => 'Cuenta 1'));
	return array($tab, (int) $CI->db->insert_id());
}

function fx_product($name = 'ZZTEST dish', $price = 100, $stock = 10, $service = 0){

	global $CI;
	static $n = 0;
	$CI->db->insert('products', array('barcode' => 'ZZTEST'.getmypid().'-'.(++$n), 'name' => $name, 'price_cost_cor' => 0, 'price_sell_cor' => $price,
		'stock' => $stock, 'is_service' => $service, 'active' => 1, 'prints_kitchen' => 1));
	return (int) $CI->db->insert_id();
}

/** Active line on a bill (as if it had been sent to the kitchen). */
function fx_item($tab, $bill, $product, $qty, $price, $name = 'ZZTEST dish'){

	global $CI;
	static $order = 0;
	if( !$order ){
		$CI->db->insert('orders_kitchen', array('id_tab' => $tab));
		$order = (int) $CI->db->insert_id();
	}
	$CI->db->insert('order_items', array('id_order' => $order, 'id_tab' => $tab, 'id_bill' => $bill, 'id_product' => $product,
		'product_name' => $name, 'quantity' => $qty, 'unit_price' => $price, 'stock_snapshot' => 1));
	return (int) $CI->db->insert_id();
}

/** Sum of a bill's parts in integer cents. */
function cents($v){ return (int) round($v * 100); }

function fx_ingredient($name, $stock, $unit = 'g'){

	global $CI;
	static $n = 0;
	$CI->db->insert('ingredients', array('name' => 'ZZTEST '.$name.' '.getmypid().'-'.(++$n), 'unit' => $unit, 'stock' => $stock, 'active' => 1));
	return (int) $CI->db->insert_id();
}

function fx_recipe($product, $ingredient, $qty){

	global $CI;
	$CI->db->insert('recipe_items', array('id_product' => $product, 'id_ingredient' => $ingredient, 'quantity' => $qty));
}

function fx_stock($product){ global $CI; return (int) $CI->db->get_where('products', array('id_product' => $product))->row()->stock; }
function fx_ing_stock($ing){ global $CI; return (float) $CI->db->get_where('ingredients', array('id_ingredient' => $ing))->row()->stock; }
function fx_count($table, $where = array()){ global $CI; return (int) $CI->db->where($where)->count_all_results($table); }

/** A kitchen order line as Kitchen_mdl::createOrder wants it. */
function fx_line($product, $qty, $price = 100, $name = 'ZZTEST dish'){

	return array('id_product' => $product, 'name' => $name, 'quantity' => $qty, 'price' => $price, 'notes' => '', 'course' => 1, 'prints_kitchen' => 1, 'modifiers' => array());
}

/** Admin account of a role (ZZTEST username); returns id_admin. */
function fx_admin($role = 'administrador', $active = 1){

	global $CI;
	static $n = 0;
	$CI->db->insert('admins', array('username' => 'zztest'.getmypid().'_'.(++$n), 'password' => password_hash('x', PASSWORD_BCRYPT), 'role' => $role, 'active' => $active, 'name' => 'ZZTEST '.$role));
	return (int) $CI->db->insert_id();
}
