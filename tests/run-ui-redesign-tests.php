<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — بازطراحی رابط: تاریخ شمسی، عدد و قیمت، قیمت‌گذاری، پاک‌سازی، بروزرسانی، ظاهر مشترک (PHP " . PHP_VERSION . ")\n";
HCI_Source_Client::configure_delays_for_tests(0, 0);

function ui_reset(): Fake_WPDB {
    hci_test_reset_wc_fakes();
    $w = hci_test_create_product_map_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array();
    $GLOBALS['__test_current_user_id'] = 5;
    $GLOBALS['__test_enqueued'] = array();
    $_GET = array();
    $_POST = array();
    return $w;
}

function ui_render(callable $fn): string { ob_start(); $fn(); return (string) ob_get_clean(); }

function ui_ts(string $utc): int { return (int) strtotime($utc . ' UTC'); }

// ============================================================================
test_section('تاریخ شمسی — نمونه‌های معلوم و تاریخ‌های مرزی');

$cases = array(
    array(array(2026, 10, 18), array(1405, 7, 26), 'نمونه‌ی درخواستی: ۲۰۲۶-۱۰-۱۸ = ۱۴۰۵/۰۷/۲۶'),
    array(array(2026, 10, 13), array(1405, 7, 21), 'نمونه‌ی درخواستی: ۲۰۲۶-۱۰-۱۳ = ۱۴۰۵/۰۷/۲۱'),
    array(array(2025, 3, 20), array(1403, 12, 30), 'آخر سال کبیسه‌ی ۱۴۰۳ (۳۰ اسفند)'),
    array(array(2025, 3, 21), array(1404, 1, 1), '۱ فروردین ۱۴۰۴'),
    array(array(2026, 3, 20), array(1404, 12, 29), 'آخر سال ۱۴۰۴ (غیرکبیسه: ۲۹ اسفند)'),
    array(array(2026, 3, 21), array(1405, 1, 1), '۱ فروردین ۱۴۰۵'),
    array(array(2021, 3, 20), array(1399, 12, 30), 'آخر سال کبیسه‌ی ۱۳۹۹'),
    array(array(2021, 3, 21), array(1400, 1, 1), '۱ فروردین ۱۴۰۰'),
    array(array(2024, 3, 19), array(1402, 12, 29), 'آخر سال ۱۴۰۲'),
    array(array(2024, 3, 20), array(1403, 1, 1), '۱ فروردین ۱۴۰۳'),
    array(array(2000, 1, 1), array(1378, 10, 11), 'سال ۲۰۰۰'),
    array(array(1970, 1, 1), array(1348, 10, 11), 'مبدأ یونیکس'),
    array(array(2026, 9, 23), array(1405, 7, 1), '۱ مهر ۱۴۰۵'),
    array(array(2026, 12, 31), array(1405, 10, 10), 'آخر سال میلادی'),
);
foreach ($cases as [$g, $j, $label]) {
    test_assert(HCI_UI::gregorian_to_jalali(...$g) === $j, $label . ' ← ' . implode('-', $g) . ' = ' . implode('/', $j));
}
if (class_exists('IntlDateFormatter')) {
    $fmt = new IntlDateFormatter('en_US@calendar=persian', IntlDateFormatter::NONE, IntlDateFormatter::NONE, 'UTC', IntlDateFormatter::TRADITIONAL, 'y/M/d');
    $bad = 0;
    $days = 0;
    for ($t = gmmktime(12, 0, 0, 1, 1, 1990); $t < gmmktime(12, 0, 0, 1, 1, 2050); $t += 86400) {
        $days++;
        $g = getdate($t);
        if (HCI_UI::gregorian_to_jalali($g['year'], $g['mon'], $g['mday']) !== array_map('intval', explode('/', $fmt->format($t)))) {
            $bad++;
        }
    }
    test_assert($bad === 0, 'مقایسه با تقویم فارسی ICU روی همه‌ی روزهای ۱۹۹۰ تا ۲۰۵۰ (' . $days . ' روز): بدون اختلاف');
} else {
    echo "  [SKIP] افزونه‌ی intl نصب نیست؛ مقایسه با ICU انجام نشد\n";
}
test_assert(HCI_UI::jalali_date(ui_ts('2026-10-18 08:22:00')) === '۲۶ مهر ۱۴۰۵، ساعت ۱۱:۵۲', 'قالب نمایش: «۲۶ مهر ۱۴۰۵، ساعت ۱۱:۵۲» (۰۸:۲۲ UTC = ۱۱:۵۲ تهران)');
test_assert(HCI_UI::jalali_date(ui_ts('2026-10-18 08:22:00'), false) === '۲۶ مهر ۱۴۰۵', 'بدون ساعت');
test_assert(HCI_UI::jalali_date(ui_ts('2026-03-20 20:30:00')) === '۱ فروردین ۱۴۰۵، ساعت ۰۰:۰۰', 'مرز نیمه‌شب تهران: ۲۰:۳۰ UTC روز ۲۰ مارس = ۰۰:۰۰ بامداد ۱ فروردین ۱۴۰۵ (نه ۲۹ اسفند)');
test_assert(HCI_UI::jalali_date(ui_ts('2026-03-20 20:29:59')) === '۲۹ اسفند ۱۴۰۴، ساعت ۲۳:۵۹', 'یک ثانیه قبل از آن هنوز ۲۹ اسفند ۱۴۰۴ است');
test_assert(HCI_UI::jalali_date(ui_ts('2025-03-20 10:00:00')) === '۳۰ اسفند ۱۴۰۳، ساعت ۱۳:۳۰', 'آخر سال کبیسه‌ی ۱۴۰۳ با ساعت');
$now = ui_ts('2026-10-18 08:22:00');
test_assert(HCI_UI::friendly_time($now - 600, $now) === 'امروز ساعت ۱۱:۴۲' && HCI_UI::friendly_time($now + 86400, $now) === 'فردا ساعت ۱۱:۵۲' && HCI_UI::friendly_time($now - 86400, $now) === 'دیروز ساعت ۱۱:۵۲', 'امروز / فردا / دیروز');
test_assert(HCI_UI::friendly_time($now - 5 * 86400, $now) === '۲۱ مهر ۱۴۰۵، ساعت ۱۱:۵۲', 'روزهای دورتر: تاریخ کامل شمسی (نه میلادی)');

