<?php
/** Stand-in for the session library (CLI has no cookie): userdata() reads a plain array; t_login() switches the acting user. */
class CI_Harness_session{
	public $data = array('id_admin' => 1, 'admin_name' => 'harness', 'role' => 'super');
	public function userdata($k = NULL){ return $k === NULL ? $this->data : (isset($this->data[$k]) ? $this->data[$k] : NULL); }
	public function set_userdata($k, $v = NULL){ if( is_array($k) ){ $this->data = $k + $this->data; } else { $this->data[$k] = $v; } }
	public function unset_userdata($k){ unset($this->data[$k]); }
	public function sess_destroy(){ $this->destroyed = TRUE; }
	public $destroyed = FALSE;
	public function flashdata($k = NULL){ return NULL; }
	public function set_flashdata($k, $v = NULL){}
}
