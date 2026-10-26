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

// ---------------------------------------------------------------------------
test_section('۴ و ۹) جعبه‌ی وضعیت در صفحه‌ی ادمین: متن ساده، ارقام فارسی، RTL، هشدار و دکمه‌ی «ادامه بده»');
const AD_FORBIDDEN = array('Import', 'Draft', 'Cursor', 'Transient', 'UTC', 'API', 'Cron', 'WP-CLI', 'Sync', 'Retry', 'SKU', 'Variation', 'Snapshot', 'Loopback', 'Tick', 'Action Scheduler', 'Rate Limit', 'HTML', 'README');
const AD_RUDE = array('نمی‌فهمید', 'نمی‌دانید', 'نمی‌دانی', 'نمی‌فهمی', 'نفهمیدید', 'اشتباه کردید', 'اشتباه کردی', 'اشتباه زدید', 'بلد نیستید', 'بلد نیستی', 'غلط وارد', 'غلط زدید', 'درست وارد کنید', 'درست وارد کن', 'بی‌سواد', 'نادان', 'خراب کردید', 'مقصر شما');
function ad_visible(string $html): string {
    $t = preg_replace('#<input\b[^>]*>#i', ' ', $html) ?? $html;
    $t = str_replace('(Cron Job)', '(وظیفه‌ی زمان‌بندی‌شده)', $t); // تنها عبارت انگلیسیِ خواسته‌شده در متن توصیه
    return html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8');
}
function ad_plain_ok(string $label, string $html): void {
    $text = ad_visible($html);
    $bad = array_filter(AD_FORBIDDEN, static fn (string $w): bool => stripos($text, $w) !== false);
    test_assert($bad === array(), "[$label] بدون اصطلاح فنی" . ($bad ? ': ' . implode('، ', $bad) : ''));
    $flat = str_replace("\u{200C}", '', $text);
    $rude = array_filter(AD_RUDE, static fn (string $p): bool => mb_strpos($flat, str_replace("\u{200C}", '', $p)) !== false);
    test_assert($rude === array(), "[$label] بدون عبارت نامؤدبانه");
    test_assert(preg_match('/[0-9]/', $text) === 0, "[$label] همه‌ی ارقام فارسی‌اند");
    test_assert(strpos($html, 'dir="rtl"') !== false, "[$label] راست‌به‌چپ است");
}

$GLOBALS['__test_home_url'] = 'https://wholesale.heymode.ir';
$w = hmw_h_reset(AD_PRODUCTS);
$base = 1_800_000_000;
HMW_Sync::set_now_for_tests($base);
HMW_Sync::start_full_sync('manual');
HMW_Sync::tick_full();
$run = ad_state();

HMW_Sync::set_now_for_tests($base + 30);
$html = HMW_Admin::render_full_sync_status($run, $base + 86400);
test_assert(strpos($html, 'چند ثانیه پیش') !== false && strpos($html, 'بروزرسانی در حال انجام است و خودش ادامه پیدا می‌کند. لازم نیست این صفحه باز بماند.') !== false, 'آخرین حرکت کمتر از ۲ دقیقه: پیام «لازم نیست این صفحه باز بماند»');
test_assert(strpos($html, 'ادامه بده') === false, 'دکمه‌ی «ادامه بده» در حالت عادی نیست');
test_assert(strpos($html, 'در حال اجرا') !== false && strpos($html, 'پیشرفت تقریبی') !== false, 'وضعیت و پیشرفت تقریبی نشان داده می‌شود');
ad_plain_ok('در حال انجام', $html);

HMW_Sync::set_now_for_tests($base + 180);
$html = HMW_Admin::render_full_sync_status($run, 0);
test_assert(strpos($html, '<span id="hmw-last-tick">۳ دقیقه پیش</span>') !== false, '«آخرین حرکت: ۳ دقیقه پیش» با رقم فارسی');
test_assert(strpos($html, 'ادامه بده') === false && strpos($html, 'متوقف مانده') === false, 'بین ۲ تا ۱۰ دقیقه هشدار نیست');
ad_plain_ok('کمی کند', $html);

HMW_Sync::set_now_for_tests($base + 11 * 60);
$html = HMW_Admin::render_full_sync_status($run, 0);
test_assert(strpos($html, 'بروزرسانی خودکار مدتی است متوقف مانده') !== false, 'بیش از ۱۰ دقیقه: هشدار ملایم');
test_assert(strpos($html, '>ادامه بده</button>') !== false && strpos($html, 'value="hmw_resume_full_sync"') !== false, 'دکمه‌ی «ادامه بده» با نانس');
test_assert(strpos($html, 'بروزرسانی در حال انجام است و خودش') === false, 'پیام اطمینان‌بخش با هشدار هم‌زمان نیست');
test_assert(strpos($html, '<span id="hmw-last-tick">۱۱ دقیقه پیش</span>') !== false, 'آخرین حرکت: ۱۱ دقیقه پیش');
ad_plain_ok('گیرکرده', $html);

