'use strict';

/** رفتار جاوااسکریپت صفحه‌ی آموزش (assets/js/hci-admin.js): باز شدن درس لنگر‌شده و باز شدن همه هنگام چاپ. */
const path = require('path');
const t = require('./test-helpers');

function makeLesson(id) {
    return { id, tagName: 'DETAILS', open: false, closest() { return null; }, scrollIntoView() { this.scrolled = true; } };
}
const lessons = ['lesson-start', 'lesson-pricing', 'lesson-update'].map(makeLesson);
const faq = [{ open: false, tagName: 'DETAILS' }];
const listeners = {};
global.window = { location: { hash: '#lesson-pricing' }, addEventListener(n, f) { listeners[n] = f; } };
global.document = {
    readyState: 'complete',
    getElementById(id) { return lessons.find((l) => l.id === id) || null; },
    querySelector() { return null; },
    querySelectorAll(sel) {
        if (sel === 'details.hci-lesson') { return lessons; }
        if (sel === 'details.hci-lesson, .hci-faq details') { return lessons.concat(faq); }
        return [];
    },
    addEventListener() {},
};
require(path.join(__dirname, '..', '..', 'heymode-client-importer', 'assets', 'js', 'hci-admin.js'));

t.section('لنگر و چاپ');
t.assert(lessons[1].open === true && lessons[1].scrolled === true, 'با #lesson-pricing همان درس باز و به آن اسکرول شد');
t.assert(lessons[0].open === false && lessons[2].open === false, 'درس‌های دیگر دست‌نخورد (درس اول را خودِ HTML باز می‌گذارد)');
window.location.hash = '#lesson-update';
listeners.hashchange();
t.assert(lessons[2].open === true, 'با تغییر لنگر، درس تازه هم باز می‌شود');
window.location.hash = '#nothing-here';
listeners.hashchange();
t.assert(true, 'لنگر ناشناخته خطا نمی‌دهد');
listeners.beforeprint();
t.assert(lessons.every((l) => l.open) && faq[0].open, 'هنگام چاپ همه‌ی درس‌ها و پرسش‌ها باز می‌شوند');
t.summary('آموزش (جاوااسکریپت)');
