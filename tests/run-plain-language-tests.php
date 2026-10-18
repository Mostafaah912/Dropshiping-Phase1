<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode Client Importer — حذف ردیف‌ها از بازبینی + متن‌های ساده فارسی (PHP " . PHP_VERSION . ")\n";

function call_ajax_pl(callable $fn): array {
    $GLOBALS['__test_last_json_response'] = null;
    try { $fn(); } catch (RuntimeException $e) { }
    return $GLOBALS['__test_last_json_response'] ?? array();
}

function pl_entry(int $id, string $name): array {
    return array('source_product_id' => $id, 'name' => $name, 'short_description' => '', 'sku' => 'hmp-' . $id, 'price' => '1000',
        'stock_quantity' => 1, 'category_names' => array(), 'featured_image' => null, 'images' => array(), 'product_type' => 'simple', 'variations' => array());
}

test_section('مورد ۱ — ردیف واردشده از جدول بازبینی حذف می‌شود');
hci_test_reset_wc_fakes();
$wpdb = hci_test_create_product_map_db();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['__test_options'] = array();
$GLOBALS['__test_current_user_id'] = 3;
$now = '2026-01-01 00:00:00';
foreach (array(10 => HCI_DB::STATUS_IMPORTED, 11 => HCI_DB::STATUS_ERROR, 12 => HCI_DB::STATUS_QUEUED) as $pid => $st) {
    $wpdb->insert('wp_hci_product_map', array('source_product_id' => $pid, 'import_status' => $st, 'created_at' => $now, 'updated_at' => $now));
}
set_transient('hci_selection_3', array('10' => pl_entry(10, 'واردشده'), '11' => pl_entry(11, 'ناموفق'), '12' => pl_entry(12, 'درصف'), '13' => pl_entry(13, 'تازه')), 1800);

ob_start();
HCI_Products::render_review_page();
$html = ob_get_clean();
test_assert(strpos($html, 'data-id="10"') === false && strpos($html, 'واردشده') === false, 'ردیف محصول واردشده در جدول نیست');
test_assert(strpos($html, 'data-id="11"') !== false && strpos($html, 'data-id="12"') !== false && strpos($html, 'data-id="13"') !== false, 'ناموفق، در صف و تازه همچنان هستند');
test_assert(!isset(get_transient('hci_selection_3')['10']) && count(get_transient('hci_selection_3')) === 3, 'ردیف واردشده از انتخاب ذخیره‌شده هم پاک شد');
test_assert(substr_count($html, 'حذف از این لیست') >= 3, 'هر ردیف دکمه «حذف از این لیست» دارد');
test_assert(strpos($html, 'disabled title="این محصول در حال وارد شدن است') !== false, 'دکمه حذفِ ردیف در صف غیرفعال است');

test_section('مورد ۱ — حذف دستی ردیف');
$_POST = array('source_product_id' => 13);
$resp = call_ajax_pl(fn () => HCI_Products::ajax_remove_review_row());
test_assert(($resp['success'] ?? false) === true, 'حذف ردیف وارد‌نشده موفق است');
$sel = get_transient('hci_selection_3');
test_assert(!isset($sel['13']) && isset($sel['11']) && isset($sel['12']), 'فقط همان ردیف پاک شد، بقیه دست‌نخورده');
test_assert(HCI_DB::get_map_row(11) !== null, 'جدول ثبت‌شده محصولات دست نخورد');
$_POST = array('source_product_id' => 12);
$resp = call_ajax_pl(fn () => HCI_Products::ajax_remove_review_row());
test_assert(($resp['success'] ?? true) === false && isset(get_transient('hci_selection_3')['12']), 'ردیف در صف حذف نمی‌شود و پیام روشن می‌دهد');
$_POST = array();

