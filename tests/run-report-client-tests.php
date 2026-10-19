<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode Client Importer — مرحله ۹ / کار ۳: ارسال گزارش فروش (PHP " . PHP_VERSION . ")\n";

// ---- شبیه‌ساز سفارش‌ها (ووکامرس) --------------------------------------------
final class RC_Date { public function __construct(private string $ymd) {} public function date(string $f): string { return $f === 'Y-m-d' ? $this->ymd : ''; } }
final class RC_Item {
    public function __construct(public int $product, public int $variation, public float $qty, public float $total) {}
    public function get_product_id(): int { return $this->product; }
    public function get_variation_id(): int { return $this->variation; }
    public function get_quantity() { return $this->qty; }
    public function get_total() { return (string) $this->total; }
}
final class RC_Order {
    /** @param array<int,RC_Item> $items */
    public function __construct(public int $id, public string $status, public string $day, public array $items, public array $refund_qty = array(), public array $refund_total = array()) {}
    public function get_date_created() { return new RC_Date($this->day); }
    public function get_items($type = 'line_item') { return $this->items; }
    public function get_qty_refunded_for_item($item_id) { return -1 * ($this->refund_qty[$item_id] ?? 0); } // ووکامرس مقدار منفی برمی‌گرداند
    public function get_total_refunded_for_item($item_id) { return $this->refund_total[$item_id] ?? 0; }
    // اطلاعات خریدار: هرگز نباید در گزارش بیاید
    public function get_billing_email() { return 'buyer' . $this->id . '@secret-mail.test'; }
    public function get_billing_phone() { return '0912000' . $this->id; }
    public function get_billing_first_name() { return 'خریدار' . $this->id; }
    public function get_order_number() { return 'ORDER-' . $this->id; }
}
$GLOBALS['__rc_orders'] = array();
$GLOBALS['__rc_currency'] = 'IRT';
$GLOBALS['__rc_wc_calls'] = array();
function wp_timezone() { return new DateTimeZone('Asia/Tehran'); }
function get_woocommerce_currency() { return $GLOBALS['__rc_currency']; }
function wc_get_is_paid_statuses() { return array('processing', 'completed'); }
function wc_get_orders(array $args) {
    $GLOBALS['__rc_wc_calls'][] = $args;
    [$a, $b] = array_map('intval', explode('...', (string) $args['date_created']));
    $wanted = array_map(static fn (string $s): string => preg_replace('/^wc-/', '', $s), (array) $args['status']);
    $match = array();
    foreach ($GLOBALS['__rc_orders'] as $o) {
        $ts = (new DateTimeImmutable($o->day . ' 12:00:00', new DateTimeZone('Asia/Tehran')))->getTimestamp();
        if (in_array($o->status, $wanted, true) && $ts >= $a && $ts <= $b) { $match[] = $o; }
    }
    return array_slice($match, ((int) $args['paged'] - 1) * (int) $args['limit'], (int) $args['limit']);
}

function rc_reset(): Fake_WPDB {
    hci_test_reset_wc_fakes();
    $w = hci_test_create_product_map_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array();
    $GLOBALS['__rc_orders'] = array();
    $GLOBALS['__rc_currency'] = 'IRT';
    $GLOBALS['__rc_wc_calls'] = array();
    $GLOBALS['__test_post_calls'] = array();
    $GLOBALS['__stub_post_responder'] = null;
    HCI_Report::clear_cache();
    HCI_Report::$time_budget = null;
    update_option('hci_conn_source_url', 'https://x.invalid/?rest_route=/hmw/v1', false);
    update_option('hci_conn_key', 'K', false);
    update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
    foreach (array('hci_report_scheduled', 'hci_report_running') as $t) { delete_transient($t); }
    return $w;
}
function rc_map(Fake_WPDB $w, int $source, int $dest, string $status = 'imported', ?int $source_variation = null, ?int $dest_variation = null, string $created = '2026-09-01 08:00:00'): void {
    $w->insert('wp_hci_product_map', array('source_product_id' => $source, 'source_sku' => 'hmp-' . $source, 'source_variation_id' => $source_variation, 'variation_key' => $source_variation ?? 0,
        'dest_product_id' => $dest, 'dest_variation_id' => $dest_variation, 'dest_sku' => 'vsp-' . $source, 'import_status' => $status, 'created_at' => $created, 'updated_at' => $created));
}
function rc_post_ok(): void {
    $GLOBALS['__stub_post_responder'] = static fn (string $url, array $args) => array('response' => array('code' => 200, 'message' => 'OK'), 'body' => '{"success":true,"data":{"accepted":1,"ignored":0}}');
}
function rc_err(int $code, string $body = '{}'): void {
    $GLOBALS['__stub_post_responder'] = static fn (string $url, array $args) => array('response' => array('code' => $code, 'message' => 'x'), 'body' => $body);
}
function rc_bodies(): array {
    return array_map(static fn (array $c): array => json_decode((string) $c['args']['body'], true), $GLOBALS['__test_post_calls']);
}
function rc_find(array $rows, string $day, int $p, int $v = 0): ?array {
    foreach ($rows as $r) { if ($r['d'] === $day && $r['p'] === $p && $r['v'] === $v) { return $r; } }
    return null;
}

