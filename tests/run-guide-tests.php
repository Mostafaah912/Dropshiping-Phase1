<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۸: زبانه‌ی «آموزش» (ساختار، تصویرها، هماهنگی با کد، لینک‌ها) (PHP " . PHP_VERSION . ")\n";

function gd_reset(string $status = 'connected'): void {
    hci_test_reset_wc_fakes();
    $GLOBALS['wpdb'] = hci_test_create_product_map_db();
    $GLOBALS['__test_options'] = array();
    $GLOBALS['__test_user_meta'] = array();
    $GLOBALS['__test_current_user_id'] = 21;
    update_option('hci_conn_source_url', 'https://x.invalid/wp-json/hmw/v1', false);
    update_option('hci_conn_key', 'k', false);
    update_option('hci_conn_last_attempt', time(), false);
    update_option('hci_conn_state', array('status' => $status, 'checked_at' => time()), false);
    $_GET = array();
}
function gd_render(array $get): string {
    $_GET = $get;
    ob_start();
    if (($get['page'] ?? '') === 'heymode-client-importer-sync') { HCI_Sync::render_page(); }
    elseif (($get['page'] ?? '') === 'heymode-client-importer-products') { HCI_Products::render_grid_page(); }
    elseif (($get['page'] ?? '') === 'heymode-client-importer-review') { HCI_Products::render_review_page(); }
    else { HCI_Admin::render_page(); }
    return (string) ob_get_clean();
}
function gd_text(string $html): string {
    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<(script|style|svg)\b.*?</\1>#s', ' ', $html)), ENT_QUOTES, 'UTF-8'));
}

gd_reset();
$errors = array();
set_error_handler(static function (int $no, string $str, string $file, int $line) use (&$errors): bool { $errors[] = "$str @ " . basename($file) . ":$line"; return true; });
$html = gd_render(array('page' => 'heymode-client-importer', 'tab' => 'guide'));
restore_error_handler();
$text = gd_text($html);

// ============================================================================
test_section('صفحه بالا می‌آید: بدون خطا و هشدار PHP، راست‌به‌چپ، تب «آموزش» آخر و فعال');
test_assert($errors === array(), 'بدون هیچ خطا/هشدار/اعلان PHP' . ($errors ? ': ' . implode(' | ', array_slice($errors, 0, 3)) : ''));
test_assert(strpos($html, 'class="wrap hci-app" dir="rtl" lang="fa"') !== false && strpos($html, '<h1 class="hci-page-title">آموزش</h1>') !== false, 'dir=rtl و عنوان «آموزش»');
test_assert(strpos($text, 'هر قسمت را کوتاه و ساده توضیح داده‌ایم. از بالا شروع کنید یا مستقیم بروید سراغ چیزی که می‌خواهید.') !== false, 'جمله‌ی بالای صفحه');
preg_match_all('#<a href="([^"]+)" class="hci-tab[^"]*"( aria-current="page")?>.*?</svg>([^<]+)</a>#su', $html, $tabs, PREG_SET_ORDER);
test_assert(count($tabs) === 5 && trim($tabs[4][3]) === 'آموزش' && $tabs[4][2] === ' aria-current="page"' && strpos($tabs[4][1], 'tab=guide') !== false, 'پنج تب؛ «آموزش» آخرین تب، با aria-current="page" و لینک tab=guide');
test_assert(substr_count($html, 'aria-current="page"') === 1, 'فقط همان تب aria-current دارد');
$css = (string) file_get_contents(HCI_REPO_ROOT . '/assets/css/hci-admin.css');
test_assert(strpos($css, 'text-align: right') !== false && strpos($css, 'direction: rtl') !== false, 'CSS: direction=rtl و text-align=right روی .hci-app');

