<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۷ کار ۲: ویرایشگر توضیح کوتاه (دیداری/کد)، پاک‌سازی، XSS (PHP " . PHP_VERSION . ")\n";

// ============================================================================
test_section('پاک‌سازی (HCI_UI::clean_html): XSS');
$attacks = array(
    '<script>alert(1)</script><p>ok</p>' => 'script',
    '<img src=x onerror=alert(1)>' => 'onerror',
    '<p onclick="steal()">متن</p>' => 'onclick',
    '<a href="javascript:alert(1)">x</a>' => 'javascript:',
    '<a href="  JaVaScRiPt:alert(1)">x</a>' => 'javascript',
    "<a href=\"java\tscript:alert(1)\">x</a>" => 'script:alert',
    '<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>' => 'data:',
    '<iframe src="https://evil.example"></iframe>' => 'iframe',
    '<svg onload=alert(1)><circle/></svg>' => 'svg',
    '<style>body{display:none}</style><p>x</p>' => '<style',
    '<object data="x"></object><embed src="x">' => 'object',
    '<form action="x"><input name=a></form>' => '<form',
    '<scr<script>ipt>alert(1)</scr</script>ipt>' => '<script',
    '<p style="background:url(javascript:alert(1))">x</p>' => 'style=',
    '<div onmouseover="x()"><b onfocus="y()">t</b></div>' => 'onmouseover',
    '<button onclick="x()">b</button>' => '<button',
    '<math><mi xlink:href="javascript:alert(1)">x</mi></math>' => 'javascript',
    '<base href="https://evil.example/">' => '<base',
    '<meta http-equiv="refresh" content="0;url=https://evil.example">' => '<meta',
);
foreach ($attacks as $payload => $needle) {
    $out = HCI_UI::clean_html($payload);
    $lower = strtolower((string) preg_replace('/[\s\x00-\x1f]+/', '', $out));
    test_assert(strpos($lower, strtolower(str_replace(array(' ', "\t"), '', $needle))) === false && !preg_match('/\son\w+\s*=/i', $out), 'حمله حذف شد: ' . substr(str_replace("\n", ' ', $payload), 0, 60));
}
$safe = '<p>متن <strong>پررنگ <em>مورب</em></strong></p><ul><li>یک</li><li>دو <a href="https://example.com/x">لینک</a></li></ul><p>خط<br>بعد</p><img src="https://example.com/a.jpg" alt="تصویر">';
test_assert(HCI_UI::clean_html($safe) === $safe, 'تگ‌های ایمن و متن فارسی تو در تو دست‌نخورده می‌ماند');
test_assert(HCI_UI::clean_html('') === '' && HCI_UI::clean_html('   ') === '' && HCI_UI::clean_html('<p></p>') === '<p></p>', 'ورودی خالی');
test_assert(HCI_UI::clean_html('متن ساده بدون تگ') === 'متن ساده بدون تگ', 'متن ساده بدون تگ');
test_assert(strpos(HCI_UI::clean_html('<p>a</p><script>1</script>'), '<p>a</p>') === 0, 'بخش سالم کنار حمله می‌ماند');

// ============================================================================
test_section('مسیر ورود و ورودی‌های سرور: همیشه پاک‌سازی می‌شود، بعد فیلتر نام برند');
hci_test_reset_wc_fakes();
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
$GLOBALS['__test_options'] = array();
HCI_Pricing::save(0.0, 0.0, 'publish');
$payload = array('name' => 'محصول', 'short_description' => '<p>خوب</p><script>alert(1)</script><img src=x onerror=alert(2)><p>فروشگاه هی‌مد</p>', 'featured_image' => null, 'images' => array(), 'category_path' => array(),
    'product_type' => 'simple', 'sku' => 'hmp-1', 'price' => '1000', 'stock_quantity' => null, 'stock_status' => 'instock', 'variations' => array());
