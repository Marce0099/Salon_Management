<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Fixes on top of the CodeIgniter 3.0.0 database session driver (system/ stays untouched).
 * Behaviour is covered by tools/test_sessions.php.
 */
class MY_Session_database_driver extends CI_Session_database_driver {

	public function __construct(&$params){

		parent::__construct($params);

		// Runs before session_start(). The id comes from the browser and ends up in SQL and in a VARCHAR(40) key:
		// anything that is not shaped like an id of ours is ignored and a fresh one is issued.
		$name = $this->_config['cookie_name'];

		if( isset($_COOKIE[$name]) && !(is_string($_COOKIE[$name]) && preg_match('/^[a-zA-Z0-9,-]{22,40}$/D', $_COOKIE[$name])) ){

			unset($_COOKIE[$name]);
		}
	}

	#[\ReturnTypeWillChange]
	public function read($session_id){

		// also runs after session_regenerate_id(): the flag of the previous id must not survive, or the new
		// session is "updated" instead of inserted and silently lost
		$this->_row_exists = FALSE;

		$data = parent::read($session_id);

		if( !$this->_row_exists ){ return $data; }

		// enforce the idle limit here: PHP's garbage collector only runs on about 1 request in 1000
		$row = $this->_db->select('timestamp')->from($this->_config['save_path'])->where('id', $session_id)->get()->row();

		if( $row && (int) $row->timestamp < time() - $this->_config['expiration'] ){

			$this->_db->delete($this->_config['save_path'], array('id' => $session_id));
			$this->_row_exists = FALSE;
			$this->_fingerprint = md5('');

			return '';
		}

		return $data;
	}

	protected function _cookie_destroy(){

		// the parent passes NULL as the value, deprecated since PHP 8.1: the notice breaks the redirect headers
		return setcookie($this->_config['cookie_name'], '', 1, $this->_config['cookie_path'], $this->_config['cookie_domain'], $this->_config['cookie_secure'], TRUE);
	}
}
