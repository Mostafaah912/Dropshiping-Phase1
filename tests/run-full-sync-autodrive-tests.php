<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/hmw-sync-harness.php';

echo "HeyMode Wholesale — Full Sync خودکار بدون صفحه‌ی ادمین (PHP " . PHP_VERSION . ")\n";

const AD_PRODUCTS = 3000;

function ad_state(): array { return HMW_Sync::get_state(); }

// ---------------------------------------------------------------------------
test_section('۱) ۳۰۰۰ محصول، صفر ترافیک، بدون صفحه‌ی ادمین: Loopback به‌تنهایی تا پایان می‌رود');
$w = hmw_h_reset(AD_PRODUCTS);
$start = HMW_Sync::start_full_sync('manual');
test_assert(!empty($start['success']), 'Full Sync شروع شد');
HMW_Sync::continue_chain();
$cron_runs = 0; // عمداً WP-Cron را اجرا نمی‌کنیم (هیچ بازدیدکننده‌ای نیست)
$delivered = hmw_h_pump();
$st = ad_state();
test_assert($st['status'] === 'success', 'وضعیت success شد (فقط با Loopback)');
test_assert($delivered > 20, "چند Tick متوالی از زنجیره‌ی Loopback اجرا شد ({$delivered})");
test_assert((int) $st['products_fetched'] === hmw_h_expected_records(AD_PRODUCTS), 'همه‌ی محصولات و تنوع‌ها دریافت شد: ' . $st['products_fetched']);
test_assert((int) $w->get_var('SELECT COUNT(*) FROM wp_hmw_products WHERE is_active = 1') === hmw_h_expected_records(AD_PRODUCTS), 'همه‌ی رکوردها در جدول فعال‌اند');
$logs = hmw_h_log_rows();
test_assert(count($logs) === 1 && $logs[0]['status'] === 'success' && !empty($logs[0]['finished_at']), 'فقط یک ردیف لاگ با تاریخ پایان');
test_assert(wp_next_scheduled('hmw_full_continue') === false, 'رویداد ادامه‌ی WP-Cron بعد از پایان پاک شد');
test_assert(HMW_Sync::loopback_status()['failed'] === false, 'Loopback سالم گزارش می‌شود');

// ---------------------------------------------------------------------------
test_section('۲) اگر Loopback شکست بخورد، WP-Cron پشتیبان ادامه می‌دهد');
$w = hmw_h_reset(AD_PRODUCTS);
$GLOBALS['__net_drop'] = true; // درخواست‌ها هرگز نمی‌رسند
HMW_Sync::start_full_sync('manual');
HMW_Sync::continue_chain();
test_assert(wp_next_scheduled('hmw_full_continue') !== false, 'پشتیبان WP-Cron زمان‌بندی شد');
$guard = 0;
while (ad_state()['status'] === 'running' && $guard++ < 1000) {
    hmw_h_run_cron();
}
test_assert(ad_state()['status'] === 'success' && (int) ad_state()['products_fetched'] === hmw_h_expected_records(AD_PRODUCTS), 'با WP-Cron به‌تنهایی کامل شد');
test_assert($GLOBALS['__net_sent'] > 0, 'تلاش Loopback انجام شده بود');

$w = hmw_h_reset(300);
$GLOBALS['__net_drop'] = true;
HMW_Sync::set_now_for_tests(1_800_000_000);
HMW_Sync::start_full_sync('manual');
HMW_Sync::continue_chain();
test_assert(HMW_Sync::loopback_status()['failed'] === false, 'بلافاصله بعد از ارسال هنوز خراب فرض نمی‌شود');
HMW_Sync::set_now_for_tests(1_800_000_000 + 100);
test_assert(HMW_Sync::loopback_status()['failed'] === true, 'درخواست بی‌پاسخ بیش از ۹۰ ثانیه ⇒ Loopback خراب ثبت می‌شود');
$GLOBALS['__net_drop'] = false;
HMW_Sync::dispatch_loopback();
hmw_h_pump(1);
test_assert(HMW_Sync::loopback_status()['failed'] === false, 'با رسیدن یک درخواست، وضعیت خراب پاک می‌شود');
$w = hmw_h_reset(300);
$GLOBALS['__net_error'] = true; // WP_Error هنگام ارسال (مثلاً بلاک‌شدن DNS)
test_assert(HMW_Sync::dispatch_loopback() === false && HMW_Sync::loopback_status()['failed'] === true, 'خطای ارسال فوراً خراب ثبت می‌شود');
HMW_Sync::set_now_for_tests(null);

