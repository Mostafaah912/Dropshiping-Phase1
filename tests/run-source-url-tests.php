<?php

declare(strict_types=1);

// حالت‌های فرزند: هر کدام در یک فرایند جدا اجرا می‌شود چون define() ثابت را نمی‌شود برگرداند.
$mode = $argv[1] ?? 'main';

require_once __DIR__ . '/bootstrap.php';

const SU_WPJSON = 'https://wholesale.heymode.ir/wp-json/hmw/v1';
const SU_ROUTE = 'https://wholesale.heymode.ir/?rest_route=/hmw/v1';

function su_main_file_default(): string {
    $src = (string) file_get_contents(HCI_REPO_ROOT . '/heymode-client-importer.php');
    return preg_match("/define\('HCI_DEFAULT_SOURCE_URL', '([^']*)'\)/", $src, $m) === 1 ? $m[1] : 'NOT-FOUND';
}

function su_reset(): void {
    hci_test_reset_wc_fakes();
    $GLOBALS['wpdb'] = hci_test_create_product_map_db();
    $GLOBALS['__test_options'] = array();
    $GLOBALS['__test_post_calls'] = array();
    $GLOBALS['__test_last_requested_urls'] = array();
    $GLOBALS['__stub_http_response_queue'] = array();
    $GLOBALS['__stub_post_responder'] = null;
    $GLOBALS['__stub_http_response'] = null;
    $GLOBALS['__stub_auto_health'] = false;
    $GLOBALS['__test_home_url'] = 'https://client-shop.example';
}

function su_json(int $code, array $body): array {
    return array('response' => array('code' => $code, 'message' => 'x'), 'body' => json_encode($body));
}

/** آدرس را به (مسیر، پارامترها) می‌شکند و rest_route را جدا می‌کند تا کدگذاری «/» مهم نباشد. */
function su_parse(string $url): array {
    $p = parse_url($url);
    parse_str($p['query'] ?? '', $q);
    return array('host' => $p['host'] ?? '', 'path' => $p['path'] ?? '', 'q' => $q, 'raw' => $url);
}

if ($mode === 'child-empty') {
    su_reset();
    echo 'url=[' . HCI_Connection::url() . "]\n";
    echo 'status=' . HCI_Connection::refresh(true) . "\n";
    echo 'requests=' . count($GLOBALS['__test_post_calls']) . '/' . count($GLOBALS['__test_last_requested_urls']) . "\n";
    $r = HCI_Source_Client::get_all_products(true);
    echo 'fetch=' . ($r['success'] ? 'ok' : 'fail') . '/' . count($GLOBALS['__test_last_requested_urls']) . "\n";
    exit(0);
}
if ($mode === 'child-override') {
    define('HCI_DEFAULT_SOURCE_URL', su_main_file_default());
    define('HCI_SOURCE_URL', 'https://staging-origin.invalid/wp-json/hmw/v1');
    su_reset();
    update_option('hci_conn_source_url', SU_ROUTE, false);
    update_option('hci_conn_key', 'K', false);
    echo 'url=' . HCI_Connection::url() . "\n";
    $GLOBALS['__stub_post_responder'] = static fn ($u, $a) => su_json(200, array('success' => true, 'data' => array('api_key' => 'NEW')));
    delete_option('hci_conn_key');
    HCI_Connection::activate();
    echo 'post=' . end($GLOBALS['__test_post_calls'])['url'] . "\n";
    echo 'stored=' . var_export(get_option('hci_conn_source_url', null), true) . "\n";
    exit(0);
}

echo "HeyMode Client Importer — آدرس مبدا داخل پلاگین و ساخت یکپارچه‌ی آدرس درخواست‌ها (PHP " . PHP_VERSION . ")\n";
HCI_Source_Client::configure_delays_for_tests(0, 0);

// ----------------------------------------------------------------------------
test_section('آدرس پیش‌فرض داخل پلاگین');
$default = su_main_file_default();
test_assert($default === SU_ROUTE, 'HCI_DEFAULT_SOURCE_URL در فایل اصلی همان آدرس شکل rest_route است و خالی نیست');
$php = escapeshellarg(PHP_BINARY);
$child = static fn (string $m): string => (string) shell_exec($php . ' ' . escapeshellarg(__FILE__) . ' ' . $m . ' 2>&1');
$out = $child('child-empty');
test_assert(strpos($out, 'url=[]') !== false && strpos($out, 'status=not_activated') !== false, 'آدرس خالی (بدون هیچ مقدار): «فعال نشده»');
test_assert(strpos($out, 'requests=0/0') !== false && strpos($out, 'fetch=fail/0') !== false, 'آدرس خالی: هیچ درخواستی ارسال نمی‌شود');
$out = $child('child-override');
test_assert(strpos($out, 'url=https://staging-origin.invalid/wp-json/hmw/v1') !== false, 'HCI_SOURCE_URL بر پیش‌فرض و بر مقدار ذخیره‌شده غالب است');
test_assert(strpos($out, 'post=https://staging-origin.invalid/wp-json/hmw/v1/activate') !== false, 'فعال‌سازی با override به آدرس override می‌رود');
test_assert(strpos($out, 'stored=NULL') !== false, 'با override، آدرس دیگری ذخیره نمی‌شود');

