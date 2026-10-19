<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode Wholesale — مرحله ۹ / کار ۳: صفحه‌ی گزارش‌ها، تاریخ شمسی، فیلتر، نمودار و CSV (PHP " . PHP_VERSION . ")\n";

function rp_reset(): Fake_WPDB {
    $w = hmw_test_create_products_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array('hmw_db_version' => HMW_VERSION);
    $GLOBALS['__test_current_user_can'] = true;
    $_GET = array();
    HMW_Sites::$current = null;
    return $w;
}
function rp_render(array $get): string {
    $_GET = $get;
    ob_start();
    HMW_Reports_Page::render_page();
    return (string) ob_get_clean();
}
function rp_text(string $html): string {
    return html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#si', ' ', $html) ?? ''), ENT_QUOTES, 'UTF-8');
}

// ----------------------------------------------------------------------------
test_section('تاریخ شمسی: رفت‌وبرگشت و نمونه‌های شناخته‌شده');
test_assert(HMW_Jalali::from_gregorian(2026, 10, 12) === array(1405, 7, 20), '۱۲ اکتبر ۲۰۲۶ = ۲۰ مهر ۱۴۰۵');
test_assert(HMW_Jalali::from_gregorian(2025, 3, 21) === array(1404, 1, 1) && HMW_Jalali::from_gregorian(2024, 3, 20) === array(1403, 1, 1), 'نوروز ۱۴۰۴ و ۱۴۰۳');
test_assert(HMW_Jalali::to_gregorian(1405, 7, 20) === array(2026, 10, 12) && HMW_Jalali::to_gregorian(1403, 12, 30) === array(2025, 3, 20), 'تبدیل برعکس (از جمله ۳۰ اسفند کبیسه‌ی ۱۴۰۳)');
$bad = 0;
$d = new DateTimeImmutable('2001-01-01');
$end = new DateTimeImmutable('2041-12-31');
$n = 0;
for (; $d <= $end; $d = $d->modify('+1 day')) {
    [$gy, $gm, $gd] = array((int) $d->format('Y'), (int) $d->format('n'), (int) $d->format('j'));
    [$jy, $jm, $jd] = HMW_Jalali::from_gregorian($gy, $gm, $gd);
    if (HMW_Jalali::to_gregorian($jy, $jm, $jd) !== array($gy, $gm, $gd)) { $bad++; }
    $n++;
}
test_assert($bad === 0, "رفت‌وبرگشت برای همه‌ی {$n} روز بین ۲۰۰۱ و ۲۰۴۱: ۰ ناهمخوانی");
test_assert(HMW_Jalali::parse('۱۴۰۵/۰۷/۲۰') === '2026-10-12' && HMW_Jalali::parse('1405-7-20') === '2026-10-12' && HMW_Jalali::parse(' ١٤٠٥.٠٧.٢٠ ') === '2026-10-12', 'خواندن تاریخ با ارقام فارسی/عربی/لاتین و جداکننده‌های مختلف');
test_assert(HMW_Jalali::parse('1405/12/30') === null && HMW_Jalali::parse('1403/12/30') === '2025-03-20', '۳۰ اسفند فقط در سال کبیسه معتبر است');
foreach (array('', 'abc', '1405/13/01', '1405/00/10', '1405/07/32', '1405/7', '99/07/20', '1405/07/20/1') as $b) {
    test_assert(HMW_Jalali::parse($b) === null, 'تاریخ نامعتبر رد می‌شود: «' . $b . '»');
}
test_assert(HMW_Jalali::format('2026-10-12') === '۲۰ مهر ۱۴۰۵' && HMW_Jalali::short('2026-10-12') === '۱۴۰۵/۰۷/۲۰' && HMW_Jalali::format('x') === '-', 'قالب نمایش');
test_assert(HMW_Jalali::number(1234567) === '۱٬۲۳۴٬۵۶۷' && HMW_Jalali::toman(1500000) === '۱٬۵۰۰٬۰۰۰ تومان' && HMW_Jalali::toman(0) === '۰ تومان', 'عدد فارسی، جداکننده‌ی هزارگان و واحد «تومان» (بدون صفرهای اعشاری)');
test_assert(HMW_Jalali::month_start('2026-10-12') === '2026-09-23' && HMW_Jalali::month_start('2026-09-23') === '2026-09-23', 'اول ماه شمسی (مهر ۱۴۰۵ از ۲۳ سپتامبر)');
test_assert(HMW_Jalali::format_utc('2026-10-12 08:30:00') === '۲۰ مهر ۱۴۰۵، ساعت ۱۲:۰۰' && HMW_Jalali::format_utc(null) === '-', 'زمان UTC به وقت تهران');