// ---------------------------------------------------------------------------
test_section('۳) دو Tick هم‌زمان اجرا نمی‌شوند (قفل)');
$w = hmw_h_reset(AD_PRODUCTS);
HMW_Sync::start_full_sync('manual');
set_transient('hmw_sync_lock', time(), 90); // Tick دیگری در حال اجراست
$before = ad_state();
$calls_before = $GLOBALS['__src_calls'];
$r = HMW_Sync::tick_full();
test_assert(!empty($r['busy']) && $GLOBALS['__src_calls'] === $calls_before, 'Tick دوم busy برگشت و هیچ درخواستی به مبدا نزد');
$net_before = $GLOBALS['__net_sent'];
$d = HMW_Sync::drive('loopback');
test_assert($d['ran'] === false && $GLOBALS['__net_sent'] === $net_before, 'Tick رد‌شده Loopback تازه نمی‌سازد (زنجیره‌ی تکراری نمی‌شود)');
test_assert(ad_state()['page'] === $before['page'], 'وضعیت دست نخورد');
delete_transient('hmw_sync_lock');
$r = HMW_Sync::tick_full();
test_assert(empty($r['busy']) && ad_state()['page'] > $before['page'], 'بعد از آزاد شدن قفل Tick اجرا می‌شود');
test_assert(get_transient('hmw_sync_lock') === false, 'قفل بعد از Tick آزاد شد');

// ---------------------------------------------------------------------------
test_section('۷) توکن Loopback اشتباه یا منقضی رد می‌شود');
$w = hmw_h_reset(AD_PRODUCTS);
HMW_Sync::start_full_sync('manual');
$now = 1_800_000_000;
$good = HMW_Sync::make_token($now);
test_assert(HMW_Sync::verify_token($good, $now + 5), 'توکن درست و تازه پذیرفته می‌شود');
test_assert(!HMW_Sync::verify_token($good, $now + 121), 'توکن منقضی (بیش از ۱۲۰ ثانیه) رد می‌شود');
test_assert(!HMW_Sync::verify_token($good, $now - 100), 'توکن از آینده رد می‌شود');
[$ts, $sig] = explode('.', $good);
test_assert(!HMW_Sync::verify_token($ts . '.' . str_repeat('0', 64), $now), 'امضای اشتباه رد می‌شود');
test_assert(!HMW_Sync::verify_token(($ts + 1) . '.' . $sig, $now + 1), 'تغییر زمان داخل توکن امضا را باطل می‌کند');
test_assert(!HMW_Sync::verify_token('', $now) && !HMW_Sync::verify_token('abc', $now) && !HMW_Sync::verify_token($ts . '.' . strtoupper($sig), $now), 'توکن خالی/خراب رد می‌شود');
$page_before = ad_state()['page'];
$calls = $GLOBALS['__src_calls'];
$res = HMW_Sync::handle_kick_request('forged.token');
test_assert($res['accepted'] === false && $GLOBALS['__src_calls'] === $calls && ad_state()['page'] === $page_before, 'درخواست با توکن اشتباه هیچ Tickی اجرا نمی‌کند');
test_assert(get_option('hmw_loopback_ok_at', 0) === 0, 'درخواست جعلی به‌عنوان «Loopback سالم» ثبت نشد');
$res = HMW_Sync::handle_kick_request(HMW_Sync::make_token());
test_assert($res['accepted'] === true && ad_state()['page'] > $page_before, 'درخواست با توکن درست Tick را اجرا می‌کند');

