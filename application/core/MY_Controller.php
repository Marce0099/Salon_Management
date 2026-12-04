<?php (defined('BASEPATH')) OR exit('No direct script access allowed');

#[\AllowDynamicProperties]
class MY_Controller extends CI_Controller{
 
    public function __construct(){

    	parent::__construct();
    }
}

class Admin_Controller extends MX_Controller{

	protected $header_data = array();
	//protected $sidebar_data = array();
	protected $content_data = array();
	protected $footer_data = array();
	protected $id_admin = 0;
	protected $role = '';

	public function __construct(){

		parent::__construct();
		$this->id_admin = $this->session->userdata('id_admin');
		$this->role = $this->session->userdata('role');

		if( !$this->id_admin ){

			$this->endSession();
		}

		// the session only proves who logged in: whether the account still exists, and its role, are read live
		$account = $this->db->select('role, name, active')->get_where('admins', array('id_admin' => $this->id_admin))->row();

		if( !$account || !$account->active ){

			$this->endSession();
		}

		if( $account->role !== $this->role || $account->name !== $this->session->userdata('admin_name') ){

			$this->role = $account->role;
			$this->session->set_userdata('role', $account->role);
			$this->session->set_userdata('admin_name', $account->name);
		}

		$this->load->model('settings_mdl');
		$this->header_data['company_name'] = $this->settings_mdl->get('company_name', 'Conceptos');
	}

	/** No valid login: background requests get a 401 (footer.php sends the page to the login), pages are redirected. */
	private function endSession(){

		// leave no row behind, and do not touch the browser's cookie: a request still carrying the id from before
		// a new login can answer after that login and would overwrite the new cookie
		$this->session->sess_destroy();
		header_remove('Set-Cookie');

		if( $this->input->is_ajax_request() ){

			set_status_header(401);
			header('Content-Type: application/json; charset=utf-8');
			echo json_encode(array('type' => 'error', 'message' => 'Su sesión terminó, ingrese de nuevo'));
			exit;
		}

		redirect('login');
	}

	protected function renderPanel( $content_view = '' ){

		$content_view = empty($content_view) ? 'panel.php' : $content_view . '.php';
		//debug($this->content_data);
		$this->load->view('header',$this->header_data);
		//$this->load->view('sidebar',$this->sidebar_data);
		$this->load->view($content_view,$this->content_data);
		$this->load->view('footer',$this->footer_data);
	}

	public function get_userID(){
		return $this->id_admin;
	}

	public function is_admin(){
		return $this->role === 'administrador' || $this->role === 'super';
	}

	public function is_super(){
		return $this->role === 'super';
	}

}