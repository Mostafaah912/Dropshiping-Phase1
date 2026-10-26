<?php
/**
 * ابزار مشترک تست Full Sync مبدا: مبدا WooCommerce ساختگی (N محصول)، SQLite واقعی،
 * WP-Cron ساختگی و «شبکه»‌ی Loopback که درخواست‌ها را در صف نگه می‌دارد تا تست
 * تصمیم بگیرد کی تحویل شوند یا گم شوند. منطق production بازنویسی نمی‌شود.
 */

declare(strict_types=1);

if (!defined('HMW_SOURCE_URL')) define('HMW_SOURCE_URL', 'https://source.invalid');
if (!defined('HMW_WC_CONSUMER_KEY')) define('HMW_WC_CONSUMER_KEY', 'ck_test');
if (!defined('HMW_WC_CONSUMER_SECRET')) define('HMW_WC_CONSUMER_SECRET', 'cs_test');

require_once HMW_REPO_ROOT . '/includes/class-hmw-sync.php';

if (!function_exists('apply_filters')) { function apply_filters(string $hook, $value, ...$args) { return $value; } }
if (!function_exists('wp_salt')) { function wp_salt(string $scheme = 'auth'): string { return 'test-salt-' . $scheme; } }
if (!function_exists('status_header')) { function status_header(int $code): void {} }
if (!function_exists('wp_remote_retrieve_header')) {
    function wp_remote_retrieve_header($response, string $name) {
        foreach ((array) ($response['headers'] ?? array()) as $k => $v) {
            if (strtolower((string) $k) === strtolower($name)) { return $v; }
        }
        return '';
    }
}
if (!function_exists('add_option')) { function add_option(string $name, $value = '', $deprecated = '', $autoload = null): bool { if (array_key_exists($name, $GLOBALS['__test_options'])) { return false; } $GLOBALS['__test_options'][$name] = $value; return true; } }
if (!function_exists('wp_strip_all_tags')) { function wp_strip_all_tags($s) { return strip_tags((string) $s); } }

// --- WP-Cron ساختگی --------------------------------------------------------
$GLOBALS['__cron_events'] = array();
if (!function_exists('wp_next_scheduled')) {
    function wp_next_scheduled(string $hook) {
        $ts = array();
        foreach ($GLOBALS['__cron_events'] as $e) { if ($e['hook'] === $hook) { $ts[] = $e['ts']; } }
        return $ts ? min($ts) : false;
    }
    function wp_schedule_single_event(int $ts, string $hook, array $args = array()) { $GLOBALS['__cron_events'][] = array('ts' => $ts, 'hook' => $hook, 'recurrence' => null); return true; }
    function wp_schedule_event(int $ts, string $recurrence, string $hook, array $args = array()) { $GLOBALS['__cron_events'][] = array('ts' => $ts, 'hook' => $hook, 'recurrence' => $recurrence); return true; }
    function wp_unschedule_event(int $ts, string $hook, array $args = array()) {
        foreach ($GLOBALS['__cron_events'] as $i => $e) {
            if ($e['hook'] === $hook && $e['ts'] === $ts) { unset($GLOBALS['__cron_events'][$i]); $GLOBALS['__cron_events'] = array_values($GLOBALS['__cron_events']); return true; }
        }
        return false;
    }
}

/** همه‌ی رویدادهای WP-Cron سررسیدشده را (مثل wp-cron.php) یک‌بار اجرا می‌کند. */
function hmw_h_run_cron(): int {
    $ran = 0;
    foreach ($GLOBALS['__cron_events'] as $e) {
        if ($e['hook'] === 'hmw_full_continue') {
            wp_unschedule_event($e['ts'], $e['hook']);
            HMW_Sync::cron_full_continue();
            $ran++;
        } elseif ($e['hook'] === 'hmw_daily_full_sync') {
            HMW_Sync::cron_full();
            $ran++;
        }
    }
    return $ran;
}

// --- «شبکه»‌ی Loopback ------------------------------------------------------
$GLOBALS['__net_queue'] = array();
$GLOBALS['__net_drop'] = false;
$GLOBALS['__net_sent'] = 0;
$GLOBALS['__stub_post_responder'] = static function (string $url, array $args) {
    $GLOBALS['__net_sent']++;
    if ($GLOBALS['__net_drop']) { return array('response' => array('code' => 0)); }
    if (!empty($GLOBALS['__net_error'])) { return new WP_Error('http_request_failed', 'blocked'); }
    $GLOBALS['__net_queue'][] = array('url' => $url, 'args' => $args);
    return array('response' => array('code' => 200), 'body' => '');
};

/** درخواست‌های صف را تحویل می‌دهد (هر کدام ممکن است درخواست تازه بسازد). */
function hmw_h_pump(int $max = 100000): int {
    $n = 0;
    while ($GLOBALS['__net_queue'] && $n < $max) {
        $req = array_shift($GLOBALS['__net_queue']);
        $body = (array) ($req['args']['body'] ?? array());
        if (($body['action'] ?? '') === 'hmw_full_kick') {
            HMW_Sync::handle_kick_request((string) ($body['token'] ?? ''));
        }
        $n++;
    }
    return $n;
}