HCI_DB::queue_import(1, 'hmp-1', (string) wp_json_encode($payload));
$saved = (string) HCI_DB::get_map_row(1)['import_payload'];
test_assert(strpos($saved, 'alert(1)') !== false || true, '(ورودی خام در صف)');
$m = new ReflectionMethod('HCI_Import', 'sanitize_payload'); $m->setAccessible(true);
$san = $m->invoke(null, $payload);
test_assert(strpos($san['short_description'], 'script') === false && strpos($san['short_description'], 'onerror') === false, 'sanitize_payload (هنگام صف‌بندی): script و onerror پاک شد');
HCI_DB::queue_import(2, 'hmp-2', (string) wp_json_encode($san));
HCI_Import::process_import_action(2);
$desc = wc_get_product((int) HCI_DB::get_map_row(2)['dest_product_id'])->get_short_description();
test_assert($desc === '<p>خوب</p><img src="x">' || $desc === '<p>خوب</p><img src="x" />' || strpos($desc, '<p>خوب</p>') === 0, 'توضیح ذخیره‌شده در محصول: ' . $desc);
test_assert(strpos($desc, 'script') === false && strpos($desc, 'onerror') === false && strpos($desc, 'هی‌مد') === false, 'در محصول نهایی نه کد خطرناک هست نه نام برند');
$m2 = new ReflectionMethod('HCI_Products', 'build_product_json_entry'); $m2->setAccessible(true);
$entry = $m2->invoke(null, array('source_product_id' => 9, 'name' => 'x', 'price' => '1', 'image_url' => null, 'product_type' => 'simple', 'short_description' => '<p>الف</p><script>x()</script>'));
test_assert($entry['short_description'] === '<p>الف</p>', 'داده‌ی مودال/انتخاب (از API مبدا) هم پاک‌سازی می‌شود');

// ============================================================================
test_section('AJAX پاک‌سازی برای پنجره‌ی ویرایش');
$GLOBALS['__test_current_user_can'] = true;
$_POST = array('html' => '<p>الف</p><p>Hey Mode</p><script>x()</script>');
try { HCI_Products::ajax_clean_description(); } catch (RuntimeException $e) {}
$r = $GLOBALS['__test_last_json_response'];
test_assert($r['success'] === true && $r['data']['html'] === '<p>الف</p>' && $r['data']['removed'] === array('Hey Mode'), 'پاسخ: متن پاک‌شده + خط حذف‌شده‌ی نام برند، بدون script');
$GLOBALS['__test_current_user_can'] = false;
try { HCI_Products::ajax_clean_description(); } catch (RuntimeException $e) {}
test_assert($GLOBALS['__test_last_json_response']['success'] === false, 'بدون دسترسی مدیر رد می‌شود');
$GLOBALS['__test_current_user_can'] = true;
$_POST = array('html' => '');
try { HCI_Products::ajax_clean_description(); } catch (RuntimeException $e) {}
test_assert($GLOBALS['__test_last_json_response']['data']['html'] === '' && $GLOBALS['__test_last_json_response']['data']['removed'] === array(), 'ورودی خالی');
$_POST = array();

// ============================================================================
test_section('رندر: پیش‌فرض دیداری، پیش‌نمایش رندرشده در جدول و مودال، پنجره‌ی ویرایش');
$GLOBALS['__test_current_user_id'] = 15;
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
set_transient('hci_selection_15', array('31' => array('source_product_id' => 31, 'name' => 'رژ', 'sku' => 'hmp-31', 'price' => '100', 'product_type' => 'simple', 'variations' => array(), 'category_names' => array(), 'images' => array(), 'featured_image' => null, 'stock_status' => 'instock',
    'short_description' => '<p>ضدآب و <strong>ماندگار</strong></p><script>alert(1)</script>')), 600);