define('HCI_DEFAULT_SOURCE_URL', $default);

// ----------------------------------------------------------------------------
test_section('تابع واحد endpoint(): هر دو شکل آدرس پایه');
$cases = array(
    'wp-json'    => SU_WPJSON,
    'wp-json/'   => SU_WPJSON . '/',
    'rest_route' => SU_ROUTE,
    'rest_route/' => SU_ROUTE . '/',
    'index.php'  => 'https://shop.example/index.php?rest_route=/hmw/v1',
);
foreach ($cases as $label => $base) {
    $u = su_parse(HCI_Source_Client::endpoint('/activate', array(), $base));
    $isRoute = strpos($base, 'rest_route') !== false;
    $okPath = $isRoute ? ($u['q']['rest_route'] ?? '') === '/hmw/v1/activate' : $u['path'] === '/wp-json/hmw/v1/activate';
    test_assert($okPath && substr_count($u['raw'], '?') <= 1, "[$label] فعال‌سازی");
    $u = su_parse(HCI_Source_Client::endpoint('/health', array(), $base));
    test_assert(($isRoute ? ($u['q']['rest_route'] ?? '') === '/hmw/v1/health' : $u['path'] === '/wp-json/hmw/v1/health'), "[$label] health");
    $u = su_parse(HCI_Source_Client::endpoint('/products', array('page' => 3, 'per_page' => 100, 'include_inactive' => 'false'), $base));
    test_assert(($isRoute ? ($u['q']['rest_route'] ?? '') === '/hmw/v1/products' : $u['path'] === '/wp-json/hmw/v1/products')
        && $u['q']['page'] === '3' && $u['q']['per_page'] === '100' && $u['q']['include_inactive'] === 'false' && substr_count($u['raw'], '?') === 1, "[$label] لیست محصولات با page و per_page (فقط یک «?»)");
    $u = su_parse(HCI_Source_Client::endpoint('/products/delta', array('updated_after' => '2026-10-18T06:00:00Z', 'page' => 1, 'per_page' => 200), $base));
    test_assert(($isRoute ? ($u['q']['rest_route'] ?? '') === '/hmw/v1/products/delta' : $u['path'] === '/wp-json/hmw/v1/products/delta')
        && $u['q']['updated_after'] === '2026-10-18T06:00:00Z' && $u['q']['per_page'] === '200', "[$label] delta با updated_after");
    $u = su_parse(HCI_Source_Client::endpoint('/products/batch', array('ids' => '5,6,7'), $base));
    test_assert(($isRoute ? ($u['q']['rest_route'] ?? '') === '/hmw/v1/products/batch' : $u['path'] === '/wp-json/hmw/v1/products/batch') && $u['q']['ids'] === '5,6,7', "[$label] batch با ids");
    $u = su_parse(HCI_Source_Client::endpoint('/products/' . 1234, array(), $base));
    test_assert(($isRoute ? ($u['q']['rest_route'] ?? '') === '/hmw/v1/products/1234' : $u['path'] === '/wp-json/hmw/v1/products/1234'), "[$label] یک محصول");
}
$raw = HCI_Source_Client::endpoint('/products', array(), SU_ROUTE);
test_assert($raw === 'https://wholesale.heymode.ir/?rest_route=/hmw/v1/products', 'شکل نهایی بدون پارامتر دقیقاً همان آدرس واقعی کارکرده است: ' . $raw);

// ----------------------------------------------------------------------------
test_section('بدون هیچ define: فعال‌سازی و همه‌ی درخواست‌ها با آدرس پیش‌فرض');
su_reset();
test_assert(HCI_Connection::url() === SU_ROUTE, 'سایت تازه: آدرس پیش‌فرض');
$GLOBALS['__stub_post_responder'] = static fn ($u, $a) => su_json(200, array('success' => true, 'data' => array('api_key' => 'KEY-1')));
$r = HCI_Connection::activate();
$call = end($GLOBALS['__test_post_calls']);
test_assert($r['success'] && $call['url'] === 'https://wholesale.heymode.ir/?rest_route=/hmw/v1/activate', 'فعال‌سازی به آدرس درست رفت: ' . $call['url']);
test_assert(get_option('hci_conn_source_url', null) === null && HCI_Connection::key() === 'KEY-1', 'آدرس پیش‌فرض جداگانه ذخیره نشد، کلید ذخیره شد');