test_section('مورد ۲ — صفحه بروزرسانی');
test_assert(HCI_Sync::format_friendly_time(strtotime('2026-05-10 05:31:00 UTC'), strtotime('2026-05-10 12:00:00 UTC')) === 'امروز ساعت ۰۹:۰۱', 'امروز ساعت ۰۹:۰۱ به وقت تهران');
test_assert(HCI_Sync::format_friendly_time(strtotime('2026-05-09 02:30:00 UTC'), strtotime('2026-05-10 12:00:00 UTC')) === 'دیروز ساعت ۰۶:۰۰', 'دیروز ساعت ۰۶:۰۰');
test_assert(HCI_Sync::format_friendly_time(strtotime('2026-05-11 02:30:00 UTC'), strtotime('2026-05-10 12:00:00 UTC')) === 'فردا ساعت ۰۶:۰۰', 'فردا ساعت ۰۶:۰۰');
$lines = HCI_Sync::describe_changes(array('success' => true, 'price_updated' => 3, 'stock_updated' => 1, 'deactivated' => 0, 'errors' => 0));
test_assert($lines === array('۳ محصول قیمتشان تغییر کرد.', '۱ محصول موجودی‌اش تغییر کرد.'), 'خلاصه تغییرات به فارسی ساده');
test_assert(HCI_Sync::describe_changes(array('success' => true))[0] === 'در آخرین بروزرسانی چیزی برای تغییر نبود.', 'حالت بدون تغییر');

$GLOBALS['__test_options']['hci_sync_cursor_gmt'] = '2026-05-10 05:31:00';
ob_start();
HCI_Sync::render_page();
$page = ob_get_clean();
$visible = $page; // از مرحله ۵: حتی بخش بازشونده هم هیچ کلمه‌ی فنی ندارد (تست کامل در انتهای همین فایل)
foreach (array('Sync Now', 'Cursor', 'Action Scheduler', 'WP-CLI', 'Cron', 'نوع اجرا') as $bad) {
    test_assert(strpos($visible, $bad) === false, "کلمه فنی «{$bad}» در صفحه نیست");
}
test_assert(strpos($visible, 'UTC') === false, 'UTC در صفحه نیست');
test_assert(strpos($page, 'بروزرسانی همین الان') !== false && strpos($page, 'محصول از هی‌مد در فروشگاه شما') !== false, 'دکمه ساده و شمارش محصولات هست');
test_assert(strpos($page, '<details class="hci-details">') !== false && strpos($page, '<details class="hci-details" open') === false, 'بخش «بیشتر بدانید» پیش‌فرض بسته است');

test_section('مورد ۳ — پیام و صفحه پاک کردن اطلاعات');
$msg = HCI_Admin::describe_reset_result(array('rows_cleared' => 48, 'queue_cleared' => 12, 'cache_cleared' => 3, 'selection_cleared' => 1));
test_assert($msg === '۴۸ محصول ثبت‌شده پاک شد. ۱۲ محصولِ در انتظار وارد شدن هم لغو شد.', 'پیام نتیجه به فارسی ساده');
test_assert(strpos(HCI_Admin::describe_reset_result(array('rows_cleared' => 0)), 'وجود نداشت') !== false, 'وقتی چیزی نبود صریح گفته می‌شود');
$m = new ReflectionMethod('HCI_Admin', 'render_reset_tab'); $m->setAccessible(true);
ob_start(); $m->invoke(null); $tab = ob_get_clean();
foreach (array('wp_hci_product_map', 'Action Scheduler', 'Transient', 'Rate Limit', 'Cursor') as $bad) {
    test_assert(strpos($tab, $bad) === false, "کلمه فنی «{$bad}» در صفحه پاک کردن نیست");
}
// صفحه در مرحله ۵ بازطراحی شد: دو کارت جدا با عنوان‌های تازه.
test_assert(strpos($tab, 'شروع دوباره (بی‌خطر)') !== false && strpos($tab, 'برگشت ندارد') !== false, 'عنوان‌ها و هشدار مطابق طراحی تازه');


// ============================================================================
// مرحله ۵ — هیچ کلمه‌ی فنی/انگلیسی در متنِ نمایش‌داده‌شده‌ی هیچ‌کدام از صفحه‌ها نیست
// ============================================================================
test_section('مرحله ۵ — رندر همه‌ی صفحه‌ها و بررسی کلمات ممنوع، راست‌به‌چپ، ارقام فارسی و تاریخ شمسی');