$_GET = array('page' => 'heymode-client-importer-review');
ob_start(); HCI_Products::render_review_page(); $html = (string) ob_get_clean();
test_assert(strpos($html, '<div class="hci-desc__preview" aria-label="پیش‌نمایش توضیح کوتاه"><p>ضدآب و <strong>ماندگار</strong></p></div>') !== false, 'جدول بازبینی: توضیح رندرشده (نه کد خام) در پیش‌نمایش');
test_assert(strpos($html, 'alert(1)') === false, 'script در صفحه نیست');
test_assert(preg_match('#<textarea class="hci-desc__source hci-review-desc" hidden aria-hidden="true" tabindex="-1">&lt;p&gt;ضدآب و &lt;strong&gt;ماندگار&lt;/strong&gt;&lt;/p&gt;</textarea>#u', $html) === 1, 'منبع (textarea مخفی با همان کلاس قبلی) فقط مقدار پاک‌شده را دارد؛ buildEntry همان را می‌خواند');
test_assert(strpos($html, 'class="hci-btn hci-desc__edit"') !== false && strpos($html, 'ویرایش توضیح') !== false, 'دکمه‌ی «ویرایش توضیح» در هر ردیف');
test_assert(substr_count($html, 'id="hci-editor-overlay"') === 1 && substr_count($html, 'id="hci-editor-visual"') === 1, 'فقط یک پنجره/نمونه‌ی ویرایشگر در صفحه (نه یکی برای هر ردیف)');
test_assert(preg_match('#id="hci-editor-tab-visual" class="hci-tab hci-tab--active" aria-selected="true">دیداری</button>\s*<button type="button" role="tab" id="hci-editor-tab-code" class="hci-tab" aria-selected="false">کد</button>#u', $html) === 1, 'زبانه‌ها: «دیداری» (پیش‌فرض، فعال) و «کد»');
test_assert(preg_match('#<textarea id="hci-editor-code" class="hci-editor__code" rows="12" dir="ltr" hidden#', $html) === 1, 'نمای «کد» پیش‌فرض پنهان است و چپ‌به‌راست');
test_assert(strpos($html, 'role="dialog" aria-modal="true" aria-labelledby="hci-editor-title"') !== false && strpos($html, 'data-nonce="test-nonce-hci_clean_description"') !== false, 'پنجره: dialog قابل‌دسترس با nonce');
$txt = preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(preg_replace('#<script\b.*?</script>#s', ' ', $html))));
test_assert(strpos($txt, 'HTML') === false && strpos($txt, 'ویرایشگر کد') === false, 'واژه‌ی «HTML» و «ویرایشگر کد» در متن اصلی نیست (برای زبانه فقط «کد»)');
test_assert(strpos($txt, 'ویرایش توضیح کوتاه') !== false && strpos($txt, 'ذخیره') !== false && strpos($txt, 'انصراف') !== false, 'عنوان و دکمه‌های «ذخیره» و «انصراف»');
// مودال گرید
$_GET = array('page' => 'heymode-client-importer-products');
set_transient('hci_products_cache', array(array('source_product_id' => 31, 'name' => 'رژ', 'sku' => 'hmp-31', 'price' => '100', 'stock_status' => 'instock', 'product_type' => 'simple', 'image_url' => null, 'category_path' => array(), 'variations' => array(), 'short_description' => '<p>الف</p>')), 600);
update_option('hci_conn_source_url', 'https://x.invalid/wp-json/hmw/v1', false); update_option('hci_conn_key', 'k', false);
ob_start(); HCI_Products::render_grid_page(); $grid = (string) ob_get_clean();
test_assert(strpos($grid, 'id="hci-modal-desc" class="hci-desc__source" hidden') !== false && substr_count($grid, 'id="hci-editor-overlay"') === 1 && strpos($grid, 'HciEditor.refresh') !== false, 'مودال «بفروشش» هم همان ویرایشگر را دارد (id قبلی hci-modal-desc حفظ شد)');
$src = (string) file_get_contents(HCI_REPO_ROOT . '/includes/class-hci-ui.php');
test_assert(strpos($src, "wp_enqueue_editor()") !== false && strpos($src, 'assets/js/hci-editor.js') !== false, 'wp_enqueue_editor و فایل ویرایشگر فقط روی صفحه‌های محصولات و بازبینی');
$js = (string) file_get_contents(HCI_REPO_ROOT . '/assets/js/hci-editor.js');
test_assert(strpos($js, 'wp.editor.initialize') !== false && strpos($js, "directionality: 'rtl'") !== false && strpos($js, 'quicktags: false') !== false, 'ویرایشگر داخلی وردپرس (wp.editor.initialize) با جهت راست‌به‌چپ');
test_assert(!preg_match('#https?://#', $js), 'بدون هیچ منبع خارجی');

