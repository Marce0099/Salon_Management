<?php if( !defined('BASEPATH') ){ exit(); }

/**
 * "Mis propinas": tips of the mesero linked to the logged-in account (employees.id_admin, migration 036).
 * Any role may open it, but it only ever shows the session's own mesero: there is no id in the URL to tamper with.
 */
class My_tips extends Admin_Controller{

	public function __construct(){

		parent::__construct();
		$this->load->model('employees_mdl');
	}

	private function validDate($v, $default){

		return ( is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $p) && checkdate((int) $p[2], (int) $p[3], (int) $p[1]) && $p[1] >= 2000 ) ? $v : $default;
	}

	public function index(){

		$today = date('Y-m-d');
		$from  = $this->validDate($this->input->get('from'), $today);
		$to    = $this->validDate($this->input->get('to'), $today);
		if( $from > $to ){ list($from, $to) = array($to, $from); }

		// at most one year per query (a phone does not need more, and it keeps the page cheap)
		$clamped = FALSE;
		if( (strtotime($to) - strtotime($from)) / 86400 > 366 ){
			$from = date('Y-m-d', strtotime($to.' -366 days'));
			$clamped = TRUE;
		}

		$employee = $this->employees_mdl->byAccount($this->id_admin);

		$this->content_data = array(
			'from' => $from, 'to' => $to, 'today' => $today, 'clamped' => $clamped, 'employee' => $employee,
			'tips' => $employee ? $this->employees_mdl->tips($employee->id_employee, $from, $to) : NULL,
		);
		$this->renderPanel('my_tips');
	}
}