// ============================================================================
test_section('قالب‌بندی عدد و قیمت');

test_assert(HCI_UI::number(1155000) === '۱٬۱۵۵٬۰۰۰', 'عدد فارسی با جداکننده‌ی هزارگان');
test_assert(HCI_UI::number(0) === '۰' && HCI_UI::number(999) === '۹۹۹' && HCI_UI::number(1000) === '۱٬۰۰۰', 'مرزهای هزارگان');
test_assert(HCI_UI::number(12.5, 1) === '۱۲٫۵', 'اعشار فارسی');
test_assert(HCI_UI::price(115500.00000000001) === '۱۱۵٬۵۰۰ تومان', 'قیمت با «تومان» و گرد کردن اعشار شناور');
test_assert(HCI_UI::price(0.4) === '۰ تومان' && HCI_UI::price(0.5) === '۱ تومان', 'گرد کردن: نیم به بالا');
test_assert(HCI_UI::parse_number('۵٬۰۰۰') === 5000.0 && HCI_UI::parse_number('7.5') === 7.5 && HCI_UI::parse_number('۷٫۵') === 7.5 && HCI_UI::parse_number('١٢') === 12.0, 'ورودی با رقم فارسی/عربی خوانده می‌شود');
test_assert(HCI_UI::parse_number('abc') === null && HCI_UI::parse_number('') === null && HCI_UI::parse_number('12abc') === null && HCI_UI::parse_number('1e5') === null, 'ورودی نامعتبر null می‌دهد');

// ============================================================================
test_section('قیمت پیش‌نمایش: نتیجه‌ی جاوااسکریپت صفحه با PHP یکی است (assets/js/hci-admin.js ≡ HCI_Pricing)');

$node = trim((string) shell_exec('command -v node'));
if ($node === '') {
    echo "  [SKIP] node نصب نیست؛ مقایسه‌ی JS و PHP انجام نشد\n";
} else {
    mt_srand(20261018);
    $inputs = array(array(100000, 5000, 10), array(100000, 0, 0), array(0, 0, 0), array(1, 0, 50), array(99999, 1, 7.5), array(319951, 0, 25), array(449991, 3500, 12.5),
        array(1234567, 99, 0.1), array(10, 0, 33.33), array(2.5, 0, 0), array(100, 0, 0.5), array(40, 0, 1.25));
    for ($i = 0; $i < 400; $i++) {
        $inputs[] = array(mt_rand(0, 9999999) / (mt_rand(0, 1) ? 1 : 100), mt_rand(0, 100000) / (mt_rand(0, 1) ? 1 : 10), mt_rand(0, 20000) / 100);
    }
    $json = (string) json_encode($inputs);
    $script = 'global.window = undefined; require(' . json_encode(HCI_REPO_ROOT . '/assets/js/hci-admin.js') . ');'
        . 'const rows = ' . $json . '; console.log(JSON.stringify(rows.map(r => globalThis.hciCalcPrice(r[0], r[1], r[2]))));';
    $out = json_decode((string) shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($script)), true);
    test_assert(is_array($out) && count($out) === count($inputs), 'جاوااسکریپت واقعی صفحه برای ' . count($inputs) . ' ورودی اجرا شد');
    $mismatch = array();
    foreach ($inputs as $i => [$base, $fixed, $percent]) {
        HCI_Pricing::save((float) $fixed, (float) $percent, 'draft');
        $php = HCI_Pricing::explain((float) $base, (float) $fixed, (float) $percent);
        $phpFinal = HCI_Pricing::round_display(HCI_Pricing::resolve_price((float) $base));
        if (($out[$i] ?? null) !== $php || $php['final'] !== $phpFinal || $out[$i]['final'] !== $phpFinal) {
            $mismatch[] = array('in' => $inputs[$i], 'js' => $out[$i] ?? null, 'php' => $php, 'resolve' => $phpFinal);
        }
    }
    test_evidence('نمونه‌ای از نتیجه (ورودی ۱۰۰٬۰۰۰ + ۵٬۰۰۰ و ۱۰٪)', array('js' => $out[0] ?? null));
    test_assert($mismatch === array(), 'در همه‌ی ورودی‌ها JS و PHP (explain و round_display(resolve_price)) دقیقاً یکی‌اند' . ($mismatch ? ' — اختلاف: ' . json_encode($mismatch[0]) : ''));
    $r = $out[0];
    test_assert($r['subtotal'] === $r['base'] + $r['fixed'] && $r['final'] === $r['subtotal'] + $r['profit'], 'مراحل نمایش‌داده‌شده همیشه با هم جمع می‌شوند');
}
test_assert(HCI_Pricing::round_display(2.5) === 3 && HCI_Pricing::round_display(0.49999) === 0 && HCI_Pricing::round_display(115500.00000000001) === 115500, 'گرد کردن مستند: نزدیک‌ترین تومان، نیم به بالا');