// ============================================================================
test_section('ساختار: ۱۳ درس با قالب ثابت');
$lessons = HCI_Guide::lessons();
$ids = array('lesson-start', 'lesson-connection', 'lesson-pricing', 'lesson-find', 'lesson-select', 'lesson-review', 'lesson-import', 'lesson-sell', 'lesson-update', 'lesson-manual', 'lesson-cleanup', 'lesson-help', 'lesson-words');
test_assert(array_column($lessons, 'id') === $ids && count($lessons) === 13, '۱۳ درس به همان ترتیب فهرست درخواستی');
foreach ($lessons as $i => $l) {
    $id = $l['id'];
    test_assert(strpos($html, '<details class="hci-lesson" id="' . $id . '"') !== false, "لنگر #{$id} وجود دارد (details/summary بومی)");
    test_assert(strpos($html, '<a href="#' . $id . '">') !== false, "چیپ فهرست درس‌ها به #{$id} می‌رود");
    test_assert(count($l['steps']) <= 5 && count($l['notes']) <= 2, "[{$id}] حداکثر ۵ قدم و ۲ نکته");
    foreach ($l['steps'] as $step) { test_assert(substr_count($step, '.') <= 2 && mb_strlen($step) < 260, "[{$id}] قدم کوتاه است: " . mb_substr($step, 0, 30) . '…'); }
}
test_assert(preg_match_all('#<details class="hci-lesson" id="[^"]+" open>#', $html) === 1 && strpos($html, '<details class="hci-lesson" id="lesson-start" open>') !== false, 'فقط درس اول به‌صورت پیش‌فرض باز است');
test_assert(substr_count($html, 'این قسمت برای چیست؟') === 13 && substr_count($html, '<svg class="hci-ill"') === 13, 'هر درس: بخش «این قسمت برای چیست؟» و یک تصویر');
$withSteps = count(array_filter($lessons, static fn ($l) => $l['steps'] !== array()));
$withNotes = count(array_filter($lessons, static fn ($l) => $l['notes'] !== array()));
test_assert(substr_count($html, 'چطور انجامش بدهم؟') === $withSteps && substr_count($html, 'یادتان باشد') === $withNotes && $withSteps >= 11, "«چطور انجامش بدهم؟» ({$withSteps} درس) و «یادتان باشد» ({$withNotes} درس)");
test_assert(substr_count($html, 'رفتن به این صفحه') === 11, 'دکمه‌ی «رفتن به این صفحه» روی یازده درسی که صفحه‌ی مقصد دارند');
test_assert(strpos($html, 'hci-note--warn hci-lesson__tip') !== false && substr_count($html, 'hci-note--warn hci-lesson__tip') <= 6, 'رنگ هشدار فقط برای نکته‌های مهم');
test_assert(preg_match('#<ol class="hci-path"[^>]*>(.*?)</ol>#s', $html, $pm) === 1 && substr_count($pm[1], '<li class="hci-path__item">') === 4, 'مسیر چهارقدمی: ۴ قدم');
preg_match_all('#<li class="hci-path__item"><a href="\#([^"]+)">#', $html, $pa);
test_assert($pa[1] === array('lesson-connection', 'lesson-pricing', 'lesson-find', 'lesson-update') && !array_diff($pa[1], $ids), 'هر قدم به درس واقعی خودش می‌رود');
test_assert(strpos($text, 'اتصال') !== false && strpos($text, 'قیمت‌گذاری') !== false && strpos($text, 'انتخاب و ورود') !== false && strpos($text, 'بروزرسانی خودکار') !== false, 'عنوان قدم‌ها: اتصال، قیمت‌گذاری، انتخاب و ورود، بروزرسانی خودکار');
test_assert(strpos($css, '.hci-path { grid-template-columns: 1fr; }') !== false && strpos($css, '.hci-toc { flex-wrap: nowrap; overflow-x: auto;') !== false, 'موبایل: مسیر زیر هم، فهرست درس‌ها افقی با اسکرول داخلی');
// لینک‌های «رفتن به این صفحه»
preg_match_all('#class="hci-btn hci-btn--primary" href="([^"]+)">رفتن به این صفحه#', $html, $go);
$valid = static fn (string $u): bool => (bool) preg_match('#admin\.php\?page=heymode-client-importer(-products|-review|-sync)?(&tab=(connection|pricing|reset|sync))?$#', html_entity_decode($u));
test_assert(count($go[1]) === 11 && count(array_filter($go[1], $valid)) === 11, 'همه‌ی یازده لینک «رفتن به این صفحه» به زبانه/صفحه‌ی واقعی افزونه می‌روند');

