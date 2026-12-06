<?php if( !defined('BASEPATH') ){ exit(); }

class Cash_mdl extends CI_Model{

	public function __construct(){

		parent::__construct();
	}

	// A session lives from open_date_time until it is closed, whatever the calendar day
	// (opened 7:00 day 1, closed 2:00 day 2). Only one can be open at a time.
	public function getOpenedCash(){

		return $this->db->query('select * from cash where close_date_time IS NULL order by id_cash desc limit 1')->row();
	}

	// Sales/outcomes of a session = those dated inside [open_date_time, close_date_time or now]
	private function windowSql( $col, $cash ){

		$start = $this->db->escape($cash->open_date_time);
		// closed session: end is EXCLUSIVE, so a sale stamped in the very second of closing/reopening
		// belongs to the next session only (never counted twice)
		$endCond = $cash->close_date_time ? "{$col} < ".$this->db->escape($cash->close_date_time) : "{$col} <= NOW()";

		return "({$col} >= {$start} AND {$endCond})";
	}

	public function windowOutcomesTotal( $cash ){

		$row = $this->db->query('select sum(quantity) t from outcomes where '.$this->windowSql('date_time', $cash))->row();
		return $row ? floatval($row->t) : 0;
	}

	public function getCashMovements( $cash = NULL ){

		if( !$cash )
			$current = $this->getOpenedCash();
		else
			$current = $cash;

		if( !$current )
			return FALSE;

		$data['sales_cash_num'] = 0;
		$data['sales_pos_num'] = 0;
		$data['sales_transfer_num'] = 0;
		$data['sales_cupon_num'] = 0;
		$data['sales_total_cordobas'] = 0;
		$data['sales_total_dollar'] = 0;
		$data['sales_total_pos'] = 0;
		$data['sales_total_transfer'] = 0;
		$data['sales_total_cupon'] = 0;
		$data['sales_total_change_rounding'] = 0;
		$data['sales_num_total'] = 0;

		$win_s = $this->windowSql('s.date_time', $current);
		$query = "SELECT 
		spay.payment_method,
		COUNT(spay.payment_method) frequency
		FROM `sale_payments` spay 
		INNER JOIN sales s on s.id_sale=spay.id_sale
		WHERE {$win_s}
		GROUP BY spay.payment_method;";

		$numSales = $this->db->query( $query )->result();
		foreach($numSales as $pay){
			$data['sales_'. $pay->payment_method .'_num'] += $pay->frequency;
		}

		$data['current'] = $current;

		//sales
		$sales = $this->db->query( 'select * from sales S where '.$this->windowSql('date_time', $current) )->result();

		if( $sales ){

			$data['sales_num_total'] = count($sales);
			//$data['sales_pos_num'] = $this->db->query( 'select count(S.id_sale) as num_sales from sales S where date(date_time) = date('.$date.') and S.pos_paid = 1' )->row('num_sales');
			//$data['sales_cash_num'] = count($sales) - $data['sales_pos_num'];

			foreach( $sales as &$s ){

				$sql = 'select P.is_service,SP.*,S.* from sale_products SP inner join sales S on
				SP.id_sale = S.id_sale
				inner join products P on SP.id_product = P.id_product
				where S.id_sale = '.$s->id_sale;

				$sales_products = $this->db->query($sql)->result();
				$sale_total = 0;

				foreach( $sales_products as $sp ){

					$subtotal = $sp->quantity * $sp->price;

					if( $sp->discount )
						$subtotal -= $subtotal * $sp->discount / 100;

					$sale_total += round($subtotal, 2);
				}

				// tip and IVA are charged on top of the lines (all C$), so the real invoice total includes them
				$sale_total += floatval($s->tip ?? 0) + floatval($s->iva ?? 0);

				$s->sale_total = round($sale_total, 2); // C$

				$sql = "SELECT SPA.* FROM sale_payments SPA WHERE id_sale=";
				$sql .= "'" . $s->id_sale . "'";

				$sales_payment = $this->db->query($sql)->result();

				$_sale_total = round($sale_total, 2); // C$ (prices are stored in C$)

				$cash_cordoba = 0;
				$cash_dolar = 0;
				$has_cash = FALSE;
				$change_cordoba_given = NULL;
				$change_dollar_given = NULL;

				foreach( $sales_payment as $spa){

					if( $spa->payment_method === "cash" ){

						$has_cash = TRUE;
						$cash_cordoba += floatval($spa->cordoba);
						$cash_dolar += floatval($spa->dolar);
						$change_cordoba_given = $spa->change_cordoba_given;
						$change_dollar_given = $spa->change_dollar_given;
						$data['sales_total_change_rounding'] += floatval($spa->change_rounding_cordoba ?? 0);

					}else if( $spa->payment_method === 'cupon' ){

						// tendered amount still covers the invoice; the reported total is net of the coupon's discount rate (real revenue, not tendered)
						$cor = floatval($spa->cordoba ?? 0);
						$discount = floatval($spa->cupon_discount_rate ?? 0);

						$data['sales_total_cupon'] += round($cor * (1 - $discount / 100), 2);
						$_sale_total -= $cor;

					}else if( $spa->payment_method === 'pos' ){

						// bank charges a commission on POS payments; the business absorbs it, so
						// recognized income is net of tax_rate even though the full tendered amount
						// covers the invoice and is what the customer paid
						$cor = floatval($spa->cordoba ?? 0);
						$dol = floatval($spa->dolar ?? 0) * $s->dollar_ex_sell;
						$tendered = $cor + $dol;
						$tax_rate = floatval($spa->tax_rate ?? 0);

						$data['sales_total_pos'] += round($tendered * (1 - $tax_rate / 100), 2);
						$_sale_total -= $tendered;

					}else{
						$cor = $spa->cordoba ?? 0;
						$dol = $spa->dolar ?? 0;
						$dol *= $s->dollar_ex_sell; // $ to C$

						$added = $cor + $dol;
						$data['sales_total_' . $spa->payment_method] += $added;
						$_sale_total -= $added;
					}

				}

				if( $has_cash ){

					$applied = resolveCashApplied( $_sale_total, $cash_cordoba, $cash_dolar, $s->dollar_ex_sell, $change_cordoba_given, $change_dollar_given );

					$data['sales_total_dollar'] += $applied['applied_dollar'];
					$data['sales_total_cordobas'] += $applied['applied_cordoba'];
				}

				/*if( !$s->pos_paid ){

					if( $s->cash_cordobas && !$s->cash_dollar ){

						$st_cor = round( $sale_total * $s->dollar_ex_buy );
						$change = $s->cash_cordobas - $st_cor;
						$data['sales_total_cordobas'] += $s->cash_cordobas - $change;
					}
					else if( $s->cash_dollar && !$s->cash_cordobas ){

						$change = round( $s->cash_dollar * $s->dollar_ex_buy ) - round( $sale_total * $s->dollar_ex_buy );
						$data['sales_total_dollar'] += $s->cash_dollar;

						$data['sales_total_cordobas'] -= $change;
					}
					else{

						$cor = round( $s->cash_dollar * $s->dollar_ex_buy );
						$cor += $s->cash_cordobas;
						$change = $cor - round( $sale_total * $s->dollar_ex_buy );
						$data['sales_total_dollar'] += $s->cash_dollar;
						$data['sales_total_cordobas'] += $s->cash_cordobas - $change;
					}
				}
				else
					$data['sales_total_pos'] += $sale_total * $s->dollar_ex_buy;*/
			}
		}

		$data['sales'] = $sales;

		// salon-era appointment deposits no longer exist; keys kept so cash views/close keep working
		$data['cancelled_deposits'] = array();
		$data['cancelled_deposits_total'] = 0;

		//outcomes
		$data['outcomes'] = $this->db->query('select O.*,A.name from outcomes O inner join admins A on O.id_admin = A.id_admin where '.$this->windowSql('O.date_time', $current))->result();

		$outcomes_total = 0;

		foreach( $data['outcomes'] as $o )
			$outcomes_total += $o->quantity;

		$data['outcomes_total'] = $outcomes_total;

		return $data;
	}