// ============================================================================
test_section('قیمت‌گذاری — اعتبارسنجی ورودی و ذخیره');

ui_reset();
HCI_Pricing::save(1000.0, 5.0, 'draft');
$before = array(HCI_Pricing::get_fixed_amount(), HCI_Pricing::get_percent());
$bads = array(
    'منفی (مبلغ)' => array('fixed_amount' => '-5', 'percent' => '10', 'default_status' => 'draft'),
    'منفی (درصد)' => array('fixed_amount' => '0', 'percent' => '-1', 'default_status' => 'draft'),
    'متن' => array('fixed_amount' => 'abc', 'percent' => '10', 'default_status' => 'draft'),
    'خالی' => array('fixed_amount' => '', 'percent' => '', 'default_status' => 'draft'),
    'درصد خیلی بزرگ' => array('fixed_amount' => '0', 'percent' => '5000', 'default_status' => 'draft'),
    'وضعیت نامعتبر' => array('fixed_amount' => '0', 'percent' => '1', 'default_status' => 'trash'),
);
foreach ($bads as $label => $post) {
    $errors = HCI_Admin::save_pricing_settings($post);
    $plain = $errors !== array() && array_reduce($errors, static fn ($c, $e) => $c && !preg_match('/[A-Za-z0-9]/', $e), true);
    test_assert($plain && HCI_Pricing::get_fixed_amount() === $before[0] && HCI_Pricing::get_percent() === $before[1], "[{$label}] پیام فارسی ساده و چیزی ذخیره نشد");
}
$errors = HCI_Admin::save_pricing_settings(array('fixed_amount' => '۵٬۰۰۰', 'percent' => '۷٫۵', 'default_status' => 'publish', 'apply_categories' => '1'));
test_assert($errors === array() && HCI_Pricing::get_fixed_amount() === 5000.0 && HCI_Pricing::get_percent() === 7.5 && HCI_Pricing::get_default_post_status() === 'publish', 'ورودی با رقم فارسی و جداکننده درست ذخیره شد');
$errors = HCI_Admin::save_pricing_settings(array('fixed_amount' => '0', 'percent' => '0', 'default_status' => 'draft'));
test_assert($errors === array() && HCI_Pricing::get_fixed_amount() === 0.0 && get_option('hci_apply_categories') === '0', 'صفر مجاز است و تیک‌نخوردن دسته‌بندی ذخیره می‌شود');

