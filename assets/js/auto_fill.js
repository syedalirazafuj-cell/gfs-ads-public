/**
 * New Campaign form — AUTO fill mode. Loaded by campaign_new.php only.
 * The app CSP allows scripts only from 'self', so all behaviour lives in
 * this file (no inline scripts). Guarded throughout: if its elements are
 * not on the page, it does nothing.
 *
 * How it works:
 *  - The form has a Fill mode choice: Manual (the default — the form
 *    behaves exactly as it always has) and Auto.
 *  - In Auto mode, picking/typing a product name fetches that product's
 *    saved profile from profile_api.php and fills EVERY field the
 *    profile covers: landing page, countries, both platforms' budgets,
 *    age/gender, placements, bid, CTA, interests, ad texts, headlines,
 *    description — plus a generated campaign name
 *    ("<Product> — <Platform(s)> — <DD Mon YYYY>").
 *  - Auto means auto-FILL only. Every filled field stays editable, the
 *    form is NEVER submitted by this script, and switching back to
 *    Manual leaves whatever was filled exactly as it is.
 *  - No profile for the product → a clear note, and the form stays
 *    manual. Profiles table not set up yet → a calm "setup pending"
 *    note; Manual is unaffected.
 *  - After a fill, an "input" event is dispatched on the Product field
 *    so the creative picker (creative_picker.js) re-filters to this
 *    product's videos — the last step of the flow.
 */