// ----------------------------------------------------------------------------
test_section('محاسبه‌ی فروش: وضعیت‌ها، محصول هی‌مد، استرداد');
$w = rc_reset();
update_post_meta(100, '_hci_source_product_id', 10);   // ساده
update_post_meta(200, '_hci_source_product_id', 20);   // متغیر
rc_map($w, 20, 200);
rc_map($w, 20, 200, 'imported', 21, null);
$w->insert('wp_hci_product_map', array('source_product_id' => 20, 'source_variation_id' => 21, 'variation_key' => 21, 'dest_product_id' => 200, 'dest_variation_id' => 201, 'import_status' => 'imported', 'created_at' => '2026-09-01 08:00:00', 'updated_at' => '2026-09-01 08:00:00'));
$w->insert('wp_hci_product_map', array('source_product_id' => 20, 'source_variation_id' => 22, 'variation_key' => 22, 'dest_product_id' => 200, 'dest_variation_id' => 202, 'import_status' => 'imported', 'created_at' => '2026-09-01 08:00:00', 'updated_at' => '2026-09-01 08:00:00'));
$items = static fn (RC_Item ...$i): array => array(5001 => $i[0], 5002 => $i[1] ?? null) + array();
$GLOBALS['__rc_orders'] = array(
    new RC_Order(1, 'completed', '2026-10-02', array(11 => new RC_Item(100, 0, 2, 200000), 12 => new RC_Item(9999, 0, 5, 999999))),     // یک محصول هی‌مد + یک محصول غیر هی‌مد
    new RC_Order(2, 'processing', '2026-10-02', array(21 => new RC_Item(100, 0, 1, 100000), 22 => new RC_Item(200, 201, 3, 450000))),   // ساده + تنوع ۲۱
    new RC_Order(3, 'completed', '2026-10-03', array(31 => new RC_Item(200, 202, 1, 160000))),
    new RC_Order(4, 'cancelled', '2026-10-02', array(41 => new RC_Item(100, 0, 9, 900000))),
    new RC_Order(5, 'failed', '2026-10-02', array(51 => new RC_Item(100, 0, 9, 900000))),
    new RC_Order(6, 'pending', '2026-10-02', array(61 => new RC_Item(100, 0, 9, 900000))),
    new RC_Order(7, 'on-hold', '2026-10-02', array(71 => new RC_Item(100, 0, 9, 900000))),
    new RC_Order(8, 'refunded', '2026-10-02', array(81 => new RC_Item(100, 0, 9, 900000))),
    new RC_Order(9, 'completed', '2026-10-05', array(91 => new RC_Item(100, 0, 4, 400000)), array(91 => 1), array(91 => 100000)),    // استرداد جزئی: ۱ از ۴
    new RC_Order(10, 'completed', '2026-10-05', array(101 => new RC_Item(100, 0, 2, 200000)), array(101 => 2), array(101 => 200000)), // استرداد کامل
    new RC_Order(11, 'completed', '2026-10-20', array(111 => new RC_Item(100, 0, 7, 700000))),                                         // بیرون از بازه
    new RC_Order(12, 'completed', '2026-10-06', array(121 => new RC_Item(100, 0, 1, 100000), 122 => new RC_Item(100, 0, 2, 190000))),  // دو قلم از یک محصول در یک سفارش
);
$d = HCI_Report::collect('2026-10-01', '2026-10-14');
$r = $d['rows'];
$row = rc_find($r, '2026-10-02', 10);
test_assert($row !== null && $row['u'] === 3 && $row['o'] === 2 && $row['r'] === 300000, 'محصول ساده در ۲ اکتبر: ۳ واحد، ۲ سفارش (تکمیل‌شده + در حال انجام)، ۳۰۰٬۰۰۰');
test_assert(rc_find($r, '2026-10-02', 9999) === null && count(array_filter($r, static fn (array $x): bool => $x['p'] === 9999)) === 0, 'محصول غیر هی‌مد هرگز نمی‌آید');
$v21 = rc_find($r, '2026-10-02', 20, 21);
test_assert($v21 !== null && $v21['u'] === 3 && $v21['o'] === 1 && $v21['r'] === 450000, 'تنوع متغیر: با شناسه‌ی تنوع مبدا (۲۱)');
test_assert(rc_find($r, '2026-10-03', 20, 22)['u'] === 1, 'تنوع دوم (۲۲) در روز دیگر');
$counted = array_sum(array_column(array_filter($r, static fn (array $x): bool => $x['d'] === '2026-10-02' && $x['p'] === 10), 'u'));
test_assert($counted === 3, 'سفارش‌های لغوشده، ناموفق، در انتظار پرداخت، معلق و مسترد‌شده حساب نمی‌شوند');
$partial = rc_find($r, '2026-10-05', 10);
test_assert($partial !== null && $partial['u'] === 3 && $partial['r'] === 300000 && $partial['o'] === 1, 'استرداد جزئی: ۱ واحد و ۱۰۰٬۰۰۰ کم شد (۳ واحد، ۳۰۰٬۰۰۰)');
test_assert(count(array_filter($r, static fn (array $x): bool => $x['d'] === '2026-10-05')) === 1, 'سفارش کاملاً مسترد‌شده (سفارش ۱۰) اصلاً ردیف نمی‌سازد و فقط سفارش ۹ می‌ماند');
$multi = rc_find($r, '2026-10-06', 10);
test_assert($multi['u'] === 3 && $multi['o'] === 1 && $multi['r'] === 290000, 'دو قلم از یک محصول در یک سفارش: واحدها جمع، ولی «سفارش» یکی');
test_assert(rc_find($r, '2026-10-20', 10) === null, 'سفارش بیرون از بازه نمی‌آید');
$days = array_column($d['days'], null, 'd');
test_assert($days['2026-10-02'] === array('d' => '2026-10-02', 'u' => 6, 'o' => 2, 'r' => 750000), 'جمع روزانه: سفارش‌ها یک‌بار شمرده می‌شوند (۲ سفارش، ۶ واحد)');
test_assert($days['2026-10-06']['o'] === 1 && $days['2026-10-06']['u'] === 3, 'جمع روزانه‌ی سفارش دو‌قلمی');
test_assert(count($d['days']) === 4, 'فقط روزهایی که فروش دارند (۲، ۳، ۵ و ۶ اکتبر)');
$calls = $GLOBALS['__rc_wc_calls'];
test_assert($calls !== array() && $calls[0]['type'] === 'shop_order' && in_array('wc-completed', $calls[0]['status'], true) && in_array('wc-processing', $calls[0]['status'], true) && !in_array('wc-cancelled', $calls[0]['status'], true) && !in_array('wc-pending', $calls[0]['status'], true) && !in_array('wc-on-hold', $calls[0]['status'], true), 'پرسش از ووکامرس فقط وضعیت‌های «تکمیل‌شده» و «در حال انجام» را می‌خواهد');
test_assert(in_array(HCI_Report::ORDERS_PER_PAGE, array($calls[0]['limit']), true) && $calls[0]['paged'] === 1, 'دسته‌ای (صفحه‌بندی) پرسیده می‌شود');