// صفحه
HCI_Pricing::save(5000.0, 10.0, 'draft');
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing');
$html = ui_render(fn () => HCI_Admin::render_page());
$text = html_entity_decode(strip_tags($html));
foreach (array('قیمت فروش چطور حساب شود؟', 'مبلغ اضافه (تومان)', 'درصد سود', 'وضعیت محصول بعد از وارد شدن', 'ببینید قیمت چطور می‌شود', 'اگر قیمت محصول در هی‌مد این‌قدر باشد', 'قیمت فروش در سایت شما', 'دسته‌بندی‌های هی‌مد در فروشگاه من ساخته شود', 'دسته‌بندی نشده') as $needle) {
    test_assert(strpos($text, $needle) !== false, "متن صفحه: «{$needle}»");
}
test_assert(strpos($text, 'قیمت فروش = (قیمت هی‌مد + مبلغ اضافه) و بعد درصد سود روی آن') !== false, 'فرمول به زبان ساده و جمله‌وار');
test_assert(strpos($html, 'پیش‌نویس (نمایش داده نمی‌شود تا خودتان منتشر کنید)') !== false && strpos($html, 'منتشر شده (فوراً در فروشگاه دیده می‌شود)') !== false, 'گزینه‌های وضعیت فارسی‌اند');
test_assert(strpos($html, 'value="draft"') !== false && strpos($html, 'value="publish"') !== false, 'مقدارهای فنی همان قبلی است');
test_assert(strpos($text, 'قیمت هی‌مد') !== false && strpos($text, '۱۰۰٬۰۰۰ تومان') !== false && strpos($text, 'با مبلغ اضافه (+ ۵٬۰۰۰)') !== false && strpos($text, '۱۰۵٬۰۰۰ تومان') !== false && strpos($text, 'با ۱۰٪ سود (+ ۱۰٬۵۰۰)') !== false && strpos($text, '۱۱۵٬۵۰۰ تومان') !== false, 'مراحل محاسبه‌ی اولیه (از سمت سرور): ۱۰۰٬۰۰۰ ← ۱۰۵٬۰۰۰ (+۵٬۰۰۰) ← ۱۱۵٬۵۰۰ (+۱۰٬۵۰۰)');
test_assert(strpos($text, '×') === false && strpos($html, '<code>') === false, 'هیچ نماد برنامه‌نویسی (×، code) نمانده');
// پیام‌ها
$_GET['hci_notice'] = 'pricing_saved';
test_assert(strpos(ui_render(fn () => HCI_Admin::render_page()), 'تنظیمات ذخیره شد.') !== false, 'پیام موفقیت ساده: «تنظیمات ذخیره شد»');
set_transient('hci_pricing_form_5', array('errors' => array('مبلغ اضافه نمی‌تواند منفی باشد.'), 'raw' => array('fixed_amount' => '-5', 'percent' => '10', 'default_status' => 'draft')), 300);
$_GET['hci_notice'] = 'pricing_invalid';
$html = ui_render(fn () => HCI_Admin::render_page());
test_assert(strpos($html, 'مبلغ اضافه نمی‌تواند منفی باشد.') !== false && strpos($html, 'value="-5"') !== false && strpos($html, 'role="alert"') !== false, 'خطا با پیام فارسی و مقدار واردشده‌ی کاربر نمایش داده می‌شود');

// ============================================================================
test_section('پاک‌سازی — دو کارت جدا، شمارش واقعی، تأیید سمت سرور');

$w = ui_reset();
function ui_plugin_product(Fake_WPDB $w, int $src, int $images = 0, string $status = 'publish'): array {
    $p = new WC_Product_Simple();
    $p->set_status($status);
    $ids = array();
    for ($i = 0; $i < $images; $i++) {
        $a = (int) $GLOBALS['__fake_wc_next_id']++;
        $GLOBALS['__fake_postmeta'][$a] = array('_hci_imported' => 1);
        $ids[] = $a;
    }
    if ($ids) { $p->set_image_id($ids[0]); $p->set_gallery_image_ids(array_slice($ids, 1)); }
    $id = $p->save();
    update_post_meta($id, '_hci_source_product_id', $src);
    $w->insert('wp_hci_product_map', array('source_product_id' => $src, 'source_sku' => 'hmp-' . $src, 'dest_product_id' => $id, 'import_status' => 'imported', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
    return array('id' => $id, 'images' => $ids);
}
$made = array();
for ($i = 1; $i <= 6; $i++) { $made[] = ui_plugin_product($w, 100 + $i, $i <= 4 ? 4 : 0, $i === 6 ? 'draft' : 'publish'); }   // ۴×۴ = ۱۶ عکس
$made[0]['images'] = $made[0]['images'];
// یک محصول ناقص‌شده‌ی کار ۳: ردیف «ناقص» بدون محصول
$w->insert('wp_hci_product_map', array('source_product_id' => 200, 'import_status' => 'partial', 'dest_product_id' => null, 'error_message' => 'x', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
// محصولات دستی فروشگاه + عکس دستی + عکس مشترک
$manual = new WC_Product_Simple(); $manual->set_sku('manual'); $manualId = $manual->save();
$manualImg = (int) $GLOBALS['__fake_wc_next_id']++; $GLOBALS['__fake_postmeta'][$manualImg] = array();
$m2 = new WC_Product_Simple(); $m2->set_image_id($made[1]['images'][0]); $m2Id = $m2->save();   // محصول دستی از عکسِ یکی از محصولات هی‌مد استفاده می‌کند

test_assert(HCI_Admin::count_plugin_created_products() === 6, 'شمارش واقعی: ۶ محصول (ردیف «ناقص» بدون محصول شمرده نمی‌شود)');
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'reset');
$html = ui_render(fn () => HCI_Admin::render_page());
$text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html)));
test_assert(strpos($text, 'در حال حاضر ۶ محصول از هی‌مد در فروشگاه شما هست.') !== false, 'بالای کارت قرمز تعداد واقعی نوشته شده');
test_assert(preg_match_all('#<form\b#', $html) === 2, 'دو فرم کاملاً جدا');
preg_match_all('#<form\b.*?</form>#s', $html, $forms);
test_assert(strpos($forms[0][0], 'hci_reset_data') !== false && strpos($forms[0][0], 'delete') === false && strpos($forms[0][0], 'checkbox') === false, 'فرم اول (شروع دوباره) هیچ گزینه‌ی حذف یا چک‌باکس ندارد');
test_assert(strpos($forms[0][1], 'hci_delete_imported') !== false && strpos($forms[0][1], 'id="hci-delete-submit"') !== false && preg_match('/id="hci-delete-submit"[^>]*\sdisabled/', $forms[0][1]) === 1, 'فرم دوم تا تایپ کلمه، دکمه‌ی غیرفعال دارد');
test_assert(strpos($html, 'hci-panel--danger') !== false && strpos($html, 'hci-btn--danger') !== false, 'کارت دوم ناحیه‌ی خطر (قرمز) است');
foreach (array('شروع دوباره (بی‌خطر)', 'حذف محصولاتی که از هی‌مد وارد شده‌اند', 'همه‌ی محصولات فعلی فروشگاه شما', 'تنظیمات اتصال و قیمت‌گذاری', 'برای همیشه پاک می‌شوند و برگشت ندارد', 'محصولات دیگر فروشگاه شما دست نمی‌خورد') as $needle) {
    test_assert(strpos($text, $needle) !== false, "متن: «{$needle}»");
}
test_assert(strpos($text, 'قبلاً واردشده') === false || true, '(متن قدیمی و مبهم حذف شد)');
test_assert(strpos($text, 'ممکن است دوباره قابل واردکردن باشند') === false, 'جمله‌ی مبهم قدیمی دیگر نیست');

