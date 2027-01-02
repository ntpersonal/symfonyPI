(function(){
    var csrfTokenEl = document.getElementById('cart-csrf-token');
    var updateCsrfTokenEl = document.getElementById('cart-update-csrf-token');
    var cartBar = document.getElementById('cart-bar');
    var badge = document.getElementById('cart-count-badge');
    var totalEl = document.getElementById('cart-total');
    var msgEl = document.getElementById('shop-msg');
    var popupTimer = null;
    var overlay = null;
    var pendingTimers = {};
    var pendingSnapshots = {};
    var requestSeq = {};

    if (!csrfTokenEl || !cartBar) return;
    var updateCsrfToken = updateCsrfTokenEl ? updateCsrfTokenEl.value : csrfTokenEl.value;

    overlay = document.createElement('div');
    overlay.className = 'cart-overlay';
    document.body.appendChild(overlay);

    function showMsg(text, kind){
        if (!msgEl || !text) return;
        clearTimeout(popupTimer);
        msgEl.textContent = text;
        msgEl.className = (kind === 'error' ? 'error' : 'success') + ' is-visible';
        popupTimer = setTimeout(function(){
            msgEl.className = '';
            msgEl.textContent = '';
        }, 2500);
    }
    window.showShopMsg = showMsg;

    function getArea(){
        return document.getElementById('cart-product-area');
    }

    function takeSnapshot(){
        var area = getArea();
        return {
            html: area ? area.innerHTML : '',
            badge: badge ? badge.textContent : '(0)',
            total: totalEl ? totalEl.textContent : '$0'
        };
    }

    function restoreSnapshot(snap){
        if (!snap) return;
        var area = getArea();
        if (area) area.innerHTML = snap.html;
        if (badge) badge.textContent = snap.badge;
        if (totalEl) totalEl.textContent = snap.total;
        updateFooterButtons();
    }

    function updateFooterButtons(){
        var area = getArea();
        var visibleItems = area ? area.querySelectorAll('.cart-item:not([data-removed="1"])').length : 0;
        var viewBtn = document.querySelector('.cart-bar .view-btn');
        var checkoutBtn = document.querySelector('.cart-bar .checkout-btn');
        if (visibleItems === 0) {
            if (viewBtn) viewBtn.style.display = 'none';
            if (checkoutBtn) checkoutBtn.style.display = 'none';
        } else {
            if (viewBtn) viewBtn.style.display = 'block';
            if (checkoutBtn) checkoutBtn.style.display = 'block';
        }
    }

    function recalcUi(){
        var area = getArea();
        if (!area) return;
        var items = area.querySelectorAll('.cart-item:not([data-removed="1"])');
        var count = 0;
        var total = 0;
        items.forEach(function(item){
            var qEl = item.querySelector('.cart-qty-val');
            var pEl = item.querySelector('.cart-item-price');
            var q = qEl ? parseInt(qEl.textContent, 10) : 0;
            var p = pEl ? parseFloat(pEl.textContent.replace(/[^0-9.]/g, '')) : 0;
            if (!isNaN(q) && q > 0) count += q;
            if (!isNaN(q) && !isNaN(p) && q > 0) total += q * p;
        });
        if (badge) badge.textContent = '(' + count + ')';
        if (totalEl) totalEl.textContent = '$' + (Math.round(total * 100) / 100);
        if (items.length === 0 && !area.querySelector('.cart-empty')) {
            var empty = document.createElement('div');
            empty.className = 'cart-empty';
            empty.textContent = 'Your cart is empty';
            area.appendChild(empty);
        }
        updateFooterButtons();
    }

    function applyCartData(data){
        if (data.items_html !== undefined) {
            var area = getArea();
            if (area) area.innerHTML = data.items_html;
        }
        if (data.cartCount !== undefined && badge) {
            badge.textContent = '(' + data.cartCount + ')';
        }
        if (data.total !== undefined && totalEl) {
            totalEl.textContent = '$' + data.total;
        }
        updateFooterButtons();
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
            .then(function (r) { return r.json(); })
            .then(applyCartData)
            .catch(function (e) { console.error('cart load failed', e); });
    }

    function hasAnyPending(){
        return Object.keys(pendingTimers).length > 0;
    }

    function sendCartChange(id, nextQty){
        var seq = (requestSeq[id] || 0) + 1;
        requestSeq[id] = seq;
        var snap = pendingSnapshots[id];
        delete pendingTimers[id];

        var url = nextQty <= 0
            ? '/front/dashboard/shop/remove/' + id
            : '/front/dashboard/shop/update-quantity/' + id;

        var formData = new FormData();
        formData.append('_csrf_token', updateCsrfToken);
        if (nextQty > 0) {
            formData.append('quantity', String(nextQty));
        }

        fetch(url, {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        })
        .then(function(r){
            return r.json().then(function(d){ return { ok: r.ok, data: d }; });
        })
        .then(function(res){
            if (requestSeq[id] !== seq) return;
            if (res.ok && res.data && res.data.success) {
                delete pendingSnapshots[id];
                if (!hasAnyPending()) {
                    applyCartData(res.data);
                }
                showMsg(res.data.message || (nextQty <= 0 ? 'Item removed' : 'Cart updated'), 'success');
            } else {
                restoreSnapshot(snap);
                delete pendingSnapshots[id];
                showMsg((res.data && res.data.message) || 'Failed to update cart', 'error');
            }
        })
        .catch(function(){
            if (requestSeq[id] !== seq) return;
            restoreSnapshot(snap);
            delete pendingSnapshots[id];
            showMsg('Failed to update cart', 'error');
        });
    }

    function queueUpdate(id, delta, btn){
        var itemEl = btn ? btn.closest('.cart-item') : null;
        if (!itemEl) return;
        var qtyEl = itemEl.querySelector('.cart-qty-val');
        var currentQty = qtyEl ? parseInt(qtyEl.textContent, 10) : 1;
        if (isNaN(currentQty) || currentQty < 1) currentQty = 1;
        var nextQty = currentQty + delta;

        if (!pendingSnapshots[id]) {
            pendingSnapshots[id] = takeSnapshot();
        }

        if (nextQty <= 0) {
            itemEl.setAttribute('data-removed', '1');
            itemEl.style.display = 'none';
        } else if (qtyEl) {
            qtyEl.textContent = String(nextQty);
        }
        recalcUi();

        clearTimeout(pendingTimers[id]);
        pendingTimers[id] = setTimeout(function(){
            sendCartChange(id, nextQty);
        }, 150);
    }

    function queueRemove(id, btn){
        var itemEl = btn ? btn.closest('.cart-item') : null;
        if (!pendingSnapshots[id]) {
            pendingSnapshots[id] = takeSnapshot();
        }
        if (itemEl) {
            itemEl.setAttribute('data-removed', '1');
            itemEl.style.display = 'none';
        }
        recalcUi();

        clearTimeout(pendingTimers[id]);
        sendCartChange(id, 0);
    }

    document.addEventListener('click', function(e){
        var t = e.target;

        var minus = t.closest('.cart-qty-minus');
        if (minus){ e.preventDefault(); queueUpdate(minus.getAttribute('data-id'), -1, minus); return; }

        var plus = t.closest('.cart-qty-plus');
        if (plus){ e.preventDefault(); queueUpdate(plus.getAttribute('data-id'), 1, plus); return; }

        var remove = t.closest('.cart-item-remove');
        if (remove){ e.preventDefault(); queueRemove(remove.getAttribute('data-id'), remove); return; }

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
