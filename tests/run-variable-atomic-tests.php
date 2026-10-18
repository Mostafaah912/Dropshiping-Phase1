<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — ریشه‌ی خطای تنوع‌ها، ورود «همه یا هیچ» محصول متغیر، مهاجرت محصولات ناقص قبلی (PHP " . PHP_VERSION . ")\n";
HCI_Source_Client::configure_delays_for_tests(0, 0);

function va_reset(): Fake_WPDB {
    hci_test_reset_wc_fakes();
    $w = hci_test_create_product_map_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array();
    $GLOBALS['__fake_wc_on_variation_save'] = null;
    $GLOBALS['__fake_on_sideload'] = null;
    HCI_Pricing::save(0.0, 0.0, 'publish');
    return $w;
}

/** @param array<int,array{0:string,1:string}[]> $combos هر عضو: لیست (نام، گزینه) یک تنوع */
function va_payload(array $combos, array $overrides = array(), ?string $variation_sku_mode = 'inherit', string $parent_sku = 'hmp-8860'): array {
    $variations = array();
    $i = 0;
    foreach ($combos as $combo) {
        $i++;
        $attrs = array();
        foreach ($combo as [$name, $option]) {
            $attrs[] = array('name' => $name, 'option' => $option);
        }
        $sku = null;
        if ($variation_sku_mode === 'inherit') {
            $sku = $parent_sku; // ووکامرس مبدا برای تنوع بدون SKU، SKU والد را برمی‌گرداند
        } elseif ($variation_sku_mode === 'own') {
            $sku = $parent_sku . '-' . $i;
        } elseif ($variation_sku_mode === 'same') {
            $sku = $parent_sku . '-X'; // همه‌ی تنوع‌ها یک SKU مشترک (غیر از والد)
        }
        $variations[] = array(
            'variation_id' => 1000 + $i, 'attributes' => $attrs, 'price' => (string) (319951 + $i * 1000),
            'stock_quantity' => null, 'stock_status' => 'instock', 'sku' => $sku,
        );
    }
    return array_merge(array(
        'name' => 'رژ لب پیل‌آف استخری اولی بولا', 'short_description' => '', 'featured_image' => null, 'images' => array(),
        'category_path' => array(), 'product_type' => 'variable', 'sku' => $parent_sku, 'price' => null,
        'stock_quantity' => null, 'stock_status' => 'instock', 'variations' => $variations,
    ), $overrides);
}

function va_single(string $name, array $options): array {
    return array_map(static fn ($o) => array(array($name, (string) $o)), $options);
}

function va_run(int $id, array $payload): array {
    HCI_DB::queue_import($id, $payload['sku'] ?? null, (string) wp_json_encode($payload));
    HCI_Import::process_import_action($id);
    return HCI_DB::get_map_row($id);
}

function va_of_type(string $type): array {
    return array_filter($GLOBALS['__fake_wc_products'], static fn ($p) => $p['type'] === $type);
}

function va_log_text(): string {
    return (string) json_encode(HCI_Log::all(), JSON_UNESCAPED_UNICODE);
}

// ============================================================================
test_section('ریشه‌ی علت (فرضیه ۳) — SKU تنوع برابر SKU والد است و ووکامرس exception می‌دهد');

va_reset();
// بازتولید دقیق رفتار قبلی: والد با SKU مقصد ذخیره می‌شود، بعد تنوعِ تازه همان SKU را می‌گیرد.
$parent = new WC_Product_Variable();
$parent->set_sku('vsp-8860');
$parent->save();
$caught = null;
try {
    $v = new WC_Product_Variation();
    $v->set_sku(HCI_Import::transform_sku('hmp-8860'));
} catch (WC_Data_Exception $e) {
    $caught = $e;
}
test_evidence('خطای ووکامرس هنگام set_sku تنوع با SKU والد', $caught ? array('code' => $caught->getErrorCode(), 'message' => $caught->getMessage()) : null);
test_assert($caught !== null && $caught->getErrorCode() === 'product_invalid_sku' && $caught->getMessage() === 'Invalid or duplicated SKU.', 'کد قدیمی (set_sku با vsp-8860 روی تنوع) همین exception را می‌داد');

