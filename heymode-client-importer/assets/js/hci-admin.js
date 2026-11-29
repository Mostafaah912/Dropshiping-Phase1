/* رفتار صفحه‌های پلاگین هی‌مد؛ بدون هیچ کتابخانه‌ای. */
(function (root) {
    'use strict';

    /**
     * همان فرمول HCI_Pricing::resolve_price/explain در PHP:
     *   قیمت فروش = (قیمت هی‌مد + مبلغ اضافه) × (۱ + درصد سود ÷ ۱۰۰)
     * گرد کردن فقط برای نمایش: نزدیک‌ترین تومان، نیم به بالا (floor(x + 0.5)).
     */
    function roundDisplay(value) {
        return Math.floor(value + 0.5);
    }

    function calcPrice(base, fixed, percent) {
        var subtotal = base + fixed;
        var final = roundDisplay(subtotal * (1 + (percent / 100)));
        var shownSubtotal = roundDisplay(subtotal);
        return {
            base: roundDisplay(base),
            fixed: roundDisplay(fixed),
            subtotal: shownSubtotal,
            profit: final - shownSubtotal, // مراحل نمایش‌داده‌شده همیشه با هم جمع می‌شوند
            final: final
        };
    }

    function normalizeNumber(text) {
        var map = { '۰': '0', '۱': '1', '۲': '2', '۳': '3', '۴': '4', '۵': '5', '۶': '6', '۷': '7', '۸': '8', '۹': '9',
            '٠': '0', '١': '1', '٢': '2', '٣': '3', '٤': '4', '٥': '5', '٦': '6', '٧': '7', '٨': '8', '٩': '9',
            '٬': '', ',': '', '،': '', '٫': '.' };
        var out = String(text == null ? '' : text).replace(/[۰-۹٠-٩٬,،٫]/g, function (c) { return map[c]; }).trim();
        return /^-?\d+(\.\d+)?$/.test(out) ? parseFloat(out) : null;
    }

    function fa(n) {
        return new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 0 }).format(n);
    }

    root.hciCalcPrice = calcPrice;
    root.hciNormalizeNumber = normalizeNumber;

    if (typeof document === 'undefined') { return; }

    function byId(id) { return document.getElementById(id); }

    function initPricingPreview() {
        var sample = byId('hci_sample_price');
        if (!sample) { return; }
        var fixedInput = byId('hci_fixed_amount');
        var percentInput = byId('hci_percent');
        function update() {
            var base = normalizeNumber(sample.value);
            var fixed = normalizeNumber(fixedInput.value);
            var percent = normalizeNumber(percentInput.value);
            var result = byId('hci_preview_result');
            var steps = byId('hci_preview_steps');
            if (base === null || fixed === null || percent === null || base < 0 || fixed < 0 || percent < 0) {
                result.textContent = 'به‌نظر می‌رسد یکی از عددها درست نیست؛ لطفاً دوباره بررسی کنید';
                steps.hidden = true;
                return;
            }
            var r = calcPrice(base, fixed, percent);
            result.textContent = fa(r.final) + ' تومان';
            steps.hidden = false;
            var sums = steps.querySelectorAll('.hci-steps__sum');
            sums[0].textContent = fa(r.base) + ' تومان';
            sums[1].textContent = fa(r.subtotal) + ' تومان';
            sums[2].textContent = fa(r.final) + ' تومان';
            byId('hci_step2_label').textContent = 'با مبلغ اضافه (+ ' + fa(r.fixed) + ')';
            byId('hci_step3_label').textContent = 'با ' + fa(Math.round(percent * 100) / 100) + '٪ سود (+ ' + fa(r.profit) + ')';
        }
        [sample, fixedInput, percentInput].forEach(function (el) { el.addEventListener('input', update); });
        update();
    }

    function initTypedConfirm() {
        var input = byId('hci-delete-confirm-text');
        var button = byId('hci-delete-submit');
        if (!input || !button) { return; }
        var word = input.getAttribute('data-word') || '';
        function sync() { button.disabled = input.value.trim() !== word; }
        input.addEventListener('input', sync);
        sync();
    }

    function initSyncButton() {
        var form = byId('hci-sync-form');
        if (!form) { return; }
        form.addEventListener('submit', function () {
            var button = byId('hci-sync-btn');
            button.disabled = true;
            var msg = byId('hci-sync-msg');
            if (msg) { msg.textContent = 'در حال بروزرسانی… لطفاً صفحه را نبندید.'; }
        });
        var full = byId('hci-reconcile-form');
        if (full) {
            full.addEventListener('submit', function () {
                var button = byId('hci-reconcile-btn');
                button.disabled = true;
                var msg = byId('hci-reconcile-msg');
                if (msg) { msg.textContent = 'در حال بررسی… چند دقیقه طول می‌کشد؛ صفحه را نبندید.'; }
            });
        }
    }

    // تب فعال هنگام باز شدن صفحه در نوار تب‌ها (موبایل) در دید باشد.
    function initActiveTab() {
        var active = document.querySelector('.hci-tab--active');
        if (active && active.scrollIntoView) {
            try { active.scrollIntoView({ block: 'nearest', inline: 'center' }); } catch (e) { /* مرورگر قدیمی */ }
        }
    }

    // نوار فیلتر: روی موبایل فیلترها پشت دکمه‌ی «فیلترها» در یک ورقه‌ی پایین باز می‌شوند.
    function initFilterSheet() {
        var toggle = byId('hci-filter-toggle');
        var sheet = byId('hci-filter-sheet');
        if (!toggle || !sheet) { return; }
        var app = document.querySelector('.hci-app');
        if (app) { app.classList.add('hci-js'); }
        var backdrop = byId('hci-sheet-backdrop');
        function setOpen(open) {
            sheet.classList.toggle('hci-is-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (backdrop) { backdrop.hidden = !open; }
            if (open) {
                var first = sheet.querySelector('select, input, button');
                if (first) { try { first.focus(); } catch (e) { /* ignore */ } }
            } else {
                try { toggle.focus(); } catch (e) { /* ignore */ }
            }
        }
        toggle.addEventListener('click', function () { setOpen(!sheet.classList.contains('hci-is-open')); });
        var close = byId('hci-sheet-close');
        if (close) { close.addEventListener('click', function () { setOpen(false); }); }
        if (backdrop) { backdrop.addEventListener('click', function () { setOpen(false); }); }
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheet.classList.contains('hci-is-open')) { setOpen(false); } });
        // حالت «در حال بارگذاری» برای اعمال فیلتر و دریافت دوباره
        var forms = [['hci-filter-form', 'hci-filter-apply'], ['hci-refresh-form', 'hci-refresh-btn']];
        forms.forEach(function (pair) {
            var f = byId(pair[0]);
            var b = byId(pair[1]);
            if (f && b) {
                f.addEventListener('submit', function () {
                    b.classList.add('hci-is-loading');
                    window.setTimeout(function () { b.disabled = true; }, 0);
                });
            }
        });
    }

    function initManualForm() {
        var form = byId('hci-manual-form');
        if (!form) { return; }
        form.addEventListener('submit', function () {
            var bar = byId('hci-manual-progress');
            if (bar) { bar.hidden = false; }
            window.setTimeout(function () {
                Array.prototype.forEach.call(form.querySelectorAll('button'), function (b) { b.disabled = true; });
            }, 0);
        });
    }


    // اعلان‌های سایت: حافظه‌ی باز/بسته، نشان «جدید»، شمارنده و انتقال اعلان‌های دیررسیده.
    function initNotices() {
        var wrap = document.querySelector('.hci-app');
        if (!wrap) { return; }
        function store(k, v) { try { if (v === undefined) { return window.localStorage.getItem(k); } window.localStorage.setItem(k, v); } catch (e) { return null; } return null; }
        function bar() { return wrap.querySelector('[data-hci-notices]'); }
        function items(sec) {
            return Array.prototype.filter.call(sec.querySelector('[data-hci-notices-list]').children, function (el) {
                return el.matches('.notice, .updated, .error, .update-nag');
            });
        }
        function recount(sec) {
            var n = items(sec).length;
            var label = sec.querySelector('[data-hci-notices-label]');
            if (!n && !sec.querySelector('[data-hci-notices-list]').textContent.trim()) { sec.hidden = true; return; }
            if (label && n) { label.textContent = 'اعلان‌های سایت (' + String(n).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'.charAt(d); }) + ')'; }
        }
        function setup(sec) {
            if (sec.getAttribute('data-ready')) { return; }
            sec.setAttribute('data-ready', '1');
            var box = sec.querySelector('details');
            var sig = sec.getAttribute('data-sig') || '';
            var badge = sec.querySelector('[data-hci-notices-new]');
            if (store('hci_notices_open') === '1') { box.open = true; store('hci_notices_seen', sig); }
            else if (badge && store('hci_notices_seen') !== sig) { badge.hidden = false; }
            box.addEventListener('toggle', function () {
                store('hci_notices_open', box.open ? '1' : '0');
                if (box.open) { store('hci_notices_seen', sig); if (badge) { badge.hidden = true; } }
            });
            new MutationObserver(function () { recount(sec); }).observe(sec.querySelector('[data-hci-notices-list]'), { childList: true, subtree: true });
        }
        var sec = bar();
        if (sec) { setup(sec); }
        function adopt(node) {
            if (node.nodeType !== 1 || !node.matches('.notice, .updated, .error, .update-nag') || node.classList.contains('hci-notice') || node.closest('[data-hci-notices]')) { return; }
            var s = bar();
            if (!s) {
                s = document.createElement('section');
                s.className = 'hci-notices'; s.setAttribute('data-hci-notices', ''); s.setAttribute('aria-label', 'اعلان‌های سایت');
                s.innerHTML = '<details class="hci-notices__box"><summary class="hci-notices__bar"><span class="hci-notices__label" data-hci-notices-label>اعلان‌های سایت</span><span class="hci-notices__flag hci-notices__flag--new" data-hci-notices-new hidden>جدید</span></summary><div class="hci-notices__list" data-hci-notices-list></div></details>';
                wrap.insertBefore(s, wrap.firstChild);
                setup(s);
            }
            node.classList.add('inline');
            s.querySelector('[data-hci-notices-list]').appendChild(node);
            s.hidden = false;
            var b = s.querySelector('[data-hci-notices-new]');
            if (b && !s.querySelector('details').open) { b.hidden = false; }
            recount(s);
        }
        var host = document.getElementById('wpbody-content') || wrap.parentNode;
        Array.prototype.slice.call(host.children).forEach(adopt);
        new MutationObserver(function (list) {
            list.forEach(function (m) { Array.prototype.forEach.call(m.addedNodes, adopt); });
        }).observe(host, { childList: true });
        new MutationObserver(function (list) {
            list.forEach(function (m) { Array.prototype.forEach.call(m.addedNodes, adopt); });
        }).observe(wrap, { childList: true });
    }

    // آموزش: درسی که با لنگر انتخاب شده باز شود؛ هنگام چاپ همه‌ی درس‌ها باز شوند.
    function initGuide() {
        var lessons = document.querySelectorAll('details.hci-lesson');
        if (!lessons.length) { return; }
        function openFromHash() {
            var id = (window.location.hash || '').replace('#', '');
            if (!id) { return; }
            var el = document.getElementById(id);
            if (el && el.tagName === 'DETAILS') {
                el.open = true;
                try { el.scrollIntoView({ block: 'start' }); } catch (e) { /* مرورگر قدیمی */ }
            } else if (el && el.closest && el.closest('details')) {
                el.closest('details').open = true;
            }
        }
        window.addEventListener('hashchange', openFromHash);
        openFromHash();
        window.addEventListener('beforeprint', function () {
            Array.prototype.forEach.call(document.querySelectorAll('details.hci-lesson, .hci-faq details'), function (d) { d.open = true; });
        });
    }

    function init() {
        initGuide();
        initNotices();
        initFilterSheet();
        initManualForm();
        initActiveTab();
        initPricingPreview();
        initTypedConfirm();
        initSyncButton();
    }
    function continueCatalog() {
        var status = document.querySelector('.hci-catalog-progress');
        if (!status) { return; }
        var button = byId('hci-refresh-btn');
        if (button) { button.disabled = true; button.textContent = 'در حال دریافت…'; }
        var body = new URLSearchParams({action: 'hci_refresh_catalog', _ajax_nonce: status.dataset.nonce});
        fetch(typeof ajaxurl === 'string' ? ajaxurl : 'admin-ajax.php', {
            method: 'POST', credentials: 'same-origin', body: body
        }).then(function (response) { if (!response.ok) { throw new Error('request'); } return response.json(); })
        .then(function (response) {
            if (!response.success) { throw new Error('request'); }
            if (response.data.in_progress) { setTimeout(continueCatalog, 800); return; }
            var url = new URL(location.href);
            url.searchParams.set('hci_notice', 'cache_refreshed');
            location.replace(url.toString());
        }).catch(function () {
            status.setAttribute('role', 'alert');
            status.querySelector('p').textContent = 'دریافت ادامه پیدا نکرد. اگر فهرست قبلی موجود باشد، همان نمایش داده می‌شود. برای ادامه دوباره تلاش کنید.';
            if (button) { button.disabled = false; button.textContent = 'ادامهٔ دریافت از هی‌مد'; }
        });
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', continueCatalog); } else { continueCatalog(); }

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})(typeof window !== 'undefined' ? window : globalThis);
