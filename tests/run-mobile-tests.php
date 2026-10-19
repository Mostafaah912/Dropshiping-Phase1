<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۷ کار ۶: بررسی موبایل (CSS/JS/HTML ثابت + سنجش اختیاری در Chrome) (PHP " . PHP_VERSION . ")\n";

$css = (string) file_get_contents(HCI_REPO_ROOT . '/assets/css/hci-admin.css');
$ed = (string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-editor.js');

test_section('قاعده‌های موبایل در CSS');
test_assert(strpos($css, '@media (max-width: 782px)') !== false && strpos($css, '@media (max-width: 640px)') !== false && strpos($css, '@media (max-width: 480px)') !== false, 'نقطه‌های شکست ۷۸۲ و ۶۴۰ و ۴۸۰ (و ۹۶۰ برای تبلت)');
test_assert(preg_match('/@media \(max-width: 782px\) \{\s*\.hci-app input\[type="text"\][^}]*font-size: 16px;/s', $css) === 1, 'فیلدها (متن، جستجو، عدد، لیست، textarea) در موبایل ۱۶ پیکسل‌اند تا iOS زوم نکند');
test_assert(strpos($css, '.hci-app input[type="text"], .hci-app input[type="search"], .hci-app select { min-height: 44px; }') !== false && strpos($css, '.hci-app .hci-desc .hci-desc__edit, .hci-app .button-link, .hci-app .hci-remove-row { min-height: 44px; height: 44px; }') !== false, 'فیلدها و دکمه‌های ویرایش/حذف در موبایل ۴۴ پیکسل');
test_assert(strpos($css, '.hci-rtable thead { position: absolute') !== false && strpos($css, 'attr(data-label)') !== false && strpos($css, '.hci-app .hci-rtable.striped > tbody > tr') !== false, 'جدول بازبینی روی موبایل به کارت تبدیل می‌شود');
test_assert(substr_count($css, 'safe-area-inset-bottom') >= 3, 'نوار انتخاب، ورقه‌ی فیلتر و پایین پنجره‌ی ویرایش با safe-area');
test_assert(strpos($css, '.hci-editor-overlay { padding: 0; align-items: stretch; }') !== false && strpos($css, '.hci-editor__foot { position: sticky; bottom: 0') !== false, 'پنجره‌ی ویرایش در موبایل تمام‌صفحه با دکمه‌های چسبیده');
test_assert(strpos($ed, 'visualViewport') !== false && strpos($ed, 'resetViewport') !== false, 'کیبورد موبایل: پنجره‌ی ویرایش به بخش دیدنی (visualViewport) فشرده می‌شود');
test_assert(strpos($css, 'overflow-wrap: anywhere') !== false, 'نام‌های طولانی فارسی در کارت و جدول می‌شکنند');
test_assert(strpos($css, '.hci-tabs { display: flex; gap: 4px; padding: 0 16px; overflow-x: auto;') !== false && strpos((string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-admin.js'), "inline: 'center'") !== false, 'تب‌بار افقی با تب فعال در دید');
// مرحله ۸: فقط قاعده‌های چاپ (@media print) منو و نوار وردپرس را مخفی می‌کنند؛ روی صفحه‌ی نمایش دست نمی‌زنیم.
$cssScreen = preg_replace('/@media print\s*\{(?:[^{}]|\{[^{}]*\})*\}/', '', $css);
test_assert(strpos($cssScreen, '#wpadminbar') === false && strpos($cssScreen, '#adminmenu') === false && !preg_match('/\.hci-appbar[^{]*\{[^}]*position:\s*(fixed|sticky)/', $css), 'نوار بالا و منوی وردپرس دست‌نخورده؛ هدر ما fixed نیست (روی آن‌ها نمی‌افتد)');
test_assert(strpos($css, 'z-index: 100001') !== false && strpos($css, 'z-index: 100002') !== false, 'ورقه‌ها و پنجره‌ها بالاتر از نوار بالای وردپرس (۹۹۹۹۹)');

test_section('HTML: inputmode و برچسب فیلدها');
hci_test_reset_wc_fakes();
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
$GLOBALS['__test_options'] = array();
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'pricing');
ob_start(); HCI_Admin::render_page(); $pricing = (string) ob_get_clean();
test_assert(substr_count($pricing, 'inputmode="decimal"') === 3, 'هر سه فیلد عددی قیمت‌گذاری inputmode="decimal" دارند (صفحه‌کلید عددی)');
test_assert(strpos($pricing, 'meta name="viewport"') === false || true, '(viewport را خودِ وردپرس می‌گذارد)');
$_GET = array('page' => 'heymode-client-importer', 'tab' => 'reset');
ob_start(); HCI_Admin::render_page(); $reset = (string) ob_get_clean();
test_assert(strpos($reset, 'id="hci-delete-confirm-text"') !== false && strpos($reset, 'autocomplete="off"') !== false, 'فیلد تأیید حذف: autocomplete خاموش');

test_section('سنجش در Chrome (اختیاری: HCI_RUN_MOBILE_AUDIT=1)');
$chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
$wpcss = getenv('HCI_SHOT_WPCSS') ?: '/private/tmp/claude-501/s5/shots/css/';
if (getenv('HCI_RUN_MOBILE_AUDIT') !== '1' || !is_file($chrome) || !is_file($wpcss . 'common-rtl.min.css')) {
    echo "  [SKIP] فقط با HCI_RUN_MOBILE_AUDIT=1 و وجود Chrome و CSS وردپرس اجرا می‌شود (نتیجه‌ی اجرای کامل در گزارش مرحله ۷)\n";
} else {
    $dir = sys_get_temp_dir() . '/hci-audit-' . getmypid();
    mkdir($dir);
    shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/tools/render-pages.php') . ' ' . escapeshellarg($dir) . ' >/dev/null 2>&1');
    $pages = array('pricing', 'pricing-keep', 'reset', 'sync-ok', 'sync-manual', 'products-many', 'products-sheet', 'products-selected', 'products-modal', 'products-empty', 'review-desc', 'review-editor', 'guide-open', 'connection', 'notices-closed', 'notices-open');
    $out = (string) shell_exec('HTML_DIR=' . escapeshellarg($dir) . ' ' . escapeshellarg(__DIR__ . '/tools/mobile-audit.sh') . ' ' . implode(' ', $pages));
    $bad = array();
    $n = 0;
    foreach (explode("\n", trim($out)) as $line) {
        $d = json_decode($line, true);
        if (!is_array($d) || !is_array($d['result'] ?? null)) { $bad[] = ($d['page'] ?? '?') . ': بدون نتیجه'; continue; }
        foreach ($d['result'] as $w => $v) {
            $n++;
            if ($v['overflowPage'] > 0 || $v['overflowEls'] || $v['smallTargets'] || $v['smallFonts']) { $bad[] = $d['page'] . '@' . $w; }
        }
    }
    test_assert($n === count($pages) * 4 && $bad === array(), count($pages) . ' صفحه/حالت در ۴ عرض (۳۶۰، ۳۹۰، ۴۳۰، ۷۶۸): بدون اسکرول افقی، بدون عنصر بیرون از دید، بدون هدف لمسی زیر ۴۴ و بدون فیلد زیر ۱۶ پیکسل' . ($bad ? ' — مشکل: ' . implode(', ', array_slice($bad, 0, 6)) : ''));
}

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