// سناریوی واقعی گزارش: ۶ تنوع با گزینه‌ی عددی، همه با SKU ارثی والد
$w = va_reset();
$row = va_run(8860, va_payload(va_single('رنگ', array('۱', '۲', '۳', '۴', '۵', '۶'))));
test_evidence('ردیف بعد از اصلاح', array('status' => $row['import_status'], 'msg' => $row['error_message'], 'variations' => count(va_of_type('variation'))));
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 6, 'بعد از اصلاح هر ۶ تنوع ساخته می‌شود و محصول imported است');
$parentId = (int) $row['dest_product_id'];
test_assert(wc_get_product($parentId)->get_sku() === 'vsp-8860', 'SKU والد حفظ شد');
$allEmpty = true;
foreach (va_of_type('variation') as $v) { $allEmpty = $allEmpty && $v['data']['sku'] === ''; }
test_assert($allEmpty, 'تنوع‌ها SKU ارثی والد را روی خودشان نگرفتند');
test_assert(strpos(va_log_text(), 'same_as_parent') !== false, 'در گزارش فنی ثبت شد که SKU به‌خاطر برابری با والد ست نشد');
test_assert(wc_get_product($parentId)->get_stock_status() === 'instock', 'والد «موجود» است (نه ناموجود مثل مشکل گزارش‌شده)');

// SKU مشترک بین تنوع‌ها (غیر از والد): اولی می‌گیرد، بقیه نه
va_reset();
$row = va_run(8861, va_payload(va_single('رنگ', array('۱', '۲', '۳')), array('sku' => 'hmp-8861'), 'same', 'hmp-8861'));
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 3, 'SKU مشترک بین تنوع‌ها مانع ساخت نشد');
$withSku = array_filter(va_of_type('variation'), static fn ($v) => $v['data']['sku'] !== '');
test_assert(count($withSku) === 1 && strpos(va_log_text(), 'duplicate_in_product') !== false, 'فقط یک تنوع SKU مشترک را گرفت و بقیه ثبت فنی شدند');

// SKU تنوع که مال یک محصول دیگر فروشگاه است
va_reset();
$other = new WC_Product_Simple();
$other->set_sku('vsp-8862-1');
$other->save();
$row = va_run(8862, va_payload(va_single('رنگ', array('الف', 'ب')), array('sku' => 'hmp-8862'), 'own', 'hmp-8862'));
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 2, 'SKU تنوع که مال محصول دیگری بود مانع ساخت نشد');
test_assert(strpos(va_log_text(), 'used_by_other_product') !== false, 'ثبت فنی: SKU مال محصول دیگر بود');

// تنوع‌هایی که SKU مستقل دارند همچنان SKU می‌گیرند
va_reset();
$row = va_run(8863, va_payload(va_single('رنگ', array('الف', 'ب', 'ج')), array('sku' => 'hmp-8863'), 'own', 'hmp-8863'));
$skus = array_map(static fn ($v) => $v['data']['sku'], array_values(va_of_type('variation')));
sort($skus);
test_assert($skus === array('vsp-8863-1', 'vsp-8863-2', 'vsp-8863-3'), 'SKU مستقل هر تنوع (با prefix مقصد) حفظ می‌شود');

// ============================================================================
test_section('فرضیه ۱ — گزینه‌های عددی خالص («۱» تا «۶» و 1 تا 6) رشته می‌مانند و به‌جای نام، شناسه‌ی term فرض نمی‌شوند');

foreach (array('ASCII' => array('1', '2', '3', '4', '5', '6'), 'فارسی' => array('۱', '۲', '۳', '۴', '۵', '۶')) as $label => $opts) {
    va_reset();
    $row = va_run(8870, va_payload(va_single('سایز', $opts), array('sku' => 'hmp-8870'), 'own', 'hmp-8870'));
    $attr = wc_get_product((int) $row['dest_product_id'])->get_attributes()[0];
    $options = $attr->get_options();
    $allStrings = count(array_filter($options, 'is_string')) === count($options);
    test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 6, "[$label] ۶ تنوع با گزینه‌ی عددی ساخته شد");
    test_assert($allStrings && $options === $opts, "[$label] گزینه‌های والد رشته‌اند و دست‌نخورده");
    $values = array_map(static fn ($v) => $v['data']['attributes'][sanitize_title('سایز')] ?? null, array_values(va_of_type('variation')));
    sort($values);
    $expected = $opts;
    sort($expected);
    test_assert($values === $expected && count(array_filter($values, 'is_string')) === 6, "[$label] مقدار attribute هر تنوع همان متن گزینه است (نه شناسه)");
    test_assert(empty($GLOBALS['__fake_wc_terms']), "[$label] هیچ term/taxonomy ای برای گزینه‌ها ساخته نشد");
}