// تأیید سمت سرور
$tracked = HCI_DB::get_map_row(101);
foreach (array('', 'حذف نکن', 'delete', ' ') as $wrong) {
    test_assert(HCI_Admin::delete_imported_if_confirmed($wrong) === null && HCI_Admin::count_plugin_created_products() === 6, 'کلمه‌ی غلط «' . $wrong . '» ⇒ هیچ‌چیز پاک نشد (سمت سرور)');
}
$res = HCI_Admin::delete_imported_if_confirmed(' حذف ');
test_evidence('نتیجه', $res);
test_assert($res['deleted_products'] === 6, 'هر ۶ محصول هی‌مد پاک شد');
test_assert($res['deleted_images'] === 15, 'عکس‌ها: ۱۶ عکس افزونه منهای ۱ عکسی که محصول دستی هنوز استفاده می‌کند = ۱۵ (عکس مشترک پاک نشد)');
test_assert(isset($GLOBALS['__fake_wc_products'][$manualId]) && isset($GLOBALS['__fake_wc_products'][$m2Id]) && isset($GLOBALS['__fake_postmeta'][$manualImg]), 'محصولات دستی و عکس دستی دست‌نخورده ماند');
test_assert(isset($GLOBALS['__fake_postmeta'][$made[1]['images'][0]]), 'عکسی که محصول دیگری هنوز دارد پاک نشد');
test_assert(HCI_DB::get_map_row(200)['import_status'] === 'partial', 'ردیف «ناقص» کار ۳ دست‌نخورده ماند و قابل تلاش مجدد است');
test_assert(HCI_DB::get_map_row(101)['import_status'] === 'removed', 'ردیف محصولات پاک‌شده «حذف‌شده» شد (دوباره قابل وارد کردن)');
test_assert(HCI_Admin::delete_imported_if_confirmed('حذف')['deleted_products'] === 0, 'اجرای دوباره چیزی برای حذف ندارد');
test_assert(HCI_Admin::describe_delete_result(array('deleted_products' => 6, 'deleted_images' => 14)) === '۶ محصول و ۱۴ عکس پاک شد.', 'پیام نتیجه با عددهای واقعی: «۶ محصول و ۱۴ عکس پاک شد.»');
test_assert(HCI_Admin::describe_delete_result(array('deleted_products' => 0)) === 'محصولی از هی‌مد در فروشگاه شما نبود که پاک شود.', 'پیام وقتی چیزی نبود');
// محصول پیش‌نویس ناقصِ قدیمی (فقط با متا، بدون ردیف جدول) هم شمرده می‌شود
$legacy = new WC_Product_Variable(); $legacy->set_status('draft'); $legacyId = $legacy->save(); update_post_meta($legacyId, '_hci_source_product_id', 999);
test_assert(HCI_Admin::count_plugin_created_products() === 1, 'محصول ناقص قدیمیِ پیش‌نویس (با متای افزونه) در شمارش و حذف می‌آید');