// ---------------------------------------------------------------------------
test_section('بودجه‌ی زمانی تطبیقی و پیشرفت تضمینی');
HMW_Sync::set_time_budget_for_tests(null);
$b = HMW_Sync::time_budget_ms();
test_assert($b >= 8000 && $b <= 25000, "بودجه‌ی زمانی در بازه‌ی ۸ تا ۲۵ ثانیه است ({$b})");
$w = hmw_h_reset(AD_PRODUCTS, 0); // حتی با بودجه‌ی صفر هر Tick دست‌کم یک صفحه جلو می‌رود
HMW_Sync::start_full_sync('manual');
$p0 = ad_state()['page'];
HMW_Sync::tick_full();
test_assert(ad_state()['page'] === $p0 + 1, 'با بودجه‌ی صفر هم دقیقاً یک صفحه پیش رفت (حلقه‌ی بی‌پیشرفت ندارد)');

// ---------------------------------------------------------------------------
test_section('۲-الف) راه‌انداز دوم از دل درخواست‌های واقعی (مشتری، بازدید، ادمین)');
$w = hmw_h_reset(AD_PRODUCTS);
HMW_Sync::start_full_sync('manual');
$t0 = (int) ad_state()['last_tick_at'];
HMW_Sync::set_now_for_tests($t0 + 30);
HMW_Sync::reset_request_flags_for_tests();
$sent = $GLOBALS['__net_sent'];
test_assert(HMW_Sync::maybe_kick() === false && $GLOBALS['__net_sent'] === $sent, 'آخرین حرکت ۳۰ ثانیه پیش ⇒ کاری نمی‌کند');
HMW_Sync::set_now_for_tests($t0 + 90);
HMW_Sync::reset_request_flags_for_tests();
test_assert(HMW_Sync::maybe_kick() === true && $GLOBALS['__net_sent'] === $sent + 1, 'آخرین حرکت ۹۰ ثانیه پیش ⇒ دقیقاً یک Loopback');
test_assert(ad_state()['page'] === 1, 'خودِ درخواست اصلی Tick اجرا نکرد (پاسخ کند نمی‌شود)');
HMW_Sync::reset_request_flags_for_tests();
test_assert(HMW_Sync::maybe_kick() === false && $GLOBALS['__net_sent'] === $sent + 1, 'درخواست بعدیِ کمتر از ۳۰ ثانیه، Loopback تکراری نمی‌سازد');
hmw_h_pump(); // Loopback می‌رسد و زنجیره تا پایان می‌رود
test_assert(ad_state()['status'] === 'success', 'Full Sync بدون صفحه‌ی ادمین و فقط با یک درخواست مشتری کامل شد');

$w = hmw_h_reset(AD_PRODUCTS);
HMW_Sync::start_full_sync('manual');
HMW_Sync::set_now_for_tests((int) ad_state()['last_tick_at'] + 500);
$_REQUEST['action'] = 'hmw_full_kick';
HMW_Sync::reset_request_flags_for_tests();
test_assert(HMW_Sync::maybe_kick() === false, 'خودِ درخواست راه‌انداز، راه‌انداز تازه نمی‌سازد');
unset($_REQUEST['action']);

$w = hmw_h_reset(AD_PRODUCTS);
HMW_Sync::set_now_for_tests((new DateTimeImmutable('2026-10-27 03:00:00', new DateTimeZone('Asia/Tehran')))->getTimestamp()); // قبل از ۰۴:۰۰ تهران
test_assert((function () { HMW_Sync::reset_request_flags_for_tests(); return HMW_Sync::maybe_kick(); })() === false, 'وقتی Full Sync در حال اجرا نیست هیچ کاری نمی‌شود');

