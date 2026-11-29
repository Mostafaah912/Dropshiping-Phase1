// Isolated WordPress/WooCommerce only. Requires the catalog MU fixture and Puppeteer.
const puppeteer = require('puppeteer-core');
const fs = require('fs');
const base = process.env.HCI_TEST_BASE || 'http://127.0.0.1:9477';
if (!/^http:\/\/127\.0\.0\.1:\d+$/.test(base)) throw new Error('Local isolated test URL required');
const out = process.env.HCI_TEST_OUT || '/tmp/hci-catalog-ui';
fs.mkdirSync(out, {recursive: true});
(async () => {
 const browser = await puppeteer.launch({executablePath:'/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',headless:true});
 try {
  const page = await browser.newPage();
  await page.setViewport({width:1440,height:1100});
  await page.setRequestInterception(true);
  page.on('request', r => new URL(r.url()).hostname === '127.0.0.1' || r.url().startsWith('data:') ? r.continue() : r.abort());
  page.setDefaultNavigationTimeout(90000);
 const errors=[];page.on('pageerror', e=>errors.push(String(e)));
  const grid = base+'/wp-admin/admin.php?page=heymode-client-importer-products';
  await page.goto(base+'/wp-login.php',{waitUntil:'networkidle2'});
  if (await page.$('#user_login')) {
   await page.type('#user_login', 'qa');
   await page.type('#user_pass', 'synthetic-only-password');
   await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}), page.click('#wp-submit')]);
  }
  await page.goto(grid,{waitUntil:'domcontentloaded'});
  await page.waitForSelector('#hci-result-count',{timeout:180000});
  await page.$eval('#hci-refresh-form',form=>form.requestSubmit());
  await page.waitForSelector('.hci-catalog-progress',{timeout:60000});
  await page.screenshot({path:out+'/progress.png'});
  await page.waitForSelector('.notice-success',{timeout:180000});
  const success=await page.$eval('.notice-success',el=>el.textContent.trim());
  const count=await page.$eval('#hci-result-count',el=>el.textContent.trim());
  if(!success.includes('۳٬۱۰۰')||!count.includes('۳٬۱۰۰'))throw new Error('counter mismatch '+success+' / '+count);
  await page.screenshot({path:out+'/success.png'});
  const ids=()=>page.$$eval('.hci-card',els=>els.map(el=>Number(el.dataset.id)).sort((a,b)=>a-b));
  const search=async q=>{
   await page.$eval('#hci-search',(el,value)=>{el.value=value;},q);
   await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.$eval('#hci-filter-form',form=>form.requestSubmit())]);
   return ids();
  };
  const burgundy=await search('زرشکی');
  if(JSON.stringify(burgundy)!=='[101,102,103,104,106]')throw new Error('burgundy IDs '+burgundy);
  await page.screenshot({path:out+'/burgundy.png'});
  const mascara=await search('ریمل زرشکی');if(JSON.stringify(mascara)!=='[101,102,103]')throw new Error('mascara IDs '+mascara);
  const sku=await search('V-5002');if(JSON.stringify(sku)!=='[106]')throw new Error('variation SKU '+sku);
  const parentSKU=await search('P-103');if(parentSKU[0]!==103 || parentSKU.some(id=>!String(id).startsWith('103')))throw new Error('parent SKU '+parentSKU);
  const exactFirst=await page.$eval('.hci-card',el=>Number(el.dataset.id));
  if(exactFirst!==103)throw new Error('exact SKU must rank first');
  await page.$eval('#hci-search',el=>{el.value='';});
  await page.select('#hci-stock','instock');
  await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.$eval('#hci-filter-form',form=>form.requestSubmit())]);
  const filteredCount=await page.$eval('#hci-result-count',el=>el.textContent.trim());
  if(!filteredCount.includes('۱٬۵۵۰'))throw new Error('filtered count '+filteredCount);
  await page.screenshot({path:out+'/filtered.png'});
  await page.goto(grid+'&fixture_failure=1',{waitUntil:'domcontentloaded'});
  const beforeFailureIDs=await ids();
  await Promise.all([page.waitForNavigation({waitUntil:'domcontentloaded'}),page.$eval('#hci-refresh-form',form=>form.requestSubmit())]);
  await page.waitForSelector('.notice-error');
  const failure=await page.$eval('.notice-error',el=>el.textContent.trim());
  if(!failure.includes('فهرست قبلی')||await page.$('.notice-success'))throw new Error('failure state '+failure);
  const failureCount=await page.$eval('#hci-result-count',el=>el.textContent.trim());
  const afterFailureIDs=await ids();
  if(failureCount!==count || JSON.stringify(beforeFailureIDs)!==JSON.stringify(afterFailureIDs))throw new Error('previous catalog was not preserved');
  await page.screenshot({path:out+'/failure.png'});
  const result={success,count,burgundy,mascara,variationSKU:sku,parentSKU,filteredCount,failure,failureCount,previousCardsPreserved:true,pageErrors:errors};
  fs.writeFileSync(out+'/result.json',JSON.stringify(result,null,2));
  console.log(JSON.stringify(result,null,2));
  if(errors.length)throw new Error('browser errors');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
