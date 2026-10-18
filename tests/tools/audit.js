/* سنجش موبایل (داخل صفحه): hciAudit(document, window) ⇒ { overflowPage, overflowEls[], smallTargets[], smallFonts[] } */
function hciAudit(doc, win) {
    var vw = win.innerWidth, out = { vw: vw, overflowPage: 0, overflowEls: [], smallTargets: [], smallFonts: [] };
    var root = doc.documentElement;
    if (root.scrollWidth > root.clientWidth + 1) { out.overflowPage = root.scrollWidth - root.clientWidth; }
    function desc(el) { return el.tagName.toLowerCase() + (el.id ? '#' + el.id : '') + (el.className && typeof el.className === 'string' ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : ''); }
    function visible(el) { var cs = win.getComputedStyle(el); if (cs.display === 'none' || cs.visibility === 'hidden') { return false; } var r = el.getBoundingClientRect(); return r.width > 0 && r.height > 0; }
    function inScroller(el) { for (var p = el.parentElement; p && p !== doc.body; p = p.parentElement) { var cs = win.getComputedStyle(p); if ((cs.overflowX === 'auto' || cs.overflowX === 'scroll') && p.scrollWidth > p.clientWidth) { return true; } } return false; }
    var all = doc.querySelectorAll('.hci-app *, .hci-editor-overlay *, .hci-modal-overlay *');
    for (var i = 0; i < all.length; i++) {
        var el = all[i];
        if (!visible(el)) { continue; }
        if (el.closest && el.closest('thead') && win.getComputedStyle(el.closest('thead')).position === 'absolute') { continue; } // سرستون پنهان‌شده‌ی جدول‌های تبدیل‌شده به کارت
        if (el.closest && el.closest('.hci-progress')) { continue; } // نوار پیشرفت نامعین داخل کادر بریده‌شده حرکت می‌کند
        var r = el.getBoundingClientRect();
        if ((r.right > vw + 1 || r.left < -1) && !inScroller(el) && el.tagName !== 'HTML') { out.overflowEls.push(desc(el) + ' [' + Math.round(r.left) + ',' + Math.round(r.right) + ']'); }
    }
    var targets = doc.querySelectorAll('.hci-app a[href], .hci-app button, .hci-app select, .hci-app summary, .hci-app [role=tab], .hci-app input[type=text], .hci-app input[type=search], .hci-app label.hci-check, .hci-app label.hci-radio, .hci-editor-overlay button, .hci-modal-overlay button');
    for (var j = 0; j < targets.length; j++) {
        var t = targets[j];
        if (!visible(t)) { continue; }
        var inline = t.tagName === 'A' && win.getComputedStyle(t).display === 'inline' && t.closest('p, li, td, h1, h2, h3, .hci-help, .hci-note, .hci-footer');
        if (inline) { continue; }
        var tr = t.getBoundingClientRect();
        if (tr.height < 43.5 || (tr.width < 43.5 && tr.height < 43.5)) { out.smallTargets.push(desc(t) + ' ' + Math.round(tr.width) + 'x' + Math.round(tr.height)); }
    }
    var fields = doc.querySelectorAll('.hci-app input:not([type=hidden]):not([type=checkbox]):not([type=radio]), .hci-app select, .hci-app textarea, .hci-editor-overlay textarea');
    for (var k = 0; k < fields.length; k++) {
        var f = fields[k];
        if (!visible(f)) { continue; }
        var fs = parseFloat(win.getComputedStyle(f).fontSize);
        if (fs < 16) { out.smallFonts.push(desc(f) + ' ' + fs + 'px'); }
    }
    // متن اصلی آموزش حداقل ۱۶ پیکسل
    var texts = doc.querySelectorAll('.hci-lesson__body p, .hci-lesson__body li, .hci-lesson__body dd, .hci-faq summary');
    for (var m = 0; m < texts.length; m++) {
        if (!visible(texts[m])) { continue; }
        var tf = parseFloat(win.getComputedStyle(texts[m]).fontSize);
        if (tf < 16) { out.smallFonts.push(desc(texts[m]) + ' ' + tf + 'px'); }
    }
    return out;
}
