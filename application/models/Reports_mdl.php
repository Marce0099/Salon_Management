<?php if( !defined('BASEPATH') ){ exit(); }

/**
 * Restaurant reports. Prices, tip and IVA are stored in C$ (2 decimals), so every figure is plain C$.
 * "Ventas" = sale lines only; propina and IVA are shown separately; "total" = ventas + propina + IVA.
 */
class Reports_mdl extends CI_Model{

	private function money(){

		return array('cor' => 0.0);
	}

	private function blank(){

		return array('sales' => 0, 'ventas_cor' => 0.0, 'tip_cor' => 0.0, 'iva_cor' => 0.0, 'total_cor' => 0.0);
	}

	private function add(&$acc, $s){

		$acc['sales']++;
		$acc['ventas_cor'] += $s->lines_total;
		$acc['tip_cor']    += $s->tip;
		$acc['iva_cor']    += $s->iva;
		$acc['total_cor']  += $s->lines_total + $s->tip + $s->iva;
	}

	/** One row per sale in the range, with waiter and table names. */
	private function sales($from, $to){

		$sql = 'SELECT s.id_sale, s.date_time, s.tip, s.iva, s.id_bill, s.id_employee,
				e.name AS waiter, d.label AS table_label, a.name AS cashier,
				IFNULL((SELECT ROUND(SUM(sp.quantity * sp.price * (1 - sp.discount / 100)), 2) FROM sale_products sp WHERE sp.id_sale = s.id_sale), 0) AS lines_total
			FROM sales s
			LEFT JOIN employees e ON e.id_employee = s.id_employee
			LEFT JOIN admins a ON a.id_admin = s.id_admin
			LEFT JOIN bills b ON b.id_bill = s.id_bill
			LEFT JOIN tabs t ON t.id_tab = b.id_tab
			LEFT JOIN dining_tables d ON d.id_table = t.id_table
			WHERE DATE(s.date_time) BETWEEN ? AND ?
			ORDER BY s.date_time';

		$rows = $this->db->query($sql, array($from, $to))->result();

		foreach( $rows as $r ){
			$r->lines_total = (float) $r->lines_total; $r->tip = (float) $r->tip; $r->iva = (float) $r->iva;
		}

		return $rows;
	}

	public function shiftOf($datetime){

		$h = (int) date('G', strtotime($datetime));
		return $h < 12 ? 'Mañana (antes de 12:00)' : ( $h < 18 ? 'Tarde (12:00 - 17:59)' : 'Noche (desde 18:00)' );
	}

