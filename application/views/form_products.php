<?php 
	
	if( isset($product) ){

		$url = base_url("products/edit/{$product->id_product}");
	}
	else{

		$url = base_url('products/register');
		$product = NULL;
	}
?>

<h4 class="section-title">Formulario de productos y platillos</h4>

<form id="form" action="" method="post" class="form-horizontal form-label-left" data-parsley-validate autocomplete="off" onsubmit="return false;">
	<div class="form-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="barcode">Código de barra:
        </label>
		<div class="col-md-6 col-sm-6 col-xs-12">
            <input type="text" name="barcode" id="barcode" class="form-control col-md-7 col-xs-12" value="<?php if($product){ echo $product->barcode; } ?>">
        </div>
	</div>
	<div class="form-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="name">Descripción:
        </label>
		<div class="col-md-6 col-sm-6 col-xs-12">
            <input type="text" name="name" id="name" required="required" class="form-control col-md-7 col-xs-12" value="<?php if($product){ echo $product->name; } ?>">
        </div>
	</div>
	<div class="form-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="price_cost">Precio de costo:
        </label>
		<div class="col-md-3 col-sm-4 col-xs-12">
            <div class="input-group">
                <span class="input-group-addon">C$</span>
                <input type="text" inputmode="decimal" data-parsley-type="number" name="price_cost" id="price_cost" class="form-control" required="true" value="<?php if($product){ echo fmt_plain($product->price_cost_cor, 2, 4); } ?>">
            </div>
        </div>
	</div>
	<div class="form-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="price_sell">Precio de venta:
        </label>
		<div class="col-md-3 col-sm-4 col-xs-12">
            <div class="input-group">
                <span class="input-group-addon">C$</span>
                <input type="text" inputmode="decimal" data-parsley-type="number" name="price_sell" id="price_sell" class="form-control" required="true" value="<?php if($product){ echo fmt_plain($product->price_sell_cor, 2, 2); } ?>">
            </div>
        </div>
	</div>
	<div class="form-group" id="stock-alert-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="stock_alert_threshold">Alerta de stock mínimo:
        </label>
		<div class="col-md-2 col-sm-3 col-xs-8">
            <input type="text" data-parsley-type="integer" name="stock_alert_threshold" id="stock_alert_threshold" class="form-control" value="<?php if($product && $product->stock_alert_threshold !== NULL){ echo $product->stock_alert_threshold; } ?>">
        </div>
	</div>
	<?php if( !$product ) : ?>
	<div class="form-group" id="stock-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="stock">Stock:
        </label>
		<div class="col-md-2 col-sm-3 col-xs-8">
            <input type="text" data-parsley-type="integer" name="stock" id="stock" class="form-control" value="<?php if($product){ echo $product->stock; }else{ echo '0'; } ?>">
        </div>
	</div>
	<input type="hidden" name="tk" value="<?php echo $tk; ?>">
	<?php endif; ?>
	<div class="form-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="id_provider">Proveedor:
        </label>
		<div class="col-md-2 col-sm-3 col-xs-8">
            <select name="id_provider" id="id_provider" class="form-control">
            	<option value="">---</option>
            	<?php foreach( $providers as $p ) : ?>
            	<option value="<?php echo $p->id_provider; ?>" <?php if($product && $product->id_provider==$p->id_provider) echo 'selected'; ?>>
            		<?php echo $p->provider; ?>
            	</option>
            	<?php endforeach; ?>
            </select>
        </div>
	</div>
	<div class="form-group">
		<div class="col-md-offset-3 col-sm-offset-3 col-md-9 col-sm-9">
            <div class="checkbox">
	        	<label style="padding-left: 0;">
	        		<input type="checkbox" class="flat flat-green" name="is_service" value="1" id="is_service" <?php if( $product && $product->is_service ){ echo 'checked'; } ?>> Platillo preparado al momento (sin inventario)
	        	</label>
	        </div>
        </div>
	</div>
	<?php $is_bundle = $product && $product->bundle_of !== NULL; ?>
	<div class="form-group" id="bundle-group">
		<div class="col-md-offset-3 col-sm-offset-3 col-md-9 col-sm-9 col-xs-12">
            <div class="checkbox">
	        	<label style="padding-left: 0;">
	        		<input type="checkbox" class="flat flat-green" name="is_bundle" value="1" id="is_bundle" <?php echo $is_bundle ? 'checked' : ''; ?>> Paquete de venta (se vende como N unidades de otro producto)
	        	</label>
	        </div>
	        <div id="bundle-fields" class="row" style="margin-top:8px;<?php echo $is_bundle ? '' : ' display:none;'; ?>">
	        	<div class="col-sm-6 col-xs-12" style="margin-bottom:6px;">
	        		<label for="bundle_base" style="font-weight:normal;">Producto base</label>
	        		<select name="bundle_base" id="bundle_base" class="form-control"<?php echo $is_bundle ? '' : ' disabled'; ?>>
	        			<option value="">---</option>
	        			<?php foreach( (isset($bundle_bases) ? $bundle_bases : array()) as $bb ) : ?>
	        			<option value="<?php echo (int) $bb->id_product; ?>"<?php echo ( $is_bundle && (int) $product->bundle_of === (int) $bb->id_product ) ? ' selected' : ''; ?>><?php echo htmlspecialchars($bb->name); ?> (stock <?php echo (int) $bb->stock; ?>)</option>
	        			<?php endforeach; ?>
	        		</select>
	        	</div>
	        	<div class="col-sm-3 col-xs-6">
	        		<label for="bundle_qty" style="font-weight:normal;">Unidades</label>
	        		<input type="text" inputmode="numeric" name="bundle_qty" id="bundle_qty" class="form-control" data-parsley-type="integer" data-parsley-min="2" data-parsley-max="1000" value="<?php echo $is_bundle ? (int) $product->bundle_units : ''; ?>"<?php echo $is_bundle ? '' : ' disabled'; ?>>
	        	</div>
	        	<p class="help-block col-xs-12">No tiene stock propio: cada venta descuenta las unidades del producto base y deja de estar disponible cuando el base no alcanza. Ej.: "Six-pack Toña" = 6 x Toña.</p>
	        </div>
        </div>
	</div>
	<div class="form-group">
		<div class="col-md-offset-3 col-sm-offset-3 col-md-6 col-sm-6">
            <div class="checkbox">
	        	<label style="padding-left: 0;">
	        		<input type="checkbox" class="flat flat-green" name="prints_kitchen" value="1" id="prints_kitchen" <?php if( !$product || $product->prints_kitchen ){ echo 'checked'; } ?>> Se imprime en cocina (comanda)
	        	</label>
	        </div>
        </div>
	</div>
	<?php $kps = isset($kitchen_printers) ? $kitchen_printers : array(); $cur_pr = $product ? (int) $product->id_printer : 0; ?>
	<div class="form-group" id="printer-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="id_printer">Impresora de comandas:
        </label>
		<div class="col-md-4 col-sm-6 col-xs-12">
            <select name="id_printer" id="id_printer" class="form-control">
            	<option value="">Según la categoría (o la predeterminada)</option>
            	<?php foreach( $kps as $kp ) : ?>
            	<option value="<?php echo (int) $kp->id_printer; ?>"<?php echo $cur_pr === (int) $kp->id_printer ? ' selected' : ''; ?>><?php echo htmlspecialchars($kp->name); ?></option>
            	<?php endforeach; ?>
            	<?php if( $cur_pr && !in_array($cur_pr, array_map(function($k){ return (int) $k->id_printer; }, $kps), TRUE) ) : ?>
            	<option value="" selected>(la impresora asignada ya no está activa: se usa la de la categoría)</option>
            	<?php endif; ?>
            </select>
            <p class="help-block">Ej.: una cerveza a la impresora del bar aunque su categoría imprima en cocina.</p>
        </div>
	</div>
	<div class="form-group" id="commission">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="commisssion_rate">Comision (%):
        </label>
		<div class="col-md-2 col-sm-3 col-xs-8">
            <input type="text" data-parsley-type="number" name="commisssion_rate" id="commisssion_rate" class="form-control" value="<?php if($product){ echo $product->commisssion_rate; }else{ echo '0'; } ?>">
        </div>
	</div>
	<div class="form-group" id="service-category-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12" for="service_category_name">Categoria:
        </label>
		<div class="col-md-3 col-sm-3 col-xs-8" style="position:relative;">
            <input type="text" id="service_category_name" class="form-control" autocomplete="off" value="<?php if($product && isset($product->name_category)){ echo $product->name_category; } ?>">
            <input type="hidden" name="id_service_category" id="id_service_category" value="<?php if($product && $product->id_service_category){ echo $product->id_service_category; } ?>">
            <ul class="dropdown-menu" id="service-category-dropdown" style="display:none; width:100%; max-height:200px; overflow-y:auto;"></ul>
        </div>
	</div>
	<div class="form-group" id="packs-group">
		<label class="control-label col-md-3 col-sm-3 col-xs-12">Presentaciones de compra:
		</label>
		<div class="col-md-8 col-sm-9 col-xs-12">
			<p class="text-muted" style="margin-top:7px;">Ej.: "Six-pack" = 6 unidades. Al recibir compras se ingresan presentaciones y el stock se suma en unidades.</p>
			<div id="packs-list">
				<?php foreach( (isset($packs) ? $packs : array()) as $pk ) : ?>
				<div class="row pack-row" style="margin-bottom:10px;">
					<input type="hidden" name="pack_ids[]" value="<?php echo (int)$pk->id_pack; ?>">
					<div class="col-xs-6 col-sm-3"><input type="text" name="pack_names[]" class="form-control" placeholder="Nombre" maxlength="60" value="<?php echo htmlspecialchars($pk->name); ?>"></div>
					<div class="col-xs-6 col-sm-2"><input type="text" name="pack_units[]" class="form-control" placeholder="Unidades" title="Unidades por presentación (2 o más)" data-parsley-type="integer" data-parsley-min="2" data-parsley-max="100000" value="<?php echo (int)$pk->units; ?>"></div>
					<div class="col-xs-5 col-sm-2"><input type="text" name="pack_costs[]" class="form-control" placeholder="Costo C$" inputmode="decimal" data-parsley-type="number" value="<?php echo $pk->price_cost_cor !== NULL ? fmt_plain($pk->price_cost_cor, 2, 2) : ''; ?>"></div>
					<div class="col-xs-5 col-sm-3"><input type="text" name="pack_barcodes[]" class="form-control" placeholder="Código barra" maxlength="20" value="<?php echo htmlspecialchars((string)$pk->barcode); ?>"></div>
					<div class="col-xs-2 col-sm-1 text-center"><a href="javascript:;" class="btn btn-link text-danger remove-pack" style="padding-left:0;padding-right:0;" title="Quitar presentación"><i class="fa fa-times"></i></a></div>
				</div>
				<?php endforeach; ?>
			</div>
			<a href="javascript:;" class="btn btn-default btn-sm" id="add-pack"><i class="fa fa-plus"></i> Agregar presentación</a>
		</div>
	</div>
	<div class="form-group">
		<div class="col-md-offset-3 col-sm-offset-3 col-md-3 col-sm-3">
			<button class="btn btn-success" id="btn-submit" type="submit">Guardar</button>
		</div>
	</div>