// ----------------------------------------------------------------------------
test_section('فیلتر زمان');
$today = '2026-10-12';
$f = HMW_Reports_Page::resolve_filter(array(), $today);
test_assert($f['from'] === '2026-09-13' && $f['to'] === $today && $f['quick'] === '30', 'پیش‌فرض: ۳۰ روز اخیر');
test_assert(HMW_Reports_Page::resolve_filter(array('quick' => 'today'), $today)['from'] === $today, 'امروز');
test_assert(HMW_Reports_Page::resolve_filter(array('quick' => '7'), $today)['from'] === '2026-10-06', '۷ روز اخیر (امروز هم حساب می‌شود)');
test_assert(HMW_Reports_Page::resolve_filter(array('quick' => 'month'), $today)['from'] === '2026-09-23', 'این ماه شمسی');
$all = HMW_Reports_Page::resolve_filter(array('quick' => 'all'), $today);
test_assert($all['from'] === null && $all['to'] === null && $all['label'] === 'همه‌ی زمان‌ها', 'همه‌ی زمان‌ها');
$r = HMW_Reports_Page::resolve_filter(array('from' => '۱۴۰۵/۰۷/۰۱', 'to' => '۱۴۰۵/۰۷/۱۰'), $today);
test_assert($r['from'] === '2026-09-23' && $r['to'] === '2026-10-02' && $r['errors'] === array(), 'بازه‌ی شمسی دلخواه');
$u = HMW_Reports_Page::resolve_filter(array('mode' => 'until', 'to' => '1405/07/10', 'from' => '1405/07/01'), $today);
test_assert($u['from'] === null && $u['to'] === '2026-10-02' && strpos($u['label'], 'از اول تا') === 0, '«همه‌ی زمان‌ها تا تاریخ»: از اول تا آن روز (تاریخ شروع نادیده گرفته می‌شود)');
$e = HMW_Reports_Page::resolve_filter(array('from' => 'سلام', 'to' => '1405/07/10'), $today);
test_assert(count($e['errors']) === 1 && strpos($e['errors'][0], 'شروع') !== false && $e['from'] === null, 'تاریخ شروع خراب: پیام ساده و ادامه بدون آن');
$e = HMW_Reports_Page::resolve_filter(array('mode' => 'until'), $today);
test_assert(count($e['errors']) === 1, '«تا تاریخ» بدون تاریخ: راهنمای ساده');
$sw = HMW_Reports_Page::resolve_filter(array('from' => '1405/07/20', 'to' => '1405/07/10'), $today);
test_assert($sw['from'] === '2026-10-02' && $sw['to'] === '2026-10-12' && count($sw['errors']) === 1, 'شروع بعد از پایان: جابه‌جا و اطلاع‌رسانی ملایم');
$xss = HMW_Reports_Page::resolve_filter(array('from' => '<script>alert(1)</script>'), $today);
test_assert(strpos(json_encode($xss, JSON_UNESCAPED_UNICODE), '<script>') === false, 'ورودی مخرب در فیلتر پاک‌سازی می‌شود');