(function () {
    'use strict';

    var productInput = document.getElementById('campaign-product');
    var statusEl = document.getElementById('auto-status');
    var modeInputs = document.querySelectorAll('input[name="fill_mode"]');
    if (!productInput || !statusEl || !modeInputs.length) { return; }

    // Tappable product chips (campaign_new.php renders them when profiles
    // exist). The native <datalist> is unreliable in some mobile browsers
    // (a tapped suggestion may never reach the input), so in Auto mode the
    // chips are the primary way to pick a product: one tap sets the field
    // and fetches the profile. Typing/datalist keep working as before.
    var chipsEl = document.getElementById('auto-chips');
    var chips = chipsEl ? chipsEl.querySelectorAll('.auto-chip') : [];
    function syncChips() {
        if (chipsEl) { chipsEl.hidden = !(mode === 'auto' && !setupPending); }
    }
    Array.prototype.forEach.call(chips, function (chip) {
        chip.addEventListener('click', function () {
            var name = chip.getAttribute('data-product') || '';
            if (name === '') { return; }
            productInput.value = name;
            Array.prototype.forEach.call(chips, function (c) { c.classList.remove('active'); });
            chip.classList.add('active');
            fetchProfile(name, true);
        });
    });

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    var setupPending = statusEl.getAttribute('data-setup') === 'pending';
    var MANUAL_HINT = statusEl.textContent;
    var mode = 'manual';
    var lastFetched = '';
    var debounce = null;
    var nameField = document.getElementById('campaign-name');
    var nameIsAuto = false;
    var lastAutoName = '';

    Array.prototype.forEach.call(modeInputs, function (r) {
        if (r.checked) { mode = r.value; }
        r.addEventListener('change', function () {
            mode = r.value;
            syncChips();
            if (mode === 'auto') {
                if (setupPending) {
                    showPending();
                } else if (productInput.value.trim() !== '') {
                    fetchProfile(productInput.value.trim(), true);
                } else {
                    show('picker-hint', 'Auto mode is on — pick or type the product name and its saved profile will fill the whole form. Everything stays editable; nothing is created until you press the button at the bottom.');
                }
            } else {
                // Back to Manual: change nothing that was filled.
                show('picker-hint', MANUAL_HINT);
            }
        });
    });

    syncChips();

    productInput.addEventListener('change', function () {
        if (mode === 'auto' && !setupPending) { fetchProfile(productInput.value.trim(), true); }
    });
    productInput.addEventListener('input', function () {
        if (mode !== 'auto' || setupPending) { return; }
        var v = productInput.value.trim();
        if (v === '' || v === lastFetched) { return; }
        clearTimeout(debounce);
        debounce = setTimeout(function () { fetchProfile(v, false); }, 600);
    });

    if (nameField) {
        nameField.addEventListener('input', function () {
            if (nameField.value !== lastAutoName) { nameIsAuto = false; }
        });
    }
    Array.prototype.forEach.call(document.querySelectorAll('.platform-box'), function (box) {
        box.addEventListener('change', function () {
            if (mode === 'auto' && nameIsAuto) { writeName(); }
        });
    });

    function show(cls, msg) {
        statusEl.className = cls;
        statusEl.textContent = msg;
    }
    function showPending() {
        show('picker-hint', 'Auto-fill is not set up yet — one small database step is still pending (see the Product Profiles page). Manual mode works exactly as normal.');
    }

    function fetchProfile(name, announce) {
        if (name === '') { return; }
        lastFetched = name;
        fetch('profile_api.php?product=' + encodeURIComponent(name), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function (res) { return res.json(); }).then(function (data) {
            if (!data) { return; }
            if (data.setup_pending) { setupPending = true; syncChips(); showPending(); return; }
            if (!data.found) {
                if (announce) {
                    show('alert', 'No Auto profile for "' + name + '" yet — the form stays manual for this product. You can create its profile on the Product Profiles page; until then, fill the form by hand as usual.');
                }
                return;
            }
            fill(data.profile);
            show('ok', 'Auto-filled from the saved profile for "' + data.profile.name + '". Check everything, change anything you like, pick the video below — and press "Prepare campaign (paused)" when ready. Nothing is created until you press it.');
        }).catch(function () {
            if (announce) {
                show('alert', 'The saved profile could not be loaded just now — the form stays manual. You can fill it by hand as usual.');
            }
        });
    }

    function setVal(id, v) {
        var el = document.getElementById(id);
        if (el) { el.value = v === null || v === undefined ? '' : String(v); }
    }
    function setCheck(id, on) {
        var el = document.getElementById(id);
        if (el) { el.checked = !!on; }
    }
    function setBoxes(cls, values) {
        // Only touch the group when the profile actually lists values —
        // an empty list means "profile does not set this", not "none".
        if (!values || !values.length) { return; }
        Array.prototype.forEach.call(document.querySelectorAll('.' + cls), function (box) {
            box.checked = values.indexOf(box.value) !== -1;
        });
    }
    function setTexts(cls, texts) {
        var inputs = document.querySelectorAll('.' + cls);
        Array.prototype.forEach.call(inputs, function (input, i) {
            input.value = texts && texts[i] ? texts[i] : '';
        });
    }

    function platformLabel() {
        var ticked = [];
        Array.prototype.forEach.call(document.querySelectorAll('.platform-box'), function (box) {
            if (box.checked) { ticked.push(box.value); }
        });
        if (ticked.length === 2) { return 'Meta + TikTok'; }
        if (ticked[0] === 'meta') { return 'Meta'; }
        if (ticked[0] === 'tiktok') { return 'TikTok'; }
        return 'Meta + TikTok';
    }

    function writeName() {
        if (!nameField) { return; }
        var d = new Date();
        var dd = ('0' + d.getDate()).slice(-2);
        lastAutoName = productInput.value.trim() + ' — ' + platformLabel() + ' — ' + dd + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear();
        nameField.value = lastAutoName;
        nameIsAuto = true;
    }

    function fill(p) {
        setVal('landing-url', p.landing_url);
        setBoxes('country-box', p.countries);

        var m = p.meta || {};
        setVal('meta-daily-budget', m.daily_budget);
        setCheck('meta-acb', m.advantage_campaign_budget);
        setVal('meta-age-min', m.age_min);
        setVal('meta-age-max', m.age_max);
        setVal('meta-gender', m.gender);
        setCheck('meta-adv-placements', m.advantage_placements);
        setCheck('meta-pl-fb', m.placement_facebook);
        setCheck('meta-pl-ig', m.placement_instagram);
        setCheck('meta-catalogue', m.catalogue_ads);
        setVal('meta-bid-strategy', m.bid_strategy);
        setVal('meta-cost-goal', m.cost_goal);
        setVal('meta-interests', m.interests);
        setTexts('meta-ad-text', m.ad_texts);
        setTexts('meta-headline', m.headlines);
        setVal('meta-description', m.description);
        setVal('meta-cta', m.cta);

        var t = p.tiktok || {};
        setVal('tiktok-daily-budget', t.daily_budget);
        setBoxes('tiktok-age', t.age_groups);
        setVal('tiktok-gender', t.gender);
        setCheck('tiktok-catalogue', t.catalogue_ads);
        setVal('tiktok-bid-type', t.bid_type);
        setVal('tiktok-bid-price', t.bid_price);
        setVal('tiktok-interest-note', t.interest_note);
        setVal('tiktok-ad-text', t.ad_text);
        setVal('tiktok-cta', t.cta);

        writeName();

        // Let the creative picker re-filter to this product's videos.
        productInput.dispatchEvent(new Event('input', { bubbles: true }));
    }
})();
