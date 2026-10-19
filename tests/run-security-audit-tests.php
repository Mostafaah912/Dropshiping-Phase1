<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

echo "HeyMode — مرحله ۹: بازبینی امنیتی ایستا (nonce، دسترسی، REST، SQL، خروجی اشکال‌زدایی) (PHP " . PHP_VERSION . ")\n";

$root = dirname(__DIR__);
$files = array();
foreach (array('heymode-client-importer/includes', 'includes') as $dir) {
    foreach (glob("$root/$dir/*.php") ?: array() as $f) { $files[] = $f; }
}
$files[] = "$root/heymode-client-importer/heymode-client-importer.php";
$files[] = "$root/heymode-wholesale.php";
$files[] = "$root/heymode-client-importer/uninstall.php";
$files[] = "$root/uninstall.php";

/** بدنه‌ی تابع‌ها را برمی‌گرداند: [نام ⇒ کد]. */
function sa_methods(string $code): array {
    $out = array();
    if (preg_match_all('/function\s+(\w+)\s*\([^)]*\)[^{;]*\{/', $code, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $i => $hit) {
            $start = $hit[1] + strlen($hit[0]);
            $depth = 1; $len = strlen($code);
            for ($p = $start; $p < $len && $depth > 0; $p++) {
                if ($code[$p] === '{') { $depth++; } elseif ($code[$p] === '}') { $depth--; }
            }
            $out[$m[1][$i][0]] = substr($code, $start, $p - $start);
        }
    }
    return $out;
}

// ----------------------------------------------------------------------------
test_section('هر کنترل‌کننده‌ی فرم/آژاکس، دسترسی و nonce را اول کار بررسی می‌کند');
$checked = 0;
foreach ($files as $f) {
    $code = (string) file_get_contents($f);
    // فقط تابع‌هایی که واقعاً به admin_post_* یا wp_ajax_* وصل شده‌اند.
    preg_match_all("/add_action\('(?:admin_post_|wp_ajax_)[a-z_]+',\s*array\([^,]+,\s*'(\w+)'\)/", $code, $reg);
    $registered = array_unique($reg[1]);
    $methods = sa_methods($code);
    $guard_body = $methods['guard'] ?? '';
    foreach ($registered as $name) {
        $body = $methods[$name] ?? null;
        test_assert($body !== null, basename($f) . "::{$name} پیدا شد");
        if ($body === null) { continue; }
        $head = implode("\n", array_slice(explode("\n", $body), 0, 12));
        $calls_guard = (bool) preg_match('/self::guard\(/', $head);
        $nonce = (bool) preg_match('/check_admin_referer|check_ajax_referer|wp_verify_nonce/', $head) || ($calls_guard && strpos($guard_body, 'check_admin_referer') !== false);
        $cap = (bool) preg_match('/current_user_can/', $head) || ($calls_guard && strpos($guard_body, 'current_user_can') !== false);
        test_assert($nonce && $cap, basename($f) . '::' . $name . ' — دسترسی و nonce در همان ابتدای تابع');
        $checked++;
    }
}
test_assert($checked >= 15, "حداقل ۱۵ کنترل‌کننده بررسی شد ({$checked})");

// ----------------------------------------------------------------------------
test_section('مسیرهای REST: همه permission_callback واقعی دارند');
$rest = (string) file_get_contents("$root/includes/class-hmw-rest-api.php");
preg_match_all("/register_rest_route\(.*?'permission_callback' => ([^,\n]+)/s", $rest, $pm);
$perms = array_map('trim', $pm[1]);
test_assert(count($perms) >= 6, 'مسیرهای مبدا: ' . count($perms));
$open = array_filter($perms, static fn (string $p): bool => $p === "'__return_true'");
test_assert(count($open) === 1, 'فقط یک مسیر بدون کلید دارد (/activate که خودش اثبات مالکیت دامنه می‌خواهد): ' . count($open));
test_assert(substr_count($rest, "'permission_callback' => array(__CLASS__, 'authorize')") === count($perms) - 1, 'بقیه (محصولات، دلتا، دسته‌ای، سلامت و /report) همه با authorize (کلید اختصاصی) محافظت می‌شوند');
$report_route = substr($rest, (int) strpos($rest, "'/report'"), 400);
test_assert(strpos($rest, "'/report'") !== false && strpos($report_route, "'permission_callback' => array(__CLASS__, 'authorize')") !== false && strpos($report_route, '__return_true') === false, 'مسیر گزارش مشتری بدون احراز نیست');
$cl = (string) file_get_contents("$root/heymode-client-importer/includes/class-hci-connection.php");
test_assert(preg_match("/register_rest_route\([^;]*'permission_callback' => '__return_true'/s", $cl) === 1 && strpos($cl, 'hmac') !== false || strpos($cl, 'hash_hmac') !== false, 'مسیر اثبات مالکیت دامنه‌ی مشتری فقط HMAC برمی‌گرداند (بدون اطلاعات حساس)');

// ----------------------------------------------------------------------------
test_section('SQL: هیچ مقدار ورودی کاربر مستقیم داخل پرسش نیست');
$bad = array();
foreach ($files as $f) {
    $code = (string) file_get_contents($f);
    if (preg_match_all('/\$wpdb->(query|get_results|get_row|get_var|get_col)\(\s*(?!\$wpdb->prepare)[^;]*\$_(GET|POST|REQUEST|COOKIE)\b/s', $code, $m)) {
        $bad[] = basename($f);
    }
}
test_assert($bad === array(), 'هیچ پرسشی \$_GET/\$_POST خام ندارد' . ($bad ? ': ' . implode(',', $bad) : ''));
$reports = (string) file_get_contents("$root/includes/class-hmw-reports.php");
test_assert(substr_count($reports, '$wpdb->prepare(') >= 8 && strpos($reports, 'self::SORTS[$orderby]') !== false, 'گزارش‌ها: پرسش‌ها prepare شده‌اند و ستون مرتب‌سازی فقط از فهرست مجاز است');

