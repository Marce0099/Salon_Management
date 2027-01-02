<?php
/**
 * S1 paper width (migration 040 printers.paper_cols): every ticket is laid out for the paper of the printer it goes to.
 * Parses the REAL ESC/POS bytes of receipts, comandas, void slips and test pages stored in print_jobs (real HTTP on the scratch DB)
 * and asserts that no line (text size and font included) and no logo is wider than the print area, for 58 mm (32 cols),
 * 80 mm (42) and wide 80 mm (48). Also: helper edge cases, printer form validation, reprint of a job whose printer was switched off.
 *
 *   C:\xampp\php\php.exe tools\test_paper_width.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
require __DIR__.'/lib/http.php';

$PASS = 'zz-pass-'.mt_rand(1000, 9999);
fx_reset();
$CI->db->query('TRUNCATE TABLE ci_sessions');
$CI->db->query('SET FOREIGN_KEY_CHECKS = 0'); $CI->db->query('DELETE FROM printers'); $CI->db->query('SET FOREIGN_KEY_CHECKS = 1');
$CI->db->query('DELETE FROM employees WHERE name LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM clients WHERE name_client LIKE "ZZTEST%"');
$CI->db->query('DELETE FROM cash');
$CI->load->library('printing');
$P = $CI->printing;

/**
 * Walks ESC/POS bytes. Returns array('lines' => [[text, dots], ...], 'images' => [dotsWide, ...]).
 * dots = characters x glyph width (Font A 12, Font B 9) x width multiplier (GS ! n).
 */
function esc_parse($b){
	$lines = array(); $images = array(); $cur = ''; $curdots = 0; $mult = 1; $fontb = FALSE; $n = strlen($b); $i = 0;
	$flush = function() use (&$lines, &$cur, &$curdots){ if( $cur !== '' ){ $lines[] = array($cur, $curdots); } $cur = ''; $curdots = 0; };
	while( $i < $n ){
		$c = ord($b[$i]);
		if( $c === 0x1b ){
			$k = $b[$i + 1];
			if( $k === '@' ){ $mult = 1; $fontb = FALSE; $i += 2; }
			elseif( $k === '!' ){ $fontb = (ord($b[$i + 2]) & 1) === 1; $i += 3; }
			elseif( $k === 'M' ){ $fontb = ord($b[$i + 2]) === 1; $i += 3; }
			elseif( $k === 'd' || $k === 'J' ){ $flush(); $i += 3; } // feed n lines / n dots: ends the current line
			else{ $i += 3; } // E, a, -, 2, 3, t...: one parameter byte
		}
		elseif( $c === 0x1d ){
			$k = $b[$i + 1];
			if( $k === '!' ){ $mult = (ord($b[$i + 2]) >> 4) + 1; $i += 3; }
			elseif( $k === 'v' ){ $xl = ord($b[$i + 4]) + 256 * ord($b[$i + 5]); $yl = ord($b[$i + 6]) + 256 * ord($b[$i + 7]); $images[] = $xl * 8; $i += 8 + $xl * $yl; }
			elseif( $k === 'V' ){ $i += (ord($b[$i + 2]) >= 65) ? 4 : 3; }
			else{ $i += 3; }
		}
		elseif( $c === 0x0a ){ $flush(); $i++; }
		else{ $cur .= $b[$i]; $curdots += ($fontb ? 9 : 12) * $mult; $i++; }
	}
	$flush();
	return array('lines' => $lines, 'images' => $images);
}
function widest($parsed){ $m = 0; foreach( $parsed['lines'] as $l ){ $m = max($m, $l[1]); } foreach( $parsed['images'] as $w ){ $m = max($m, $w); } return $m; }
function last_job($kind, $where = ''){ global $CI; return $CI->db->query('SELECT * FROM print_jobs WHERE kind = ? '.$where.' ORDER BY id_job DESC LIMIT 1', array($kind))->row(); }

