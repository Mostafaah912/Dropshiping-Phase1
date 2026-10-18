<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۶: سیستم طراحی (فونت، آیکون، هدر و تب‌ها، بدون منبع خارجی، کنتراست) (PHP " . PHP_VERSION . ")\n";

function s6_reset(): Fake_WPDB {
    hci_test_reset_wc_fakes();
    $w = hci_test_create_product_map_db();
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array();
    $GLOBALS['__test_current_user_id'] = 6;
    $GLOBALS['__test_enqueued'] = array();
    $_GET = array(); $_POST = array();
    update_option('hci_conn_source_url', 'https://wholesale.heymode.ir/?rest_route=/hmw/v1', false);
    update_option('hci_conn_key', 'K', false);
    update_option('hci_conn_last_attempt', time(), false);
    update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
    return $w;
}
function s6_render(callable $fn): string { ob_start(); $fn(); return (string) ob_get_clean(); }

$css = (string) file_get_contents(HCI_REPO_ROOT . '/assets/css/hci-admin.css');
$js = (string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js');

// ============================================================================
test_section('فونت و مجوزها داخل پلاگین');
$font = HCI_REPO_ROOT . '/assets/fonts/Vazirmatn-Variable.woff2';
test_assert(is_file($font) && filesize($font) > 50000 && filesize($font) < 200000 && file_get_contents($font, false, null, 0, 4) === 'wOF2', 'Vazirmatn (variable، woff2 واقعی) هست و حجمش ' . (int) (filesize($font) / 1024) . ' کیلوبایت و زیر ۲۰۰ است');
test_assert(strpos((string) file_get_contents(HCI_REPO_ROOT . '/assets/fonts/OFL.txt'), 'SIL OPEN FONT LICENSE') !== false, 'مجوز فونت (OFL) کنار فونت است');
test_assert(strpos((string) file_get_contents(HCI_REPO_ROOT . '/assets/icons-LICENSE-Apache-2.0.txt'), 'Apache License') !== false, 'مجوز آیکون‌ها (Apache 2.0) در پلاگین است');
test_assert(strpos($css, 'font-weight: 100 900') !== false && strpos($css, 'font-display: swap') !== false, 'فونت با @font-face، همه‌ی وزن‌ها و font-display: swap');

// ============================================================================
test_section('آیکون‌های درون‌خطی');
$needed = array('tune', 'link', 'calculate', 'sync', 'delete_sweep', 'check_circle', 'error', 'warning', 'info', 'schedule', 'update', 'history', 'expand_more', 'find_in_page', 'save', 'delete_forever', 'lock', 'help');
$bad = array();
foreach ($needed as $name) {
    $svg = hci_icon($name);
    if (strpos($svg, '<svg') !== 0 || strpos($svg, 'aria-hidden="true"') === false || !preg_match('/<path d="M[^"]{20,}"/', $svg)) { $bad[] = $name; }
}
test_assert($bad === array(), 'هر ۱۸ آیکون خواسته‌شده با aria-hidden و مسیر واقعی رندر می‌شود' . ($bad ? ': ' . implode(',', $bad) : ''));
test_assert(hci_icon('does_not_exist') === '' && strpos(hci_icon('sync', 'hci-spin'), 'hci-spin') !== false, 'آیکون ناشناخته رشته‌ی خالی می‌دهد؛ کلاس اضافه می‌شود');

// ============================================================================
test_section('بدون هیچ منبع خارجی (HTML هر صفحه + CSS + JS)');
$w = s6_reset();
$pages = array(
    'اتصال' => array(array('page' => 'heymode-client-importer', 'tab' => 'connection'), fn () => HCI_Admin::render_page()),
    'قیمت‌گذاری' => array(array('page' => 'heymode-client-importer', 'tab' => 'pricing'), fn () => HCI_Admin::render_page()),
    'پاک‌سازی' => array(array('page' => 'heymode-client-importer', 'tab' => 'reset'), fn () => HCI_Admin::render_page()),
    'بروزرسانی' => array(array('page' => 'heymode-client-importer-sync'), fn () => HCI_Sync::render_page()),
    'محصولات' => array(array('page' => 'heymode-client-importer-products'), fn () => HCI_Products::render_grid_page()),
    'بازبینی' => array(array('page' => 'heymode-client-importer-review'), fn () => HCI_Products::render_review_page()),
);
set_transient('hci_products_cache', array(array('source_product_id' => 1, 'name' => 'نمونه', 'sku' => 'hmp-1', 'price' => '1000', 'stock_status' => 'instock', 'product_type' => 'simple', 'image_url' => null, 'category_path' => array(), 'variations' => array())), 600);
set_transient('hci_selection_6', array('1' => array('source_product_id' => 1, 'name' => 'نمونه', 'sku' => 'hmp-1', 'price' => '1000', 'product_type' => 'simple', 'variations' => array(), 'category_names' => array(), 'images' => array(), 'featured_image' => null)), 600);
update_option('hci_sync_history', array(array('started_at' => '2026-10-18 08:22:00', 'kind' => 'manual', 'success' => true, 'checked' => 5, 'errors' => 0)), false);
$htmls = array();
foreach ($pages as $label => [$get, $fn]) {
    $_GET = $get;
    $htmls[$label] = s6_render($fn);
    $h = $htmls[$label];
    preg_match_all('#\b(?:src|href|action)="(https?://[^"/]+)#i', $h, $hosts);
    $external = array_values(array_unique(array_filter($hosts[1], static fn (string $u): bool => strpos($u, 'client-test-site.invalid') === false)));
    test_assert($external === array() && !preg_match('#<link\b|<script\b[^>]*\bsrc=|@import|tailwind|googleapis|gstatic|cdn\.|fonts\.g#i', $h), "[{$label}] هیچ منبع خارجی، لینک stylesheet یا اسکریپت خارجی در HTML نیست" . ($external ? ': ' . implode(',', $external) : ''));
}
test_assert(!preg_match('#tailwind|googleapis|gstatic|cdn\.|https?://|@import|material-symbols#i', $css . $js), 'CSS و JS هیچ آدرس یا CDN خارجی ندارند');
$php = '';
foreach (glob(HCI_REPO_ROOT . '/includes/*.php') as $f) { $php .= file_get_contents($f); }
test_assert(!preg_match('#wp_enqueue_(style|script)\([^)]*https?://#', $php), 'هیچ enqueue با آدرس خارجی در کد نیست');

// ============================================================================
test_section('هدر و تب‌های واقعی؛ تب فعال با aria-current؛ هدر داخل لفاف (نه fixed)');
$expectActive = array('اتصال' => 'اتصال', 'قیمت‌گذاری' => 'قیمت‌گذاری', 'پاک‌سازی' => 'پاک‌سازی', 'بروزرسانی' => 'بروزرسانی');
foreach ($pages as $label => $_) {
    $h = $htmls[$label];
    test_assert(strpos($h, 'dir="rtl"') !== false && strpos($h, 'class="wrap hci-app"') !== false && strpos($h, 'hci-appbar') !== false && strpos($h, 'تنظیمات هی‌مد') !== false && strpos($h, 'مدیریت یکپارچه افزونه') !== false, "[{$label}] لفاف hci-app راست‌به‌چپ و هدر «تنظیمات هی‌مد»");
    test_assert(preg_match_all('/<a [^>]*class="hci-tab[ "]/', $h) === 5 && strpos($h, 'tab=guide') !== false && strpos($h, 'tab=connection') !== false && strpos($h, 'tab=pricing') !== false && strpos($h, 'tab=reset') !== false && strpos($h, 'page=heymode-client-importer-sync') !== false, "[{$label}] پنج تب (چهار تب قبلی + «آموزش» در آخر) با لینک واقعی");
    $count = substr_count($h, 'aria-current="page"');
    if (isset($expectActive[$label])) {
        preg_match('#<a [^>]*aria-current="page"[^>]*>.*?</a>#su', $h, $m);
        test_assert($count === 1 && isset($m[0]) && strpos($m[0], 'hci-tab--active') !== false && strpos(strip_tags($m[0]), $expectActive[$label]) !== false, "[{$label}] فقط تب «{$expectActive[$label]}» aria-current=page و فعال است");
    } else {
        test_assert($count === 0, "[{$label}] صفحه‌ی محصولات تب فعالی ندارد");
    }
}
test_assert(!preg_match('/\.hci-appbar[^{]*\{[^}]*position:\s*(fixed|sticky)/', $css) && !preg_match('/\.hci-(header|tabs)[^{]*\{[^}]*position:\s*(fixed|sticky)/', $css), 'هدر و تب‌ها fixed/sticky نیستند');
// مرحله ۸: قاعده‌های @media print (برای چاپ آموزش) کنار گذاشته می‌شوند؛ روی صفحه‌ی نمایش چیزی تغییر نمی‌کند.
$cssScreen = preg_replace('/@media print\s*\{(?:[^{}]|\{[^{}]*\})*\}/', '', $css);
test_assert(strpos($cssScreen, '#wpcontent') === false && strpos($cssScreen, '#adminmenu') === false && strpos($cssScreen, '#wpadminbar') === false, 'CSS به #wpcontent، منو و نوار وردپرس دست نمی‌زند');
test_assert(strpos($css, 'body.hci-screen') !== false && preg_match_all('/^[^@\/\s}][^{]*\{/m', $css, $sel) && count(array_filter($sel[0], static fn ($r) => strpos($r, 'hci-') === false && strpos($r, 'from') === false && strpos($r, 'to') === false && strpos($r, '@') === false && strpos($r, '%') === false)) === 0, 'همه‌ی قاعده‌های CSS زیر پیشوند hci- یا body.hci-screen‌اند (به بقیه‌ی پیشخوان اثری ندارند)');

test_section('کلاس body و بارگذاری فقط روی صفحه‌ی پلاگین');
$_GET = array('page' => 'plugins');
test_assert(HCI_UI::body_class('wp-admin') === 'wp-admin', 'روی صفحه‌های دیگر پیشخوان کلاس اضافه نمی‌شود');
$_GET = array();
test_assert(HCI_UI::body_class('wp-admin') === 'wp-admin', 'بدون پارامتر page هم نه');
foreach (array('heymode-client-importer', 'heymode-client-importer-products', 'heymode-client-importer-review', 'heymode-client-importer-sync') as $slug) {
    $_GET = array('page' => $slug);
    test_assert(HCI_UI::body_class('wp-admin') === 'wp-admin hci-screen', "روی «{$slug}» کلاس hci-screen اضافه می‌شود");
}
$GLOBALS['__test_enqueued'] = array();
HCI_UI::enqueue('index.php'); HCI_UI::enqueue('edit.php'); HCI_UI::enqueue('toplevel_page_woocommerce');
test_assert($GLOBALS['__test_enqueued'] === array(), 'CSS/JS روی صفحه‌های دیگر بارگذاری نمی‌شود');
HCI_UI::enqueue('toplevel_page_heymode-client-importer');
test_assert(count($GLOBALS['__test_enqueued']) === 2 && str_ends_with($GLOBALS['__test_enqueued'][0][2], 'assets/css/hci-admin.css') && str_ends_with($GLOBALS['__test_enqueued'][1][2], 'assets/js/hci-admin.js'), 'روی صفحه‌ی پلاگین فقط یک CSS و یک JS مشترک');

// ============================================================================
test_section('چیپ وضعیت واقعی اتصال در هدر (نه «آماده به کار» ساختگی)');
foreach (array('connected' => array('متصل', 'ok'), 'disabled' => array('قطع شده توسط هی‌مد', 'bad'), 'unreachable' => array('ارتباط ممکن نیست', 'warn'), 'not_activated' => array('متصل نیست', 'bad')) as $st => [$text, $kind]) {
    update_option('hci_conn_state', array('status' => $st, 'checked_at' => time()), false);
    $_GET = array('page' => 'heymode-client-importer-sync');
    $h = s6_render(fn () => HCI_Sync::render_page());
    test_assert(strpos($h, 'hci-chip hci-chip--' . $kind . '" role="status">') !== false && strpos(preg_replace('/<svg.*?<\/svg>/s', '', $h), '>' . $text . '</span>') !== false && strpos($h, 'آماده به کار') === false, "وضعیت {$st} ⇒ چیپ «{$text}» ({$kind})");
}
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
foreach ($htmls as $label => $h) {
    test_assert(strpos($h, 'وب‌هوک') === false && strpos($h, 'مستندات راهنما') === false && strpos($h, 'پشتیبانی فنی') === false && strpos($h, 'آواتار') === false, "[{$label}] متن‌های ساختگی طراحی (وب‌هوک، لینک‌های بی‌مقصد فوتر، آواتار) نیست");
}
test_assert(strpos($htmls['قیمت‌گذاری'], 'کیف‌پول') === false && strpos($htmls['قیمت‌گذاری'], 'فرمول هوشمند') === false, 'جمله‌ی ساختگی «کیف‌پول» و برچسب «فرمول هوشمند» نیست');
test_assert(strpos($htmls['پاک‌سازی'], 'راهنمای وضعیت‌های بصری') === false && strpos($htmls['پاک‌سازی'], 'آزمایش زنده') === false && strpos($htmls['پاک‌سازی'], 'فرم تعاملی') === false && strpos($htmls['پاک‌سازی'], 'مستندات استاندارد') === false, 'یادداشت‌های طراح در صفحه‌ی پاک‌سازی نیست');
test_assert(strpos($htmls['بروزرسانی'], 'همگام‌سازی') === false && strpos($htmls['بروزرسانی'], 'اتصال وب') === false, 'نشان‌های نادرست «همگام‌سازی لحظه‌ای/وب‌هوک» در صفحه‌ی بروزرسانی نیست');

// ============================================================================
test_section('اتصال: هر چهار حالت و بی‌رازی');
foreach (array('connected' => array('ok', 'اتصال شما با هی‌مد برقرار است'), 'disabled' => array('bad', 'اتصال برقرار نیست'), 'unreachable' => array('warn', 'اتصال برقرار نیست'), 'not_activated' => array('bad', 'اتصال برقرار نیست')) as $st => [$kind, $headline]) {
    update_option('hci_conn_state', array('status' => $st, 'checked_at' => time()), false);
    $_GET = array('page' => 'heymode-client-importer', 'tab' => 'connection');
    $h = s6_render(fn () => HCI_Admin::render_page());
    test_assert(strpos($h, 'hci-status--' . $kind) !== false && strpos($h, $headline) !== false && strpos($h, 'بررسی دوباره') !== false, "حالت {$st}: کارت {$kind} با متن فعلی و دکمه‌ی «بررسی دوباره»");
    test_assert(strpos($h, 'wholesale.heymode.ir') === false && strpos($h, 'rest_route') === false && !preg_match('/<input[^>]+type="(text|password|url)"/', $h) && strpos($h, '>K<') === false, "حالت {$st}: هیچ فیلد، آدرس یا کلیدی نیست");
}

// ============================================================================
test_section('پیام‌های تازه‌ی کار: موفقیت/خطا با آیکون و نقش مناسب');
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing', 'hci_notice' => 'pricing_saved');
$h = s6_render(fn () => HCI_Admin::render_page());
test_assert(preg_match('#hci-note--ok" role="status"><svg.*?</svg><div>تنظیمات ذخیره شد\.</div>#su', $h) === 1, 'ذخیره‌ی موفق: اعلان سبز با آیکون و role=status');
set_transient('hci_pricing_form_6', array('errors' => array('x'), 'raw' => array()), 60);
$_GET['hci_notice'] = 'pricing_invalid';
test_assert(strpos(s6_render(fn () => HCI_Admin::render_page()), 'hci-note--error" role="alert"') !== false, 'خطای اعتبارسنجی: role=alert');
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing');
$h = s6_render(fn () => HCI_Admin::render_page());
test_assert(strpos($h, 'role="switch"') !== false && strpos($h, 'name="apply_categories"') !== false && strpos($h, 'hci-switch') !== false, 'گزینه‌ی دسته‌بندی چک‌باکس واقعی با ظاهر کلید است (همان فیلد قبلی)');
test_assert(strpos($h, 'for="hci_fixed_amount"') !== false && strpos($h, 'for="hci_percent"') !== false && strpos($h, 'for="hci_default_status"') !== false && strpos($h, 'for="hci_sample_price"') !== false && strpos($h, 'for="hci_apply_categories"') !== false, 'همه‌ی فیلدها برچسب دارند');
test_assert(strpos($h, 'name="action" value="hci_save_pricing"') !== false && preg_match('/hci_save_pricing[^"]*" value="test-nonce"|name="_wpnonce"/', $h) === 1, 'فرم و nonce واقعی ذخیره دست‌نخورده است');

// ============================================================================
test_section('کنتراست: همه‌ی جفت‌های متن/زمینه‌ی واقعی (از متغیرهای خودِ CSS) حداقل ۴٫۵');
preg_match_all('/--hci-([\w-]+):\s*(#[0-9a-fA-F]{6})/', $css, $mm);
$v = array_combine($mm[1], $mm[2]);
$lum = static function (string $hex): float {
    $c = array_map(static fn ($h) => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
    $c = array_map(static fn ($x) => $x <= 0.03928 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4, $c);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};
$ratio = static function (string $a, string $b) use ($lum): float { [$x, $y] = array($lum($a), $lum($b)); return (max($x, $y) + 0.05) / (min($x, $y) + 0.05); };
$pairs = array(
    array('text', 'card'), array('text', 'bg'), array('text', 'surface-1'), array('text-2', 'card'), array('text-2', 'bg'), array('text-2', 'surface-1'), array('text-2', 'surface-2'),
    array('text-3', 'card'), array('text-3', 'bg'), array('text-3', 'surface-1'), array('text-3', 'success-soft'), array('text-3', 'danger-soft'), array('text-3', 'surface-3'), array('disabled-text', 'surface-3'),
    array('#ffffff', 'primary'), array('#ffffff', 'primary-hover'), array('#ffffff', 'danger'), array('#ffffff', '#93000a'),
    array('primary', 'card'), array('primary', 'bg'), array('primary', 'surface-2'), array('primary-hover', 'surface-3'), array('primary-hover', 'bg'), array('primary-hover', 'primary-soft'),
    array('success', 'success-soft'), array('success', 'card'), array('success', '#def5e6'), array('#00522c', '#def5e6'), array('#00522c', 'success-soft'), array('success', 'success-bg'),
    array('warning', 'warning-bg'), array('warning', 'card'), array('warning', '#ffe9c8'),
    array('danger', 'card'), array('danger', 'danger-bg'), array('danger', 'danger-soft'), array('#93000a', 'danger-bg'), array('#93000a', 'danger-soft'),
    array('#0032c4', 'info-bg'), array('#0b2a8f', 'info-bg'), array('#0032c4', '#eaf0ff'),
);
$low = array();
foreach ($pairs as [$f, $b]) {
    $F = $v[$f] ?? $f; $B = $v[$b] ?? $b;
    if ($ratio($F, $B) < 4.5) { $low[] = "{$f} {$F} روی {$b} {$B} = " . round($ratio($F, $B), 2); }
}
test_assert(count($pairs) >= 40 && $low === array(), count($pairs) . ' جفت‌رنگ بررسی شد، همه ≥ ۴٫۵' . ($low ? ' — پایین: ' . implode('؛ ', $low) : ''));
test_evidence('نمونه‌ی مقایسه با رنگ پیشنهادی طراحی', array('#747687 روی #eff4fa' => round($ratio('#747687', '#eff4fa'), 2), 'رنگ استفاده‌شده --hci-text-3 ' . $v['text-3'] . ' روی #eff4fa' => round($ratio($v['text-3'], '#eff4fa'), 2)));
foreach (array('primary' => '#3858e9', 'primary-hover' => '#133cd1', 'bg' => '#eff4fa', 'card' => '#ffffff', 'success' => '#006d3d', 'success-bg' => '#95f4b4', 'warning' => '#975900', 'warning-bg' => '#fff9ed', 'danger' => '#ba1a1a', 'danger-bg' => '#ffdad6', 'text' => '#161c20', 'text-2' => '#444655', 'line' => '#c4c5d8', 'surface-1' => '#e9eef4', 'surface-2' => '#e3e9ee', 'surface-3' => '#dde3e8') as $name => $hex) {
    test_assert(($v[$name] ?? '') === $hex, "رنگ طراحی --hci-{$name} = {$hex}");
}

// ============================================================================
test_section('موبایل و دسترسی‌پذیری در CSS');
test_assert(strpos($css, '@media (max-width: 782px)') !== false && strpos($css, '@media (max-width: 640px)') !== false && strpos($css, '@media (max-width: 480px)') !== false, 'نقطه‌های شکست ۷۸۲ و ۶۴۰ (جدول به کارت) و ۴۸۰');
test_assert(strpos($css, 'overflow-x: auto') !== false && strpos($css, 'scrollbar-width: none') !== false, 'تب‌بار نوار افقی قابل اسکرول');
test_assert(strpos($css, 'grid-column: 1 / -1') !== false && strpos($css, 'repeat(2, 1fr)') !== false, 'کاشی‌های آماری دو ستونه و کاشی آخر دو ستون');
test_assert(preg_match('/\.hci-btn[^{]*\{[^}]*height: 44px/', $css) === 1 && preg_match('/\.hci-tab\s*\{[^}]*min-height: 44px/', $css) === 1 && strpos($css, 'height: 44px; padding: 0 16px') !== false, 'ارتفاع دکمه، تب و فیلد ۴۴ پیکسل (هدف لمسی)');
test_assert(strpos($css, ':focus-visible') !== false && strpos($css, 'prefers-reduced-motion') !== false && strpos($css, 'animation: none !important') !== false, 'فوکوس دیدنی و خاموش‌شدن حرکت با prefers-reduced-motion');
test_assert(strpos($css, '0 1px 3px rgba(0, 0, 0, 0.04)') !== false && strpos($css, 'max-width: 1100px') !== false, 'سایه و عرض بیشینه‌ی ۱۱۰۰ طبق طراحی');
test_assert(strpos($htmls['بروزرسانی'], 'data-label="چه نوعی"') !== false, 'جدول تاریخچه برای تبدیل به کارت data-label دارد');
test_assert(strpos($js, 'scrollIntoView') !== false && strpos($js, 'hci-tab--active') !== false, 'تب فعال هنگام باز شدن صفحه در دید می‌آید');

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