// ============================================================================
test_section('فرضیه ۲ — مقدار attribute تنوع همان نام نمایشی گزینه است، نه slug؛ فارسی/اسلش/فاصله مشکلی ندارد');

va_reset();
$names = array('قرمز مات', 'آبی/سرمه‌ای', '01', 'XL', 'مدل A+B');
$row = va_run(8880, va_payload(va_single('رنگ و مدل', $names), array('sku' => 'hmp-8880'), 'own', 'hmp-8880'));
$key = sanitize_title('رنگ و مدل');
$values = array_map(static fn ($v) => $v['data']['attributes'][$key] ?? null, array_values(va_of_type('variation')));
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count($values) === 5 && array_diff($names, $values) === array(), 'همه‌ی ۵ گزینه با متن اصلی (نه slug) ذخیره شد');
$attr = wc_get_product((int) $row['dest_product_id'])->get_attributes()[0];
test_assert(array_diff($values, $attr->get_options()) === array(), 'کلید و مقدار attribute هر تنوع دقیقاً با گزینه‌های والد یکی است');

// ============================================================================
test_section('فرضیه ۴ — attribute محلی (نه taxonomy سراسری)');

va_reset();
$row = va_run(8881, va_payload(va_single('رنگ', array('الف', 'ب')), array('sku' => 'hmp-8881')));
$attr = wc_get_product((int) $row['dest_product_id'])->get_attributes()[0];
test_assert($attr->get_id() === 0 && $attr->get_variation() === true && empty($GLOBALS['__fake_wc_terms']), 'attribute محلی است (id صفر، بدون term)، پس مسئله‌ی term/slug عددی برایش وجود ندارد');

// ============================================================================
test_section('ترکیب دو attribute و محصول با ۱۰ تنوع');

va_reset();
$combos = array();
foreach (array('قرمز', 'آبی') as $c) { foreach (array('۱', '۲', '۳') as $sz) { $combos[] = array(array('رنگ', $c), array('سایز', $sz)); } }
$row = va_run(8890, va_payload($combos, array('sku' => 'hmp-8890')));
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 6, 'ترکیب رنگ×سایز: دقیقاً ۶ تنوع');
$pairs = array();
foreach (va_of_type('variation') as $v) { $pairs[] = $v['data']['attributes'][sanitize_title('رنگ')] . '|' . $v['data']['attributes'][sanitize_title('سایز')]; }
test_assert(count(array_unique($pairs)) === 6, 'هر ۶ ترکیب منحصربه‌فرد است');
test_assert(count(wc_get_product((int) $row['dest_product_id'])->get_attributes()) === 2, 'والد دو attribute دارد');

va_reset();
$row = va_run(8891, va_payload(va_single('سایز', range(1, 10)), array('sku' => 'hmp-8891')));
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 10, 'محصول با ۱۰ تنوع عددی کامل وارد شد');
$prices = array_map(static fn ($v) => (float) $v['data']['regular_price'], array_values(va_of_type('variation')));
test_assert(min($prices) === 320951.0 && max($prices) === 329951.0, 'قیمت هر تنوع طبق مبدا (بازه‌ی ۳۲۰٬۹۵۱ تا ۳۲۹٬۹۵۱) ثبت شد');
test_assert(count(array_filter(va_of_type('variation'), static fn ($v) => $v['data']['stock_status'] === 'instock')) === 10, 'موجودی هر ۱۰ تنوع «موجود» است');

// ============================================================================
test_section('فرضیه ۵ — ترتیب ساخت: والد با attributeهایش قبل از اولین تنوع ذخیره شده است');

