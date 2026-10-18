<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function is_admin(): bool { return (bool) ($GLOBALS['__fake_is_admin'] ?? false); }

echo "HeyMode — مرحله ۷ کار ۵: تغییر دستی قیمت/موجودی، گزینه‌ی «به حال خودش بگذار»، فهرست مدیریت (PHP " . PHP_VERSION . ")\n";
HCI_Source_Client::configure_delays_for_tests(0, 0);
$GLOBALS['__stub_auto_health'] = true;

function mn_reset(): Fake_WPDB {
    hci_test_reset_wc_fakes();
    $w = hci_test_create_product_map_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array();
    $GLOBALS['__test_current_user_id'] = 9;
    $GLOBALS['__fake_is_admin'] = false;
    $_REQUEST = array(); $_GET = array(); $_POST = array();
    HCI_Pricing::save(0.0, 10.0, 'publish');
    return $w;
}
/** اتصال بعد از ورود برقرار می‌شود (وگرنه ورود قیمت/موجودی تازه را از مبدا می‌خواهد). */
function mn_connect(): void {
    update_option('hci_conn_source_url', 'https://x.invalid/wp-json/hmw/v1', false);
    update_option('hci_conn_key', 'k', false);
    update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
}
function mn_payload(string $sku, string $name, string $price = '100000.0000', array $o = array()): array {
    return array_merge(array('name' => $name, 'short_description' => '', 'featured_image' => null, 'images' => array(), 'category_path' => array(), 'product_type' => 'simple',
        'sku' => $sku, 'price' => $price, 'stock_quantity' => 10.0, 'stock_status' => 'instock', 'variations' => array()), $o);
}
function mn_import(int $id, array $p): int {
    HCI_DB::queue_import($id, $p['sku'], (string) wp_json_encode($p));
    HCI_Import::process_import_action($id);
    return (int) HCI_DB::get_map_row($id)['dest_product_id'];
}
/** @param array<int,array<string,mixed>> $items آیتم‌های مبدا */
function mn_stub(array $items): void {
    mn_connect();
    $GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 200, 'message' => 'OK'),
        'body' => json_encode(array('success' => true, 'data' => $items, 'missing' => array(), 'pagination' => array('total_pages' => 1)))));
}
function mn_item(int $id, string $price, $qty = 10.0, string $status = 'instock', bool $active = true, array $extra = array()): array {
    return array_merge(array('source_product_id' => $id, 'sku' => 'hmp-' . $id, 'price' => $price, 'stock_quantity' => $qty, 'stock_status' => $status, 'is_active' => $active), $extra);
}
function mn_user_edits(int $id, callable $mutate, string $hook = 'edit'): void {
    $p = wc_get_product($id);
    $mutate($p);
    switch ($hook) {
        case 'edit': HCI_Manual::on_user_edit($p); break;
        case 'rest': HCI_Manual::on_rest($p, null, false); break;
        case 'quick':
            $GLOBALS['__fake_is_admin'] = true; $_REQUEST['woocommerce_quick_edit_nonce'] = 'n';
            HCI_Manual::on_before_save($p);
            $GLOBALS['__fake_is_admin'] = false; $_REQUEST = array();
            break;
    }
    $p->save();
}