// ----------------------------------------------------------------------------
test_section('صفحه‌ی خالی و بدون گزارش');
$w = rp_reset();
$h = rp_render(array('page' => HMW_Reports_Page::SLUG));
test_assert(strpos($h, 'هنوز دامنه‌ای ثبت نشده است') !== false, 'بدون دامنه: پیام خالی ساده');
$add = HMW_Sites::add('quiet.ir', '', 'q');
$h = rp_render(array('page' => HMW_Reports_Page::SLUG));
test_assert(strpos($h, 'quiet.ir') !== false && strpos($h, 'هنوز گزارشی نرسیده') !== false && strpos($h, 'هنوز هیچ دامنه‌ای گزارشی نفرستاده است') !== false, 'دامنه‌ی بدون گزارش: نشان «هنوز گزارشی نرسیده» و راهنما');
$h = rp_render(array('page' => HMW_Reports_Page::SLUG, 'site' => $add['id']));
test_assert(strpos($h, 'این دامنه هنوز گزارشی نفرستاده است (احتمالاً نسخه‌ی افزونه‌اش قدیمی است)') !== false && strpos($h, 'q-') !== false, 'جزئیات دامنه‌ی بدون گزارش: همان جمله‌ی خواسته‌شده و پیشوند SKU');
$h = rp_render(array('page' => HMW_Reports_Page::SLUG, 'q' => 'zzz'));
test_assert(strpos($h, 'دامنه‌ای با این نام پیدا نشد') !== false, 'جستجوی بی‌نتیجه');

