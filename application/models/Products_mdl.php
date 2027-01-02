<?php if( !defined('BASEPATH') ){ exit(); }

class Products_mdl extends CI_Model{

	public function __construct(){

		parent::__construct();
	}

	/**
	 * Takes stock of several products at once, for any flow that sells/uses products outside the kitchen order (free-form sales, internal use).
	 * Locks the rows in ascending id order (the same global order as Kitchen_mdl::lockFor, so no deadlock cycle with kitchen orders),
	 * checks every product against the LOCKED stock and only then decrements. Services are ignored.
	 * $qty_by_product = array(id_product => quantity). Returns NULL when taken, else the first short row (name, stock) with nothing
	 * decremented. The caller owns the transaction.
	 */
	public function takeStock( $qty_by_product ){

		// bundles (sale packs) take bundle_units x qty of their base product instead of stock of their own
		$map = self::stockTargets($this->db, array_keys($qty_by_product));
		$want = array();
		$via  = array(); // base id => name of a bundle that needs it (for the message)
		foreach( $qty_by_product as $id => $qty ){
			$t = isset($map[(int) $id]) ? $map[(int) $id] : array((int) $id, 1, NULL);
			$want[$t[0]] = (isset($want[$t[0]]) ? $want[$t[0]] : 0) + (int) $qty * $t[1];
			if( $t[1] > 1 ){ $via[$t[0]] = $t[2]; }
		}
		ksort($want);

		if( !$want ){ return NULL; }

		$rows = $this->db->query('SELECT id_product, name, is_service, stock, active, bundle_of FROM products WHERE id_product IN ('.implode(',', array_keys($want)).') ORDER BY id_product FOR UPDATE')->result();

		foreach( $rows as $r ){
			$base_gone = isset($via[(int) $r->id_product]) && !(int) $r->active;
			if( $base_gone || ( !(int) $r->is_service && (int) $r->stock < $want[(int) $r->id_product] ) ){
				if( isset($via[(int) $r->id_product]) ){ $r->name = $r->name.' (para '.$via[(int) $r->id_product].')'; }
				return $r;
			}
		}
		foreach( $rows as $r ){
			if( !(int) $r->is_service ){
				$this->db->query('UPDATE products SET stock = stock - ? WHERE id_product = ?', array($want[(int) $r->id_product], (int) $r->id_product));
			}
		}

		return NULL;
	}

	/**
	 * Where the stock of each product comes from: array(id => array(stock_id, units_per_unit, bundle_name)) for BUNDLES only
	 * (sale packs: products.bundle_of x bundle_units). Products missing from the map use their own stock x 1.
	 */
	public static function stockTargets( $db, $ids ){

		$ids = array_values(array_filter(array_map('intval', (array) $ids)));
		if( !$ids ){ return array(); }

		$out = array();
		foreach( $db->query('SELECT id_product, name, bundle_of, bundle_units FROM products WHERE bundle_of IS NOT NULL AND bundle_units >= 2 AND id_product IN ('.implode(',', $ids).')')->result() as $r ){
			$out[(int) $r->id_product] = array((int) $r->bundle_of, (int) $r->bundle_units, $r->name);
		}

		return $out;
	}

	/** Units a product can still sell: a bundle = whole packs its (active) base covers; a stocked product = its stock; NULL = dish. */
	public function sellableStock( $p ){

		if( !empty($p->bundle_of) && (int) $p->bundle_units >= 2 ){
			$b = $this->db->select('stock, active')->get_where('products', array('id_product' => (int) $p->bundle_of))->row();
			return ( $b && (int) $b->active ) ? max(0, intdiv((int) $b->stock, (int) $p->bundle_units)) : 0;
		}

		return (int) $p->is_service ? NULL : (int) $p->stock;
	}

	/** Products that can be the base of a sale pack: active, stocked, not a pack themselves (one level only). */
	public function bundleBases( $exclude_id = 0 ){

		return $this->db->query('SELECT id_product, name, stock FROM products WHERE active = 1 AND is_service = 0 AND bundle_of IS NULL AND id_product <> ? AND (barcode IS NULL OR barcode <> "SPLIT-CONSUMO") ORDER BY name', array((int) $exclude_id))->result();
	}

	public function barcodeExists( $barcode, $id_product = NULL ){

		$sql = 'select * from products where trim(upper(barcode)) = trim(upper(?))';
		$params = array( $barcode );

		if( $id_product ){

			$sql .= ' and id_product != ?';
			$params[] = (int)$id_product;
		}

		return $this->db->query( $sql, $params )->row();
	}