va_reset();
$snapshot = null;
$GLOBALS['__fake_wc_on_variation_save'] = static function () use (&$snapshot): void {
    foreach ($GLOBALS['__fake_wc_products'] as $id => $p) {
        if ($p['type'] === 'variable') { $snapshot = array('id' => $id, 'attrs' => count($p['data']['attributes']), 'sku' => $p['data']['sku']); }
    }
};
va_run(8895, va_payload(va_single('رنگ', array('الف', 'ب')), array('sku' => 'hmp-8895')));
test_assert($snapshot !== null && $snapshot['attrs'] === 1 && $snapshot['sku'] === 'vsp-8895', 'هنگام ذخیره‌ی اولین تنوع، والد با attribute و SKU قبلاً ذخیره شده بود (ترتیب مشکلی نیست)');

// ============================================================================
test_section('فرضیه ۶ — تنوع بدون قیمت یا بدون موجودی');

va_reset();
$pl = va_payload(va_single('رنگ', array('الف', 'ب', 'ج')), array('sku' => 'hmp-8896'), 'own', 'hmp-8896');
$pl['variations'][1]['price'] = null;
$row = va_run(8896, $pl);
test_assert($row['import_status'] === HCI_DB::STATUS_PARTIAL && strpos((string) $row['error_message'], 'قیمت بعضی تنوع‌های این محصول در هی‌مد مشخص نیست') !== false, 'قیمت یک تنوع نامشخص ⇒ ناقص با پیام «قیمت بعضی تنوع‌ها مشخص نیست»');
test_assert(empty($row['dest_product_id']) && count(va_of_type('variation')) === 0 && count(va_of_type('variable')) === 0, 'تصمیم مستند: چنین محصولی اصلاً وارد فروشگاه نمی‌شود (نه والد، نه تنوع)');
test_assert(!(HCI_DB::get_map_row(8896, 1001) ?? false), 'ردیف تنوع‌های نیمه‌کاره هم پاک شد');

va_reset();
$pl = va_payload(va_single('رنگ', array('الف', 'ب')), array('sku' => 'hmp-8897'), 'own', 'hmp-8897');
foreach ($pl['variations'] as &$vv) { unset($vv['stock_status']); $vv['stock_quantity'] = null; }
unset($vv);
$row = va_run(8897, $pl);
test_assert(count(va_of_type('variation')) === 2 && !empty($row['dest_product_id']) && $row['import_status'] === HCI_DB::STATUS_PARTIAL, 'موجودی نامشخص ربطی به همه‌یا‌هیچ ندارد: تنوع‌ها ساخته می‌شوند و ردیف با پیام موجودی «ناقص» می‌ماند (رفتار قبلی)');

// ============================================================================
test_section('همه یا هیچ — شکست دائمی وسط ساخت تنوع‌ها: محصول، تنوع‌ها، تصویر تازه و دسته‌ی تازه پاک می‌شوند');