// فروش با محصول بدون متا (قدیمی) از جدول تطبیق شناسایی می‌شود
$w = rc_reset();
rc_map($w, 30, 300);
$GLOBALS['__rc_orders'] = array(new RC_Order(1, 'completed', '2026-10-02', array(11 => new RC_Item(300, 0, 2, 20000))));
$d = HCI_Report::collect('2026-10-01', '2026-10-14');
test_assert(count($d['rows']) === 1 && $d['rows'][0]['p'] === 30 && $d['rows'][0]['r'] === 20000, 'محصول بدون متای _hci_source_product_id از جدول تطبیق شناسایی می‌شود');
// واحد پول
$GLOBALS['__rc_currency'] = 'IRR';
HCI_Report::clear_cache();
$d = HCI_Report::collect('2026-10-01', '2026-10-14');
test_assert($d['rows'][0]['r'] === 2000 && $d['days'][0]['r'] === 2000, 'اگر واحد پول سایت «ریال» باشد، مبلغ به تومان (÷۱۰) فرستاده می‌شود');
$GLOBALS['__rc_currency'] = 'IRT';
// وضعیت سفارشی (افزونه‌ی دیگر از طریق فیلتر وضعیت‌های پرداخت‌شده)
$src = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-report.php');
test_assert(strpos($src, 'wc_get_is_paid_statuses') !== false, 'وضعیت‌های پرداخت‌شده‌ی ووکامرس (با فیلتر) رعایت می‌شود');
test_assert(!preg_match('/\bwp_posts\b|get_posts\(|WP_Query|shop_order_placehold|\$wpdb->(get_results|query)\([^)]*orders/i', $src), 'سفارش‌ها فقط با wc_get_orders خوانده می‌شوند (سازگار با HPOS و روش قدیمی؛ بدون SQL مستقیم)');

