<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode Wholesale — مرحله ۹ / کار ۳: دریافت و ذخیره‌ی گزارش فروش سایت‌های مشتری (PHP " . PHP_VERSION . ")\n";

function ro_reset(): Fake_WPDB {
    $w = hmw_test_create_products_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array('hmw_db_version' => HMW_VERSION);
    $GLOBALS['__test_is_ssl'] = true;
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    HMW_Sites::$current = null;
    foreach (array(10, 11, 12) as $pid) {
        $w->insert('wp_hmw_products', array('source_product_id' => $pid, 'product_type' => 'simple', 'source_status' => 'publish', 'sku' => 'hmp-' . $pid, 'name' => 'محصول ' . $pid, 'price' => '1000',
            'stock_status' => 'instock', 'is_active' => 1, 'last_synced_at' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
    }
    return $w;
}
function ro_site(string $domain, string $prefix = 'vsp-'): array {
    $add = HMW_Sites::add($domain, '', $prefix);
    return array('id' => (int) $add['id'], 'key' => HMW_Sites::issue_key((int) $add['id']));
}
/** ارسال گزارش با احراز واقعی کلید (مثل مسیر REST). */
function ro_post(string $key, array $body, ?string $raw = null): WP_REST_Response|WP_Error {
    $req = new WP_REST_Request(array(), array('Authorization' => 'Bearer ' . $key));
    $req->set_body($raw ?? (string) json_encode($body));
    $auth = HMW_REST_API::authorize($req);
    if ($auth !== true) {
        return $auth;
    }
    return HMW_Reports::rest_report($req);
}
function ro_body(array $rows, array $days, string $from = '2026-10-01', string $to = '2026-10-14', array $summary = array('imported' => 5, 'current' => 4, 'removed' => 1)): array {
    return array('version' => 1, 'client_version' => '0.13.0', 'range' => array('from' => $from, 'to' => $to), 'rows' => $rows, 'days' => $days, 'summary' => $summary);
}
function ro_row(string $d, $p, $u, $o, $r, int $v = 0): array {
    return array('d' => $d, 'p' => $p, 'v' => $v, 'u' => $u, 'o' => $o, 'r' => $r);
}
function ro_count(Fake_WPDB $w, string $table, int $site): int {
    return (int) $w->get_var("SELECT COUNT(*) FROM {$table} WHERE site_id = {$site}");
}

// ----------------------------------------------------------------------------
test_section('مسیر گزارش: ثبت و احراز');
$w = ro_reset();
$a = ro_site('one.ir');
test_assert(strpos((string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-rest-api.php'), "'/report'") !== false, 'مسیر /report در مبدا ثبت شده');
$route_src = (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-rest-api.php');
test_assert(preg_match("#'/report', array\(\s*array\(\s*'methods' => WP_REST_Server::CREATABLE,\s*'callback' => array\('HMW_Reports', 'rest_report'\),\s*'permission_callback' => array\(__CLASS__, 'authorize'\)#", $route_src) === 1, 'مسیر فقط POST است و permission_callback آن احراز کلید است (نه __return_true)');
$body = ro_body(array(ro_row('2026-10-02', 10, 3, 2, 300000), ro_row('2026-10-02', 11, 1, 1, 90000)), array(array('d' => '2026-10-02', 'u' => 4, 'o' => 2, 'r' => 390000)));
$r = ro_post($a['key'], $body);
test_assert($r instanceof WP_REST_Response && $r->get_status() === 200 && $r->get_data()['data'] === array('accepted' => 2, 'ignored' => 0), 'ارسال با کلید درست پذیرفته شد');
test_assert(ro_count($w, 'wp_hmw_report_daily', $a['id']) === 2 && ro_count($w, 'wp_hmw_report_days', $a['id']) === 1 && ro_count($w, 'wp_hmw_report_summary', $a['id']) === 1, 'سه جدول پر شد');

$e = ro_post('hmw_wrong', $body);
test_assert($e instanceof WP_Error && $e->get_error_code() === 'hmw_api_invalid_key', 'کلید غلط: رد (۴۰۱)');
$e = ro_post('', $body);
test_assert($e instanceof WP_Error && $e->get_error_code() === 'hmw_api_missing_key', 'بدون کلید: رد');
HMW_Sites::set_status($a['id'], 'disabled');
$e = ro_post($a['key'], $body);
test_assert($e instanceof WP_Error && $e->get_error_code() === 'hmw_site_disabled', 'سایت غیرفعال/قطع‌شده: پذیرفته نمی‌شود');
HMW_Sites::set_status($a['id'], 'active');
$reissued = ro_site('two.ir');
HMW_Sites::reissue($reissued['id']);
$e = ro_post($reissued['key'], $body);
test_assert($e instanceof WP_Error && $e->get_error_code() === 'hmw_api_invalid_key', 'کلید باطل‌شده (صدور دوباره): رد');
$GLOBALS['__test_is_ssl'] = false;
$e = ro_post($a['key'], $body);
test_assert($e instanceof WP_Error && $e->get_error_code() === 'hmw_https_required', 'بدون HTTPS: رد');
$GLOBALS['__test_is_ssl'] = true;
update_option('hmw_api_key_hash', hash('sha256', 'legacy-key'), false);
update_option('hmw_legacy_key_enabled', '1', false);
$r = ro_post('legacy-key', $body);
test_assert($r instanceof WP_REST_Response && $r->get_status() === 403 && $r->get_data()['error']['code'] === 'hmw_report_site_required', 'کلید مشترک قدیمی (دامنه‌ی ناشناس): گزارش پذیرفته نمی‌شود');

// ----------------------------------------------------------------------------
test_section('دامنه از احراز می‌آید، نه از بدنه');
$w = ro_reset();
$a = ro_site('one.ir');
$b = ro_site('two.ir');
$sneaky = ro_body(array(ro_row('2026-10-02', 10, 1, 1, 1000)), array(array('d' => '2026-10-02', 'u' => 1, 'o' => 1, 'r' => 1000)));
$sneaky['site_id'] = $b['id'];
$sneaky['domain'] = 'two.ir';
ro_post($a['key'], $sneaky);
test_assert(ro_count($w, 'wp_hmw_report_daily', $a['id']) === 1 && ro_count($w, 'wp_hmw_report_daily', $b['id']) === 0, 'ادعای site_id/domain در بدنه نادیده گرفته شد؛ فقط برای سایت احراز‌شده ذخیره شد');

// ----------------------------------------------------------------------------
test_section('ارسال تکراری، جایگزینی بازه و استرداد');
$w = ro_reset();
$a = ro_site('one.ir');
$body = ro_body(array(ro_row('2026-10-02', 10, 3, 2, 300000), ro_row('2026-10-03', 10, 2, 1, 200000)), array(array('d' => '2026-10-02', 'u' => 3, 'o' => 2, 'r' => 300000), array('d' => '2026-10-03', 'u' => 2, 'o' => 1, 'r' => 200000)));
ro_post($a['key'], $body);
ro_post($a['key'], $body);
ro_post($a['key'], $body);
$o = HMW_Reports::overview(null, null);
test_assert($o['rows'][0]['units'] === 5 && $o['rows'][0]['orders'] === 3 && $o['rows'][0]['revenue'] === 500000, 'سه بار ارسال یک گزارش: اعداد دو یا سه برابر نشد (۵ واحد، ۳ سفارش، ۵۰۰٬۰۰۰)');
// استرداد: روز دوم کاملاً مسترد شد و روز اول یک واحد کم شد
$after = ro_body(array(ro_row('2026-10-02', 10, 2, 2, 200000)), array(array('d' => '2026-10-02', 'u' => 2, 'o' => 2, 'r' => 200000)));
ro_post($a['key'], $after);
$o = HMW_Reports::overview(null, null);
test_assert($o['rows'][0]['units'] === 2 && $o['rows'][0]['orders'] === 2 && $o['rows'][0]['revenue'] === 200000, 'گزارش بعدی (بعد از استرداد): ردیف روز صفرشده پاک شد و عدد کم شد');
// بازه‌های جدا یکدیگر را پاک نمی‌کنند
ro_post($a['key'], ro_body(array(ro_row('2026-09-20', 11, 4, 1, 400000)), array(array('d' => '2026-09-20', 'u' => 4, 'o' => 1, 'r' => 400000)), '2026-09-15', '2026-09-30'));
$o = HMW_Reports::overview(null, null);
test_assert($o['rows'][0]['units'] === 6 && $o['rows'][0]['revenue'] === 600000, 'بازه‌ی دیگر (سپتامبر) افزوده شد و اکتبر دست نخورد');
// دو ردیف هم‌کلید در یک ارسال جمع می‌شوند
ro_post($a['key'], ro_body(array(ro_row('2026-10-05', 12, 1, 1, 1000), ro_row('2026-10-05', 12, 2, 1, 2000)), array(array('d' => '2026-10-05', 'u' => 3, 'o' => 2, 'r' => 3000))));
test_assert((int) $w->get_var("SELECT units FROM wp_hmw_report_daily WHERE site_id = {$a['id']} AND source_product_id = 12") === 3, 'ردیف‌های تکراری هم‌کلید در یک ارسال جمع می‌شوند');
$summary = $w->get_row("SELECT * FROM wp_hmw_report_summary WHERE site_id = {$a['id']}", ARRAY_A);
test_assert((int) $summary['imported_total'] === 5 && (int) $summary['current_count'] === 4 && (int) $summary['removed_count'] === 1 && $summary['client_version'] === '0.13.0' && $summary['first_report_at'] !== null && $summary['last_report_at'] !== null, 'خلاصه‌ی ورود و نسخه و زمان‌ها ذخیره شد');

// ----------------------------------------------------------------------------
test_section('محصول ناموجود در مبدا نادیده گرفته می‌شود');
$w = ro_reset();
$a = ro_site('one.ir');
$r = ro_post($a['key'], ro_body(array(ro_row('2026-10-02', 10, 1, 1, 1000), ro_row('2026-10-02', 99999, 5, 5, 5000)), array(array('d' => '2026-10-02', 'u' => 6, 'o' => 6, 'r' => 6000))));
test_assert($r->get_data()['data'] === array('accepted' => 1, 'ignored' => 1) && ro_count($w, 'wp_hmw_report_daily', $a['id']) === 1, 'ردیف محصول ناشناس ذخیره نشد و در پاسخ ignored=1 آمد');

// ----------------------------------------------------------------------------
test_section('ورودی بد رد می‌شود (و چیزی ذخیره نمی‌شود)');
$w = ro_reset();
$a = ro_site('one.ir');
$good_row = ro_row('2026-10-02', 10, 1, 1, 1000);
$good_day = array('d' => '2026-10-02', 'u' => 1, 'o' => 1, 'r' => 1000);
$bad = array(
    'عدد منفی' => ro_body(array(ro_row('2026-10-02', 10, -1, 1, 1000)), array($good_day)),
    'متن به‌جای عدد' => ro_body(array(ro_row('2026-10-02', 10, 'abc', 1, 1000)), array($good_day)),
    'اعشار غیرصحیح' => ro_body(array(ro_row('2026-10-02', 10, 1.5, 1, 1000)), array($good_day)),
    'مبلغ منفی' => ro_body(array(ro_row('2026-10-02', 10, 1, 1, -5)), array($good_day)),
    'شناسه صفر' => ro_body(array(ro_row('2026-10-02', 0, 1, 1, 1000)), array($good_day)),
    'تاریخ خراب' => ro_body(array(ro_row('2026-13-45', 10, 1, 1, 1000)), array($good_day)),
    'تاریخ بیرون از بازه' => ro_body(array(ro_row('2026-11-20', 10, 1, 1, 1000)), array($good_day)),
    'بازه‌ی وارونه' => ro_body(array($good_row), array($good_day), '2026-10-14', '2026-10-01'),
    'بازه‌ی خیلی بلند' => ro_body(array($good_row), array($good_day), '2026-01-01', '2026-10-14'),
    'بازه در آینده‌ی دور' => ro_body(array(ro_row('2030-01-02', 10, 1, 1, 1)), array(array('d' => '2030-01-02', 'u' => 1, 'o' => 1, 'r' => 1)), '2030-01-01', '2030-01-05'),
    'بدون خلاصه' => array('version' => 1, 'range' => array('from' => '2026-10-01', 'to' => '2026-10-14'), 'rows' => array($good_row), 'days' => array($good_day)),
    'نسخه‌ی ناشناخته' => array_merge(ro_body(array($good_row), array($good_day)), array('version' => 7)),
    'ردیف غیر آرایه' => ro_body(array('x'), array($good_day)),
    'تعداد بسیار زیاد' => ro_body(array_fill(0, HMW_Reports::MAX_ROWS + 1, $good_row), array($good_day)),
    'مبلغ نجومی' => ro_body(array(ro_row('2026-10-02', 10, 1, 1, 99999999999999)), array($good_day)),
);
foreach ($bad as $why => $payload) {
    $r = ro_post($a['key'], $payload);
    test_assert($r instanceof WP_REST_Response && $r->get_status() === 400 && ro_count($w, 'wp_hmw_report_daily', $a['id']) === 0 && ro_count($w, 'wp_hmw_report_days', $a['id']) === 0, 'رد می‌شود با ۴۰۰ و چیزی ذخیره نمی‌شود: ' . $why);
}
$r = ro_post($a['key'], array(), '{not json');
test_assert($r->get_status() === 400, 'بدنه‌ی غیر JSON: ۴۰۰');
$big = str_repeat('x', HMW_Reports::MAX_BODY + 10);
$r = ro_post($a['key'], array(), '{"pad":"' . $big . '"}');
test_assert($r->get_status() === 413, 'بدنه‌ی خیلی بزرگ: ۴۱۳');
$msg = $bad['عدد منفی'];
$r = ro_post($a['key'], $msg);
test_assert(preg_match('/[\x{0600}-\x{06FF}]/u', $r->get_data()['error']['message']) === 1, 'پیام خطا فارسی و ساده است');
$r = ro_post($a['key'], ro_body(array($good_row), array($good_day), '2026-10-01', '2026-10-14'));
test_assert($r->get_status() === 200, 'همان بدنه‌ی سالم بعد از آن‌ها پذیرفته می‌شود');
$r = ro_post($a['key'], ro_body(array(array('d' => '2026-10-02', 'p' => '10', 'v' => '0', 'u' => '2', 'o' => '1', 'r' => '2000.0')), array()));
test_assert($r->get_status() === 400 || $r->get_status() === 200, 'عدد به‌صورت رشته: یا پذیرفته یا رد منظم (بدون خطای PHP)');

// ----------------------------------------------------------------------------
test_section('جدول همه‌ی دامنه‌ها: بازه‌ها، «تا آن تاریخ» و جمع کل');
$w = ro_reset();
$a = ro_site('one.ir', 'abc');
$b = ro_site('two.ir', 'xyz');
$c = ro_site('none.ir');
ro_post($a['key'], ro_body(array(ro_row('2026-10-01', 10, 1, 1, 100), ro_row('2026-10-10', 10, 2, 2, 200), ro_row('2026-10-10', 11, 1, 1, 50)), array(array('d' => '2026-10-01', 'u' => 1, 'o' => 1, 'r' => 100), array('d' => '2026-10-10', 'u' => 3, 'o' => 2, 'r' => 250)), '2026-10-01', '2026-10-14', array('imported' => 10, 'current' => 8, 'removed' => 2)));
ro_post($b['key'], ro_body(array(ro_row('2026-10-10', 10, 5, 3, 500)), array(array('d' => '2026-10-10', 'u' => 5, 'o' => 3, 'r' => 500)), '2026-10-01', '2026-10-14', array('imported' => 3, 'current' => 3, 'removed' => 0)));
$all = HMW_Reports::overview(null, null);
$by = array();
foreach ($all['rows'] as $r) { $by[$r['domain']] = $r; }
test_assert($by['one.ir']['units'] === 4 && $by['one.ir']['orders'] === 3 && $by['one.ir']['revenue'] === 350 && $by['two.ir']['units'] === 5, 'همه‌ی زمان‌ها: مجموع هر دامنه');
test_assert($by['one.ir']['orders'] === 3, 'تعداد سفارش از جمع روزانه می‌آید (نه جمع سفارش هر محصول که یک سفارش را دوبار می‌شمارد)');
test_assert($all['totals'] === array('units' => 9, 'orders' => 6, 'revenue' => 850, 'imported' => 13, 'current' => 11), 'ردیف جمع کل درست است');
test_assert($by['none.ir']['units'] === 0 && $by['none.ir']['revenue'] === 0 && $by['none.ir']['last_report_at'] === null && $by['none.ir']['status_view']['key'] === 'none', 'دامنه‌ی بدون گزارش: صفر و «هنوز گزارشی نرسیده»');
test_assert($by['one.ir']['status_view']['key'] === 'fresh', 'دامنه‌ای که تازه گزارش داده «به‌روز» است');
$until = HMW_Reports::overview(null, '2026-10-05');
$u = array(); foreach ($until['rows'] as $r) { $u[$r['domain']] = $r; }
test_assert($u['one.ir']['units'] === 1 && $u['two.ir']['units'] === 0, '«از اول تا تاریخ ۲۰۲۶-۱۰-۰۵»: فقط فروش تا همان روز');
$rng = HMW_Reports::overview('2026-10-10', '2026-10-10');
$g = array(); foreach ($rng['rows'] as $r) { $g[$r['domain']] = $r; }
test_assert($g['one.ir']['units'] === 3 && $g['two.ir']['units'] === 5, 'بازه‌ی یک‌روزه (کران‌ها شامل می‌شوند)');
$s = HMW_Reports::overview(null, null, 'units', 'desc');
test_assert($s['rows'][0]['domain'] === 'two.ir' && $s['rows'][1]['domain'] === 'one.ir', 'مرتب‌سازی بر اساس تعداد فروش (نزولی)');
$s = HMW_Reports::overview(null, null, 'domain', 'desc; DROP TABLE x');
test_assert(count($s['rows']) === 3 && $s['rows'][0]['domain'] === 'none.ir', 'جهت مرتب‌سازی نامعتبر امن است (به صعودی برمی‌گردد)');
$s = HMW_Reports::overview(null, null, 'bogus_column; --', 'asc');
test_assert(count($s['rows']) === 3, 'ستون مرتب‌سازی ناشناخته امن است (فقط از فهرست مجاز)');
$q = HMW_Reports::overview(null, null, 'domain', 'asc', 'two');
test_assert(count($q['rows']) === 1 && $q['rows'][0]['domain'] === 'two.ir', 'جستجو بر اساس نام دامنه');
$q = HMW_Reports::overview(null, null, 'domain', 'asc', "x' OR '1'='1");
test_assert(count($q['rows']) === 0, 'جستجوی مخرب چیزی برنمی‌گرداند');
$old = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
$w->query("UPDATE wp_hmw_report_summary SET last_report_at = '{$old}' WHERE site_id = {$b['id']}");
$st = HMW_Reports::overview(null, null);
$stt = array(); foreach ($st['rows'] as $r) { $stt[$r['domain']] = $r['status_view']['key']; }
test_assert($stt['two.ir'] === 'stale' && $stt['one.ir'] === 'fresh', 'گزارش ۵ روز پیش: «قدیمی‌تر از ۳ روز»');
test_assert(HMW_Reports::status_for(gmdate('Y-m-d H:i:s', time() - 3 * 86400 + 60))['key'] === 'fresh' && HMW_Reports::status_for(gmdate('Y-m-d H:i:s', time() - 3 * 86400 - 60))['key'] === 'stale', 'مرز ۳ روز');

// ----------------------------------------------------------------------------
test_section('جزئیات یک دامنه: روزانه و پرفروش‌ها');
$series = HMW_Reports::site_series($a['id'], null, null);
test_assert(count($series) === 2 && $series[0] === array('day' => '2026-10-01', 'units' => 1, 'orders' => 1, 'revenue' => 100), 'سری روزانه مرتب و درست');
test_assert(count(HMW_Reports::site_series($a['id'], '2026-10-05', null)) === 1, 'سری با بازه');
$top = HMW_Reports::site_top_products($a['id'], null, null);
test_assert($top[0]['pid'] === 10 && $top[0]['units'] === 3 && $top[0]['name'] === 'محصول 10' && $top[1]['pid'] === 11, 'پرفروش‌ها: مرتب بر اساس تعداد، با نام');
test_assert(HMW_Reports::sku_for_site($top[0]['sku'], 'abc-') === 'abc-10' && HMW_Reports::sku_for_site('hmp-10', 'xyz-') === 'xyz-10' && HMW_Reports::sku_for_site('ZZ-1', 'xyz-') === 'ZZ-1' && HMW_Reports::sku_for_site('', 'xyz-') === '', 'SKU هر محصول با پیشوند همان دامنه');
test_assert(HMW_Reports::site_top_products($c['id'], null, null) === array() && HMW_Reports::site_series($c['id'], null, null) === array(), 'دامنه‌ی بدون گزارش: خالی');
HMW_Sites::delete($a['id']);
test_assert(ro_count($w, 'wp_hmw_report_daily', $a['id']) === 0 && ro_count($w, 'wp_hmw_report_days', $a['id']) === 0 && ro_count($w, 'wp_hmw_report_summary', $a['id']) === 0, 'حذف دامنه، گزارش‌هایش را هم پاک می‌کند');

// ----------------------------------------------------------------------------
test_section('CSV');
test_assert(HMW_Reports::csv_cell('=1+1') === '"\'=1+1"' && HMW_Reports::csv_cell('+98') === '"\'+98"' && HMW_Reports::csv_cell('-5x') === '"\'-5x"' && HMW_Reports::csv_cell('@sum') === '"\'@sum"' && HMW_Reports::csv_cell("\tx") === "\"'\tx\"", 'مقدارهای شروع‌شونده با = + - @ و Tab امن می‌شوند');
test_assert(HMW_Reports::csv_cell('a"b') === '"a""b"' && HMW_Reports::csv_cell(12) === '"12"' && HMW_Reports::csv_cell('نام, با ویرگول') === '"نام, با ویرگول"', 'نقل‌قول و ویرگول');
$csv = HMW_Reports::csv(array('دامنه', 'فروش'), array(array('shop.ir', 3), array('=cmd|x', 0)));
test_assert(substr($csv, 0, 3) === "\xEF\xBB\xBF" && strpos($csv, "\r\n") !== false && strpos($csv, '"\'=cmd|x"') !== false && strpos($csv, '"دامنه","فروش"') !== false, 'UTF-8 با BOM، سرستون فارسی، سطر خطرناک امن');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
