<?php
/**
 * Money regression net: rounding, tip/IVA, equal split (floor + remainder), USD derivation. Runs against the scratch DB.
 *
 *   C:\xampp\php\php.exe tools\test_money.php
 */
require __DIR__.'/lib/boot.php';
require __DIR__.'/lib/fixtures.php';
$CI->load->model('bills_mdl');
$B = $CI->bills_mdl;
mt_srand(20261206);

// ---------- helpers: derivation / formatting ----------
t_eq('usd_to_cor rounds to cents', 37.1, usd_to_cor(1, 37.1));
t_eq('cor_to_usd 2 decimals', 2.70, cor_to_usd(100, 37.1));
t_eq('cor_to_usd uses a sale snapshot rate, not the live one', 4.00, cor_to_usd(100, 25));
t_eq('cor_to_usd with zero amount', 0.0, cor_to_usd(0, 37.1));
t_eq('fmt_plain 2 decimals', '1234.50', fmt_plain(1234.5));
t_eq('fmt_plain rounds half up', '0.01', fmt_plain(0.005));

// ---------- totals: tip / IVA each rounded to the cent and ADDED on top ----------
function bill_with($sub, $B, $n = 1){
	list($tab, $bill) = fx_tab('ZZTEST-'.mt_rand(1, 1e9));
	$p = fx_product('ZZTEST p', $sub, 100, 1);
	fx_item($tab, $bill, $p, 1, $sub);
	return $B->get($bill);
}

fx_reset();
fx_setting('tip_enabled', '1'); fx_setting('tip_rate', '10'); fx_setting('tax_rate_iva', '15');
$b = bill_with(100, $B);
$t = $B->totals($b);
t_eq('subtotal 100', 100.00, $t['subtotal']);
t_eq('tip 10% of 100', 10.00, $t['tip']);
t_eq('iva 15% of 100', 15.00, $t['iva']);
t_eq('total = sub + tip + iva', 125.00, $t['total']);

$b = bill_with(0.05, $B);
$t = $B->totals($b);
t_eq('tip on 5 cents rounds to 0.01 (0.005 up)', 0.01, $t['tip']);   // each component rounded on its own
t_eq('iva on 5 cents = 0.01 (0.0075)', 0.01, $t['iva']);

$b = bill_with(33.33, $B);
$t = $B->totals($b);
t_eq('tip 10% of 33.33 = 3.33', 3.33, $t['tip']);
t_eq('iva 15% of 33.33 = 5.00 (4.9995)', 5.00, $t['iva']);
t_eq('total 33.33+3.33+5.00', 41.66, $t['total']);

fx_setting('tip_enabled', '0');
$t = $B->totals($B->get($b->id_bill));
t_eq('tip disabled = 0 whatever the rate', 0.0, $t['tip']);
fx_setting('tip_enabled', '1'); fx_setting('tip_rate', '0'); fx_setting('tax_rate_iva', '0');
$t = $B->totals($B->get($b->id_bill));
t_eq('zero rates: total = subtotal', 33.33, $t['total']);

// empty bill
list($tab, $emptyBill) = fx_tab('ZZTEST-empty');
$t = $B->totals($B->get($emptyBill));
t_eq('empty bill totals 0', 0.0, $t['total']);
$res = $B->splitEqual($emptyBill, 2);
t_ok('cannot split an empty bill', $res[0] === FALSE);