// ----------------------------------------------------------------------------
test_section('خلاصه‌ی ورود');
$w = rc_reset();
update_post_meta(1, 'x', 'y');
$GLOBALS['__fake_wc_posts'] = $GLOBALS['__fake_wc_posts'] ?? array();
rc_map($w, 1, 501);
rc_map($w, 2, 502);
rc_map($w, 3, 503, 'removed');
rc_map($w, 4, 504, 'partial');
rc_map($w, 5, 505, 'error');
rc_map($w, 6, 506, 'queued');
rc_map($w, 1, 501, 'imported', 77, 5011);
$GLOBALS['__test_posts'] = $GLOBALS['__test_posts'] ?? array();
$sum = HCI_Report::summary();
test_assert($sum['imported'] === 4 && $sum['removed'] >= 1 && $sum['current'] + $sum['removed'] === 4, 'خلاصه: ردیف‌های واردشده/ناقص/حذف‌شده‌ی محصول اصلی؛ ردیف تنوع، خطا و صف حساب نمی‌شوند');
test_assert(HCI_DB::first_import_at() === '2026-09-01 08:00:00', 'زمان اولین ورود');

// ----------------------------------------------------------------------------
test_section('حریم خصوصی: فقط اعداد تجمیعی');
$w = rc_reset();
update_post_meta(100, '_hci_source_product_id', 10);
rc_map($w, 10, 100);
$GLOBALS['__rc_orders'] = array(new RC_Order(7, 'completed', '2026-10-02', array(11 => new RC_Item(100, 0, 2, 200000))));
$body = HCI_Report::build_body('2026-10-01', '2026-10-14');
$json = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
test_assert(array_keys($body) === array('version', 'client_version', 'range', 'rows', 'days', 'summary'), 'کلیدهای سطح بالای گزارش فقط همین‌هاست');
test_assert(array_keys($body['rows'][0]) === array('d', 'p', 'v', 'u', 'o', 'r') && array_keys($body['days'][0]) === array('d', 'u', 'o', 'r') && array_keys($body['summary']) === array('imported', 'current', 'removed'), 'هر ردیف فقط روز، شناسه‌ی محصول/تنوع هی‌مد و سه عدد است');
foreach (array('secret-mail', '0912000', 'خریدار', 'ORDER-', 'buyer', '@', 'billing', 'email', 'phone', 'address') as $leak) {
    test_assert(stripos($json, $leak) === false, "در گزارش «{$leak}» نیست (اطلاعات خریدار/شماره‌ی سفارش)");
}
test_assert(strpos($json, '"o":1') !== false && !preg_match('/"order_id"|"id":7/', $json), 'شماره‌ی سفارش فرستاده نمی‌شود، فقط تعداد سفارش');
$php_leak = preg_match('/get_billing_|get_shipping_|get_customer_|get_order_number|get_billing_email|get_user_id|->get_id\(\)/', $src);
test_assert($php_leak === 0, 'کد ارسال‌کننده اصلاً به نام، ایمیل، تلفن، آدرس، مشتری یا شماره‌ی سفارش دست نمی‌زند');

