// بررسی خودکار در وردپرس واقعی (Playground): پاورقی وردپرس همیشه باید زیر همه‌ی محتوا باشد و روی چیزی نیفتد.
// استفاده: NODE_PATH=<پوشه‌ی node_modules با puppeteer-core> BASE=http://127.0.0.1:9400 node tests/tools/footer-check.js
const puppeteer = require('puppeteer-core');
const BASE = process.env.BASE || 'http://127.0.0.1:9400';
const OUT = process.env.OUT || '';
const PAGES = (process.env.PAGES || [
  'page=heymode-client-importer&tab=connection', 'page=heymode-client-importer&tab=pricing', 'page=heymode-client-importer&tab=reset',
  'page=heymode-client-importer&tab=guide', 'page=heymode-client-importer-sync', 'page=heymode-client-importer-products', 'page=heymode-client-importer-review',
  'page=heymode-wholesale', 'page=heymode-wholesale-api', 'page=heymode-wholesale-sites', 'page=heymode-wholesale-reports',
].join('|')).split('|');
const WIDTHS = [1280, 768, 390, 360];
(async () => {
  const b = await puppeteer.launch({executablePath: '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', headless: 'new'});
  const p = await b.newPage();
  await p.goto(BASE + '/wp-login.php', {waitUntil: 'networkidle2'});
  let pass = 0, fail = 0;
  for (const q of PAGES) for (const notices of [true, false]) for (const w of WIDTHS) {
    await p.setViewport({width: w, height: 800});
    await p.goto(`${BASE}/wp-admin/admin.php?${q}${notices ? '' : '&no_notices=1'}`, {waitUntil: 'networkidle2'});
    await new Promise(r => setTimeout(r, 300));
    const r = await p.evaluate(() => {
      const f = document.getElementById('wpfooter');
      if (!f || getComputedStyle(f).display === 'none') return {skip: f ? 'display:none' : 'بدون پاورقی'};
      const fr = f.getBoundingClientRect(), fTop = fr.top + scrollY;
      let maxBottom = 0, culprit = '';
      document.querySelectorAll('#wpcontent .wrap, #wpcontent .wrap *, #wpcontent .notice').forEach(e => {
        if (e.closest('#wpfooter')) return;
        const c = getComputedStyle(e);
        if (c.display === 'none' || c.visibility === 'hidden' || c.position === 'fixed') return;
        let hidden = false;
        for (let a = e.parentElement; a && a.id !== 'wpcontent'; a = a.parentElement) {
          if (a.tagName === 'DETAILS' && !a.open) { const sm = [...a.children].find(c => c.tagName === 'SUMMARY'); if (!(sm && sm.contains(e))) { hidden = true; break; } }
        }
        if (hidden) return; // محتوای بسته‌ی details دیده نمی‌شود
        const rr = e.getBoundingClientRect();
        if (rr.height === 0 || rr.width === 0) return;
        if (rr.bottom + scrollY > maxBottom) { maxBottom = rr.bottom + scrollY; culprit = e.tagName + '.' + String(e.className).slice(0, 30); }
      });
      return {fTop: Math.round(fTop), maxBottom: Math.round(maxBottom), culprit, hscroll: document.documentElement.scrollWidth > innerWidth + 1,
        title: document.title.slice(0, 30), is404: /not allowed|دسترسی|Cannot|error/i.test(document.body.innerText.slice(0, 300)) && !document.querySelector('.hci-app,.hmw-wrap,.wrap h1')};
    });
    if (r.skip) { console.log(`SKIP ${q} w=${w} notices=${notices} (${r.skip}: پاورقی وردپرس در این عرض نمایش داده نمی‌شود)`); continue; }
    const ok = r.fTop >= r.maxBottom - 1 && !r.hscroll;
    ok ? pass++ : fail++;
    console.log(`${ok ? 'PASS' : 'FAIL'} ${q} w=${w} notices=${notices} footerTop=${r.fTop} contentBottom=${r.maxBottom}(${r.culprit}) hscroll=${r.hscroll}`);
    if (OUT && notices && (w === 1280 || w === 390) && /tab=connection|importer-sync|wholesale-sites/.test(q)) {
      await p.screenshot({path: `${OUT}/${q.replace(/[^a-z0-9]+/gi, '_')}-${w}.png`, fullPage: true});
    }
  }
  console.log(`\nPASS: ${pass}\nFAIL: ${fail}`);
  await b.close();
  process.exit(fail ? 1 : 0);
})();
