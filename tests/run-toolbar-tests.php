<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۷ کار ۱: نوار فیلتر و جستجوی صفحه‌ی محصولات (PHP " . PHP_VERSION . ")\n";

hci_test_reset_wc_fakes();
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
$GLOBALS['__test_options'] = array();
$GLOBALS['__test_current_user_id'] = 12;
update_option('hci_conn_source_url', 'https://x.invalid/wp-json/hmw/v1', false);
update_option('hci_conn_key', 'k', false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);

$items = array();
for ($i = 1; $i <= 2214; $i++) {
    $items[] = array('source_product_id' => $i, 'name' => ($i % 2 ? 'رژ لب ' : 'کرم ') . $i, 'sku' => 'hmp-' . $i, 'price' => '1000', 'stock_status' => $i % 3 ? 'instock' : 'outofstock', 'stock_quantity' => null,
        'product_type' => 'simple', 'image_url' => null, 'category_path' => array(array('id' => 7, 'name' => 'آرایش', 'slug' => 'a', 'parent_id' => null)), 'variations' => array());
}
set_transient('hci_products_cache', $items, 600);
function tb_render(array $get): string { $_GET = $get; ob_start(); HCI_Products::render_grid_page(); return (string) ob_get_clean(); }

$html = tb_render(array('page' => 'heymode-client-importer-products'));
$text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<script\b.*?</script>|<style\b.*?</style>#s', ' ', $html))));

test_section('چیدمان نوار: کارت سفید، فیلدهای برچسب‌دار، آیکون‌ها');
test_assert(strpos($html, 'class="hci-panel hci-toolbar"') !== false && strpos($html, 'class="hci-filters"') !== false, 'نوار بالا یک کارت (hci-panel) است');
test_assert(preg_match('#<span class="hci-input-icon"><svg[^>]*aria-hidden="true".*?</svg><input type="search" id="hci-search" name="s"[^>]*placeholder="جستجو در نام، کد یا رنگ محصول"#su', $html) === 1, 'جستجو: فیلد با آیکون ذره‌بین و راهنمای «جستجو در نام، کد یا رنگ محصول»');
foreach (array('hci-search' => 'جستجو در نام، کد یا رنگ محصول', 'hci-category' => 'دسته‌ها', 'hci-stock' => 'وضعیت انبار', 'hci-sort' => 'ترتیب') as $id => $label) {
    test_assert(preg_match('#<label for="' . $id . '"[^>]*>' . preg_quote($label, '#') . '</label>#u', $html) === 1, "فیلد «{$label}» برچسب دارد");
}
test_assert(substr_count($html, 'class="hci-select"') === 3 && substr_count($html, 'expand_more') + substr_count($html, 'viewBox') > 3, 'سه لیست انتخابی هرکدام با فلش (زمینه‌ی پر مثل سایر فیلدها)');
test_assert(strpos($html, '<label class="hci-check"><input type="checkbox" name="only_not_imported" value="1" > فقط واردنشده‌ها</label>') !== false, 'چک‌باکس «فقط واردنشده‌ها» با کلاس هماهنگ');
test_assert(preg_match('#<button type="submit" class="hci-btn hci-btn--primary" id="hci-filter-apply">.*?اعمال فیلتر</button>\s*<a href="[^"]+" class="hci-btn">پاک کردن فیلترها</a>#su', $html) === 1, '«اعمال فیلتر» اصلی و «پاک کردن فیلترها» ثانویه، کنار هم در یک گروه');
test_assert(strpos($html, 'class="hci-filters__actions"') !== false, 'هر دو دکمه در یک گروه (hci-filters__actions)');

test_section('«دریافت دوباره از هی‌مد» جدا از فیلترها، با توضیح');
test_assert(preg_match('#<form method="post"[^>]*class="hci-refresh" id="hci-refresh-form">.*?hci_refresh_products.*?دریافت دوباره از هی‌مد</button><span class="hci-help">فهرست محصولات را دوباره از هی‌مد می‌گیرد\.</span>#su', $html) === 1, 'فرم جدا با آیکون، دکمه‌ی ثانویه و یک خط توضیح');
$filterFormEnd = strpos($html, '</form>', strpos($html, 'id="hci-filter-form"'));
test_assert(strpos($html, 'hci-refresh-form') > $filterFormEnd, 'دکمه‌ی دریافت دوباره بیرون از فرم فیلتر (وسط فیلترها نیست)');

test_section('شمارنده‌ی نتایج: یک خط خوانا');
test_assert(strpos($text, '۲٬۲۱۴ محصول پیدا شد') !== false && strpos($html, 'id="hci-result-count" role="status"') !== false, '«۲٬۲۱۴ محصول پیدا شد» جدا از دکمه‌ها (نه چسبیده به آن‌ها)');
test_assert(strpos($text, 'تعداد نتایج') === false, 'قالب قدیمی «تعداد نتایج: …» رفت');