// ============================================================================
test_section('تشخیص تغییر دستی: ویرایش کامل، ویرایش سریع/گروهی، REST، تنوع در پیشخوان');
mn_reset();
$a = mn_import(1, mn_payload('hmp-1', 'الف'));
test_assert(!HCI_Manual::is_manual($a), 'محصول تازه‌واردشده دستی نیست');
mn_user_edits($a, fn ($p) => $p->set_regular_price('555'), 'edit');
test_assert(HCI_Manual::marks($a)['price'] > 0 && HCI_Manual::marks($a)['stock'] === 0, 'ویرایش کامل: فقط «قیمت» علامت خورد');
mn_user_edits($a, fn ($p) => $p->set_stock_quantity(3.0), 'edit');
test_assert(HCI_Manual::marks($a)['stock'] > 0, 'ویرایش کامل: «موجودی» هم علامت خورد');
HCI_Manual::clear($a);
mn_user_edits($a, fn ($p) => $p->set_stock_status('outofstock'), 'quick');
test_assert(HCI_Manual::marks($a)['stock'] > 0 && HCI_Manual::marks($a)['price'] === 0, 'ویرایش سریع/گروهی (درخواست با nonce ووکامرس): وضعیت موجودی علامت خورد');
HCI_Manual::clear($a);
mn_user_edits($a, fn ($p) => $p->set_sale_price('400'), 'rest');
test_assert(HCI_Manual::marks($a)['price'] > 0, 'REST: قیمت تخفیفی هم «قیمت» حساب شد');
HCI_Manual::clear($a);
$noop = wc_get_product($a);
HCI_Manual::on_user_edit($noop);
test_assert(!HCI_Manual::is_manual($a), 'ذخیره‌ی فرم بدون تغییر واقعی علامتی نمی‌زند');
$creating = wc_get_product($a); $creating->set_regular_price('1');
HCI_Manual::on_rest($creating, null, true);
test_assert(!HCI_Manual::is_manual($a), 'ساخت محصول تازه در REST دستی حساب نمی‌شود');
$outsider = new WC_Product_Simple(); $outsider->set_regular_price('9'); $oid = $outsider->save();
mn_user_edits($oid, fn ($p) => $p->set_regular_price('10'), 'edit');
test_assert(!HCI_Manual::is_manual($oid), 'محصول دستیِ فروشگاه که از هی‌مد نیامده علامت نمی‌خورد');
// تنوع
mn_reset();
$vars = array(array('variation_id' => 11, 'attributes' => array(array('name' => 'رنگ', 'option' => 'آبی')), 'price' => '100000', 'stock_quantity' => 5.0, 'stock_status' => 'instock', 'sku' => null),
    array('variation_id' => 12, 'attributes' => array(array('name' => 'رنگ', 'option' => 'قرمز')), 'price' => '200000', 'stock_quantity' => 5.0, 'stock_status' => 'instock', 'sku' => null));
$parent = mn_import(2, mn_payload('hmp-2', 'متغیر', '100000', array('product_type' => 'variable', 'price' => null, 'variations' => $vars)));
$v1 = (int) HCI_DB::get_map_row(2, 11)['dest_variation_id']; $v2 = (int) HCI_DB::get_map_row(2, 12)['dest_variation_id'];
$vp = wc_get_product($v1); $vp->set_regular_price('777'); HCI_Manual::on_user_edit($vp); $vp->save();
test_assert(HCI_Manual::marks($v1)['price'] > 0 && !HCI_Manual::is_manual($v2) && !HCI_Manual::is_manual($parent), 'تنوع در پیشخوان: فقط همان تنوع علامت خورد (نه تنوع دیگر، نه والد)');

// ============================================================================
test_section('تغییرهای خودِ افزونه، کرون و کاهش موجودی ناشی از سفارش، «دستی» حساب نمی‌شوند');
mn_reset();
$a = mn_import(1, mn_payload('hmp-1', 'پرفروش'));
HCI_Manual::silently(function () use ($a) { $p = wc_get_product($a); $p->set_regular_price('1'); HCI_Manual::on_user_edit($p); $p->save(); HCI_Manual::remember_written_price($a, '1'); });
$p = wc_get_product($a); $p->set_regular_price('110000'); HCI_Manual::silently(function () use ($p, $a) { $p->save(); HCI_Manual::remember_written_price($a, '110000'); });
test_assert(!HCI_Manual::is_manual($a), 'ذخیره‌ی داخل «silently» (خودِ افزونه) علامت نمی‌زند');
// سفارش‌ها: ۵ بار کاهش موجودی با ذخیره‌ی مستقیم (wc_update_product_stock هیچ‌کدام از مسیرهای قصد کاربر را صدا نمی‌زند)؛ حتی مدیر واردشده و بدون nonce ویرایش
$GLOBALS['__fake_is_admin'] = true;
for ($i = 0; $i < 5; $i++) {
    $p = wc_get_product($a); $p->set_stock_quantity((float) $p->get_stock_quantity() - 1); HCI_Manual::on_before_save($p); $p->save();
}
$GLOBALS['__fake_is_admin'] = false;
test_assert((float) wc_get_product($a)->get_stock_quantity() === 5.0 && !HCI_Manual::is_manual($a), 'پنج سفارش پشت‌سرهم موجودی را از ۱۰ به ۵ رساند و محصول قفل (دستی) نشد');
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
mn_stub(array(mn_item(1, '100000.0000', 8.0)));
$sum = HCI_Sync::run_daily_sync(true);
test_assert((float) wc_get_product($a)->get_stock_quantity() === 8.0 && $sum['skipped_manual'] === 0 && $sum['stock_updated'] === 1, 'با گزینه‌ی «به حال خودش بگذار» هم، محصول پرفروش بعد از سفارش‌ها همچنان بروز می‌شود (موجودی ۸ شد)');