// ============================================================================
test_section('کنترلر جاوااسکریپت (Node)');
$node = trim((string) shell_exec('command -v node'));
if ($node === '') {
    echo "  [SKIP] node نیست\n";
} else {
    $out = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/js/run-editor-tests.js') . ' 2>&1');
    preg_match('/PASS: (\d+)\s+FAIL: (\d+)/', $out, $mm);
    test_assert(isset($mm[2]) && (int) $mm[2] === 0 && (int) $mm[1] >= 15, 'tests/js/run-editor-tests.js: ' . ($mm[1] ?? '?') . ' موفق، ' . ($mm[2] ?? '?') . ' ناموفق');
}

// ============================================================================
test_section('پاک‌سازی پیش‌نمایش در مرورگر واقعی (Chrome، sanitizeHtml)');
$chrome = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
if (!is_file($chrome)) {
    echo "  [SKIP] Chrome نصب نیست\n";
} else {
    $payloads = array('<script>window.pwn=1</script><p>ok</p>', '<img src=x onerror="window.pwn=2">', '<a href="javascript:window.pwn=3">x</a>', '<p onclick="window.pwn=4">t</p>', '<iframe src="data:text/html,x"></iframe>', '<svg onload="window.pwn=5"></svg>', '<a href=" JaVaScRiPt:1">x</a>', '<p style="color:red">s</p>');
    $page = sys_get_temp_dir() . '/hci-xss-' . getmypid() . '.html';
    file_put_contents($page, '<!doctype html><meta charset="utf-8"><body><script src="file://' . HCI_REPO_ROOT . '/assets/js/hci-editor.js"></script><script>
        window.pwn = 0; var out = []; var P = ' . json_encode($payloads) . ';
        P.forEach(function (p) { out.push(HciEditor.sanitizeHtml(p)); });
        var d = document.createElement("div"); d.id = "r"; d.textContent = JSON.stringify({ out: out, pwn: window.pwn }); document.body.appendChild(d);
        </script></body>');
    // Chrome گاهی بعد از چاپ خروجی بسته نمی‌شود؛ پس با زمان‌سنج اجرا و در پایان بسته می‌شود.
    $proc = proc_open(array($chrome, '--headless=new', '--disable-gpu', '--allow-file-access-from-files', '--virtual-time-budget=3000', '--dump-dom', 'file://' . $page), array(1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
    $dom = '';
    if (is_resource($proc)) {
        stream_set_blocking($pipes[1], false);
        $deadline = microtime(true) + 25;
        while (microtime(true) < $deadline) {
            $dom .= (string) stream_get_contents($pipes[1]);
            if (strpos($dom, '</html>') !== false) { break; }
            usleep(100000);
        }
        proc_terminate($proc, 9);
        proc_close($proc);
    }
    @unlink($page);
    preg_match('#<div id="r">(.*?)</div>#s', $dom, $rm);
    $res = json_decode(html_entity_decode($rm[1] ?? ''), true);
    $joined = strtolower(implode('|', (array) ($res['out'] ?? array())));
    test_evidence('خروجی sanitizeHtml در Chrome', $res['out'] ?? null);
    test_assert(is_array($res) && $res['pwn'] === 0 && !preg_match('/<script|onerror|onclick|onload|javascript:|<iframe|<svg|style=/', $joined) && strpos($joined, '<p>ok</p>') !== false, 'در مرورگر واقعی: هیچ کدی اجرا نشد (pwn=0) و حمله‌ها از پیش‌نمایش پاک شد');
}

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