// ----------------------------------------------------------------------------
test_section('جمله‌ی شفافیت با رفتار واقعی یکی است');
$GLOBALS['__test_current_user_can'] = true;
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
ob_start(); HCI_Admin::render_page(); $page = (string) ob_get_clean();
test_assert(strpos($page, 'data-hci-privacy') !== false && strpos(html_entity_decode(strip_tags($page), ENT_QUOTES, 'UTF-8'), HCI_Report::PRIVACY_NOTE) !== false, 'صفحه‌ی «اتصال» جمله‌ی شفافیت را دارد');
$lessons = HCI_Guide::lessons();
$conn = array_values(array_filter($lessons, static fn (array $l): bool => $l['id'] === 'lesson-connection'))[0];
test_assert(strpos(html_entity_decode(strip_tags($conn['extra']), ENT_QUOTES, 'UTF-8'), HCI_Report::PRIVACY_NOTE) !== false, 'درس «اتصال» در آموزش همان جمله را دارد');
test_assert(HCI_Report::PRIVACY_NOTE === 'برای پیگیری سفارش‌ها، تعداد محصولات واردشده و تعداد فروش آن‌ها برای هی‌مد فرستاده می‌شود. نام و اطلاعات خریداران هرگز فرستاده نمی‌شود.', 'متن دقیقاً همان است که خواسته شد');

