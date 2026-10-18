<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۷ کار ۳: حذف خط‌های دارای نام برند از توضیح کوتاه (PHP " . PHP_VERSION . ")\n";

function bf(string $html): array { return HCI_Brand_Filter::filter($html); }

// ============================================================================
test_section('باید حذف شود: اصطلاح‌های مختلف (هر کدام در یک خط جدا کنار یک خط سالم)');
$must = array(
    'فروشگاه هی‌مد' => 'نیم‌فاصله', 'فروشگاه هی مد' => 'فاصله', 'فروشگاه هیمد' => 'بدون فاصله', 'فروشگاه هي مد' => 'ی عربی', "فروشگاه هی\u{00A0}مد" => 'فاصله‌ی غیرشکن',
    'فروشگاه هـی‌مـد' => 'کشیده', 'خرید از هی‌مد' => 'جمله‌ی عادی', 'Hey Mode' => 'لاتین', 'HEY MODE shop' => 'بزرگ', 'HeyMode' => 'چسبیده', 'hey-mode' => 'خط‌تیره', 'heymode' => 'کوچک',
    'visit heymode.ir now' => 'دامنه', 'https://wholesale.heymode.ir/product/12' => 'آدرس', 'wholesale.heymode.ir' => 'زیردامنه', 'هی‌مد.' => 'نقطه', '«هی‌مد»' => 'گیومه', 'هی‌مد، بهترین' => 'ویرگول',
);
foreach ($must as $text => $label) {
    $r = bf('<p>محصول عالی</p><p>' . $text . '</p>');
    test_assert($r['html'] === '<p>محصول عالی</p>' && count($r['removed']) === 1, "[{$label}] «" . $text . '» حذف شد و خط سالم ماند');
}

// ============================================================================
test_section('نباید حذف شود: کلمه‌های عادی (مرز کلمه)');
$mustNot = array('محصولات های مد روز', 'ماهی مد', 'مد', 'مدل جدید', 'مدیریت فروشگاه', 'مدی', 'این مدل خوب است', 'هی مدیر', 'هیمدی', 'های مد', 'Hey, mode of use', 'heymodel', 'Hey Modern', 'they mode', 'پیراهن مد روز بهار', 'ماهی‌مد', 'شاه‌مد');
foreach ($mustNot as $text) {
    $r = bf('<p>' . $text . '</p>');
    test_assert($r['html'] === '<p>' . $text . '</p>' && $r['removed'] === array(), "«{$text}» دست‌نخورد");
}