// ============================================================================
test_section('تصویرها: فقط SVG درون‌خطی، دسترسی‌پذیر، یک اندازه، کوچک');
foreach (array_keys(HCI_Illustrations::TEXTS) as $name) {
    $svg = HCI_Illustrations::render($name);
    $ok = preg_match('#<svg class="hci-ill" viewBox="0 0 360 200" role="img" aria-labelledby="hci-ill-' . $name . '-t hci-ill-' . $name . '-d"#', $svg) === 1
        && preg_match('#<title id="hci-ill-' . $name . '-t">[^<]*[\x{0600}-\x{06FF}][^<]*</title><desc id="hci-ill-' . $name . '-d">[^<]*[\x{0600}-\x{06FF}][^<]*</desc>#u', $svg) === 1;
    test_assert($ok && strlen($svg) < 5000 && strpos($svg, '<animate') === false && strpos($svg, 'style=') === false && strpos($svg, '<image') === false && strpos($svg, 'href') === false, "تصویر «{$name}»: نقش img، عنوان و توضیح فارسی، " . strlen($svg) . ' بایت (<۵۰۰۰)، بدون انیمیشن/تصویر/لینک');
}
test_assert(count(array_unique(array_map(static fn ($n) => preg_match('/viewBox="([^"]+)"/', HCI_Illustrations::render($n), $m) ? $m[1] : '', array_keys(HCI_Illustrations::TEXTS)))) === 1, 'همه‌ی تصویرها یک نسبت (۳۶۰×۲۰۰) دارند');
test_assert(preg_match('/\.hci-ill \{[^}]*width: 100%; max-width: 420px; height: auto/', $css) === 1, 'CSS: عرض صددرصد، حداکثر ۴۲۰ و حفظ نسبت');
test_assert(preg_match('#<(img|picture|video|canvas)\b|\.(png|jpe?g|gif|webp|svg)\b|data:image#i', $html) === 0, 'در آموزش هیچ تصویر واقعی (img، png، jpg…) نیست');
test_assert(strpos(HCI_Illustrations::render('nope'), '<svg') === false, 'نام ناشناخته چیزی چاپ نمی‌کند');
test_assert(preg_match('/\.hci-ill [^{]*\{[^}]*(animation|transition)/', $css) === 0, 'بدون انیمیشن در تصویرها');
$ill = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-illustrations.php');
preg_match_all('/hci-ill\s+\.(hci-ill-[a-z0-9-]+)/', $css, $cm);
preg_match_all("/'([a-z0-9 -]+)'/", preg_replace('/\/\*.*?\*\//s', '', $ill), $um);
test_assert(count(array_unique($cm[1])) >= 20, 'رنگ‌های تصویر فقط با کلاس‌های CSS (متغیرهای --hci-) تعریف شده‌اند: ' . count(array_unique($cm[1])) . ' کلاس');
test_assert(preg_match('/#[0-9a-fA-F]{3,6}\b/', $ill) === 0, 'هیچ رنگ ثابتی داخل SVGها نیست (فقط متغیرهای تم)');