	/** Everything the reports page needs for [from, to] (Y-m-d). */
	public function report($from, $to){

		$sales = $this->sales($from, $to);

		$summary  = $this->blank();
		$waiters  = array();
		$tables   = array();
		$shifts   = array('Mañana (antes de 12:00)' => $this->blank(), 'Tarde (12:00 - 17:59)' => $this->blank(), 'Noche (desde 18:00)' => $this->blank());

		foreach( $sales as $s ){

			$this->add($summary, $s);

			$w = $s->waiter ?: 'Sin mesero';
			if( !isset($waiters[$w]) ){ $waiters[$w] = $this->blank(); }
			$this->add($waiters[$w], $s);

			$t = $s->table_label ? 'Mesa '.$s->table_label : 'Sin mesa (mostrador)';
			if( !isset($tables[$t]) ){ $tables[$t] = $this->blank(); }
			$this->add($tables[$t], $s);

			$this->add($shifts[$this->shiftOf($s->date_time)], $s);
		}

		$cmp = function($a, $b){ return $b['total_cor'] <=> $a['total_cor']; };
		uasort($waiters, $cmp);
		uasort($tables, $cmp);

		$categories = $this->db->query('SELECT IFNULL(c.name_category, "Sin categoría") AS cat_name, ROUND(SUM(x.qty), 4) AS qty, SUM(x.cor) AS cor
			FROM ('.$this->lineSql().') x
			JOIN products p ON p.id_product = x.id_product
			LEFT JOIN service_category c ON c.id_service_category = p.id_service_category
			GROUP BY cat_name ORDER BY cor DESC', array($from, $to, $from, $to, $from, $to))->result();

		$top = $this->products($from, $to, 10);

		$voided = $this->db->query('SELECT COUNT(*) AS n, IFNULL(SUM(oi.quantity * oi.unit_price), 0) AS cor
			FROM order_items oi JOIN orders_kitchen o ON o.id_order = oi.id_order
			WHERE oi.status = "void" AND DATE(o.created_at) BETWEEN ? AND ?', array($from, $to))->row();

		return array(
			'summary' => $summary, 'waiters' => $waiters, 'tables' => $tables, 'shifts' => $shifts,
			'categories' => $categories, 'top' => $top, 'voided' => $voided, 'tickets' => $this->tickets($from, $to),
		);
	}

	/**
	 * Sold lines in [from, to] as (id_product, qty, cor), for reports by product/category. Equal-split share lines (placeholder
	 * SPLIT-CONSUMO) are replaced by their per-product detail (sale_split_lines, snapshot written at checkout); a share line
	 * without detail (parent bill had no items) stays as the placeholder so category/product totals still add up to the sales.
	 * Takes the (from, to) parameters three times.
	 */
	private function lineSql(){

		return 'SELECT sp.id_product, sp.quantity AS qty, sp.quantity * sp.price * (1 - sp.discount / 100) AS cor
				FROM sale_products sp JOIN sales s ON s.id_sale = sp.id_sale JOIN products p0 ON p0.id_product = sp.id_product
				WHERE DATE(s.date_time) BETWEEN ? AND ? AND IFNULL(p0.barcode, "") <> "SPLIT-CONSUMO"
			UNION ALL
			SELECT l.id_product, l.quantity, l.amount
				FROM sale_split_lines l JOIN sales s ON s.id_sale = l.id_sale
				WHERE DATE(s.date_time) BETWEEN ? AND ?
			UNION ALL
			SELECT sp.id_product, sp.quantity, sp.quantity * sp.price * (1 - sp.discount / 100)
				FROM sale_products sp JOIN sales s ON s.id_sale = sp.id_sale JOIN products p0 ON p0.id_product = sp.id_product
				WHERE DATE(s.date_time) BETWEEN ? AND ? AND p0.barcode = "SPLIT-CONSUMO"
				AND NOT EXISTS (SELECT 1 FROM sale_split_lines l WHERE l.id_sale_product = sp.id_sale_product)';
	}

	/** Products sold in the range, most units first (equal-split shares counted per product); $limit NULL = all. */
	public function products($from, $to, $limit = NULL){

		return $this->db->query('SELECT p.name, IFNULL(c.name_category, "Sin categoría") AS cat_name, ROUND(SUM(x.qty), 4) AS qty, SUM(x.cor) AS cor
			FROM ('.$this->lineSql().') x
			JOIN products p ON p.id_product = x.id_product
			LEFT JOIN service_category c ON c.id_service_category = p.id_service_category
			GROUP BY p.id_product, p.name, cat_name ORDER BY qty DESC, cor DESC'.( $limit ? ' LIMIT '.(int) $limit : '' ), array($from, $to, $from, $to, $from, $to))->result();
	}

	/** Units for display: whole numbers as is, shares of a split up to 2 decimals ("0.33"). */
	public static function qty($q){

		$q = round((float) $q, 2);
		return $q == floor($q) ? (string) (int) $q : rtrim(rtrim(number_format($q, 2, '.', ''), '0'), '.');
	}

	/** One row per sale in the range (CSV detail): ventas/propina/IVA/total, table, waiter, cashier. */
	public function salesDetail($from, $to){

		$rows = $this->sales($from, $to);
		foreach( $rows as $r ){
			$r->shift   = $this->shiftOf($r->date_time);
		}

		return $rows;
	}

	/** Kitchen ticket history for the range (newest first, at most $limit). */
	public function tickets($from, $to, $limit = 300){

		$sql = 'SELECT o.id_order, o.created_at, o.print_status, o.print_error, d.label AS table_label, e.name AS waiter,
				(SELECT COUNT(*) FROM order_items i WHERE i.id_order = o.id_order AND i.status = "active") AS items,
				(SELECT COUNT(*) FROM order_items i WHERE i.id_order = o.id_order AND i.status = "void") AS voids
			FROM orders_kitchen o
			JOIN tabs t ON t.id_tab = o.id_tab
			JOIN dining_tables d ON d.id_table = t.id_table
			LEFT JOIN employees e ON e.id_employee = t.id_employee
			WHERE DATE(o.created_at) BETWEEN ? AND ?
			ORDER BY o.id_order DESC LIMIT '.max(1, (int) $limit);

		return $this->db->query($sql, array($from, $to))->result();
	}

	/** Live restaurant status for the dashboard. */
	public function live($id_admin = NULL){

		$tables = (int) $this->db->where('active', 1)->count_all_results('dining_tables');
		$open   = (int) $this->db->query('SELECT COUNT(DISTINCT t.id_table) AS n FROM tabs t JOIN dining_tables d ON d.id_table = t.id_table AND d.active = 1 WHERE t.status = "open"')->row()->n;

		// $id_admin set = only the tabs opened by that account (waiters)
		$own = $id_admin ? ' AND t.id_admin = '.(int) $id_admin : '';
		$consumption = $this->db->query('SELECT IFNULL(SUM(oi.quantity * oi.unit_price), 0) AS cor FROM order_items oi
			JOIN tabs t ON t.id_tab = oi.id_tab AND t.status = "open"'.$own.' WHERE oi.status = "active"')->row()->cor;

		$reservations = (int) $this->db->query('SELECT COUNT(*) AS n FROM table_reservations WHERE status = "active" AND DATE(start_at) = CURDATE() AND end_at > NOW()')->row()->n;

		return array('tables' => $tables, 'occupied' => $open, 'consumption_cor' => round((float) $consumption, 2), 'reservations' => $reservations);
	}
}
