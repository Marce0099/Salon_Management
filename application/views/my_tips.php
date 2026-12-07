<?php
function mt_cor($n){ return 'C$&nbsp;'.number_format((float) $n, 2); }
$presets = array(
	'Hoy'         => array($today, $today),
	'Ayer'        => array(date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))),
	'Esta semana' => array(date('Y-m-d', strtotime('monday this week')), $today),
	'Este mes'    => array(date('Y-m-01'), $today),
);
$dias = array('Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb');
?>
<style>
#mt-range .btn{ margin-bottom:6px; }
#mt-kpi .kpi-value{ font-size:26px; }
@media (max-width: 767px){
	#mt-range .form-control{ width:100%; margin-bottom:6px; }
	#mt-range label{ display:block; margin-top:4px; }
}
</style>

<div class="page-title" style="margin-bottom:10px;"><h3>Mis propinas</h3></div>
<div class="clearfix"></div>

<?php if( !$employee ) : ?>
	<div class="alert alert-info" id="mt-unlinked">
		Tu usuario todavía no está vinculado a un mesero, así que no hay propinas que mostrar.
		Pide a un administrador que lo vincule en <strong>Meseros &gt; Listado &gt; Editar &gt; Usuario del sistema</strong>.
	</div>
<?php else : ?>

<p class="text-muted" style="margin-top:-6px;">Mesero: <strong><?php echo htmlspecialchars($employee->name); ?></strong></p>

<form method="get" action="<?php echo base_url('my_tips'); ?>" class="form-inline" id="mt-range" style="margin-bottom:12px;">
	<label for="mt-from">Del</label> <input type="date" id="mt-from" name="from" class="form-control" value="<?php echo htmlspecialchars($from); ?>">
	<label for="mt-to">al</label> <input type="date" id="mt-to" name="to" class="form-control" value="<?php echo htmlspecialchars($to); ?>">
	<button type="submit" class="btn btn-primary">Ver</button>
	<?php foreach( $presets as $label => $r ) : ?>
	<a class="btn <?php echo ( $r[0] === $from && $r[1] === $to ) ? 'btn-info' : 'btn-default'; ?>" href="<?php echo base_url('my_tips?from='.$r[0].'&to='.$r[1]); ?>"><?php echo $label; ?></a>
	<?php endforeach; ?>
</form>
<?php if( $clamped ) : ?><p class="alert alert-warning">Se muestra como máximo un año: desde <?php echo date('d/m/Y', strtotime($from)); ?>.</p><?php endif; ?>

<div class="row" id="mt-kpi">
	<div class="col-sm-4 col-xs-12"><div class="panel panel-default kpi-tile"><div class="panel-heading"><i class="fa fa-heart"></i> Propinas</div>
		<div class="panel-body"><div class="kpi-value text-success" id="mt-total-tip"><?php echo mt_cor($tips['total']['tip']); ?></div>
		<div class="kpi-sub"><?php echo $from === $to ? date('d/m/Y', strtotime($from)) : date('d/m/Y', strtotime($from)).' – '.date('d/m/Y', strtotime($to)); ?></div></div></div></div>
	<div class="col-sm-4 col-xs-6"><div class="panel panel-default kpi-tile"><div class="panel-heading">Cuentas cobradas</div>
		<div class="panel-body"><div class="kpi-value" id="mt-total-sales"><?php echo (int) $tips['total']['sales']; ?></div></div></div></div>
	<div class="col-sm-4 col-xs-6"><div class="panel panel-default kpi-tile"><div class="panel-heading">Ventas atendidas</div>
		<div class="panel-body"><div class="kpi-value" style="font-size:20px;"><?php echo mt_cor($tips['total']['ventas']); ?></div><div class="kpi-sub">sin propina ni IVA</div></div></div></div>
</div>

<?php if( empty($tips['rows']) ) : ?>
	<p class="alert alert-info">No hay cuentas cobradas a tu nombre en este período.</p>
<?php else : ?>

	<?php if( count($tips['days']) > 1 ) : ?>
	<div class="x_panel">
		<div class="x_title"><h2 style="font-size:16px;">Por día</h2><div class="clearfix"></div></div>
		<table class="table table-striped table-condensed" id="mt-days">
			<thead><tr><th>Día</th><th class="text-right">Cuentas</th><th class="text-right">Propina</th></tr></thead>
			<tbody><?php foreach( $tips['days'] as $d => $v ) : ?>
				<tr><td><?php echo $dias[(int) date('w', strtotime($d))].' '.date('d/m', strtotime($d)); ?></td><td class="text-right"><?php echo (int) $v['sales']; ?></td><td class="text-right"><strong><?php echo mt_cor($v['tip']); ?></strong></td></tr>
			<?php endforeach; ?></tbody>
		</table>
	</div>
	<?php endif; ?>

	<div class="x_panel">
		<div class="x_title"><h2 style="font-size:16px;">Cuentas</h2><div class="clearfix"></div></div>
		<table class="table table-striped table-condensed" id="mt-rows">
			<thead><tr><th>Hora</th><th>Mesa</th><th class="text-right">Ventas</th><th class="text-right">Propina</th></tr></thead>
			<tbody><?php foreach( $tips['rows'] as $r ) : ?>
				<tr>
					<td><?php echo date($from === $to ? 'H:i' : 'd/m H:i', strtotime($r->date_time)); ?></td>
					<td><?php echo $r->table_label !== NULL ? htmlspecialchars($r->table_label).( $r->bill_label ? ' <small class="text-muted">'.htmlspecialchars($r->bill_label).'</small>' : '' ) : '<span class="text-muted">Mostrador</span>'; ?></td>
					<td class="text-right"><?php echo mt_cor($r->ventas); ?></td>
					<td class="text-right"><strong><?php echo mt_cor($r->tip); ?></strong></td>
				</tr>
			<?php endforeach; ?></tbody>
		</table>
	</div>
<?php endif; ?>

<?php endif; ?>
