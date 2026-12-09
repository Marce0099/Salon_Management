<?php if( !defined('BASEPATH') ){ exit(); }

/**
 * Floating bills of a tab: create, rename, move items (whole or partial quantity), merge, equal split.
 * Money: subtotal = sum(qty*unit_price) of active lines (or amount_override for equal-split children);
 * tip and IVA come from settings and are ADDED on top of the subtotal (tip_rate % if tip_enabled, tax_rate_iva %).
 * Every mutating method runs in a transaction and re-validates state, so concurrent waiters can't corrupt a bill.
 */
class Bills_mdl extends CI_Model{

	public function get($id_bill){

		return $this->db->where('id_bill', (int) $id_bill)->get('bills')->row();
	}

	public function forTab($id_tab){

		return $this->db->where('id_tab', (int) $id_tab)->where_in('status', array('open', 'split', 'paid'))->order_by('id_bill')->get('bills')->result();
	}

	/** Open (editable) bills that are not equal-split children being paid separately... i.e. where new items may go. */
	public function openBills($id_tab){

		return $this->db->where('id_tab', (int) $id_tab)->where('status', 'open')->where('parent_bill IS NULL', NULL, FALSE)->order_by('id_bill')->get('bills')->result();
	}

	public function nextLabel($id_tab){

		$n = $this->db->where('id_tab', (int) $id_tab)->where('parent_bill IS NULL', NULL, FALSE)->count_all_results('bills') + 1;
		do{
			$label = 'Cuenta '.$n++;
			$taken = $this->db->where('id_tab', (int) $id_tab)->where('label', $label)->count_all_results('bills') > 0;
		} while( $taken );

		return $label;
	}

	public function create($id_tab, $label = ''){

		$label = trim($label) !== '' ? trim($label) : $this->nextLabel($id_tab);
		$this->db->insert('bills', array('id_tab' => (int) $id_tab, 'label' => $label));
		$id = (int) $this->db->insert_id();
		$this->audit->log('bill.create', 'bill', $id, array('tab' => $id_tab, 'bill' => $id, 'summary' => 'Cuenta creada: '.$label, 'after' => array('label' => $label)));
		return $id;
	}

	public function rename($id_bill, $label){

		$before = $this->get($id_bill);
		$this->db->trans_start();
		$this->db->where('id_bill', (int) $id_bill)->update('bills', array('label' => $label));
		$this->audit->log('bill.rename', 'bill', $id_bill, array('tab' => $before ? $before->id_tab : NULL, 'bill' => $id_bill,
			'summary' => 'Cuenta renombrada: '.($before ? $before->label : '').' a '.$label,
			'before' => array('label' => $before ? $before->label : NULL), 'after' => array('label' => $label)));
		$this->db->trans_complete();
	}

	public function items($id_bill){

		$this->load->model('modifiers_mdl');

		return $this->modifiers_mdl->attachTexts($this->db->where('id_bill', (int) $id_bill)->where('status', 'active')->order_by('id_order_item')->get('order_items')->result());
	}

	/** Amount snapped to exact córdoba cents (money is stored in C$ with 2 decimals). */
	private function q($cor){
		return round($cor, 2);
	}

	/** Equal share (floor to C$ cents) of a C$ amount among $n parts. */
	private function floorShare($cor, $n){
		return floor(round($cor * 100, 0) / $n) / 100;
	}

	public function rates(){

		$this->load->model('settings_mdl');
		$tip_on = $this->settings_mdl->get('tip_enabled', '1') === '1';

		return array(
			'tip' => $tip_on ? (float) $this->settings_mdl->get('tip_rate', 10) : 0.0,
			'iva' => (float) $this->settings_mdl->get('tax_rate_iva', 0),
		);
	}

	public function totals($bill, $rates = NULL){

		$rates = $rates ?: $this->rates();

		if( $bill->parent_bill ){
			return $this->childTotals($bill, $rates);
		}

		if( $bill->amount_override !== NULL ){
			$sub = (float) $bill->amount_override;
		}
		else{
			$row = $this->db->query('SELECT IFNULL(SUM(quantity * unit_price),0) AS s FROM order_items WHERE id_bill = ? AND status = "active"', array((int) $bill->id_bill))->row();
			$sub = (float) $row->s;
		}

		$sub = $this->q($sub);
		$tip = $this->q($sub * $rates['tip'] / 100);
		$iva = $this->q($sub * $rates['iva'] / 100);

		return array('subtotal' => $sub, 'tip' => $tip, 'iva' => $iva, 'total' => $this->q($sub + $tip + $iva));
	}