// ================= helpers =================
t_eq('cols(NULL) = default 42', 42, $P->cols(NULL));
t_eq('cols(32)', 32, $P->cols((object) array('paper_cols' => 32)));
t_eq('cols(0) falls back to 42', 42, $P->cols((object) array('paper_cols' => 0)));
t_eq('cols("abc") falls back to 42', 42, $P->cols((object) array('paper_cols' => 'abc')));
t_eq('cols(5) is raised to the minimum 24', 24, $P->cols((object) array('paper_cols' => 5)));
t_eq('cols(999) is capped at 64', 64, $P->cols((object) array('paper_cols' => 999)));
t_eq('cols(-3) is raised to 24', 24, $P->cols((object) array('paper_cols' => -3)));
t_eq('dots: 32 cols = 384, 48 cols = 576, 64 cols capped at 576', array(384, 576, 576), array($P->dots(32), $P->dots(48), $P->dots(64)));
t_eq('rule is exactly cols wide', 33, strlen($P->rule(32)));
t_eq('pair fits one line, right aligned', 'Total:'.str_repeat(' ', 12).'C$1,000.00'."\n", $P->pair('Total:', 'C$1,000.00', 28));
t_eq('pair too long goes on two lines, value right aligned', "Cambio:\n".str_pad('C$1,000.00 + $1,000.00', 24, ' ', STR_PAD_LEFT)."\n", $P->pair('Cambio:', 'C$1,000.00 + $1,000.00', 24));
t_eq('pair exactly full uses one line', 1, substr_count($P->pair('ab', 'cd', 5), "\n"));
$w = $P->wrap("uno dos tres cuatro cinco seis siete ocho nueve diez", 12);
t_ok('wrap never exceeds the width', max(array_map('strlen', $w)) <= 12, implode('|', $w));
$w = $P->wrap(str_repeat('X', 50), 16);
t_ok('wrap cuts a word longer than a line', max(array_map('strlen', $w)) <= 16 && count($w) === 4, implode('|', $w));
t_eq('wrap of empty / blank text = no lines', array(), $P->wrap("  \n \r\n", 10));
t_eq('wrap keeps paragraphs', array('a', 'b'), $P->wrap("a\nb", 10));
t_ok('wrap width 0 does not loop or crash', is_array($P->wrap('abc def', 0)));

// logo: scaled down to 70% of the print area, small ones untouched
$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR;
$big = $tmp.'zztest_logo_big.png'; $im = imagecreatetruecolor(709, 437); imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 200)); imagepng($im, $big);
$small = $tmp.'zztest_logo_small.png'; $im = imagecreatetruecolor(100, 60); imagefill($im, 0, 0, imagecolorallocate($im, 0, 0, 0)); imagepng($im, $small);
$tr = $tmp.'zztest_logo_alpha.png'; $im = imagecreatetruecolor(600, 300); imagealphablending($im, FALSE); imagesavealpha($im, TRUE); imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127)); imagepng($im, $tr);
foreach( array(32 => 268, 42 => 352, 48 => 403) as $cols => $max ){
	$img = $P->logo($big, $cols); $img->toRasterFormat();
	t_ok('709 px logo scaled to '.$max.' px for '.$cols.' cols', $img->getWidth() === $max && $img->getHeight() === (int) round(437 * $max / 709), $img->getWidth().'x'.$img->getHeight());
}
$sm = $P->logo($small, 48); $sm->toRasterFormat();
t_eq('a small logo is never enlarged', 100, $sm->getWidth());
$img = $P->logo($tr, 32); $raster = $img->toRasterFormat();
t_ok('a transparent logo prints white (no black block)', strlen(str_replace("\0", '', $raster)) === 0);
t_ok('missing logo file throws instead of printing garbage', (function() use ($P){ try{ $P->logo('C:/nope/none.png', 32); return FALSE; }catch( \Throwable $e ){ return TRUE; } })());

// test page per width
foreach( array(32, 42, 48) as $cols ){
	$row = (object) array('name' => 'ZZTEST P', 'role' => 'receipt', 'conn_type' => 'windows', 'address' => 'Caja', 'port' => 9100, 'paper_cols' => $cols);
	$parsed = esc_parse($P->testPage($row));
	t_ok('test page fits '.$cols.' cols', widest($parsed) <= $P->dots($cols), 'widest '.widest($parsed).' > '.$P->dots($cols));
}

// Windows offline check: fails OPEN (any doubt = print as usual) and never executes a hostile name
// (a printer that is really switched off was verified by hand on the real hardware: Win32_Printer.WorkOffline = True)
$t0 = microtime(TRUE);
t_eq('offline check: shell-injection style name is ignored', FALSE, $P->windowsOffline("x'; Start-Process calc; '"));
t_eq('offline check: smb path / LPT / COM / empty are not asked', array(FALSE, FALSE, FALSE, FALSE), array($P->windowsOffline('smb://h/p'), $P->windowsOffline('LPT1'), $P->windowsOffline('com3'), $P->windowsOffline('')));
t_ok('...and answered without spawning PowerShell (instant)', (microtime(TRUE) - $t0) < 0.5, round((microtime(TRUE) - $t0) * 1000).' ms');
t_eq('offline check: a printer Windows does not know is NOT reported offline', FALSE, $P->windowsOffline('ZZTEST-no-such-printer'));