// ============================================================================
test_section('گزینه‌ی ۱ (پیش‌فرض): بروزرسانی بازنویسی می‌کند و علامت‌ها پاک می‌شوند');
mn_reset();
test_assert(HCI_Manual::policy() === 'overwrite', 'پیش‌فرض: دوباره مطابق هی‌مد');
$a = mn_import(1, mn_payload('hmp-1', 'الف'));
mn_user_edits($a, fn ($p) => $p->set_regular_price('555'), 'edit');
mn_user_edits($a, fn ($p) => $p->set_stock_quantity(1.0), 'edit');
mn_stub(array(mn_item(1, '100000.0000', 10.0)));
$sum = HCI_Sync::run_daily_sync(true);
$p = wc_get_product($a);
test_assert($p->get_regular_price() === '110000' && (float) $p->get_stock_quantity() === 10.0 && $sum['skipped_manual'] === 0, 'قیمت و موجودی دستی بازنویسی شد (۱۱۰۰۰۰ و ۱۰)');
test_assert(!HCI_Manual::is_manual($a), 'علامت‌های دستی بعد از بازنویسی پاک شد');

// ============================================================================
test_section('گزینه‌ی ۲: محصول دستی‌شده کاملاً رد می‌شود، بقیه بروز می‌شوند');
mn_reset();
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
$a = mn_import(1, mn_payload('hmp-1', 'محصول الف'));
$b = mn_import(2, mn_payload('hmp-2', 'محصول ب'));
$c = mn_import(3, mn_payload('hmp-3', 'محصول ج'));
mn_user_edits($a, fn ($p) => $p->set_regular_price('555'), 'edit');
mn_user_edits($b, fn ($p) => $p->set_stock_quantity(2.0), 'edit');
mn_stub(array(mn_item(1, '200000', 7.0), mn_item(2, '300000', 7.0), mn_item(3, '400000', 7.0)));
$sum = HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($a)->get_regular_price() === '555' && (float) wc_get_product($a)->get_stock_quantity() === 10.0, 'A (قیمتش دستی شده): نه قیمت نه موجودی بروز شد');
test_assert(wc_get_product($b)->get_regular_price() === '110000' && (float) wc_get_product($b)->get_stock_quantity() === 2.0, 'B (موجودی دستی شده): هم قیمت هم موجودی دست‌نخورد (طبق خواسته: «با آن محصول کاری نداریم»)');
test_assert(wc_get_product($c)->get_regular_price() === '440000' && (float) wc_get_product($c)->get_stock_quantity() === 7.0, 'C (دستی نشده): مثل همیشه بروز شد');
test_assert($sum['skipped_manual'] === 2 && $sum['price_updated'] === 1 && $sum['stock_updated'] === 1, 'خلاصه: ۲ رد شد، ۱ قیمت و ۱ موجودی تغییر کرد');
test_assert(HCI_Manual::is_manual($a) && HCI_Manual::is_manual($b), 'علامت‌ها (در حالت نگه‌داشتن) می‌مانند');
// بررسی کامل و «بروزرسانی همین الان» هم رد می‌کنند
$GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 200, 'message' => 'OK'), 'body' => json_encode(array('success' => true, 'data' => array(mn_item(1, '1', 1.0), mn_item(2, '1', 1.0), mn_item(3, '400000', 7.0)), 'missing' => array()))));
$rec = HCI_Sync::run_full_reconcile(true);
test_assert(wc_get_product($a)->get_regular_price() === '555' && $rec['skipped_manual'] === 2, 'بررسی کامل هم محصولات دستی را رد می‌کند');