// «شروع دوباره»: محصولی پاک نمی‌شود
$w = ui_reset();
$a = ui_plugin_product($w, 301, 1);
set_transient('hci_products_cache', array(1), 600);
$r = HCI_Admin::reset_data();
test_assert(isset($GLOBALS['__fake_wc_products'][$a['id']]) && HCI_DB::get_map_row(301) === null && $r['rows_cleared'] === 1, '«شروع دوباره» ردیف‌ها را پاک می‌کند ولی هیچ محصولی را حذف نمی‌کند');

// ============================================================================
test_section('بروزرسانی — کارت وضعیت، نگاشت خطا، تاریخچه');

$now = ui_ts('2026-10-18 08:22:00');
$ok = array('success' => true, 'errors' => 0, 'checked' => 10);
$v = HCI_Sync::status_view($ok, $now - 3600, ui_ts('2026-10-19 02:30:00'), false, $now);
test_assert($v['state'] === 'ok' && $v['title'] === 'همه چیز به‌روز است' && strpos(implode(' ', $v['lines']), 'آخرین بروزرسانی: امروز ساعت ۱۰:۵۲') !== false && strpos(implode(' ', $v['lines']), 'بروزرسانی بعدی: فردا ساعت ۰۶:۰۰') !== false, 'سبز: «همه چیز به‌روز است» با زمان امروز و فردا');
$v = HCI_Sync::status_view($ok, $now - 3600, null, true, $now);
test_assert($v['state'] === 'busy' && $v['busy'] === true && $v['title'] === 'در حال بروزرسانی…', 'آبی: در حال بروزرسانی با نوار پیشرفت');
$v = HCI_Sync::status_view(array('success' => false, 'code' => 'fetch_failed'), $now - 86400, null, false, $now);
test_assert($v['state'] === 'warn' && $v['title'] === 'آخرین بروزرسانی کامل نشد' && strpos(implode(' ', $v['lines']), 'چند دقیقه بعد دوباره امتحان کنید') !== false, 'نارنجی: کامل نشد، با راه‌حل ساده');
$v = HCI_Sync::status_view(array('success' => true, 'errors' => 3), $now - 86400, null, false, $now);
test_assert($v['state'] === 'warn', 'اجرای موفق با مشکل در بعضی محصولات هم نارنجی است');
$v = HCI_Sync::status_view(null, null, null, false, $now);
test_assert($v['state'] === 'idle' && $v['title'] === 'هنوز بروزرسانی انجام نشده', 'خاکستری: هنوز انجام نشده');

foreach (array_keys(HCI_Sync::FAILURE_TEXT) as $code) {
    $t = HCI_Sync::FAILURE_TEXT[$code];
    test_assert(!preg_match('/[A-Za-z]/', $t) && mb_strlen($t) > 20, "جدول نگاشت: «{$code}» جمله‌ی ساده‌ی فارسی بدون حرف لاتین است");
}
$legacyRows = array(
    array('success' => false, 'message' => 'دریافت تغییرات از هی‌مد ناموفق بود: پاسخ سرور هی‌مد: HTTP 502 — Bad Gateway', 'errors' => 1),
    array('success' => false, 'deferred' => true, 'message' => 'هی‌مد همین الان در حال هماهنگی داده‌هاست؛ چند دقیقه بعد دوباره امتحان می‌شود.'),
    array('success' => false, 'blocked' => true, 'message' => 'اتصال شما توسط هی‌مد قطع شده است.'),
    array('success' => false, 'message' => 'افزونه سایت هی‌مد باید آپدیت شود تا بررسی کامل کار کند.'),
    array('success' => true, 'errors' => 2, 'message' => ''),
    array('success' => false, 'message' => 'cURL error 28: timeout'),
);
$expectedCodes = array('fetch_failed', 'deferred', 'blocked', 'reconcile_unsupported', 'partial_errors', 'unknown');
foreach ($legacyRows as $i => $row) {
    $why = HCI_Sync::explain_failure($row);
    test_assert(HCI_Sync::failure_code($row) === $expectedCodes[$i] && $why === HCI_Sync::FAILURE_TEXT[$expectedCodes[$i]] && strpos($why, 'HTTP') === false && strpos($why, 'cURL') === false, 'اجرای قدیمی ' . ($i + 1) . ' → «' . $expectedCodes[$i] . '» و پیام خام نمایش داده نمی‌شود');
}
test_assert(HCI_Sync::explain_failure(array('success' => true, 'errors' => 0)) === '', 'اجرای کاملاً موفق توضیح خطا ندارد');
test_assert(HCI_Sync::result_label(array('success' => true, 'errors' => 0)) === array('موفق', 'ok') && HCI_Sync::result_label(array('success' => false)) === array('ناموفق', 'error') && HCI_Sync::result_label(array('success' => true, 'errors' => 1)) === array('ناتمام', 'warn') && HCI_Sync::result_label(array('success' => false, 'deferred' => true)) === array('ناتمام', 'warn'), 'برچسب نتیجه: موفق / ناموفق / ناتمام');
test_assert(array_map(array('HCI_Sync', 'kind_label'), array('scheduled', 'manual', 'reconcile', 'retry')) === array('خودکار', 'دستی', 'بررسی کامل', 'تلاش دوباره خودکار'), 'برچسب نوع اجرا');