// ================= HTTP: receipts, comandas, void slips =================
$cashier = fx_admin('administrador'); $waiter = fx_admin('trabajador'); $super = fx_admin('super');
$CI->db->where_in('id_admin', array($cashier, $waiter, $super))->update('admins', array('password' => password_hash($PASS, PASSWORD_BCRYPT)));
$ucash = $CI->db->get_where('admins', array('id_admin' => $cashier))->row()->username;
$usup = $CI->db->get_where('admins', array('id_admin' => $super))->row()->username;
$uw = $CI->db->get_where('admins', array('id_admin' => $waiter))->row()->username;
$CI->db->insert('employees', array('name' => 'ZZTEST mesero con un nombre largo largo largo', 'active' => 1)); $emp = (int) $CI->db->insert_id();
$CI->db->insert('clients', array('id_card_client' => 'ZZTEST'.mt_rand(1000, 9999), 'name_client' => 'ZZTEST Cliente', 'surname_client' => 'Muy Largo Apellido Compuesto Del Cliente', 'registered_client' => date('Y-m-d'), 'active' => 1)); $client = (int) $CI->db->insert_id();
$CI->db->insert('cash', array('open_date_time' => gmdate('Y-m-d H:i:s', time() - 3600), 'open_quantity' => '0', 'open_quantity_dollar' => '0', 'open_id_admin' => $cashier));
fx_setting('tip_enabled', '1'); fx_setting('tip_rate', '10'); fx_setting('tax_rate_iva', '15');
fx_setting('receipt_address', 'Iglesia El Calvario 1C y 10vrs al Este, frente a la farmacia, Leon-Nicaragua. Referencia larga');
fx_setting('receipt_tagline', 'Siente la Diferencia en cada bocado de la casa');
fx_setting('receipt_footer_notice', 'No se aceptan devoluciones despues de 24 horas de la compra');
fx_setting('receipt_footer_thanks', "Gracias por preferirnos!!\nLe esperamos pronto, vuelva siempre que quiera.");

$S = http_start(2);
$C = http_login($S[0], $ucash, $PASS); $U = http_login($S[0], $usup, $PASS); $W = http_login($S[1], $uw, $PASS);
function ajson($r){ $j = json_decode($r[1], TRUE); return is_array($j) ? $j : array('type' => 'NOT-JSON:'.$r[0], 'message' => substr(strip_tags($r[1]), 0, 120)); }
function printer($name, $role, $cols, $active = 1){
	global $CI;
	$CI->db->insert('printers', array('name' => $name, 'role' => $role, 'conn_type' => 'network', 'address' => '127.0.0.1', 'port' => 1, 'paper_cols' => $cols, 'active' => $active));
	return (int) $CI->db->insert_id();
}
$LONG = 'ZZTEST Hamburguesa especial de la casa con queso extra y tocino ahumado';
$WORD = 'ZZTEST'.str_repeat('Z', 45); // one unbroken word longer than any line

function pay_bill($cols){
	global $CI, $S, $C, $emp, $client, $LONG, $WORD, $REC;
	$CI->db->where('id_printer', $REC)->update('printers', array('paper_cols' => $cols));
	list($tab, $bill) = fx_tab('ZZTEST-'.mt_rand(100000, 999999));
	$CI->db->where('id_tab', $tab)->update('tabs', array('id_employee' => $emp));
	$p1 = fx_product($LONG, 1234.5, 50); $p2 = fx_product($WORD, 999.99, 50);
	$i1 = fx_item($tab, $bill, $p1, 3, 1234.5, $LONG); fx_item($tab, $bill, $p2, 2, 999.99, $WORD);
	$r = http_req($S[0], 'GET', '/sales/register?bill='.$bill, NULL, $C);
	$tk = http_tk($r[1]);
	$post = http_build_query(array('tk' => $tk, 'id_bill' => $bill, 'id_client' => $client, 'id_employee' => $emp, 'date_time' => date('d/m/Y'),
		'payment_method' => array('cash'), 'cordobas_input' => array('7129.35'), 'dolar_input' => array(''), 'account_number' => array(''),
		'cupon_code' => array(''), 'cupon_amount' => array(''), 'cupon_discount_rate' => array('')));
	return ajson(http_ajax($S[0], 'POST', '/sales/register', $post, $C));
}

