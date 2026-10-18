<?php
declare(strict_types=1);
// تولید HTMLِ همه‌ی صفحه‌ها با داده‌ی نمونه، برای گرفتن اسکرین‌شات (ابزار توسعه؛ خارج از مجموعه‌ی تست).
require_once '/Users/mostafahosseini/Desktop/Dropshiping-Phase1-main/tests/bootstrap.php';
$out = $argv[1];
define('SHOT_CSS', getenv('HCI_SHOT_WPCSS') ?: '/private/tmp/claude-501/s5/shots/css/'); // common-rtl/forms-rtl/buttons.min.css از وردپرس (فقط برای رندر محلی)

function shot_wrap(string $body, string $title): string {
    // CSS با مسیر فایل لینک می‌شود تا آدرس نسبی فونت (../fonts/…) درست کار کند.
    $js = file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js');
    $css_href = 'file://' . HCI_REPO_ROOT . '/assets/css/hci-admin.css';
    return '<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $title . '</title>'
        . '<style>' . file_get_contents(SHOT_CSS . 'common-rtl.min.css') . file_get_contents(SHOT_CSS . 'forms-rtl.min.css') . file_get_contents(SHOT_CSS . 'buttons.min.css') . '</style>'
        . '<link rel="stylesheet" href="' . $css_href . '">'
        . '<style>#wpcontent{margin-right:0!important}@media (min-width:783px){#wpcontent{margin-right:160px!important}}</style>'
        . '</head><body class="wp-admin rtl hci-screen"><div id="wpwrap"><div id="wpcontent"><div id="wpbody-content">' . $body . '</div></div></div><script>' . $js . '</script></body></html>';
}
function shot_render(callable $fn): string { ob_start(); $fn(); return (string) ob_get_clean(); }
function shot_reset(): Fake_WPDB {
    hci_test_reset_wc_fakes();
    $w = hci_test_create_product_map_db();
    $GLOBALS['wpdb'] = $w; $GLOBALS['__test_options'] = array(); $GLOBALS['__test_current_user_id'] = 4; $_GET = array(); $_POST = array();
    HCI_Pricing::save(5000.0, 10.0, 'draft');
    update_option('hci_conn_source_url', 'https://wholesale.heymode.ir/?rest_route=/hmw/v1', false);
    update_option('hci_conn_key', 'K', false);
    update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
    update_option('hci_conn_last_attempt', time(), false);
    return $w;
}
function shot_save(string $name, string $html): void { global $out; file_put_contents("$out/$name.html", shot_wrap($html, $name)); }

$w = shot_reset();
foreach (array('connected' => 'connection', 'disabled' => 'connection-disabled', 'unreachable' => 'connection-unreachable', 'not_activated' => 'connection-off') as $st => $name) {
    update_option('hci_conn_state', array('status' => $st, 'checked_at' => time()), false);
    update_option('hci_conn_last_attempt', time(), false);
    $_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
    shot_save($name, shot_render(fn () => HCI_Admin::render_page()));
}
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing', 'hci_notice' => 'pricing_saved');
shot_save('pricing-saved', shot_render(fn () => HCI_Admin::render_page()));
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
$_GET['tab'] = 'pricing';
shot_save('pricing', shot_render(fn () => HCI_Admin::render_page()));
$_GET['hci_notice'] = 'pricing_invalid';
set_transient('hci_pricing_form_4', array('errors' => array('مبلغ اضافه نمی‌تواند منفی باشد.', 'درصد سود باید عدد باشد؛ مثلاً ۱۰.'), 'raw' => array('fixed_amount' => '-5', 'percent' => 'abc', 'default_status' => 'publish')), 300);
shot_save('pricing-errors', shot_render(fn () => HCI_Admin::render_page()));
// reset tab with products
for ($i = 1; $i <= 6; $i++) { $p = new WC_Product_Simple(); $id = $p->save(); update_post_meta($id, '_hci_source_product_id', 100 + $i); }
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'reset');
shot_save('reset', shot_render(fn () => HCI_Admin::render_page()));
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'reset', 'hci_notice' => 'imported_deleted');
set_transient('hci_reset_result_4', array('deleted_products' => 6, 'deleted_images' => 14), 60);
shot_save('reset-done', shot_render(fn () => HCI_Admin::render_page()));

