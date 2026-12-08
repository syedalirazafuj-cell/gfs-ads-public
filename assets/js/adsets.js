/**
 * New Campaign form — flexible campaign structure (Dec 2026).
 * Loaded by campaign_new.php only. The app CSP allows scripts only from
 * 'self', so all behaviour lives in this file (no inline scripts).
 *
 * What it does:
 *  - Builds the video-picker grids from the page's creatives JSON
 *    (#creatives-data): one grid inside every Meta ad-set block and one
 *    in the TikTok section. Cards are checkboxes now — Meta allows up to
 *    5 videos per ad set, TikTok up to 6 videos (one ad group each).
 *  - Meta ad-set blocks: "+ Add another ad set" clones the page's
 *    <template> (max 6 blocks), inheriting the previous block's budget
 *    and targeting; blocks can be removed again (the first one stays).
 *    Countries are NOT per ad set — they are picked once at the top of
 *    the form and shared by the whole campaign.
 *  - Each grid can be narrowed to the current product's videos (the
 *    "Show only this product's videos" toggle, on by default), and the
 *    count lines keep the totals honest: Meta shows the summed daily
 *    budget across ad sets; TikTok shows budget × videos = daily total,
 *    because every TikTok video gets its own ad group at that budget.
 */
(function () {
    'use strict';

    var dataEl = document.getElementById('creatives-data');
    if (!dataEl) { return; }
    var creatives = [];
    try { creatives = JSON.parse(dataEl.textContent || '[]'); } catch (e) { creatives = []; }

    var productInput = document.getElementById('campaign-product');
    var adsetsWrap = document.getElementById('meta-adsets');
    var addBtn = document.getElementById('add-adset');
    var template = document.getElementById('meta-adset-template');
    var metaTotalHint = document.getElementById('meta-total-hint');
    var ttSummary = document.getElementById('tiktok-video-summary');
    var ttBudget = document.getElementById('tiktok-daily-budget');
    var MAX_SETS = 6, MAX_META_PER_SET = 5, MAX_TT = 6;

    function buildCard(cr, inputName) {
        var card = document.createElement('label');
        card.className = 'creative-card picker-card';
        card.setAttribute('data-product', cr.product || '');

        var video = document.createElement('video');
        video.controls = true;
        video.setAttribute('preload', 'none');
        video.setAttribute('playsinline', '');
        video.src = 'creative_media.php?id=' + cr.id;
        card.appendChild(video);

        var meta = document.createElement('span');
        meta.className = 'creative-meta';
        var title = document.createElement('span');
        title.className = 'creative-title';
        title.textContent = cr.title || '';
        meta.appendChild(title);
        if (cr.mark_text) {
            var badge = document.createElement('span');
            badge.className = 'mark-badge static ' + (cr.mark_class || '');
            badge.textContent = cr.mark_text;
            meta.appendChild(badge);
        }
        var sub = document.createElement('span');
        sub.className = 'muted';
        sub.textContent = (cr.product ? cr.product : 'No product assigned') + ' · ' + cr.size;
        meta.appendChild(sub);
        card.appendChild(meta);

        var pick = document.createElement('span');
        pick.className = 'picker-pick';
        var box = document.createElement('input');
        box.type = 'checkbox';
        box.name = inputName;
        box.value = String(cr.id);
        pick.appendChild(box);
        pick.appendChild(document.createTextNode(' Use this video'));
        card.appendChild(pick);
        return card;
    }

    function gridKind(grid) {
        return grid.getAttribute('data-creative-grid');
    }

    function buildGrid(grid) {
        var kind = gridKind(grid);
        var name = kind === 'tiktok' ? 'tiktok_creative_ids[]' : 'meta_adsets[0][creative_ids][]';
        creatives.forEach(function (cr) { grid.appendChild(buildCard(cr, name)); });
    }

    function scopeOf(grid) {
        // The toggle + count line live in the same block (Meta) or the
        // same fieldset (TikTok) as their grid.
        return grid.closest('[data-adset-block]') || grid.closest('fieldset') || document;
    }

    function applyFilter(grid) {
        var scope = scopeOf(grid);
        var toggle = scope.querySelector('.grid-product-only');
        var onlyProduct = !toggle || toggle.checked;
        var product = productInput ? productInput.value.trim() : '';
        var shown = 0;
        Array.prototype.forEach.call(grid.querySelectorAll('.creative-card'), function (card) {
            var ok = !onlyProduct || product === '' || card.getAttribute('data-product') === product;
            card.style.display = ok ? '' : 'none';
            if (ok) { shown++; }
        });
        updateCount(grid, shown);
    }

    function pickedCount(grid) {
        return grid.querySelectorAll('input[type="checkbox"]:checked').length;
    }

    function updateCount(grid, shown) {
        var scope = scopeOf(grid);
        var line = scope.querySelector('.grid-count');
        if (!line) { return; }
        if (typeof shown !== 'number') {
            shown = Array.prototype.filter.call(grid.querySelectorAll('.creative-card'), function (c) {
                return c.style.display !== 'none';
            }).length;
        }
        var total = grid.querySelectorAll('.creative-card').length;
        var picked = pickedCount(grid);
        if (gridKind(grid) === 'tiktok') {
            var b = ttBudget ? parseFloat(ttBudget.value) || 0 : 0;
            var groups = Math.max(1, picked);
            line.textContent = shown + ' of ' + total + ' videos shown · ' + picked + ' picked → '
                + groups + ' ad group(s)' + (b > 0 ? ' × QAR ' + b + ' = QAR ' + (groups * b) + '/day' : '')
                + (picked === 0 ? ' (no video = one ad group without an ad)' : '');
        } else {
            line.textContent = shown + ' of ' + total + ' videos shown · ' + picked + ' picked for this ad set (max ' + MAX_META_PER_SET + ')';
        }
    }

    function refreshMetaTotal() {
        if (!metaTotalHint || !adsetsWrap) { return; }
        var blocks = adsetsWrap.querySelectorAll('[data-adset-block]');
        var sum = 0, vids = 0;
        Array.prototype.forEach.call(blocks, function (block) {
            var b = block.querySelector('.adset-budget');
            sum += b ? parseFloat(b.value) || 0 : 0;
            var grid = block.querySelector('[data-creative-grid]');
            if (grid) { vids += pickedCount(grid); }
        });
        metaTotalHint.textContent = 'Total Meta budget: SAR ' + sum + '/day across ' + blocks.length
            + ' ad set(s) · ' + vids + ' video(s) picked in total.';
        if (addBtn) { addBtn.hidden = blocks.length >= MAX_SETS; }
    }

    function refreshBlockIndices() {
        if (!adsetsWrap) { return; }
        var blocks = adsetsWrap.querySelectorAll('[data-adset-block]');
        Array.prototype.forEach.call(blocks, function (block, i) {
            var title = block.querySelector('.adset-title');
            if (title) { title.textContent = 'Ad Set ' + (i + 1); }
            Array.prototype.forEach.call(block.querySelectorAll('input, select'), function (el) {
                if (el.name) {
                    el.name = el.name.replace(/meta_adsets\[[^\]]*\]/, 'meta_adsets[' + i + ']');
                }
            });
            var remove = block.querySelector('.adset-remove');
            if (remove) { remove.hidden = i === 0; }
        });
        refreshMetaTotal();
    }

    function wireBlock(block) {
        var remove = block.querySelector('.adset-remove');
        if (remove) {
            remove.addEventListener('click', function () {
                block.parentNode.removeChild(block);
                refreshBlockIndices();
            });
        }
    }

    function addAdSet() {
        if (!template || !adsetsWrap) { return; }
        var blocks = adsetsWrap.querySelectorAll('[data-adset-block]');
        if (blocks.length >= MAX_SETS) { return; }
        var prev = blocks[blocks.length - 1];
        var html = (template.innerHTML || '').split('__IDX__').join(String(blocks.length));
        var holder = document.createElement('div');
        holder.innerHTML = html;
        var block = holder.querySelector('[data-adset-block]');
        if (!block) { return; }
        // Inherit the previous block's budget / ages / gender.
        if (prev) {
            var fields = ['budget', 'age_min', 'age_max', 'gender'];
            fields.forEach(function (f) {
                var from = prev.querySelector('[name$="[' + f + ']"]');
                var to = block.querySelector('[name$="[' + f + ']"]');
                if (from && to) { to.value = from.value; }
            });
        }
        adsetsWrap.appendChild(block);
        var grid = block.querySelector('[data-creative-grid]');
        if (grid) { buildGrid(grid); applyFilter(grid); }
        wireBlock(block);
        refreshBlockIndices();
    }

    // ---- Platform sections: show only the ticked platforms ----------------
    // Un-ticking a platform hides its whole form section (the values stay
    // filled, nothing is lost — the section simply is not shown, and the
    // server only builds the ticked platforms anyway). Both ticked =
    // both sections; one ticked = only that one.
    var metaSection = document.getElementById('meta-section');
    var tiktokSection = document.getElementById('tiktok-section');
    function syncPlatformSections() {
        var ticked = {};
        Array.prototype.forEach.call(document.querySelectorAll('.platform-box'), function (box) {
            ticked[box.value] = box.checked;
        });
        if (metaSection) { metaSection.hidden = !ticked['meta']; }
        if (tiktokSection) { tiktokSection.hidden = !ticked['tiktok']; }
    }
    Array.prototype.forEach.call(document.querySelectorAll('.platform-box'), function (box) {
        box.addEventListener('change', syncPlatformSections);
    });
    syncPlatformSections();

    // ---- Init ---------------------------------------------------------------
    Array.prototype.forEach.call(document.querySelectorAll('[data-creative-grid]'), function (grid) {
        buildGrid(grid);
        applyFilter(grid);
    });
    if (adsetsWrap) {
        Array.prototype.forEach.call(adsetsWrap.querySelectorAll('[data-adset-block]'), wireBlock);
        refreshBlockIndices();
    }
    if (addBtn) { addBtn.addEventListener('click', addAdSet); }

    // ---- Live updates (delegated) --------------------------------------------
    document.addEventListener('change', function (ev) {
        var t = ev.target;
        if (t.classList && t.classList.contains('grid-product-only')) {
            var scope = t.closest('[data-adset-block]') || t.closest('fieldset');
            var grid = scope ? scope.querySelector('[data-creative-grid]') : null;
            if (grid) { applyFilter(grid); }
            return;
        }
        if (t.type === 'checkbox' && t.closest && t.closest('[data-creative-grid]')) {
            var g = t.closest('[data-creative-grid]');
            var max = gridKind(g) === 'tiktok' ? MAX_TT : MAX_META_PER_SET;
            if (t.checked && pickedCount(g) > max) {
                t.checked = false;
                window.alert('Up to ' + max + ' videos here — this one was not added.');
            }
            updateCount(g);
            refreshMetaTotal();
        }
    });
    document.addEventListener('input', function (ev) {
        var t = ev.target;
        if (t.classList && t.classList.contains('adset-budget')) { refreshMetaTotal(); }
        if (t === ttBudget) {
            var g = document.querySelector('[data-creative-grid="tiktok"]');
            if (g) { updateCount(g); }
        }
    });
    if (productInput) {
        var refilter = function () {
            Array.prototype.forEach.call(document.querySelectorAll('[data-creative-grid]'), applyFilter);
        };
        productInput.addEventListener('input', refilter);
        productInput.addEventListener('change', refilter);
    }
})();