va_reset();
$pl = va_payload(va_single('رنگ', array('۱', '۲', '۳', '۴', '۵', '۶')), array(
    'sku' => 'hmp-8900', 'featured_image' => 'https://x.test/new-main.jpg', 'images' => array('https://x.test/new-main.jpg', 'https://x.test/new-gallery.jpg'),
    'category_path' => array(
        array('id' => 1, 'name' => 'آرایش', 'slug' => 'makeup', 'parent_id' => null),
        array('id' => 2, 'name' => 'تینت لب', 'slug' => 'tint', 'parent_id' => 1),
    ),
), 'own', 'hmp-8900');
// از تنوع سوم به بعد خطای واقعی ساخت (بعد از ساخته‌شدن دو تنوع)
HCI_DB::queue_import(8900, 'hmp-8900', (string) wp_json_encode($pl));
// شبیه‌سازی: وقتی دو تنوع ساخته شد، ساخت تنوع‌های بعدی (در هر دو تلاش خودکار) exception می‌دهد
$phase = 0;
$makeFail = static function () use (&$makeFail, &$phase): void {
    $phase++;
    if ($phase >= 3) { $GLOBALS['__fake_wc_variation_save_throws'] = true; }
    else { $GLOBALS['__fake_wc_on_variation_save'] = $makeFail; }
};
$GLOBALS['__fake_wc_on_variation_save'] = $makeFail;
HCI_Import::process_import_action(8900);
$row = HCI_DB::get_map_row(8900);
test_evidence('ردیف', array('status' => $row['import_status'], 'dest' => $row['dest_product_id'], 'msg' => $row['error_message']));
test_assert($row['import_status'] === HCI_DB::STATUS_PARTIAL, 'ردیف در فهرست پلاگین با وضعیت «ناقص» می‌ماند');
test_assert($row['dest_product_id'] === null && $row['dest_sku'] === null, 'dest_product_id و dest_sku خالی شد (ردیف به محصول پاک‌شده اشاره نمی‌کند)');
test_assert(strpos((string) $row['error_message'], 'بعضی تنوع‌های این محصول ساخته نشد') !== false, 'پیام ساده‌ی فارسی');
test_assert(count(va_of_type('variable')) === 0 && count(va_of_type('variation')) === 0, 'نه والد نه حتی یک تنوع در فروشگاه نمانده (دو تنوع ساخته‌شده هم پاک شدند)');
test_assert(HCI_DB::get_variation_rows(8900) === array(), 'ردیف‌های تنوع در جدول ردیابی هم پاک شد');
test_assert(count($GLOBALS['__fake_deleted_attachments']) === 2, 'هر دو تصویر تازه‌دانلودشده (اصلی و گالری) پاک شد');
test_assert(empty($GLOBALS['__fake_wc_terms']['product_cat'] ?? array()) && count($GLOBALS['__fake_deleted_terms']) === 2, 'هر دو دسته‌ی تازه‌ساخته‌شده (والد و فرزند) که جای دیگری استفاده نمی‌شد پاک شد');
test_assert(wc_get_product_id_by_sku('vsp-8900') === 0, 'SKU والد آزاد شد (تلاش مجدد با آن برخورد نمی‌کند)');
$log = va_log_text();
test_assert(strpos($log, 'variation_failed') !== false && strpos($log, 'شبیه‌سازی خطای ساخت تنوع') !== false && strpos($log, 'variable_import_rolled_back') !== false && strpos($log, 'variation_retry') !== false, 'گزارش فنی: خطای واقعی هر تنوع، تلاش دوباره و برگرداندن ثبت شده');
$GLOBALS['__fake_wc_variation_save_throws'] = false;

test_section('تلاش مجدد بعد از شکست: موفق می‌شود و دوبل نمی‌کند');
$GLOBALS['__fake_deleted_posts'] = array();
$row = va_run(8900, $pl);
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && !empty($row['dest_product_id']), 'تلاش مجدد موفق شد');
test_assert(count(va_of_type('variable')) === 1 && count(va_of_type('variation')) === 6 && wc_get_product_id_by_sku('vsp-8900') === (int) $row['dest_product_id'], 'دقیقاً یک محصول با ۶ تنوع و همان SKU (دوبل نشد)');
$row2 = va_run(8900, $pl);
test_assert(count(va_of_type('variable')) === 1, 'تلاش مجدد دوباره روی محصول کامل، چیزی را دوبل نکرد');

test_section('شکست گذرا: در تلاش خودکار دوم موفق می‌شود و چیزی پاک نمی‌شود');
va_reset();
$GLOBALS['__fake_wc_on_variation_save'] = static function (): void { throw new RuntimeException('خطای گذرای دیتابیس'); };
$row = va_run(8901, va_payload(va_single('رنگ', array('الف', 'ب', 'ج')), array('sku' => 'hmp-8901'), 'own', 'hmp-8901'));
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 3 && $GLOBALS['__fake_deleted_posts'] === array(), 'تلاش خودکار دوم موفق شد و هیچ محصولی پاک نشد');
test_assert(strpos(va_log_text(), 'خطای گذرای دیتابیس') !== false && strpos(va_log_text(), 'variation_retry') !== false, 'علت شکست اول در گزارش فنی ماند');

// ============================================================================
test_section('تصویر و دسته‌ی اشتراکی پاک نمی‌شود');

