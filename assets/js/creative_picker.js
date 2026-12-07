/**
 * Creative Library helpers — loaded by campaign_new.php and creatives.php.
 * The app CSP allows scripts only from 'self', so all behaviour lives in
 * this file (no inline scripts). Every block is guarded: if its elements
 * are not on the page, it simply does nothing.
 *
 *  1. New Campaign form — filter the creative picker cards by the product
 *     typed/picked in the Product field (modes: this product / all /
 *     unassigned). Filtering only hides cards; the checked radio stays
 *     checked, so a hidden-but-selected video is still submitted.
 *  2. Creative Library upload form — reveal the "new product name" field
 *     only when "New product…" is chosen in the product dropdown.
 */
(function () {
    'use strict';

    function norm(s) {
        return (s || '').trim().toLowerCase();
    }

    // ---- 1. Campaign form: product-filtered creative picker --------------
    var productInput = document.getElementById('campaign-product');
    var picker = document.getElementById('creative-picker');
    if (productInput && picker) {
        var cards = Array.prototype.slice.call(picker.querySelectorAll('.picker-card'));
        var hint = document.getElementById('creative-filter-hint');
        var mode = 'product';
        var modeInputs = document.querySelectorAll('input[name="creative_filter"]');
        Array.prototype.forEach.call(modeInputs, function (r) {
            if (r.checked) { mode = r.value; }
            r.addEventListener('change', function () { mode = r.value; apply(); });
        });
        productInput.addEventListener('input', apply);

        function apply() {
            var want = norm(productInput.value);
            var shown = 0;
            cards.forEach(function (card) {
                var p = norm(card.getAttribute('data-product'));
                var show = mode === 'all'
                    || (mode === 'unassigned' ? p === '' : (want === '' || p === want));
                card.style.display = show ? '' : 'none';
                if (show) { shown++; }
            });
            if (!hint) { return; }
            var msg;
            if (mode === 'all') {
                msg = 'Showing all ' + cards.length + ' video(s) in the library.';
            } else if (mode === 'unassigned') {
                msg = 'Showing ' + shown + ' video(s) with no product assigned.';
            } else if (want === '') {
                msg = 'Showing all videos — type or pick the product above to see only its videos.';
            } else {
                msg = 'Showing ' + shown + ' video(s) for "' + productInput.value.trim() + '".';
            }
            var sel = picker.querySelector('input[name="creative_id"]:checked');
            if (sel && sel.value !== '0') {
                var card = sel.closest ? sel.closest('.picker-card') : null;
                if (card && card.style.display === 'none') {
                    msg += ' Your selected video is hidden by this filter — it will still be used.';
                }
            }
            hint.textContent = msg;
        }
        apply();
    }

    // ---- 2. Library upload: "new product" name field ---------------------
    var choice = document.getElementById('product-choice');
    var wrap = document.getElementById('product-new-wrap');
    if (choice && wrap) {
        var toggle = function () { wrap.hidden = choice.value !== '__new__'; };
        choice.addEventListener('change', toggle);
        toggle();
    }
})();