	/**
	 * Share of an equal split: every component (subtotal, tip, IVA) of the parent's totals is divided with the same rule
	 * (floor to cents for all but the last part, the last part takes the remainder) so the parts always add up to the parent to the cent.
	 */
	private function childTotals($bill, $rates){

		$parent = $this->get($bill->parent_bill);
		$pt     = $this->totals($parent, $rates);
		$ids    = array_map(function($r){ return (int) $r->id_bill; }, $this->db->select('id_bill')->where('parent_bill', (int) $parent->id_bill)->order_by('id_bill')->get('bills')->result());
		$n      = max(1, count($ids));
		$pos    = array_search((int) $bill->id_bill, $ids, TRUE);
		$last   = ($pos === $n - 1);

		$out = array();
		foreach( array('subtotal', 'tip', 'iva') as $k ){
			$share = $this->floorShare($pt[$k], $n);
			$out[$k] = $last ? $this->q($pt[$k] - $share * ($n - 1)) : $share;
		}
		$out['total'] = $this->q($out['subtotal'] + $out['tip'] + $out['iva']);

		return $out;
	}

	/** id of the internal placeholder product that carries an equal-split share as a single sale line. */
	public function splitProduct(){

		return $this->db->where('barcode', 'SPLIT-CONSUMO')->get('products')->row();
	}