// ============================================================================
test_section('هماهنگی با کد: ساعت‌ها، مثال قیمت، متن اتصال، متن‌های مشترک');
$daily = HCI_UI::digits((string) HCI_Sync::DAILY_HOUR);
$rec = HCI_UI::digits((string) HCI_Sync::RECONCILE_HOUR);
$day = HCI_UI::weekday_plural(HCI_Sync::RECONCILE_WEEKDAY);
test_assert(strpos($text, 'هر روز صبح ساعت ' . $daily . ' (به وقت تهران)') !== false, 'ساعت بروزرسانی روزانه در آموزش از HCI_Sync::DAILY_HOUR (' . $daily . ')');
test_assert(strpos($text, 'هر هفته ' . $day . ' ساعت ' . $rec . ' انجام می‌شود') !== false, 'روز و ساعت بررسی کامل از HCI_Sync::RECONCILE_* (' . $day . '، ' . $rec . ')');
$guideSrc = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-guide.php');
test_assert(strpos($guideSrc, 'ساعت ۶') === false && strpos($guideSrc, 'ساعت ۷') === false && strpos($guideSrc, 'جمعه') === false, 'در کد آموزش «ساعت ۶»، «ساعت ۷» یا «جمعه» به‌صورت ثابت نوشته نشده (همه از ثابت‌ها می‌آید)');
$syncSrc = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-sync.php');
test_assert(strpos($syncSrc, 'setTime(self::DAILY_HOUR, 0, 0)') !== false && strpos($syncSrc, 'setTime(self::RECONCILE_HOUR, 0, 0)') !== false && strpos($syncSrc, 'self::RECONCILE_WEEKDAY') !== false, 'زمان‌بندی واقعی هم از همان ثابت‌ها می‌خواند (نه عدد جدا)');
$tehran = new DateTimeZone('Asia/Tehran');
$slot = (new DateTimeImmutable('@' . HCI_Sync::next_slot_timestamp(strtotime('2026-10-18 12:00:00 UTC'))))->setTimezone($tehran);
test_assert((int) $slot->format('G') === HCI_Sync::DAILY_HOUR && $slot->format('i') === '00', 'نوبت بعدی واقعی ساعت ' . $slot->format('H:i') . ' تهران است = ثابت آموزش');
$week = (new DateTimeImmutable('@' . HCI_Sync::next_reconcile_timestamp(strtotime('2026-10-18 12:00:00 UTC'))))->setTimezone($tehran);
test_assert((int) $week->format('N') === HCI_Sync::RECONCILE_WEEKDAY && (int) $week->format('G') === HCI_Sync::RECONCILE_HOUR && $week->format('D') === 'Fri', 'بررسی کامل بعدی واقعی: ' . $week->format('D H:i') . ' تهران (جمعه) = ثابت‌های آموزش');
// مثال قیمت
HCI_Pricing::save(10000.0, 20.0, 'draft');
$real = HCI_Pricing::round_display(HCI_Pricing::resolve_price(100000.0));
test_assert($real === 132000 && strpos($text, '۱۳۲٬۰۰۰ تومان') !== false && strpos($text, '۱۱۰٬۰۰۰ تومان') !== false && strpos($text, '(+ ۲۲٬۰۰۰)') !== false, 'مثال قیمت: ۱۰۰٬۰۰۰ + ۱۰٬۰۰۰ و ۲۰٪ ⇒ ۱۳۲٬۰۰۰؛ تابع واقعی resolve_price هم ' . HCI_UI::number($real) . ' می‌دهد');
$ex = HCI_Pricing::explain(100000.0, 10000.0, 20.0);
test_assert($ex['final'] === $real, 'explain() (مثال آموزش) با resolve_price (قیمتِ واقعی ذخیره‌شده) برابر است');
HCI_Pricing::save(0.0, 0.0, 'draft');
// اتصال
foreach (array(HCI_Connection::STATUS_CONNECTED, HCI_Connection::STATUS_NOT_ACTIVATED, HCI_Connection::STATUS_UNREACHABLE, HCI_Connection::STATUS_DISABLED) as $st) {
    $d = HCI_Connection::describe_status($st);
    [$chip] = HCI_UI::chip_for($st);
    test_assert(strpos($text, $d['headline']) !== false && ($d['reason'] === '' || strpos($text, $d['reason']) !== false) && strpos($text, $chip) !== false, "حالت اتصال «{$st}»: همان متن describe و چیپ هدر در آموزش");
    update_option('hci_conn_state', array('status' => $st, 'checked_at' => time()), false);
    $cp = gd_text(gd_render(array('page' => 'heymode-client-importer', 'tab' => 'connection')));
    test_assert(strpos($cp, $d['headline']) !== false && ($d['reason'] === '' || strpos($cp, $d['reason']) !== false), "صفحه‌ی اتصال در حالت «{$st}» همان متن را دارد (یک منبع)");
}
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
test_assert(count(array_filter(array(HCI_Connection::STATUS_CONNECTED, HCI_Connection::STATUS_NOT_ACTIVATED, HCI_Connection::STATUS_UNREACHABLE, HCI_Connection::STATUS_DISABLED))) === 4, 'اتصال: چهار حالت واقعی افزونه (متصل، هنوز فعال نشده، ارتباط ممکن نشد، قطع شده توسط هی‌مد)');
// متن‌های مشترک
$pricingText = gd_text(gd_render(array('page' => 'heymode-client-importer', 'tab' => 'pricing')));
test_assert(strpos($pricingText, HCI_Manual::LABEL_OVERWRITE) !== false && strpos($pricingText, HCI_Manual::LABEL_KEEP) !== false && strpos($pricingText, HCI_Manual::WARN_KEEP) !== false && strpos($text, HCI_Manual::LABEL_OVERWRITE) !== false && strpos($text, HCI_Manual::LABEL_KEEP) !== false && strpos($text, HCI_Manual::WARN_KEEP) !== false, 'دو انتخاب تغییر دستی و هشدارش در صفحه‌ی قیمت‌گذاری و آموزش یک متن‌اند');
$resetText = gd_text(gd_render(array('page' => 'heymode-client-importer', 'tab' => 'reset')));
$rt = HCI_Admin::reset_texts();
$allOk = true;
foreach (array_merge($rt['clears'], $rt['stays'], array($rt['result'], $rt['delete'])) as $sentence) { $allOk = $allOk && strpos($resetText, $sentence) !== false && strpos($text, $sentence) !== false; }
test_assert($allOk, 'متن‌های «شروع دوباره» و «حذف» در صفحه‌ی پاک‌سازی و آموزش یک متن‌اند');
test_assert(strpos($text, 'کلمه‌ی «' . HCI_Admin::DELETE_CONFIRM_WORD . '» را ننویسید غیرفعال است') !== false, 'کلمه‌ی تأیید حذف از همان ثابت');
test_assert(strpos($text, 'تا ' . HCI_UI::digits((string) (int) (HCI_Source_Client::PRODUCTS_CACHE_TTL / 60)) . ' دقیقه') !== false && strpos($text, 'در هر صفحه ' . HCI_UI::digits((string) HCI_Products::PER_PAGE) . ' کارت') !== false && strpos($text, HCI_UI::digits((string) (int) (HCI_Products::SELECTION_TTL / 60)) . ' دقیقه نگه داشته می‌شود') !== false, 'ده دقیقه‌ی نگه‌داشتن فهرست، ۴۸ کارت در صفحه و نیم ساعت بازبینی از ثابت‌های کد');
// وضعیت‌ها و برچسب‌ها (واقعاً در کد هستند)
$prod = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-products.php');
foreach (array('وارد شد ✓', 'تکراری ✕', 'خطا ✕', 'ناقص ⚠', 'در حال وارد شدن…', 'در صف…', 'آماده', 'قابل وارد کردن نیست', 'ترمیم تنوع‌ها', 'بفروشش', 'اضافه', 'بستن', 'دریافت دوباره از هی‌مد', 'مرحله بعد', 'وارد کردن همه', 'حذف از این لیست', 'پاک کردن انتخاب‌ها', 'انتخاب همه در این صفحه', 'فقط واردنشده‌ها') as $label) {
    test_assert(strpos($prod, $label) !== false, "برچسبی که آموزش می‌گوید واقعاً در افزونه هست: «{$label}»");
}
update_option('hci_last_sync_summary', array('success' => true, 'checked' => 4, 'price_updated' => 1, 'stock_updated' => 1, 'deactivated' => 0, 'errors' => 0), false);
$syncp = gd_text(gd_render(array('page' => 'heymode-client-importer-sync')));
foreach (array('بروزرسانی همین الان', 'بررسی کامل همه محصولات', 'در آخرین بروزرسانی چه شد؟', 'مورد بررسی شد', 'قیمت تغییر کرد', 'موجودی تغییر کرد', 'ناموجود شد', 'مشکل داشت', 'محصول از هی‌مد در فروشگاه شما') as $label) {
    test_assert(strpos($syncp, $label) !== false, "برچسب صفحه‌ی بروزرسانی که آموزش می‌گوید: «{$label}»");
}

