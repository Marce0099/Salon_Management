<div class="page-title" style="margin-bottom:6px;">
	<h3 style="display:inline-block;">Mesa <?php echo htmlspecialchars($tab->table_label); ?>
		<small><?php echo htmlspecialchars($tab->area_name); ?> · <?php echo htmlspecialchars((string) $tab->waiter); ?> · <?php echo (int) $tab->guests; ?> <i class="fa fa-user"></i></small></h3>
	<span class="pull-right">
		<a href="<?php echo base_url('bills/tab/'.(int) $tab->id_tab); ?>" class="btn btn-default"><i class="fa fa-files-o"></i> Cuentas</a>
		<a href="<?php echo base_url('floor'); ?>" class="btn btn-default"><i class="fa fa-arrow-left"></i> Plano</a>
	</span>
</div>
<div class="clearfix"></div>

<div class="row">
	<!-- menu browser -->
	<div class="col-md-7">
		<input type="search" id="m-search" class="form-control" placeholder="Buscar en el menú..." style="margin-bottom:8px;">
		<div class="area-tabs" id="m-cats"></div>
		<div id="m-grid" class="menu-grid"></div>
	</div>

	<!-- cart + consumption -->
	<div class="col-md-5">
		<div class="x_panel" id="order-panel">
			<div class="x_title"><h2 style="font-size:16px;">Nuevo pedido</h2><button type="button" class="btn btn-default pull-right" id="sheet-close" aria-label="Cerrar pedido"><i class="fa fa-times"></i></button><div class="clearfix"></div></div>
			<?php if( count($open_bills) > 1 ) : ?>
			<div class="form-group"><label for="cart-bill">Cargar a la cuenta</label>
				<select id="cart-bill" class="form-control">
					<?php foreach( $open_bills as $ob ) : ?><option value="<?php echo (int) $ob->id_bill; ?>"><?php echo htmlspecialchars($ob->label); ?></option><?php endforeach; ?>
				</select></div>
			<?php endif; ?>
			<div id="cart"><p class="text-muted">Toque un producto para agregarlo.</p></div>
			<button type="button" class="btn btn-success btn-block btn-lg" id="btn-send" disabled><i class="fa fa-cutlery"></i> Enviar a cocina</button>
		</div>

		<div class="x_panel">
			<div class="x_title"><h2 style="font-size:16px;">Consumo de la mesa</h2>
				<span class="pull-right" style="font-size:16px;"><strong id="tab-total">C$&nbsp;<?php echo number_format($total, 2); ?></strong></span><div class="clearfix"></div></div>
			<?php if( empty($orders) ) : ?>
			<p class="text-muted">Aún no se ha enviado nada a cocina.</p>
			<?php endif; ?>
			<?php foreach( $orders as $o ) : ?>
			<div class="order-block">
				<div class="order-head">
					<span class="pull-right">
						<a href="<?php echo base_url('kitchen/ticket/'.(int) $o->id_order); ?>" class="btn btn-xs btn-default" target="_blank"><i class="fa fa-file-text-o"></i></a>
						<button type="button" class="btn btn-xs btn-default js-reprint" data-id="<?php echo (int) $o->id_order; ?>"><i class="fa fa-print"></i> Reimprimir</button>
					</span>
					<strong>Pedido #<?php echo (int) $o->id_order; ?></strong>
					<span class="text-muted"><?php echo date('h:i A', strtotime($o->created_at)); ?></span>
					<?php if( $o->print_status === 'printed' ) : ?><span class="label label-success">Impreso</span>
					<?php elseif( $o->print_status === 'failed' ) : ?><span class="label label-danger" title="<?php echo htmlspecialchars((string) $o->print_error); ?>">No impreso</span>
					<?php elseif( $o->print_status === 'pending' ) : ?><span class="label label-warning" title="Se imprimirá cuando la estación esté conectada">En espera</span>
					<?php elseif( $o->print_status === 'skipped' ) : ?><span class="label label-default">Sin cocina</span><?php endif; ?>
				</div>
				<ul class="list-unstyled">
				<?php foreach( $o->items as $i ) : ?>
					<li class="<?php echo $i->status === 'void' ? 'item-void' : ''; ?>">
						<?php echo (int) $i->quantity; ?> × <?php echo htmlspecialchars($i->product_name); ?>
						<span class="text-muted">C$&nbsp;<?php echo number_format($i->quantity * $i->unit_price, 2); ?></span>
						<?php if( $i->course > 1 ) : ?><span class="label label-info">T<?php echo (int) $i->course; ?></span><?php endif; ?>
						<?php foreach( $i->mods as $mod_text ) : ?><br><small class="text-info"><i class="fa fa-asterisk"></i> <?php echo htmlspecialchars($mod_text); ?></small><?php endforeach; ?>
						<?php if( $i->notes ) : ?><br><small class="text-muted"><i class="fa fa-comment-o"></i> <?php echo htmlspecialchars($i->notes); ?></small><?php endif; ?>
						<?php if( $i->status === 'void' ) : ?><br><small class="text-danger">Anulado: <?php echo htmlspecialchars((string) $i->void_reason); ?></small>
						<?php else : ?>
							<button type="button" class="btn btn-xs btn-link js-replace" data-id="<?php echo (int) $i->id_order_item; ?>" data-qty="<?php echo (int) $i->quantity; ?>" data-product="<?php echo (int) $i->id_product; ?>" data-name="<?php echo htmlspecialchars($i->product_name); ?>">Cambiar</button>
							<button type="button" class="btn btn-xs btn-link text-danger js-void" data-id="<?php echo (int) $i->id_order_item; ?>" data-qty="<?php echo (int) $i->quantity; ?>" data-name="<?php echo htmlspecialchars($i->product_name); ?>">Anular</button>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
				</ul>
			</div>
			<?php endforeach; ?>
		</div>
	</div>