// توصیه‌ی Cron Job
test_assert(strpos($html, 'Cron Job') === false, 'وقتی Loopback سالم است توصیه‌ی Cron Job نیست');
$GLOBALS['__net_error'] = true;
HMW_Sync::dispatch_loopback();
$html = HMW_Admin::render_full_sync_status($run, 0);
test_assert(strpos($html, 'برای اطمینان بیشتر، در هاست یک وظیفه‌ی زمان‌بندی‌شده (Cron Job) هر ۱ دقیقه بسازید.') !== false, 'Loopback خراب ⇒ توصیه‌ی ساده نشان داده می‌شود');
test_assert(strpos($html, 'value="wget -q -O - &quot;https://wholesale.heymode.ir/wp-cron.php?doing_wp_cron&quot; &gt;/dev/null 2&gt;&amp;1"') !== false, 'دستور آماده با آدرس خودِ سایت داخل کادر قابل‌کپی است');
test_assert(strpos($html, 'readonly') !== false && strpos($html, 'navigator.clipboard') !== false, 'کادر فقط‌خواندنی با دکمه‌ی کپی');
ad_plain_ok('توصیه‌ی Cron Job', $html);

// وضعیت‌های دیگر
foreach (array('success', 'error', 'cancelled', 'incomplete', 'idle') as $st) {
    $h = HMW_Admin::render_full_sync_status(array('status' => $st, 'last_tick_at' => $base), 0);
    ad_plain_ok('وضعیت ' . $st, $h);
}
test_assert(HMW_Sync::status_label('incomplete') === 'ناتمام' && HMW_Sync::status_label('running') === 'در حال اجرا', 'برچسب‌های فارسی وضعیت');