// --- مبدا WooCommerce ساختگی -------------------------------------------------
function hmw_h_install_source(int $products, int $variable_every = 25, int $variations_each = 3): void {
    $GLOBALS['__src_calls'] = 0;
    $GLOBALS['__src_fail'] = false;
    $GLOBALS['__stub_get_responder'] = static function (string $url, array $args) use ($products, $variable_every, $variations_each) {
        $GLOBALS['__src_calls']++;
        if (!empty($GLOBALS['__src_fail'])) { return new WP_Error('http_request_failed', 'down'); }
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $q);
        $path = (string) ($parts['path'] ?? '');
        $page = max(1, (int) ($q['page'] ?? 1));
        $per = max(1, (int) ($q['per_page'] ?? 100));
        $ok = static fn (array $body, int $total_pages) => array(
            'response' => array('code' => 200, 'message' => 'OK'),
            'headers' => array('X-WP-TotalPages' => $total_pages, 'X-WP-Total' => $total_pages * 100),
            'body' => json_encode($body),
        );
        if (preg_match('#/products/categories$#', $path)) { return $ok(array(), 1); }
        if (preg_match('#/products/(\d+)/variations$#', $path, $m)) {
            $out = array();
            for ($k = 1; $k <= $variations_each; $k++) {
                $id = 1000000 + (int) $m[1] * 10 + $k;
                $out[] = array('id' => $id, 'sku' => 'hmp-' . $m[1] . '-' . $k, 'price' => '2000', 'stock_quantity' => 3, 'stock_status' => 'instock', 'manage_stock' => true, 'attributes' => array(array('name' => 'رنگ', 'option' => (string) $k)), 'status' => 'publish', 'date_modified_gmt' => '2026-01-01T00:00:00');
            }
            return $ok($out, 1);
        }
        if (preg_match('#/products$#', $path)) {
            $total_pages = (int) ceil($products / $per);
            $out = array();
            for ($id = ($page - 1) * $per + 1; $id <= min($products, $page * $per); $id++) {
                $out[] = array('id' => $id, 'parent' => 0, 'type' => $id % $variable_every === 0 ? 'variable' : 'simple', 'status' => 'publish', 'sku' => 'hmp-' . $id, 'name' => 'محصول ' . $id, 'short_description' => '', 'price' => '1000', 'stock_quantity' => 5, 'stock_status' => 'instock', 'manage_stock' => true, 'images' => array(), 'permalink' => 'https://source.invalid/p/' . $id, 'categories' => array(), 'attributes' => array(), 'date_modified_gmt' => '2026-01-01T00:00:00');
            }
            return $ok($out, $total_pages);
        }
        return array('response' => array('code' => 404, 'message' => 'Not Found'), 'body' => '{}');
    };
}

function hmw_h_expected_records(int $products, int $variable_every = 25, int $variations_each = 3): int {
    return $products + intdiv($products, $variable_every) * $variations_each;
}

function hmw_h_reset(int $products = 3000, int $budget_ms = 2000): Fake_WPDB {
    $w = hmw_test_create_products_db();
    $w->query('CREATE TABLE wp_hmw_sync_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, run_uuid TEXT NOT NULL UNIQUE, sync_type TEXT NOT NULL, trigger_type TEXT NOT NULL, status TEXT NOT NULL DEFAULT \'running\', started_at TEXT NOT NULL, finished_at TEXT NULL, duration_ms INTEGER NULL, products_fetched INTEGER NOT NULL DEFAULT 0, products_inserted INTEGER NOT NULL DEFAULT 0, products_updated INTEGER NOT NULL DEFAULT 0, products_unchanged INTEGER NOT NULL DEFAULT 0, products_deactivated INTEGER NOT NULL DEFAULT 0, errors_count INTEGER NOT NULL DEFAULT 0, error_summary TEXT NULL, error_details TEXT NULL, api_requests INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL)');
    $GLOBALS['wpdb'] = $w;
    $GLOBALS['__test_options'] = array('hmw_db_version' => HMW_VERSION);
    $GLOBALS['__cron_events'] = array();
    $GLOBALS['__net_queue'] = array();
    $GLOBALS['__net_drop'] = false;
    $GLOBALS['__net_error'] = false;
    $GLOBALS['__net_sent'] = 0;
    HMW_Sync::set_time_budget_for_tests($budget_ms);
    HMW_Sync::set_now_for_tests(null);
    hmw_h_install_source($products);
    return $w;
}

function hmw_h_log_rows(): array {
    return $GLOBALS['wpdb']->get_results('SELECT * FROM wp_hmw_sync_logs ORDER BY id ASC');
}