$REC = printer('ZZTEST Caja', 'receipt', 42);
foreach( array(32, 42, 48) as $cols ){
	$before = (int) $CI->db->query('SELECT COALESCE(MAX(id_job),0) n FROM print_jobs')->row()->n;
	$j = pay_bill($cols);
	t_ok('checkout at '.$cols.' cols succeeds', $j['type'] === 'success', $j['type'].' '.(isset($j['message']) ? $j['message'] : ''));
	$jobs = $CI->db->query('SELECT * FROM print_jobs WHERE kind = "receipt" AND id_job > ? ORDER BY id_job', array($before))->result();
	t_ok('receipt + copy stored for '.$cols.' cols', count($jobs) >= 1, count($jobs).' jobs');
	foreach( $jobs as $k => $job ){
		$parsed = esc_parse($job->payload);
		$max = $P->dots($cols);
		if( getenv('ZZ_DUMP') && $cols === 32 && $k === 0 ){ foreach( $parsed['lines'] as $l ){ echo str_pad($l[1], 4), '|', $l[0], "|\n"; } }
		t_ok('receipt #'.($k + 1).' at '.$cols.' cols: widest line '.widest($parsed).' <= '.$max.' dots', widest($parsed) <= $max && count($parsed['lines']) > 10, 'widest '.widest($parsed));
		t_ok('receipt #'.($k + 1).' at '.$cols.' cols: logo present and <= print area', count($parsed['images']) === 1 && $parsed['images'][0] <= $max && $parsed['images'][0] > 0, json_encode($parsed['images']));
	}
	if( $cols === 32 ){
		$txt = implode("\n", array_map(function($l){ return $l[0]; }, esc_parse($jobs[0]->payload)['lines']));
		t_ok('32 cols: totals, tip, IVA and the long names are all present', strpos($txt, 'Total a pagar:') !== FALSE && strpos($txt, 'Propina') !== FALSE && strpos($txt, 'IVA') !== FALSE && strpos($txt, 'Hamburguesa') !== FALSE && strpos($txt, 'tocino') !== FALSE && strpos($txt, 'ahumado') !== FALSE);
		t_ok('32 cols: nothing lost from the unbroken word (all Z kept)', substr_count($txt, 'Z') >= 45, (string) substr_count($txt, 'Z'));
		t_ok('32 cols: address and phone are on separate lines', preg_match('/Direccion: .*\n.*Telefono:/s', $txt) === 1);
	}
}

// the same sale reprinted for ANOTHER paper keeps its stored bytes (a ticket is rendered once)
$old = last_job('receipt');
$CI->db->where('id_printer', $REC)->update('printers', array('paper_cols' => 32));
t_eq('stored bytes never change when the printer width changes later', bin2hex($old->payload), bin2hex($CI->db->query('SELECT payload FROM print_jobs WHERE id_job = ?', array($old->id_job))->row()->payload));