	// True when the barcode belongs to another product or to any pack not owned by $id_product.
	public function barcodeTaken( $barcode, $id_product = NULL ){

		if( $this->barcodeExists($barcode, $id_product) ){

			return TRUE;
		}

		$sql = 'select id_pack from product_packs where trim(upper(barcode)) = trim(upper(?))';
		$params = array( $barcode );

		if( $id_product ){

			$sql .= ' and id_product != ?';
			$params[] = (int)$id_product;
		}

		return (bool)$this->db->query( $sql, $params )->row();
	}

	// Resolves a scanned code to a stocked product (+ pack when it is a pack barcode); services are never receivable. Returns NULL when unknown.
	public function scanCode( $code ){

		$code = trim((string)$code);

		if( $code === '' ){
			return NULL;
		}

		// sale packs (bundles) are never purchased: their base product is
		$sql = 'select id_product, barcode, name, price_cost_cor, price_sell_cor, is_service from products where active = 1 and is_service = 0 and bundle_of is null and trim(upper(barcode)) = trim(upper(?))';
		$p = $this->db->query( $sql, array( $code ) )->row();

		if( $p ){
			return array( 'product' => $p, 'id_pack' => NULL );
		}

		$pk = $this->db->query(
			'select id_pack, id_product from product_packs where active = 1 and trim(upper(barcode)) = trim(upper(?))',
			array( $code )
		)->row();

		if( !$pk ){
			return NULL;
		}

		$p = $this->db->query(
			'select id_product, barcode, name, price_cost_cor, price_sell_cor, is_service from products where active = 1 and is_service = 0 and bundle_of is null and id_product = ?',
			array( (int)$pk->id_product )
		)->row();

		return $p ? array( 'product' => $p, 'id_pack' => (int)$pk->id_pack ) : NULL;
	}

	public function getPacks( $id_product ){

		return $this->db->query(
			'select id_pack, name, units, barcode, price_cost_cor from product_packs where id_product = ? and active = 1 order by units asc, id_pack asc',
			array( (int)$id_product )
		)->result();
	}

	// Syncs the product's packs with the given list (rows: [id_pack,] name, units, barcode|NULL, price_cost_cor|NULL).
	// Rows carrying the id of one of the product's packs are updated in place so pack ids stay stable;
	// rows without a (valid) id are inserted; stored packs missing from the list are deleted.
	public function savePacks( $id_product, $packs ){

		$id_product = (int)$id_product;

		$packs_before = $this->db->select('id_pack, name, units, barcode, price_cost_cor')->where('id_product', $id_product)->get('product_packs')->result_array();

		$existing = array();
		foreach( $this->db->select('id_pack')->get_where('product_packs', array( 'id_product' => $id_product ))->result() as $r ){
			$existing[(int)$r->id_pack] = TRUE;
		}

		// free every barcode first so rows can swap codes without tripping the UNIQUE index mid-way
		if( $existing ){
			$this->db->where( 'id_product', $id_product )->update( 'product_packs', array( 'barcode' => NULL ) );
		}

		$kept = array();

		foreach( $packs as $pack ){

			$id_pack = isset($pack['id_pack']) ? (int)$pack['id_pack'] : 0;
			unset($pack['id_pack']);

			if( $id_pack && isset($existing[$id_pack]) && !isset($kept[$id_pack]) ){

				$this->db->where( array( 'id_pack' => $id_pack, 'id_product' => $id_product ) )->update( 'product_packs', $pack );
				$kept[$id_pack] = TRUE;
			}
			else{

				$pack['id_product'] = $id_product;
				$this->db->insert( 'product_packs', $pack );
			}
		}

		foreach( array_keys($existing) as $id_pack ){

			if( !isset($kept[$id_pack]) ){
				$this->db->delete( 'product_packs', array( 'id_pack' => $id_pack, 'id_product' => $id_product ) );
			}
		}

		$packs_after = $this->db->select('id_pack, name, units, barcode, price_cost_cor')->where('id_product', $id_product)->get('product_packs')->result_array();

		if( json_encode($packs_before) !== json_encode($packs_after) ){

			$this->audit->log('product_pack.update', 'product', $id_product, array('summary' => 'Presentaciones del producto modificadas', 'before' => array('packs' => $packs_before), 'after' => array('packs' => $packs_after)));
		}
	}

