<?php if(!defined('BASEPATH')){ exit(); }

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

class MY_PHPMailer{

	const TIMEOUT = 10; // seconds; PHPMailer's default (300) would freeze the cash screen when the mail server is unreachable

	private $phpmailer;
	private $missing = array(); // settings without which nothing can be sent

	public function __construct(){

		require_once('PHPMailer/PHPMailer.php');
		require_once('PHPMailer/SMTP.php');
		require_once('PHPMailer/Exception.php');

		$this->phpmailer = new PHPMailer(true);

		$CI =& get_instance();
		$CI->config->load('email');

		try {

			foreach( array('smtp_host' => 'EMAIL_HOST', 'smtp_user' => 'EMAIL_USERNAME', 'smtp_pass' => 'EMAIL_PASSWORD') as $item => $key ){
				if( trim((string) $CI->config->item($item)) === '' ){ $this->missing[] = $key; }
			}

			$this->phpmailer->isSMTP();
			$this->phpmailer->Timeout    = self::TIMEOUT;
			// the wait for a server reply has its own limit, also 300 s by default
			$this->phpmailer->getSMTPInstance()->Timelimit = self::TIMEOUT;
			$this->phpmailer->Host       = $CI->config->item('smtp_host');
			$this->phpmailer->SMTPAuth   = true;
			$this->phpmailer->Username   = $CI->config->item('smtp_user');
			$this->phpmailer->Password   = $CI->config->item('smtp_pass');
			$this->phpmailer->SMTPSecure = 'tls';
			$this->phpmailer->Port       = $CI->config->item('smtp_port');
			$this->phpmailer->isHTML(true);
			$this->phpmailer->CharSet    = 'UTF-8';
			$this->phpmailer->setFrom(
				$CI->config->item('from_email'),
				$CI->config->item('from_name')
			);

		} catch (Exception $e) {
            log_message('error', 'PHPMailer init error: ' . $e->getMessage());
        }
	}

	public function toOwner(){
		// app_env(), not getenv(): the values of .env are never put into the process environment
		$owner = trim(app_env('OWNER_EMAIL'));
		if( $owner === '' ){ $this->missing[] = 'OWNER_EMAIL'; }
		if( $this->missing ){
			throw new Exception('Mail is not configured, missing in .env: '.implode(', ', $this->missing));
		}
		$this->phpmailer->addAddress($owner);
	}

	public function sendCloseCash( $email_html ){

		$this->toOwner();
		$this->phpmailer->Subject = 'Reporte de cierre de caja';
		$this->phpmailer->Body = $email_html;
		$this->phpmailer->send();
	}

	public function sendOpenCash( $email_html ){

		$this->toOwner();
		$this->phpmailer->Subject = 'Se ha abierto caja';
		$this->phpmailer->Body = $email_html;
		$this->phpmailer->send();
	}

	public function AddAttachment( $path ){

		$this->phpmailer->AddAttachment($path);
	}

	public function sendMail( $to, $subject, $message ){

		$this->phpmailer->addAddress($to);
		$this->phpmailer->Subject = $subject;
		$this->phpmailer->Body = $message;

		$sent = $this->phpmailer->send();

		if( !$sent ){
			log_message('error', 'PHPMailer send failed to ' . $to . ': ' . $this->phpmailer->ErrorInfo);
		} else {
			log_message('info', 'PHPMailer sent to ' . $to);
		}

		$this->phpmailer->ClearAllRecipients();

	}

	public function close(){

		$this->phpmailer->SmtpClose();
	}
}