// ----------------------------------------------------------------------------
test_section('بدون خروجی اشکال‌زدایی و بدون اطلاعات حساس');
$leaks = array();
foreach ($files as $f) {
    $code = (string) file_get_contents($f);
    $code_wo_comments = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $code) ?? $code;
    foreach (array('var_dump(', 'print_r(', 'var_export(', 'debug_print_backtrace(', 'phpinfo(', 'xdebug_') as $fn) {
        if (strpos($code_wo_comments, $fn) !== false && !($fn === 'print_r(' && strpos($code_wo_comments, 'print_r($') !== false && false)) { $leaks[] = basename($f) . ':' . $fn; }
    }
}
test_assert($leaks === array(), 'هیچ var_dump/print_r/phpinfo و مانند آن در کد بسته نیست' . ($leaks ? ': ' . implode(', ', $leaks) : ''));
$el = array();
foreach ($files as $f) {
    if (preg_match_all('/error_log\(/', (string) file_get_contents($f), $m)) { $el[basename($f)] = count($m[0]); }
}
test_assert($el === array('class-hci-db.php' => 1, 'class-hci-import.php' => 1, 'class-hci-log.php' => 1), 'error_log فقط در سه جای مشخص است: ' . json_encode($el));
$log = (string) file_get_contents("$root/heymode-client-importer/includes/class-hci-log.php");
test_assert(preg_match("/if \(defined\('WP_DEBUG'\) && WP_DEBUG\) \{\s*error_log/", $log) === 1, 'ثبت رویدادها در لاگ سرور فقط در حالت WP_DEBUG است');
$src_client = (string) file_get_contents("$root/heymode-client-importer/includes/class-hci-source-client.php");
test_assert(preg_match('/error_log|echo\s+[^;]*(HCI_Connection::key|api_key|Authorization)/', $src_client) === 0, 'کلید در خروجی/لاگ نوشته نمی‌شود');
$conn = (string) file_get_contents("$root/heymode-client-importer/includes/class-hci-connection.php");
test_assert(strpos($conn, 'function scrub') !== false && strpos($conn, '[آدرس]') !== false, 'آدرس‌ها از پیام‌های خطای نمایش‌داده‌شده پاک می‌شوند (scrub)');

// ----------------------------------------------------------------------------
test_section('فایل‌های آزمایشی و شخصی در بسته‌ی افزونه‌ها نیست');
$pkg = array();
foreach (array("$root/heymode-client-importer") as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) { $pkg[] = substr((string) $file, strlen($dir) + 1); }
}
$suspect = array_filter($pkg, static fn (string $p): bool => (bool) preg_match('#(^|/)(hm-test|test|tests|debug|phpunit|\.git|\.env|composer\.(json|lock)|package(-lock)?\.json|node_modules|\.DS_Store)#i', $p) || preg_match('/\.(log|bak|orig|swp|sql|zip)$/', $p));
test_assert($suspect === array(), 'پوشه‌ی افزونه‌ی مشتری فایل آزمایشی/پشتیبان/پیکربندی ندارد' . ($suspect ? ': ' . implode(', ', $suspect) : ''));
$secrets = array();
foreach ($pkg as $p) {
    $full = "$root/heymode-client-importer/$p";
    if (!preg_match('/\.(php|js|css|md|txt)$/', $p)) { continue; }
    $c = (string) file_get_contents($full);
    if (preg_match('/(AKIA[0-9A-Z]{16}|-----BEGIN [A-Z ]*PRIVATE KEY|sk_live_|hmw_[A-Za-z0-9_\-]{30,}|aG13X[A-Za-z0-9_\-]{30,}|Bearer [A-Za-z0-9_\-]{30,})/', $c)) { $secrets[] = $p; }
}
test_assert($secrets === array(), 'هیچ کلید یا رمزی داخل فایل‌های بسته نیست' . ($secrets ? ': ' . implode(', ', $secrets) : ''));
$urls = array();
foreach ($pkg as $p) {
    if (!preg_match('/\.(php|js|css)$/', $p)) { continue; }
    $c = (string) file_get_contents("$root/heymode-client-importer/$p");
    if (preg_match_all('#https?://[^\s\'")<>]+#', $c, $m)) {
        foreach ($m[0] as $u) {
            if (!preg_match('#^https?://(wholesale\.heymode\.ir|www\.w3\.org|www\.gnu\.org/licenses/gpl-2\.0\.html|host/|x\.invalid|example\.(com|test)|[a-z0-9.\-]*\.invalid)#', $u)) { $urls[] = $p . ' ← ' . $u; }
        }
    }
}
test_assert($urls === array(), 'آدرس بیرونی غیرمجاز در کد بسته نیست' . ($urls ? ': ' . implode(' | ', array_slice($urls, 0, 5)) : ''));
$private_hosts = array();
foreach ($pkg as $p) {
    if (preg_match('/\.(php|js|css|md)$/', $p) && preg_match('#(localhost:\d+|127\.0\.0\.1|192\.168\.|10\.\d+\.\d+\.\d+|/Users/|C:\\\\)#', (string) file_get_contents("$root/heymode-client-importer/$p"))) { $private_hosts[] = $p; }
}
test_assert($private_hosts === array(), 'آدرس شخصی/محلی (localhost، IP خصوصی، مسیر رایانه) در بسته نیست' . ($private_hosts ? ': ' . implode(', ', $private_hosts) : ''));

echo "\n=== جمع‌بندی ===\nPASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] > 0 ? 1 : 0);