const PL_FORBIDDEN = array(
    'Import', 'Draft', 'Cursor', 'Transient', 'UTC', 'API', 'Cron', 'WP-CLI', 'wp hci', 'Sync', 'Retry', 'SKU', 'Variation',
    'hmp_price', 'final_price', 'README', 'HTML', 'Uncategorized', 'Action Scheduler', 'Rate Limit', 'Snapshot', 'wp_hci', 'cd /path', 'shell', 'Publish', 'Pending',
);

/** عبارت‌های نامؤدبانه که کاربر را نادان یا مقصر نشان می‌دهند (با و بدون نیم‌فاصله چک می‌شوند). */
const PL_RUDE = array(
    'نمی‌فهمید', 'نمی‌دانید', 'نمی‌دانی', 'نمی‌فهمی', 'نفهمیدید', 'اشتباه کردید', 'اشتباه کردی', 'اشتباه زدید', 'بلد نیستید', 'بلد نیستی',
    'غلط وارد', 'غلط زدید', 'درست وارد کنید', 'درست وارد کن', 'بی‌سواد', 'نادان', 'خراب کردید', 'مقصر شما',
);

function pl_rude_found(string $text): array {
    $flat = str_replace("\u{200C}", '', $text);
    $bad = array();
    foreach (PL_RUDE as $phrase) {
        if (mb_strpos($flat, str_replace("\u{200C}", '', $phrase)) !== false) { $bad[] = $phrase; }
    }
    return $bad;
}

/** متنی که کاربر می‌بیند: متن عادی + title/placeholder/aria-label + رشته‌های فارسی داخل اسکریپت‌ها. */
function pl_visible_text(string $html): string {
    $out = array();
    if (preg_match_all('#<script\b[^>]*>(.*?)</script>#si', $html, $m)) {
        foreach ($m[1] as $js) {
            if (preg_match_all('/([\'"])((?:(?!\1)[^\\\\\n]|\\\\.)*?)\1/u', $js, $lit)) {
                foreach ($lit[2] as $text) {
                    if (preg_match('/[\x{0600}-\x{06FF}]/u', $text)) { $out[] = $text; }
                }
            }
        }
    }
    $body = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#si', ' ', $html) ?? $html;
    if (preg_match_all('/\b(?:title|placeholder|aria-label|alt)="([^"]*)"/u', $body, $attr)) {
        $out = array_merge($out, $attr[1]);
    }
    $out[] = html_entity_decode(strip_tags($body), ENT_QUOTES, 'UTF-8');
    return implode("\n", $out);
}

function pl_check_page(string $label, string $html, bool $expect_rtl = true): void {
    $text = pl_visible_text($html);
    $bad = array();
    foreach (PL_FORBIDDEN as $word) {
        if (stripos($text, $word) !== false) { $bad[] = $word; if (getenv('PL_DEBUG')) { preg_match('/.{0,40}' . preg_quote($word, '/') . '.{0,40}/ius', $text, $mm); fwrite(STDERR, "[$label] «$word»: " . ($mm[0] ?? '') . "\n"); } }
    }
    $rude = pl_rude_found($text);
    test_assert($rude === array(), "[$label] هیچ عبارت نامؤدبانه‌ای در متن نیست" . ($rude ? ' — پیدا شد: ' . implode('، ', $rude) : ''));
    test_assert($bad === array(), "[$label] هیچ کلمه‌ی ممنوعی در متن نمایش‌داده‌شده نیست" . ($bad ? ' — پیدا شد: ' . implode('، ', $bad) : ''));
    if ($expect_rtl) {
        test_assert(strpos($html, 'dir="rtl"') !== false, "[$label] صفحه راست‌به‌چپ است (dir=rtl)");
    }
    $plain = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#si', ' ', $html) ?? $html;
    $plain = html_entity_decode(strip_tags($plain), ENT_QUOTES, 'UTF-8');
    preg_match_all('/.{0,25}[0-9]+.{0,10}/us', preg_replace('/\s+/u', ' ', $plain) ?? $plain, $digits);
    test_assert(count($digits[0]) === 0, "[$label] عددهای متن نمایش‌داده‌شده فارسی‌اند (رقم لاتین پیدا نشد)" . ($digits[0] ? ' — نمونه: «' . implode('» «', array_slice($digits[0], 0, 4)) . '»' : ''));
    test_assert(!preg_match('/v\s?0\.\d|نسخه\s*[۰-۹.]+\s*—|— v/u', (string) preg_replace('#<p class="hci-footer">.*?</p>#su', '', $html)), "[$label] شماره‌ی نسخه در عنوان یا بالای صفحه نیست");
}