// polling فقط وقتی صفحه دیده می‌شود
$admin_src = (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-admin.php');
test_assert(strpos($admin_src, "document.visibilityState !== 'visible'") !== false && strpos($admin_src, "addEventListener('visibilitychange'") !== false, 'Polling فقط وقتی صفحه دیده می‌شود کار می‌کند');
test_assert(strpos($admin_src, 'hmw_full_tick') !== false, 'Polling برای نمایش و سرعت همچنان هست');

// ابزارها
test_assert(HMW_Sync::relative_fa(3) === 'چند ثانیه پیش' && HMW_Sync::relative_fa(180) === '۳ دقیقه پیش' && HMW_Sync::relative_fa(7300) === '۲ ساعت پیش' && HMW_Sync::relative_fa(3 * 86400) === '۳ روز پیش', 'زمان نسبی با ارقام فارسی');
test_assert(HMW_Sync::progress_percent(array('status' => 'running', 'phase' => 'products', 'page' => 16, 'total_pages' => 30)) === 25, 'پیشرفت فاز محصولات (نیمه‌ی اول)');
test_assert(HMW_Sync::progress_percent(array('status' => 'running', 'phase' => 'variations', 'variation_parent_index' => 60, 'variation_parent_total' => 120)) === 75, 'پیشرفت فاز تنوع‌ها (نیمه‌ی دوم)');
test_assert(HMW_Sync::progress_percent(array('status' => 'success')) === 100 && HMW_Sync::progress_percent(array('status' => 'idle')) === 0, 'پایان ۱۰۰ و بیکار ۰');

// دکمه‌ی «ادامه بده»
$w = hmw_h_reset(AD_PRODUCTS);
HMW_Sync::set_now_for_tests($base);
HMW_Sync::start_full_sync('manual');
HMW_Sync::tick_full();
set_transient('hmw_sync_lock', $base, 90);
set_transient('hmw_kick_guard', $base, 30);
HMW_Sync::set_now_for_tests($base + 15 * 60);
$GLOBALS['__net_error'] = false;
$p0 = ad_state()['page'];
HMW_Sync::resume_now();
test_assert(ad_state()['page'] === $p0 + 1, '«ادامه بده» یک Tick اجرا کرد (قفل مانده هم مانع نشد)');
test_assert(get_transient('hmw_kick_guard') === false && $GLOBALS['__net_queue'] !== array() && wp_next_scheduled('hmw_full_continue') !== false, 'راه‌اندازهای خودکار دوباره فعال شدند');
hmw_h_pump();
test_assert(ad_state()['status'] === 'success', 'بعد از «ادامه بده» بدون صفحه‌ی ادمین تا پایان رفت');
HMW_Sync::set_now_for_tests(null);

// DISABLE_WP_CRON و نبودنِ کرون دیده‌شده
$w = hmw_h_reset(300);
$GLOBALS['__net_error'] = false;
HMW_Sync::set_now_for_tests($base);
test_assert(strpos(HMW_Admin::render_full_sync_status(array('status' => 'idle'), 0), 'Cron Job') === false, 'بدون DISABLE_WP_CRON و با Loopback سالم توصیه نیست');
define('DISABLE_WP_CRON', true);
test_assert(strpos(HMW_Admin::render_full_sync_status(array('status' => 'idle'), 0), 'Cron Job') !== false, 'DISABLE_WP_CRON و بدون کرون دیده‌شده ⇒ توصیه');
HMW_Sync::cron_full_continue(); // یعنی یک کرون واقعی ما را اجرا کرده
test_assert(strpos(HMW_Admin::render_full_sync_status(array('status' => 'idle'), 0), 'Cron Job') === false, 'اگر کرون واقعی دیده شد توصیه برداشته می‌شود');
HMW_Sync::set_now_for_tests(null);

// ---------------------------------------------------------------------------
test_section('۸ و ۵) health مقدار stale و پیشرفت را درست می‌دهد؛ Delta وسط Full Sync سازگار است');
function ad_health(): array {
    return HMW_REST_API::health(new WP_REST_Request())->get_data()['data'];
}
$w = hmw_h_reset(AD_PRODUCTS);
$base = 1_800_000_000;
HMW_Sync::set_now_for_tests($base);
$h = ad_health();
test_assert($h['full_sync_status'] === 'idle' && $h['stale'] === false && $h['progress_percent'] === 0 && $h['last_tick_at'] === null, 'بیکار: stale=false، پیشرفت ۰، بدون last_tick_at');
HMW_Sync::start_full_sync('manual');
for ($i = 0; $i < 10; $i++) { HMW_Sync::tick_full(); }
$h = ad_health();
test_assert($h['full_sync_status'] === 'running' && $h['stale'] === false, 'در حال حرکت: running و stale=false');
test_assert($h['progress_percent'] === 16 && $h['last_tick_at'] === gmdate('c', $base), 'پیشرفت تقریبی (۱۰ از ۳۰ صفحه ⇒ ۱۶٪) و last_tick_at');

// وسط اجرا: Delta رکوردها را کامل و سازگار می‌دهد (هر صفحه یک Upsert کامل)
$w->insert('wp_hmw_products', array('source_product_id' => 99999, 'name' => 'حذف‌شده در مبدا', 'sku' => 'hmp-gone', 'price' => '500', 'stock_quantity' => '2', 'stock_status' => 'instock', 'is_active' => 1, 'last_sync_run_uuid' => 'old-run', 'updated_at' => '2026-01-01 00:00:00'));
$req = new WP_REST_Request(array('updated_after' => '2026-06-01 00:00:00', 'page' => 1, 'per_page' => 200));
$delta = HMW_REST_API::products_delta($req)->get_data();
$items = $delta['data'];
$incomplete = array_filter($items, static fn (array $it): bool => $it['sku'] === null || $it['price'] === null || $it['stock_quantity'] === null || !isset($it['is_active']));
test_assert(count($items) > 0 && $incomplete === array(), 'وسط Full Sync هر رکورد Delta کامل است (نیمه‌کاره دیده نمی‌شود): ' . count($items) . ' رکورد');
$ids = array_column($items, 'source_product_id');
test_assert(!in_array(99999, $ids, true), 'محصولی که هنوز بررسی نهایی نشده بدون تغییر می‌ماند (حذف فقط در پایان اجرا اعمال می‌شود)');
test_assert(!array_filter($items, static fn (array $it): bool => isset($it['variations']) && $it['variations'] === array()), 'هیچ والد بدون تنوع و نیمه‌کاره‌ای وجود ندارد');

HMW_Sync::set_now_for_tests($base + 11 * 60);
$h = ad_health();
test_assert($h['stale'] === true && $h['full_sync_status'] === 'stalled', 'بیش از ۱۰ دقیقه بی‌حرکت: stale=true و دیگر «running» گفته نمی‌شود');
test_assert($h['progress_percent'] === 16, 'پیشرفت حتی در حالت stale درست گزارش می‌شود');
hmw_h_pump();                      // هیچ Loopbackی در راه نیست (صف خالی)
HMW_Sync::drive('request');        // اولین راه‌انداز بعدی: ادامه از Checkpoint
hmw_h_pump();
test_assert(ad_state()['status'] === 'success' && ad_health()['stale'] === false && ad_health()['progress_percent'] === 100 && ad_health()['full_sync_status'] === 'success', 'بعد از ادامه، اجرا کامل شد؛ health: success و ۱۰۰٪');
$after = HMW_REST_API::products_delta(new WP_REST_Request(array('updated_after' => '2000-01-01 00:00:00', 'page' => 1, 'per_page' => 200)))->get_data();
$gone = $w->get_row('SELECT is_active FROM wp_hmw_products WHERE source_product_id = 99999');
test_assert((int) $gone['is_active'] === 0, 'محصول حذف‌شده در مبدا در پایان اجرا غیرفعال شد (و به‌روزرسانی بعدیِ مشتری آن را می‌بیند)');
HMW_Sync::set_now_for_tests(null);

echo "\n=== جمع‌بندی ===\n";
echo "PASS: {$GLOBALS['__test_passes']}\n";
echo "FAIL: {$GLOBALS['__test_failures']}\n";

exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
