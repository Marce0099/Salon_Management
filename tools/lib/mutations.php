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
	// ---- S3 http ----
	array('test' => 'test_http_flow', 'name' => 'send: early duplicate check removed', 'file' => 'application/controllers/Kitchen.php',
		'search' => 'if( $prev ){ $this->json(', 'replace' => 'if( FALSE ){ $this->json('),
	// NOTE: removing the in-transaction duplicate check in Kitchen_mdl::createOrder is an EQUIVALENT mutant over HTTP: identical retries come from one
	// session and CI's database session driver serialises requests of a session with GET_LOCK, so the early controller check always sees the first
	// commit. The check + UNIQUE index remain as defence in depth.
	array('test' => 'test_http_flow', 'name' => 'open_tab: table row not locked', 'file' => 'application/models/Floor_mdl.php',
		'search' => 'SELECT id_table FROM dining_tables WHERE id_table = ? FOR UPDATE', 'replace' => 'SELECT id_table FROM dining_tables WHERE id_table = ?'),
	array('test' => 'test_http_pay', 'name' => 'checkout: no tab/bill locks at all (double payment)', 'file' => 'application/controllers/Sales.php',
		'search' => "\$this->bills_mdl->lockTab(\$bill_ctx['bill']->id_tab);   // same lock order as move/merge/split: tab row, then the tab's bills
				\$locked = \$this->db->query('SELECT status FROM bills WHERE id_bill = ? FOR UPDATE', array(\$id_bill))->row();",
		'replace' => "\$locked = \$this->db->query('SELECT status FROM bills WHERE id_bill = ?', array(\$id_bill))->row();"),
	array('test' => 'test_http_pay', 'name' => 'checkout: stale token answers a page, not JSON', 'file' => 'application/controllers/Sales.php',
		'search' => 'if( $this->input->is_ajax_request() && $this->input->post() && !formSubmited() ){', 'replace' => 'if( FALSE ){'),
	array('test' => 'test_http_pay', 'name' => 'checkout trusts browser-posted prices', 'file' => 'application/controllers/Sales.php',
		'search' => "\$prices[] = (string) \$l['price'];", 'replace' => "\$prices[] = isset(\$_POST['prices'][0]) ? \$_POST['prices'][0] : (string) \$l['price'];"),
	array('test' => 'test_http_flow', 'name' => 'PHP warnings printed into AJAX answers', 'file' => 'index.php',
		'search' => "=== 'xmlhttprequest') ? 0 : 1);", 'replace' => "=== 'xmlhttprequest') ? 1 : 1);"),
	array('test' => 'test_http_pay', 'name' => 'lock order: tab row not locked first (checkout vs merge deadlock)', 'file' => 'application/models/Bills_mdl.php',
		'search' => "\$this->db->query('SELECT id_tab FROM tabs WHERE id_tab = ? FOR UPDATE', array((int) \$id_tab));", 'replace' => ""),
	// ---- reports CSV ----
	array('test' => 'test_reports_csv', 'name' => 'CSV formula cells not neutralised', 'file' => 'application/controllers/Reports.php',
		'search' => 'strpos("=+-@\t\r", $v[0]) !== FALSE && !is_numeric($v)', 'replace' => 'FALSE'),
	array('test' => 'test_reports_csv', 'name' => 'CSV export lacks the admin gate', 'file' => 'application/controllers/Reports.php',
		'search' => 'if( !$this->is_admin() ){', 'replace' => 'if( FALSE ){'),
	array('test' => 'test_reports_csv', 'name' => 'products export capped at the page top 10', 'file' => 'application/controllers/Reports.php',
		'search' => '$this->reports_mdl->products($from, $to) as $p', 'replace' => '$this->reports_mdl->products($from, $to, 10) as $p'),
	array('test' => 'test_reports_csv', 'name' => 'report range drops the last day', 'file' => 'application/models/Reports_mdl.php',
		'search' => "			WHERE DATE(s.date_time) BETWEEN ? AND ?\r\n			ORDER BY s.date_time';", 'replace' => "			WHERE s.date_time BETWEEN ? AND ?\r\n			ORDER BY s.date_time';"),
	array('test' => 'test_reports_csv', 'name' => 'impossible dates reach SQL', 'file' => 'application/controllers/Reports.php',
		'search' => '&& checkdate((int) $p[2], (int) $p[3], (int) $p[1]) && $p[1] >= 2000', 'replace' => ''),
	// ---- waiter tips (S4) ----
	array('test' => 'test_waiter_tips', 'name' => 'link: account already held by another mesero not checked', 'file' => 'application/models/Employees_mdl.php',
		'search' => "			if( \$other ){\r\n				throw new Exception('Ese usuario ya está vinculado al mesero '.\$other->name);\r\n			}", 'replace' => ""),
	array('test' => 'test_waiter_tips', 'name' => 'refused link is not rolled back (half-saved mesero)', 'file' => 'application/models/Employees_mdl.php',
		'search' => "			try{ \$this->db->trans_rollback(); }catch( Throwable \$e2 ){ /* already rolled back */ }", 'replace' => "			\$this->db->trans_commit();"),
	array('test' => 'test_waiter_tips', 'name' => 'deactivating a mesero keeps its account', 'file' => 'application/models/Employees_mdl.php',
		'search' => "\$this->db->update('employees', array('active' => 0, 'id_admin' => NULL));", 'replace' => "\$this->db->update('employees', array('active' => 0));"),
	array('test' => 'test_waiter_tips', 'name' => 'my_tips trusts an id_employee from the URL', 'file' => 'application/controllers/My_tips.php',
		'search' => "\$employee = \$this->employees_mdl->byAccount(\$this->id_admin);", 'replace' => "\$employee = ctype_digit((string) \$this->input->get('id_employee')) ? (object) array('id_employee' => (int) \$this->input->get('id_employee'), 'name' => 'x') : \$this->employees_mdl->byAccount(\$this->id_admin);"),
	array('test' => 'test_waiter_tips', 'name' => 'my_tips drops the last day of the range', 'file' => 'application/models/Employees_mdl.php',
		'search' => "s.date_time < ? + INTERVAL 1 DAY", 'replace' => "s.date_time < ?"),
	array('test' => 'test_waiter_tips', 'name' => 'tips not filtered by waiter', 'file' => 'application/models/Employees_mdl.php',
		'search' => "WHERE s.id_employee = ? AND s.date_time", 'replace' => "WHERE ? > 0 AND s.date_time"),
	// ---- sale packs / bundles (S4) ----
	array('test' => 'test_bundles', 'name' => 'kitchen send ignores the pack (takes no base stock)', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => "		\$this->cur_stock = \$this->stockTargets(\$ids);", 'replace' => "		\$this->cur_stock = array_diff_key(\$this->stockTargets(\$ids), \Products_mdl::stockTargets(\$this->db, \$ids));"),
	array('test' => 'test_bundles', 'name' => 'void restocks 1 unit per pack instead of the snapshot units', 'file' => 'application/models/Kitchen_mdl.php',
		'search' => "array(\$qty * (int) \$item->stock_mult, (int) \$item->stock_product)", 'replace' => "array(\$qty, (int) \$item->stock_product)"),
	array('test' => 'test_bundles', 'name' => 'order pre-check counts packs, not base units', 'file' => 'application/controllers/Kitchen.php',
		'search' => "\$asked[\$sid] = (isset(\$asked[\$sid]) ? \$asked[\$sid] : 0) + \$qty * \$mult;", 'replace' => "\$asked[\$sid] = (isset(\$asked[\$sid]) ? \$asked[\$sid] : 0) + \$qty;"),
	array('test' => 'test_bundles', 'name' => 'free sale / internal use ignore packs', 'file' => 'application/models/Products_mdl.php',
		'search' => "		\$map = self::stockTargets(\$this->db, array_keys(\$qty_by_product));", 'replace' => "		\$map = array();"),
	array('test' => 'test_bundles', 'name' => 'a base of packs may become a pack (two levels)', 'file' => 'application/controllers/Products.php',
		'search' => "		if( \$id && ( \$on || !empty(\$data['is_service']) ) ){", 'replace' => "		if( FALSE ){"),
	array('test' => 'test_bundles', 'name' => 'purchases accept a pack', 'file' => 'application/controllers/Invoices.php',
		'search' => "				if( \$product->bundle_of ){", 'replace' => "				if( FALSE ){"),
	array('test' => 'test_bundles', 'name' => 'a pack can be created with stock of its own', 'file' => 'application/controllers/Products.php',
		'search' => "		\$data['stock'] = 0;\r\n		\$data['stock_alert_threshold'] = NULL;\r\n\r\n		return TRUE;", 'replace' => "		return TRUE;"),
	// ---- per-product kitchen printer (S4) ----
	array('test' => 'test_product_printer', 'name' => 'routing ignores the product printer', 'file' => 'application/libraries/Printing.php',
		'search' => "(\$pp && isset(\$printers[\$pp])) ? \$printers[\$pp]", 'replace' => "(FALSE && isset(\$printers[\$pp])) ? \$printers[\$pp]"),
	array('test' => 'test_product_printer', 'name' => 'dead product printer skips the category printer', 'file' => 'application/libraries/Printing.php',
		'search' => "((\$cp && isset(\$printers[\$cp])) ? \$printers[\$cp] : \$default)", 'replace' => "\$default"),
	array('test' => 'test_product_printer', 'name' => 'product form accepts any printer id', 'file' => 'application/controllers/Products.php',
		'search' => "|| !\$this->db->where(array('id_printer' => (int) \$v, 'role' => 'kitchen', 'active' => 1))->get('printers')->row() ){", 'replace' => "){"),
	// ---- equal-split shares per product in reports (S4, migration 039) ----
	array('test' => 'test_split_report', 'name' => 'share detail cents not distributed (largest remainder)', 'file' => 'application/models/Bills_mdl.php',
		'search' => "for( \$k = 0; \$given < \$cents; \$k++, \$given++ ){ \$alloc[\$order[\$k % count(\$order)]]++; }", 'replace' => ""),
	array('test' => 'test_split_report', 'name' => 'last share does not take the units remainder', 'file' => 'application/models/Bills_mdl.php',
		'search' => "			if( \$last ){", 'replace' => "			if( FALSE ){"),
	array('test' => 'test_split_report', 'name' => 'checkout does not write the share detail', 'file' => 'application/controllers/Sales.php',
		'search' => "if( \$bill_ctx && \$bill_ctx['bill']->parent_bill ){", 'replace' => "if( FALSE ){"),
	array('test' => 'test_split_report', 'name' => 'report ignores the share detail amounts', 'file' => 'application/models/Reports_mdl.php',
		'search' => "SELECT l.id_product, l.quantity, l.amount", 'replace' => "SELECT l.id_product, l.quantity, 0"),
	array('test' => 'test_split_report', 'name' => 'report drops shares without detail', 'file' => 'application/models/Reports_mdl.php',
		'search' => "AND NOT EXISTS (SELECT 1 FROM sale_split_lines l WHERE l.id_sale_product = sp.id_sale_product)", 'replace' => "AND FALSE"),
	// ---- dashboard top sold counts split shares per product ----
	array('test' => 'test_top_sold', 'name' => 'top sold lists the split placeholder as a product', 'file' => 'application/models/Statistics_mdl.php',
		'search' => "WHERE IFNULL(P0.barcode, \"\") <> \"SPLIT-CONSUMO\"", 'replace' => "WHERE 1"),
	array('test' => 'test_top_sold', 'name' => 'top sold ignores the share detail', 'file' => 'application/models/Statistics_mdl.php',
		'search' => "SELECT L.id_product, L.quantity FROM sale_split_lines AS L", 'replace' => "SELECT L.id_product, L.quantity FROM sale_split_lines AS L WHERE FALSE"),

);