va_reset();
// تصویر و دسته‌ی از قبل موجود در فروشگاه
$existingAtt = HCI_Import::get_or_sideload_image('https://x.test/shared.jpg');
$other = new WC_Product_Simple();
$other->set_image_id($existingAtt);
$otherId = $other->save();
$termA = wp_insert_term('آرایش', 'product_cat', array('parent' => 0));
$otherCat = new WC_Product_Simple();
$otherCat->set_category_ids(array((int) $termA['term_id']));
$otherCat->save();
$pl = va_payload(va_single('رنگ', array('الف', 'ب')), array(
    'sku' => 'hmp-8910', 'featured_image' => 'https://x.test/shared.jpg', 'images' => array('https://x.test/shared.jpg', 'https://x.test/mine.jpg'),
    'category_path' => array(array('id' => 1, 'name' => 'آرایش', 'slug' => 'makeup', 'parent_id' => null), array('id' => 2, 'name' => 'تینت لب', 'slug' => 'tint', 'parent_id' => 1)),
), 'own', 'hmp-8910');
// تصویر «mine» که همین اجرا دانلود می‌کند، وسط کار توسط محصول دیگری هم استفاده می‌شود
$GLOBALS['__fake_wc_on_variation_save'] = static function () use ($otherId): void {
    $mine = get_posts(array('post_type' => 'attachment', 'meta_key' => '_hci_source_image_url', 'meta_value' => 'https://x.test/mine.jpg'));
    $p = wc_get_product($otherId);
    $p->set_gallery_image_ids(array((int) $mine[0]));
    $p->save();
    $GLOBALS['__fake_wc_variation_save_throws'] = true;
};
$row = va_run(8910, $pl);
test_assert($row['import_status'] === HCI_DB::STATUS_PARTIAL && empty($row['dest_product_id']), 'شکست و برگرداندن انجام شد');
test_assert(isset($GLOBALS['__fake_postmeta'][$existingAtt]), 'تصویر از قبل موجود (اشتراکی) پاک نشد');
$mineId = (int) get_posts(array('post_type' => 'attachment', 'meta_key' => '_hci_source_image_url', 'meta_value' => 'https://x.test/mine.jpg'))[0];
test_assert($mineId > 0 && isset($GLOBALS['__fake_postmeta'][$mineId]) && $GLOBALS['__fake_deleted_attachments'] === array(), 'تصویر تازه‌ای که محصول دیگری هم استفاده کرد پاک نشد');
test_assert(isset($GLOBALS['__fake_wc_terms']['product_cat'][(int) $termA['term_id']]), 'دسته‌ی از قبل موجود پاک نشد');
test_assert(count($GLOBALS['__fake_deleted_terms']) === 1, 'فقط دسته‌ی تازه‌ساخته‌شده‌ی «تینت لب» پاک شد');
test_assert(isset($GLOBALS['__fake_wc_products'][$otherId]) && wc_get_product($otherId) !== false, 'محصول دیگر فروشگاه دست‌نخورده ماند');

// ============================================================================
test_section('محصول کامل قبلی در بروزرسانی ناموفق پاک نمی‌شود');

va_reset();
$pl = va_payload(va_single('رنگ', array('الف', 'ب', 'ج')), array('sku' => 'hmp-8920'), 'own', 'hmp-8920');
$row = va_run(8920, $pl);
$parentId = (int) $row['dest_product_id'];
test_assert($row['import_status'] === HCI_DB::STATUS_IMPORTED && count(va_of_type('variation')) === 3, 'آماده‌سازی: محصول کامل وارد شده');
// هی‌مد یک تنوع تازه اضافه کرده؛ ساختش شکست می‌خورد
$pl2 = va_payload(va_single('رنگ', array('الف', 'ب', 'ج', 'د')), array('sku' => 'hmp-8920'), 'own', 'hmp-8920');
$GLOBALS['__fake_wc_variation_save_throws'] = true;
HCI_DB::requeue_for_repair(8920);
HCI_DB::queue_import(8920, 'hmp-8920', (string) wp_json_encode($pl2));
HCI_Import::process_import_action(8920);
$row = HCI_DB::get_map_row(8920);
test_assert(wc_get_product($parentId) !== false && count(va_of_type('variation')) === 3, 'والد و ۳ تنوع قبلی پاک نشدند');
test_assert($row['import_status'] === HCI_DB::STATUS_PARTIAL && (int) $row['dest_product_id'] === $parentId, 'ردیف ناقص شد ولی همچنان به همان محصول سالم اشاره می‌کند');
$GLOBALS['__fake_wc_variation_save_throws'] = false;