// ---- comandas for two printers of different width + void slip
$K32 = printer('ZZTEST Cocina 32', 'kitchen', 32); $K48 = printer('ZZTEST Barra 48', 'kitchen', 48);
$pd = fx_product($LONG.' con salsa picante de la casa', 10, 100, 1); $pw = fx_product($WORD, 10, 100, 1);
$bar = fx_product('ZZTEST Cerveza', 10, 100); $CI->db->where('id_product', $bar)->update('products', array('id_printer' => $K48, 'prints_kitchen' => 1));
$CI->db->query('UPDATE products SET id_printer = ? WHERE id_product IN (?, ?)', array($K32, $pd, $pw));
list($tab, $bill) = fx_tab('ZZTEST-LONG-TABLE-NAME');
$page = http_req($S[1], 'GET', '/kitchen/tab/'.$tab, NULL, $W);
$items = array(
	array('id_product' => $pd, 'quantity' => 2, 'notes' => 'Sin cebolla, bien cocida, la salsa aparte y mucho cuidado con el picante por favor', 'course' => 1, 'modifiers' => array()),
	array('id_product' => $pw, 'quantity' => 1, 'notes' => '', 'course' => 2, 'modifiers' => array()),
	array('id_product' => $bar, 'quantity' => 6, 'notes' => 'Bien fria', 'course' => 1, 'modifiers' => array()),
);
$j = ajson(http_ajax($S[1], 'POST', '/kitchen/send', array('tk' => http_tk($page[1]), 'id_tab' => $tab, 'id_bill' => 0, 'rid' => 'zzrid'.mt_rand(1000000, 9999999), 'items' => json_encode($items)), $W));
t_eq('send with long names for two printers succeeds', 'success', $j['type']);
$id_order = (int) $CI->db->query('SELECT MAX(id_order) n FROM orders_kitchen')->row()->n;
foreach( array($K32 => 32, $K48 => 48) as $pid => $cols ){
	$job = $CI->db->query('SELECT payload FROM print_jobs WHERE ref_type = "order" AND ref_id = ? AND id_printer = ?', array($id_order, $pid))->row();
	$parsed = $job ? esc_parse($job->payload) : array('lines' => array(), 'images' => array());
	t_ok('comanda for the '.$cols.'-col printer fits ('.widest($parsed).' <= '.$P->dots($cols).' dots)', $job && widest($parsed) <= $P->dots($cols) && count($parsed['lines']) > 5, $job ? 'widest '.widest($parsed) : 'no job');
}
$job32 = $CI->db->query('SELECT payload FROM print_jobs WHERE ref_type = "order" AND ref_id = ? AND id_printer = ?', array($id_order, $K32))->row();
$txt32 = implode("\n", array_map(function($l){ return $l[0]; }, esc_parse($job32->payload)['lines']));
if( getenv('ZZ_DUMP') ){ echo $txt32, "\n"; }
t_ok('32-col comanda keeps the whole note and the whole unbroken word', strpos($txt32, 'favor') !== FALSE && strpos($txt32, 'picante') !== FALSE && substr_count($txt32, 'Z') >= 45);

// void slip
$item = $CI->db->get_where('order_items', array('id_order' => $id_order, 'id_product' => $pd))->row();
$page = http_req($S[1], 'GET', '/kitchen/tab/'.$tab, NULL, $W);
$j = ajson(http_ajax($S[1], 'POST', '/kitchen/void_item', array('tk' => http_tk($page[1]), 'id_order_item' => $item->id_order_item, 'reason' => 'El cliente se arrepintio y pidio otra cosa completamente distinta', 'quantity' => 1), $W));
$slip = $CI->db->query('SELECT payload, id_printer FROM print_jobs WHERE ref_type = "void" ORDER BY id_job DESC LIMIT 1')->row();
$parsed = esc_parse($slip->payload);
t_ok('void slip on the 32-col printer fits', $j['type'] === 'success' && (int) $slip->id_printer === $K32 && widest($parsed) <= 384, $j['message'].' widest '.widest($parsed));

// ================= printer form =================
function save_printer($jar, $id, $extra, $S0){
	global $CI;
	$page = http_req($S0, 'GET', $id ? '/printers/edit/'.$id : '/printers/register', NULL, $jar);
	preg_match('/id="tk" value="([a-f0-9]{32})"/', $page[1], $tkm);
	$post = array_merge(array('tk' => isset($tkm[1]) ? $tkm[1] : '', 'name' => 'ZZTEST form '.mt_rand(1000, 9999), 'role' => 'receipt', 'conn_type' => 'windows', 'address' => 'Caja'), $extra);
	return ajson(http_ajax($S0, 'POST', '/printers/save/'.$id, $post, $jar));
}
function cols_of($id){ global $CI; return (int) $CI->db->get_where('printers', array('id_printer' => $id))->row()->paper_cols; }
$j = save_printer($U, 0, array('paper_cols' => '32'), $S[0]);
$new = (int) $CI->db->query('SELECT MAX(id_printer) n FROM printers')->row()->n;
t_ok('create with 58 mm', $j['type'] === 'success' && cols_of($new) === 32, $j['message']);
$j = save_printer($U, $new, array('paper_cols' => '48', 'name' => 'ZZTEST form renamed'), $S[0]);
t_ok('edit to 80 mm wide', $j['type'] === 'success' && cols_of($new) === 48, $j['message']);
$j = save_printer($U, $new, array('name' => 'ZZTEST form no field'), $S[0]);
t_ok('a post without the field keeps the current width', $j['type'] === 'success' && cols_of($new) === 48, $j['message']);
foreach( array('41' => '41', '0' => '0', '-32' => '-32', 'abc' => 'abc', 'SQL' => '32 OR 1=1', '999' => '999', '32.0' => '32.0', ' 32' => ' 32') as $label => $v ){
	$j = save_printer($U, $new, array('paper_cols' => $v), $S[0]);
	t_ok('refused paper width: '.$label, $j['type'] === 'error' && cols_of($new) === 48, $j['type'].' '.$j['message']);
}
$j = save_printer($U, $new, array('paper_cols' => array('32')), $S[0]);
t_ok('refused paper width: array', $j['type'] === 'error' && cols_of($new) === 48);
$n0 = fx_count('printers');
$j = save_printer($U, 0, array('paper_cols' => '77'), $S[0]);
t_ok('create with a bad width creates nothing', $j['type'] === 'error' && fx_count('printers') === $n0);
$j = save_printer($U, 0, array(), $S[0]);
$nn = (int) $CI->db->query('SELECT MAX(id_printer) n FROM printers')->row()->n;
t_ok('create without the field = 80 mm (42)', $j['type'] === 'success' && cols_of($nn) === 42, $j['message']);
$r = http_ajax($S[1], 'POST', '/printers/save/'.$new, array('tk' => 'x', 'name' => 'ZZTEST hack', 'role' => 'receipt', 'conn_type' => 'windows', 'address' => 'Caja', 'paper_cols' => '32'), $W);
t_ok('waiter cannot change a printer width', cols_of($new) === 48);
$page = http_req($S[0], 'GET', '/printers/edit/'.$new, NULL, $U);
t_ok('form shows the saved width selected', preg_match('/<option value="48" selected>/', $page[1]) === 1);
$page = http_req($S[0], 'GET', '/printers', NULL, $U);
t_ok('list shows the paper width', strpos($page[1], 'Papel 80 mm (48 col.)') !== FALSE && strpos($page[1], 'Papel 58 mm (32 col.)') !== FALSE);

