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
$w->query("INSERT INTO wp_hmw_products (source_product_id, name) VALUES (1,'x')");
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

echo "\n=== جمع‌بندی ===\n";
echo "PASS: {$GLOBALS['__test_passes']}\n";
echo "FAIL: {$GLOBALS['__test_failures']}\n";

exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