// ============================================================================
test_section('«وارد کردن همه» (مسیر مرورگر) همان منطق را رعایت می‌کند');

va_reset();
$GLOBALS['__fake_wc_variation_save_throws'] = true;
HCI_DB::queue_import(8930, 'hmp-8930', (string) wp_json_encode(va_payload(va_single('رنگ', array('الف', 'ب')), array('sku' => 'hmp-8930'), 'own', 'hmp-8930')));
try {
    HCI_Import::ajax_import_next();
} catch (RuntimeException $e) {
}
$resp = $GLOBALS['__test_last_json_response'];
test_assert($resp['success'] && $resp['data']['import_status'] === HCI_DB::STATUS_PARTIAL && count(va_of_type('variable')) === 0, 'مسیر «وارد کردن همه» هم محصول ناقص را برمی‌گرداند و ردیف «ناقص» است');
$GLOBALS['__fake_wc_variation_save_throws'] = false;

// ============================================================================
test_section('محدوده‌ی همه‌یا‌هیچ: خطای دسته‌بندی (تنوع‌ها کامل‌اند) محصول را نمی‌پاکد');

va_reset();
$GLOBALS['__fake_wp_insert_term_fail'] = array('تینت لب');
$row = va_run(8940, va_payload(va_single('رنگ', array('الف')), array('sku' => 'hmp-8940', 'category_path' => array(array('id' => 2, 'name' => 'تینت لب', 'slug' => 't', 'parent_id' => null))), 'own', 'hmp-8940'));
test_assert($row['import_status'] === HCI_DB::STATUS_PARTIAL && !empty($row['dest_product_id']) && count(va_of_type('variation')) === 1, 'خطای دسته: خارج از دامنه‌ی همه‌یا‌هیچ (تنوع‌ها کامل‌اند)؛ همان رفتار قبلی ناقص+قابل تلاش مجدد');

// ============================================================================
test_section('مهاجرت یک‌باره: فقط محصول متغیرِ پیش‌نویسِ ناقص با متای افزونه پاک می‌شود');