// ================= reprint of a job whose printer was switched off (bug found on real hardware) =================
$old_printer = printer('ZZTEST Vieja', 'receipt', 32);
$CI->db->query('UPDATE printers SET active = 0 WHERE id_printer = ?', array($old_printer));
$CI->db->insert('print_jobs', array('id_printer' => $old_printer, 'printer_name' => 'ZZTEST Vieja', 'kind' => 'receipt', 'ref_type' => 'sale', 'ref_id' => 999001, 'title' => 'ZZTEST old', 'status' => 'cancelled'));
$id_old = (int) $CI->db->insert_id();
$CI->db->set('payload', 'UNHEX("1B40")', FALSE)->where('id_job', $id_old)->update('print_jobs');
$res = $P->reprint($id_old, NULL);
$new_job = $CI->db->get_where('print_jobs', array('id_job' => $res[2]))->row();
t_ok('reprint of a job whose printer is OFF goes to the active receipt printer', $new_job && (int) $new_job->id_printer !== $old_printer && $CI->db->get_where('printers', array('id_printer' => $new_job->id_printer))->row()->active == 1, $new_job ? $new_job->printer_name.' '.$new_job->last_error : 'no job');
t_ok('...and not as "Printer is disabled"', !$new_job || strpos((string) $new_job->last_error, 'disabled') === FALSE, $new_job ? (string) $new_job->last_error : '');
$CI->db->query('UPDATE printers SET active = 0 WHERE role = "receipt"');
$CI->db->insert('print_jobs', array('id_printer' => $old_printer, 'printer_name' => 'ZZTEST Vieja', 'kind' => 'receipt', 'ref_type' => 'sale', 'ref_id' => 999002, 'title' => 'ZZTEST old2', 'status' => 'cancelled'));
$id_old2 = (int) $CI->db->insert_id();
$CI->db->set('payload', 'UNHEX("1B40")', FALSE)->where('id_job', $id_old2)->update('print_jobs');
$res = $P->reprint($id_old2, NULL);
t_ok('with NO active receipt printer the reprint fails cleanly (a failed job, no exception)', $res[0] === FALSE && $res[3] === 'failed');

http_stop();

if( getenv('ZZ_KEEP') ){ http_stop(); t_done(); }
// leave the scratch DB neutral: leftover active kitchen printers on a closed port make every later send wait for refused connections
$CI->db->query('SET FOREIGN_KEY_CHECKS = 0'); $CI->db->query('DELETE FROM printers'); $CI->db->query('UPDATE products SET id_printer = NULL'); $CI->db->query('SET FOREIGN_KEY_CHECKS = 1');
$CI->db->query('TRUNCATE TABLE print_jobs');
@unlink($big); @unlink($small); @unlink($tr);
t_done();