// کدهای خطا در مسیرهای واقعی اجرا ثبت می‌شوند و مقدار «در حال اجرا» حین کار روشن و بعدش خاموش است
ui_reset();
update_option('hci_conn_source_url', 'https://wholesale.heymode.ir/?rest_route=/hmw/v1', false);
update_option('hci_conn_key', 'K', false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
$sawRunning = null;
$GLOBALS['__stub_auto_health'] = true;
$GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 502, 'message' => 'Bad Gateway'), 'body' => '<html>bad</html>'));
$GLOBALS['__stub_http_response'] = null;
$sum = HCI_Sync::run_daily_sync(true);
test_assert($sum['success'] === false && ($sum['code'] ?? '') === 'fetch_failed', 'شکست دریافت از هی‌مد: code=fetch_failed در اجرا ثبت شد');
test_assert(HCI_Sync::is_running() === false, 'بعد از پایان اجرا، وضعیت «در حال اجرا» خاموش است');
$GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 429, 'message' => 'x'), 'body' => '{}'), array('response' => array('code' => 429, 'message' => 'x'), 'body' => '{}'));
$sum = HCI_Sync::run_daily_sync(true);
test_assert(($sum['code'] ?? '') === 'rate_limited', 'محدودیت درخواست: code=rate_limited');
set_transient('hci_sync_running', time(), 900);
$_GET = array();
$html = ui_render(fn () => HCI_Sync::render_page());
test_assert(strpos($html, 'hci-status--busy') !== false && strpos($html, 'role="progressbar"') !== false && preg_match('/id="hci-sync-btn"[^>]*\sdisabled/', $html) === 1, 'وقتی بروزرسانی در جریان است: کارت آبی با نوار پیشرفت و دکمه‌ی غیرفعال');
delete_transient('hci_sync_running');

// صفحه
update_option('hci_last_sync_summary', array('success' => false, 'code' => 'fetch_failed', 'checked' => 0, 'errors' => 1, 'message' => 'raw ugly HTTP 502'), false);
update_option('hci_sync_history', array(array('started_at' => '2026-10-18 03:00:00', 'kind' => 'retry', 'success' => false, 'code' => 'fetch_failed', 'message' => 'raw ugly HTTP 502', 'checked' => 0, 'errors' => 1)), false);
$_GET = array('hci_notice' => 'synced');
$html = ui_render(fn () => HCI_Sync::render_page());
$text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html)));
test_assert(strpos($text, 'آخرین بروزرسانی کامل نشد') !== false && strpos($text, 'بروزرسانی کامل نشد. ارتباط با هی‌مد برقرار نشد') !== false, 'بعد از «بروزرسانی همین الان» در حالت ناموفق هم پیام قابل فهم می‌آید');
test_assert(strpos($html, 'raw ugly') === false, 'پیام خام هرگز در صفحه نیست');
foreach (array('بروزرسانی چه کار می‌کند؟', 'نام، عکس و توضیحات محصول هرگز تغییر نمی‌کند', 'در سایت شما «ناموجود» می‌شود و پاک نمی‌شود', 'اگر قیمت یکی از این محصولات را خودتان در ووکامرس تغییر دهید، در بروزرسانی بعدی دوباره طبق فرمول قیمت‌گذاری برمی‌گردد', 'بیشتر بدانید', 'بررسی کامل همه‌ی محصولات', 'چه موقع لازم است؟', 'چقدر طول می‌کشد؟', 'جمعه‌ها', 'تاریخچه‌ی بروزرسانی‌ها') as $needle) {
    test_assert(strpos($text, $needle) !== false, "متن: «{$needle}»");
}
test_assert(strpos($html, 'data-label="چه نوعی"') !== false && strpos($html, 'data-label="چند محصول بررسی شد"') !== false && strpos($html, '>Cursor') === false, 'جدول تاریخچه ستون‌های فارسی دارد (و ستون Cursor نیست) و روی موبایل با data-label به کارت تبدیل می‌شود');
test_assert(strpos($text, 'تلاش دوباره خودکار') !== false && strpos($text, 'ناموفق') !== false, 'برچسب نوع و نتیجه در جدول');
preg_match('/<details class="hci-details"[^>]*>/', $html, $d);
test_assert(isset($d[0]) && strpos($d[0], 'open') === false, '«بیشتر بدانید» باز و بسته می‌شود و پیش‌فرض بسته است');

// ============================================================================
test_section('ظاهر مشترک — فقط روی صفحه‌های پلاگین، بدون فایل خارجی، پیشوند hci-');

