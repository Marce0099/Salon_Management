<?php if( !defined('BASEPATH') ){ exit(); }

/** Restaurant reports (admin only): sales by waiter / table / category / shift, tips, top dishes, kitchen ticket history. */
class Reports extends Admin_Controller{

	/** CSV sections offered by export(): key => Spanish file-name part. */
	public static $sections = array(
		'ventas' => 'ventas_detalle', 'resumen' => 'resumen', 'meseros' => 'por_mesero', 'mesas' => 'por_mesa',
		'turnos' => 'por_turno', 'categorias' => 'por_categoria', 'productos' => 'productos', 'comandas' => 'comandas',
	);

	public function __construct(){

		parent::__construct();

		if( !$this->is_admin() ){
			echo "No se encontro resultado para esta pagina";
			exit;
		}

		$this->load->model('reports_mdl');
	}

	private function validDate($v, $default){

		// strict calendar date: strtotime() would accept 2026-02-30 and MySQL would then compare against an invalid date
		return ( is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $p) && checkdate((int) $p[2], (int) $p[3], (int) $p[1]) && $p[1] >= 2000 ) ? $v : $default;
	}

	/** [from, to] from the query string (Y-m-d; defaults = this month; swapped if reversed). */
	private function range(){

		$from = $this->validDate($this->input->get('from'), date('Y-m-01'));
		$to   = $this->validDate($this->input->get('to'), date('Y-m-d'));

		return $from > $to ? array($to, $from) : array($from, $to);
	}

	public function index(){

		list($from, $to) = $this->range();

		$this->content_data = array_merge($this->reports_mdl->report($from, $to), array('from' => $from, 'to' => $to));
		$this->renderPanel('reports');
	}

	/**
	 * GET /reports/export?section=&from=&to= : one report section as a UTF-8 CSV (BOM, comma separator, dot decimals, C$).
	 * Same figures as the page, but "productos" lists every product (not the top 10) and "comandas" up to 20000 tickets.
	 */
	public function export(){

		$section = $this->input->get('section');
		if( !is_string($section) || !isset(self::$sections[$section]) ){
			show_error('Sección de reporte desconocida', 400);
		}

		list($from, $to) = $this->range();
		$m    = function($n){ return number_format(round((float) $n, 2), 2, '.', ''); };
		$rows = array();

		$money_rows = function($first, $data) use ($m){
			$out = array(array($first, 'Cuentas', 'Ventas C$', 'Propina C$', 'IVA C$', 'Total C$'));
			foreach( $data as $name => $r ){
				$out[] = array((string) $name, (int) $r['sales'], $m($r['ventas_cor']), $m($r['tip_cor']), $m($r['iva_cor']), $m($r['total_cor']));
			}
			return $out;
		};

		switch( $section ){

			case 'ventas':
				$rows[] = array('Venta', 'Fecha', 'Hora', 'Turno', 'Mesa', 'Mesero', 'Cajero', 'Cuenta', 'Ventas C$', 'Propina C$', 'IVA C$', 'Total C$');
				foreach( $this->reports_mdl->salesDetail($from, $to) as $s ){
					$ts = strtotime($s->date_time);
					$rows[] = array((int) $s->id_sale, date('Y-m-d', $ts), date('H:i', $ts), $s->shift, (string) $s->table_label, (string) $s->waiter,
						(string) $s->cashier, $s->id_bill ? (int) $s->id_bill : '', $m($s->lines_total), $m($s->tip), $m($s->iva), $m($s->lines_total + $s->tip + $s->iva));
				}
				break;

			case 'resumen':
				$r   = $this->reports_mdl->report($from, $to);
				$sum = $r['summary'];
				$rows[] = array('Concepto', 'Valor');
				$rows[] = array('Desde', $from);
				$rows[] = array('Hasta', $to);
				$rows[] = array('Cuentas cobradas', (int) $sum['sales']);
				$rows[] = array('Ventas C$', $m($sum['ventas_cor']));
				$rows[] = array('Propinas C$', $m($sum['tip_cor']));
				$rows[] = array('IVA C$', $m($sum['iva_cor']));
				$rows[] = array('Total cobrado C$', $m($sum['total_cor']));
				$rows[] = array('Ticket promedio C$', $m($sum['sales'] > 0 ? $sum['total_cor'] / $sum['sales'] : 0));
				$rows[] = array('Productos anulados', (int) $r['voided']->n);
				$rows[] = array('Anulado C$', $m($r['voided']->cor));
				break;

			case 'meseros':
				$r = $this->reports_mdl->report($from, $to);
				$rows = $money_rows('Mesero', $r['waiters']);
				break;

			case 'mesas':
				$r = $this->reports_mdl->report($from, $to);
				$rows = $money_rows('Mesa', $r['tables']);
				break;

			case 'turnos':
				$r = $this->reports_mdl->report($from, $to);
				$rows = $money_rows('Turno', array_filter($r['shifts'], function($x){ return $x['sales'] > 0; }));
				break;

			case 'categorias':
				$r = $this->reports_mdl->report($from, $to);
				$rows[] = array('Categoría', 'Unidades', 'Ventas C$');
				foreach( $r['categories'] as $c ){ $rows[] = array($c->cat_name, Reports_mdl::qty($c->qty), $m($c->cor)); }
				break;

			case 'productos':
				$rows[] = array('Producto', 'Categoría', 'Unidades', 'Ventas C$');
				foreach( $this->reports_mdl->products($from, $to) as $p ){ $rows[] = array($p->name, $p->cat_name, Reports_mdl::qty($p->qty), $m($p->cor)); }
				break;

			case 'comandas':
				$st = array('printed' => 'Impresa', 'failed' => 'No impresa', 'skipped' => 'Sin cocina', 'pending' => 'Pendiente');
				$rows[] = array('Comanda', 'Fecha', 'Hora', 'Mesa', 'Mesero', 'Productos', 'Anulados', 'Estado', 'Error de impresión');
				foreach( $this->reports_mdl->tickets($from, $to, 20000) as $t ){
					$ts = strtotime($t->created_at);
					$rows[] = array((int) $t->id_order, date('Y-m-d', $ts), date('H:i', $ts), (string) $t->table_label, (string) $t->waiter,
						(int) $t->items, (int) $t->voids, isset($st[$t->print_status]) ? $st[$t->print_status] : $t->print_status, (string) $t->print_error);
				}
				break;
		}

		$this->csvOut('reporte_'.self::$sections[$section].'_'.$from.'_'.$to.'.csv', $rows);
	}

	/** Sends $rows as a UTF-8 CSV download (BOM so Excel reads the accents) and stops. */
	private function csvOut($filename, $rows){

		// a text cell starting with = + - @ (or tab / CR) would run as a formula in a spreadsheet: prefix it with a quote
		$safe = function($v){ return ( is_string($v) && $v !== '' && strpos("=+-@\t\r", $v[0]) !== FALSE && !is_numeric($v) ) ? "'".$v : $v; };

		header('Content-Type: text/csv; charset=utf-8');
		header('Content-Disposition: attachment; filename="'.$filename.'"');
		header('Cache-Control: no-store');

		$out = fopen('php://output', 'w');
		fwrite($out, "\xEF\xBB\xBF");
		foreach( $rows as $row ){ fputcsv($out, array_map($safe, $row)); }
		fclose($out);
		exit;
	}
}