// ============================================================================
test_section('ساختارها: بلوک، فهرست، br، جدول، تودرتو');
$r = bf('<ul><li>ضدآب</li><li>فروشگاه هی‌مد</li><li>اصل</li></ul>');
test_assert($r['html'] === '<ul><li>ضدآب</li><li>اصل</li></ul>', 'li دارای نام برند حذف شد، بقیه‌ی فهرست ماند');
$r = bf('<p>سلام</p><ul><li>هی مد</li></ul><p>خداحافظ</p>');
test_assert($r['html'] === '<p>سلام</p><p>خداحافظ</p>' && $r['removed'] === array('هی مد'), 'فهرستی که همه‌ی li‌هایش حذف شد، خودش هم حذف شد');
$r = bf('<ol><li>Hey Mode</li><li>heymode.ir</li></ol><p>x</p>');
test_assert($r['html'] === '<p>x</p>' && count($r['removed']) === 2, 'فهرست شماره‌دار کاملاً حذف شد');
$r = bf('اول<br>هی‌مد<br>سوم');
test_assert($r['html'] === 'اول<br>سوم', 'بخش بین دو br حذف شد');
$r = bf('<p>خط اول<br>فروشگاه هی‌مد<br>خط سوم</p>');
test_assert($r['html'] === '<p>خط اول<br>خط سوم</p>' && $r['removed'] === array('فروشگاه هی‌مد'), 'داخل یک p، فقط بخش دارای نام برند حذف شد (نه کل p)');
$r = bf('<div><p>الف</p><div><p>ب هی‌مد</p><p>ج</p></div></div>');
test_assert($r['html'] === '<div><p>الف</p><div><p>ج</p></div></div>', 'بلوک‌های تودرتو');
$r = bf('<h2>درباره‌ی هی‌مد</h2><p>متن</p>');
test_assert($r['html'] === '<p>متن</p>', 'عنوان h2 حذف شد');
$r = bf('<table><tr><td>رنگ</td><td>آبی</td></tr><tr><td>تولید: هی‌مد</td></tr></table>');
test_assert(strpos($r['html'], 'هی‌مد') === false && strpos($r['html'], 'آبی') !== false && count($r['removed']) === 1, 'سلول td حذف شد و ردیف خالی هم رفت');
$r = bf('<p>سلام <strong>هی‌مد</strong> عزیز</p><p>باقی</p>');
test_assert($r['html'] === '<p>باقی</p>', 'تگ درون‌خطی داخل خط: کل خط حذف شد');
$r = bf('<p><a href="https://heymode.ir/x">بیشتر</a></p><p>ok</p>');
test_assert($r['html'] === '<p>ok</p>', 'لینکی که آدرسش دامنه‌ی برند است (متن لینک بی‌ربط) حذف شد');
$r = bf('<p>متن فارسی <em>تو در تو <strong>و <u>عمیق</u></strong></em></p><p>هی‌مد</p>');
test_assert($r['html'] === '<p>متن فارسی <em>تو در تو <strong>و <u>عمیق</u></strong></em></p>', 'متن فارسی با تگ‌های تودرتو سالم ماند');
$r = bf('<p>تصویر <img src="a.jpg"></p>');
test_assert($r['html'] === '<p>تصویر <img src="a.jpg"></p>' && $r['removed'] === array(), 'بدون نام برند ⇒ هیچ تغییری (حتی در قالب)');
foreach (array('', '   ', '<p></p>', 'متن ساده بدون برند') as $same) {
    test_assert(bf($same)['html'] === $same, 'ورودی بدون برند/خالی عیناً برمی‌گردد: «' . $same . '»');
}
$r = bf('خط اول هی‌مد');
test_assert($r['html'] === '' && count($r['removed']) === 1, 'متن ساده‌ی بدون تگ که همه‌اش نام برند دارد ⇒ خالی');
$r = bf('<p>فروشگاه هی‌مد</p>');
test_assert($r['html'] === '', 'اگر همه‌چیز حذف شد خروجی خالی است');
test_assert(bf('<p>یک</p><p>هی‌مد</p><p>دو</p><p>Hey Mode</p>')['removed'] === array('هی‌مد', 'Hey Mode'), 'خط‌های حذف‌شده به‌ترتیب برگردانده می‌شود (برای هشدار)');

// ============================================================================
test_section('فهرست اصطلاح‌ها قابل افزودن است (فیلتر hci_brand_terms)');
function apply_filters($hook, $value) { return $hook === 'hci_brand_terms' && !empty($GLOBALS['__extra_term']) ? array_merge($value, array($GLOBALS['__extra_term'])) : $value; }
test_assert(bf('<p>فروشگاه آلفا</p>')['removed'] === array(), 'بدون افزودن، «آلفا» حذف نمی‌شود');
$GLOBALS['__extra_term'] = 'آلفا';
test_assert(bf('<p>فروشگاه آلفا</p><p>ok</p>')['html'] === '<p>ok</p>', 'با فیلتر، اصطلاح تازه اضافه شد');
$GLOBALS['__extra_term'] = '';

// ============================================================================
test_section('ورود: آخرین مرحله قبل از ذخیره؛ نام محصول دست‌نخورد، فقط گزارش');
hci_test_reset_wc_fakes();
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
$GLOBALS['__test_options'] = array();
HCI_Pricing::save(0.0, 0.0, 'publish');
$payload = array('name' => 'رژ لب هی‌مد ویژه', 'short_description' => '<p>ضدآب</p><p>فروشگاه هی‌مد</p><ul><li>Hey Mode</li></ul>', 'featured_image' => null, 'images' => array(), 'category_path' => array(),
    'product_type' => 'simple', 'sku' => 'hmp-3', 'price' => '1000', 'stock_quantity' => null, 'stock_status' => 'instock', 'variations' => array());