// ----------------------------------------------------------------------------
test_section('ارسال: دسته‌های ۱۴ روزه، ادامه‌پذیری و اجرای تکراری');
$w = rc_reset();
update_post_meta(100, '_hci_source_product_id', 10);
rc_map($w, 10, 100, 'imported', null, null, gmdate('Y-m-d H:i:s', time() - 60 * 86400));
$day = static fn (int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
$GLOBALS['__rc_orders'] = array(new RC_Order(1, 'completed', $day(5), array(11 => new RC_Item(100, 0, 2, 200000))), new RC_Order(2, 'processing', $day(55), array(12 => new RC_Item(100, 0, 1, 50000))));
rc_post_ok();
$res = HCI_Report::run();
$bodies = rc_bodies();
test_assert($res['ok'] === true && $res['code'] === 'ok' && count($bodies) >= 5, 'اجرای اول: تاریخچه از اولین ورود (۶۰ روز پیش) در چند دسته‌ی کوچک (' . count($bodies) . ' درخواست)');
$spans = array_map(static fn (array $b): int => (int) round((strtotime($b['range']['to'] . ' UTC') - strtotime($b['range']['from'] . ' UTC')) / 86400) + 1, $bodies);
test_assert(max($spans) <= HCI_Report::CHUNK_DAYS, 'هر دسته حداکثر ۱۴ روز است');
test_assert($bodies[0]['range']['from'] === HCI_Report::add_days(wp_date('Y-m-d', time() - 60 * 86400), 0), 'از روز اولین ورود شروع شد');
$continuous = true;
for ($i = 1; $i < count($bodies); $i++) { if ($bodies[$i]['range']['from'] !== HCI_Report::add_days($bodies[$i - 1]['range']['to'], 1)) { $continuous = false; } }
test_assert($continuous && $bodies[count($bodies) - 1]['range']['to'] === wp_date('Y-m-d'), 'دسته‌ها بدون فاصله و همپوشانی تا امروز ادامه دارند');
$sent_rows = array_merge(...array_map(static fn (array $b): array => $b['rows'], $bodies));
test_assert(count($sent_rows) === 2, 'هر فروش دقیقاً یک بار فرستاده شد (۲ ردیف) — هیچ دوباره‌شماری بین دسته‌ها نیست');
test_assert(strpos($GLOBALS['__test_post_calls'][0]['url'], 'rest_route=/hmw/v1/report') !== false, 'آدرس: مسیر /report مبدا (با ?rest_route)');
test_assert(($GLOBALS['__test_post_calls'][0]['args']['headers']['Authorization'] ?? '') === 'Bearer K', 'با کلید اختصاصی این سایت');
$state = get_option(HCI_Report::STATE_OPTION);
test_assert(!empty($state['backfill_done']) && !empty($state['last_sent_at']), 'پایان تاریخچه ثبت شد');
// اجرای بعدی: فقط ۴۵ روز اخیر
$GLOBALS['__test_post_calls'] = array();
HCI_Report::run();
$b2 = rc_bodies();
test_assert(count($b2) === 4 && $b2[0]['range']['from'] === HCI_Report::add_days(wp_date('Y-m-d'), -(HCI_Report::WINDOW_DAYS - 1)) && $b2[3]['range']['to'] === wp_date('Y-m-d'), 'اجراهای بعدی: ۴۵ روز اخیر در ۴ دسته');
test_assert(array_merge(...array_map(static fn (array $b): array => $b['rows'], $b2)) === array_values(array_filter($sent_rows, static fn (array $r): bool => $r['d'] >= $b2[0]['range']['from'])), 'همان ردیف‌ها دوباره (برای جایگزینی) — خروجی تکراری و یکسان');
$GLOBALS['__test_post_calls'] = array();
HCI_Report::run();
test_assert(rc_bodies() === $b2, 'اجرای دوباره، دقیقاً همان گزارش را می‌فرستد (idempotent)');

// ادامه بعد از شکست وسط تاریخچه
$w = rc_reset();
update_post_meta(100, '_hci_source_product_id', 10);
rc_map($w, 10, 100, 'imported', null, null, gmdate('Y-m-d H:i:s', time() - 60 * 86400));
$calls = 0;
$GLOBALS['__stub_post_responder'] = static function (string $url, array $args) use (&$calls) {
    $calls++;
    return $calls <= 2 ? array('response' => array('code' => 200, 'message' => 'OK'), 'body' => '{"success":true}') : array('response' => array('code' => 500, 'message' => 'x'), 'body' => '{}');
};
$res = HCI_Report::run();
$state = get_option(HCI_Report::STATE_OPTION);
test_assert($res['ok'] === false && $res['code'] === 'retry' && empty($state['backfill_done']) && !empty($state['cursor']), 'شکست در دسته‌ی سوم: ادامه از همان‌جا نگه داشته شد');
$cursor_before = $state['cursor'];
$GLOBALS['__test_post_calls'] = array();
rc_post_ok();
HCI_Report::run();
test_assert(rc_bodies()[0]['range']['from'] === $cursor_before, 'تلاش بعدی از همان نقطه ادامه می‌دهد، نه از اول');
// بودجه‌ی زمان: ادامه در اجرای بعدی
$w = rc_reset();
update_post_meta(100, '_hci_source_product_id', 10);
rc_map($w, 10, 100, 'imported', null, null, gmdate('Y-m-d H:i:s', time() - 200 * 86400));
HCI_Report::$time_budget = 0;
rc_post_ok();
$res = HCI_Report::run();
test_assert($res['code'] === 'partial' && !empty($res['more']) && $res['chunks'] === 1, 'اگر زمان اجرا تمام شود، بخشی فرستاده و ادامه زمان‌بندی می‌شود (درخواست را پر نمی‌کند)');
test_assert(count(array_filter($GLOBALS['__fake_as_single_actions'], static fn (array $a): bool => $a['hook'] === HCI_Report::HOOK)) === 1, 'ادامه به‌صورت یک کار پس‌زمینه ثبت شد');
HCI_Report::$time_budget = null;

// ----------------------------------------------------------------------------
test_section('شکست بی‌سروصدا و تلاش دوباره');
$w = rc_reset();
rc_map($w, 10, 100);
update_post_meta(100, '_hci_source_product_id', 10);
ob_start();
$GLOBALS['__stub_post_responder'] = static fn (string $u, array $a) => new WP_Error('http_request_failed', 'cURL error: https://secret.example');
$res = HCI_Report::run();
$printed = ob_get_clean();
test_assert($res['ok'] === false && $res['code'] === 'retry' && $printed === '', 'شبکه قطع: بدون هیچ خروجی/خطا برای کاربر');
$retry = array_values(array_filter($GLOBALS['__fake_as_single_actions'], static fn (array $a): bool => $a['hook'] === HCI_Report::HOOK));
test_assert(count($retry) === 1 && $retry[0]['timestamp'] >= time() + 3500 && $retry[0]['timestamp'] <= time() + 3700, 'تلاش دوباره ≈ ۱ ساعت بعد زمان‌بندی شد');
test_assert(strpos(json_encode(get_option(HCI_Report::LAST_OPTION)), 'secret') === false, 'متن خطای شبکه (که آدرس دارد) ذخیره نمی‌شود');
$n = 1;
for ($i = 0; $i < 6; $i++) { delete_transient('hci_report_scheduled'); HCI_Report::run(); }
test_assert(count(array_filter($GLOBALS['__fake_as_single_actions'], static fn (array $a): bool => $a['hook'] === HCI_Report::HOOK)) === count(HCI_Report::RETRY_DELAYS), 'تلاش‌های مجدد محدود است (حداکثر ' . count(HCI_Report::RETRY_DELAYS) . ')، حلقه‌ی بی‌پایان نداریم');
// مبدا قدیمی: ۴۰۴
$w = rc_reset();
rc_map($w, 10, 100);
rc_err(404, '{"code":"rest_no_route","message":"No route"}');
ob_start(); $res = HCI_Report::run(); $printed = ob_get_clean();
test_assert($res['code'] === 'unsupported' && $printed === '' && count($GLOBALS['__fake_as_single_actions']) === 0, 'مبدا بدون مسیر گزارش (۴۰۴): بی‌خطا نادیده گرفته می‌شود و تلاش مجدد ندارد');
$GLOBALS['__test_post_calls'] = array();
$res = HCI_Report::run();
test_assert($res['code'] === 'unsupported' && $GLOBALS['__test_post_calls'] === array(), 'تا یک روز دیگر اصلاً درخواستی نمی‌رود');
// رد صریح
$w = rc_reset(); rc_map($w, 10, 100);
rc_err(400, '{"success":false,"error":{"code":"hmw_report_invalid"}}');
$res = HCI_Report::run();
test_assert($res['code'] === 'rejected' && count($GLOBALS['__fake_as_single_actions']) === 0, 'گزارش ردشده (۴۰۰): بدون تلاش مجدد بی‌پایان');
$w = rc_reset(); rc_map($w, 10, 100);
rc_err(403, '{"success":false,"error":{"code":"hmw_site_disabled","message":"x"}}');
$res = HCI_Report::run();
test_assert($res['code'] === 'rejected' && HCI_Connection::is_blocked(), 'سایت قطع‌شده توسط هی‌مد (۴۰۳): ثبت می‌شود و ادامه نمی‌دهد');
// بدون اتصال
$w = rc_reset(); rc_map($w, 10, 100);
update_option('hci_conn_key', '', false);
$res = HCI_Report::run();
test_assert($res['code'] === 'unavailable' && $GLOBALS['__test_post_calls'] === array(), 'بدون اتصال: هیچ درخواستی نمی‌رود');

// ----------------------------------------------------------------------------
test_section('بعد از بروزرسانی روزانه و «بروزرسانی همین الان»');
$w = rc_reset();
HCI_Report::after_sync();
HCI_Report::after_sync();
$q = array_values(array_filter($GLOBALS['__fake_as_single_actions'], static fn (array $a): bool => $a['hook'] === HCI_Report::HOOK));
test_assert(count($q) === 1 && $q[0]['timestamp'] <= time() + 31, 'بعد از بروزرسانی یک کار پس‌زمینه (≈ ۳۰ ثانیه بعد) و بدون تکرار');
$src_sync = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-sync.php');
test_assert(preg_match('/if \(\$success && class_exists\(\'HCI_Report\'\)\) \{\s*HCI_Report::after_sync\(\);/', $src_sync) === 1, 'در پایان هر بروزرسانی موفق (روزانه و دستی، هر دو از finish) فراخوانی می‌شود');
$w = rc_reset();
$GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 200, 'message' => 'OK'), 'body' => json_encode(array('success' => true, 'data' => array(), 'pagination' => array('has_more' => false, 'next_cursor' => null)))));
$GLOBALS['__stub_auto_health'] = true;
HCI_Sync::run_daily_sync(true);
test_assert(count(array_filter($GLOBALS['__fake_as_single_actions'], static fn (array $a): bool => $a['hook'] === HCI_Report::HOOK)) === 1, 'بروزرسانی دستی واقعی هم ارسال گزارش را زمان‌بندی کرد');
unset($GLOBALS['__stub_auto_health']);
$GLOBALS['__stub_http_response_queue'] = array();
// پاک‌سازی
update_option(HCI_Report::STATE_OPTION, array('backfill_done' => true), false);
HCI_Admin::reset_data();
test_assert(get_option(HCI_Report::STATE_OPTION, null) === null, 'بعد از «پاک‌سازی»، وضعیت ارسال هم پاک می‌شود (ارسال از نو)');

