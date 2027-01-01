(function(){
    var csrfTokenEl = document.getElementById('cart-csrf-token');
    var cartBar = document.getElementById('cart-bar');
    var badge = document.getElementById('cart-count-badge');
    var msgEl = document.getElementById('shop-msg');
    var popupTimer = null;
    var overlay = null;

    if (!csrfTokenEl || !cartBar) return;
    var csrfToken = csrfTokenEl.value;

    overlay = document.createElement('div');
    overlay.className = 'cart-overlay';
    document.body.appendChild(overlay);

    function showMsg(text, kind){
        clearTimeout(popupTimer);
        msgEl.innerHTML = text;
        msgEl.className = 'shop-msg ' + kind;
        msgEl.style.display = 'block';
        popupTimer = setTimeout(function(){ msgEl.style.display = 'none'; }, 2500);
    }

    function openCart(){
        cartBar.classList.add('open');
        overlay.classList.add('active');
        loadCart();
    }

    function closeCart(){
        cartBar.classList.remove('open');
        overlay.classList.remove('active');
    }

    function loadCart(){
        fetch('/front/dashboard/shop/cart/ajax', {
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
        .then(function(r){ return r.json(); })
        .then(function(data){
            if (data.items_html !== undefined) {
                document.getElementById('cart-product-area').innerHTML = data.items_html;
            }
            if (data.cartCount !== undefined && badge) {
                badge.textContent = '(' + data.cartCount + ')';
            }
            if (data.total !== undefined) {
                var totalEl = document.getElementById('cart-total');
                if (totalEl) totalEl.textContent = '$' + data.total;
            }
            var viewBtn = document.querySelector('.cart-bar .view-btn');
            var checkoutBtn = document.querySelector('.cart-bar .checkout-btn');
            if (data.cartCount === 0) {
                if (viewBtn) viewBtn.style.display = 'none';
                if (checkoutBtn) checkoutBtn.style.display = 'none';
            } else {
                if (viewBtn) viewBtn.style.display = 'block';
                if (checkoutBtn) checkoutBtn.style.display = 'block';
            }
        }).catch(function(e){ console.error('cart load failed', e); });
    }

    function updateCart(id, delta){
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = delta > 0
            ? '/front/dashboard/shop/add/' + id
            : '/front/dashboard/shop/update-quantity/' + id;
        var csrf = document.createElement('input');
        csrf.type = 'hidden';
        csrf.name = '_csrf_token';
        csrf.value = csrfToken;
        form.appendChild(csrf);
        var qty = document.createElement('input');
        qty.type = 'hidden';
        qty.name = 'quantity';
        qty.value = delta > 0 ? 1 : delta;
        form.appendChild(qty);
        document.body.appendChild(form);
        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
        .then(function(r){ return r.json(); })
        .then(function(data){
            if (data.success){ showMsg(data.message || 'Updated', 'success'); loadCart(); }
            else { showMsg(data.message || 'Failed', 'error'); }
        }).catch(function(){ showMsg('Failed', 'error'); });
        document.body.removeChild(form);
    }

    function removeCartItem(id){
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = '/front/dashboard/shop/remove/' + id;
        var csrf = document.createElement('input');
        csrf.type = 'hidden';
        csrf.name = '_csrf_token';
        csrf.value = csrfToken;
        form.appendChild(csrf);
        document.body.appendChild(form);
        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
        .then(function(r){ return r.json(); })
        .then(function(data){
            if (data.success){ showMsg(data.message || 'Removed', 'success'); loadCart(); }
            else { showMsg(data.message || 'Failed', 'error'); }
        }).catch(function(){ showMsg('Failed', 'error'); });
        document.body.removeChild(form);
    }

    document.addEventListener('click', function(e){
        var t = e.target;

        var minus = t.closest('.cart-qty-minus');
        if (minus){ e.preventDefault(); updateCart(minus.getAttribute('data-id'), -1); return; }

        var plus = t.closest('.cart-qty-plus');
        if (plus){ e.preventDefault(); updateCart(plus.getAttribute('data-id'), 1); return; }

        var remove = t.closest('.cart-item-remove');
        if (remove){ e.preventDefault(); removeCartItem(remove.getAttribute('data-id')); return; }

        var closeBtn = t.closest('#close-cart');
        if (closeBtn){ closeCart(); return; }

        if (t === overlay || overlay.contains(t)) {
            if (cartBar.classList.contains('open')) {
                closeCart();
                return;
            }
        }

        var basketWrap = t.closest('.cart.action-item, .cart-nav, .basket-icon, .cart-icon, a[href="#0"]');
        if (basketWrap && !t.closest('.cart-bar')) {
            e.preventDefault();
            if (cartBar.classList.contains('open')) {
                closeCart();
            } else {
                openCart();
            }
            return;
        }
    }, true);

    loadCart();
})();
