<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۷ کار ۴: قیمت بدون «.0000» در همه‌ی لایه‌ها (PHP " . PHP_VERSION . ")\n";

function pn_reset(): Fake_WPDB {
    hci_test_reset_wc_fakes();
    $w = hci_test_create_product_map_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array();
    HCI_Pricing::save(0.0, 0.0, 'publish');
    return $w;
}
function pn_payload(array $o = array()): array {
    return array_merge(array('name' => 'محصول', 'short_description' => '', 'featured_image' => null, 'images' => array(), 'category_path' => array(),
        'product_type' => 'simple', 'sku' => 'hmp-1', 'price' => '449991.0000', 'stock_quantity' => null, 'stock_status' => 'instock', 'variations' => array()), $o);
}
function pn_run(int $id, array $p): array {
    HCI_DB::queue_import($id, $p['sku'] ?? null, (string) wp_json_encode($p));
    HCI_Import::process_import_action($id);
    return HCI_DB::get_map_row($id);
}

// ============================================================================
test_section('لایه‌ی ۱ — علت: ستون قیمت مبدا DECIMAL(20,4) است و رشته‌ی «449991.0000» می‌دهد');
$db = (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-db.php');
test_assert(strpos($db, 'price DECIMAL(20,4) NULL') !== false, 'مبدا: ستون price از نوع DECIMAL(20,4) است (MySQL همیشه چهار رقم اعشار برمی‌گرداند)');
$api = (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-rest-api.php');
test_assert(strpos($api, "'price' => \$row['price'] !== null ? (string) \$row['price'] : null") !== false, 'مبدا: API همان رشته را بدون نرمال‌سازی برمی‌گرداند (قرارداد API دست‌نخورد؛ مشتری نرمال می‌کند)');

// ============================================================================
test_section('نرمال‌سازی قیمت خام ورودی');
$cases = array('449991.0000' => '449991', '100000' => '100000', '100000.50' => '100000.5', '0.0000' => '0', '000123.4500' => '123.45', '0.5' => '0.5', '10.000' => '10', ' 77.0 ' => '77');
foreach ($cases as $in => $out) {
    test_assert(HCI_Pricing::normalize_raw_price($in) === $out, "«{$in}» ← «{$out}»");
}
foreach (array('', '   ', null, '-5', '-0.0001', 'abc', '12abc', '1e5', array(), true) as $bad) {
    test_assert(HCI_Pricing::normalize_raw_price($bad) === null, 'ورودی نامعتبر/خالی/منفی ⇒ null: ' . json_encode($bad));
}
test_assert(HCI_Pricing::format_store_price(494990.10000000003) === '494990' && HCI_Pricing::format_store_price(2.5) === '3' && HCI_Pricing::format_store_price(0.0) === '0' && HCI_Pricing::format_store_price(-4.0) === '0', 'رشته‌ی ذخیره: نزدیک‌ترین تومان، نیم به بالا، بدون نویز شناور، هرگز منفی');
test_assert(HCI_Pricing::clean_stored_price('449991.0000') === '449991' && HCI_Pricing::clean_stored_price('449991') === null && HCI_Pricing::clean_stored_price('') === null && HCI_Pricing::clean_stored_price('abc') === null && HCI_Pricing::clean_stored_price('100.5') === '101', 'تشخیص مقدار ذخیره‌شده‌ی غیرتمیز');

// ============================================================================
test_section('لایه‌ی ۲ و ۳ — ورود: مقدار ذخیره‌شده در ووکامرس (ساده، متغیر، تنوع‌ها)');
pn_reset();
$row = pn_run(1, pn_payload());
$p = wc_get_product((int) $row['dest_product_id']);
test_assert($p->get_regular_price() === '449991' && $p->get_price() === '449991', 'محصول ساده: regular_price و price برابر «449991» (نه 449991.0000)');
pn_reset();
HCI_Pricing::save(5000.0, 10.0, 'publish');
$row = pn_run(2, pn_payload(array('price' => '100000.0000')));
$p = wc_get_product((int) $row['dest_product_id']);
test_assert($p->get_regular_price() === '115500' && $p->get_price() === '115500', 'با فرمول (۵٬۰۰۰ + ۱۰٪): «115500» دقیق');
pn_reset();
HCI_Pricing::save(0.0, 7.5, 'publish');
$row = pn_run(3, pn_payload(array('price' => '100001.0000')));
test_assert(wc_get_product((int) $row['dest_product_id'])->get_regular_price() === '107501', 'اعشار واقعیِ حاصل (۱۰۷۵۰۱٫۰۷۵) به نزدیک‌ترین تومان گرد می‌شود، بدون نویز');
pn_reset();
$row = pn_run(4, pn_payload(array('price' => '100000.50')));
test_assert(wc_get_product((int) $row['dest_product_id'])->get_regular_price() === '100001', 'ورودی اعشاری «100000.50» ⇒ ۱۰۰۰۰۱ (نیم به بالا)');
pn_reset();
$row = pn_run(5, pn_payload(array('price' => '0.0000')));
test_assert(wc_get_product((int) $row['dest_product_id'])->get_regular_price() === '0', '«0.0000» ⇒ «0» (قیمت صفر واقعی)');
foreach (array('' => 'خالی', '-5' => 'منفی', 'abc' => 'متن') as $bad => $label) {
    pn_reset();
    $row = pn_run(6, pn_payload(array('price' => $bad)));
    $p = wc_get_product((int) $row['dest_product_id']);
    test_assert($row['import_status'] === HCI_DB::STATUS_PARTIAL && $p->get_regular_price() === '' && strpos((string) $row['error_message'], 'قیمت') !== false, "قیمت {$label}: ثبت نمی‌شود، ناقص با پیام قیمت (نه ۰)");
}
// متغیر با محدوده‌ی قیمت
pn_reset();
$vars = array();
foreach (array('449991.0000', '319951.0000', '389990.5000', '319951.0000') as $i => $pr) {
    $vars[] = array('variation_id' => 10 + $i, 'attributes' => array(array('name' => 'رنگ', 'option' => 'رنگ ' . $i)), 'price' => $pr, 'stock_quantity' => null, 'stock_status' => 'instock', 'sku' => null);
}
$row = pn_run(7, pn_payload(array('product_type' => 'variable', 'price' => null, 'variations' => $vars)));
$stored = array();
foreach ($GLOBALS['__fake_wc_products'] as $pp) { if ($pp['type'] === 'variation') { $stored[] = $pp['data']['regular_price'] . '/' . $pp['data']['price']; } }
sort($stored);
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && $stored === array('319951/319951', '319951/319951', '389991/389991', '449991/449991'), 'تنوع‌ها: همه بدون «.0000» (محدوده‌ی ۳۱۹٬۹۵۱ تا ۴۴۹٬۹۹۱)؛ ' . json_encode($stored));
test_assert(!preg_match('/\.0{2,}|\d{6,}\.\d{5,}/', json_encode(array_column(array_column($GLOBALS['__fake_wc_products'], 'data'), 'regular_price'))), 'در هیچ محصول/تنوعی «.0000» یا نویز اعشاری ذخیره نشده');

// ============================================================================
test_section('لایه‌ی ۴ — بروزرسانی روزانه، جدول بازبینی، شبکه و مودال');
$w = pn_reset();
HCI_Pricing::save(0.0, 10.0, 'publish');
$row = pn_run(8, pn_payload(array('price' => '200000.0000')));
$dest = (int) $row['dest_product_id'];
test_assert(wc_get_product($dest)->get_regular_price() === '220000', 'آماده‌سازی: ۲۲۰۰۰۰');
// مقدار قدیمیِ غیرتمیز (از نسخه‌های قبل) با همان عدد: بروزرسانی بی‌صدا قالب را درست می‌کند و «تغییر قیمت» نمی‌شمارد
$old = wc_get_product($dest); $old->set_regular_price('220000.0000'); $old->set_price('220000.0000'); $old->save();
update_option('hci_conn_source_url', 'https://x.invalid/wp-json/hmw/v1', false); update_option('hci_conn_key', 'k', false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
$GLOBALS['__stub_auto_health'] = true;
HCI_Source_Client::configure_delays_for_tests(0, 0);
$GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 200, 'message' => 'OK'), 'body' => json_encode(array('success' => true, 'data' => array(array('source_product_id' => 8, 'sku' => 'hmp-1', 'price' => '200000.0000', 'stock_quantity' => null, 'stock_status' => 'instock', 'is_active' => true)), 'pagination' => array('total_pages' => 1)))));
$sum = HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($dest)->get_regular_price() === '220000' && $sum['price_updated'] === 0, 'بروزرسانی: «220000.0000» قدیمی به «220000» درست شد و «تغییر قیمت» شمرده نشد');
$GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 200, 'message' => 'OK'), 'body' => json_encode(array('success' => true, 'data' => array(array('source_product_id' => 8, 'sku' => 'hmp-1', 'price' => '300000.5000', 'stock_quantity' => null, 'stock_status' => 'instock', 'is_active' => true)), 'pagination' => array('total_pages' => 1)))));
$sum = HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($dest)->get_regular_price() === '330001' && $sum['price_updated'] === 1, 'تغییر واقعی قیمت مبدا (۳۰۰٬۰۰۰٫۵) ⇒ ۳۳۰۰۰۱ و یک «تغییر قیمت»');

