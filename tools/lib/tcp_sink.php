<?php
/**
 * Tiny TCP server used by tools/test_print_resilience.php to act as a raw-9100 printer.
 *   php tcp_sink.php PORT MODE OUTDIR
 * MODE: record = save every connection's bytes to OUTDIR/conn_N.bin; stall = accept and never read (a printer whose buffer is full / paper out);
 *       close = accept and close at once. Exits after 120 s or when OUTDIR/stop exists.
 */
if( PHP_SAPI !== 'cli' ){ exit; }
list(, $port, $mode, $out) = $argv;
$srv = @stream_socket_server('tcp://127.0.0.1:'.(int) $port, $en, $es);
if( !$srv ){ fwrite(STDERR, "listen failed: $es\n"); exit(1); }
file_put_contents($out.'/ready', '1');
$n = 0; $held = array(); $end = time() + 120;
while( time() < $end && !file_exists($out.'/stop') ){
	$c = @stream_socket_accept($srv, 0.2);
	if( !$c ){ continue; }
	$n++;
	if( $mode === 'stall' ){ $held[] = $c; continue; }
	if( $mode === 'close' ){ fclose($c); continue; }
	stream_set_timeout($c, 2); $data = '';
	while( !feof($c) ){ $d = fread($c, 65536); if( $d === '' || $d === FALSE ){ $m = stream_get_meta_data($c); if( $m['timed_out'] ){ break; } continue; } $data .= $d; }
	file_put_contents($out.'/conn_'.$n.'.bin', $data); fclose($c);
}