// ---------- equal split: parts always add up to the parent to the cent ----------
$rates = array(array(0, 0), array(10, 0), array(10, 15), array(12.5, 15), array(7.5, 13), array(100, 100));
$cases = 0; $bad = array();
foreach( $rates as $rt ){
	fx_setting('tip_enabled', '1'); fx_setting('tip_rate', $rt[0]); fx_setting('tax_rate_iva', $rt[1]);
	$subs = array(0.01, 0.02, 0.03, 0.99, 1.00, 10.00, 33.33, 99.99, 100.00, 1234.57, 99999.99);
	for( $i = 0; $i < 12; $i++ ){ $subs[] = mt_rand(1, 9999999) / 100; }
	foreach( $subs as $sub ){
		foreach( array(2, 3, 4, 7, 13, 20) as $parts ){
			$b = bill_with($sub, $B);
			$parent = $B->totals($B->get($b->id_bill));
			$r = $B->splitEqual($b->id_bill, $parts);
			if( !$r[0] ){ $bad[] = "split refused sub=$sub parts=$parts"; continue; }
			$kids = $CI->db->where('parent_bill', $b->id_bill)->order_by('id_bill')->get('bills')->result();
			$sum = array('subtotal' => 0, 'tip' => 0, 'iva' => 0, 'total' => 0);
			$first = NULL; $maxdiff = 0;
			foreach( $kids as $k ){
				$kt = $B->totals($k);
				foreach( $sum as $f => $_ ){ $sum[$f] += cents($kt[$f]); }
				if( $first === NULL ){ $first = $kt; }
			}
			foreach( $sum as $f => $c ){
				if( $c !== cents($parent[$f]) ){ $bad[] = "$f sum $c != ".cents($parent[$f])." (sub=$sub parts=$parts tip={$rt[0]} iva={$rt[1]})"; }
			}
			if( count($kids) !== $parts ){ $bad[] = "kids ".count($kids)." != $parts"; }
			// each non-last share is the floor; the last part differs by at most (parts-1) cents
			$lastT = $B->totals(end($kids));
			if( cents($lastT['subtotal']) - cents($first['subtotal']) > $parts - 1 || cents($lastT['subtotal']) < cents($first['subtotal']) ){ $bad[] = "last share not within remainder bound sub=$sub parts=$parts"; }
			foreach( $kids as $k ){ if( $B->totals($k)['total'] < 0 ){ $bad[] = 'negative share'; } }
			$cases++;
		}
	}
}
t_ok("equal split invariants hold in $cases random/boundary cases", !$bad, implode(' | ', array_slice($bad, 0, 5)));

// exact documented example: 100.00 / 3 = 33.33, 33.33, 33.34
fx_setting('tip_rate', '0'); fx_setting('tax_rate_iva', '0');
$b = bill_with(100, $B);
$B->splitEqual($b->id_bill, 3);
$kids = $CI->db->where('parent_bill', $b->id_bill)->order_by('id_bill')->get('bills')->result();
t_eq('100/3 first share', 33.33, $B->totals($kids[0])['subtotal']);
t_eq('100/3 last share takes remainder', 33.34, $B->totals($kids[2])['subtotal']);

// ---------- split guards ----------
$r = $B->splitEqual($b->id_bill, 2);
t_ok('an already split bill cannot be split again', $r[0] === FALSE);
$kid = $kids[0];
$r = $B->splitEqual($kid->id_bill, 2);
t_ok('a child bill cannot be split', $r[0] === FALSE);
$r = $B->undoSplit($b->id_bill);
t_ok('undo split works while nothing is paid', $r[0] === TRUE, json_encode($r));
t_eq('undo split removes the children', 0, (int) $CI->db->where('parent_bill', $b->id_bill)->count_all_results('bills'));
t_eq('undo split reopens the parent', 'open', $B->get($b->id_bill)->status);

// money never stored with more than 2 decimals (unit_price is DECIMAL(12,2): a third decimal must round, not stay)
$p = fx_product('ZZTEST precision', 1, 5, 1);
list($tab, $bill) = fx_tab('ZZTEST-prec');
$id = fx_item($tab, $bill, $p, 3, 0.335);
t_eq('DECIMAL(12,2) stores 0.335 as 0.34 (MariaDB rounds half up)', '0.34', $CI->db->get_where('order_items', array('id_order_item' => $id))->row()->unit_price);

fx_reset();
t_done();
