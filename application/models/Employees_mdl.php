<?php if( !defined('BASEPATH') ){ exit(); }

class Employees_mdl extends CI_Model{

	public function __construct(){

		parent::__construct();
		$this->load->model('payments_mdl');
	}

	/** $data may carry id_admin (login to link, NULL = none). Throws Exception (Spanish) and writes nothing on failure. */
	public function save( $data ){

		$link = array_key_exists('id_admin', $data) ? $data['id_admin'] : NULL;
		unset($data['id_admin']);

		$id = $this->tx(function() use ($data, $link){
			$this->db->insert( 'employees', $data );
			$id = $this->db->insert_id();
			if( $link ){
				$this->linkAccount($id, $link);
				$data['id_admin'] = (int) $link;
			}
			$this->audit->change('employee.create', 'employee', $id, NULL, $data, array('summary' => 'Mesero creado: '.(isset($data['name']) ? $data['name'] : '')));
			return $id;
		});

		return sprintf('%03d', $id );
	}

	/** Runs $fn in one transaction; rolls back and rethrows a Spanish message on any failure (duplicate link = friendly text). */
	private function tx($fn){

		$this->db->trans_begin();
		try{
			$out = $fn();
			if( $this->db->trans_status() === FALSE ){ throw new Exception('Ha ocurrido un error guardando los datos'); }
			$this->db->trans_commit();
			return $out;
		}
		catch( Throwable $e ){
			try{ $this->db->trans_rollback(); }catch( Throwable $e2 ){ /* already rolled back */ }
			if( $e instanceof PDOException ){
				throw new Exception( strpos($e->getMessage(), 'uq_employees_admin') !== FALSE || (string) $e->getCode() === '23000'
					? 'Ese usuario ya está vinculado a otro mesero' : 'Ha ocurrido un error guardando los datos' );
			}
			throw $e;
		}
	}

	public function getEmployee( $id_employee ){

		return $this->db->get_where( 'employees', array( 'id_employee' => $id_employee ) )->row();
	}

	/** $data may carry id_admin (login to link, NULL = unlink; key absent = leave as is). Throws Exception (Spanish). */
	public function edit( $id_employee, $data ){

		$link = array_key_exists('id_admin', $data) ? $data['id_admin'] : FALSE;
		unset($data['id_admin']);

		$this->tx(function() use ($id_employee, $data, $link){
			$before = $this->audit->row('employees', 'id_employee', $id_employee);
			$this->db->update('employees',$data,array( 'id_employee' => $id_employee ));
			if( $link !== FALSE ){
				$this->linkAccount($id_employee, $link);
			}
			$this->audit->change('employee.update', 'employee', $id_employee, $before, $this->audit->row('employees', 'id_employee', $id_employee), array('summary' => 'Mesero modificado: '.($before ? $before['name'] : $id_employee)));
		});
	}

	public function delete($id_employee){

		$before = $this->audit->row('employees', 'id_employee', $id_employee);

		$this->db->trans_start();
		$this->db->where('id_employee', $id_employee);
		// a deactivated mesero frees its login so the account can be linked to another mesero
		$this->db->update('employees', array('active' => 0, 'id_admin' => NULL));
		$this->audit->log('employee.deactivate', 'employee', $id_employee, array('summary' => 'Mesero desactivado: '.($before ? $before['name'] : $id_employee),
			'before' => array('active' => 1, 'id_admin' => $before ? $before['id_admin'] : NULL), 'after' => array('active' => 0, 'id_admin' => NULL)));
		$this->db->trans_complete();

		//$this->db->delete( 'employees', array( 'id_employee' => $id_employee ) );
	}

	/**
	 * Ties mesero $id_employee to login $id_admin (NULL = unlink). Call inside the caller's transaction.
	 * The account row is locked FOR UPDATE, so two admins linking the same account at once are serialised;
	 * UNIQUE(employees.id_admin) is the backstop. Throws Exception with a Spanish message.
	 */
	private function linkAccount($id_employee, $id_admin){

		if( $id_admin ){

			$acc = $this->db->query('SELECT id_admin, active FROM admins WHERE id_admin = ? FOR UPDATE', array((int) $id_admin))->row();
			if( !$acc || !(int) $acc->active ){
				throw new Exception('Usuario del sistema inválido');
			}

			$other = $this->db->query('SELECT id_employee, name FROM employees WHERE id_admin = ? AND id_employee <> ? FOR UPDATE', array((int) $id_admin, (int) $id_employee))->row();
			if( $other ){
				throw new Exception('Ese usuario ya está vinculado al mesero '.$other->name);
			}
		}

		$this->db->update('employees', array('id_admin' => $id_admin ? (int) $id_admin : NULL), array('id_employee' => (int) $id_employee));
	}