// ----------------------------------------------------------------------------
test_section('صفحه با داده: جدول، جمع کل، جزئیات و نمودار');
$w = rp_reset();
foreach (array(10, 11) as $pid) {
    $w->insert('wp_hmw_products', array('source_product_id' => $pid, 'product_type' => 'simple', 'source_status' => 'publish', 'sku' => 'hmp-' . $pid, 'name' => $pid === 10 ? 'کرم <b>مرطوب‌کننده</b>' : 'شامپو', 'price' => '1000',
        'stock_status' => 'instock', 'is_active' => 1, 'last_synced_at' => '2026-01-01 00:00:00', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
}
$s1 = HMW_Sites::add('<img src=x onerror=alert(1)>.ir', '', 'abc'); // دامنه‌ی نامعتبر
test_assert($s1['success'] === false, 'دامنه‌ی مخرب اصلاً ثبت نمی‌شود');
$a = HMW_Sites::add('one.ir', '', 'abc');
$b = HMW_Sites::add('two.ir', '', 'xyz');
$ka = HMW_Sites::issue_key($a['id']);
$GLOBALS['__test_is_ssl'] = true;
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$day1 = gmdate('Y-m-d', time() - 2 * 86400);
$day2 = gmdate('Y-m-d', time() - 1 * 86400);
$from = gmdate('Y-m-d', time() - 10 * 86400);
$to = gmdate('Y-m-d', time());
$req = new WP_REST_Request(array(), array('Authorization' => 'Bearer ' . $ka));
$req->set_body(json_encode(array('version' => 1, 'client_version' => '0.13.0', 'range' => array('from' => $from, 'to' => $to),
    'rows' => array(array('d' => $day1, 'p' => 10, 'v' => 0, 'u' => 3, 'o' => 2, 'r' => 1500000), array('d' => $day2, 'p' => 11, 'v' => 0, 'u' => 1, 'o' => 1, 'r' => 250000)),
    'days' => array(array('d' => $day1, 'u' => 3, 'o' => 2, 'r' => 1500000), array('d' => $day2, 'u' => 1, 'o' => 1, 'r' => 250000)),
    'summary' => array('imported' => 12, 'current' => 10, 'removed' => 2))));
HMW_REST_API::authorize($req);
HMW_Reports::rest_report($req);
$h = rp_render(array('page' => HMW_Reports_Page::SLUG, 'quick' => 'all'));
$txt = rp_text($h);
test_assert(strpos($txt, 'one.ir') !== false && strpos($txt, '۴') !== false && strpos($txt, '۱٬۷۵۰٬۰۰۰ تومان') !== false, 'جدول: دامنه، تعداد فروش و مبلغ با عدد فارسی، هزارگان و «تومان»');
test_assert(strpos($txt, 'جمع کل') !== false && strpos($txt, '۱۲ (فعلی ۱۰)') !== false, 'ردیف جمع کل و تعداد واردشده/فعلی');
test_assert(strpos($txt, 'به‌روز') !== false && strpos($txt, 'هنوز گزارشی نرسیده') !== false, 'نشان وضعیت هر دامنه');
$numeric_cells = preg_match_all('#<td class="hmw-num">([^<]*)</td>#u', $h, $mm) ? $mm[1] : array();
test_assert($numeric_cells !== array() && count(array_filter($numeric_cells, static fn (string $c): bool => preg_match('/[0-9]/', $c) === 1)) === 0 && strpos($txt, '.0000') === false, 'همه‌ی سلول‌های عددی با ارقام فارسی‌اند و «.0000» نیست');
test_assert(preg_match('#aria-sort="(ascending|descending)"#', $h) === 1 && strpos($h, '<caption class="screen-reader-text">') !== false && strpos($h, 'scope="col"') !== false, 'جدول دسترسی‌پذیر (aria-sort، caption، scope)');
test_assert(strpos($h, 'class="hmw-scroll"') !== false || strpos($h, 'hmw-scroll') !== false, 'جدول داخل کادر قابل اسکرول (موبایل)');
test_assert(strpos($h, '_wpnonce=') !== false && strpos($h, 'action=hmw_reports_csv') !== false, 'دانلود CSV با nonce');
$h2 = rp_render(array('page' => HMW_Reports_Page::SLUG, 'quick' => 'all', 'site' => $a['id']));
$txt2 = rp_text($h2);
test_assert(strpos($txt2, 'محصولات پرفروش') !== false && strpos($txt2, 'abc-10') !== false && strpos($txt2, 'abc-11') !== false, 'جزئیات: SKU محصول با پیشوند همان دامنه (abc-)');
test_assert(strpos($h2, '<b>مرطوب') === false && strpos($h2, '&lt;b&gt;') !== false, 'نام محصول با تگ، escape می‌شود (XSS)');
test_assert(strpos($h2, '<svg class="hmw-chart"') !== false && strpos($h2, 'role="img"') !== false && strpos($h2, '<title id="hmw-ch-t">') !== false && !preg_match('#(src|href)=["\']https?://#i', preg_replace('#<a\b[^>]*>#i', '', $h2) ?? ''), 'نمودار SVG درون‌خطی با عنوان و توضیح، بدون منبع بیرونی');
test_assert(strpos($txt2, '۱۲') !== false && strpos($txt2, '۱۰') !== false && strpos($txt2, 'نسخه‌ی افزونه‌ی مشتری: ۰.۱۳.۰') !== false, 'جزئیات: واردشده، فعلی، نسخه‌ی افزونه‌ی مشتری');

$until = rp_text(rp_render(array('page' => HMW_Reports_Page::SLUG, 'mode' => 'until', 'to' => HMW_Jalali::short(gmdate('Y-m-d', time() - 2 * 86400)))));
test_assert(strpos($until, 'از اول تا') !== false && strpos($until, '۱٬۵۰۰٬۰۰۰ تومان') !== false && strpos($until, '۱٬۷۵۰٬۰۰۰ تومان') === false, '«از اول تا تاریخ» فقط فروش تا همان روز را جمع می‌زند');
$weird = rp_render(array('page' => HMW_Reports_Page::SLUG, 'orderby' => "x'; DROP", 'order' => 'sideways', 'q' => '<script>alert(1)</script>'));
test_assert(strpos($weird, '<script>alert(1)</script>') === false && strpos($weird, 'one.ir') === false, 'پارامترهای مخرب: بدون خطا و بدون اجرای اسکریپت');

// دسترسی
$GLOBALS['__test_current_user_can'] = false;
try { rp_render(array('page' => HMW_Reports_Page::SLUG)); $denied = false; } catch (RuntimeException $e) { $denied = true; }
test_assert($denied, 'بدون سطح دسترسی مدیر: دسترسی رد می‌شود');
try { HMW_Reports_Page::handle_csv(); $denied = false; } catch (RuntimeException $e) { $denied = true; }
test_assert($denied, 'دانلود CSV هم فقط برای مدیر است');
$GLOBALS['__test_current_user_can'] = true;
$src = (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-reports-page.php');
test_assert(strpos($src, "check_admin_referer('hmw_reports_csv')") !== false && strpos($src, "'manage_options'") !== false, 'CSV: nonce و capability در کد');
test_assert(!preg_match('#https?://#', $src), 'بدون آدرس بیرونی در کد صفحه');
test_assert(preg_match('#\$wpdb->(query|get_results|get_var|get_row|get_col)\(\s*"[^"]*\$_(GET|POST|REQUEST)#', (string) file_get_contents(HMW_REPO_ROOT . '/includes/class-hmw-reports.php')) === 0, 'هیچ پرسش SQL مستقیم از ورودی کاربر ساخته نمی‌شود');

// ----------------------------------------------------------------------------
test_section('CSV صفحه');
$f = HMW_Reports_Page::resolve_filter(array('quick' => 'all'));
[$name, $csv] = HMW_Reports_Page::build_csv('overview', $f, 0);
test_assert(preg_match('/^heymode-report-overview-\d{8}\.csv$/', $name) === 1 && substr($csv, 0, 3) === "\xEF\xBB\xBF", 'نام فایل و BOM');
test_assert(strpos($csv, '"one.ir","abc-","12","10","2","4","3","1750000"') !== false, 'ردیف دامنه با اعداد لاتین (سازگار با اکسل)');
test_assert(strpos($csv, '"جمع کل"') !== false && strpos($csv, '"دامنه","پیشوند SKU"') !== false, 'ردیف جمع کل و سرستون فارسی');
[$n2, $c2] = HMW_Reports_Page::build_csv('site_products', $f, $a['id']);
test_assert(strpos($c2, '"abc-10"') !== false && strpos($c2, '"نام محصول","SKU"') !== false, 'CSV محصولات یک دامنه با SKU آن دامنه');
[$n3, $c3] = HMW_Reports_Page::build_csv('site_days', $f, $a['id']);
test_assert(substr_count($c3, "\r\n") === 3, 'CSV روزانه: سرستون + دو روز');
[$n4, $c4] = HMW_Reports_Page::build_csv('site_products', $f, 99999);
test_assert(strpos($c4, 'دامنه پیدا نشد') !== false, 'دامنه‌ی ناموجود: پیام ساده');
$w->query("UPDATE wp_hmw_products SET name = '=HYPERLINK(\"http://evil\")' WHERE source_product_id = 10");
[$n5, $c5] = HMW_Reports_Page::build_csv('site_products', $f, $a['id']);
test_assert(strpos($c5, '"\'=HYPERLINK(""http://evil"")"') !== false, 'نام محصولی که با = شروع می‌شود در CSV فرمول نمی‌شود');

// ----------------------------------------------------------------------------
test_section('نمودار');
test_assert(strpos(HMW_Reports_Page::chart_svg(array(), 'units'), 'فروشی ثبت نشده') !== false, 'بدون داده: پیام ساده');
$series = array();
for ($i = 0; $i < 30; $i++) { $series[] = array('day' => gmdate('Y-m-d', strtotime('2026-09-01 UTC') + $i * 86400), 'units' => $i % 5, 'orders' => 1, 'revenue' => $i * 1000); }
$svg = HMW_Reports_Page::chart_svg($series, 'units');
test_assert(substr_count($svg, '<rect ') === 30 && strpos($svg, 'viewBox="0 0 760 240"') !== false, 'نمودار روزانه: یک میله برای هر روز');
$long = array();
for ($i = 0; $i < 200; $i++) { $long[] = array('day' => gmdate('Y-m-d', strtotime('2026-01-01 UTC') + $i * 86400), 'units' => 1, 'orders' => 1, 'revenue' => 1000); }
test_assert(substr_count(HMW_Reports_Page::chart_svg($long, 'revenue'), '<rect ') === 29, 'بیش از ۶۲ روز: هفتگی (۲۹ هفته)');
test_assert(strpos(HMW_Reports_Page::chart_svg($series, 'revenue'), 'مبلغ فروش (تومان)') !== false, 'برچسب نمودار مبلغ');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
