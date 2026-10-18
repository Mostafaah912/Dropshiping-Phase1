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
        initFilterSheet();
        initManualForm();
        initActiveTab();
        initPricingPreview();
        initTypedConfirm();
        initSyncButton();
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})(typeof window !== 'undefined' ? window : globalThis);
