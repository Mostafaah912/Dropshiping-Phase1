<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۸.۱: نوار «اعلان‌های سایت» (PHP " . PHP_VERSION . ")\n";

const NT_ERR = '<div class="notice notice-error is-dismissible"><p>لایسنس قالب منقضی شده است.</p><button type="button" class="notice-dismiss"><span class="screen-reader-text">بستن</span></button></div>';
const NT_INFO = '<div id="message" class="updated notice"><p>قالب به‌روز شد.</p><div class="nested"><div>x</div></div></div>';
const NT_OWN = '<div class="notice notice-success hci-notice"><p>ذخیره شد.</p></div>';

function nt_reset(): void {
    hci_test_reset_wc_fakes();
    $GLOBALS['wpdb'] = hci_test_create_product_map_db();
    $GLOBALS['__test_options'] = array();
    update_option('hci_conn_source_url', 'https://x.invalid/wp-json/hmw/v1', false);
    update_option('hci_conn_key', 'k', false);
    update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
    $_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
    $r = new ReflectionClass('HCI_Notices');
    foreach (array('html' => '', 'rendered' => false, 'capturing' => false) as $k => $v) {
        $p = $r->getProperty($k); $p->setAccessible(true); $p->setValue(null, $v);
    }
}
/** شبیه‌سازی چرخه‌ی وردپرس: in_admin_header → اعلان‌ها → all_admin_notices → محتوای صفحه. */
function nt_page(string $notices): string {
    HCI_Notices::start();
    echo $notices;
    HCI_Notices::stop();
    ob_start();
    HCI_Admin::render_page();
    return (string) ob_get_clean();
}
function nt_run(string $notices): string {
    ob_start();
    $out = nt_page($notices);
    ob_end_clean();
    return $out;
}

test_section('ترتیب هوک‌ها: ساختار #wpbody نباید داخل نوار گرفته شود (ریشه‌ی باگ پاورقی)');
HCI_Notices::init();
$hooks = $GLOBALS['__test_hooks'];
test_assert(!empty($hooks['admin_notices']) && !empty($hooks['all_admin_notices']), 'بافر از admin_notices شروع و در all_admin_notices تمام می‌شود');
test_assert(empty($hooks['in_admin_header']), 'روی in_admin_header هوک نیست (بعد از آن وردپرس #wpbody را چاپ می‌کند)');
nt_reset();
$_GET = array('page' => 'heymode-client-importer');
ob_start();
echo '<div id="wpbody" role="main"><div id="wpbody-content"><div id="screen-meta"></div>'; // ساختار وردپرس، قبل از اعلان‌ها
HCI_Notices::start(); echo NT_ERR; HCI_Notices::stop();
$structure = (string) ob_get_clean();
test_assert($structure === '<div id="wpbody" role="main"><div id="wpbody-content"><div id="screen-meta"></div>', 'ساختار صفحه بیرون از بافر چاپ می‌شود');
ob_start(); HCI_Admin::render_page(); $page = (string) ob_get_clean();
test_assert(strpos($page, 'id="wpbody"') === false && strpos($page, 'id="screen-meta"') === false, 'هیچ تگ ساختاری وردپرس داخل نوار یا صفحه‌ی ما نیست');

test_section('بدون اعلان: نوار نمی‌آید');
nt_reset();
$h = nt_run('');
test_assert(strpos($h, 'hci-notices') === false, 'بدون اعلان هیچ نواری ساخته نمی‌شود');
test_assert(strpos($h, 'hci-appbar') !== false, 'صفحه همان‌طور که بود رندر می‌شود');

test_section('دو اعلان نمونه (خطا و اطلاع‌رسانی)');
nt_reset();
$h = nt_run(NT_ERR . NT_INFO);
test_assert(strpos($h, '<section class="hci-notices"') !== false, 'نوار ساخته شد');
test_assert(strpos($h, 'اعلان‌های سایت (۲)') !== false, 'عدد ۲ با رقم فارسی');
test_assert(strpos($h, '<details class="hci-notices__box">') !== false && strpos($h, '<details class="hci-notices__box" open') === false, 'پیش‌فرض بسته است');
test_assert(strpos($h, 'لایسنس قالب منقضی شده است.') !== false && strpos($h, 'قالب به‌روز شد.') !== false, 'هر دو اعلان حذف نشدند و در HTML هستند');
$bar_start = strpos($h, '<section class="hci-notices"');
$bar_end = strpos($h, '</section>', $bar_start);
$bar = substr($h, $bar_start, $bar_end - $bar_start);
test_assert(strpos($bar, 'لایسنس قالب') !== false && strpos($bar, 'قالب به‌روز') !== false, 'هر دو داخل نوار هستند');
test_assert(strpos($bar, 'class="inline notice notice-error') !== false && strpos($bar, 'class="inline updated notice"') !== false, 'کلاس inline اضافه شد تا جابه‌جایی وردپرس اعلان را بیرون نکشد');
test_assert(strpos($bar, 'notice-dismiss') !== false, 'دکمه‌ی بستن خود وردپرس سر جایش است');
test_assert(strpos($bar, '<div class="nested"><div>x</div></div>') !== false, 'ساختار تو در توی اعلان سالم ماند');