// ============================================================================
test_section('محصول دستی‌شده‌ای که در هی‌مد حذف شده/ناموجود شده: رد می‌شود ولی در فهرست نشان داده می‌شود');
mn_stub(array(mn_item(1, '200000', 0.0, 'outofstock', false)));
HCI_Sync::run_daily_sync(true);
test_assert((float) wc_get_product($a)->get_stock_quantity() === 10.0 && wc_get_product($a)->get_stock_status() === 'instock', 'A با وجود غیرفعال‌شدن در هی‌مد ناموجود نشد (رد شد)');
$rows = HCI_Manual::rows();
$ra = array_values(array_filter($rows['rows'], fn ($r) => $r['id'] === $a))[0] ?? null;
test_assert($ra !== null && $ra['inactive'] === true, 'در فهرست، A با نشان «در هی‌مد دیگر موجود نیست» دیده می‌شود');

// ============================================================================
test_section('تنوع‌ها: تصمیم در سطح تنوع (تنوع دستی رد، بقیه بروز)');
mn_reset();
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
$vars = array();
foreach (array(11 => 'آبی', 12 => 'قرمز', 13 => 'سبز') as $vid => $color) {
    $vars[] = array('variation_id' => $vid, 'attributes' => array(array('name' => 'رنگ', 'option' => $color)), 'price' => '100000', 'stock_quantity' => 5.0, 'stock_status' => 'instock', 'sku' => null);
}
$parent = mn_import(5, mn_payload('hmp-5', 'والد متغیر', '100000', array('product_type' => 'variable', 'price' => null, 'variations' => $vars)));
$vids = array(11 => (int) HCI_DB::get_map_row(5, 11)['dest_variation_id'], 12 => (int) HCI_DB::get_map_row(5, 12)['dest_variation_id'], 13 => (int) HCI_DB::get_map_row(5, 13)['dest_variation_id']);
$vp = wc_get_product($vids[12]); $vp->set_regular_price('999'); HCI_Manual::on_user_edit($vp); $vp->save();
$newVars = array();
foreach (array(11 => '150000', 12 => '150000', 13 => '150000') as $vid => $pr) { $newVars[] = array('variation_id' => $vid, 'sku' => null, 'price' => $pr, 'stock_quantity' => 9.0, 'stock_status' => 'instock', 'is_active' => true); }
mn_stub(array(mn_item(5, '100000', null, 'instock', true, array('variations' => $newVars))));
$sum = HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($vids[11])->get_regular_price() === '165000' && wc_get_product($vids[13])->get_regular_price() === '165000' && wc_get_product($vids[12])->get_regular_price() === '999', 'تنوع‌های ۱۱ و ۱۳ بروز شدند؛ تنوع ۱۲ (دستی) دست‌نخورد');
test_assert((float) wc_get_product($vids[12])->get_stock_quantity() === 5.0 && (float) wc_get_product($vids[11])->get_stock_quantity() === 9.0 && $sum['skipped_manual'] === 1, 'موجودی تنوع دستی هم رد شد؛ شمار رد‌شده‌ها ۱');
test_assert(!HCI_Manual::is_manual($parent) && HCI_Manual::is_manual($vids[12]), 'علامت روی خودِ تنوع است، نه والد');
// والدِ دستی در حالت نگه‌داشتن: وضعیتش دوباره حساب نمی‌شود
$pp = wc_get_product($parent); $pp->set_stock_status('outofstock'); HCI_Manual::on_user_edit($pp); $pp->save();
mn_stub(array(mn_item(5, '100000', null, 'instock', true, array('variations' => $newVars))));
$pp2 = wc_get_product($parent);
HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($parent)->get_stock_status() === 'outofstock', 'والدی که خودتان وضعیتش را عوض کرده‌اید دوباره از روی تنوع‌ها بازنویسی نمی‌شود');

