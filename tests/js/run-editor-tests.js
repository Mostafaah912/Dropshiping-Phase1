'use strict';

/**
 * کنترلر ویرایشگر توضیح کوتاه (assets/js/hci-editor.js): زبانه‌های «دیداری» و «کد»، همگام‌سازی، ذخیره از هر دو حالت،
 * جریان هشدار نام برند و بازگشت به «کد» وقتی ویرایشگر دیداری بارگذاری نشود. همان فایل Production بارگذاری می‌شود.
 */

const path = require('path');
global.window = undefined;
require(path.join(__dirname, '..', '..', 'heymode-client-importer', 'assets', 'js', 'hci-editor.js'));
const { createController } = globalThis.HciEditor;
const t = require('./test-helpers');

function makeUi(opts) {
    opts = opts || {};
    const s = { visual: '', code: '', tab: null, warning: [], label: 'ذخیره', notice: '', closed: 0, written: null, visualOk: opts.visual !== false };
    return {
        s,
        visualAvailable: () => s.visualOk,
        getVisual: () => s.visual,
        setVisual: (h) => { s.visual = h; },
        getCode: () => s.code,
        setCode: (h) => { s.code = h; },
        showTab: (n) => { s.tab = n; },
        setWarning: (l) => { s.warning = l; },
        setSaveLabel: (x) => { s.label = x; },
        setNotice: (x) => { s.notice = x; },
        close: () => { s.closed++; },
        writeBack: (h) => { s.written = h; },
    };
}
const passthrough = (h) => Promise.resolve({ html: h, removed: [] });

(async () => {
    t.section('پیش‌فرض دیداری و تغییر بین دو زبانه');
    let ui = makeUi();
    let c = createController(ui, passthrough);
    c.open('<p>سلام <strong>دنیا</strong></p>');
    t.assert(ui.s.tab === 'visual' && c.tab() === 'visual', 'پیش‌فرض: زبانه‌ی «دیداری»');
    t.assert(ui.s.visual === '<p>سلام <strong>دنیا</strong></p>' && ui.s.code === '<p>سلام <strong>دنیا</strong></p>' && ui.s.notice === '', 'هر دو نما با مقدار اولیه پر شدند، بدون پیام');
    ui.s.visual = '<p>ویرایش در دیداری</p>';
    c.switchTab('code');
    t.assert(ui.s.tab === 'code' && ui.s.code === '<p>ویرایش در دیداری</p>', 'دیداری ⇒ کد: تغییر دیداری در کد آمد');
    ui.s.code = '<p>ویرایش در کد <em>مورب</em></p>';
    c.switchTab('visual');
    t.assert(ui.s.tab === 'visual' && ui.s.visual === '<p>ویرایش در کد <em>مورب</em></p>', 'کد ⇒ دیداری: تغییر کد در دیداری آمد');
    c.switchTab('visual');
    t.assert(ui.s.tab === 'visual', 'کلیک روی زبانه‌ی فعال چیزی را عوض نمی‌کند');

    t.section('ذخیره از هر دو حالت');
    let r = await c.save();
    t.assert(r.saved && ui.s.written === '<p>ویرایش در کد <em>مورب</em></p>' && ui.s.closed === 1, 'ذخیره از حالت دیداری: مقدار دیداری نوشته شد و پنجره بسته شد');
    ui = makeUi(); c = createController(ui, passthrough);
    c.open('<p>اول</p>');
    c.switchTab('code');
    ui.s.code = '<p>ویرایش دستی کد</p><ul><li>الف</li></ul>';
    r = await c.save();
    t.assert(r.saved && ui.s.written === '<p>ویرایش دستی کد</p><ul><li>الف</li></ul>', 'ذخیره از حالت کد: مقدار کد نوشته شد');
    ui = makeUi(); c = createController(ui, passthrough);
    c.open('');
    r = await c.save();
    t.assert(r.saved && ui.s.written === '', 'ورودی خالی: خالی ذخیره می‌شود');
    ui = makeUi(); c = createController(ui, passthrough);
    const fa = '<p>متن <strong>فارسی <em>تو در تو <u>عمیق</u></em></strong></p><ol><li>یک</li><li>دو</li></ol>';
    c.open(fa); c.switchTab('code'); c.switchTab('visual');
    r = await c.save();
    t.assert(ui.s.written === fa, 'متن فارسی با تگ‌های تو در تو بعد از رفت‌وبرگشت زبانه‌ها دست‌نخورده ذخیره شد');

    t.section('پاک‌سازی سمت سرور و هشدار نام برند در پنجره');
    ui = makeUi();
    let calls = 0;
    c = createController(ui, (h) => { calls++; return Promise.resolve({ html: '<p>تمیز</p>', removed: calls === 1 ? ['فروشگاه هی‌مد'] : [] }); });
    c.open('<p>تمیز</p><p>فروشگاه هی‌مد</p>');
    r = await c.save();
    t.assert(!r.saved && ui.s.closed === 0 && ui.s.written === null, 'اگر سرور چیزی حذف کرد، پنجره بسته نمی‌شود و هنوز چیزی ذخیره نشده');
    t.assert(JSON.stringify(ui.s.warning) === JSON.stringify(['فروشگاه هی‌مد']) && ui.s.label === 'تأیید و بستن' && ui.s.visual === '<p>تمیز</p>' && ui.s.code === '<p>تمیز</p>', 'هشدار با خط حذف‌شده، دکمه «تأیید و بستن» و متن پاک‌شده در هر دو نما');
    r = await c.save();
    t.assert(r.saved && ui.s.written === '<p>تمیز</p>' && ui.s.closed === 1, 'تأیید دوم: متن پاک‌شده ذخیره و بسته شد');
    ui = makeUi();
    c = createController(ui, () => Promise.resolve({ html: '<p>x</p>', removed: [] }));
    c.open('<p>x</p>'); r = await c.save();
    t.assert(r.saved && ui.s.warning.length === 0 && ui.s.closed === 1, 'اگر چیزی حذف نشد، بی‌هشدار ذخیره می‌شود');
    ui = makeUi();
    c = createController(ui, () => Promise.reject(new Error('network')));
    c.open('<p>خام</p>'); r = await c.save();
    t.assert(r.saved && r.fallback && ui.s.written === '<p>خام</p>' && ui.s.closed === 1, 'خطای شبکه: همان متن ذخیره می‌شود (هنگام ورود دوباره پاک‌سازی می‌شود)');

    t.section('وقتی ویرایشگر دیداری بارگذاری نشد: بازگشت به «کد» با پیام ساده');
    ui = makeUi({ visual: false });
    c = createController(ui, passthrough);
    c.open('<p>متن</p>');
    t.assert(ui.s.tab === 'code' && ui.s.notice.indexOf('ویرایشگر دیداری بارگذاری نشد') !== -1 && ui.s.notice.indexOf('کد') !== -1, 'زبانه‌ی کد باز می‌شود و پیام ساده می‌آید: «' + ui.s.notice + '»');
    c.switchTab('visual');
    t.assert(ui.s.tab === 'code', 'رفتن به دیداری وقتی در دسترس نیست ممکن نیست');
    ui.s.code = '<p>از کد</p>';
    r = await c.save();
    t.assert(r.saved && ui.s.written === '<p>از کد</p>', 'ذخیره از «کد» کار می‌کند');
    t.assert(!/HTML|ویرایشگر کد/.test(ui.s.notice), 'پیام شامل واژه‌ی فنی نیست');

    t.summary('ویرایشگر توضیح کوتاه (کنترلر)');
})();