// ============================================================================
test_section('لینک بالای هر صفحه به درس همان صفحه + لنگر واقعی');
$cases = array(
    'اتصال' => array(array('page' => 'heymode-client-importer', 'tab' => 'connection'), 'lesson-connection'),
    'قیمت‌گذاری' => array(array('page' => 'heymode-client-importer', 'tab' => 'pricing'), 'lesson-pricing'),
    'بروزرسانی' => array(array('page' => 'heymode-client-importer-sync'), 'lesson-update'),
    'پاک‌سازی' => array(array('page' => 'heymode-client-importer', 'tab' => 'reset'), 'lesson-cleanup'),
    'محصولات' => array(array('page' => 'heymode-client-importer-products'), 'lesson-find'),
    'بازبینی' => array(array('page' => 'heymode-client-importer-review'), 'lesson-review'),
);
set_transient('hci_products_cache', array(array('source_product_id' => 1, 'name' => 'x', 'sku' => 'hmp-1', 'price' => '1', 'stock_status' => 'instock', 'product_type' => 'simple', 'image_url' => null, 'category_path' => array(), 'variations' => array())), 600);
set_transient('hci_selection_21', array('1' => array('source_product_id' => 1, 'name' => 'x', 'sku' => 'hmp-1', 'price' => '1', 'product_type' => 'simple', 'variations' => array(), 'category_names' => array(), 'images' => array(), 'featured_image' => null, 'stock_status' => 'instock', 'short_description' => '')), 600);
foreach ($cases as $label => [$get, $anchor]) {
    $h = gd_render($get);
    $expected = 'href="' . HCI_UI::tab_url('guide') . '#' . $anchor . '"';
    test_assert(strpos($h, '<p class="hci-guide-link"><a ' . $expected . '>') !== false && strpos($h, 'این صفحه را نمی‌فهمید؟ آموزشش را ببینید') !== false && in_array($anchor, $ids, true) && strpos($html, 'id="' . $anchor . '"') !== false, "[{$label}] لینک «این صفحه را نمی‌فهمید؟…» به #{$anchor} (لنگری که در آموزش هست)");
    test_assert(substr_count($h, 'hci-guide-link') === 1, "[{$label}] لینک فقط یک بار و کوچک (کلاس hci-guide-link)");
}
test_assert(strpos($html, 'hci-guide-link') === false, 'در خودِ صفحه‌ی آموزش این لینک نیست');
test_assert(preg_match('/\.hci-guide-link \{ margin: 4px 0 0; font-size: 13px;/', $css) === 1, 'لینک بی‌سروصدا است (۱۳ پیکسل، بدون جعبه)');