function pl_render(callable $fn): string { ob_start(); $fn(); return (string) ob_get_clean(); }

// داده‌های نمونه
hci_test_reset_wc_fakes();
$wpdb = hci_test_create_product_map_db();
$GLOBALS['wpdb'] = $wpdb;
$GLOBALS['__test_options'] = array();
$GLOBALS['__test_current_user_id'] = 4;
HCI_Pricing::save(5000.0, 10.0, 'draft');
update_option('hci_conn_source_url', 'https://wholesale.heymode.ir/?rest_route=/hmw/v1', false);
update_option('hci_conn_key', 'K', false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
$tz_now = time();
update_option('hci_sync_cursor_gmt', gmdate('Y-m-d H:i:s', $tz_now - 3600), false);
update_option('hci_sync_history', array(
    array('started_at' => gmdate('Y-m-d H:i:s', $tz_now - 3600), 'finished_at' => gmdate('Y-m-d H:i:s', $tz_now - 3500), 'kind' => 'scheduled', 'success' => true, 'checked' => 40, 'price_updated' => 3, 'stock_updated' => 2, 'deactivated' => 1, 'errors' => 0, 'cursor_advanced' => true, 'message' => ''),
    array('started_at' => gmdate('Y-m-d H:i:s', $tz_now - 86400), 'finished_at' => gmdate('Y-m-d H:i:s', $tz_now - 86300), 'kind' => 'retry', 'success' => false, 'checked' => 0, 'price_updated' => 0, 'stock_updated' => 0, 'deactivated' => 0, 'errors' => 1, 'cursor_advanced' => false, 'message' => 'دریافت تغییرات از هی‌مد ناموفق بود: پاسخ سرور هی‌مد: HTTP 502 — Bad Gateway', 'error_samples' => array('cURL error 28')),
    array('started_at' => gmdate('Y-m-d H:i:s', $tz_now - 90000), 'kind' => 'reconcile', 'success' => true, 'checked' => 12, 'price_updated' => 0, 'stock_updated' => 0, 'deactivated' => 0, 'errors' => 2, 'cursor_advanced' => false, 'message' => ''),
    array('started_at' => gmdate('Y-m-d H:i:s', $tz_now - 95000), 'kind' => 'manual', 'success' => false, 'deferred' => true, 'checked' => 0, 'errors' => 0, 'message' => 'هی‌مد همین الان در حال هماهنگی داده‌هاست؛ چند دقیقه بعد دوباره امتحان می‌شود.'),
), false);
update_option('hci_last_sync_summary', array('success' => true, 'checked' => 40, 'price_updated' => 3, 'stock_updated' => 2, 'deactivated' => 1, 'errors' => 0), false);
$GLOBALS['__fake_as_single_actions'][] = array('timestamp' => $tz_now + 86400, 'hook' => 'hci_daily_sync_slot', 'args' => array(), 'group' => 'hci-sync');

$_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
$conn = pl_render(fn () => HCI_Admin::render_page());
$_GET['tab'] = 'pricing';
$pricing = pl_render(fn () => HCI_Admin::render_page());
$_GET['tab'] = 'reset';
$reset = pl_render(fn () => HCI_Admin::render_page());
$_GET = array();
$sync = pl_render(fn () => HCI_Sync::render_page());

pl_check_page('تب اتصال', $conn);
pl_check_page('تب قیمت‌گذاری', $pricing);
pl_check_page('تب پاک‌سازی', $reset);
pl_check_page('صفحه بروزرسانی', $sync);
// مرحله ۶: عنوان هر صفحه‌ی طراحی‌شده h1 خودش را دارد و هدر مشترک «تنظیمات هی‌مد» است.
test_assert(strpos($pricing, '<h1 class="hci-page-title">قیمت فروش چطور حساب شود؟</h1>') !== false && strpos($pricing, 'تنظیمات هی‌مد') !== false, 'عنوان صفحه فارسی و ساده است');
test_assert(preg_match('/۲[۰-۹]? (فروردین|اردیبهشت|خرداد|تیر|مرداد|شهریور|مهر|آبان|آذر|دی|بهمن|اسفند) ۱۴\d\d، ساعت/u', pl_visible_text($sync)) === 1 || preg_match('/(امروز|دیروز|فردا) ساعت/u', pl_visible_text($sync)) === 1, 'تاریخ‌ها شمسی (یا امروز/دیروز/فردا) نمایش داده می‌شوند');
test_assert(preg_match('/(فروردین|اردیبهشت|خرداد|تیر|مرداد|شهریور|مهر|آبان|آذر|دی|بهمن|اسفند) ۱۴\d\d، ساعت/u', preg_replace('/\s+/u', ' ', strip_tags($sync))) === 1, 'جدول تاریخچه تاریخ شمسی کامل دارد');
test_assert(strpos($sync, 'Bad Gateway') === false && strpos($sync, 'cURL') === false && strpos($sync, 'HTTP 502') === false, 'پیام خام خطای فنی هرگز نمایش داده نمی‌شود');

// صفحه‌ی محصولات پلاگین و بازبینی
$entry = static fn (int $id, string $name, string $type = 'simple'): array => array(
    'source_product_id' => $id, 'name' => $name, 'short_description' => 'توضیح کوتاه', 'sku' => 'hmp-' . $id, 'price' => '120000', 'stock_quantity' => 5, 'stock_status' => 'instock',
    'category_names' => array('تینت لب'), 'image_url' => null, 'featured_image' => null, 'images' => array(), 'product_type' => $type, 'is_active' => true,
    'variations' => $type === 'variable' ? array(array('variation_id' => $id * 10 + 1, 'attributes' => array(array('name' => 'رنگ', 'option' => '۱')), 'price' => '130000', 'stock_quantity' => 2, 'stock_status' => 'instock', 'sku' => null)) : array(),
);
set_transient('hci_products_cache', array($entry(21, 'رژ لب'), $entry(22, 'تینت متغیر', 'variable'), $entry(23, 'کرم')), 600);
$wpdb->insert('wp_hci_product_map', array('source_product_id' => 23, 'import_status' => 'partial', 'error_message' => 'بعضی تنوع‌های این محصول ساخته نشد؛ برای همین محصول به فروشگاه شما اضافه نشد. دوباره تلاش کنید.', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
$wpdb->insert('wp_hci_product_map', array('source_product_id' => 21, 'import_status' => 'error', 'error_message' => 'x', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
set_transient('hci_selection_4', array('21' => $entry(21, 'رژ لب'), '22' => $entry(22, 'تینت متغیر', 'variable'), '23' => $entry(23, 'کرم')), 1800);
$_GET = array('page' => 'heymode-client-importer-products');
$grid = pl_render(fn () => HCI_Products::render_grid_page());
$_GET = array('page' => 'heymode-client-importer-review');
$review = pl_render(fn () => HCI_Products::render_review_page());
$_GET = array();
test_assert(strpos($grid, 'hci-grid-form') !== false && strpos($review, 'data-id="21"') !== false, 'صفحه‌ی محصولات و بازبینی واقعاً رندر شدند (نه صفحه‌ی خطا)');
pl_check_page('صفحه محصولات', $grid);
pl_check_page('صفحه بازبینی و وارد کردن', $review);


// ============================================================================
// مرحله ۶ — همه‌ی حالت‌های همه‌ی صفحه‌ها + واژه‌های ممنوع تازه
// ============================================================================
test_section('مرحله ۶ — حالت‌های اتصال، قیمت‌گذاری، پاک‌سازی، بروزرسانی و محصولات');

const PL_FORBIDDEN_FA = array('ویرایشگر کد', 'وب‌هوک', 'وبهوک', 'لحظه‌ای', 'کیف‌پول', 'کیف پول', 'کش', 'دیتابیس', 'منبع', 'حافظه موقت', 'حافظه‌ی موقت', 'API', 'فیزیکی');

function pl_check_state(string $label, string $html): void {
    $text = pl_visible_text($html);
    $bad = array();
    foreach (PL_FORBIDDEN as $word) { if (stripos($text, $word) !== false) { $bad[] = $word; } }
    foreach (PL_FORBIDDEN_FA as $word) { if (preg_match('/(?<![\p{L}\p{M}])' . preg_quote($word, '/') . '(?![\p{L}\p{M}])/u', $text) === 1) { $bad[] = $word; } }
    $plain = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#si', ' ', $html) ?? $html;
    $plain = html_entity_decode(strip_tags($plain), ENT_QUOTES, 'UTF-8');
    $latinDigits = preg_match('/[0-9]/', $plain) === 1;
    test_assert($bad === array() && !$latinDigits && strpos($html, 'dir="rtl"') !== false, "[{$label}] بدون واژه‌ی ممنوع، با ارقام فارسی و راست‌به‌چپ" . ($bad ? ' — پیدا شد: ' . implode('، ', $bad) : '') . ($latinDigits ? ' — رقم لاتین' : ''));
}

function pl_conn_state(string $status): void {
    $GLOBALS['__test_options']['hci_conn_state'] = array('status' => $status, 'checked_at' => time());
    $GLOBALS['__test_options']['hci_conn_last_attempt'] = time();
    $GLOBALS['__test_options']['hci_conn_key'] = 'K';
    $GLOBALS['__test_options']['hci_conn_source_url'] = 'https://wholesale.heymode.ir/?rest_route=/hmw/v1';
}
foreach (array('connected', 'disabled', 'unreachable', 'not_activated') as $st) {
    pl_conn_state($st);
    $_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
    pl_check_state("اتصال: {$st}", pl_render(fn () => HCI_Admin::render_page()));
}
pl_conn_state('connected');
foreach (array('connection' => 'connection_checked', 'pricing' => 'pricing_saved', 'reset' => 'delete_confirm_mismatch') as $tab => $n) {
    $_GET = array('page' => 'heymode-client-importer', 'tab' => $tab, 'hci_notice' => $n);
    pl_check_state("{$tab}: اعلان {$n}", pl_render(fn () => HCI_Admin::render_page()));
}
set_transient('hci_pricing_form_4', array('errors' => array('مبلغ اضافه نمی‌تواند منفی باشد.'), 'raw' => array('fixed_amount' => '-5', 'percent' => '10', 'default_status' => 'draft')), 300);
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing', 'hci_notice' => 'pricing_invalid');
pl_check_state('قیمت‌گذاری: خطای اعتبارسنجی', pl_render(fn () => HCI_Admin::render_page()));
set_transient('hci_reset_result_4', array('rows_cleared' => 12, 'queue_cleared' => 2), 60);
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'reset', 'hci_notice' => 'data_reset');
pl_check_state('پاک‌سازی: نتیجه‌ی شروع دوباره', pl_render(fn () => HCI_Admin::render_page()));
set_transient('hci_reset_result_4', array('deleted_products' => 6, 'deleted_images' => 14), 60);
$_GET['hci_notice'] = 'imported_deleted';
$deletedHtml = pl_render(fn () => HCI_Admin::render_page());
pl_check_state('پاک‌سازی: نتیجه‌ی حذف', $deletedHtml);
test_assert(strpos($deletedHtml, '۶ محصول و ۱۴ عکس پاک شد.') !== false, 'پیام نتیجه‌ی حذف با عددهای واقعی');

// بروزرسانی: همه‌ی حالت‌ها
$now = time();
$okSummary = array('success' => true, 'checked' => 40, 'price_updated' => 3, 'stock_updated' => 2, 'deactivated' => 1, 'errors' => 0);
$stateSets = array(
    'سبز' => array($okSummary, true), 'نارنجی (مشکل)' => array(array('success' => false, 'code' => 'fetch_failed', 'checked' => 0, 'errors' => 1), true),
    'نارنجی (ناقص)' => array(array('success' => true, 'checked' => 9, 'errors' => 3, 'price_updated' => 0, 'stock_updated' => 0, 'deactivated' => 0), true),
    'خاکستری' => array(null, false),
);
foreach ($stateSets as $label => [$summary, $hasCursor]) {
    $GLOBALS['__test_options'] = array_intersect_key($GLOBALS['__test_options'], array_flip(array('hci_conn_state', 'hci_conn_last_attempt', 'hci_conn_key', 'hci_conn_source_url', 'hci_price_fixed_amount', 'hci_price_percent', 'hci_default_post_status')));
    if ($summary !== null) { update_option('hci_last_sync_summary', $summary, false); }
    if ($hasCursor) { update_option('hci_sync_cursor_gmt', gmdate('Y-m-d H:i:s', $now - 3600), false); }
    $_GET = array();
    pl_check_state("بروزرسانی: {$label}", pl_render(fn () => HCI_Sync::render_page()));
}
set_transient('hci_sync_running', time(), 900);
pl_check_state('بروزرسانی: در حال اجرا', pl_render(fn () => HCI_Sync::render_page()));
delete_transient('hci_sync_running');
foreach (array('synced', 'reconciled', 'reconcile_failed') as $n) {
    $_GET = array('hci_notice' => $n);
    pl_check_state("بروزرسانی: اعلان {$n}", pl_render(fn () => HCI_Sync::render_page()));
}
$GLOBALS['__test_options']['hci_conn_state'] = array('status' => 'disabled', 'checked_at' => time());
$_GET = array();
pl_check_state('بروزرسانی: اتصال قطع‌شده توسط هی‌مد', pl_render(fn () => HCI_Sync::render_page()));
pl_conn_state('connected');

// محصولات: اتصال برقرار، نبود اتصال، خطای دریافت
$_GET = array('page' => 'heymode-client-importer-products', 'hci_notice' => 'cache_refreshed');
set_transient('hci_refresh_result_4', array('success' => false, 'message' => 'پاسخ سرور هی‌مد: HTTP 502 raw'), 60);
$failGrid = pl_render(fn () => HCI_Products::render_grid_page());
pl_check_state('محصولات: دریافت دوباره ناموفق', $failGrid);
test_assert(strpos($failGrid, 'HTTP 502') === false, 'پیام خام خطا در صفحه‌ی محصولات نمایش داده نمی‌شود');
$GLOBALS['__test_options']['hci_conn_key'] = '';
unset($GLOBALS['__test_options']['hci_conn_source_url']);
delete_transient('hci_products_cache');
$_GET = array('page' => 'heymode-client-importer-products');
pl_check_state('محصولات: بدون اتصال', pl_render(fn () => HCI_Products::render_grid_page()));


// مرحله ۷ کار ۵: گزینه‌ی تغییر دستی و فهرست مدیریت
test_section('مرحله ۷ — تغییر دستی: تب قیمت‌گذاری و کارت فهرست در صفحه‌ی بروزرسانی');
$GLOBALS['__test_options']['hci_manual_policy'] = 'keep';
foreach (array(1, 2) as $k) {
    $mp = new WC_Product_Simple(); $mp->set_name($k === 1 ? 'محصول دستی اول' : 'محصول دستی دوم'); $mp->set_regular_price('120000'); $mid = $mp->save();
    update_post_meta($mid, '_hci_manual_price_at', time() - 600 * $k);
    if ($k === 2) { update_post_meta($mid, '_hci_manual_stock_at', time()); update_post_meta($mid, '_hci_source_active', 0); update_post_meta($mid, '_hci_source_price', '100000.0000'); }
}
pl_conn_state('connected');
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing');
pl_check_state('قیمت‌گذاری: گزینه‌ی تغییر دستی (انتخاب ۲)', pl_render(fn () => HCI_Admin::render_page()));
$_GET = array();
$manualHtml = pl_render(fn () => HCI_Sync::render_page());
pl_check_state('بروزرسانی: کارت فهرست تغییر دستی', $manualHtml);
test_assert(strpos($manualHtml, 'hci-manual-list') !== false && strpos($manualHtml, 'در هی‌مد دیگر موجود نیست') !== false, 'کارت فهرست و نشان «در هی‌مد دیگر موجود نیست» رندر شد');
foreach (array('manual_returned', 'manual_failed', 'manual_none') as $n) {
    set_transient('hci_manual_result_4', array('returned' => 2, 'price_updated' => 1, 'stock_updated' => 0, 'code' => 'fetch_failed'), 60);
    $_GET = array('hci_notice' => $n);
    pl_check_state("بروزرسانی: اعلان {$n}", pl_render(fn () => HCI_Sync::render_page()));
}
$GLOBALS['__test_options']['hci_manual_policy'] = 'overwrite';


// مرحله ۸: صفحه‌ی آموزش و نوار آموزش چهارقدمی
test_section('مرحله ۸ — صفحه‌ی آموزش و متن‌های تازه');
pl_conn_state('connected');
$GLOBALS['__test_options']['hci_manual_policy'] = 'overwrite';
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'guide');
$guideHtml = pl_render(fn () => HCI_Admin::render_page());
pl_check_state('آموزش (همه‌ی درس‌ها)', $guideHtml);
pl_check_page('آموزش', $guideHtml);
foreach (array('disabled', 'unreachable', 'not_activated') as $st) {
    pl_conn_state($st);
    pl_check_state("آموزش: اتصال {$st}", pl_render(fn () => HCI_Admin::render_page()));
}
pl_conn_state('connected');
$GLOBALS['__test_user_meta'] = array();
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing');
$tourHtml = pl_render(fn () => HCI_Admin::render_page());
pl_check_state('قیمت‌گذاری با نوار آموزش چهارقدمی و لینک آموزش', $tourHtml);
test_assert(strpos($tourHtml, 'hci-tour') !== false && strpos($tourHtml, 'hci-guide-link') !== false, 'نوار و لینک آموزش رندر شد');
// واژه‌های فنی که ممکن است در آموزش بیایند
$gText = pl_visible_text($guideHtml);
foreach (array('import', 'draft', 'sync', 'cursor', 'cron', 'sku', 'variation', 'webhook', 'ajax', 'json', 'plugin', 'woocommerce', 'transient', 'nonce', 'html', 'wp-', 'rest') as $w) {
    test_assert(stripos($gText, $w) === false, "آموزش: واژه‌ی لاتین فنی «{$w}» نیست");
}
foreach (array('اسکریپت', 'کوکی', 'دیتابیس', 'کلاس', 'تابع', 'پلاگین', 'ایندکس', 'کد خطا', 'لاگ') as $w) {
    test_assert(strpos($gText, $w) === false, "آموزش: واژه‌ی فنی فارسی «{$w}» نیست");
}

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);

// ============================================================================
// مرحله ۸.۱ — لحن مؤدبانه در کل کد رابط (کد منبع، نه فقط صفحه‌های رندرشده)
// ============================================================================
test_section('مرحله ۸.۱ — عبارت‌های نامؤدبانه در هیچ فایل رابط کاربری نیست');
$rude_files = array_merge(glob(dirname(__DIR__) . '/heymode-client-importer/includes/*.php') ?: array(), glob(dirname(__DIR__) . '/heymode-client-importer/assets/js/*.js') ?: array());
foreach ($rude_files as $f) {
    $found = pl_rude_found((string) file_get_contents($f));
    test_assert($found === array(), basename($f) . ' بدون عبارت نامؤدبانه' . ($found ? ' — پیدا شد: ' . implode('، ', $found) : ''));
}
test_assert(pl_rude_found('این صفحه را نمیفهمید؟') !== array(), 'تشخیص املای بدون نیم‌فاصله کار می‌کند');
test_assert(pl_rude_found('برای راهنمایی، آموزش این بخش را ببینید') === array(), 'جمله‌ی مؤدبانه‌ی تازه ایراد نمی‌گیرد');