// Loopback خراب + میزبان با fastcgi_finish_request: خودِ Tick بعد از ارسال پاسخ اجرا می‌شود
$GLOBALS['__fcgi_calls'] = 0;
if (!function_exists('fastcgi_finish_request')) {
    function fastcgi_finish_request(): bool { $GLOBALS['__fcgi_calls']++; return true; }
}
$w = hmw_h_reset(AD_PRODUCTS);
$GLOBALS['__net_error'] = true;
HMW_Sync::start_full_sync('manual');
HMW_Sync::dispatch_loopback(); // خراب ثبت می‌شود
$t0 = (int) ad_state()['last_tick_at'];
HMW_Sync::set_now_for_tests($t0 + 200);
HMW_Sync::reset_request_flags_for_tests();
$p0 = ad_state()['page'];
test_assert(HMW_Sync::maybe_kick() === true && $GLOBALS['__fcgi_calls'] === 1, 'ابتدا پاسخ کامل ارسال می‌شود (fastcgi_finish_request)');
test_assert(ad_state()['page'] > $p0, 'سپس یک Tick اجرا شد');
HMW_Sync::set_now_for_tests(null);

function ad_tehran_ts(string $local): int {
    return (new DateTimeImmutable($local, new DateTimeZone('Asia/Tehran')))->getTimestamp();
}

// ---------------------------------------------------------------------------
test_section('۴) running با last_tick_at قدیمی‌تر از ۱۰ دقیقه: از Checkpoint ادامه می‌دهد، از اول نه');
$w = hmw_h_reset(AD_PRODUCTS);
$base = 1_800_000_000;
HMW_Sync::set_now_for_tests($base);
HMW_Sync::start_full_sync('manual');
for ($i = 0; $i < 6; $i++) { HMW_Sync::tick_full(); }
$before = ad_state();
test_assert($before['page'] === 7 && $before['products_fetched'] === 600, 'مقدمه: Checkpoint روی صفحه‌ی ۷ است');
set_transient('hmw_sync_lock', $base, 90); // Tick قبلی وسط کار مرده و قفل مانده
HMW_Sync::set_now_for_tests($base + 11 * 60);
test_assert(HMW_Sync::is_stale(ad_state()), 'بعد از ۱۱ دقیقه بی‌حرکتی «گیرکرده» تشخیص داده می‌شود');
$d = HMW_Sync::drive('loopback');
$after = ad_state();
test_assert($d['ran'] === true, 'قفل مانده آزاد شد و Tick اجرا شد');
test_assert($after['run_uuid'] === $before['run_uuid'] && (int) $after['log_id'] === (int) $before['log_id'], 'همان اجرا ادامه یافت (اجرای تازه ساخته نشد)');
test_assert($after['page'] === 8 && $after['products_fetched'] === 700, 'از صفحه‌ی ۷ ادامه یافت، نه از صفحه‌ی ۱');
test_assert(count(hmw_h_log_rows()) === 1, 'ردیف لاگ تکراری نشد');
test_assert(strpos((string) hmw_h_log_rows()[0]['error_summary'], 'ادامه پیدا کرد چون متوقف مانده بود') !== false, 'یک خط در لاگ همان ردیف: «ادامه پیدا کرد چون متوقف مانده بود»');
test_assert((int) hmw_h_log_rows()[0]['errors_count'] === 0, 'این یادداشت خطا حساب نمی‌شود');
hmw_h_pump();
test_assert(ad_state()['status'] === 'success' && (int) ad_state()['products_fetched'] === hmw_h_expected_records(AD_PRODUCTS), 'تا پایان کامل شد و هیچ رکوردی دوبار شمرده نشد');
$HMW_stale_not = (function () use ($base) {
    HMW_Sync::set_now_for_tests($base);
    return HMW_Sync::is_stale(array('status' => 'running', 'last_tick_at' => $base - 599)) === false
        && HMW_Sync::is_stale(array('status' => 'running', 'last_tick_at' => $base - 601)) === true
        && HMW_Sync::is_stale(array('status' => 'success', 'last_tick_at' => 1)) === false;
})();
test_assert($HMW_stale_not, 'مرز ۱۰ دقیقه و وضعیت غیر running درست است');