$ok = static fn (array $data = array(), array $extra = array()): array => su_json(200, array_merge(array('success' => true, 'data' => $data), $extra));
$last = static fn (): array => su_parse((string) end($GLOBALS['__test_last_requested_urls']));
$GLOBALS['__stub_http_response'] = $ok(array('api' => 'ok', 'full_sync_status' => 'idle'));
HCI_Source_Client::probe();
test_assert($last()['q']['rest_route'] === '/hmw/v1/health', 'probe → health');
HCI_Source_Client::get_source_health();
test_assert($last()['q']['rest_route'] === '/hmw/v1/health', 'get_source_health → health');
$GLOBALS['__stub_http_response'] = $ok(array(), array('pagination' => array('total_pages' => 1, 'total' => 0)));
HCI_Source_Client::get_all_products(true);
test_assert($last()['q']['rest_route'] === '/hmw/v1/products' && $last()['q']['page'] === '1' && $last()['q']['per_page'] === '100', 'get_all_products → products?page&per_page');
HCI_Source_Client::get_delta_products('2026-10-18T00:00:00Z');
test_assert($last()['q']['rest_route'] === '/hmw/v1/products/delta' && $last()['q']['updated_after'] === '2026-10-18T00:00:00Z', 'get_delta_products → delta');
HCI_Source_Client::get_products_batch(array(11, 12));
test_assert($last()['q']['rest_route'] === '/hmw/v1/products/batch' && $last()['q']['ids'] === '11,12', 'get_products_batch → batch');
HCI_Source_Client::get_product(77);
test_assert($last()['q']['rest_route'] === '/hmw/v1/products/77', 'get_product → یک محصول');
HCI_Source_Client::test_connection(SU_ROUTE, 'abc');
test_assert($last()['q']['rest_route'] === '/hmw/v1/health', 'test_connection → health');
foreach ($GLOBALS['__test_last_requested_urls'] as $u) {
    test_assert(substr_count($u, '?') === 1, 'یک «?» بیشتر در آدرس نیست: ' . $u);
}

// ----------------------------------------------------------------------------
test_section('سایت قدیمی با آدرس و کلید ذخیره‌شده قطع نمی‌شود');
su_reset();
update_option('hci_conn_source_url', SU_WPJSON, false);
update_option('hci_conn_key', 'OLD-OWN-KEY', false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
test_assert(HCI_Connection::url() === SU_WPJSON && HCI_Connection::key() === 'OLD-OWN-KEY', 'با وجود پیش‌فرض تازه، آدرس و کلید قبلی استفاده می‌شود');
$GLOBALS['__stub_http_response'] = $ok(array('api' => 'ok', 'full_sync_status' => 'idle'));
$st = HCI_Connection::refresh(false);
test_assert($st === 'connected' && count($GLOBALS['__test_post_calls']) === 0, 'بررسی اتصال: وصل می‌ماند و دوباره فعال‌سازی نمی‌خواهد');
test_assert(su_parse((string) end($GLOBALS['__test_last_requested_urls']))['path'] === '/wp-json/hmw/v1/health', 'درخواست با شکل قدیمی آدرس ساخته می‌شود');
HCI_Source_Client::get_products_batch(array(1));
$u = su_parse((string) end($GLOBALS['__test_last_requested_urls']));
test_assert($u['path'] === '/wp-json/hmw/v1/products/batch' && $u['q']['ids'] === '1', 'ساخت آدرس با شکل قدیمی هم درست است');

su_reset(); // کلید دستی خیلی قدیمی (hci_api_url / hci_api_key)
update_option('hci_api_url', 'https://old-host.invalid/wp-json/hmw/v1', false);
update_option('hci_api_key', 'LEGACY', false);
test_assert(HCI_Connection::url() === 'https://old-host.invalid/wp-json/hmw/v1', 'کلید دستی قدیمی با آدرس قدیمی‌اش می‌ماند');
$GLOBALS['__stub_post_responder'] = static fn ($u, $a) => su_json(200, array('success' => true, 'data' => array('api_key' => 'MIGRATED')));
HCI_Connection::activate();
test_assert(HCI_Connection::key() === 'MIGRATED' && HCI_Connection::url() === 'https://old-host.invalid/wp-json/hmw/v1', 'بعد از فعال‌سازی از همان آدرس قبلی، اتصال به همان آدرس می‌ماند (کلید با همان سرور صادر شده)');

su_reset(); // آدرس ذخیره‌شده ولی بدون کلید → پیش‌فرض
update_option('hci_conn_source_url', 'https://dead.invalid/wp-json/hmw/v1', false);
test_assert(HCI_Connection::url() === SU_ROUTE, 'آدرس ذخیره‌شده‌ی بدون کلید جلوی آدرس پیش‌فرض را نمی‌گیرد');

su_reset(); // کلید دستی منقضی روی آدرس قدیمی → فعال‌سازی خودکار
update_option('hci_conn_source_url', SU_WPJSON, false);
update_option('hci_conn_key', 'REVOKED', false);
$GLOBALS['__stub_http_response'] = su_json(401, array('code' => 'hmw_api_invalid_key', 'message' => 'x', 'data' => array('status' => 401)));
$GLOBALS['__stub_post_responder'] = static fn ($u, $a) => su_json(200, array('success' => true, 'data' => array('api_key' => 'REISSUED')));
HCI_Connection::refresh(true);
test_assert(HCI_Connection::key() === 'REISSUED' && HCI_Connection::status() === 'connected', 'کلید باطل‌شده خودکار دوباره گرفته می‌شود');

echo "\n=== جمع‌بندی ===\n";
echo "PASS: {$GLOBALS['__test_passes']}\n";
echo "FAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
