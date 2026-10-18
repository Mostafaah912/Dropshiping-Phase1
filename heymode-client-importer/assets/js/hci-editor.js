/* ویرایشگر توضیح کوتاه: زبانه‌های «دیداری» و «کد»، هر دو قابل ویرایش و همگام با هم.
   منطق (کنترلر) از DOM جداست تا با Node قابل تست باشد؛ بخش DOM فقط چسب مرورگر است.
   هیچ منبع خارجی ندارد؛ ویرایشگر دیداری همان TinyMCE خودِ وردپرس است (wp.editor). */
(function (root) {
    'use strict';

    var DANGEROUS_TAGS = ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'form', 'input', 'button', 'textarea', 'select', 'svg', 'math', 'base', 'frame', 'frameset', 'applet'];
    var URL_ATTRS = ['href', 'src', 'xlink:href', 'action', 'formaction', 'data', 'poster'];

    /** پاک‌سازی برای پیش‌نمایش (سند بی‌اثر مرورگر): تگ‌های خطرناک، on-attribute و آدرس‌های javascript: حذف می‌شوند. */
    function sanitizeHtml(html, doc) {
        doc = doc || root.document;
        var inert = doc.implementation.createHTMLDocument('');
        var box = inert.createElement('div');
        box.innerHTML = String(html == null ? '' : html);
        DANGEROUS_TAGS.forEach(function (tag) {
            var found = box.getElementsByTagName(tag);
            while (found.length) { found[0].parentNode.removeChild(found[0]); }
        });
        var all = box.getElementsByTagName('*');
        for (var i = 0; i < all.length; i++) {
            var el = all[i];
            var attrs = Array.prototype.slice.call(el.attributes || []);
            attrs.forEach(function (a) {
                var name = a.name.toLowerCase();
                var value = String(a.value).replace(/[\s\u0000-\u001f]+/g, '').toLowerCase();
                if (name.indexOf('on') === 0 || name === 'style' || (URL_ATTRS.indexOf(name) !== -1 && /^(javascript|data|vbscript):/.test(value))) {
                    el.removeAttribute(a.name);
                }
            });
        }
        return box.innerHTML;
    }

    /**
     * کنترلر ویرایشگر. ui باید این متدها را بدهد:
     *   visualAvailable(), getVisual(), setVisual(html), getCode(), setCode(html), showTab('visual'|'code'),
     *   setWarning(lines[]), setSaveLabel(text), setNotice(text), close(), writeBack(html)
     * clean(html) ⇒ Promise<{html, removed[]}> (پاک‌سازی و حذف نام برند سمت سرور).
     */
    function createController(ui, clean) {
        var tab = 'visual';
        var confirmedOnce = false;

        function currentContent() {
            return tab === 'visual' && ui.visualAvailable() ? ui.getVisual() : ui.getCode();
        }

        function open(value) {
            confirmedOnce = false;
            ui.setWarning([]);
            ui.setSaveLabel('ذخیره');
            ui.setCode(value);
            if (ui.visualAvailable()) {
                ui.setVisual(value);
                ui.setNotice('');
                tab = 'visual';
            } else {
                ui.setNotice('ویرایشگر دیداری بارگذاری نشد؛ می‌توانید متن را در زبانه‌ی «کد» ویرایش کنید.');
                tab = 'code';
            }
            ui.showTab(tab);
        }

        function switchTab(next) {
            if (next === tab) { return; }
            if (next === 'code') {
                if (ui.visualAvailable()) { ui.setCode(ui.getVisual()); }
            } else if (ui.visualAvailable()) {
                ui.setVisual(ui.getCode());
            } else {
                return;
            }
            tab = next;
            ui.showTab(tab);
        }

        function save() {
            var content = currentContent();
            return Promise.resolve(clean(content)).then(function (res) {
                var html = res && typeof res.html === 'string' ? res.html : content;
                var removed = res && res.removed ? res.removed : [];
                if (removed.length > 0 && !confirmedOnce) {
                    // نام هی‌مد در متن بود: متن پاک‌شده را نشان می‌دهیم و تأیید دوباره می‌خواهیم.
                    confirmedOnce = true;
                    ui.setCode(html);
                    if (ui.visualAvailable()) { ui.setVisual(html); }
                    ui.setWarning(removed);
                    ui.setSaveLabel('تأیید و بستن');
                    return { saved: false, html: html, removed: removed };
                }
                ui.writeBack(html);
                ui.close();
                return { saved: true, html: html, removed: removed };
            }, function () {
                // اگر پاک‌سازی سمت سرور ممکن نبود، همان متن نوشته‌شده ذخیره می‌شود (هنگام ورود دوباره پاک‌سازی می‌شود).
                ui.writeBack(content);
                ui.close();
                return { saved: true, html: content, removed: [], fallback: true };
            });
        }

        return { open: open, switchTab: switchTab, save: save, tab: function () { return tab; } };
    }

    root.HciEditor = { sanitizeHtml: sanitizeHtml, createController: createController };

    if (typeof document === 'undefined') { return; }

    // ---------------------------------------------------------------- چسب مرورگر
    var VISUAL_ID = 'hci-editor-visual';
    var visualReady = false;

    function byId(id) { return document.getElementById(id); }

    function wpEditorReady() {
        return !!(root.wp && root.wp.editor && typeof root.wp.editor.initialize === 'function' && root.tinymce);
    }

    function ensureVisual() {
        if (!wpEditorReady()) { return false; }
        if (!visualReady) {
            try {
                root.wp.editor.initialize(VISUAL_ID, {
                    tinymce: { wpautop: true, menubar: false, directionality: 'rtl', toolbar1: 'bold,italic,underline,bullist,numlist,link,unlink,undo,redo', toolbar2: '', height: 240 },
                    quicktags: false,
                    mediaButtons: false
                });
                visualReady = true;
            } catch (e) { return false; }
        }
        return true;
    }

    function updatePreview(box, html) {
        var preview = box.querySelector('.hci-desc__preview');
        if (!preview) { return; }
        var clean = sanitizeHtml(html);
        if (clean.replace(/<[^>]*>/g, '').trim() === '' && clean.indexOf('<img') === -1) {
            preview.innerHTML = '<span class="hci-desc__empty">توضیحی نوشته نشده است</span>';
        } else {
            preview.innerHTML = clean;
        }
    }

    function refresh(textarea) {
        var box = textarea && textarea.closest ? textarea.closest('.hci-desc') : null;
        if (box) { updatePreview(box, textarea.value); }
    }
    root.HciEditor.refresh = refresh;

    function initDom() {
        var overlay = byId('hci-editor-overlay');
        if (!overlay) { return; }
        var ajaxUrl = overlay.getAttribute('data-ajax-url') || '';
        var nonce = overlay.getAttribute('data-nonce') || '';
        var codeArea = byId('hci-editor-code');
        var visualHost = byId('hci-editor-visual-wrap');
        var tabVisual = byId('hci-editor-tab-visual');
        var tabCode = byId('hci-editor-tab-code');
        var warnBox = byId('hci-editor-warning');
        var noticeBox = byId('hci-editor-notice');
        var saveBtn = byId('hci-editor-save');
        var target = null;
        var opener = null;

        // موبایل: وقتی کیبورد باز می‌شود پنجره به اندازه‌ی بخش دیدنی کوچک می‌شود تا دکمه‌های «ذخیره/انصراف» و فیلد زیر کیبورد نمانند.
        function fitViewport() {
            var vv = root.visualViewport;
            if (!vv || overlay.hidden) { return; }
            overlay.style.height = Math.round(vv.height) + 'px';
            overlay.style.top = Math.round(vv.offsetTop) + 'px';
            overlay.style.bottom = 'auto';
        }
        function resetViewport() { overlay.style.height = ''; overlay.style.top = ''; overlay.style.bottom = ''; }
        if (root.visualViewport) {
            root.visualViewport.addEventListener('resize', fitViewport);
            root.visualViewport.addEventListener('scroll', fitViewport);
        }

        var ui = {
            visualAvailable: function () { return ensureVisual() && !!root.tinymce.get(VISUAL_ID); },
            getVisual: function () {
                var ed = root.tinymce.get(VISUAL_ID);
                return ed && !ed.isHidden() ? ed.getContent() : byId(VISUAL_ID).value;
            },
            setVisual: function (html) {
                var ed = root.tinymce.get(VISUAL_ID);
                if (ed && ed.initialized) { ed.setContent(html); } else if (ed) { ed.on('init', function () { ed.setContent(html); }); }
                byId(VISUAL_ID).value = html;
            },
            getCode: function () { return codeArea.value; },
            setCode: function (html) { codeArea.value = html; },
            showTab: function (name) {
                var visual = name === 'visual';
                visualHost.hidden = !visual;
                codeArea.hidden = visual;
                tabVisual.setAttribute('aria-selected', visual ? 'true' : 'false');
                tabCode.setAttribute('aria-selected', visual ? 'false' : 'true');
                tabVisual.classList.toggle('hci-tab--active', visual);
                tabCode.classList.toggle('hci-tab--active', !visual);
            },
            setWarning: function (lines) {
                warnBox.hidden = !lines.length;
                warnBox.innerHTML = '';
                if (lines.length) {
                    var strong = document.createElement('strong');
                    strong.textContent = 'بخشی از توضیح حذف شد چون نام هی‌مد داشت:';
                    var ul = document.createElement('ul');
                    lines.forEach(function (l) { var li = document.createElement('li'); li.textContent = l; ul.appendChild(li); });
                    warnBox.appendChild(strong);
                    warnBox.appendChild(ul);
                }
            },
            setSaveLabel: function (t) { saveBtn.textContent = t; },
            setNotice: function (t) { noticeBox.hidden = !t; noticeBox.textContent = t; },
            close: function () {
                overlay.hidden = true;
                resetViewport();
                document.body.classList.remove('hci-editor-open');
                if (opener && opener.focus) { try { opener.focus(); } catch (e) { /* ignore */ } }
            },
            writeBack: function (html) {
                if (!target) { return; }
                target.value = html;
                target.dispatchEvent(new Event('input', { bubbles: true }));
                target.dispatchEvent(new Event('change', { bubbles: true }));
                refresh(target);
            }
        };

        function clean(html) {
            var body = new URLSearchParams();
            body.set('action', 'hci_clean_description');
            body.set('_ajax_nonce', nonce);
            body.set('html', html);
            return fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (!d || !d.success || !d.data) { throw new Error('bad'); }
                    return d.data;
                });
        }

        var controller = createController(ui, clean);

        document.addEventListener('click', function (e) {
            var btn = e.target && e.target.closest ? e.target.closest('.hci-desc__edit') : null;
            if (!btn) { return; }
            var box = btn.closest('.hci-desc');
            target = box ? box.querySelector('textarea') : null;
            if (!target) { return; }
            opener = btn;
            overlay.hidden = false;
            fitViewport();
            document.body.classList.add('hci-editor-open');
            controller.open(target.value);
            var first = tabVisual;
            try { first.focus(); } catch (err) { /* ignore */ }
        });
        tabVisual.addEventListener('click', function () { controller.switchTab('visual'); });
        tabCode.addEventListener('click', function () { controller.switchTab('code'); });
        saveBtn.addEventListener('click', function () { controller.save(); });
        byId('hci-editor-cancel').addEventListener('click', function () { ui.close(); });
        overlay.addEventListener('keydown', function (e) { if (e.key === 'Escape') { ui.close(); } });

        // پیش‌نمایش اولیه‌ی همه‌ی توضیح‌ها
        Array.prototype.forEach.call(document.querySelectorAll('.hci-desc textarea'), refresh);
    }

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', initDom); } else { initDom(); }
})(typeof window !== 'undefined' ? window : globalThis);