// ============================================================================
test_section('برگرداندن: تکی، گروهی، سناریوی A و B، و بروزرسانی فوری');
mn_reset();
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
$a = mn_import(1, mn_payload('hmp-1', 'محصول الف'));
$b = mn_import(2, mn_payload('hmp-2', 'محصول ب'));
mn_user_edits($a, fn ($p) => $p->set_regular_price('555'), 'edit');
mn_user_edits($b, fn ($p) => $p->set_regular_price('666'), 'edit');
mn_stub(array(mn_item(1, '200000', 10.0), mn_item(2, '300000', 10.0)));
HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($a)->get_regular_price() === '555' && wc_get_product($b)->get_regular_price() === '666' && HCI_Manual::count() === 2, 'آماده‌سازی: A و B دستی‌اند و هر دو رد شدند');
// فقط A را به چرخه برگردان
mn_stub(array(mn_item(1, '200000', 10.0), mn_item(2, '300000', 10.0)));
$res = HCI_Sync::return_to_auto(array($a));
test_assert($res['success'] && $res['returned'] === 1 && wc_get_product($a)->get_regular_price() === '220000', 'فقط A برگشت و فوراً طبق هی‌مد و فرمول شد (۲۲۰۰۰۰)');
test_assert(wc_get_product($b)->get_regular_price() === '666' && HCI_Manual::is_manual($b) && !HCI_Manual::is_manual($a), 'B همان‌طور ماند و هنوز علامت دارد؛ علامت A پاک شد');
test_assert($res['price_updated'] === 1 && $res['skipped_manual'] === 1, 'خلاصه‌ی برگرداندن: یک قیمت تغییر کرد، B رد شد');
// دوباره دستی کردن A و برگرداندن گروهی
mn_user_edits($a, fn ($p) => $p->set_regular_price('777'), 'edit');
mn_stub(array(mn_item(1, '200000', 10.0), mn_item(2, '300000', 10.0)));
$res = HCI_Sync::return_to_auto(HCI_Manual::marked_ids());
test_assert($res['returned'] === 2 && wc_get_product($a)->get_regular_price() === '220000' && wc_get_product($b)->get_regular_price() === '330000' && HCI_Manual::count() === 0, 'برگرداندن همه: هر دو طبق هی‌مد شدند و هیچ علامتی نماند');
// شکست دریافت از هی‌مد: علامت پاک نمی‌شود
mn_user_edits($a, fn ($p) => $p->set_regular_price('888'), 'edit');
$GLOBALS['__stub_http_response_queue'] = array(array('response' => array('code' => 502, 'message' => 'Bad'), 'body' => 'x'));
$res = HCI_Sync::return_to_auto(array($a));
test_assert($res['success'] === false && $res['code'] === 'fetch_failed' && HCI_Manual::is_manual($a) && wc_get_product($a)->get_regular_price() === '888', 'اگر هی‌مد جواب ندهد، علامت پاک نمی‌شود و چیزی عوض نمی‌شود');
$res = HCI_Sync::return_to_auto(array());
test_assert($res['success'] && $res['returned'] === 0, 'بدون انتخاب: بی‌اثر');

