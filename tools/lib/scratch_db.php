<?php
/** Builds the scratch database from the live schema (structure + reference rows). Only ever touches a database whose name ends in _test. */

function scratch_db_ensure($root, $testDb, $live){

	require_once $root.'/application/config/env.php';
	if( $live === $testDb ){ exit("Refusing: scratch DB equals the live DB\n"); }

	$pdo = new PDO('mysql:host='.app_env('DB_HOSTNAME', 'localhost').';port='.app_env('DB_PORT', '3306'), app_env('DB_USERNAME'), app_env('DB_PASSWORD'),
		array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

	$exists = $pdo->query('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = '.$pdo->quote($testDb))->fetchColumn() > 0;
	$stale  = FALSE;
	if( $exists ){
		// rebuild when the live schema has tables the scratch one lacks (new migration)
		$a = $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '.$pdo->quote($live))->fetchColumn();
		$b = $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = '.$pdo->quote($testDb))->fetchColumn();
		$stale = ($a != $b);
		if( !$stale ){   // a new column in an existing table (migration) must also trigger a rebuild
			$ca = $pdo->query('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '.$pdo->quote($live))->fetchColumn();
			$cb = $pdo->query('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = '.$pdo->quote($testDb))->fetchColumn();
			$stale = ($ca != $cb);
			if( !$stale ){   // a column whose type changed (e.g. DECIMAL widened) too
				$q = 'SELECT MD5(GROUP_CONCAT(CONCAT(table_name, column_name, column_type) ORDER BY table_name, column_name)) FROM information_schema.columns WHERE table_schema = ';
				$pdo->exec('SET SESSION group_concat_max_len = 16777216');
				$stale = ($pdo->query($q.$pdo->quote($live))->fetchColumn() !== $pdo->query($q.$pdo->quote($testDb))->fetchColumn());
			}
		}
	}
	if( $exists && !$stale && !getenv('TEST_REBUILD') ){ return; }

	$bin = 'C:/xampp/mysql/bin/';
	// the port too: without it these commands would reach the default server whatever DB_PORT says
	$auth = ' -h '.escapeshellarg(app_env('DB_HOSTNAME', 'localhost')).' -P '.(int)app_env('DB_PORT', '3306').' -u '.escapeshellarg(app_env('DB_USERNAME')).(app_env('DB_PASSWORD') !== '' ? ' -p'.escapeshellarg(app_env('DB_PASSWORD')) : '');
	$pdo->exec('DROP DATABASE IF EXISTS `'.$testDb.'`');
	$pdo->exec('CREATE DATABASE `'.$testDb.'` CHARACTER SET utf8 COLLATE utf8_general_ci');
	$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'scratch_'.getmypid().'.sql';

	// structure + routines/triggers, then data of the reference tables only
	$ref = array('settings', 'dollar_exchange', 'service_category', 'products');
	$cmd = $bin.'mysqldump'.$auth.' --default-character-set=utf8mb4 --routines --triggers --no-data '.escapeshellarg($live).' > '.escapeshellarg($tmp);
	exec($cmd, $o, $rc); if( $rc ){ exit("mysqldump failed\n"); }
	$cmd = $bin.'mysqldump'.$auth.' --default-character-set=utf8mb4 --no-create-info --skip-triggers '.escapeshellarg($live).' '.implode(' ', $ref).' >> '.escapeshellarg($tmp);
	exec($cmd, $o, $rc); if( $rc ){ exit("mysqldump (data) failed\n"); }
	exec($bin.'mysql'.$auth.' --default-character-set=utf8mb4 '.escapeshellarg($testDb).' < '.escapeshellarg($tmp), $o, $rc);
	@unlink($tmp);
	if( $rc ){ exit("loading scratch DB failed\n"); }
	fwrite(STDERR, "scratch DB `$testDb` rebuilt from `$live`\n");
}