	/**
	 * Sale lines a bill turns into. Normal bill: its active items grouped per product (price = weighted average, exact when
	 * a product has a single price). Equal-split share: one line of the placeholder product, qty 1, price = the share subtotal.
	 * Same order for the form prefill and for the server-side rebuild at payment time.
	 */
	public function checkoutLines($bill, $rates = NULL){

		if( $bill->parent_bill ){

			$ph = $this->splitProduct();
			$t  = $this->totals($bill, $rates);

			return $ph ? array(array(
				'id_product' => (int) $ph->id_product, 'name' => $ph->name.' · '.$bill->label, 'barcode' => '', 'is_service' => 1,
				'commisssion_rate' => NULL, 'quantity' => 1, 'price' => $t['subtotal'],
			)) : array();
		}

		$rows = $this->db->query('SELECT oi.id_product, p.name, p.barcode, p.is_service, p.commisssion_rate,
				SUM(oi.quantity) AS q, SUM(oi.quantity * oi.unit_price) AS amt
			FROM order_items oi JOIN products p ON p.id_product = oi.id_product
			WHERE oi.id_bill = ? AND oi.status = "active"
			GROUP BY oi.id_product, p.name, p.barcode, p.is_service, p.commisssion_rate
			ORDER BY MIN(oi.id_order_item)', array((int) $bill->id_bill))->result();

		// modifiers per product for the receipt: "Sin queso x2, Término medio x1" (units of that product carrying each modifier)
		$texts = array();
		$mrows = $this->db->query('SELECT oi.id_product, d.name, SUM(oi.quantity) AS n FROM order_items oi
			JOIN (SELECT DISTINCT id_order_item, id_modifier, name FROM order_item_modifiers) d ON d.id_order_item = oi.id_order_item
			WHERE oi.id_bill = ? AND oi.status = "active" GROUP BY oi.id_product, d.id_modifier, d.name ORDER BY d.name', array((int) $bill->id_bill))->result();
		foreach( $mrows as $m ){ $texts[(int) $m->id_product][] = $m->name.' x'.(int) $m->n; }

		$out = array();
		foreach( $rows as $r ){
			$out[] = array(
				'id_product' => (int) $r->id_product, 'name' => $r->name, 'barcode' => (string) $r->barcode, 'is_service' => (int) $r->is_service,
				'commisssion_rate' => $r->commisssion_rate, 'quantity' => (int) $r->q, 'price' => round((float) $r->amt / (int) $r->q, 2),
				'mods_text' => isset($texts[(int) $r->id_product]) ? mb_substr(implode(', ', $texts[(int) $r->id_product]), 0, 255, 'UTF-8') : '',
			);
		}
		return $out;
	}

	/**
	 * Per-product detail of an equal-split share (for reports): which products of the parent bill the share line paid for.
	 * quantity = product units x share fraction (amount_override / sum of the shares), 4 decimals, the positionally last share
	 * takes the remainder so the shares add up to the parent's units; amount = $line_cor (the share line in C$ after its
	 * discount) apportioned by product value, largest remainder to the cent, so the rows add up to $line_cor exactly.
	 * Returns array of array(id_product, product_name, quantity, amount); empty for a normal bill or a parent without items.
	 */
	public function shareBreakdown($bill, $line_cor){

		if( !$bill || !$bill->parent_bill ){ return array(); }

		$items = $this->db->query('SELECT id_product, MIN(product_name) AS name, SUM(quantity) AS q, SUM(quantity * unit_price) AS amt
			FROM order_items WHERE id_bill = ? AND status = "active" GROUP BY id_product ORDER BY MIN(id_order_item)', array((int) $bill->parent_bill))->result();

		$psub_c = 0;
		foreach( $items as $it ){ $it->amt_c = (int) round((float) $it->amt * 100); $psub_c += $it->amt_c; }
		if( !count($items) || $psub_c <= 0 ){ return array(); }

		$kids = $this->db->select('id_bill, amount_override')->where('parent_bill', (int) $bill->parent_bill)->order_by('id_bill')->get('bills')->result();
		$n    = count($kids);
		$last = $n && (int) $kids[$n - 1]->id_bill === (int) $bill->id_bill;
		$ksum = 0;   // sum of all shares in cents = the parent subtotal at split time (the parent may lose lines after it is paid)
		foreach( $kids as $kb ){ $ksum += (int) round((float) $kb->amount_override * 100); }
		if( $ksum <= 0 ){ return array(); }

		// units: share fraction by amount_override (fixed at split time)
		$qty = array();
		foreach( $items as $i => $it ){
			if( $last ){
				$others = 0.0;
				for( $k = 0; $k < $n - 1; $k++ ){ $others += round((float) $it->q * (int) round((float) $kids[$k]->amount_override * 100) / $ksum, 4); }
				$qty[$i] = round((float) $it->q - $others, 4);
			}
			else{
				$qty[$i] = round((float) $it->q * (int) round((float) $bill->amount_override * 100) / $ksum, 4);
			}
		}

		// money: largest remainder on integer cents
		$cents = max(0, (int) round($line_cor * 100));
		$alloc = array(); $rem = array(); $given = 0;
		foreach( $items as $i => $it ){
			$alloc[$i] = intdiv($cents * $it->amt_c, $psub_c);
			$rem[$i]   = ($cents * $it->amt_c) % $psub_c;
			$given    += $alloc[$i];
		}
		$order = array_keys($items);
		usort($order, function($a, $b) use ($rem){ return $rem[$b] <=> $rem[$a] ?: $a <=> $b; });
		for( $k = 0; $given < $cents; $k++, $given++ ){ $alloc[$order[$k % count($order)]]++; }

		$out = array();
		foreach( $items as $i => $it ){
			$out[] = array('id_product' => (int) $it->id_product, 'product_name' => mb_substr((string) $it->name, 0, 255, 'UTF-8'), 'quantity' => $qty[$i], 'amount' => $alloc[$i] / 100);
		}
		return $out;
	}

	/** Writes the shareBreakdown() of a paid share line (inside the checkout transaction). */
	public function saveShareLines($id_sale, $id_sale_product, $bill, $line_cor){

		foreach( $this->shareBreakdown($bill, $line_cor) as $r ){
			$this->db->insert('sale_split_lines', array(
				'id_sale' => (int) $id_sale, 'id_sale_product' => (int) $id_sale_product, 'id_bill' => (int) $bill->parent_bill,
				'id_product' => $r['id_product'], 'product_name' => $r['product_name'], 'quantity' => $r['quantity'], 'amount' => $r['amount'],
			));
		}
	}

	/** Everything the checkout needs, or an error string. array(bill, tab, lines, totals). */
	public function checkoutContext($id_bill){

		$bill = $this->get($id_bill);
		if( !$bill ){ return 'Cuenta no encontrada'; }
		if( $bill->status !== 'open' ){ return $bill->status === 'split' ? 'Esta cuenta está dividida: cobre cada parte por separado' : 'Esta cuenta ya no está abierta'; }

		$tab = $this->db->where('id_tab', (int) $bill->id_tab)->get('tabs')->row();
		if( !$tab || $tab->status !== 'open' ){ return 'La mesa ya no está abierta'; }

		$rates  = $this->rates();
		$lines  = $this->checkoutLines($bill, $rates);
		$totals = $this->totals($bill, $rates);

		if( !count($lines) || $totals['subtotal'] <= 0 ){ return 'La cuenta no tiene consumo para cobrar'; }

		return array('bill' => $bill, 'tab' => $tab, 'lines' => $lines, 'totals' => $totals);
	}

	/**
	 * Called inside the payment transaction once the sale is saved: marks the bill paid (stock already left when the
	 * order was sent), closes the parent when all its parts are paid, voids empty leftover bills and closes the
	 * tab when nothing remains to collect.
	 */
	public function settle($bill, $id_sale){

		$this->db->where('id_bill', (int) $bill->id_bill)->update('bills', array('status' => 'paid', 'id_sale' => (int) $id_sale));

		if( $bill->parent_bill ){

			$this->db->query('SELECT id_bill FROM bills WHERE id_bill = ? FOR UPDATE', array((int) $bill->parent_bill));

			$left = $this->db->where('parent_bill', (int) $bill->parent_bill)->where('status !=', 'paid')->where('status !=', 'void')->count_all_results('bills');
			if( $left === 0 ){
				$this->db->where('id_bill', (int) $bill->parent_bill)->update('bills', array('status' => 'paid'));
			}
		}

		// empty, still-open bills have nothing to collect
		$this->db->query('UPDATE bills b SET b.status = "void" WHERE b.id_tab = ? AND b.status = "open" AND b.parent_bill IS NULL
			AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.id_bill = b.id_bill AND oi.status = "active")', array((int) $bill->id_tab));

		$pending = $this->db->where('id_tab', (int) $bill->id_tab)->where_in('status', array('open', 'split'))->count_all_results('bills');

		if( $pending === 0 ){
			$this->db->where('id_tab', (int) $bill->id_tab)->where('status', 'open')->update('tabs', array('status' => 'paid', 'closed_at' => date('Y-m-d H:i:s')));
		}
	}

	/**
	 * Lock the tab (its row first, then all its bills) for the rest of the transaction. EVERY writer of a tab's bills (move, merge, split,
	 * checkout) must take the locks in this order: the tab row is the single serialisation point, so two of them can never wait for each
	 * other's bill rows (a checkout holding one bill while a merge held another used to deadlock and surface as a raw PDOException).
	 */
	public function lockTab($id_tab){

		$this->db->query('SELECT id_tab FROM tabs WHERE id_tab = ? FOR UPDATE', array((int) $id_tab));
		$this->db->query('SELECT id_bill FROM bills WHERE id_tab = ? ORDER BY id_bill FOR UPDATE', array((int) $id_tab));
	}

	/** Move $qty of an order line to another bill (id_target 0 = brand new bill). Returns array(ok, message, id_bill). */
	public function moveItem($id_item, $id_target, $qty){

		$item = $this->db->where('id_order_item', (int) $id_item)->get('order_items')->row();
		if( !$item ){ return array(FALSE, 'Producto no encontrado', 0); }

		$this->db->trans_start();
		$this->lockTab($item->id_tab);

		$item = $this->db->query('SELECT * FROM order_items WHERE id_order_item = ? FOR UPDATE', array((int) $id_item))->row();
		$res  = $this->doMove($item, (int) $id_target, (int) $qty);

		$this->db->trans_complete();

		$res = $this->db->trans_status() ? $res : array(FALSE, 'No se pudo mover el producto', 0);

		if( !$res[0] ){
			$this->audit->denied('bill.move_item', 'order_item', $id_item, array('tab' => $item->id_tab, 'bill' => $item->id_bill,
				'summary' => 'Movimiento rechazado: '.$res[1], 'after' => array('to_bill' => (int) $id_target, 'quantity' => (int) $qty)));
		}

		return $res;
	}

	private function doMove($item, $id_target, $qty){

		if( $item->status !== 'active' ){ return array(FALSE, 'El producto está anulado', 0); }

		$from = $this->get($item->id_bill);
		if( !$from || $from->status !== 'open' || $from->parent_bill ){ return array(FALSE, 'La cuenta de origen no se puede modificar', 0); }

		if( $qty < 1 || $qty > (int) $item->quantity ){ return array(FALSE, 'Cantidad inválida', 0); }

		$id_target_created = FALSE;
		if( $id_target === 0 ){
			$id_target = $this->create($item->id_tab);
			$id_target_created = TRUE;
		}
		$to = $this->get($id_target);
		if( !$to || (int) $to->id_tab !== (int) $item->id_tab || $to->status !== 'open' || $to->parent_bill ){ return array(FALSE, 'La cuenta destino no es válida', 0); }
		if( (int) $to->id_bill === (int) $from->id_bill ){ return array(FALSE, 'El producto ya está en esa cuenta', 0); }

		$new_line = NULL;
		if( $qty === (int) $item->quantity ){
			$this->db->where('id_order_item', (int) $item->id_order_item)->update('order_items', array('id_bill' => (int) $to->id_bill));
		}
		else{
			// partial: shrink the original line and clone the moved part into the target bill
			$this->db->where('id_order_item', (int) $item->id_order_item)->update('order_items', array('quantity' => (int) $item->quantity - $qty));
			$clone = (array) $item;
			unset($clone['id_order_item']);
			$clone['quantity'] = $qty;
			$clone['id_bill']  = (int) $to->id_bill;
			$this->db->insert('order_items', $clone);
			$new_line = (int) $this->db->insert_id();
			$this->load->model('kitchen_mdl');
			$this->kitchen_mdl->cloneItemData($item->id_order_item, $new_line);
		}

		$this->audit->log('bill.move_item', 'order_item', $item->id_order_item, array(
			'tab' => $item->id_tab, 'bill' => $to->id_bill,
			'summary' => 'Movido: '.$qty.' x '.$item->product_name.' de '.$from->label.' a '.$to->label,
			'before' => array('id_bill' => (int) $from->id_bill, 'quantity' => (int) $item->quantity),
			'after' => array('id_bill' => (int) $to->id_bill, 'moved_quantity' => $qty, 'new_line' => $new_line, 'new_bill' => $id_target_created)
		));

		return array(TRUE, 'Producto movido', (int) $to->id_bill);
	}

	/** Move every line of $id_from into $id_into and void the empty source. */
	public function merge($id_from, $id_into){

		$from = $this->get($id_from);
		$into = $this->get($id_into);

		if( !$from || !$into || (int) $from->id_tab !== (int) $into->id_tab || $from->id_bill === $into->id_bill ){ return array(FALSE, 'Cuentas inválidas'); }

		$this->db->trans_start();
		$this->lockTab($from->id_tab);

		$from = $this->get($id_from);
		$into = $this->get($id_into);

		$ok = $from->status === 'open' && !$from->parent_bill && $into->status === 'open' && !$into->parent_bill;
		if( $ok ){
			$moved = $this->db->select('id_order_item, product_name, quantity, status')->where('id_bill', (int) $from->id_bill)->get('order_items')->result_array();
			$this->db->where('id_bill', (int) $from->id_bill)->update('order_items', array('id_bill' => (int) $into->id_bill));
			$this->db->where('id_bill', (int) $from->id_bill)->update('bills', array('status' => 'void'));
			$this->audit->log('bill.merge', 'bill', $into->id_bill, array(
				'tab' => $from->id_tab, 'bill' => $into->id_bill,
				'summary' => 'Cuentas unidas: '.$from->label.' en '.$into->label,
				'before' => array('from_bill' => (int) $from->id_bill, 'from_label' => $from->label, 'into_bill' => (int) $into->id_bill),
				'after' => array('moved_lines' => $moved, 'voided_bill' => (int) $from->id_bill)
			));
		}

		$this->db->trans_complete();

		if( !$ok ){
			$this->audit->denied('bill.merge', 'bill', $id_into, array('tab' => $from->id_tab, 'summary' => 'Union rechazada: cuentas no abiertas', 'after' => array('from' => (int) $id_from)));
		}

		return $ok ? array(TRUE, 'Cuentas unidas') : array(FALSE, 'Solo se pueden unir cuentas abiertas');
	}

	/** Divide a bill into $parts equal shares: the bill becomes 'split' and $parts child bills (open) are created. */
	public function splitEqual($id_bill, $parts){

		$bill = $this->get($id_bill);
		if( !$bill ){ return array(FALSE, 'Cuenta no encontrada'); }

		$this->db->trans_start();
		$this->lockTab($bill->id_tab);

		$bill = $this->get($id_bill);
		$res  = array(FALSE, 'Solo se puede dividir una cuenta abierta');

		if( $bill->status === 'open' && !$bill->parent_bill ){

			$sub = $this->totals($bill, array('tip' => 0, 'iva' => 0));
			$sub = $sub['subtotal'];

			if( $sub <= 0 ){
				$res = array(FALSE, 'La cuenta no tiene consumo para dividir');
			}
			else{
				$share = $this->floorShare($sub, $parts);
				$acc = 0.0;
				for( $k = 1; $k <= $parts; $k++ ){
					$amount = $k < $parts ? $share : $this->q($sub - $acc); // last part absorbs the rounding cents
					$acc += $amount;
					$this->db->insert('bills', array(
						'id_tab' => (int) $bill->id_tab, 'label' => $bill->label.' · parte '.$k.'/'.$parts,
						'parent_bill' => (int) $bill->id_bill, 'amount_override' => $amount,
					));
				}
				$this->db->where('id_bill', (int) $bill->id_bill)->update('bills', array('status' => 'split'));
				$kids = $this->db->select('id_bill, label, amount_override')->where('parent_bill', (int) $bill->id_bill)->get('bills')->result_array();
				$this->audit->log('bill.split_equal', 'bill', $bill->id_bill, array(
					'tab' => $bill->id_tab, 'bill' => $bill->id_bill,
					'summary' => 'Cuenta dividida en '.$parts.' partes: '.$bill->label,
					'before' => array('status' => 'open', 'subtotal' => $sub),
					'after' => array('parts' => (int) $parts, 'children' => $kids)
				));
				$res = array(TRUE, 'Cuenta dividida en '.$parts.' partes');
			}
		}

		$this->db->trans_complete();

		return $res;
	}

	/** Remove an equal split (only while none of its parts is paid). */
	public function undoSplit($id_bill){

		$bill = $this->get($id_bill);
		if( !$bill ){ return array(FALSE, 'Cuenta no encontrada'); }

		$this->db->trans_start();
		$this->lockTab($bill->id_tab);

		$bill = $this->get($id_bill);
		$paid = $this->db->where('parent_bill', (int) $bill->id_bill)->where('status', 'paid')->count_all_results('bills');
		$res  = array(FALSE, 'Esta cuenta no está dividida');

		if( $bill->status === 'split' ){
			if( $paid > 0 ){
				$res = array(FALSE, 'Ya hay partes cobradas; no se puede deshacer la división');
			}
			else{
				$kids = $this->db->select('id_bill, label, amount_override, status')->where('parent_bill', (int) $bill->id_bill)->get('bills')->result_array();
				$this->db->where('parent_bill', (int) $bill->id_bill)->delete('bills');
				$this->db->where('id_bill', (int) $bill->id_bill)->update('bills', array('status' => 'open'));
				$this->audit->log('bill.undo_split', 'bill', $bill->id_bill, array(
					'tab' => $bill->id_tab, 'bill' => $bill->id_bill,
					'summary' => 'División deshecha: '.$bill->label,
					'before' => array('status' => 'split', 'deleted_children' => $kids), 'after' => array('status' => 'open')
				));
				$res = array(TRUE, 'División deshecha');
			}
		}

		$this->db->trans_complete();

		return $res;
	}
}