</div>

<!-- phones/tablets: order bar over the bottom nav; tapping it slides #order-panel up -->
<div id="sheet-backdrop"></div>
<button type="button" id="cart-bar" class="hidden-print">
	<span class="cb-text"><span id="cb-last" aria-live="polite"></span><span id="cb-sum"></span></span>
	<span class="cb-open">Ver pedido <i class="fa fa-chevron-up"></i></span>
</button>

<style>
	.menu-grid{ display:grid; grid-template-columns:repeat(auto-fill,minmax(130px,1fr)); gap:8px; }
	.menu-item{ position:relative; background:#fff; border:1px solid #d5dde5; border-radius:6px; padding:10px 8px; text-align:center; cursor:pointer; min-height:78px; user-select:none; touch-action:manipulation; -webkit-tap-highlight-color:transparent; transition:transform .1s; }
	.menu-item:active{ background:#e8f7f3; transform:scale(.95); }
	.menu-item.disabled:active{ background:#fff; transform:none; }
	.menu-item.picked{ border-color:#1ABB9C; box-shadow:0 0 0 1px #1ABB9C; }
	.menu-item.tapped{ animation:mi-tap .45s ease-out; }
	@keyframes mi-tap{ 0%{ transform:scale(.92); background:#1ABB9C; } 50%{ transform:scale(1.05); background:#b9ebe0; } 100%{ transform:scale(1); background:#fff; } }
	.mi-badge{ position:absolute; top:-6px; right:-4px; min-width:26px; height:26px; line-height:22px; padding:0 6px; border-radius:13px; border:2px solid #fff; background:#E74C3C; color:#fff; font-weight:700; font-size:13px; }
	.mi-badge.bump{ animation:mi-bump .4s ease-out; }
	@keyframes mi-bump{ 0%{ transform:scale(.6); } 55%{ transform:scale(1.5); } 100%{ transform:scale(1); } }
	#cart-bar, #sheet-backdrop, #sheet-close{ display:none; }
	@media (max-width:991px){
		body.has-cart .right_col{ padding-bottom:calc(150px + env(safe-area-inset-bottom)) !important; }
		body.has-cart #cart-bar{ display:flex; }
		#cart-bar{ position:fixed; left:0; right:0; bottom:calc(56px + env(safe-area-inset-bottom)); z-index:1029; align-items:center; justify-content:space-between; gap:10px; min-height:60px; padding:8px 14px; border:0; background:#168f77; color:#fff; text-align:left; box-shadow:0 -2px 8px rgba(0,0,0,.25); }
		#cart-bar.warn{ background:#c0640a; }
		#cart-bar.flash{ animation:cb-flash .45s ease-out; }
		.cb-text{ min-width:0; flex:1 1 auto; }
		#cb-last, #cb-sum{ display:block; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
		#cb-last{ font-size:15px; font-weight:700; }
		#cb-sum{ font-size:13px; }
		.cb-open{ flex:0 0 auto; font-weight:700; }
		#order-panel{ position:fixed; left:0; right:0; bottom:0; top:8%; z-index:1042; margin:0; padding:10px 12px calc(10px + env(safe-area-inset-bottom)); display:flex; flex-direction:column; border-radius:14px 14px 0 0; transform:translateY(105%); visibility:hidden; transition:transform .22s ease-out, visibility 0s linear .22s; }
		body.sheet-open #order-panel{ transform:none; visibility:visible; transition:transform .22s ease-out; }
		body.sheet-open{ overflow:hidden; }
		body.sheet-open #sheet-backdrop{ display:block; position:fixed; top:0; right:0; bottom:0; left:0; z-index:1041; background:rgba(0,0,0,.5); }
		#order-panel .x_title h2{ line-height:44px; margin:0; }
		#order-panel #sheet-close{ display:inline-block; margin:0; }
		#order-panel #cart{ flex:1 1 auto; min-height:0; overflow-y:auto; -webkit-overflow-scrolling:touch; overscroll-behavior:contain; }
		#order-panel #btn-send{ flex:0 0 auto; margin:8px 0 0; }
	}
	@keyframes cb-flash{ 0%{ filter:brightness(1.6); } 100%{ filter:brightness(1); } }
	.menu-item.disabled{ opacity:.45; cursor:not-allowed; }
	.menu-item .mi-name{ font-weight:600; line-height:1.2; }
	.menu-item .mi-price{ color:#1ABB9C; font-weight:700; }
	.menu-item .mi-stock{ font-size:11px; color:#999; }
	.cart-line{ border-bottom:1px solid #eee; padding:8px 0; }
	.cart-line .qty{ display:inline-flex; align-items:center; gap:6px; }
	.cart-line .qty button{ width:40px; height:40px; min-height:0; padding:0; }
	.order-block{ border-top:1px solid #eee; padding:8px 0; }
	.item-void{ text-decoration:line-through; opacity:.6; }
	.item-void small{ text-decoration:none; display:inline-block; }
	.swap-modal .sw-cats{ display:flex; gap:6px; overflow-x:auto; padding-bottom:6px; margin-bottom:6px; }
	.swap-modal .sw-cats .btn{ white-space:nowrap; flex:0 0 auto; }
	.swap-modal .sw-cats .btn.active{ background:#1ABB9C; border-color:#1ABB9C; color:#fff; }
	.swap-modal .sw-grid{ max-height:42vh; overflow-y:auto; -webkit-overflow-scrolling:touch; }
	.swap-modal .sw-foot{ margin-top:10px; border-top:1px solid #eee; padding-top:8px; }
	.swap-modal .sw-step{ display:inline-flex; align-items:center; gap:6px; margin:0 14px 6px 0; }
	.swap-modal .sw-step button{ width:40px; height:40px; min-height:0; padding:0; }
	.swap-modal .sw-step b{ min-width:24px; text-align:center; }
</style>

<script>
(function(){

	var TK = <?php echo json_encode($tk); ?>;
	var ID_TAB = <?php echo (int) $tab->id_tab; ?>;
	var MENU = <?php echo json_encode($menu); ?>;
	var CATS = <?php echo json_encode($categories); ?>;
	var BASE = '<?php echo base_url('kitchen'); ?>/';
	var cart = [];       // {id, name, price, qty, notes, course, available}
	var RID = Math.random().toString(36).slice(2, 12) + Date.now().toString(36);   // idempotency id: a retried send of the same cart is recognised by the server
	var catFilter = -1;  // -1 all, 0 none, else id

	function notify(type, text){ new PNotify({ title: 'Notificación', text: text, type: type, styling: 'bootstrap3', delay: 3000 }); }
	function esc(s){ return $('<div>').text(s == null ? '' : s).html(); }
	function money(n){ return 'C$ ' + (Math.round(n * 100) / 100).toFixed(2); }

	/* ---- menu ---- */
	function renderCats(){
		var $c = $('#m-cats').empty();
		function chip(id, name){ $c.append($('<button type="button" class="btn btn-default"></button>').text(name).attr('data-cat', id).toggleClass('active', catFilter === id)); }
		chip(-1, 'Todo');
		$.each(CATS, function(_, c){ chip(parseInt(c.id, 10), c.name); });
		chip(0, 'Otros');
	}

	/* ---- availability net of modifiers: ingredient stock of a dish vs the need of ALL its cart lines (modifiers remove part of the recipe) ---- */
	function prod(id){ for( var i = 0; i < MENU.length; i++ ){ if( MENU[i].id === id ){ return MENU[i]; } } return null; }
	function recOf(p, i){ for( var j = 0; j < (p.rec || []).length; j++ ){ if( String(p.rec[j].i) === String(i) ){ return p.rec[j]; } } return null; }
	function remOf(p, ids){
		var want = {}, k, r;
		$.each(ids || [], function(_, id){
			var m = (p.mods || []).filter(function(x){ return x.id === id; })[0];
			if( !m ){ return; }
			for( k in m.rem ){ r = recOf(p, k); if( r ){ want[k] = (want[k] || 0) + (m.rem[k] === null ? r.q : m.rem[k]); } }
		});
		for( k in want ){ want[k] = Math.min(want[k], recOf(p, k).q); }
		return want;
	}
	/* units of stock key sk taken by the cart, counting $lines for product p instead of p's own cart lines (a sale pack = mu units of its base) */
	function unitsOn(sk, p, lines){
		var u = 0;
		$.each(cart, function(_, l){ var q = prod(l.id); if( q && q.id !== p.id && q.sk === sk ){ u += l.qty * (q.mu || 1); } });
		$.each(lines, function(_, l){ u += l.qty * (p.mu || 1); });
		return u;
	}
	function fitsLines(p, lines){
		var tot = 0, need = {};
		$.each(lines, function(_, l){ tot += l.qty; });
		if( p.base !== null && p.base !== undefined && tot > p.base ){ return false; }
		if( p.sk !== null && p.sk !== undefined && p.su !== null && p.su !== undefined && unitsOn(p.sk, p, lines) > p.su ){ return false; }
		if( !p.rec || !p.rec.length ){ return true; }
		$.each(lines, function(_, l){
			var rem = remOf(p, l.mods);
			$.each(p.rec, function(_, r){ need[r.i] = (need[r.i] || 0) + Math.max(0, r.q - (rem[r.i] || 0)) * l.qty; });
		});
		return p.rec.every(function(r){ return (need[r.i] || 0) <= r.s + 0.0005; });
	}
	function linesOf(p){ return cart.filter(function(l){ return l.id === p.id; }); }
	function servedByMod(p){ return (p.mods || []).some(function(m){ return fitsLines(p, [{ qty: 1, mods: [m.id] }]); }); }

	function renderMenu(){
		var q = $.trim($('#m-search').val()).toLowerCase(), $g = $('#m-grid').empty(), n = 0;
		$.each(MENU, function(_, p){
			if( catFilter !== -1 && parseInt(p.cat, 10) !== catFilter ){ return; }
			if( q && p.name.toLowerCase().indexOf(q) === -1 ){ return; }
			var out = p.stocked && p.available <= 0 && !servedByMod(p), only = p.stocked && p.available <= 0 && !out;
			$g.append($('<div class="menu-item"></div>').toggleClass('disabled', out).attr('data-id', p.id)
				.html('<div class="mi-name">' + esc(p.name) + '</div><div class="mi-price">' + money(p.price) + '</div>' +
					(p.stocked ? '<div class="mi-stock">' + (out ? 'Agotado' : (only ? 'Solo con modificador' : p.available + ' disp.')) + '</div>' : '')));
			n++;
		});
		if( !n ){ $g.html('<p class="text-muted">Sin resultados.</p>'); }
		renderBadges();
	}

	/* ---- picking feedback: units per tile, order bar and slide-up cart ---- */
	function unitsOf(id){ var n = 0; $.each(cart, function(_, l){ if( l.id === id ){ n += l.qty; } }); return n; }
	function replay($el, cls){ if( $el.length ){ $el.removeClass(cls); void $el[0].offsetWidth; $el.addClass(cls); } }
	function renderBadges(){
		$('#m-grid .menu-item').each(function(){
			var $t = $(this), n = unitsOf(parseInt($t.attr('data-id'), 10)), $b = $t.children('.mi-badge');
			$t.toggleClass('picked', n > 0);
			if( !n ){ $b.remove(); return; }
			if( !$b.length ){ $b = $('<span class="mi-badge"></span>').appendTo($t); }
			$b.text(n);
		});
	}
	var lastAdded = null; // product id named in the order bar
	function renderBar(blocked){
		var units = 0, total = 0;
		$.each(cart, function(_, l){ units += l.qty; total += l.qty * l.price; });
		$('body').toggleClass('has-cart', cart.length > 0);
		if( !cart.length ){ lastAdded = null; closeSheet(); return; }
		var n = lastAdded === null ? 0 : unitsOf(lastAdded);
		$('#cart-bar').toggleClass('warn', blocked);
		$('#cb-last').text(blocked ? 'Faltan ingredientes' : (n ? '✓ ' + prod(lastAdded).name + ' (' + n + ')' : 'Nuevo pedido'));
		$('#cb-sum').text(units + (units === 1 ? ' producto · ' : ' productos · ') + money(total));
	}
	/* the open cart owns one history entry, so the phone's back button closes it instead of leaving the page (and losing the order) */
	function inSheetEntry(){ return !!(history.state && history.state.sheet); }
	function openSheet(){
		if( $('body').hasClass('sheet-open') ){ return; }
		if( !inSheetEntry() ){ history.pushState({ sheet: 1 }, ''); }
		$('body').addClass('sheet-open');
	}
	function closeSheet(){
		if( !$('body').hasClass('sheet-open') ){ return; }
		$('body').removeClass('sheet-open');
		if( inSheetEntry() ){ history.back(); }
	}
	/* drop the cart's history entry before reloading, so "back" afterwards leaves the page at the first press */
	function reloadPage(){
		if( !inSheetEntry() ){ location.reload(); return; }
		$(window).one('popstate', function(){ location.reload(); });
		history.back();
	}
	if( inSheetEntry() ){ history.replaceState(null, ''); } // page reloaded by hand with the cart open
	$(window).on('popstate', function(){ $('body').toggleClass('sheet-open', inSheetEntry() && cart.length > 0); });
	$('#cart-bar').on('click', function(){ $(this).blur(); openSheet(); });
	$('#sheet-close, #sheet-backdrop').on('click', closeSheet);
	$(document).on('keydown', function(e){ if( e.which === 27 ){ closeSheet(); } });

	$('#m-cats').on('click', 'button', function(){ catFilter = parseInt($(this).attr('data-cat'), 10); renderCats(); renderMenu(); });
	$('#m-search').on('input', renderMenu);

	$('#m-grid').on('click', '.menu-item', function(){
		var p = MENU.filter(function(x){ return x.id === parseInt($(this).attr('data-id'), 10); }.bind(this))[0];
		if( !p || (p.stocked && p.available <= 0 && !servedByMod(p)) ){ return; }
		var line = cart.filter(function(l){ return l.id === p.id && !l.notes && !(l.mods && l.mods.length); })[0];
		var added = false;
		if( line ){ line.qty++; } else { added = true; cart.push({ id: p.id, name: p.name, price: p.price, qty: 1, notes: '', course: 1, stocked: p.stocked, available: p.available, mods: [], modOpts: p.mods || [] }); }
		// does not fit as a plain line: keep it only when a modifier can serve it (the line is flagged until it fits)
		if( p.stocked && !fitsLines(p, linesOf(p)) && !servedByMod(p) ){
			if( added ){ cart.pop(); } else { line.qty--; }
			notify('error', 'No hay más stock de ' + p.name); return;
		}
		lastAdded = p.id;
		renderCart();
		replay($(this), 'tapped');
		replay($(this).children('.mi-badge'), 'bump');
		replay($('#cart-bar'), 'flash');
		if( navigator.vibrate ){ navigator.vibrate(30); }
	});

	/* ---- cart ---- */
	function renderCart(){
		var $c = $('#cart').empty();
		if( !cart.length ){ $c.append('<p class="text-muted">Toque un producto para agregarlo.</p>'); }
		$.each(cart, function(i, l){
			$c.append(
				'<div class="cart-line" data-i="' + i + '">' +
				'<div><strong>' + esc(l.name) + '</strong> <span class="pull-right">' + money(l.price * l.qty) + '</span></div>' +
				'<div class="qty"><button type="button" class="btn btn-default js-minus">−</button><span style="min-width:24px;text-align:center;">' + l.qty +
				'</span><button type="button" class="btn btn-default js-plus">+</button>' +
				'<select class="form-control js-course" style="width:auto;display:inline-block;margin-left:8px;"><option value="1">Tiempo 1</option><option value="2">Tiempo 2</option><option value="3">Tiempo 3</option></select>' +
				'<button type="button" class="btn btn-link text-danger js-del"><i class="fa fa-trash"></i></button></div>' +
				modChips(l) + (l.stocked && cart.indexOf(cart.filter(function(x){ return x.id === l.id; })[0]) === i && !fitsLines(prod(l.id), linesOf(prod(l.id))) ? '<div class="js-stock-warn text-danger" style="font-size:12px;margin-top:4px;"><i class="fa fa-exclamation-triangle"></i> Faltan ingredientes de ' + esc(l.name) + ': elija un modificador o reduzca la cantidad</div>' : '') +
				'<input type="text" class="form-control js-notes" placeholder="Nota (sin cebolla, término medio...)" maxlength="255" style="margin-top:6px;" value="' + esc(l.notes) + '">' +
				'</div>');
			$c.find('.cart-line[data-i="' + i + '"] .js-course').val(l.course);
		});
		var blocked = cart.some(function(l){ return l.stocked && !fitsLines(prod(l.id), linesOf(prod(l.id))); });
		$('#btn-send').prop('disabled', !cart.length || blocked);
		renderBadges();
		renderBar(blocked);
	}

	function modChips(l){
		if( !l.modOpts || !l.modOpts.length ){ return ''; }
		var h = '<div class="mod-chips" style="margin-top:6px;">';
		$.each(l.modOpts, function(_, m){
			var on = l.mods.indexOf(m.id) !== -1;
			h += '<button type="button" class="btn btn-xs js-mod ' + (on ? 'btn-info' : 'btn-default') + '" data-mod="' + m.id + '" style="margin:0 4px 4px 0;">' + (on ? '<i class="fa fa-check"></i> ' : '') + esc(m.name) + '</button>';
		});
		return h + '</div>';
	}

	function idx(el){ return parseInt($(el).closest('.cart-line').attr('data-i'), 10); }

	$('#cart').on('click', '.js-plus', function(){
		var l = cart[idx(this)];
		if( l.qty >= 99 ){ return; }
		l.qty++;
		if( l.stocked && !fitsLines(prod(l.id), linesOf(prod(l.id))) ){ l.qty--; notify('error', 'No hay más stock de ' + l.name); return; }
		renderCart();
	});
	$('#cart').on('click', '.js-minus', function(){ var l = cart[idx(this)]; if( l.qty > 1 ){ l.qty--; renderCart(); } });
	$('#cart').on('click', '.js-del', function(){ cart.splice(idx(this), 1); renderCart(); });
	$('#cart').on('click', '.js-mod', function(){
		var l = cart[idx(this)], id = parseInt($(this).attr('data-mod'), 10), p = l.mods.indexOf(id), pr = prod(l.id), was = !l.stocked || fitsLines(pr, linesOf(pr)), before = l.mods.slice();
		if( p === -1 ){
			// exclusive group: picking one option switches off the others of the same group
			var me = l.modOpts.filter(function(m){ return m.id === id; })[0], grp = me && me.grp;
			if( grp ){ l.mods = l.mods.filter(function(mid){ var o = l.modOpts.filter(function(m){ return m.id === mid; })[0]; return !(o && o.grp === grp); }); }
			l.mods.push(id);
		} else { l.mods.splice(p, 1); }
		l.mods.sort(function(a, b){ return a - b; });
		if( was && l.stocked && !fitsLines(pr, linesOf(pr)) ){
			l.mods = before;
			notify('error', 'Sin ese modificador faltarían ingredientes de ' + l.name); return;
		}
		// two lines of the same dish with the same modifiers/notes merge back into one
		for( var j = 0; j < cart.length; j++ ){
			var o = cart[j];
			if( o !== l && o.id === l.id && !o.notes && !l.notes && o.mods.join(',') === l.mods.join(',') && o.course === l.course ){
				o.qty = Math.min(99, o.qty + l.qty); cart.splice(cart.indexOf(l), 1);
				break;
			}
		}
		renderCart();
	});
	$('#cart').on('input', '.js-notes', function(){ cart[idx(this)].notes = $(this).val(); });
	$('#cart').on('change', '.js-course', function(){ cart[idx(this)].course = parseInt($(this).val(), 10); });

	$('#btn-send').on('click', function(){
		var $b = $(this).prop('disabled', true);
		var items = cart.map(function(l){ return { id_product: l.id, quantity: l.qty, notes: l.notes, course: l.course, modifiers: l.mods || [] }; });
		$.post(BASE + 'send', { tk: TK, rid: RID, id_tab: ID_TAB, id_bill: $('#cart-bill').val() || 0, items: JSON.stringify(items) }, function(r){
			if( r.type === 'success' ){
				notify(r.printed ? 'success' : 'notice', r.message);
				setTimeout(reloadPage, 1200);
			} else {
				if( r.availability ){ applyAvailability(r.availability, r.stock); }
				notify('error', r.message); $b.prop('disabled', false);
			}
		}, 'json').fail(function(){ notify('error', 'Respuesta inesperada del servidor; se recargará para evitar duplicados'); setTimeout(reloadPage, 1800); });
	});

	/* A stock rejection (another waiter took the ingredients first) carries fresh availability: update the menu and trim the cart to it. */
	function applyAvailability(av, stock){
		$.each(MENU, function(_, p){
			if( p.stocked && av[p.id] !== undefined ){
				p.available = av[p.id];
				if( stock && stock[p.id] ){ p.base = stock[p.id].base; p.rec = stock[p.id].rec; p.sk = stock[p.id].sk; p.mu = stock[p.id].mu; p.su = stock[p.id].su; }
			}
		});
		// trim the plain lines of each product until what is left fits; modified lines stay (flagged) so the waiter can adjust them
		$.each(MENU, function(_, p){
			if( !p.stocked ){ return; }
			var guard = 200;
			while( guard-- > 0 && linesOf(p).length && !fitsLines(p, linesOf(p)) ){
				var plain = linesOf(p).filter(function(l){ return !(l.mods && l.mods.length); }).pop();
				if( !plain ){ break; }
				plain.qty--;
				if( plain.qty <= 0 ){ cart.splice(cart.indexOf(plain), 1); }
			}
		});
		renderMenu(); renderCart();
	}

	/* ---- consumption actions ---- */
	$('.js-reprint').on('click', function(){
		$.post(BASE + 'reprint', { tk: TK, id_order: $(this).data('id') }, function(r){ notify(r.type, r.message); if( r.type !== 'error' ){ setTimeout(function(){ location.reload(); }, 1800); } }, 'json');
	});

	function qtyOptions(max, sel){
		var h = '';
		for( var q = 1; q <= max; q++ ){ h += '<option value="' + q + '"' + (q === sel ? ' selected' : '') + '>' + q + '</option>'; }
		return h;
	}

	function done(r){
		notify(r.type === 'success' ? (r.printed === false ? 'notice' : 'success') : 'error', r.message);
		if( r.type === 'success' ){ setTimeout(function(){ location.reload(); }, 900); }
	}

	/* void the whole line or only some of its units */
	$('.js-void').on('click', function(){
		var id = $(this).data('id'), max = parseInt($(this).data('qty'), 10), name = $(this).data('name');
		var html = '<p><strong>' + esc(name) + '</strong></p>' +
			(max > 1 ? '<div class="form-group"><label>Unidades a anular (de ' + max + ')</label><select id="vd-qty" class="form-control">' + qtyOptions(max, max) + '</select></div>' : '') +
			'<div class="form-group"><label>Motivo de la anulación</label><input type="text" id="vd-reason" class="form-control" maxlength="255"></div>';
		bootbox.dialog({ title: 'Anular producto', message: html, buttons: {
			cancel: { label: 'Cancelar', className: 'btn-default' },
			ok: { label: 'Anular', className: 'btn-danger', callback: function(){
				var reason = $.trim($('#vd-reason').val());
				if( !reason ){ notify('error', 'Indique el motivo de la anulación'); return false; }
				$.post(BASE + 'void_item', { tk: TK, id_order_item: id, quantity: max > 1 ? $('#vd-qty').val() : max, reason: reason }, done, 'json');
			} }
		} });
	});

	/* swap the line (or some units) for another product in one step:
	   search + category chips + product tiles; tapping a tile is the final action */
	function norm(s){ s = String(s == null ? '' : s).toLowerCase(); return s.normalize ? s.normalize('NFD').replace(/[\u0300-\u036f]/g, '') : s; }

	$('.js-replace').on('click', function(){
		var id = $(this).data('id'), max = parseInt($(this).data('qty'), 10), cur = parseInt($(this).data('product'), 10), name = $(this).data('name');
		var curP = MENU.filter(function(p){ return p.id === cur; })[0];
		var cat = curP ? parseInt(curP.cat, 10) : -1;
		if( isNaN(cat) ){ cat = -1; }
		var qOld = max, qNew = max, q = '', busy = false;

		function stepper(key, label, val, hi){
			return '<div class="sw-step"><span>' + label + '</span><button type="button" class="btn btn-default" data-st="' + key + '" data-d="-1">−</button>' +
				'<b id="sw-' + key + '">' + val + '</b><button type="button" class="btn btn-default" data-st="' + key + '" data-d="1">+</button></div>';
		}

		var html = '<p style="margin-bottom:8px;">Cambiar <strong>' + esc(name) + '</strong></p>' +
			'<input type="text" id="sw-search" class="form-control" placeholder="Buscar producto..." autocomplete="off" style="margin-bottom:8px;">' +
			'<div id="sw-cats" class="sw-cats"></div>' +
			'<div id="sw-grid" class="menu-grid sw-grid"></div>' +
			'<div class="sw-foot">' + (max > 1 ? stepper('old', 'Unidades a cambiar', qOld) : '') + stepper('new', 'Cantidad nueva', qNew) +
			' <a href="#" id="sw-notelink">＋ Nota</a><input type="text" id="sw-notes" class="form-control" maxlength="255" placeholder="Nota (opcional)" style="display:none;margin-top:6px;"></div>';

		var dlg = bootbox.dialog({ title: 'Cambiar producto', message: html, className: 'swap-modal', buttons: { cancel: { label: 'Cancelar', className: 'btn-default' } } });

		function renderSwCats(){
			var $c = $('#sw-cats').empty();
			function chip(cid, label){ $c.append($('<button type="button" class="btn btn-default"></button>').text(label).attr('data-cat', cid).toggleClass('active', cat === cid)); }
			chip(-1, 'Todo');
			$.each(CATS, function(_, c){ chip(parseInt(c.id, 10), c.name); });
			chip(0, 'Otros');
		}

		function visible(){
			var nq = norm(q);
			return MENU.filter(function(p){
				if( p.id === cur ){ return false; }
				if( cat !== -1 && (parseInt(p.cat, 10) || 0) !== cat ){ return false; }
				return !nq || norm(p.name).indexOf(nq) !== -1;
			});
		}

		function renderSwGrid(){
			var $g = $('#sw-grid').empty(), list = visible();
			$.each(list, function(_, p){
				var out = p.stocked && p.available <= 0;
				$g.append($('<div class="menu-item"></div>').toggleClass('disabled', out).attr('data-id', p.id)
					.html('<div class="mi-name">' + esc(p.name) + '</div><div class="mi-price">' + money(p.price) + '</div>' +
						(p.stocked ? '<div class="mi-stock">' + (out ? 'Agotado' : p.available + ' disp.') + '</div>' : '')));
			});
			if( !list.length ){ $g.html('<p class="text-muted">Sin resultados.</p>'); }
		}

		function pick(pid){
			if( busy ){ return; }
			var p = MENU.filter(function(x){ return x.id === pid; })[0];
			if( !p || (p.stocked && p.available <= 0) ){ return; }
			if( p.stocked && qNew > p.available ){ notify('error', 'Solo hay ' + p.available + ' de ' + p.name); return; }
			busy = true; $('#sw-grid').css('opacity', .5);
			$.post(BASE + 'replace_item', { tk: TK, id_order_item: id, quantity: max > 1 ? qOld : max, id_product: pid, new_quantity: qNew, notes: $('#sw-notes').val() }, function(r){
				if( r.type !== 'success' ){ busy = false; $('#sw-grid').css('opacity', 1); }
				done(r);
			}, 'json').fail(function(){ busy = false; $('#sw-grid').css('opacity', 1); notify('error', 'Respuesta inesperada del servidor'); });
		}

		dlg.on('click', '#sw-cats button', function(){ cat = parseInt($(this).attr('data-cat'), 10); renderSwCats(); renderSwGrid(); });
		dlg.on('input', '#sw-search', function(){ q = $.trim($(this).val()); renderSwGrid(); });
		dlg.on('keydown', '#sw-search', function(e){
			if( e.which === 13 ){ e.preventDefault(); var l = visible().filter(function(p){ return !(p.stocked && p.available <= 0); }); if( l.length === 1 ){ pick(l[0].id); } }
		});
		dlg.on('click', '#sw-grid .menu-item', function(){ pick(parseInt($(this).attr('data-id'), 10)); });
		dlg.on('click', '[data-st]', function(){
			var d = parseInt($(this).attr('data-d'), 10);
			if( $(this).attr('data-st') === 'old' ){
				var o = Math.min(max, Math.max(1, qOld + d));
				if( qNew === qOld ){ qNew = o; $('#sw-new').text(qNew); }
				qOld = o; $('#sw-old').text(qOld);
			} else {
				qNew = Math.min(99, Math.max(1, qNew + d)); $('#sw-new').text(qNew);
			}
		});
		dlg.on('click', '#sw-notelink', function(e){ e.preventDefault(); $(this).hide(); $('#sw-notes').show().focus(); });

		renderSwCats(); renderSwGrid();
		dlg.on('shown.bs.modal', function(){ if( !(window.matchMedia && matchMedia('(pointer:coarse)').matches) ){ $('#sw-search').focus(); } });
	});

	renderCats(); renderMenu(); renderCart();
})();
</script>