// ============================================================================
test_section('نوار «برای شروع، آموزش چهارقدمی را ببینید»');
gd_reset();
$p = gd_render(array('page' => 'heymode-client-importer', 'tab' => 'pricing'));
test_assert(strpos($p, 'برای شروع، آموزش چهارقدمی را ببینید.') !== false && strpos($p, 'name="action" value="hci_dismiss_tour"') !== false && strpos($p, 'role="region" aria-label="آموزش"') !== false, 'بعد از اتصال موفق، نوار با دکمه‌ی «دیدن آموزش» و «بستن» می‌آید');
test_assert(strpos(gd_render(array('page' => 'heymode-client-importer', 'tab' => 'guide')), 'hci-tour') === false, 'در خودِ آموزش نمی‌آید');
HCI_Guide::dismiss_tour(21);
test_assert(strpos(gd_render(array('page' => 'heymode-client-importer', 'tab' => 'pricing')), 'hci-tour') === false && get_user_meta(21, 'hci_tour_dismissed', true) === '1', 'با «بستن» برای همان کاربر ذخیره می‌شود و دیگر نمی‌آید');
$GLOBALS['__test_current_user_id'] = 22;
test_assert(strpos(gd_render(array('page' => 'heymode-client-importer', 'tab' => 'pricing')), 'hci-tour') !== false, 'برای کاربر دیگر هنوز می‌آید (تنظیم هر کاربر جداست)');
gd_reset('not_activated');
test_assert(strpos(gd_render(array('page' => 'heymode-client-importer', 'tab' => 'pricing')), 'hci-tour') === false, 'تا وقتی اتصال برقرار نشده نوار نمی‌آید');
$src = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-guide.php');
test_assert(strpos($src, "check_admin_referer('hci_dismiss_tour')") !== false && strpos($src, "current_user_can('manage_woocommerce')") !== false, 'بستن نوار nonce و دسترسی مدیر دارد');