// جدول بازبینی/شبکه: داده‌ی تعبیه‌شده برای جاوااسکریپت
$m = new ReflectionMethod('HCI_Products', 'build_product_json_entry'); $m->setAccessible(true);
$entry = $m->invoke(null, array('source_product_id' => 9, 'name' => 'x', 'price' => '449991.0000', 'image_url' => null, 'product_type' => 'variable', 'variations' => array(array('variation_id' => 1, 'attributes' => array(), 'price' => '319951.0000', 'sku' => null))));
test_assert($entry['price'] === '449991' && $entry['variations'][0]['price'] === '319951', 'داده‌ی شبکه/مودال/تنوع‌ها برای جاوااسکریپت بدون «.0000»');
HCI_Pricing::save(0.0, 0.0, 'publish');
$pd = new ReflectionMethod('HCI_Products', 'compute_price_display'); $pd->setAccessible(true);
$disp = $pd->invoke(null, array('product_type' => 'variable', 'variations' => array(array('price' => '449991.0000', 'attributes' => array(), 'variation_id' => 1), array('price' => '319951.0000', 'attributes' => array(), 'variation_id' => 2))));
test_evidence('نمایش', $disp);
test_assert($disp['display'] === '۳۱۹٬۹۵۱ – ۴۴۹٬۹۹۱' && strpos($disp['title'], '٫') === false, 'جدول بازبینی: بازه‌ی «۳۱۹٬۹۵۱ – ۴۴۹٬۹۹۱» بدون اعشار');
$src = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-products.php');
test_assert(strpos($src, 'hciFaPrice(v.price)') !== false && strpos($src, "textContent = (v.price !== null && v.price !== undefined && v.price !== '') ? v.price") === false, 'جاوااسکریپت جدول تنوع‌ها قیمت را قالب‌بندی می‌کند، نه رشته‌ی خام');
$node = trim((string) shell_exec('command -v node'));
if ($node !== '' && preg_match('/function hciFaPrice\(raw\) \{.*?\n            \}/s', $src, $fm)) {
    $out = trim((string) shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($fm[0] . "; console.log([hciFaPrice('449991.0000'), hciFaPrice('100000.50'), hciFaPrice('abc')].join('|'))")));
    test_assert($out === '۴۴۹٬۹۹۱ تومان|۱۰۰٬۰۰۱ تومان|-', 'جاوااسکریپت واقعی صفحه: «449991.0000» ← «۴۴۹٬۹۹۱ تومان» ؛ خروجی: ' . $out);
}