// ---------------------------------------------------------------------------
test_section('۵) اجرای بیش از ۶ ساعت بسته می‌شود؛ ردیف قدیمیِ گیرکرده در لاگ هم بسته می‌شود');
$w = hmw_h_reset(AD_PRODUCTS);
HMW_Sync::set_now_for_tests($base);
HMW_Sync::start_full_sync('manual');
HMW_Sync::tick_full();
$old_uuid = ad_state()['run_uuid'];
HMW_Sync::set_now_for_tests($base + 6 * 3600 + 60); // هنوز هر دقیقه حرکت داشته، ولی ۶ ساعت و یک دقیقه گذشته
$st = ad_state(); $st['last_tick_at'] = $base + 6 * 3600; update_option('hmw_full_sync_state', $st, false);
HMW_Sync::drive('loopback');
$rows = hmw_h_log_rows();
test_assert(count($rows) === 2, 'اجرای قدیمی بسته شد و اجرای تازه ردیف خودش را گرفت (هر اجرا یک ردیف)');
test_assert($rows[0]['status'] === 'incomplete' && !empty($rows[0]['finished_at']) && $rows[0]['run_uuid'] === $old_uuid, 'ردیف قدیمی با وضعیت «ناتمام» و تاریخ پایان بسته شد');
test_assert(strpos((string) $rows[0]['error_summary'], '۶ ساعت') !== false, 'پیام ساده‌ی فارسی برای بسته‌شدن ثبت شد');
test_assert($rows[1]['status'] === 'running' && ad_state()['run_uuid'] === $rows[1]['run_uuid'] && $rows[1]['run_uuid'] !== $old_uuid, 'اجرای تازه شروع شد');
test_assert(wp_next_scheduled('hmw_full_continue') !== false, 'اجرای تازه هم ادامه‌ی خودکار دارد');

$w = hmw_h_reset(300);
HMW_Sync::set_now_for_tests($base);
$two_days_ago = gmdate('Y-m-d H:i:s', $base - 2 * 86400);
$two_min_ago = gmdate('Y-m-d H:i:s', $base - 120);
foreach (array(array('old-orphan', $two_days_ago), array('fresh-run', $two_min_ago)) as [$u, $at]) {
    $w->insert('wp_hmw_sync_logs', array('run_uuid' => $u, 'sync_type' => 'full', 'trigger_type' => 'cron', 'status' => 'running', 'started_at' => $at, 'created_at' => $at, 'products_fetched' => 2936));
}
update_option('hmw_full_sync_state', array('status' => 'success'), false);
test_assert(HMW_Sync::close_orphan_logs() === 1, 'فقط ردیف قدیمیِ بدون اجرای فعال بسته شد');
$byu = array(); foreach (hmw_h_log_rows() as $r) { $byu[$r['run_uuid']] = $r; }
test_assert($byu['old-orphan']['status'] === 'incomplete' && !empty($byu['old-orphan']['finished_at']), 'ردیف گیرکرده «ناتمام» با تاریخ پایان شد');
test_assert($byu['fresh-run']['status'] === 'running', 'ردیف تازه (کمتر از ۱۰ دقیقه) دست نخورد');
update_option('hmw_full_sync_state', array('status' => 'running', 'run_uuid' => 'fresh-run', 'started_ts' => $base - 120, 'last_tick_at' => $base - 10), false);
$w->insert('wp_hmw_sync_logs', array('run_uuid' => 'active-old', 'sync_type' => 'full', 'trigger_type' => 'cron', 'status' => 'running', 'started_at' => $two_days_ago, 'created_at' => $two_days_ago));
update_option('hmw_full_sync_state', array('status' => 'running', 'run_uuid' => 'active-old', 'started_ts' => $base - 120, 'last_tick_at' => $base - 10), false);
HMW_Sync::close_orphan_logs();
$byu = array(); foreach (hmw_h_log_rows() as $r) { $byu[$r['run_uuid']] = $r; }
test_assert($byu['active-old']['status'] === 'running', 'ردیف اجرای فعال هیچ‌وقت به‌عنوان رهاشده بسته نمی‌شود');
update_option('hmw_full_sync_state', array('status' => 'success'), false);
HMW_Sync::set_now_for_tests($base + 11 * 60);
test_assert(HMW_Sync::close_orphan_logs() === 2 && count(hmw_h_log_rows()) === 3, 'وقتی اجرا فعال نیست و ۱۰ دقیقه گذشته، ردیف‌های رهاشده بسته می‌شوند و ردیف اضافه ساخته نمی‌شود');

