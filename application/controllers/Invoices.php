<?php if( !defined('BASEPATH') ){ exit(); } 
		
	class Invoices extends Admin_Controller{

		public function __construct(){

			parent::__construct();

			// admin-only (the menu hides it from waiters; the server must refuse too): purchases (costs, providers)
			if( !$this->is_admin() ){
				echo "No se encontro resultado para esta pagina";
				exit;
			}
			$this->load->model('invoices_mdl');
		}

		public function index(){

			$this->load->library('easysearch');

			$search['query'] = 'select I.*,count(IP.id_invoice_product) as num_products,round(sum(IP.quantity * IP.price_cost_cor), 2) as total_cor, P.provider from invoices I
			inner join invoice_products IP on I.id_invoice = IP.id_invoice
			left outer join providers P on I.id_provider = P.id_provider';
			$search['order_by'] = array( 'id_invoice' => 'desc' );
			$search['group_by'] = array( 'I.id_invoice' );
			$search['return_as'] = 'invoices';
			$search['limit'] = 100;

			$search['fields'] = array(

				'invoice_no' => array( 'column' => 'invoice_no', 'type' => 'string' ),
				'id_provider' => array( 'column' => 'P.id_provider', 'type' => 'numeric' ),
				'date_time' => array( 'column' => 'date_time', 'type' => 'string' ),
				'date_start' => array( 'column' => 'I.date_time', 'type' => 'date' )
			);

			$view_data['providers'] = $this->db->get('providers')->result();
			$data = $this->easysearch->search($search);
			$this->content_data = array_merge($data,$view_data);

			$this->renderPanel('invoices');
		}

		// Legacy URL: the desktop screen was retired, /invoices/quick is the only receiving screen.
		// A stray POST (cached page) is still served by save().
		public function register(){

			if( formPosted() ){

				$this->save();
				return;
			}

			redirect('invoices/quick');
		}

		// Saves one receipt (header + lines + stock/price update) in ONE transaction. Always answers JSON.
		public function save(){

			if( !formPosted() ){

				redirect('invoices/quick');
			}

			if( !$this->is_admin() ){

				$this->registerError('No tiene permiso para registrar compras');
			}

			// every POST must carry the session form token (CSRF)
			if( !formSubmited() ){

				$this->registerError('Sesión inválida, recargue la página e intente de nuevo');
			}

			$invoice_no = trim((string)$this->input->post('invoice_no'));
			$raw_provider = trim((string)$this->input->post('id_provider'));

			if( $invoice_no === '' || strlen($invoice_no) > 50 ){

				$this->registerError('Número de factura inválido');
			}

			$id_provider = NULL;
			if( $raw_provider !== '' ){

				if( !ctype_digit($raw_provider) || (int)$raw_provider < 1 || !$this->db->get_where('providers',array('id_provider'=>(int)$raw_provider,'active'=>1))->row() ){

					$this->registerError('Proveedor inválido');
				}
				$id_provider = (int)$raw_provider;
			}

			$date = DateTime::createFromFormat('d/m/Y', trim((string)$this->input->post('date_time')));
			$date_errors = DateTime::getLastErrors();
			if( !$date || ($date_errors && ($date_errors['warning_count'] || $date_errors['error_count'])) ){

				$this->registerError('Fecha inválida');
			}
			if( $date->format('Y-m-d') > date('Y-m-d') ){

				$this->registerError('La fecha no puede ser futura');
			}

			$invoice['invoice_no'] = $invoice_no;
			$invoice['id_provider'] = $id_provider;
			$invoice['date_time'] = $date->format('Y-m-d').' '.date('H:i:s');

			$lines = $this->validatedLines(
				(array)$this->input->post('id_products'),
				(array)$this->input->post('quantities'),
				(array)$this->input->post('prices_cost'),
				(array)$this->input->post('prices_sell'),
				(array)$this->input->post('id_packs'),
				(bool)$this->input->post('quick')
			);

			$result = $this->invoices_mdl->receive($invoice, $lines);

			if( !$result[0] ){

				$this->registerError($result[1]);
			}

			$new_tk = generateToken();
			$this->session->set_userdata('tk', $new_tk);

			echo json_encode(array( 'type' => 'success', 'message' => 'Factura ingresada e inventario actualizado', 'tk' => $new_tk, 'id_invoice' => $result[2] ));
		}

		// Receiving screen (phone and desktop). Saves through save().
		public function quick(){

			if( !$this->is_admin() ){
				echo "No se encontro resultado para esta pagina";
				exit;
			}

			$view_data['providers'] = $this->db->get_where('providers',array('active' => 1))->result();
			$view_data['tk'] = generateToken();
			$this->session->set_userdata('tk', $view_data['tk']);
			$this->content_data = $view_data;
			$this->renderPanel('form_quick_receiving');
		}

		private function registerError( $message ){

			echo json_encode(array( 'type' => 'error', 'message' => $message ));
			exit();
		}

		// Validates the posted line arrays; returns clean lines or answers with an error and exits.
		private function validatedLines( $ids, $quantities, $costs, $sells, $packs = array(), $unique = FALSE ){

			$lines = array();
			$seen = array();

			for( $i = 0; $i < count($ids); $i++ ){

				$id = isset($ids[$i]) ? trim((string)$ids[$i]) : '';

				if( $id === '' ){
					continue;
				}

				$qty = isset($quantities[$i]) ? trim((string)$quantities[$i]) : '';
				$cost = isset($costs[$i]) ? trim((string)$costs[$i]) : '';
				$sell = isset($sells[$i]) ? trim((string)$sells[$i]) : '';

				if( !ctype_digit($id) || (int)$id < 1 ){
					$this->registerError('Producto inválido');
				}
				if( !ctype_digit($qty) || (int)$qty < 1 || (int)$qty > 1000000 ){
					$this->registerError('La cantidad debe ser un número entero mayor a cero');
				}
				if( $sell === '' || !is_numeric($sell) || (float)$sell < 0 || (float)$sell > 99999999 ){
					$this->registerError('El precio de venta debe ser un número válido');
				}
				if( $cost !== '' && ( !is_numeric($cost) || (float)$cost < 0 || (float)$cost > 99999999 ) ){
					$this->registerError('El precio de costo debe ser un número válido');
				}

				$product = $this->db->get_where('products',array('id_product'=>(int)$id,'active'=>1))->row();
				if( !$product ){
					$this->registerError('El producto seleccionado no existe');
				}
				if( $product->bundle_of ){
					$this->registerError('"'.$product->name.'" es un paquete de venta: registre la compra de su producto base');
				}

				// a pack multiplies the quantity into base units; cost and sell price stay per unit
				$units = 1;
				$pack_id = NULL;
				$pack_name = NULL;
				$raw_pack = isset($packs[$i]) ? trim((string)$packs[$i]) : '';

				if( $raw_pack !== '' ){

					$pack = ctype_digit($raw_pack)
						? $this->db->get_where('product_packs',array('id_pack'=>(int)$raw_pack,'id_product'=>(int)$id,'active'=>1))->row()
						: NULL;

					if( !$pack || $product->is_service ){
						$this->registerError('Presentación inválida para el producto seleccionado');
					}

					$units = (int)$pack->units;
					$pack_id = (int)$pack->id_pack;
					$pack_name = mb_substr((string)$pack->name, 0, 60);

					if( (int)$qty * $units > 1000000 ){
						$this->registerError('La cantidad total es demasiado grande');
					}
				}

				// quick receiving: one line per product + presentation (base unit = empty pack)
				if( $unique ){
					$key = (int)$id.'|'.$raw_pack;
					if( isset($seen[$key]) ){
						$this->registerError('Presentación repetida para un mismo producto');
					}
					$seen[$key] = TRUE;
				}

				// prices are typed in cordobas (cost per unit 4 decimals, sell price to the cent)
				$cost_cor = $cost === '' ? NULL : round((float)$cost, 4);
				$sell_cor = round((float)$sell, 2);

				$lines[] = array(
					'id_product' => (int)$id,
					'quantity' => (int)$qty * $units,
					'price_cost_cor' => $cost_cor,
					'price_sell_cor' => $sell_cor,
					'is_service' => (int)$product->is_service,
					'id_pack' => $pack_id,
					'pack_name' => $pack_name,
					'pack_qty' => $pack_id ? (int)$qty : NULL,
					'pack_units' => $pack_id ? $units : NULL
				);
			}

			if( !$lines ){
				$this->registerError('Debe agregar al menos un producto a la factura');
			}

			return $lines;
		}

		public function details( $id_invoice = 0 ){

			$id_invoice = (int)$id_invoice;
			$view_data['invoice'] = $this->invoices_mdl->invoiceIDExists( $id_invoice );

			if( !$view_data['invoice'] ){

				$sess_data['status'] = array( 'class' => 'error', 'message' => 'La factura especificada no existe' );

				$this->session->set_userdata('view_data', $sess_data);

				redirect('invoices');
				exit();
			}

			$view_data['invoice']->products = $this->invoices_mdl->getProductsInvoice($id_invoice);

			$this->content_data = $view_data;
			$this->renderPanel('invoice_products');
		}
	}

?>