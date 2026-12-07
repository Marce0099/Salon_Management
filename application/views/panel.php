  <div class="row">

    <div class="col-md-3 col-sm-6">
      <a href="<?php echo base_url('floor'); ?>" style="text-decoration:none; color:inherit;">
        <div class="panel panel-default kpi-tile">
          <div class="panel-heading"><i class="fa fa-th-large"></i> Mesas ocupadas</div>
          <div class="panel-body">
            <div class="kpi-value <?php echo $live['occupied'] > 0 ? 'text-warning' : 'text-success'; ?>"><?php echo $live['occupied']; ?> / <?php echo $live['tables']; ?></div>
            <div class="kpi-sub">Reservas pendientes hoy: <?php echo $live['reservations']; ?></div>
          </div>
        </div>
      </a>
    </div>

    <div class="col-md-3 col-sm-6">
      <a href="<?php echo base_url('floor'); ?>" style="text-decoration:none; color:inherit;">
        <div class="panel panel-default kpi-tile">
          <div class="panel-heading"><i class="fa fa-cutlery"></i> <?php echo $is_admin ? 'Consumo abierto' : 'Mis cuentas abiertas'; ?></div>
          <div class="panel-body">
            <div class="kpi-value">C$&nbsp;<?php echo number_format($live['consumption_cor'], 2); ?></div>
            <div class="kpi-sub"><?php echo $is_admin ? 'En mesas aún sin cobrar' : 'En tus mesas aún sin cobrar'; ?></div>
          </div>
        </div>
      </a>
    </div>

    <?php if( $my_tips !== NULL ) : ?>
    <div class="col-md-3 col-sm-6">
      <a href="<?php echo base_url('my_tips'); ?>" id="panel-my-tips" style="text-decoration:none; color:inherit;">
        <div class="panel panel-default kpi-tile">
          <div class="panel-heading"><i class="fa fa-heart"></i> Mis propinas hoy</div>
          <div class="panel-body">
            <div class="kpi-value text-success">C$&nbsp;<?php echo number_format($my_tips['tip'], 2); ?></div>
            <div class="kpi-sub"><?php echo (int) $my_tips['sales']; ?> cuenta(s) cobrada(s) · ver detalle</div>
          </div>
        </div>
      </a>
    </div>
    <?php endif; ?>

  </div>

  <div class="row">

    <?php if( $this->controller->is_admin() ) : ?>
    <div class="col-md-3">
      <a href="<?php echo base_url($this->controller->is_super() ? 'cash/state' : ($open_cash ? 'cash/close' : 'cash/open')); ?>" style="text-decoration:none; color:inherit;">
        <div class="panel panel-default kpi-tile">
          <div class="panel-heading"><i class="fa fa-money"></i> Caja</div>
          <div class="panel-body">
            <?php if( $open_cash ) : ?>
              <div class="kpi-value text-success">Abierta</div>
              <div class="kpi-sub">
                <?php if( $this->controller->is_super() ) : ?>
                Ventas de la caja: <?php echo $cash_movements['sales_num_total']; ?>
                (C$<?php echo number_format($cash_movements['sales_total_cordobas'],2); ?>)
                <?php endif; ?>
              </div>
            <?php else : ?>
              <div class="kpi-value text-danger">Cerrada</div>
              <div class="kpi-sub">No hay caja abierta hoy</div>
            <?php endif; ?>
          </div>
        </div>
      </a>
    </div>
    <?php endif; ?>

    <div class="col-md-3">
      <a href="javascript:;" id="panel-low-stock-tile" style="text-decoration:none; color:inherit;">
        <div class="panel panel-default kpi-tile">
          <div class="panel-heading"><i class="fa fa-bell"></i> Stock bajo</div>
          <div class="panel-body">
            <div class="kpi-value <?php echo $low_stock_count > 0 ? 'text-warning' : 'text-success'; ?>"><?php echo $low_stock_count; ?></div>
            <div class="kpi-sub">Producto(s) por debajo del umbral de alerta</div>
          </div>
        </div>
      </a>
    </div>

    <?php if( $is_admin ) : ?>
    <div class="col-md-3">
      <a href="<?php echo base_url('sale_goals'); ?>" style="text-decoration:none; color:inherit;">
        <div class="panel panel-default kpi-tile">
          <div class="panel-heading"><i class="fa fa-bullseye"></i> Meta del mes</div>
          <div class="panel-body">
            <?php if( $goal_progress['amount'] === NULL ) : ?>
              <div class="kpi-value text-muted">—</div>
              <div class="kpi-sub">Sin meta definida para este mes</div>
            <?php else :
              $pct = $goal_progress['percent'];
              $pct_class = $pct >= 100 ? 'text-success' : ( $pct >= 70 ? 'text-warning' : 'text-danger' );
            ?>
              <div class="kpi-value <?php echo $pct_class; ?>"><?php echo number_format($pct,1); ?>%</div>
              <div class="kpi-sub">
                <?php echo fmt_cor_pair($goal_progress['sales']); ?> de
                <?php echo fmt_cor_pair($goal_progress['amount']); ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </a>
    </div>
    <?php endif; ?>

  </div>

  <div class="row">
    <?php if( $is_admin ) : ?>
    <div class="col-md-6">
      <div class="graph" id="showSalesGraph">
        <h3 class="graph_tittle">Tendencia de ventas (C$)</h3>
        <canvas></canvas>
      </div> <!-- .graph -->
    </div>
    <div class="col-md-6">
      <div class="graph" id="showPaymentMethodGraph">
        <h3 class="graph_tittle">Ingresos por método de pago</h3>
        <canvas></canvas>
        <div class="graph_legend"></div>
      </div> <!-- .graph -->
    </div>

    <?php endif; ?>

    <?php if( $is_admin ) : ?>
    <div class="col-md-6">
      <div class="graph" id="showGoalsGraph">
        <h3 class="graph_tittle">Meta vs. ventas reales (C$)</h3>
        <canvas></canvas>
        <select></select>
        <div class="graph_legend"></div>
      </div> <!-- .graph -->
    </div>
    <div class="col-md-6">
      <div class="graph" id="showSalesByEmployeeGraph">
        <h3 class="graph_tittle">Ventas por mesero (C$)</h3>
        <canvas></canvas>
      </div> <!-- .graph -->
    </div>

    <?php endif; ?>

    <div class="col-md-6">
      <div class="graph" id="showTopSoldGraph">
        <h3 class="graph_tittle">Top 10 productos y platillos más vendidos</h3>
        <canvas></canvas>
      </div> <!-- .graph -->
    </div>
    <?php if( $is_admin ) : ?>
    <div class="col-md-6">
      <div class="graph" id="showNewClientsGraph">
        <h3 class="graph_tittle">Clientes nuevos por mes</h3>
        <canvas></canvas>
      </div> <!-- .graph -->
    </div>
    <?php endif; ?>
  </div>

  <script>
    document.getElementById('panel-low-stock-tile').addEventListener('click', function(){
      document.getElementById('low-stock-bell').click();
    });
  </script>
