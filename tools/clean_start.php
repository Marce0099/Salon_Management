<?php
/**
 * Turns a COPY of the restaurant database into an empty starting database for real use (CLI only). It refuses the live one.
 *
 *   php tools/clean_start.php --db=<copy> [--logins=admin,cajero] --yes
 *
 * Go-live (stop Apache before the last step):
 *   php tools/backup.php backup                                   safety copy of the test data
 *   php tools/backup.php restore <that folder> --target=restaurant_clean
 *   php tools/clean_start.php --db=restaurant_clean --yes
 *   php tools/backup.php backup --source=restaurant_clean
 *   php tools/backup.php restore <the clean folder> --target=restaurant --yes
 *
 * KEEPS: menu (products, categories, recipes, ingredients, packs, modifiers), floor plan, settings, exchange rate,
 * local printers, the named logins and the default client. Stock and ingredient costs are reset.
 * EMPTIES: everything sold, bought, counted, printed or logged, plus bank accounts, suppliers, waiters and print stations.
 */
if( PHP_SAPI !== 'cli' ){ exit; }

define('BASEPATH', TRUE);
define('FCPATH', dirname(__DIR__).'/');
require_once dirname(__DIR__).'/application/config/env.php';

$EMPTY = array('audit_log', 'bank_account', 'bills', 'cash', 'ci_sessions', 'employees', 'goals', 'ingredient_movements', 'ingredient_purchase_lines', 'ingredient_purchases',
	'internal_use_products', 'internal_uses', 'inv_lines', 'inv_shift_storages', 'inv_shifts', 'inv_storages', 'invoice_products', 'invoices', 'order_item_ingredients',
	'order_item_modifiers', 'order_items', 'orders', 'orders_kitchen', 'orders_products', 'outcomes', 'print_agents', 'print_jobs', 'product_cost_history', 'providers',
	'returns', 'returns_products', 'sale_comments', 'sale_payments', 'sale_products', 'sale_split_lines', 'sales', 'table_reservations', 'tabs');
$KEEP = array('admins', 'clients', 'dining_tables', 'dollar_exchange', 'ingredient_components', 'ingredient_packs', 'ingredients', 'modifier_ingredients', 'modifiers',
	'printers', 'product_modifiers', 'product_packs', 'products', 'recipe_items', 'service_category', 'settings', 'table_areas');

// leftovers of testing, by name (inactive products go too)
$TEST_PRODUCTS    = array('Cono 2 pinos', 'Import Prueba C$', 'Prueba Cordoba');
$TEST_INGREDIENTS = array('Carne Test');
$TEST_CATEGORIES  = array('sopas');

function fail($msg){ fwrite(STDERR, "FAILED: $msg\n"); exit(1); }
set_exception_handler(function($e){ fail($e->getMessage()); });

$opt = array();
foreach( array_slice($argv, 1) as $a ){
	if( !preg_match('/^--(db|logins|yes)(?:=(.*))?$/s', $a, $m) ){ fail("unknown argument $a"); }
	$opt[$m[1]] = isset($m[2]) ? $m[2] : TRUE;
}
$db = isset($opt['db']) && is_string($opt['db']) ? $opt['db'] : '';
if( !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $db) ){ fail('usage: php tools/clean_start.php --db=<copy> [--logins=admin,cajero] --yes'); }
if( in_array(strtolower($db), array(strtolower(app_env('DB_NAME', 'restaurant')), 'restaurant', 'mysql', 'information_schema', 'performance_schema', 'phpmyadmin'), TRUE) ){
	fail("refusing $db: run this on a copy, never on the live database");
}
$logins = array_values(array_filter(array_map('trim', explode(',', isset($opt['logins']) && is_string($opt['logins']) ? $opt['logins'] : 'admin,cajero')), 'strlen'));
if( !$logins ){ fail('--logins needs at least one username'); }

$pdo = new PDO('mysql:host='.app_env('DB_HOSTNAME', 'localhost').';port='.app_env('DB_PORT', '3306').';dbname='.$db.';charset=utf8mb4',
	app_env('DB_USERNAME'), app_env('DB_PASSWORD'), array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

function in_list($pdo, $values){ return implode(',', array_map(array($pdo, 'quote'), $values)); }

// every check happens before the first change
$tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
$unknown = array_diff($tables, $EMPTY, $KEEP);
$missing = array_diff(array_merge($EMPTY, $KEEP), $tables);
if( $unknown ){ fail('no rule for table(s) '.implode(', ', $unknown).'; add them to $EMPTY or $KEEP'); }
if( $missing ){ fail('table(s) not found: '.implode(', ', $missing)); }

$found = $pdo->query('SELECT username, role FROM admins WHERE active = 1 AND username IN ('.in_list($pdo, $logins).')')->fetchAll(PDO::FETCH_KEY_PAIR);
foreach( $logins as $l ){ if( !isset($found[$l]) ){ fail("there is no active login '$l'"); } }
if( !in_array('super', $found, TRUE) ){ fail('--logins must include a super account'); }

$client = (int) $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'default_client_id'")->fetchColumn();
if( !$pdo->query("SELECT COUNT(*) FROM clients WHERE id_client = $client")->fetchColumn() ){ fail('the default client does not exist'); }

if( empty($opt['yes']) ){ fail("this ERASES data in $db. Add --yes"); }

$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach( $EMPTY as $t ){ $pdo->exec("TRUNCATE TABLE `$t`"); }
$pdo->exec('UPDATE products SET id_provider = NULL, stock = 0');
$pdo->exec("DELETE FROM printers WHERE conn_type = 'agent' OR active = 0");
$pdo->exec('UPDATE printers SET id_agent = NULL');
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); // from here the cascades must work

$pdo->beginTransaction();
$pdo->exec('DELETE FROM admins WHERE username NOT IN ('.in_list($pdo, $logins).')');
$pdo->exec("DELETE FROM clients WHERE id_client <> $client");
$pdo->exec('DELETE FROM products WHERE active = 0 OR name IN ('.in_list($pdo, $TEST_PRODUCTS).')');
$pdo->exec('DELETE FROM ingredients WHERE active = 0 OR name IN ('.in_list($pdo, $TEST_INGREDIENTS).')');
$pdo->exec('DELETE FROM service_category WHERE name_category IN ('.in_list($pdo, $TEST_CATEGORIES).') AND id_service_category NOT IN (SELECT id_service_category FROM products WHERE id_service_category IS NOT NULL)');
$pdo->exec('UPDATE ingredients SET stock = 0, cost_unit = NULL'); // costs came from test purchases
$pdo->commit();

// nothing may point at a row that is gone
$fks = $pdo->query('SELECT table_name t, column_name c, referenced_table_name rt, referenced_column_name rc FROM information_schema.key_column_usage
	WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
foreach( $fks as $f ){
	$n = (int) $pdo->query("SELECT COUNT(*) FROM `{$f['t']}` a LEFT JOIN `{$f['rt']}` b ON b.`{$f['rc']}` = a.`{$f['c']}` WHERE a.`{$f['c']}` IS NOT NULL AND b.`{$f['rc']}` IS NULL")->fetchColumn();
	if( $n ){ fail("$n row(s) of {$f['t']}.{$f['c']} point at a missing {$f['rt']}; do not use this database"); }
}

foreach( $KEEP as $t ){ printf("  %-22s %d\n", $t, $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn()); }
echo "OK $db is clean: ".count($EMPTY)." tables emptied, ".count($fks)." foreign keys checked\n";