	public function barcodeExistsForProvider( $barcode, $id_provider ){

		$conditional = $id_provider == NULL? 'id_provider IS NULL' : 'id_provider = '.$id_provider;

		$sql = 'select * from products where trim(upper(barcode)) = trim(upper("'.$barcode.'")) and '.$conditional;/* id_provider = '.$id_provider; */

		return $this->db->query( $sql )->row();
	}

	// Prices arrive typed in cordobas (form fields price_cost / price_sell) and are stored only as *_cor:
	// cost per unit with 4 decimals (pack costs split into units), sell price to the cent.
	private function cordobaPrices( &$data ){

		foreach( array('price_cost' => 4, 'price_sell' => 2) as $k => $d ){

			if( array_key_exists($k, $data) ){

				if( $data[$k] !== '' && $data[$k] !== NULL && is_numeric($data[$k]) ){ $data[$k.'_cor'] = round((float)$data[$k], $d); }
				unset($data[$k]);
			}
		}
	}

	public function save( $data ){

		$this->cordobaPrices($data);

		$this->db->insert( 'products', $data );
		$id_product = $this->db->insert_id();

		$this->audit->change('product.create', 'product', $id_product, NULL, $data, array('summary' => 'Producto creado: '.(isset($data['name']) ? $data['name'] : $id_product)));

		// initial cost of a new product = first audit row
		if( $id_product && isset($data['price_cost_cor']) && (float)$data['price_cost_cor'] > 0 ){

			$this->load->model('cost_history_mdl');
			$this->cost_history_mdl->log( $id_product, 'manual', NULL, $data['price_cost_cor'], array( 'new_sell' => isset($data['price_sell_cor']) ? $data['price_sell_cor'] : NULL ) );
		}

		return $id_product;
	}

	public function getProduct( $id_product ){

		$sql = 'select P.*, PV.provider, SC.name_category
		        from products P
		        left outer join providers PV on P.id_provider = PV.id_provider
		        left outer join service_category SC on P.id_service_category = SC.id_service_category
		        where id_product = '.$id_product;

		return $this->db->query( $sql )->row();
	}

	public function edit( $id_product, $data ){

		$data['last_update'] = NULL;
		$this->cordobaPrices($data);

		$audit_before = $this->db->query('select * from products where id_product = ? for update', array((int)$id_product))->row_array();

		if( isset($data['price_cost_cor']) ){

			$old = $this->db->query('select price_cost_cor, price_sell_cor from products where id_product = ? for update', array((int)$id_product))->row();

			if( $old && is_numeric($data['price_cost_cor']) && abs((float)$old->price_cost_cor - (float)$data['price_cost_cor']) >= 0.00005 ){

				$this->load->model('cost_history_mdl');
				$this->cost_history_mdl->log( $id_product, 'manual', $old->price_cost_cor, $data['price_cost_cor'], array(
					'old_sell' => $old->price_sell_cor,
					'new_sell' => isset($data['price_sell_cor']) ? $data['price_sell_cor'] : $old->price_sell_cor
				));
			}
		}

		$this->db->update('products',$data,array( 'id_product' => $id_product ));

		$this->audit->change('product.update', 'product', $id_product, $audit_before, $this->audit->row('products', 'id_product', $id_product), array(
			'summary' => 'Producto modificado: '.($audit_before ? $audit_before['name'] : $id_product), 'skip' => array('last_update')
		));
	}

	public function delete( $id_product ){

		$audit_before = $this->audit->row('products', 'id_product', $id_product);

		$this->db->trans_start();
		$this->db->where('id_product', $id_product);
		$this->db->update('products', ["active" => 0]);
		$this->audit->log('product.delete', 'product', $id_product, array('summary' => 'Producto eliminado: '.($audit_before ? $audit_before['name'] : $id_product), 'before' => array('active' => 1, 'stock' => $audit_before ? $audit_before['stock'] : NULL), 'after' => array('active' => 0)));
		$this->db->trans_complete();

		//$this->db->delete( 'products', array( 'id_product' => $id_product ) );
	}

	public function getStock( $id_product ){

		return $this->db->get_where('products',array('id_product'=>$id_product))->row('stock');
	}

