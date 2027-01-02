<?php
/** Test helper: relays 127.0.0.1:<listen> to 127.0.0.1:<target>, to make a database "come up late". php tcp_forward.php <listen> <target> <delay s> */
if( PHP_SAPI !== 'cli' ){ exit; }
list(, $listen, $target, $delay) = $argv;
sleep((int)$delay);
$server = stream_socket_server('tcp://127.0.0.1:'.(int)$listen);
if( !$server ){ exit(1); }
$peer = array(); $sock = array();
$end = time() + 120;   // never outlives a broken test run
while( time() < $end ){
	$read = $sock; $read[] = $server; $w = $x = NULL;
	if( !@stream_select($read, $w, $x, 1) ){ continue; }
	foreach( $read as $s ){
		if( $s === $server ){
			$in = @stream_socket_accept($server, 0);
			$out = $in ? @stream_socket_client('tcp://127.0.0.1:'.(int)$target) : FALSE;
			if( !$out ){ continue; }
			$sock[(int)$in] = $in; $sock[(int)$out] = $out;
			$peer[(int)$in] = $out; $peer[(int)$out] = $in;
			continue;
		}
		if( !isset($sock[(int)$s]) ){ continue; }
		$data = @fread($s, 65536);
		$to = $peer[(int)$s];
		if( $data === '' || $data === FALSE ){
			unset($sock[(int)$s], $sock[(int)$to], $peer[(int)$s], $peer[(int)$to]);
			fclose($s); fclose($to);
			continue;
		}
		for( $sent = 0; $sent < strlen($data); $sent += $n ){
			$n = @fwrite($to, substr($data, $sent));
			if( !$n ){ break; }
		}
	}
}