// ============================================================================
test_section('نمایش در فروشگاه: تنظیم «رقم اعشار» ووکامرس و صفرهای انتهایی');
function wc_get_price_decimals() { return (int) ($GLOBALS['__fake_price_decimals'] ?? 0); }
function get_woocommerce_currency() { return (string) ($GLOBALS['__fake_currency'] ?? 'IRT'); }
$GLOBALS['__fake_price_decimals'] = 4; $GLOBALS['__fake_currency'] = 'IRT';
test_assert(HCI_Pricing::trim_zeros(false) === true, 'فروشگاه تومانی با ۴ رقم اعشار: صفرهای انتهایی نمایش داده نمی‌شود');
$GLOBALS['__fake_price_decimals'] = 0;
test_assert(HCI_Pricing::trim_zeros(false) === false, 'رقم اعشار صفر: چیزی تغییر نمی‌کند');
$GLOBALS['__fake_price_decimals'] = 2; $GLOBALS['__fake_currency'] = 'USD';
test_assert(HCI_Pricing::trim_zeros(false) === false, 'ارز غیرتومانی: دست‌نخورده');
$GLOBALS['__fake_currency'] = 'IRT';
test_assert(HCI_Pricing::trim_zeros(true) === true, 'اگر سایت خودش حذف صفر را روشن کرده باشد همان می‌ماند');
pn_reset();
$GLOBALS['__fake_price_decimals'] = 4;
$row = pn_run(11, pn_payload());
test_assert(wc_get_product((int) $row['dest_product_id'])->get_regular_price() === '449991', 'حتی با تنظیم ۴ رقم اعشار در ووکامرس، مقدار ذخیره‌شده «449991» است (تنظیم فقط نمایش را عوض می‌کند؛ تنظیم سایت دست نخورد)');
$GLOBALS['__fake_price_decimals'] = 0;