	public function addStock( $id_product, $quantity ){

		$this->db->trans_start();
		$before = $this->db->query('select name, stock from products where id_product = ? for update', array((int) $id_product))->row();
		$this->db->query('update products set stock = stock + ? where id_product = ?', array((int) $quantity, (int) $id_product));
		$after = $this->getStock($id_product);
		$this->audit->log('product.stock_add', 'product', $id_product, array(
			'summary' => 'Stock ajustado '.((int) $quantity >= 0 ? '+' : '').(int) $quantity.': '.($before ? $before->name : $id_product),
			'before' => array('stock' => $before ? $before->stock : NULL), 'after' => array('stock' => $after, 'delta' => (int) $quantity)
		));
		$this->db->trans_complete();

		return $after;
	}

	public function getLowStockCount(){

		$sql = 'SELECT COUNT(*) AS total FROM products
		        WHERE active = 1 AND is_service = 0 AND bundle_of IS NULL
		          AND stock_alert_threshold IS NOT NULL
		          AND stock <= stock_alert_threshold';

		return (int) $this->db->query($sql)->row('total');
	}

	public function getLowStockProducts(){

		$sql = 'SELECT id_product, name, stock, stock_alert_threshold FROM products
		        WHERE active = 1 AND is_service = 0 AND bundle_of IS NULL
		          AND stock_alert_threshold IS NOT NULL
		          AND stock <= stock_alert_threshold
		        ORDER BY name ASC';

		return $this->db->query($sql)->result();
	}

	public function getTotalInventory($get, $query){

		if( $get ){

			return $this->db->query("select sum(T.stock * T.price_cost_cor) as total_cost,
				sum(T.stock * T.price_sell_cor) as total_sell from ($query) as T where T.is_service = 0")->row();
		}
		else{

			return $this->db->query("select sum(stock * price_cost_cor) as total_cost,
				sum(stock * price_sell_cor) as total_sell from products where is_service = 0")->row();
		}
	}

	public function searchActive($barcode = '', $name = '', $type = 'all'){

		$sql = 'SELECT id_product, barcode, name, price_cost_cor, price_sell_cor, is_service
		        FROM products WHERE active = 1';

		if( !empty($barcode) ){
			$safe = $this->db->escape_like_str($barcode);
			$sql .= ' AND barcode LIKE "%'.$safe.'%"';
		}
		if( !empty($name) ){
			$safe = $this->db->escape_like_str($name);
			$sql .= ' AND name LIKE "%'.$safe.'%"';
		}
		if( $type === 'products' ){
			$sql .= ' AND is_service = 0 AND bundle_of IS NULL'; // pickers that receive/count stock: a sale pack holds none
		}
		elseif( $type === 'services' ){
			$sql .= ' AND is_service = 1';
		}

		$sql .= ' ORDER BY name ASC LIMIT 50';

		return $this->db->query($sql)->result();
	}

	public function searchAvailable($barcode = '', $name = '', $type = 'all'){

		$sql = 'SELECT products.id_product, products.barcode, products.name, products.price_sell_cor,
		               products.is_service, products.commisssion_rate, NULL AS category_discount_rate
		        FROM products
		        LEFT JOIN service_category USING(id_service_category)
		        WHERE products.active = 1 AND (products.is_service = 1
		              OR (products.bundle_of IS NULL AND products.stock > 0)
		              OR (products.bundle_of IS NOT NULL AND (SELECT b.stock FROM products b WHERE b.id_product = products.bundle_of AND b.active = 1) >= products.bundle_units))';

		if( !empty($barcode) ){
			$safe = $this->db->escape_like_str($barcode);
			$sql .= ' AND products.barcode LIKE "%'.$safe.'%"';
		}
		if( !empty($name) ){
			$safe = $this->db->escape_like_str($name);
			$sql .= ' AND products.name LIKE "%'.$safe.'%"';
		}
		if( $type === 'products' ){
			$sql .= ' AND products.is_service = 0';
		}
		elseif( $type === 'services' ){
			$sql .= ' AND products.is_service = 1';
		}

		$sql .= ' ORDER BY products.name ASC LIMIT 50';

		return $this->db->query($sql)->result();
	}

	public function searchForInternalUse($search = ''){

		$sql = 'SELECT id_product, barcode, name, stock, price_cost_cor
		        FROM products WHERE active = 1 AND is_service = 0 AND stock > 0';

		if( !empty($search) ){
			$safe = $this->db->escape_like_str($search);
			$sql .= ' AND (barcode LIKE "%'.$safe.'%" OR name LIKE "%'.$safe.'%")';
		}

		$sql .= ' ORDER BY name ASC LIMIT 50';

		return $this->db->query($sql)->result();
	}
}