// ============================================================================
test_section('تغییر تنظیم از ۲ به ۱ و برگشت؛ تشخیص ابزار دیگر (drift)؛ سایت‌هایی که علامت ندارند');
mn_reset();
$a = mn_import(1, mn_payload('hmp-1', 'الف'));
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
mn_user_edits($a, fn ($p) => $p->set_regular_price('555'), 'edit');
update_option(HCI_Manual::POLICY_OPTION, 'overwrite', false);
mn_stub(array(mn_item(1, '100000', 10.0)));
HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($a)->get_regular_price() === '110000' && !HCI_Manual::is_manual($a), 'پس از برگشت به گزینه‌ی ۱، بروزرسانی بعدی بازنویسی می‌کند و علامت می‌رود');
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
mn_user_edits($a, fn ($p) => $p->set_regular_price('999'), 'edit');
update_option(HCI_Manual::POLICY_OPTION, 'overwrite', false);
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
test_assert(HCI_Manual::is_manual($a), 'علامت با تغییر تنظیم از دست نمی‌رود (تشخیص همیشه ثبت می‌شود)');
// ابزار دیگر (مثل ویرایش گروهی افزونه‌ای) مستقیم قیمت را عوض می‌کند، بدون هیچ‌کدام از هوک‌ها
mn_reset();
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
$a = mn_import(1, mn_payload('hmp-1', 'الف'));
$p = wc_get_product($a); $p->set_regular_price('1234'); $p->save();
test_assert(!HCI_Manual::is_manual($a), 'قبل از بروزرسانی علامتی نیست');
mn_stub(array(mn_item(1, '100000', 10.0)));
$sum = HCI_Sync::run_daily_sync(true);
test_assert(HCI_Manual::marks($a)['price'] > 0 && wc_get_product($a)->get_regular_price() === '1234' && $sum['skipped_manual'] === 1, 'تغییر قیمت با ابزار دیگر هنگام بروزرسانی (مقایسه با آخرین قیمتِ نوشته‌شده‌ی افزونه) تشخیص داده و رد شد');
// سایت قدیمی: محصول بدون هیچ فراداده‌ی افزونه‌ی ۰.۱۱ (واردشده با نسخه‌های قبلی)
mn_reset();
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
$legacy = new WC_Product_Simple(); $legacy->set_regular_price('1234'); $legacy->set_price('1234'); $legacy->set_stock_quantity(1.0); $lid = $legacy->save();
update_post_meta($lid, '_hci_source_product_id', 77);
$w = $GLOBALS['wpdb'];
$w->insert('wp_hci_product_map', array('source_product_id' => 77, 'dest_product_id' => $lid, 'import_status' => 'imported', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
mn_stub(array(mn_item(77, '100000', 10.0)));
$sum = HCI_Sync::run_daily_sync(true);
test_assert(wc_get_product($lid)->get_regular_price() === '110000' && $sum['skipped_manual'] === 0 && !HCI_Manual::is_manual($lid), 'محصول قدیمی بدون علامت و بدون ثبت قبلی عادی بروز می‌شود (عقب‌سازگار؛ چیزی ناگهانی دستی حساب نمی‌شود)');

// ============================================================================
test_section('فهرست مدیریت: جستجو، صفحه‌بندی، حالت خالی');
mn_reset();
update_option(HCI_Manual::POLICY_OPTION, 'keep', false);
for ($i = 1; $i <= 45; $i++) {
    $id = mn_import(100 + $i, mn_payload('hmp-' . (100 + $i), ($i % 2 ? 'رژ لب ' : 'کرم ') . $i));
    mn_user_edits($id, fn ($p) => $p->set_regular_price('5' . $i), 'edit');
}
$all = HCI_Manual::rows('', 1, 20);
test_assert($all['total'] === 45 && $all['pages'] === 3 && count($all['rows']) === 20, '۴۵ مورد، ۳ صفحه‌ی ۲۰تایی');
test_assert(count(HCI_Manual::rows('', 3, 20)['rows']) === 5 && HCI_Manual::rows('', 99, 20)['page'] === 3, 'صفحه‌ی آخر ۵ مورد؛ شماره‌ی خارج از محدوده اصلاح می‌شود');
test_assert(HCI_Manual::rows('رژ', 1, 50)['total'] === 23 && HCI_Manual::rows('vsp-105', 1, 50)['total'] === 1 && HCI_Manual::rows('وجود‌ندارد', 1, 50)['total'] === 0, 'جستجو در نام و کد (SKU)');
$_GET = array('page' => 'heymode-client-importer-sync');
mn_connect();
ob_start(); HCI_Sync::render_page(); $html = (string) ob_get_clean();
$text = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html)));
test_assert(strpos($html, 'id="hci-manual-list"') !== false && strpos($text, 'محصولاتی که خودتان تغییر داده‌اید') !== false && substr_count($html, 'name="ids[]"') === 20, 'کارت فهرست با ۲۰ ردیف در صفحه‌ی بروزرسانی');
test_assert(strpos($text, 'الان ۴۵ محصول در این حالت است') !== false && strpos($html, 'href="#hci-manual-list"') !== false, '«نکته مهم» با گزینه‌ی ۲: «الان ۴۵ محصول در این حالت است» با لینک به فهرست');
test_assert(strpos($html, 'برگرداندن انتخاب‌شده‌ها به بروزرسانی خودکار') !== false && strpos($html, 'value="all"') !== false && strpos($html, 'hci-pager') !== false, 'دکمه‌های «برگرداندن انتخاب‌شده‌ها» و «برگرداندن همه» و صفحه‌بندی');
foreach (HCI_Manual::marked_ids() as $id) { HCI_Manual::clear($id); }
ob_start(); HCI_Sync::render_page(); $empty = (string) ob_get_clean();
test_assert(strpos(preg_replace('/\s+/u', ' ', strip_tags($empty)), 'هیچ محصولی را خودتان تغییر نداده‌اید یا همه‌شان بروزرسانی می‌شوند') !== false, 'حالت خالی: پیام ساده');
update_option(HCI_Manual::POLICY_OPTION, 'overwrite', false);
ob_start(); HCI_Sync::render_page(); $none = (string) ob_get_clean();
test_assert(strpos($none, 'hci-manual-list') === false && strpos(preg_replace('/\s+/u', ' ', strip_tags($none)), 'در بروزرسانی بعدی دوباره طبق فرمول قیمت‌گذاری برمی‌گردد') !== false, 'با گزینه‌ی ۱ و بدون علامت: کارت نیست و «نکته مهم» همان متن قبلی است');

