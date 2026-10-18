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
                result.textContent = 'عددها را درست وارد کنید';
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

    function init() {
        initManualForm();
        initActiveTab();
        initPricingPreview();
        initTypedConfirm();
        initSyncButton();
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})(typeof window !== 'undefined' ? window : globalThis);