	public function save_open( $data ){

		// only one open session at a time; the named lock serializes concurrent "abrir caja"
		// (the old UNIQUE open_date index no longer exists)
		$lock = $this->db->query('select GET_LOCK("cash_open", 5) l')->row('l');
		if( !$lock ){ throw new Exception('cash open lock busy'); }

		try{
			if( $this->getOpenedCash() ){ throw new Exception('cash already open'); }
			$this->doOpen($data);
		}finally{
			$this->db->query('select RELEASE_LOCK("cash_open")');
		}
	}

	private function doOpen( $data ){

		$this->db->trans_start();
		$this->db->insert( 'cash', $data );
		$id = (int) $this->db->insert_id();
		$this->audit->log('cash.open', 'cash', $id, array(
			'summary' => 'Caja abierta: C$'.$data['open_quantity'].' y $'.$data['open_quantity_dollar'],
			'after' => array('open_quantity' => $data['open_quantity'], 'open_quantity_dollar' => $data['open_quantity_dollar'])
		));
		$this->db->trans_complete();

		if( $this->db->trans_status() === FALSE ){ throw new Exception('cash open failed'); }
	}

	public function save_outcome( $data ){

		$this->db->trans_start();
		$this->db->insert('outcomes',$data);
		$id = (int) $this->db->insert_id();
		$this->audit->log('outcome.create', 'outcome', $id, array(
			'summary' => 'Egreso C$'.$data['quantity'].': '.mb_substr((string) $data['description'], 0, 120, 'UTF-8'),
			'after' => array('quantity' => $data['quantity'], 'description' => $data['description'])
		));
		$this->db->trans_complete();

		if( $this->db->trans_status() === FALSE ){ throw new Exception('outcome failed'); }
	}

	public function save_close( $data ){

		$this->db->trans_start();
		$cash = $this->db->query('select * from cash where close_date_time IS NULL order by id_cash desc limit 1 for update')->row();
		if( !$cash ){ $this->db->trans_complete(); throw new Exception('no open cash'); }
		$this->db->update('cash',$data,array( 'id_cash' => $cash->id_cash ));
		$this->audit->log('cash.close', 'cash', $cash->id_cash, array(
			'summary' => 'Caja cerrada. Contado: C$'.$data['close_user_quantity_cordobas'].' y $'.$data['close_user_quantity_dollar'],
			'before' => array('open_quantity' => $cash->open_quantity, 'open_quantity_dollar' => $cash->open_quantity_dollar),
			'after' => $data
		));
		$this->db->trans_complete();

		if( $this->db->trans_status() === FALSE ){ throw new Exception('cash close failed'); }
	}

	public function getCash($id_cash){

		return $this->db->get_where('cash',array('id_cash'=>$id_cash))->row();
	}
}