// ----------------------------------------------------------------------------
test_section('سایت پرسفارش (۵٬۰۰۰ سفارش، ۲۰۰۰ محصول)');
$w = rc_reset();
for ($i = 1; $i <= 2000; $i++) {
    update_post_meta(1000 + $i, '_hci_source_product_id', $i);
}
$orders = array();
for ($i = 1; $i <= 5000; $i++) {
    $orders[] = new RC_Order($i, $i % 7 === 0 ? 'cancelled' : 'completed', gmdate('Y-m-d', strtotime('2026-10-01 UTC') + ($i % 14) * 86400), array($i => new RC_Item(1000 + (($i * 7) % 2000) + 1, 0, 1 + $i % 3, 10000 * (1 + $i % 3))));
}
$GLOBALS['__rc_orders'] = $orders;
$t0 = microtime(true);
$mem0 = memory_get_usage();
$d = HCI_Report::collect('2026-10-01', '2026-10-14');
$secs = microtime(true) - $t0;
fwrite(STDOUT, sprintf("  [اندازه‌گیری] ۵۰۰۰ سفارش، ۲۰۰۰ محصول: %.2f ثانیه، افزایش حافظه %.1f مگابایت، %d ردیف، %d پرسش دسته‌ای\n", $secs, (memory_get_usage() - $mem0) / 1048576, count($d['rows']), count($GLOBALS['__rc_wc_calls'])));
test_assert(count($GLOBALS['__rc_wc_calls']) === (int) ceil(count(array_filter($orders, static fn (RC_Order $o): bool => $o->status === 'completed')) / HCI_Report::ORDERS_PER_PAGE), 'سفارش‌ها دسته‌دسته (۱۰۰ تایی) خوانده می‌شوند، نه همه با هم');
test_assert($secs < 20 && array_sum(array_column($d['days'], 'o')) === count(array_filter($orders, static fn (RC_Order $o): bool => $o->status === 'completed')), 'در زمان معقول و با شمارش درست سفارش‌های تکمیل‌شده');
$body_size = strlen((string) json_encode(array('rows' => $d['rows'], 'days' => $d['days'])));
test_assert(count($d['rows']) <= HMW_Reports::MAX_ROWS && $body_size < HMW_Reports::MAX_BODY, 'اندازه‌ی یک دسته (' . count($d['rows']) . ' ردیف، ' . round($body_size / 1024) . ' کیلوبایت) از سقف مبدا کمتر است');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