test_section('نوار انتخاب و «انتخاب همه»');
test_assert(preg_match('#<div class="hci-gridhead"><label class="hci-check"><input type="checkbox" id="hci-select-all-page"> انتخاب همه در این صفحه</label></div>#u', $html) === 1, '«انتخاب همه در این صفحه» بالای شبکه');
test_assert(preg_match('#<div class="hci-selbar" id="hci-selbar" hidden role="region"#', $html) === 1, 'نوار انتخاب تا وقتی چیزی انتخاب نشده پنهان است');
test_assert(strpos($html, 'id="hci-selection-counter"') !== false && strpos($html, 'id="hci-clear-selection"') !== false && preg_match('#class="hci-selbar".*?مرحله بعد ←#su', $html) === 1, 'نوار شامل شمارنده، «پاک کردن انتخاب‌ها» و «مرحله بعد»');
$src = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-products.php');
test_assert(strpos($src, "' محصول انتخاب شده'") !== false && strpos($src, 'bar.hidden = count === 0') !== false, 'JS: متن «N محصول انتخاب شده» (رقم فارسی) و نمایش نوار فقط با حداقل یک انتخاب');
test_assert(strpos($src, 'name="selection_json"') !== false && strpos($src, "id=\"hci-grid-form\"") !== false && strpos($src, "'hci_next_step'") !== false, 'انتقال به مرحله‌ی بعد دست‌نخورد (فرم، nonce، selection_json)');

test_section('موبایل: فیلترها پشت دکمه‌ی «فیلترها»، نشان تعداد فیلتر فعال');
test_assert(preg_match('#<button type="button" class="hci-btn hci-filter-toggle" id="hci-filter-toggle" aria-expanded="false" aria-controls="hci-filter-sheet">.*?فیلترها</button>#su', $html) === 1 && strpos($html, 'class="hci-badge"') === false, 'دکمه‌ی «فیلترها» با aria-expanded؛ بدون فیلتر فعال نشانی ندارد');
$h2 = tb_render(array('page' => 'heymode-client-importer-products', 'category' => '7', 'stock' => 'instock', 'only_not_imported' => '1', 'sort' => 'cheapest'));
test_assert(preg_match('#class="hci-badge" aria-label="۴ فیلتر فعال">۴</span>#u', $h2) === 1, 'چهار فیلتر فعال ⇒ نشان «۴»');
$h3 = tb_render(array('page' => 'heymode-client-importer-products', 'stock' => 'outofstock'));
test_assert(strpos($h3, 'aria-label="۱ فیلتر فعال">۱</span>') !== false, 'یک فیلتر فعال ⇒ نشان «۱»');
$css = (string) file_get_contents(HCI_REPO_ROOT . '/assets/css/hci-admin.css');
$js = (string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js');
test_assert(strpos($css, '.hci-js .hci-filter-sheet') !== false && strpos($css, 'border-radius: 16px 16px 0 0') !== false && strpos($css, 'safe-area-inset-bottom') !== false, 'CSS: ورقه‌ی پایین با safe-area؛ بدون JS فیلترها همیشه دیده می‌شوند (کلاس hci-js فقط با JS)');
test_assert(strpos($js, 'Escape') !== false && strpos($js, 'aria-expanded') !== false && strpos($js, 'hci-is-open') !== false, 'JS: باز و بسته‌شدن، Escape، aria-expanded');
test_assert(strpos($css, '.hci-selbar { position: fixed') !== false && strpos($css, 'hci-has-selection { padding-bottom') !== false, 'موبایل: نوار انتخاب پایین صفحه چسبیده و فضای خالی برای نپوشاندن محتوا');
test_assert(preg_match('/\.hci-app input\[type="checkbox"\]\s*\{[^}]*width: 20px; height: 20px/', $css) === 1, 'چک‌باکس ۲۰ پیکسلی هماهنگ');
test_assert(strpos($css, 'accent-color') !== false && strpos($css, 'outline: 2px solid rgba(56, 88, 233, 0.5)') !== false, 'فوکوس ظریف دو پیکسلی');

test_section('حالت‌ها: بدون نتیجه، بارگذاری، صفحه‌بندی');
$none = tb_render(array('page' => 'heymode-client-importer-products', 's' => 'محصول-ناموجود'));
$nt = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($none)));
test_assert(strpos($nt, 'محصولی با این فیلتر پیدا نشد') !== false && strpos($nt, '۰ محصول پیدا شد') !== false && substr_count($none, 'پاک کردن فیلترها') >= 2 && strpos($none, 'id="hci-grid-form"') === false, 'بدون نتیجه: «محصولی با این فیلتر پیدا نشد» و دکمه‌ی پاک کردن فیلترها؛ بدون شبکه');
test_assert(strpos($js, 'hci-is-loading') !== false && strpos($css, '.hci-btn.hci-is-loading .hci-icon') !== false, 'حالت «در حال بارگذاری» برای اعمال فیلتر و دریافت دوباره (آیکون چرخان)');
test_assert(strpos($html, 'class="hci-pagination"') !== false && preg_match('/\.hci-app \.hci-pagination a, \.hci-app \.hci-pagination strong \{[^}]*min-width: 44px; height: 44px/', $css) === 1, 'صفحه‌بندی هماهنگ با سبک (هدف لمسی ۴۴)');

test_section('منطق فیلتر دست‌نخورده');
$only = tb_render(array('page' => 'heymode-client-importer-products', 's' => 'رژ', 'stock' => 'outofstock'));
$onlyText = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($only)));
$expected = 0; foreach ($items as $it) { if (mb_stripos($it['name'], 'رژ') !== false && $it['stock_status'] === 'outofstock') { $expected++; } }
test_assert(strpos($onlyText, HCI_UI::number($expected) . ' محصول پیدا شد') !== false, 'جستجو + وضعیت انبار هنوز همان نتیجه‌ی قبلی را می‌دهد (' . $expected . ' محصول)');
$_GET = array();

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