// ============================================================================
test_section('اصلاح یک‌باره‌ی قیمت‌های قبلی');
$w = pn_reset();
$mk = static function (Fake_WPDB $w, int $src): array {
    $parent = new WC_Product_Variable(); $parent->set_status('publish'); $parent->set_stock_status('instock'); $parent->set_name('والد');
    $pid = $parent->save();
    $ids = array();
    foreach (array(array('449991.0000', 'sale-keep', 5.0, 'instock'), array('319951.0000', '', null, 'outofstock'), array('100000', '', null, 'instock')) as $i => [$price, $sale, $qty, $st]) {
        $v = new WC_Product_Variation(); $v->set_parent_id($pid); $v->set_regular_price($price); $v->set_price($price); $v->set_stock_status($st);
        if ($qty !== null) { $v->set_manage_stock(true); $v->set_stock_quantity($qty); }
        $vid = $v->save(); $ids[] = $vid;
        $w->insert('wp_hci_product_map', array('source_product_id' => $src, 'source_variation_id' => $i + 1, 'variation_key' => $i + 1, 'dest_variation_id' => $vid, 'import_status' => 'imported', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
    }
    $w->insert('wp_hci_product_map', array('source_product_id' => $src, 'dest_product_id' => $pid, 'import_status' => 'imported', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
    return array($pid, $ids);
};
[$pid, $vids] = $mk($w, 50);
$simple = new WC_Product_Simple(); $simple->set_regular_price('90000.0000'); $simple->set_price('90000.0000'); $simple->set_name('ساده'); $sid = $simple->save();
$w->insert('wp_hci_product_map', array('source_product_id' => 51, 'dest_product_id' => $sid, 'import_status' => 'imported', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
$stranger = new WC_Product_Simple(); $stranger->set_regular_price('55.0000'); $stranger->set_name('دستی'); $strangerId = $stranger->save();
$snapshot = array_map(static fn ($id) => $GLOBALS['__fake_wc_products'][$id]['data'], array_merge(array($pid), $vids));
$r = HCI_Import::normalize_stored_prices(100);
test_assert($r['fixed'] === 3 && $r['remaining'] === 0, 'سه مورد غیرتمیز اصلاح شد (دو تنوع و یک محصول ساده)؛ ' . json_encode($r));
test_assert(wc_get_product($vids[0])->get_regular_price() === '449991' && wc_get_product($vids[0])->get_price() === '449991' && wc_get_product($vids[1])->get_regular_price() === '319951' && wc_get_product($sid)->get_regular_price() === '90000', 'قیمت‌ها تمیز شد');
$after = array_map(static fn ($id) => $GLOBALS['__fake_wc_products'][$id]['data'], array_merge(array($pid), $vids));
$diff = array();
foreach ($snapshot as $i => $b) { foreach ($b as $k => $v) { if ($after[$i][$k] !== $v) { $diff[$i . ':' . $k] = true; } } }
test_assert(array_keys($diff) === array('1:regular_price', '1:price', '2:regular_price', '2:price'), 'فقط regular_price و price دو تنوعِ غیرتمیز عوض شد؛ موجودی، وضعیت، نام، تنوع تمیز و والد دست‌نخورد: ' . implode(',', array_keys($diff)));
test_assert($GLOBALS['__fake_wc_products'][$strangerId]['data']['regular_price'] === '55.0000', 'محصول دستی فروشگاه (بدون ردیف) لمس نشد');
test_assert(in_array($pid, $GLOBALS['__fake_wc_synced_parents'], true), 'قیمت والد متغیر دوباره از تنوع‌ها همگام شد');
test_assert(HCI_Import::normalize_stored_prices(100)['fixed'] === 0, 'اجرای دوباره چیزی عوض نمی‌کند');
$w = pn_reset();
[$pid2, ] = $mk($w, 60);
HCI_Import::maybe_normalize_stored_prices();
test_assert(get_option('hci_price_normalize_done') === '1', 'مسیر admin_init: پرچم یک‌بار ثبت شد');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
