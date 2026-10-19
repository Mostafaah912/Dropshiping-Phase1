<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۹ / کار ۲: پیشوند SKU مخصوص هر دامنه (مبدا + مشتری) (PHP " . PHP_VERSION . ")\n";

function sp_reset(): Fake_WPDB {
    $w = hmw_test_create_products_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array('hmw_db_version' => HMW_VERSION);
    $GLOBALS['__test_is_ssl'] = true;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    HMW_Sites::$current = null;
    return $w;
}
function sp_req(string $key, array $params = array()): WP_REST_Request {
    return new WP_REST_Request($params, array('Authorization' => 'Bearer ' . $key));
}
function sp_site(string $domain, ?string $prefix = null): array {
    $add = HMW_Sites::add($domain, '', $prefix);
    $key = HMW_Sites::issue_key((int) $add['id']);
    return array('id' => (int) $add['id'], 'key' => $key);
}
function sp_product(Fake_WPDB $w, int $id, string $sku): void {
    $w->insert('wp_hmw_products', array('source_product_id' => $id, 'product_type' => 'simple', 'source_status' => 'publish', 'sku' => $sku, 'name' => 'محصول ' . $id,
        'price' => '1000', 'stock_status' => 'instock', 'is_active' => 1, 'last_synced_at' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
}
function sp_server_prefix(string $key, int $product_id): string {
    $auth = HMW_REST_API::authorize(sp_req($key));
    $res = HMW_REST_API::product(sp_req($key, array('id' => $product_id)));
    return $auth === true ? (string) ($res->get_data()['server']['sku_prefix'] ?? '') : 'AUTH_FAIL';
}

// ----------------------------------------------------------------------------
test_section('نرمال‌سازی و اعتبارسنجی پیشوند');
$cases = array(
    'vsp-' => 'vsp-', 'vsp' => 'vsp-', 'abc' => 'abc-', ' ab c ' => 'abc-', 'AbC' => 'AbC-', 'abc--' => 'abc-', '۱۲ab' => '12ab-', '٣x' => '3x-',
    "ab\u{200C}c" => 'abc-', 'a-b' => 'a-b-', 'A1' => 'A1-', '0123456789' => '0123456789-',
);
foreach ($cases as $in => $out) {
    $n = HMW_Sites::normalize_sku_prefix((string) $in);
    test_assert($n['ok'] && $n['value'] === $out, 'نرمال‌سازی «' . $in . '» ← «' . $out . '»' . ($n['ok'] ? '' : ' — ' . $n['message']));
}
foreach (array('' => 'خالی', '   ' => 'فقط فاصله', '-' => 'فقط خط تیره', 'پیشوند' => 'حرف فارسی', 'ab$c' => 'علامت', 'a_b' => 'زیرخط', 'ab.c' => 'نقطه', '01234567890' => 'خیلی بلند (۱۱)', 'abcdefghijklmnop' => 'خیلی بلندتر') as $in => $why) {
    $n = HMW_Sites::normalize_sku_prefix((string) $in);
    test_assert(!$n['ok'] && $n['message'] !== '' && preg_match('/[\x{0600}-\x{06FF}]/u', $n['message']) === 1, 'نامعتبر (' . $why . ') با پیام فارسی رد می‌شود');
}
$msgs = array_map(static fn (string $in): string => HMW_Sites::normalize_sku_prefix($in)['message'], array('', 'پیشوند', '01234567890'));
test_assert(count(array_unique($msgs)) === 3, 'پیام خالی، غیرمجاز و بلند از هم جدا و ساده است');

// ----------------------------------------------------------------------------
test_section('افزودن دامنه با پیشوند');
$w = sp_reset();
$a = HMW_Sites::add('one.ir', '', 'abc');
test_assert($a['success'] && $a['prefix'] === 'abc-' && HMW_Sites::find($a['id'])['sku_prefix'] === 'abc-', 'پیشوند «abc» نرمال و به‌صورت abc- ذخیره شد (و در پاسخ برای نمایش برگشت)');
$d = HMW_Sites::add('two.ir');
test_assert($d['success'] && $d['prefix'] === 'vsp-' && HMW_Sites::find($d['id'])['sku_prefix'] === 'vsp-', 'بدون فیلد پیشوند (فراخوانی قدیمی): پیش‌فرض vsp-');
$bad = HMW_Sites::add('three.ir', '', '');
test_assert($bad['success'] === false && ($bad['field'] ?? '') === 'sku_prefix' && HMW_Sites::find_by_domain('three.ir') === null, 'پیشوند خالی: خطا و دامنه ثبت نمی‌شود');
$bad2 = HMW_Sites::add('four.ir', '', 'پیشوند');
test_assert($bad2['success'] === false && HMW_Sites::find_by_domain('four.ir') === null, 'پیشوند فارسی: رد می‌شود');
$shared = HMW_Sites::add('five.ir', '', 'abc');
test_assert($shared['success'] === true && $shared['shared_with'] === array('one.ir'), 'پیشوند تکراری: فقط هشدار (دامنه‌ی دیگر معرفی شد) و ذخیره می‌شود');
test_assert(HMW_Sites::add('six.ir', '', 'unique')['shared_with'] === array(), 'پیشوند یکتا: بدون هشدار');

// ----------------------------------------------------------------------------
test_section('هر دامنه پیشوند خودش را از احراز می‌گیرد (نه از ادعای کلاینت)');
$w = sp_reset();
sp_product($w, 50, 'hmp-50');
$s1 = sp_site('one.ir', 'abc');
$s2 = sp_site('two.ir', 'xyz');
$s3 = sp_site('three.ir');
test_assert(sp_server_prefix($s1['key'], 50) === 'abc-', 'دامنه‌ی ۱ → abc-');
test_assert(sp_server_prefix($s2['key'], 50) === 'xyz-', 'دامنه‌ی ۲ → xyz- (برای همان محصول)');
test_assert(sp_server_prefix($s3['key'], 50) === 'vsp-', 'دامنه‌ی بدون پیشوند انتخابی → vsp-');
$res = HMW_REST_API::product(sp_req($s1['key'], array('id' => 50, 'sku_prefix' => 'evil-')));
HMW_REST_API::authorize(sp_req($s1['key']));
$res = HMW_REST_API::product(sp_req($s1['key'], array('id' => 50, 'sku_prefix' => 'evil-')));
test_assert($res->get_data()['server']['sku_prefix'] === 'abc-', 'پارامتر sku_prefix ارسالی کلاینت نادیده گرفته می‌شود');
test_assert($res->get_data()['data']['sku'] === 'hmp-50', 'فیلد sku محصول در قرارداد API دست‌نخورده (hmp-…) می‌ماند');
$legacy_key = 'legacy-key';
update_option('hmw_api_key_hash', hash('sha256', $legacy_key), false);
update_option('hmw_legacy_key_enabled', '1', false);
test_assert(sp_server_prefix($legacy_key, 50) === 'vsp-', 'کلید مشترک قدیمی/دامنه‌ی ناشناس → vsp-');
test_assert(HMW_Sites::sku_prefix_for(array('sku_prefix' => '')) === 'vsp-' && HMW_Sites::sku_prefix_for(array('sku_prefix' => 'bad prefix')) === 'vsp-' && HMW_Sites::sku_prefix_for(null) === 'vsp-', 'پیشوند ذخیره‌نشده یا خراب ⇒ vsp-');
foreach (array('products', 'products_delta', 'products_batch') as $fn) {
    HMW_REST_API::authorize(sp_req($s2['key']));
    $r = $fn === 'products' ? HMW_REST_API::products(sp_req($s2['key'], array('page' => 1, 'per_page' => 10))) : ($fn === 'products_delta' ? HMW_REST_API::products_delta(sp_req($s2['key'], array('updated_after' => '2020-01-01T00:00:00Z', 'page' => 1, 'per_page' => 10)))
        : ($fn === 'products_batch' ? HMW_REST_API::products_batch(sp_req($s2['key'], array('ids' => '50'))) : null));
    test_assert(($r->get_data()['server']['sku_prefix'] ?? '') === 'xyz-', "مسیر {$fn}: پیشوند همان دامنه در پاسخ می‌آید");
}

$rest_src = (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-rest-api.php');
test_assert(substr_count($rest_src, "'sku_prefix' => HMW_Sites::current_sku_prefix()") === substr_count($rest_src, "'plugin_version' => HMW_VERSION"), 'همه‌ی بلوک‌های server (از جمله health) پیشوند دامنه را دارند');

// ----------------------------------------------------------------------------
test_section('ویرایش پیشوند: فقط برای ورودهای بعدی');
$w = sp_reset();
sp_product($w, 60, 'hmp-60');
$s = sp_site('edit.ir', 'abc');
$before = $w->get_row('SELECT * FROM wp_hmw_products WHERE source_product_id = 60', ARRAY_A);
$e = HMW_Sites::set_sku_prefix($s['id'], 'new');
test_assert($e['success'] && $e['prefix'] === 'new-' && HMW_Sites::find($s['id'])['sku_prefix'] === 'new-', 'ویرایش و نرمال‌سازی');
test_assert($w->get_row('SELECT * FROM wp_hmw_products WHERE source_product_id = 60', ARRAY_A) === $before, 'هیچ داده‌ی محصول در مبدا تغییر نکرد (SKU مبدا همان hmp-60)');
test_assert(sp_server_prefix($s['key'], 60) === 'new-', 'پاسخ‌های بعدی پیشوند تازه را می‌دهند');
$bad = HMW_Sites::set_sku_prefix($s['id'], 'bad prefix!');
test_assert($bad['success'] === false && HMW_Sites::find($s['id'])['sku_prefix'] === 'new-', 'ویرایش نامعتبر، مقدار قبلی را نگه می‌دارد');
test_assert(HMW_Sites::set_sku_prefix(99999, 'abc')['success'] === false, 'سایت ناموجود');
$s2 = sp_site('other.ir', 'zzz');
test_assert(HMW_Sites::set_sku_prefix($s2['id'], 'new')['shared_with'] === array('edit.ir'), 'هشدار پیشوند تکراری هنگام ویرایش');

// ----------------------------------------------------------------------------
test_section('مهاجرت: دامنه‌های موجود vsp- می‌گیرند');
$db_src = (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-db.php');
test_assert(strpos($db_src, "sku_prefix VARCHAR(16) NOT NULL DEFAULT 'vsp-'") !== false, 'ستون جدید با پیش‌فرض vsp- ساخته می‌شود (dbDelta ردیف‌های قبلی را با همین مقدار پر می‌کند)');
preg_match("/define\('HMW_VERSION', '([^']+)'/", (string) file_get_contents(HMW_REPO_ROOT . '/heymode-wholesale.php'), $mv);
test_assert(isset($mv[1]) && version_compare('1.11.0', $mv[1], '<'), 'نسخه‌ی افزونه‌ی ادمین بالا رفته (' . ($mv[1] ?? '?') . ') تا ensure_schema مهاجرت را اجرا کند');
$w = sp_reset();
$w->query("INSERT INTO wp_hmw_client_sites (domain, status, created_at) VALUES ('old.ir','pending','2026-01-01 00:00:00')");
test_assert(HMW_Sites::find_by_domain('old.ir')['sku_prefix'] === 'vsp-', 'ردیف قدیمی بدون پیشوند: vsp-');

// ----------------------------------------------------------------------------
test_section('مشتری: پیشوند در ساخت SKU');
hci_test_reset_wc_fakes();
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
$GLOBALS['__test_options'] = array();
test_assert(HCI_Import::transform_sku('hmp-12345') === 'vsp-12345' && HCI_Import::dest_sku_prefix() === 'vsp-', 'بدون پیشوند ذخیره‌شده: دقیقاً مثل قبل (vsp-)');
update_option(HCI_Import::SKU_PREFIX_OPTION, 'abc-');
test_assert(HCI_Import::transform_sku('hmp-12345') === 'abc-12345', 'با پیشوند abc-: abc-12345');
test_assert(HCI_Import::transform_sku('HMP-9') === 'abc-9' && HCI_Import::transform_sku('XYZ-1') === 'XYZ-1' && HCI_Import::transform_sku(null) === null, 'حروف بزرگ، SKU بدون hmp و null');
update_option(HCI_Import::SKU_PREFIX_OPTION, 'bad prefix');
test_assert(HCI_Import::transform_sku('hmp-5') === 'vsp-5', 'مقدار ذخیره‌شده‌ی خراب نادیده گرفته می‌شود');

// پاسخ مبدا → ذخیره‌ی پیشوند (مبدا جدید) و بی‌تأثیر بودن مبدا قدیمی
$GLOBALS['__test_options'] = array();
update_option('hci_conn_source_url', 'https://x.invalid/?rest_route=/hmw/v1', false);
update_option('hci_conn_key', 'K', false);
$ok = static fn (array $server) => array('response' => array('code' => 200, 'message' => 'OK'), 'body' => json_encode(array('success' => true, 'data' => array('id' => 1, 'sku' => 'hmp-1', 'name' => 'x'), 'server' => $server)));
$GLOBALS['__stub_http_response'] = $ok(array('sku_prefix' => 'xyz-'));
HCI_Source_Client::get_product(1);
test_assert(get_option(HCI_Import::SKU_PREFIX_OPTION) === 'xyz-', 'پیشوند فرستاده‌شده‌ی مبدا ذخیره شد');
$GLOBALS['__stub_http_response'] = $ok(array('plugin_version' => '1.0.0'));
HCI_Source_Client::get_product(1);
test_assert(get_option(HCI_Import::SKU_PREFIX_OPTION) === 'xyz-', 'مبدا قدیمی (بدون فیلد) پیشوند ذخیره‌شده را عوض نمی‌کند');
foreach (array('bad prefix', 'abc', '--', 'پیشوند-', 'a_b-') as $invalid) {
    $GLOBALS['__stub_http_response'] = $ok(array('sku_prefix' => $invalid));
    HCI_Source_Client::get_product(1);
}
test_assert(get_option(HCI_Import::SKU_PREFIX_OPTION) === 'xyz-', 'مقدارهای نامعتبر از مبدا ذخیره نمی‌شوند');

// دو دامنه، دو پیشوند، یک محصول مبدا → دو SKU متفاوت (ورود کامل)
function sp_import_with_prefix(string $prefix): string {
    hci_test_reset_wc_fakes();
    $GLOBALS['wpdb'] = hci_test_create_product_map_db();
    update_option(HCI_Import::SKU_PREFIX_OPTION, $prefix);
    HCI_Pricing::save(0.0, 0.0, 'publish');
    $payload = array('name' => 'محصول', 'short_description' => '', 'featured_image' => '', 'images' => array(), 'category_path' => array(), 'product_type' => 'simple', 'sku' => 'hmp-500', 'price' => '1000', 'stock_quantity' => 3, 'variations' => array());
    HCI_DB::queue_import(500, 'hmp-500', (string) wp_json_encode($payload));
    HCI_Import::process_import_action(500);
    return (string) HCI_DB::get_map_row(500)['dest_sku'];
}
$skuA = sp_import_with_prefix('abc-');
$skuB = sp_import_with_prefix('xyz-');
test_assert($skuA === 'abc-500' && $skuB === 'xyz-500' && $skuA !== $skuB, 'همان محصول مبدا: دامنه‌ی ۱ abc-500 و دامنه‌ی ۲ xyz-500');
test_assert(wc_get_product((int) HCI_DB::get_map_row(500)['dest_product_id'])->get_sku() === 'xyz-500', 'SKU روی خودِ محصول ووکامرس هم همان است');

// محصول متغیر و تنوع‌ها (با رعایت SKU تکراری تنوع‌ها)
hci_test_reset_wc_fakes();
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
$GLOBALS['__test_options'] = array();
$GLOBALS['__stub_http_response'] = null;
update_option(HCI_Import::SKU_PREFIX_OPTION, 'abc-');
HCI_Pricing::save(0.0, 0.0, 'publish');
$vp = array('name' => 'متغیر', 'short_description' => '', 'featured_image' => null, 'images' => array(), 'category_path' => array(), 'product_type' => 'variable', 'sku' => 'hmp-700', 'price' => null, 'stock_quantity' => null,
    'variations' => array(
        array('variation_id' => 701, 'attributes' => array(array('name' => 'رنگ', 'option' => 'a')), 'price' => '1000', 'stock_quantity' => 1, 'sku' => 'hmp-700-1'),
        array('variation_id' => 702, 'attributes' => array(array('name' => 'رنگ', 'option' => 'b')), 'price' => '1000', 'stock_quantity' => 1, 'sku' => 'hmp-700-2'),
        array('variation_id' => 703, 'attributes' => array(array('name' => 'رنگ', 'option' => 'c')), 'price' => '1000', 'stock_quantity' => 1, 'sku' => null),
    ));
HCI_DB::queue_import(700, 'hmp-700', (string) wp_json_encode($vp));
HCI_Import::process_import_action(700);
$parent = wc_get_product((int) HCI_DB::get_map_row(700)['dest_product_id']);
$skus = array();
foreach (array(701, 702, 703) as $vid) {
    $vm = HCI_DB::get_map_row(700, $vid);
    $skus[] = $vm && !empty($vm['dest_variation_id']) ? (string) wc_get_product((int) $vm['dest_variation_id'])->get_sku() : 'MISSING';
}
sort($skus);
test_assert($parent && $parent->get_sku() === 'abc-700', 'والد محصول متغیر: abc-700');
test_assert(in_array('abc-700-1', $skus, true) && in_array('abc-700-2', $skus, true), 'تنوع‌ها با پیشوند همان دامنه: abc-700-1 و abc-700-2');
test_assert(count($skus) === 3 && count(array_filter($skus, static fn (string $x): bool => $x === '')) === 1, 'تنوع بدون SKU مبدا بدون SKU می‌ماند (رفتار قبلی حفظ شد)');

// ویرایش پیشوند: محصول واردشده‌ی قبلی عوض نمی‌شود و فقط ورود بعدی پیشوند تازه می‌گیرد
hci_test_reset_wc_fakes();
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
update_option(HCI_Import::SKU_PREFIX_OPTION, 'old-');
$payload = array('name' => 'اول', 'short_description' => '', 'featured_image' => '', 'images' => array(), 'category_path' => array(), 'product_type' => 'simple', 'sku' => 'hmp-801', 'price' => '1000', 'stock_quantity' => 3, 'variations' => array());
HCI_DB::queue_import(801, 'hmp-801', (string) wp_json_encode($payload));
HCI_Import::process_import_action(801);
update_option(HCI_Import::SKU_PREFIX_OPTION, 'new-');
$payload['sku'] = 'hmp-802'; $payload['name'] = 'دوم';
HCI_DB::queue_import(802, 'hmp-802', (string) wp_json_encode($payload));
HCI_Import::process_import_action(802);
test_assert(HCI_DB::get_map_row(801)['dest_sku'] === 'old-801' && HCI_DB::get_map_row(802)['dest_sku'] === 'new-802', 'ورود قبلی با old-801 می‌ماند و ورود بعدی new-802 می‌گیرد');
test_assert(wc_get_product((int) HCI_DB::get_map_row(801)['dest_product_id'])->get_sku() === 'old-801', 'SKU محصول قبلی در ووکامرس تغییر نکرد');

// تطبیق: افزونه‌ی مشتری محصولات را با شناسه‌ی مبدا تطبیق می‌دهد، نه SKU
$src = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-sync.php');
test_assert(strpos($src, 'transform_sku') === false && strpos($src, 'dest_sku') === false, 'بروزرسانی و تطبیق با SKU کار نمی‌کند (هیچ مرجعی به SKU مقصد)؛ پس تغییر پیشوند خطری برای تطبیق ندارد');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