// ---------------------------------------------------------------------------
test_section('۶) شروع از دست‌رفته‌ی ۰۴:۰۰: اولین درخواست بعد از ۰۴:۰۰ شروع می‌کند، در یک روز دوبار نه');
$w = hmw_h_reset(300);
update_option('hmw_full_sync_state', array('status' => 'success'), false);
update_option('hmw_full_start_day', '2026-10-26', true); // دیروز شروع شده
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-27 03:59:00'));
HMW_Sync::reset_request_flags_for_tests();
test_assert(HMW_Sync::maybe_kick() === false && HMW_Sync::due_for_autostart() === false, 'قبل از ۰۴:۰۰ تهران شروع نمی‌شود');
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-27 04:00:00'));
test_assert(HMW_Sync::due_for_autostart() === true, 'درست ساعت ۰۴:۰۰ سررسید است');
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-27 04:20:00')); // WP-Cron ساعت ۰۴:۰۰ اجرا نشده
HMW_Sync::reset_request_flags_for_tests();
$GLOBALS['__net_error'] = false;
test_assert(HMW_Sync::maybe_kick() === true, 'اولین درخواست بعد از ۰۴:۰۰ راه‌انداز را فرستاد');
hmw_h_pump();
$rows = hmw_h_log_rows();
test_assert(ad_state()['status'] === 'success' && count($rows) === 1 && $rows[0]['trigger_type'] === 'system', 'Full Sync بدون WP-Cron شروع شد و تمام شد');
test_assert(get_option('hmw_full_start_day') === '2026-10-27', 'روز شروع (به وقت تهران) ثبت شد');
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-27 05:30:00'));
HMW_Sync::reset_request_flags_for_tests();
$sent = $GLOBALS['__net_sent'];
test_assert(HMW_Sync::maybe_kick() === false && HMW_Sync::due_for_autostart() === false, 'همان روز دوباره شروع نمی‌شود');
HMW_Sync::cron_full(); // WP-Cron دیرهنگام هم برسد
test_assert(count(hmw_h_log_rows()) === 1 && $GLOBALS['__net_sent'] === $sent, 'WP-Cron دیرهنگام هم دومین اجرای همان روز را شروع نمی‌کند');
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-28 04:01:00'));
test_assert(HMW_Sync::due_for_autostart() === true, 'فردا دوباره سررسید است');

// شروع عادی با WP-Cron ساعت ۰۴:۰۰ و بعد درخواست‌ها: فقط یک اجرا
$w = hmw_h_reset(300);
update_option('hmw_full_sync_state', array('status' => 'success'), false);
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-27 04:00:05'));
HMW_Sync::cron_full();
hmw_h_pump();
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-27 04:30:00'));
HMW_Sync::reset_request_flags_for_tests();
HMW_Sync::maybe_kick(); hmw_h_pump();
test_assert(count(hmw_h_log_rows()) === 1 && ad_state()['status'] === 'success', 'اگر WP-Cron به‌موقع اجرا شد، درخواست‌ها دومین اجرا را شروع نمی‌کنند');

// شروع دستی قبل از ۰۴:۰۰ اجرای ساعت ۰۴:۰۰ را حذف نمی‌کند
$w = hmw_h_reset(300);
update_option('hmw_full_sync_state', array('status' => 'success'), false);
HMW_Sync::set_now_for_tests(ad_tehran_ts('2026-10-27 02:00:00'));
HMW_Sync::start_full_sync('manual');
test_assert(get_option('hmw_full_start_day', '') === '', 'شروع دستیِ قبل از ۰۴:۰۰ «اجرای امروز» حساب نمی‌شود');
HMW_Sync::set_now_for_tests(null);

echo "\n=== جمع‌بندی ===\n";
echo "PASS: {$GLOBALS['__test_passes']}\n";
echo "FAIL: {$GLOBALS['__test_failures']}\n";

exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