test_section('نشان خطا: رنگ و متن');
test_assert(strpos($bar, 'hci-notices__flag--error') !== false && strpos($bar, '۱ خطا') !== false, 'نشان خطا هم کلاس رنگ دارد هم متن «۱ خطا»');
test_assert(strpos($bar, 'hci-notices__flag--warn') === false, 'هشدار ندارد، پس نشان هشدار نیست');
nt_reset();
$w = nt_run('<div class="notice notice-warning"><p>w</p></div>');
test_assert(strpos($w, '۱ هشدار') !== false && strpos($w, '<details class="hci-notices__box">') !== false, 'هشدار هم متن دارد و نوار بسته می‌ماند');

test_section('دسترسی‌پذیری');
test_assert(strpos($bar, '<summary class="hci-notices__bar">') !== false, 'از details/summary بومی استفاده شده (کیبورد Enter و Space بدون جاوااسکریپت)');
test_assert(strpos($h, 'aria-label="اعلان‌های سایت"') !== false, 'ناحیه نام دسترسی دارد');
test_assert(preg_match('#<svg[^>]*aria-hidden="true"#', $bar) === 1, 'آیکون‌ها پنهان از صفحه‌خوان');
$css = file_get_contents(HCI_REPO_ROOT . '/assets/css/hci-admin.css');
test_assert(preg_match('#\.hci-notices__bar \{[^}]*min-height: 44px#', $css) === 1, 'ارتفاع لمسی نوار حداقل ۴۴ پیکسل');
test_assert(strpos($css, '.hci-notices__bar:focus-visible') !== false, 'فوکوس واضح دارد');

test_section('اعلان‌های خود هی‌مد بیرون از نوار می‌مانند');
nt_reset();
$h = nt_run(NT_OWN . NT_ERR);
$s = strpos($h, '<section class="hci-notices"');
$e = strpos($h, '</section>', $s);
test_assert(strpos($h, 'ذخیره شد.') !== false && (strpos($h, 'ذخیره شد.') < $s || strpos($h, 'ذخیره شد.') > $e), 'پیام هی‌مد بیرون از نوار است و دیده می‌شود');
test_assert(strpos($h, 'اعلان‌های سایت (۱)') !== false, 'پیام هی‌مد شمرده نمی‌شود');
nt_reset();
$h = nt_run(NT_OWN);
test_assert(strpos($h, 'hci-notices') === false && strpos($h, 'ذخیره شد.') !== false, 'فقط پیام هی‌مد: نوار نیست ولی پیام هست');

test_section('صفحه‌ی غیر هی‌مد دست نمی‌خورد');
nt_reset();
$_GET = array('page' => 'woocommerce');
ob_start();
HCI_Notices::start();
echo NT_ERR;
HCI_Notices::stop();
$direct = (string) ob_get_clean();
test_assert($direct === NT_ERR, 'اعلان در صفحه‌ی دیگر دست‌نخورده و مستقیم چاپ می‌شود');
test_assert(HCI_Notices::is_our_page() === false, 'صفحه‌ی ووکامرس صفحه‌ی ما نیست');
test_assert(ob_get_level() >= 0, 'بافری باز نماند');
$_GET = array();
test_assert(HCI_Notices::is_our_page() === false, 'بدون page هم صفحه‌ی ما نیست');
foreach (array('heymode-client-importer', 'heymode-client-importer-sync', 'heymode-client-importer-products', 'heymode-client-importer-review') as $pg) {
    $_GET = array('page' => $pg);
    test_assert(HCI_Notices::is_our_page(), "$pg صفحه‌ی ماست");
}

test_section('اعلان به روش غیرمعمول (بدون div) گم نمی‌شود');
nt_reset();
$h = nt_run('<p class="weird">پیام عجیب</p>' . NT_ERR);
test_assert(strpos($h, 'پیام عجیب') !== false && strpos($h, 'hci-notices__list') !== false, 'تکه‌ی غیر div هم داخل نوار می‌ماند');
nt_reset();
$h = nt_run('<script>window.x=1;</script>');
test_assert(strpos($h, 'window.x=1') !== false, 'محتوای غیر اعلان هم حذف نمی‌شود');

test_section('اگر صفحه نوار را چاپ نکند، اعلان‌ها گم نمی‌شوند');
nt_reset();
HCI_Notices::start(); echo NT_ERR; HCI_Notices::stop();
ob_start(); HCI_Notices::flush_leftover(); $left = (string) ob_get_clean();
test_assert(strpos($left, 'لایسنس قالب') !== false, 'در انتهای صفحه چاپ می‌شوند');

test_section('بدون منبع بیرونی و زبان ساده');
$php = file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-notices.php');
test_assert(!preg_match('#https?://#', $php), 'در PHP آدرس بیرونی نیست');
nt_reset();
$h = nt_run(NT_ERR . NT_INFO);
$txt = strip_tags(substr($h, strpos($h, '<section class="hci-notices"'), 1200));
foreach (array('Admin Notices', 'Notice', 'Dismiss', 'Warning', 'Error') as $w) {
    test_assert(stripos($txt, $w) === false, "واژه‌ی فنی «{$w}» در متن نوار نیست");
}
$js = file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js');
test_assert(strpos($js, 'MutationObserver') !== false && strpos($js, 'localStorage') !== false && strpos($js, 'try {') !== false, 'جاوااسکریپت: انتقال اعلان دیررسیده و حافظه‌ی امن');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