</form>


<div class="hidden" id="pack-template">
	<div class="row pack-row" style="margin-bottom:10px;">
		<input type="hidden" name="pack_ids[]" value="" disabled>
		<div class="col-xs-6 col-sm-3"><input type="text" name="pack_names[]" class="form-control" placeholder="Nombre" maxlength="60" disabled></div>
		<div class="col-xs-6 col-sm-2"><input type="text" name="pack_units[]" class="form-control" placeholder="Unidades" title="Unidades por presentación (2 o más)" data-parsley-type="integer" data-parsley-min="2" data-parsley-max="100000" disabled></div>
		<div class="col-xs-5 col-sm-2"><input type="text" name="pack_costs[]" class="form-control" placeholder="Costo C$" data-parsley-type="number" disabled></div>
		<div class="col-xs-5 col-sm-3"><input type="text" name="pack_barcodes[]" class="form-control" placeholder="Código barra" maxlength="20" disabled></div>
		<div class="col-xs-2 col-sm-1 text-center"><a href="javascript:;" class="btn btn-link text-danger remove-pack" style="padding-left:0;padding-right:0;" title="Quitar presentación"><i class="fa fa-times"></i></a></div>
	</div>
</div>

<script>
	const system = {
		'is_service' : $('#is_service').prop('checked')
	};

	function toggleCommission(element){
		const rate = $('#commisssion_rate');
		if(system.is_service){
			element.removeClass('hide');
			rate.prop('disabled', false);
		}else{
			element.addClass('hide');
			rate.prop('disabled', true);
		}
	}

	function toggleServiceCategory(element){
		if(system.is_service){
			element.removeClass('hide');
		}else{
			element.addClass('hide');
			$('#service_category_name').val('');
			$('#id_service_category').val('');
			$('#service-category-dropdown').hide().empty();
		}
	}

	function toggleStockAlert(element){
		if(system.is_service){
			element.addClass('hide');
			$('#stock_alert_threshold').val('');
		}else{
			element.removeClass('hide');
		}
	}

	function togglePacks(element){
		if(system.is_service){
			element.addClass('hide');
			element.find('input').prop('disabled', true);
		}else{
			element.removeClass('hide');
			element.find('input').prop('disabled', false);
		}
	}

	$('#add-pack').on('click', function(){
		var row = $('#pack-template .pack-row').clone();
		row.find('input').prop('disabled', false);
		$('#packs-list').append(row);
		row.find('input').first().focus();
	});

	$(document).on('click', '.remove-pack', function(){
		$(this).closest('.pack-row').remove();
	});

	/* sale pack: no own stock, no purchase presentations, no stock alert; never a dish */
	function toggleBundle(){
		var on = $('#is_bundle').prop('checked') && !system.is_service;
		$('#bundle-group').toggleClass('hide', system.is_service);
		$('#bundle-fields').toggle(on);
		$('#bundle_base, #bundle_qty').prop('disabled', !on);
		if( on ){
			$('#stock-group, #stock-alert-group, #packs-group').addClass('hide');
			$('#stock-group input, #stock_alert_threshold, #packs-group input').prop('disabled', true);
		}
		else if( !system.is_service ){
			$('#stock-group, #stock-alert-group, #packs-group').removeClass('hide');
			$('#stock-group input, #stock_alert_threshold').prop('disabled', false);
			$('#packs-list input').prop('disabled', false);
		}
	}
	$('#is_bundle').on('ifChanged change', toggleBundle);

	/* the printer only matters when the product prints a comanda */
	function togglePrinter(){ $('#printer-group').toggleClass('hide', !$('#prints_kitchen').prop('checked')); }
	$('#prints_kitchen').on('ifChanged change', togglePrinter);
	$(togglePrinter);

	$(document).ready(function() {
		togglePacks($('#packs-group'));
		toggleCommission($('#commission'));
		toggleServiceCategory($('#service-category-group'));
		toggleStockAlert($('#stock-alert-group'));
		toggleBundle();

		var params = new URLSearchParams(window.location.search);

		if( params.get('is_service') === '1' && !system.is_service ){

			// defer until after custom.js has initialized iCheck on this checkbox
			setTimeout(function(){
				$('#is_service').iCheck('check');
			}, 0);
		}
	});

	$('#is_service').on('ifChanged', function() {
		system.is_service = $(this).prop('checked');
		toggleCommission($('#commission'));
		toggleServiceCategory($('#service-category-group'));
		toggleStockAlert($('#stock-alert-group'));
		togglePacks($('#packs-group'));
		toggleBundle();
	});

	var _categoryTimer = null;
	var _categoryLastSelected = $('#service_category_name').val();

	function categorySearch(){

		var name = $('#service_category_name').val();
		var $dropdown = $('#service-category-dropdown');

		$.ajax({
			url : '<?php echo base_url('service_categories/search'); ?>',
			data : { name : name },
			type : 'post',
			dataType : 'json',
			success : function(data){

				$dropdown.empty();

				if( data.categories && data.categories.length ){

					$.each(data.categories, function(i, c){
						$('<li>').append(
							$('<a href="#">').text(c.name_category).on('click', function(ev){
								ev.preventDefault();
								$('#service_category_name').val(c.name_category);
								$('#id_service_category').val(c.id_service_category);
								_categoryLastSelected = c.name_category;
								$dropdown.hide().empty();
							})
						).appendTo($dropdown);
					});

					$dropdown.show();
				}
				else{

					$('<li class="disabled"><a href="#">Sin resultados</a></li>').appendTo($dropdown);
					$dropdown.show();
				}
			}
		});
	}

	$('#service_category_name').on('input', function(){

		if( $(this).val() !== _categoryLastSelected ){
			$('#id_service_category').val('');
		}

		clearTimeout(_categoryTimer);
		_categoryTimer = setTimeout(categorySearch, 300);
	});

	$('#service_category_name').on('focus', function(){

		if( !$(this).val() ){
			categorySearch();
		}
	});

	$('#service_category_name').on('blur', function(){

		var $field = $(this);

		// let a dropdown click register before we hide it
		setTimeout(function(){
			$('#service-category-dropdown').hide();
		}, 200);

		var name = $field.val();

		if( !name || $('#id_service_category').val() ){
			return;
		}

		$.ajax({
			url : '<?php echo base_url('service_categories/search'); ?>',
			data : { name : name, exact : 1 },
			type : 'post',
			dataType : 'json',
			success : function(data){

				if( data.category ){
					$field.val(data.category.name_category);
					$('#id_service_category').val(data.category.id_service_category);
					_categoryLastSelected = data.category.name_category;
				}
			}
		});
	});

	$('#form').parsley().on('field:validated', function() {

	    var ok = $('.parsley-error').length === 0;
	    $('.bs-callout-info').toggleClass('hidden', !ok);
	    $('.bs-callout-warning').toggleClass('hidden', ok);

	  })
	  .on('form:submit', function() {

	  	function doSave(){

	  		var btn = $('#btn-submit');
	  		var post = $('#form').serializeArray();

	  		btn.attr('disabled','true');

	  		$.ajax({

	  			url : '<?php echo $url; ?>',
	  			data : post,
	  			type : 'post',
	  			dataType : 'json',
	  			success : function(data){

	  				new PNotify({
		            	title: 'Notificación',
		            	text: data.message,
		            	type : data.type,
		            	styling : 'bootstrap3',
		            	delay : 3500
		        	});

		        	btn.removeAttr('disabled');

		        	if( data.type == 'success' && !data.edit ){

		        		// text fields only: blanking a checkbox's value made the next save post prints_kitchen = "" (= not printed)
		        		$('#form input, #form textarea').not(':checkbox, :radio').val('');
			        	$('#packs-list').empty();
			        	$('#bundle_base').val('');
			        	$('#id_printer').val('');
			        	if( $('#is_bundle').prop('checked') ){ $('#is_bundle').iCheck('uncheck'); }
			        	toggleBundle();

		        		var urlParams = new URLSearchParams(window.location.search);

		        		if( urlParams.get('is_service') === '1' ){

		        			$('#is_service').val('1');

		        			if( !$('#is_service').prop('checked') ){
		        				$('#is_service').iCheck('check');
		        			}

		        			system.is_service = true;
		        			toggleCommission($('#commission'));
		        			toggleServiceCategory($('#service-category-group'));

		        		}else{

		        			$('#is_service').iCheck('uncheck');
		        		}

		        		if( data.tk ){
		        			$('input[name="tk"]').val(data.tk);
		        		}
		        	}
	  			},
	  			error : function(){

	  				new PNotify({
		            	title: 'Notificación',
		            	text: 'Ha ocurrido un error guardando los datos',
		            	type : 'error',
		            	styling : 'bootstrap3',
		            	delay : 3500
		        	});

		        	btn.removeAttr('disabled');
	  			}
	  		});
	  	}

	  	var categoryName = $('#service_category_name').val();

	  	if( system.is_service && categoryName && !$('#id_service_category').val() ){

	  		$.ajax({
	  			url : '<?php echo base_url('service_categories/search'); ?>',
	  			data : { name : categoryName, exact : 1 },
	  			type : 'post',
	  			dataType : 'json',
	  			success : function(data){

	  				if( data.category ){
	  					$('#service_category_name').val(data.category.name_category);
	  					$('#id_service_category').val(data.category.id_service_category);
	  					_categoryLastSelected = data.category.name_category;
	  					doSave();
	  				}
	  				else{
	  					new PNotify({
			            	title: 'Notificación',
			            	text: 'La categoría ingresada no existe. Selecciónela de la lista o deje el campo vacío.',
			            	type : 'error',
			            	styling : 'bootstrap3',
			            	delay : 3500
			        	});
	  				}
	  			}
	  		});
	  	}
	  	else{

	  		doSave();
	  	}

	  	return false;

	  });
</script>