// ============================================================================
test_section('بدون منبع خارجی در آموزش (HTML، CSS، JS، PHP تازه)');
preg_match_all('#\b(?:src|href|action)="(https?://[^"/]+)#i', $html, $hosts);
$external = array_values(array_filter($hosts[1], static fn (string $u): bool => strpos($u, 'client-test-site.invalid') === false));
test_assert($external === array() && !preg_match('#<link\b|<script\b[^>]*\bsrc=|@import|tailwind|googleapis|gstatic|cdn\.#i', $html), 'HTML آموزش: هیچ منبع خارجی، لینک stylesheet یا اسکریپت خارجی نیست' . ($external ? ': ' . implode(',', $external) : ''));
test_assert(!preg_match('#https?://#', $guideSrc . $ill), 'در PHP تازه (آموزش و تصویرها) هیچ آدرس اینترنتی نیست');
test_assert(!preg_match('#tailwind|googleapis|gstatic|cdn\.|https?://|@import#i', $css . (string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js')), 'CSS و JS هیچ آدرس خارجی ندارند');
test_assert(preg_match('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', preg_replace('/[✓✕⚠]/u', '', $html)) === 0, 'ایموجی استفاده نشده (فقط نشانه‌های ✓ ✕ ⚠ که خودِ وضعیت‌های افزونه دارند)');

// ============================================================================
test_section('جاوااسکریپت و چاپ');
$js = (string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js');
test_assert(strpos($js, "details.hci-lesson") !== false && strpos($js, 'hashchange') !== false && strpos($js, 'beforeprint') !== false, 'JS: باز شدن درس لنگر‌شده و همه‌ی درس‌ها هنگام چاپ');
test_assert(strpos($css, '@media print') !== false && strpos($css, '.hci-lesson__go') !== false && preg_match('/@media print \{[^@]*\.hci-appbar[^@]*\.hci-lesson__go/s', $css) === 1, 'چاپ: بدون هدر و دکمه‌ها، درس‌ها با قاب ساده');
$node = trim((string) shell_exec('command -v node'));
if ($node !== '') {
    $out = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/run-guide-tests.js') . ' 2>&1');
    preg_match('/PASS: (\d+)\s+FAIL: (\d+)/', $out, $mm);
    test_assert(isset($mm[2]) && (int) $mm[2] === 0 && (int) $mm[1] >= 5, 'tests/js/run-guide-tests.js: ' . ($mm[1] ?? '?') . ' موفق، ' . ($mm[2] ?? '?') . ' ناموفق');
}

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
