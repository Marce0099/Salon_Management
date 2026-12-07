<!DOCTYPE html>
<html lang="es">
  <head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <!-- Meta, title, CSS, favicons, etc. -->
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title><?php echo htmlspecialchars($company_name); ?> - Sistema de Facturación</title>

    <!-- Bootstrap -->
    <link href="<?php echo base_url('assets/gentelella/vendors/bootstrap/dist/css/bootstrap.min.css'); ?>" rel="stylesheet">
    <!-- Font Awesome -->
    <link href="<?php echo base_url('assets/gentelella/vendors/font-awesome/css/font-awesome.min.css'); ?>" rel="stylesheet">
    <!-- NProgress -->
    <link href="<?php echo base_url('assets/gentelella/vendors/nprogress/nprogress.css'); ?>" rel="stylesheet">
    <!-- iCheck -->
    <link href="<?php echo base_url('assets/gentelella/vendors/iCheck/skins/flat/green.css'); ?>" rel="stylesheet">
    <link href="<?php echo base_url('assets/gentelella/vendors/iCheck/skins/flat/red.css'); ?>" rel="stylesheet">
	 <!-- animate -->
    <link href="<?php echo base_url('assets/gentelella/vendors/animate.css/animate.min.css'); ?>" rel="stylesheet">

    <!-- bootstrap-progressbar -->
    <link href="<?php echo base_url('assets/gentelella/vendors/bootstrap-progressbar/css/bootstrap-progressbar-3.3.4.min.css'); ?>" rel="stylesheet">
    <!-- JQVMap -->
    <link href="<?php echo base_url('assets/gentelella/vendors/jqvmap/dist/jqvmap.min.css'); ?>" rel="stylesheet"/>
    <!-- bootstrap-daterangepicker -->
    <link href="<?php echo base_url('assets/gentelella/vendors/bootstrap-daterangepicker/daterangepicker.css'); ?>" rel="stylesheet">

    <!-- pnotify -->
    <link href="<?php echo base_url('assets/gentelella/vendors/pnotify/dist/pnotify.css'); ?>" rel="stylesheet">
    <link href="<?php echo base_url('assets/gentelella/vendors/pnotify/dist/pnotify.buttons.css'); ?>" rel="stylesheet">
    <link href="<?php echo base_url('assets/gentelella/vendors/pnotify/dist/pnotify.brighttheme.css'); ?>" rel="stylesheet">

    <!-- Custom Theme Style -->
    <link href="<?php echo base_url('assets/gentelella/build/css/custom.css'); ?>" rel="stylesheet">
    <link href="<?php echo base_url('assets/css/admin.css'); ?>" rel="stylesheet">
    <link href="<?php echo base_url('assets/css/mobile.css'); ?>" rel="stylesheet">
    <link href="<?php echo base_url('assets/css/floor.css'); ?>" rel="stylesheet">
    <style>
        #low-stock-bell i{
            font-size: 18px;
            display: inline-block;
            margin-top: 4px;
        }
        .low-stock-badge{
            position: absolute;
            top: -6px;
            right: -10px;
            background: #e08e0b;
            color: #fff;
            border-radius: 10px;
            font-size: 11px;
            line-height: 1;
            padding: 2px 5px;
            font-weight: bold;
            z-index: 2;
        }
    </style>
    <?php $hdr_path = isset($_SERVER["PATH_INFO"]) ? rtrim($_SERVER["PATH_INFO"], "/") : ""; ?>
    <?php if(in_array($hdr_path, array("/panel", "/sales_report", "/reports"), true)) { ?>
    <link href="<?php echo base_url('assets/css/chart.css'); ?>" rel="stylesheet">
    <?php } ?>
    <!-- jQuery -->
    <script src="<?php echo base_url("assets/gentelella/vendors/jquery/dist/jquery.min.js"); ?>"></script>
    
    <script src="<?php echo base_url("assets/js/numeraljs.min.js"); ?>"></script>
    <script>window.FX = { rate: <?php echo (float) fx_rate(); ?>, buy: <?php echo (float) fx_rate(); ?>, showUsd: <?php echo show_usd() ? 'true' : 'false'; ?> };</script>
    <script src="<?php echo base_url("assets/js/money.js"); ?>"></script>
    <script src="<?php echo base_url("assets/js/bootbox.min.js"); ?>"></script>

    <!-- validation -->
    <script src="<?php echo base_url("assets/gentelella/vendors/parsleyjs/dist/parsley.min.js"); ?>"></script>
    <script src="<?php echo base_url("assets/gentelella/vendors/parsleyjs/src/i18n/es.js"); ?>"></script>
  </head>

  <body class="nav-md">
    <div class="container body">
      <div class="main_container">
        <div class="col-md-3 left_col menu_fixed">
          <span id="sidebar-scroll-up" class="sidebar-scroll-arrow sidebar-scroll-up"><i class="fa fa-chevron-up"></i></span>
          <div class="left_col scroll-view">
            <div class="navbar nav_title" style="border: 0;">
              <a href="<?php echo base_url(); ?>" class="site_title"><img src="<?php echo resolveLogoUrl('logo_header', 'logo.png'); ?>" alt=""></a>
            </div>

            <div class="clearfix"></div>

            <br />

            <!-- sidebar menu -->
            <div id="sidebar-menu" class="main_menu_side hidden-print main_menu">
              <div class="menu_section">
                <ul class="nav side-menu">
                  <li><a href="<?php echo base_url('panel'); ?>"><i class="fa fa-dashboard"></i> Panel</a></li>
                  <?php if(!$this->controller->is_admin()){ ?>
                  <li><a href="<?php echo base_url('my_tips'); ?>"><i class="fa fa-heart"></i> Mis propinas</a></li>
                  <?php } ?>
                  <li><a><i class="fa fa-th-large"></i> Mesas <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('floor'); ?>">Plano de mesas</a></li>
                      <li><a href="<?php echo base_url('reservations'); ?>">Reservas</a></li>
                      <?php if($this->controller->is_admin()){ ?>
                      <li><a href="<?php echo base_url('floor/editor'); ?>">Editar plano</a></li>
                      <?php } ?>
                    </ul>
                  </li>
                  <?php if($this->controller->is_admin()){ ?>
                  <li><a><i class="fa fa-dollar"></i> Ventas <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('sales/historial'); ?>">Historial</a></li>
                      <li><a href="<?php echo base_url('sales/register'); ?>">Registrar</a></li>
                      <li><a href="<?php echo base_url('sale_goals'); ?>">Meta Mensual</a></li>
                      <li><a href="<?php echo base_url('sales_report'); ?>">Reporte Detallado</a></li>
                      <!--<li><a href="<?php //echo base_url('sales/returns'); ?>">Devoluciones</a></li>-->
                    </ul>
                  </li>
                  <?php } ?>
                  <li><a><i class="fa fa-list"></i> Inventario <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('products'); ?>">Productos (con inventario)</a></li>
                      <li><a href="<?php echo base_url('services'); ?>">Platillos</a></li>
                      <?php if($this->controller->is_super()){ ?>
                      <li><a href="<?php echo base_url('products/register'); ?>">Registrar producto</a></li>
                      <li><a href="<?php echo base_url('products/register?is_service=1'); ?>">Registrar platillo</a></li>
                      <?php } ?>
                      <?php if($this->controller->is_admin()){ ?>
                      <li><a href="<?php echo base_url('ingredients'); ?>">Ingredientes</a></li>
                      <li><a href="<?php echo base_url('ingredients/purchase'); ?>">Compra de ingredientes</a></li>
                      <li><a href="<?php echo base_url('ingredients/count'); ?>">Conteo de ingredientes</a></li>
                      <li><a href="<?php echo base_url('ingredients/usage'); ?>">Consumo de ingredientes</a></li>
                      <li><a href="<?php echo base_url('modifiers'); ?>">Modificadores</a></li>
                      <li><a href="<?php echo base_url('shift_inventory'); ?>">Inventario de turno</a></li>
                      <?php if($this->controller->is_super()){ ?>
                      <li><a href="<?php echo base_url('storages'); ?>">Almacenes</a></li>
                      <?php } ?>
                      <?php } ?>
                      <?php if($this->controller->is_admin()){ ?>
                      <li><a href="<?php echo base_url('products/internalUse'); ?>">Uso interno</a></li>
                      <li><a href="<?php echo base_url('products/internal_use_list'); ?>">Historial de uso interno</a></li>
                      <?php } ?>
                    </ul>
                  </li>
                  <?php if($this->controller->is_admin()){ // waiters (trabajador) only see sales/cash/products ?>
                  <li><a><i class="fa fa-cutlery"></i> Categorías de menú <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('service_categories'); ?>">Lista</a></li>
                    </ul>
                  </li>
                  <li><a><i class="fa fa-truck"></i> Proveedores <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('providers'); ?>">Listado</a></li>
                      <li><a href="<?php echo base_url('providers/register'); ?>">Registrar</a></li>
                      <li><a href="<?php echo base_url('invoices'); ?>">Facturas</a></li>
                      <li><a href="<?php echo base_url('invoices/quick'); ?>">Registrar compra</a></li>
                      <li><a href="<?php echo base_url('cost_history'); ?>">Historial de costos</a></li>
                      <!--<li><a href="<?php //echo base_url('orders'); ?>">Pedidos</a></li>-->
                      <li><a href="<?php echo base_url('returns'); ?>">Devoluciones</a></li>
                    </ul>
                  </li>
                  <?php } ?>
                  <?php if($this->controller->is_admin()){ ?>
                  <li><a><i class="fa fa-money"></i> Caja <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <?php if($this->controller->is_super()){ ?><li><a href="<?php echo base_url('cash/state'); ?>">Estado</a></li><?php } ?>
                      <li><a href="<?php echo base_url('cash/open'); ?>">Abrir caja</a></li>
                      <li><a href="<?php echo base_url('cash/close'); ?>">Cerrar caja</a></li>
                      <li><a href="<?php echo base_url('cash/register_outcome'); ?>">Registrar egreso</a></li>
                      <?php if($this->controller->is_super()){ ?><li><a href="<?php echo base_url('cash/historial'); ?>">Historial</a></li><?php } ?>
                    </ul>
                  </li>
                  <?php } ?>
                  <?php if($this->controller->is_admin()){ ?>
                  <li><a href="<?php echo base_url('reports'); ?>"><i class="fa fa-bar-chart"></i> Reportes</a></li>
                  <li><a href="<?php echo base_url('audit'); ?>"><i class="fa fa-history"></i> Auditoría</a></li>
                  <li><a><i class="fa fa-users"></i> Meseros <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('employees'); ?>">Listado</a></li>
                      <li><a href="<?php echo base_url('employees/register'); ?>">Agregar</a></li>
                    </ul>
                  </li>
                  <?php } ?>
                  <?php if($this->controller->is_admin()){ ?>
                  <li><a><i class="fa fa-users"></i> Clientes <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('clients'); ?>">Listado</a></li>
                      <li><a href="<?php echo base_url('clients/register'); ?>">Agregar</a></li>
                    </ul>
                  </li>
                  <li><a><i class="fa fa-cog"></i> Ajustes <span class="fa fa-chevron-down"></span></a>
                    <ul class="nav child_menu">
                      <li><a href="<?php echo base_url('dollar_exchange'); ?>">Tipo de cambio</a></li>
                      <li><a href="<?php echo base_url('bank_account'); ?>">Cuentas Bancarias</a></li>
                      <li><a href="<?php echo base_url('settings'); ?>">Configuración general</a></li>
                      <li><a href="<?php echo base_url('printers'); ?>">Impresoras</a></li>
                      <li><a href="<?php echo base_url('printers/queue'); ?>">Cola de impresión</a></li>
                      <?php if($this->controller->is_super()){ ?>
                      <li><a href="<?php echo base_url('admins/list'); ?>">Administradores</a></li>
                      <?php } ?>
                    </ul>
                  </li>
                  <?php } ?>
                  <li><a href="<?php echo base_url('login/out'); ?>"><i class="fa fa-sign-out"></i> Salir</a></li>
                  <!--<li><a href="<?php //echo base_url('dollar_exchange'); ?>"><i class="fa fa-cog"></i> Tipo de cambio</a></li>-->
                </ul>
              </div>

            </div>
            <!-- /sidebar menu -->
          </div>
          <span id="sidebar-scroll-down" class="sidebar-scroll-arrow sidebar-scroll-down"><i class="fa fa-chevron-down"></i></span>
        </div>

        <!-- top navigation -->
        <div class="top_nav">
          <div class="nav_menu">
            <nav>
              <div class="nav toggle">
                <a id="menu_toggle"><i class="fa fa-bars"></i></a>
              </div>

              <div class="nav toggle">
                <a href="javascript:;" id="low-stock-bell">
                  <span style="position:relative; display:inline-block;">
                    <i class="fa fa-bell"></i>
                    <span id="low-stock-badge" class="low-stock-badge hide">0</span>
                  </span>
                </a>
              </div>

              <ul class="nav navbar-nav navbar-right">
                <li class="">
                  <a href="javascript:;" class="user-profile dropdown-toggle" data-toggle="dropdown" aria-expanded="false">
                    <i class="fa fa-user"></i> <?php echo $this->session->userdata('admin_name'); ?>
                    <span class=" fa fa-angle-down"></span>
                  </a>
                  <ul class="dropdown-menu dropdown-usermenu pull-right">
                    <li><a href="<?php echo base_url('login/out'); ?>"><i class="fa fa-sign-out pull-right"></i> Salir</a></li>
                  </ul>
                </li>
              </ul>
            </nav>
          </div>
        </div>
        <!-- /top navigation -->

        <?php $bn_path = isset($_SERVER['PATH_INFO']) ? $_SERVER['PATH_INFO'] : ''; ?>
        <!-- bottom navigation (phones/tablets only, see assets/css/mobile.css) -->
        <nav class="bottom-nav hidden-print">
          <a href="<?php echo base_url('floor'); ?>" class="<?php echo strpos($bn_path, '/floor') === 0 ? 'active' : ''; ?>"><i class="fa fa-th-large"></i>Mesas</a>
          <?php if($this->controller->is_admin()){ ?>
          <a href="<?php echo base_url('sales/register'); ?>" class="<?php echo strpos($bn_path, '/sales/register') === 0 ? 'active' : ''; ?>"><i class="fa fa-plus-circle"></i>Cobrar</a>
          <?php } ?>
          <?php if($this->controller->is_admin()){ ?>
          <a href="<?php echo base_url('sales/historial'); ?>" class="<?php echo strpos($bn_path, '/sales/historial') === 0 ? 'active' : ''; ?>"><i class="fa fa-list"></i>Ventas</a>
          <?php } ?>
          <?php if($this->controller->is_admin()){ ?>
          <a href="<?php echo base_url($this->controller->is_super() ? 'cash/state' : 'cash/open'); ?>" class="<?php echo strpos($bn_path, '/cash') === 0 ? 'active' : ''; ?>"><i class="fa fa-money"></i>Caja</a>
          <?php } ?>
          <a href="<?php echo base_url('reservations'); ?>" class="<?php echo strpos($bn_path, '/reservations') === 0 ? 'active' : ''; ?>"><i class="fa fa-calendar"></i>Reservas</a>
          <?php if(!$this->controller->is_admin()){ ?>
          <a href="<?php echo base_url('my_tips'); ?>" class="<?php echo strpos($bn_path, '/my_tips') === 0 ? 'active' : ''; ?>"><i class="fa fa-heart"></i>Propinas</a>
          <?php } ?>
          <a href="javascript:;" class="js-drawer-toggle"><i class="fa fa-bars"></i>Menú</a>
        </nav>
        <div class="drawer-overlay js-drawer-toggle"></div>
        <script>
          // phones/tablets: slide-in drawer instead of Gentelella's icon-only rail (capture phase beats its handler)
          (function(){
            function isSmall(){ return window.matchMedia('(max-width: 991px)').matches; }
            document.addEventListener('click', function(e){
              var t = e.target.closest ? e.target.closest('#menu_toggle, .js-drawer-toggle') : null;
              if( t && (isSmall() || t.classList.contains('js-drawer-toggle')) ){
                e.preventDefault(); e.stopPropagation(); e.stopImmediatePropagation();
                document.body.classList.toggle('drawer-open');
                return;
              }
              if( isSmall() && document.body.classList.contains('drawer-open') && e.target.closest && e.target.closest('.child_menu a[href]') ){
                document.body.classList.remove('drawer-open');
              }
            }, true);
          })();
        </script>

        <div class="modal fade" id="low-stock-modal" tabindex="-1" role="dialog">
          <div class="modal-dialog modal-lg" role="document">
            <div class="modal-content">
              <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                <h4 class="modal-title">Stock bajo (productos e ingredientes)</h4>
              </div>
              <div class="modal-body">
                <div style="max-height:400px;overflow-y:auto;">
                  <table class="table table-bordered table-hover table-condensed">
                    <thead>
                      <tr><th>Producto / ingrediente</th><th>Stock actual</th><th>Umbral</th></tr>
                    </thead>
                    <tbody id="low-stock-results"></tbody>
                  </table>
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Cerrar</button>
              </div>
            </div>
          </div>
        </div>

        <!-- page content -->
        <div class="right_col" role="main">