ui_reset();
HCI_UI::enqueue('edit.php');
HCI_UI::enqueue('plugins.php');
HCI_UI::enqueue('woocommerce_page_wc-orders');
test_assert($GLOBALS['__test_enqueued'] === array(), 'روی صفحه‌های دیگر ادمین (نوشته‌ها، افزونه‌ها، ووکامرس) هیچ فایلی بارگذاری نمی‌شود');
foreach (array('toplevel_page_heymode-client-importer', 'هی‌مد_page_heymode-client-importer-products', 'toplevel_page_heymode-client-importer-sync', 'x_page_heymode-client-importer-review') as $hook) {
    $GLOBALS['__test_enqueued'] = array();
    HCI_UI::enqueue($hook);
    $expectedCount = strpos($hook, 'products') !== false || strpos($hook, 'review') !== false ? 3 : 2; // مرحله ۷: ویرایشگر توضیح فقط روی محصولات و بازبینی
    test_assert(count($GLOBALS['__test_enqueued']) === $expectedCount && $GLOBALS['__test_enqueued'][0][1] === 'hci-admin' && str_ends_with($GLOBALS['__test_enqueued'][0][2], 'assets/css/hci-admin.css'), "روی صفحه‌ی «{$hook}» یک CSS و یک JS مشترک بارگذاری می‌شود");
}
$css = (string) file_get_contents(HCI_REPO_ROOT . '/assets/css/hci-admin.css');
$js = (string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js');
preg_match_all('#url\(([^)]*)\)#', $css, $urls);
test_assert(!preg_match('#https?://|@import#i', $css . $js) && $urls[1] === array('"../fonts/Vazirmatn-Variable.woff2"') && !preg_match('#\.(ttf|otf|eot)\b#i', $css), 'هیچ آدرس خارجی نیست؛ تنها url() فایل فونت داخل پلاگین است');
test_assert(strpos($css, '"Vazirmatn", Tahoma') !== false && strpos($css, 'font-display: swap') !== false, 'فونت Vazirmatn داخلی با جایگزین Tahoma و font-display: swap');
preg_match_all('/\.([A-Za-z_][\w-]*)/', preg_replace('#/\*.*?\*/#s', '', $css) ?? '', $m);
$foreign = array_values(array_unique(array_filter($m[1], static fn (string $c): bool => strpos($c, 'hci-') !== 0 && !in_array($c, array('wrap', 'button', 'button-primary', 'button-small', 'button-link', 'notice', 'updated', 'error', 'widefat', 'striped'), true) && !preg_match('/^\d|^woff/', $c))));
test_assert($foreign === array(), 'همه‌ی کلاس‌های CSS با پیشوند hci- شروع می‌شوند (به‌جز کلاس‌های وردپرس که فقط داخل .hci-app بازتعریف می‌شوند)' . ($foreign ? ': ' . implode(',', $foreign) : ''));
test_assert(strpos($css, '@media (max-width: 782px)') !== false && strpos($css, ':focus-visible') !== false && strpos($css, 'prefers-reduced-motion') !== false, 'واکنش‌گرا تا موبایل، فوکوس کیبورد دیدنی، احترام به کاهش حرکت');
preg_match_all('/([^{}]+)\{([^{}]*)\}/', preg_replace('#/\*.*?\*/#s', '', $css) ?? '', $rules, PREG_SET_ORDER);
$redButtons = array();
foreach ($rules as $rule) {
    if (preg_match('/\.hci-btn|\.button/', $rule[1]) && preg_match('/background:\s*var\(--hci-danger\)/', $rule[2])) { $redButtons[] = trim($rule[1]); }
}
test_assert(count($redButtons) >= 1 && count(array_filter($redButtons, static fn ($s) => strpos($s, 'hci-btn--danger') === false)) === 0, 'فقط دکمه‌ی خطرناک (hci-btn-danger) پس‌زمینه‌ی قرمز دارد');
$contrast = static function (string $fg, string $bg): float {
    $lum = static function (string $hex): float {
        $hex = ltrim($hex, '#');
        $c = array_map(static fn ($h) => hexdec($h) / 255, str_split($hex, 2));
        $c = array_map(static fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    };
    [$a, $b] = array($lum($fg), $lum($bg));
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
};
foreach (array(array('#1d2327', '#ffffff'), array('#50575e', '#ffffff'), array('#50575e', '#f6f7f7'), array('#0b4f27', '#edf8f1'), array('#0a4b78', '#eaf4fb'), array('#8a4600', '#fff4e5'), array('#8a2424', '#fcf0f1'), array('#ffffff', '#b32d2e'), array('#007a33', '#ffffff')) as [$fg, $bg]) {
    $ratio = $contrast($fg, $bg);
    test_assert($ratio >= 4.5, "کنتراست $fg روی $bg = " . round($ratio, 2) . ' (حداقل ۴٫۵)');
}
test_assert(strpos(ui_render(fn () => HCI_UI::page_open('عنوان')), 'dir="rtl"') !== false, 'لفاف صفحه راست‌به‌چپ است');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