HCI_DB::queue_import(3, 'hmp-3', (string) wp_json_encode($payload));
HCI_Import::process_import_action(3);
$row = HCI_DB::get_map_row(3);
$p = wc_get_product((int) $row['dest_product_id']);
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && $p->get_short_description() === '<p>ضدآب</p>', 'توضیح کوتاه ذخیره‌شده: فقط «<p>ضدآب</p>»');
test_assert($p->get_name() === 'رژ لب هی‌مد ویژه', 'نام محصول حتی با نام برند دست‌نخورد');
$log = json_encode(HCI_Log::all(), JSON_UNESCAPED_UNICODE);
test_assert(strpos($log, 'brand_removed_from_short_description') !== false && strpos($log, 'brand_term_in_name') !== false, 'در گزارش فنی ثبت شد: خط‌های حذف‌شده و وجود برند در نام (بدون حذف)');
// ویرایش کارمند: عبارت برند در ویرایشگر خودش هم حذف می‌شود
$edited = array_merge($payload, array('sku' => 'hmp-4', 'name' => 'ساده', 'short_description' => '<p>متن من</p><p>این را از Hey-Mode خریدم</p>'));
HCI_DB::queue_import(4, 'hmp-4', (string) wp_json_encode($edited));
HCI_Import::process_import_action(4);
test_assert(wc_get_product((int) HCI_DB::get_map_row(4)['dest_product_id'])->get_short_description() === '<p>متن من</p>', 'عبارتی که خودِ کارمند در ویرایش نوشته هم هنگام ورود حذف می‌شود');
// پاسخ مسیر «وارد کردن همه» تعداد را می‌دهد
$edited['sku'] = 'hmp-5';
HCI_DB::queue_import(5, 'hmp-5', (string) wp_json_encode($edited));
$GLOBALS['__test_current_user_can'] = true;
try { HCI_Import::ajax_import_next(); } catch (RuntimeException $e) {}
$resp = $GLOBALS['__test_last_json_response'];
test_assert(($resp['data']['brand_removed'] ?? 0) >= 1, 'پاسخ «وارد کردن همه» شمار خط‌های حذف‌شده را برای پیام نتیجه می‌دهد');
$src = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-products.php');
test_assert(strpos($src, "' محصول، بخشی که نام هی‌مد داشت حذف شد.'") !== false, 'پیام نتیجه: «از توضیح N محصول، بخشی که نام هی‌مد داشت حذف شد»');

// ============================================================================
test_section('جدول بازبینی و مودال: هشدار زرد «بخشی از توضیح حذف شد» با خط‌های حذف‌شده');
$GLOBALS['__test_current_user_id'] = 8;
$m = new ReflectionMethod('HCI_Products', 'build_product_json_entry'); $m->setAccessible(true);
$entry = $m->invoke(null, array('source_product_id' => 21, 'name' => 'رژ', 'sku' => 'hmp-21', 'price' => '100', 'image_url' => null, 'product_type' => 'simple', 'short_description' => '<p>خوب</p><p>فروشگاه هی‌مد</p>'));
test_assert($entry['short_description'] === '<p>خوب</p>' && $entry['brand_removed'] === array('فروشگاه هی‌مد'), 'ورودی مودال/انتخاب: توضیح تمیز و خط‌های حذف‌شده ثبت شد');
set_transient('hci_selection_8', array('21' => array_merge($entry, array('source_product_id' => 21, 'category_names' => array(), 'images' => array(), 'featured_image' => null, 'variations' => array(), 'stock_status' => 'instock')),
    '22' => array('source_product_id' => 22, 'name' => 'دوم', 'sku' => 'hmp-22', 'price' => '100', 'product_type' => 'simple', 'variations' => array(), 'category_names' => array(), 'images' => array(), 'featured_image' => null, 'short_description' => '<p>اصل</p><p>Hey Mode</p>', 'stock_status' => 'instock'),
    '23' => array('source_product_id' => 23, 'name' => 'سوم', 'sku' => 'hmp-23', 'price' => '100', 'product_type' => 'simple', 'variations' => array(), 'category_names' => array(), 'images' => array(), 'featured_image' => null, 'short_description' => '<p>تمیز</p>', 'stock_status' => 'instock')), 600);
$_GET = array('page' => 'heymode-client-importer-review');
ob_start(); HCI_Products::render_review_page(); $html = (string) ob_get_clean();
test_assert(substr_count($html, 'بخشی از توضیح حذف شد') === 2, 'هشدار فقط روی دو ردیف دارای برند (نه ردیف تمیز)');
test_assert(strpos($html, '<li>فروشگاه هی‌مد</li>') !== false && strpos($html, '<li>Hey Mode</li>') !== false, 'با کلیک (details) خط‌های حذف‌شده دیده می‌شود');
test_assert(preg_match('#<textarea class="hci-review-desc"[^>]*>(?:(?!</textarea>).)*(هی‌مد|Hey Mode)#su', $html) === 0, 'متن خود textarea بازبینی دیگر نام برند ندارد');
test_assert(strpos($html, '&lt;p&gt;خوب&lt;/p&gt;') !== false, 'توضیح تمیز در ویرایشگر است');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