$w = va_reset();
$now = '2026-01-01 00:00:00';
function va_legacy(Fake_WPDB $w, int $src, string $type, string $status, string $row_status, bool $meta, int $variations = 2, bool $plugin_image = true): array {
    $p = $type === 'variable' ? new WC_Product_Variable() : new WC_Product_Simple();
    $p->set_status($status);
    $p->set_sku('vsp-' . $src);
    $img = 0;
    if ($plugin_image) {
        $img = (int) $GLOBALS['__fake_wc_next_id']++;
        $GLOBALS['__fake_postmeta'][$img] = array('_hci_imported' => 1);
        $p->set_image_id($img);
    }
    $id = $p->save();
    if ($meta) { update_post_meta($id, '_hci_source_product_id', $src); }
    $vids = array();
    for ($i = 1; $i <= $variations && $type === 'variable'; $i++) {
        $v = new WC_Product_Variation();
        $v->set_parent_id($id);
        $vids[] = $v->save();
        $w->insert('wp_hci_product_map', array('source_product_id' => $src, 'source_variation_id' => $i, 'variation_key' => $i, 'dest_variation_id' => end($vids), 'import_status' => 'imported', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
    }
    $w->insert('wp_hci_product_map', array('source_product_id' => $src, 'source_sku' => 'hmp-' . $src, 'dest_product_id' => $id, 'dest_sku' => 'vsp-' . $src, 'import_status' => $row_status, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
    return array('id' => $id, 'image' => $img, 'variations' => $vids);
}
$A = va_legacy($w, 8860, 'variable', 'draft', 'partial', true);       // هدف: باید پاک شود
$A2 = va_legacy($w, 8861, 'variable', 'draft', 'partial', true);      // هدف دوم
$B = va_legacy($w, 8862, 'variable', 'publish', 'partial', true);     // منتشرشده ⇒ دست نخورد
$C = va_legacy($w, 8863, 'variable', 'draft', 'imported', true);      // ردیف کامل ⇒ دست نخورد
$D = va_legacy($w, 8864, 'variable', 'draft', 'partial', false);      // بدون متا ⇒ دست نخورد
$E = va_legacy($w, 8865, 'simple', 'draft', 'partial', true, 0);      // ساده ⇒ دست نخورد
$F = va_legacy($w, 8866, 'variable', 'draft', 'error', true);         // ردیف خطا ⇒ دست نخورد
$mine = new WC_Product_Simple(); $mine->set_sku('manual-1'); $mineId = $mine->save();   // محصول دستی فروشگاه
$res = HCI_Import::cleanup_incomplete_variable_products(1);
test_assert($res['products'] === 1 && $res['remaining'] === 1, 'سقف دسته‌ای: با limit=1 فقط یکی پاک شد و یکی باقی ماند');
$res = HCI_Import::cleanup_incomplete_variable_products(25);
test_assert($res['products'] === 1 && $res['remaining'] === 0, 'دور بعد، دومی هم پاک شد');
foreach (array(array($A, 8860), array($A2, 8861)) as [$t, $src]) {
    $row = HCI_DB::get_map_row($src);
    test_assert(!isset($GLOBALS['__fake_wc_products'][$t['id']]) && count(array_intersect($t['variations'], array_keys($GLOBALS['__fake_wc_products']))) === 0, "محصول $src و تنوع‌هایش پاک شد");
    test_assert($row['import_status'] === HCI_DB::STATUS_PARTIAL && $row['dest_product_id'] === null && $row['dest_sku'] === null && $row['error_message'] !== '', "ردیف $src به «ناقص، آماده‌ی تلاش مجدد» برگشت");
    test_assert(!isset($GLOBALS['__fake_postmeta'][$t['image']]) && HCI_DB::get_variation_rows($src) === array(), "تصویر خودِ افزونه و ردیف تنوع‌های $src هم پاک شد");
}
foreach (array('B منتشرشده' => $B, 'C ردیف کامل' => $C, 'D بدون متا' => $D, 'E ساده' => $E, 'F ردیف خطا' => $F) as $label => $t) {
    test_assert(isset($GLOBALS['__fake_wc_products'][$t['id']]) && isset($GLOBALS['__fake_postmeta'][$t['image']]) && count(array_intersect($t['variations'], array_keys($GLOBALS['__fake_wc_products']))) === count($t['variations']), "[$label] دست‌نخورده ماند (محصول، تنوع‌ها و تصویر)");
}
test_assert(isset($GLOBALS['__fake_wc_products'][$mineId]), 'محصول دستی فروشگاه دست‌نخورده ماند');
test_assert(HCI_DB::get_map_row(8862)['dest_product_id'] !== null && HCI_DB::get_map_row(8864)['dest_product_id'] !== null, 'ردیف‌های محصولات دست‌نخورده هم عوض نشد');
$again = HCI_Import::cleanup_incomplete_variable_products(25);
test_assert($again['products'] === 0, 'اجرای دوباره چیزی پاک نمی‌کند (امن و تکرارپذیر)');

// مسیر واقعی (admin_init) با پرچم یک‌بار و پیام یک‌بارمصرف
$w = va_reset();
va_legacy($w, 9001, 'variable', 'draft', 'partial', true);
va_legacy($w, 9002, 'variable', 'draft', 'partial', true);
HCI_Import::maybe_cleanup_incomplete_products();
test_assert(get_option('hci_incomplete_cleanup_done') === '1' && count(va_of_type('variable')) === 0, 'maybe_cleanup: هر دو پاک و پرچم «انجام شد» ثبت شد');
$notice = HCI_Import::pop_cleanup_notice();
test_assert($notice !== null && strpos($notice, '۲ محصول') !== false && strpos($notice, 'ناقص') !== false, 'پیام ساده‌ی یک‌بارمصرف برای مدیر: ' . $notice);
test_assert(HCI_Import::pop_cleanup_notice() === null, 'پیام فقط یک‌بار نشان داده می‌شود');
va_legacy($w, 9003, 'variable', 'draft', 'partial', true);
HCI_Import::maybe_cleanup_incomplete_products();
test_assert(isset($GLOBALS['__fake_wc_products']) && count(va_of_type('variable')) === 1, 'بعد از پرچم، محصول ناقصِ تازه دیگر خودکار پاک نمی‌شود (مهاجرت فقط یک‌بار)');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