// ============================================================================
test_section('تنظیم در تب «قیمت‌گذاری»');
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing');
ob_start(); HCI_Admin::render_page(); $pricing = (string) ob_get_clean();
test_assert(substr_count($pricing, 'name="manual_policy"') === 2 && strpos($pricing, 'اگر خودم قیمت یا موجودی محصولی را تغییر دادم') !== false && strpos($pricing, 'ممکن است در هی‌مد تمام شده باشد ولی در سایت شما موجود بماند') !== false, 'کارت جدا با دو انتخاب رادیویی و هشدار زیر انتخاب دوم');
test_assert(preg_match('/value="overwrite"\s+checked/', $pricing) === 1, 'پیش‌فرض: انتخاب ۱');
test_assert(HCI_Admin::save_pricing_settings(array('fixed_amount' => '0', 'percent' => '0', 'default_status' => 'draft', 'manual_policy' => 'keep')) === array() && HCI_Manual::policy() === 'keep', 'ذخیره از همان فرم: انتخاب ۲ ذخیره شد');
test_assert(HCI_Admin::save_pricing_settings(array('fixed_amount' => '0', 'percent' => '0', 'default_status' => 'draft')) === array() && HCI_Manual::policy() === 'keep', 'فرم بدون این فیلد (تست‌ها/فرم قدیمی) تنظیم را عوض نمی‌کند');
HCI_Admin::save_pricing_settings(array('fixed_amount' => '0', 'percent' => '0', 'default_status' => 'draft', 'manual_policy' => 'bad'));
test_assert(HCI_Manual::policy() === 'keep', 'مقدار نامعتبر نادیده گرفته می‌شود');
ob_start(); HCI_Admin::render_page(); $p2 = (string) ob_get_clean();
test_assert(preg_match('/value="keep"\s+checked/', $p2) === 1, 'صفحه انتخاب ۲ را نشان می‌دهد');

// (ثابت DOING_CRON فقط تا پایان فرایند می‌ماند؛ برای همین آخرین بخش است)
test_section('کرون');
mn_reset();
$a = mn_import(1, mn_payload('hmp-1', 'کرون'));
// کرون
define('DOING_CRON', true);
$p = wc_get_product($a); $p->set_regular_price('5'); HCI_Manual::on_user_edit($p);
test_assert(!HCI_Manual::is_manual($a), 'در کرون هیچ علامتی نمی‌خورد');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