// sync page: ok / warn / idle / busy
$now = time();
$hist = array(
    array('started_at' => gmdate('Y-m-d H:i:s', $now - 3600), 'kind' => 'scheduled', 'success' => true, 'checked' => 40, 'price_updated' => 3, 'stock_updated' => 2, 'deactivated' => 1, 'errors' => 0),
    array('started_at' => gmdate('Y-m-d H:i:s', $now - 86400), 'kind' => 'retry', 'success' => false, 'code' => 'fetch_failed', 'checked' => 0, 'errors' => 1),
    array('started_at' => gmdate('Y-m-d H:i:s', $now - 172800), 'kind' => 'reconcile', 'success' => true, 'checked' => 120, 'price_updated' => 5, 'stock_updated' => 0, 'deactivated' => 0, 'errors' => 2),
    array('started_at' => gmdate('Y-m-d H:i:s', $now - 200000), 'kind' => 'manual', 'success' => true, 'checked' => 40, 'price_updated' => 0, 'stock_updated' => 0, 'deactivated' => 0, 'errors' => 0),
);
for ($i = 1; $i <= 3; $i++) { $w->insert('wp_hci_product_map', array('source_product_id' => $i, 'dest_product_id' => 900 + $i, 'import_status' => 'imported', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00')); $GLOBALS['__fake_wc_products'][900 + $i] = array('type' => 'simple', 'data' => array('status' => 'publish')); }
update_option('hci_sync_history', $hist, false);
update_option('hci_sync_cursor_gmt', gmdate('Y-m-d H:i:s', $now - 3600), false);
$GLOBALS['__fake_as_single_actions'][] = array('timestamp' => $now + 86400, 'hook' => 'hci_daily_sync_slot', 'args' => array(), 'group' => 'hci-sync');
update_option('hci_last_sync_summary', $hist[0], false);
$_GET = array();
shot_save('sync-ok', shot_render(fn () => HCI_Sync::render_page()));
update_option('hci_last_sync_summary', $hist[1], false);
shot_save('sync-warn', shot_render(fn () => HCI_Sync::render_page()));
set_transient('hci_sync_running', time(), 900);
shot_save('sync-busy', shot_render(fn () => HCI_Sync::render_page()));
delete_transient('hci_sync_running');
delete_option('hci_last_sync_summary'); delete_option('hci_sync_cursor_gmt'); delete_option('hci_sync_history');
shot_save('sync-idle', shot_render(fn () => HCI_Sync::render_page()));

// products grid + review
$entry = static fn (int $id, string $name, string $type = 'simple'): array => array(
    'source_product_id' => $id, 'name' => $name, 'short_description' => 'توضیح کوتاه', 'sku' => 'hmp-' . $id, 'price' => '120000', 'stock_quantity' => 5, 'stock_status' => 'instock',
    'category_names' => array('تینت لب'), 'image_url' => null, 'featured_image' => null, 'images' => array(), 'product_type' => $type, 'is_active' => true,
    'variations' => $type === 'variable' ? array(array('variation_id' => $id * 10 + 1, 'attributes' => array(array('name' => 'رنگ', 'option' => '۱')), 'price' => '130000', 'stock_quantity' => 2, 'stock_status' => 'instock', 'sku' => null)) : array(),
);
set_transient('hci_products_cache', array($entry(21, 'رژ لب پیل‌آف استخری اولی بولا'), $entry(22, 'تینت متغیر', 'variable'), $entry(23, 'کرم مرطوب‌کننده'), $entry(24, 'ریمل حجم‌دهنده')), 600);
$w->insert('wp_hci_product_map', array('source_product_id' => 23, 'import_status' => 'partial', 'error_message' => 'بعضی تنوع‌های این محصول ساخته نشد؛ برای همین محصول به فروشگاه شما اضافه نشد. دوباره تلاش کنید.', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00'));
set_transient('hci_selection_4', array('21' => $entry(21, 'رژ لب پیل‌آف استخری اولی بولا'), '22' => $entry(22, 'تینت متغیر', 'variable'), '23' => $entry(23, 'کرم مرطوب‌کننده')), 1800);
$_GET = array('page' => 'heymode-client-importer-products');
shot_save('products', shot_render(fn () => HCI_Products::render_grid_page()));
$_GET = array('page' => 'heymode-client-importer-review');
shot_save('review', shot_render(fn () => HCI_Products::render_review_page()));

// ---------------------------------------------------------------- مرحله ۷: حالت‌های تازه
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing');
update_option('hci_manual_policy', 'keep', false);
shot_save('pricing-keep', shot_render(fn () => HCI_Admin::render_page()));

// فهرست تغییر دستی (نام‌های بلند فارسی)
$long = array('رژ لب مایع مات ماندگار با فرمول مرطوب‌کننده و عصاره‌ی ویتامین ای (رنگ شماره‌ی چهل و دو)', 'سایه چشم پالت دوازده رنگ', 'ریمل حجم‌دهنده ضدآب', 'کرم پودر مات با پوشش کامل', 'تینت لب پیل‌آف استخری اولی بولا');
for ($i = 1; $i <= 25; $i++) {
    $mp = new WC_Product_Simple(); $mp->set_name($long[$i % 5] . ' ' . HCI_UI::digits((string) $i)); $mp->set_regular_price((string) (100000 + $i * 1234)); $mp->set_sku('vsp-' . $i);
    $mid = $mp->save();
    update_post_meta($mid, '_hci_source_product_id', 500 + $i);
    update_post_meta($mid, '_hci_manual_price_at', $now - 3600 * $i);
    if ($i % 3 === 0) { update_post_meta($mid, '_hci_manual_stock_at', $now - 1800 * $i); }
    if ($i % 7 === 0) { update_post_meta($mid, '_hci_source_active', 0); }
    update_post_meta($mid, '_hci_source_price', (string) (90000 + $i * 1000));
}
update_option('hci_sync_history', $hist, false);
update_option('hci_sync_cursor_gmt', gmdate('Y-m-d H:i:s', $now - 3600), false);
update_option('hci_last_sync_summary', array_merge($hist[0], array('skipped_manual' => 25)), false);
$_GET = array();
shot_save('sync-manual', shot_render(fn () => HCI_Sync::render_page()));
update_option('hci_manual_policy', 'overwrite', false);

// محصولات: فهرست بزرگ‌تر با نام‌های بلند
$many = array();
for ($i = 1; $i <= 12; $i++) { $many[] = $entry(200 + $i, $long[$i % 5], $i % 4 === 0 ? 'variable' : 'simple'); $many[$i - 1]['category_path'] = array(array('id' => 7, 'name' => 'آرایش', 'slug' => 'a', 'parent_id' => null)); }
set_transient('hci_products_cache', $many, 600);
$_GET = array('page' => 'heymode-client-importer-products');
$gridHtml = shot_render(fn () => HCI_Products::render_grid_page());
shot_save('products-many', $gridHtml);
// ورقه‌ی فیلتر باز (موبایل)
shot_save('products-sheet', str_replace(array('class="wrap hci-app"', 'class="hci-filter-sheet"', 'id="hci-sheet-backdrop" hidden'), array('class="wrap hci-app hci-js"', 'class="hci-filter-sheet hci-is-open"', 'id="hci-sheet-backdrop"'), $gridHtml));
// نوار انتخاب نمایان
shot_save('products-selected', str_replace(array('id="hci-selbar" hidden', 'class="hci-gridform"', '<strong id="hci-selection-counter" class="hci-selbar__count" aria-live="polite"></strong>'), array('id="hci-selbar"', 'class="hci-gridform hci-has-selection"', '<strong id="hci-selection-counter" class="hci-selbar__count" aria-live="polite">۳ محصول انتخاب شده</strong>'), $gridHtml));
// مودال «بفروشش» باز
shot_save('products-modal', str_replace('id="hci-modal-overlay" class="hci-modal-overlay" style="display:none"', 'id="hci-modal-overlay" class="hci-modal-overlay"', $gridHtml));
$_GET = array('page' => 'heymode-client-importer-products', 'category' => '7', 'stock' => 'instock', 'only_not_imported' => '1', 'sort' => 'cheapest', 's' => 'رژ');
shot_save('products-filtered', shot_render(fn () => HCI_Products::render_grid_page()));
$_GET = array('page' => 'heymode-client-importer-products', 's' => 'محصولی-که-وجود-ندارد');
shot_save('products-empty', shot_render(fn () => HCI_Products::render_grid_page()));

// بازبینی با پیش‌نمایش توضیح و هشدار نام برند + پنجره‌ی ویرایش
$rv = array();
foreach (array(301 => '<p>ضدآب، ماندگار و <strong>بدون لک‌شدگی</strong>.</p><ul><li>مناسب انواع پوست</li><li>حجم ۳۰ میلی‌لیتر</li></ul><p>فروشگاه هی‌مد</p>', 302 => '<p>توضیح کوتاه بسیار بسیار طولانی برای بررسی شکستن متن در موبایل: این محصول با فرمولی ویژه ساخته شده و برای استفاده‌ی روزانه مناسب است و رنگ آن تا ساعت‌ها روی پوست باقی می‌ماند.</p>') as $id => $d) {
    $e = $entry($id, $long[$id % 5], 'simple'); $e['short_description'] = $d; $rv[(string) $id] = $e;
}
set_transient('hci_selection_4', $rv, 1800);
$_GET = array('page' => 'heymode-client-importer-review');
$revHtml = shot_render(fn () => HCI_Products::render_review_page());
shot_save('review-desc', $revHtml);
shot_save('review-editor', str_replace(array('id="hci-editor-overlay" hidden', 'id="hci-editor-code" class="hci-editor__code" rows="12" dir="ltr" hidden', 'id="hci-editor-visual-wrap"', 'id="hci-editor-tab-visual" class="hci-tab hci-tab--active" aria-selected="true"', 'id="hci-editor-tab-code" class="hci-tab" aria-selected="false"'), array('id="hci-editor-overlay"', 'id="hci-editor-code" class="hci-editor__code" rows="12" dir="ltr"', 'id="hci-editor-visual-wrap" hidden', 'id="hci-editor-tab-visual" class="hci-tab" aria-selected="false"', 'id="hci-editor-tab-code" class="hci-tab hci-tab--active" aria-selected="true"'), $revHtml));
// ---------------------------------------------------------------- مرحله ۸: آموزش
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'guide');
$guideHtml = shot_render(fn () => HCI_Admin::render_page());
shot_save('guide', $guideHtml);
shot_save('guide-open', preg_replace('/<details class="hci-lesson" id="([^"]+)">/', '<details class="hci-lesson" id="$1" open>', str_replace('<details><summary>', '<details open><summary>', $guideHtml)));
// هر درس جدا (فقط همان باز) برای اسکرین‌شات تک‌تک درس‌ها
$closed = str_replace(' open>', '>', $guideHtml);
foreach (HCI_Guide::lessons() as $i => $l) {
    $one = str_replace('<details class="hci-lesson" id="' . $l['id'] . '">', '<details class="hci-lesson" id="' . $l['id'] . '" open>', $closed);
    shot_save('guide-lesson-' . ($i + 1), $one);
}
echo "ok2\n";


// مرحله ۸.۱ — نوار «اعلان‌های سایت» (اعلان نمونه؛ با قالب واقعی امتحان نشده)
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
$sample = '<div class="notice notice-error is-dismissible"><p><strong>لایسنس قالب فعال نیست.</strong> برای دریافت به‌روزرسانی‌ها لایسنس را وارد کنید. این یک متن طولانی نمونه است تا شکستن خط در موبایل دیده شود.</p><button type="button" class="notice-dismiss"><span class="screen-reader-text">بستن</span></button></div>'
    . '<div class="notice notice-warning"><p>یک افزونه‌ی دیگر نیاز به به‌روزرسانی دارد.</p></div>'
    . '<div class="updated notice"><p>تنظیمات قالب ذخیره شد.</p></div>'
    . '<div class="notice notice-success hci-notice"><p>پیام خودِ هی‌مد: ذخیره شد.</p></div>';
$render = static function (string $notices): string {
    $r = new ReflectionClass('HCI_Notices');
    foreach (array('html' => '', 'rendered' => false, 'capturing' => false) as $k => $v) { $p = $r->getProperty($k); $p->setAccessible(true); $p->setValue(null, $v); }
    ob_start(); HCI_Notices::start(); echo $notices; HCI_Notices::stop(); ob_end_clean();
    return shot_render(fn () => HCI_Admin::render_page());
};
shot_save('notices-none', $render(''));
$closed = $render($sample);
shot_save('notices-closed', $closed);
shot_save('notices-open', str_replace('<details class="hci-notices__box">', '<details class="hci-notices__box" open>', $closed));
echo "ok3\n";