	/** Active logins that can be linked to mesero $id_employee (not tied to another mesero), plus its current one. */
	public function linkableAccounts( $id_employee = 0 ){

		return $this->db->query('SELECT a.id_admin, a.username, a.name, a.role FROM admins a
			LEFT JOIN employees e ON e.id_admin = a.id_admin AND e.id_employee <> ?
			WHERE a.active = 1 AND e.id_employee IS NULL ORDER BY a.name, a.username', array((int) $id_employee))->result();
	}

	/** The active mesero linked to login $id_admin, or NULL. */
	public function byAccount( $id_admin ){

		if( !$id_admin ){ return NULL; }

		return $this->db->query('SELECT id_employee, name FROM employees WHERE id_admin = ? AND active = 1', array((int) $id_admin))->row();
	}

	/**
	 * Tips of mesero $id_employee for [from, to] (Y-m-d): one row per sale (date, table, bill, sales, tip) and totals.
	 * Same attribution as /reports: a sale belongs to its waiter (sales.id_employee), its tip is sales.tip (C$).
	 */
	public function tips( $id_employee, $from, $to ){

		$rows = $this->db->query('SELECT s.id_sale, s.date_time, s.tip, d.label AS table_label, b.label AS bill_label,
				IFNULL((SELECT ROUND(SUM(sp.quantity * sp.price * (1 - IFNULL(sp.discount, 0) / 100)), 2) FROM sale_products sp WHERE sp.id_sale = s.id_sale), 0) AS ventas
			FROM sales s
			LEFT JOIN bills b ON b.id_bill = s.id_bill
			LEFT JOIN tabs t ON t.id_tab = b.id_tab
			LEFT JOIN dining_tables d ON d.id_table = t.id_table
			WHERE s.id_employee = ? AND s.date_time >= ? AND s.date_time < ? + INTERVAL 1 DAY
			ORDER BY s.date_time DESC, s.id_sale DESC', array((int) $id_employee, $from.' 00:00:00', $to))->result();

		$total = array('sales' => 0, 'tip' => 0, 'ventas' => 0);
		$days = array();
		foreach( $rows as $r ){
			$r->tip = (float) $r->tip; $r->ventas = (float) $r->ventas;
			$d = substr($r->date_time, 0, 10);
			if( !isset($days[$d]) ){ $days[$d] = array('sales' => 0, 'tip' => 0, 'ventas' => 0); }
			$total['sales']++; $total['tip'] += $r->tip; $total['ventas'] += $r->ventas;
			$days[$d]['sales']++; $days[$d]['tip'] += $r->tip; $days[$d]['ventas'] += $r->ventas;
		}

		return array('rows' => $rows, 'total' => $total, 'days' => $days);
	}

	public function getAll(){

		return $this->db->get('employees')->result();
	}

	public function getActiveEmployees(){

		$sql = 'select id_employee, name from employees where active = 1 order by name asc';

		return $this->db->query( $sql )->result();
	}

	public function getSales( $id_employee, $date_start, $date_end ){

		$date_start = date('Y-m-d',strtotime($date_start));
		$date_end = date('Y-m-d',strtotime($date_end));

		// an invoice belongs to this employee's report either as its main Vendedor (legacy behavior,
		// and the fallback attribution for lines with no explicit servicing employee) or because they
		// actually served at least one line on it via sale_products.id_employee
		$sql = 'select distinct S.* from sales S
		left join sale_products SP on SP.id_sale = S.id_sale
		where ( S.id_employee = ? or SP.id_employee = ? ) and
		date(S.date_time) between ? and ?
			order by S.date_time, S.id_sale';

		$data['sales'] = $this->db->query($sql, array( (int) $id_employee, (int) $id_employee, $date_start, $date_end ))->result();

		/*foreach( $data['sales'] as $s ){

			$sql = 'select SP.*,P.barcode,P.name,P.is_service from sale_products SP inner join products P on SP.id_product = P.id_product where SP.id_sale = '.$s->id_sale;

			$products = $this->db->query($sql)->result();

			$sale_total = 0;
			$service_total = 0;

			foreach( $products as $p ){

				if( !$p->is_service )
					$sale_total += $p->price * $p->quantity;
				else
					$service_total += $p->price * $p->quantity;
			}

			$s->sale_total = $sale_total;
			$s->service_total = $service_total;
		}*/

		return $data['sales'];
	}

	public function getSaleDetail( $id_sale, $id_employee = NULL ){

		$data = array(
			'totalSale' => 0,
			'commission' => 0,
			'realProfit' => 0
		);

		$sale_row = $this->db->query("SELECT id_employee, dollar_ex_sell FROM `sales` WHERE id_sale='{$id_sale}';")->row();
		$sale_employee = $sale_row ? $sale_row->id_employee : NULL;

		$sql = "SELECT * FROM `sale_products` WHERE id_sale='{$id_sale}';";
		$products = $this->db->query($sql)->result();

		$total_usd = 0;
		$commission_gross_usd = 0;

		foreach($products as $p){
			$sold = $p->price * $p->quantity;
			$discounted = $sold - ($sold * ($p->discount/100));

			// a line's servicing employee is whoever actually performed it; lines that predate this
			// feature (or product lines, which never carry it) fall back to the invoice's Vendedor
			$effective_employee = $p->id_employee ? $p->id_employee : $sale_employee;

			if(!is_null($p->commission_rate) && ( is_null($id_employee) || $effective_employee == $id_employee )){
				$cr = floatval($p->commission_rate) / 100;

				// commission rate can never exceed 50%, regardless of configured rate
				if($cr > 0.5){
					$cr = 0.5;
				}

				$commission_gross_usd += $discounted * $cr;
			}

			$total_usd += $discounted;

		}

		// córdoba conversion uses this sale's own dollar_ex_sell snapshot — the rate
		// every other córdoba conversion in the app uses (invoices, cash-drawer revenue,
		// receipts), not today's live dollar_exchange rate
		$sell_rate = $sale_row ? floatval($sale_row->dollar_ex_sell) : 0;

		$gross_cordobas = round($total_usd, 2); // prices are C$

		// commission is paid on real profit (net of POS bank-commission / coupon-discount
		// absorption), not the raw gross invoice value — mirrors Cash_mdl::getCashMovements()
		$sale_payments = $this->payments_mdl->getPayment($id_sale);
		$real_profit_ratio = saleRealProfitRatio( $sale_payments, $sell_rate, $gross_cordobas );

		$data['totalSale'] = round( $gross_cordobas, 2 );
		$data['realProfit'] = round( $gross_cordobas * $real_profit_ratio, 2 );
		$data['commission'] = round( $commission_gross_usd * $real_profit_ratio, 2 );

		return $data;
	}
}