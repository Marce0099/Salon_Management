<?php
/** Known bugs to re-inject (see tools/mutation_check.php). 'search' must occur exactly once in 'file'. */
return array(
	array('test' => 'test_money', 'name' => 'equal split: last part does not take the remainder', 'file' => 'application/models/Bills_mdl.php',
		'search' => '$out[$k] = $last ? $this->q($pt[$k] - $share * ($n - 1)) : $share;', 'replace' => '$out[$k] = $share;'),
	array('test' => 'test_money', 'name' => 'floorShare rounds instead of flooring', 'file' => 'application/models/Bills_mdl.php',
		'search' => 'return floor(round($cor * 100, 0) / $n) / 100;', 'replace' => 'return round($cor / $n, 2);'),
	array('test' => 'test_money', 'name' => 'tip not rounded to the cent', 'file' => 'application/models/Bills_mdl.php',
		'search' => '$tip = $this->q($sub * $rates[\'tip\'] / 100);', 'replace' => '$tip = $sub * $rates[\'tip\'] / 100;'),
	array('test' => 'test_money', 'name' => 'tip ignores tip_enabled', 'file' => 'application/models/Bills_mdl.php',
		'search' => "'tip' => \$tip_on ? (float) \$this->settings_mdl->get('tip_rate', 10) : 0.0,", 'replace' => "'tip' => (float) \$this->settings_mdl->get('tip_rate', 10),"),
	array('test' => 'test_money', 'name' => 'cor_to_usd ignores the snapshot rate', 'file' => 'application/helpers/money_helper.php',
		'search' => 'function cor_to_usd($cor, $rate = null, $decimals = 2){', 'replace' => 'function cor_to_usd($cor, $rate = null, $decimals = 2){ $rate = null;'),
	// ---- stock ----
	array('test' => 'test_stock', 'name' => 'send does not check product stock', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => 'if( $p && !(int) $p->is_service && (int) $p->stock < $qty ){ return -1; }', 'replace' => ''),
	array('test' => 'test_stock', 'name' => 'void restocks goods of a PAID bill', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => "\$restocked = \$item->bill_status !== 'paid';", 'replace' => "\$restocked = TRUE;"),
	array('test' => 'test_stock', 'name' => 'void never restocks product stock', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => 'UPDATE products SET stock = stock + ? WHERE id_product = ? AND is_service = 0', 'replace' => 'UPDATE products SET stock = stock + 0 * ? WHERE id_product = ? AND is_service = 0'),
	array('test' => 'test_stock', 'name' => 'void ignores the exact-restock snapshot', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => 'if( $snap && (int) $snap->stock_snapshot === 1 ){', 'replace' => 'if( FALSE ){'),
	array('test' => 'test_stock', 'name' => 'product rows are not locked (parallel oversell)', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => "WHERE id_product IN ('.implode(',', \$pids).') ORDER BY id_product FOR UPDATE')", 'replace' => "WHERE id_product IN ('.implode(',', \$pids).') ORDER BY id_product')"),
	array('test' => 'test_stock', 'name' => 'ingredient shortage is not checked', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => "round((float) \$locked['ingredients'][\$id]->stock, 3) < round(\$need, 3) ){", 'replace' => "FALSE ){"),
	// ---- cash ----
	array('test' => 'test_cash', 'name' => 'two cash sessions can be open at once', 'file' => 'application/models/Cash_mdl.php',
		'search' => "if( \$this->getOpenedCash() ){ throw new Exception('cash already open'); }", 'replace' => ""),
	array('test' => 'test_cash', 'name' => 'closed session end is inclusive', 'file' => 'application/models/Cash_mdl.php',
		'search' => '"{$col} < ".$this->db->escape($cash->close_date_time)', 'replace' => '"{$col} <= ".$this->db->escape($cash->close_date_time)'),
	array('test' => 'test_cash', 'name' => 'window start is exclusive', 'file' => 'application/models/Cash_mdl.php',
		'search' => 'return "({$col} >= {$start} AND {$endCond})";', 'replace' => 'return "({$col} > {$start} AND {$endCond})";'),
	// ---- roles ----
	array('test' => 'test_roles', 'name' => 'Dollar_exchange gate removed (waiter can change the rate)', 'file' => 'application/controllers/Dollar_exchange.php',
		'search' => 'if( !$this->is_admin() ){', 'replace' => 'if( FALSE ){'),
	array('test' => 'test_roles', 'name' => 'Panel graph gate removed', 'file' => 'application/controllers/Panel.php',
		'search' => 'public function showPaymentMethodGraph(){
			if($_SERVER["REQUEST_METHOD"] !== "POST") exit;
			$this->denyUnlessAdmin();', 'replace' => 'public function showPaymentMethodGraph(){
			if($_SERVER["REQUEST_METHOD"] !== "POST") exit;'),
	array('test' => 'test_roles', 'name' => 'Settings gate removed from save', 'file' => 'application/controllers/Settings.php',
		'search' => 'public function save(){

		if( !$this->is_admin() ){', 'replace' => 'public function save(){

		if( FALSE ){'),
);
