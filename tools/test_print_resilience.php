<?php
/**
 * S1 print queue resilience against a real TCP "printer" (tools/lib/tcp_sink.php, scratch DB):
 * 20 queued jobs delivered in order with exact bytes, wrong port, nothing listening, printer that stops accepting data (full buffer / paper out),
 * printer that drops the connection, retry after recovery, double deliver / double reprint of the same job, a failed job never blocks the next one.
 *
 *   C:\xampp\php\php.exe tools\test_print_resilience.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';

fx_reset();
$CI->db->query('SET FOREIGN_KEY_CHECKS = 0'); $CI->db->query('DELETE FROM printers'); $CI->db->query('SET FOREIGN_KEY_CHECKS = 1');
$CI->load->library('printing');
$P = $CI->printing;
$php = PHP_BINARY;
$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'zz_sink_'.mt_rand(1000, 9999);
mkdir($tmp);

function sink($mode, $port){
	global $php, $tmp;
	$dir = $tmp.DIRECTORY_SEPARATOR.$mode.$port; @mkdir($dir);
	$p = proc_open('"'.$php.'" '.escapeshellarg(__DIR__.'/lib/tcp_sink.php').' '.$port.' '.$mode.' '.escapeshellarg($dir), array(0 => array('pipe', 'r'), 1 => array('file', 'NUL', 'w'), 2 => array('file', 'NUL', 'w')), $pipes);
	for( $i = 0; $i < 50 && !file_exists($dir.'/ready'); $i++ ){ usleep(100000); }
	return array($p, $dir, $pipes);
}
function sink_stop($s){ file_put_contents($s[1].'/stop', '1'); usleep(500000); @proc_terminate($s[0]); @proc_close($s[0]); }
function mk_printer($name, $port, $role = 'kitchen'){
	global $CI;
	$CI->db->insert('printers', array('name' => $name, 'role' => $role, 'conn_type' => 'network', 'address' => '127.0.0.1', 'port' => $port, 'paper_cols' => 32, 'active' => 1));
	return $CI->db->get_where('printers', array('id_printer' => $CI->db->insert_id()))->row();
}
function job($id){ global $CI; return $CI->db->get_where('print_jobs', array('id_job' => $id))->row(); }

$base = mt_rand(20000, 40000) & ~3; $GOOD = $base; $STALL = $base + 1; $CLOSE = $base + 2; $DEAD = $base + 3;   // random per run: a leftover sink of an earlier run cannot answer

// ===== 1. twenty queued jobs on a healthy printer =====
$s = sink('record', $GOOD);
$pr = mk_printer('ZZ Good', $GOOD);
$ids = array(); $sent = array();
for( $i = 1; $i <= 20; $i++ ){ $b = "JOB $i\n".str_repeat('x', $i * 37)."\x1d\x56\x00"; $sent[$i] = $b; $ids[$i] = $P->enqueue('kitchen', 'comanda', 'order', 900 + $i, 'ZZ job '.$i, $b, NULL, $pr); }
t_eq('20 jobs queued as pending', 20, fx_count('print_jobs', array('status' => 'pending')));
$ok = 0; foreach( $ids as $i => $id ){ $r = $P->deliver($id); if( $r[0] && $r[2] === 'printed' ){ $ok++; } }
t_eq('all 20 delivered', 20, $ok);
t_eq('all 20 marked printed, attempts = 1', 20, fx_count('print_jobs', array('status' => 'printed', 'attempts' => 1)));
$match = 0; foreach( $ids as $i => $id ){ $f = $s[1].'/conn_'.$i.'.bin'; if( file_exists($f) && file_get_contents($f) === $sent[$i] ){ $match++; } }
t_eq('printer received the 20 jobs in order with exact bytes (binary safe, 740 B max)', 20, $match);
$again = $P->deliver($ids[5]);
t_ok('delivering a printed job again is refused (no second copy)', !$again[0] && !file_exists($s[1].'/conn_21.bin'));
sink_stop($s);
$CI->db->query('UPDATE printers SET port = ? WHERE id_printer = ?', array($DEAD, $pr->id_printer));   // printer off = nothing listening
// printer off: a reprint fails (copy 1), a second reprint cancels the unprinted copy 1 so only one copy can ever come out
$rp1 = $P->reprint($ids[7], NULL);
t_eq('reprint with the printer off fails', 'failed', $rp1[3]);
$rp2 = $P->reprint($ids[7], NULL);
t_eq('first failed copy is cancelled by the second reprint', 'cancelled', job($rp1[2])->status);
t_eq('exactly one live copy of the reprint remains', 1, fx_count('print_jobs', array('ref_id' => 907, 'kind' => 'comanda', 'status' => 'failed')));
$rc = $P->deliver($rp1[2]);
t_ok('a cancelled copy cannot be retried', !$rc[0]);

// ===== 2. nothing listening / wrong port =====
$pd = mk_printer('ZZ Dead', $DEAD);
$t0 = microtime(TRUE);
$r = $P->send('kitchen', 'comanda', 'order', 950, 'ZZ dead', "dead\n", NULL, $pd);
$el = microtime(TRUE) - $t0;
t_eq('wrong port: state failed', 'failed', $r['state']);
t_ok('wrong port: error names host:port', strpos($r['error'], '127.0.0.1:'.$DEAD) !== FALSE, $r['error']);
t_ok('wrong port: answers fast (< 4 s)', $el < 4, round($el, 2).' s');
t_eq('wrong port: job failed with attempts 1 and last_error stored', array('failed', 1), array(job($r['id_job'])->status, (int) job($r['id_job'])->attempts));
t_ok('wrong port: last_error saved', job($r['id_job'])->last_error !== '' && job($r['id_job'])->last_error !== NULL);
$jobDead = $r['id_job'];

// failed job does not block the next one on a healthy printer
$s = sink('record', $GOOD);
$CI->db->query('UPDATE printers SET port = ? WHERE id_printer = ?', array($GOOD, $pr->id_printer));
$r2 = $P->send('kitchen', 'comanda', 'order', 951, 'ZZ after dead', "after\n", NULL, $pr);
t_eq('a failed job does not block a job to another printer', 'printed', $r2['state']);

// ===== 3. printer comes back: retry the failed job =====
$pd2 = $CI->db->query('UPDATE printers SET port = ? WHERE id_printer = ?', array($GOOD, $pd->id_printer));
$rr = $P->deliver($jobDead);
t_eq('retry of the failed job after the printer is fixed prints', 'printed', $rr[2]);
t_eq('retry increments attempts to 2', 2, (int) job($jobDead)->attempts);
t_eq('printed job has no last_error', NULL, job($jobDead)->last_error);
$rr2 = $P->deliver($jobDead);
t_ok('second retry of a printed job refused', !$rr2[0]);
sink_stop($s);

// ===== 4. printer that stops accepting data (buffer full / paper out) =====
$st = sink('stall', $STALL);
$ps = mk_printer('ZZ Stall', $STALL);
$big = str_repeat("0123456789abcdef", 1024 * 256); // 4 MB
$t0 = microtime(TRUE);
$r = $P->send('kitchen', 'comanda', 'order', 960, 'ZZ stall', $big, NULL, $ps);
$el = microtime(TRUE) - $t0;
t_eq('stalled printer: job failed', 'failed', $r['state']);
t_ok('stalled printer: message says it stopped accepting data with byte counts', preg_match('/stopped accepting data \(\d+ of '.strlen($big).' bytes sent\)/', $r['error']) === 1, $r['error']);
t_ok('stalled printer: gives up within IO timeout (< 12 s)', $el < 12, round($el, 2).' s');
sink_stop($st);

// ===== 5. printer drops the connection =====
$sc = sink('close', $CLOSE);
$pc = mk_printer('ZZ Close', $CLOSE);
$r = $P->send('kitchen', 'comanda', 'order', 970, 'ZZ close', "tiny\n", NULL, $pc);
t_ok('printer closing at once: either printed (tiny job) or failed with a message, never stuck in printing', in_array(job($r['id_job'])->status, array('printed', 'failed'), TRUE));
$r = $P->send('kitchen', 'comanda', 'order', 971, 'ZZ close big', $big, NULL, $pc);
t_ok('printer closing mid-job: failed with a message', $r['state'] === 'failed' && $r['error'] !== '', $r['state'].' '.$r['error']);
sink_stop($sc);

// ===== 6. bad addresses never hang or inject =====
foreach( array('bad host!' => 'Invalid printer address', '127.0.0.1;rm' => 'Invalid printer address', '' => 'Invalid printer address') as $addr => $msg ){
	$CI->db->query('UPDATE printers SET address = ? WHERE id_printer = ?', array($addr, $pd->id_printer));
	$r = $P->send('kitchen', 'comanda', 'order', 980, 'ZZ addr', "x\n", NULL, $CI->db->get_where('printers', array('id_printer' => $pd->id_printer))->row());
	t_ok('address "'.$addr.'" refused', $r['state'] === 'failed' && strpos($r['error'], 'Invalid') !== FALSE, $r['error']);
}
$CI->db->query('UPDATE printers SET address = "127.0.0.1", port = 70000 WHERE id_printer = ?', array($pd->id_printer));
$r = $P->send('kitchen', 'comanda', 'order', 981, 'ZZ port', "x\n", NULL, $CI->db->get_where('printers', array('id_printer' => $pd->id_printer))->row());
t_ok('port 70000 refused', $r['state'] === 'failed' && strpos($r['error'], 'Invalid') !== FALSE, $r['error']);

// ===== 7. no stuck jobs =====
t_eq('no job left in printing', 0, fx_count('print_jobs', array('status' => 'printing')));

@unlink($tmp.'/x');
fx_reset();
$CI->db->query('SET FOREIGN_KEY_CHECKS = 0'); $CI->db->query('DELETE FROM printers WHERE name LIKE "ZZ%"'); $CI->db->query('SET FOREIGN_KEY_CHECKS = 1');
t_done();
