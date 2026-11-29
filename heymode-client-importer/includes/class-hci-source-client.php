<?php

defined('ABSPATH') || exit;

final class HCI_Source_Client {
    private const PRODUCTS_CACHE_TRANSIENT = 'hci_products_cache';
    public const PRODUCTS_CACHE_TTL = 10 * MINUTE_IN_SECONDS;
    private const MAX_PAGES = 30; // Delta only: exceeding this bound fails closed; catalog resumes in batches.
    private const PARTIAL_STATE_TRANSIENT = 'hci_products_partial_state';
    private const PARTIAL_STATE_TTL = 30 * MINUTE_IN_SECONDS;

    // Rate Limit سمت منبع (class-hmw-rest-api.php: RATE_LIMIT=120 درخواست در
    // RATE_WINDOW=60 ثانیه برای هر کلید/سایت) یعنی نرخ پایدار مجاز حداکثر ۲ درخواست در
    // ثانیه است. ۶۰۰ میلی‌ثانیه تاخیر بین صفحات ≈ ۱٫۶۷ درخواست در ثانیه —
    // زیر سقف با حاشیه امن، بدون این‌که واکشی ۲۲۰۷ محصول (۲۳ صفحه) را
    // غیرقابل‌تحمل کند (~۱۴ ثانیه تاخیر جمعی).
    private static int $page_delay_us = 600000;
    // اگر با وجود تاخیر باز هم ۴۲۹ گرفتیم، طبق مستندات بین ۲ تا ۵ ثانیه صبر و
    // یک‌بار Retry می‌کنیم؛ اگر بازهم ۴۲۹ شد، همان‌جا متوقف می‌شویم (نه Retry بی‌پایان).
    private static int $rate_limit_retry_delay_s = 3;

    /**
     * فقط برای تست خودکار: تاخیرهای واقعی را کوتاه/صفر می‌کند تا اجرای تست
     * چند ثانیه معطل sleep() واقعی نشود. در کد Production هرگز صدا زده نمی‌شود.
     */
    public static function configure_delays_for_tests(int $page_delay_us, int $rate_limit_retry_delay_s): void {
        self::$page_delay_us = $page_delay_us;
        self::$rate_limit_retry_delay_s = $rate_limit_retry_delay_s;
    }

    /** Invalidate caches produced by the old, silently truncated 30-page reader. */
    public static function migrate_catalog_cache(): void {
        if (get_option('hci_catalog_format', '') !== '1') {
            self::clear_all_cache();
            update_option('hci_catalog_format', '1', false);
        }
    }

    /** One card per active simple/variable parent; standalone variations enrich parents. */
    public static function catalog_items(array $rows): array {
        $parents = array();
        $children = array();
        foreach ($rows as $row) {
            $id = (int) ($row['source_product_id'] ?? 0);
            if ($id <= 0 || (isset($row['is_active']) && !$row['is_active'])
                || (isset($row['source_status']) && $row['source_status'] !== 'publish')) { continue; }
            $type = $row['product_type'] ?? 'simple';
            if ($type === 'variation') { $children[] = $row; }
            elseif (in_array($type, array('simple', 'variable'), true)) { $parents[$id] = $row; }
        }
        foreach ($children as $row) {
            $pid = (int) ($row['parent_product_id'] ?? 0);
            if (!isset($parents[$pid]) || ($parents[$pid]['product_type'] ?? '') !== 'variable') { continue; }
            $id = (int) $row['source_product_id'];
            $found = false;
            foreach (($parents[$pid]['variations'] ?? array()) as $v) {
                if ((int) ($v['variation_id'] ?? 0) === $id) { $found = true; break; }
            }
            if (!$found) { $row['variation_id'] = $id; $parents[$pid]['variations'][] = $row; }
        }
        return array_values($parents);
    }

    private static function owns_catalog_lock(string $token): bool {
        $lock = get_option('hci_catalog_fetch_lock', array());
        return ($lock['token'] ?? '') === $token && ($lock['expires'] ?? 0) > time();
    }

    private static function release_catalog_lock(array $lock): void {
        // Compare-and-delete: a timed-out worker must never release a newer lease.
        global $wpdb;
        if (isset($wpdb->options)) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", 'hci_catalog_fetch_lock', maybe_serialize($lock)));
            wp_cache_delete('hci_catalog_fetch_lock', 'options');
        } elseif (self::owns_catalog_lock($lock['token'])) {
            delete_option('hci_catalog_fetch_lock'); // isolated test harness has in-memory options
        }
    }

    /** Bounded fetch: staging is never used as the complete catalog. Call again to resume. */
    public static function get_all_products(bool $force_refresh = false): array {
        $unavailable = self::unavailable();
        if ($unavailable !== null) { return array_merge(array('success' => false, 'items' => array()), $unavailable); }
        $cached = get_transient(self::PRODUCTS_CACHE_TRANSIENT);
        $origin = hash('sha256', HCI_Connection::url() . '|' . HCI_Connection::key());
        $cache_origin = get_transient('hci_catalog_cache_origin');
        if ($cache_origin !== false && $cache_origin !== $origin) { $cached = false; }
        $partial = get_transient(self::PARTIAL_STATE_TRANSIENT);
        if (!$force_refresh && is_array($cached)) {
            return array('success' => true, 'items' => $cached, 'from_cache' => true, 'in_progress' => is_array($partial) && !empty($partial['in_progress']));
        }
        $token = wp_generate_uuid4();
        $lock = array('token' => $token, 'expires' => time() + 120);
        if (!add_option('hci_catalog_fetch_lock', $lock, '', false)) {
            $old = get_option('hci_catalog_fetch_lock', array());
            if (!empty($old['expires']) && $old['expires'] < time()) { self::release_catalog_lock($old); }
            if (!add_option('hci_catalog_fetch_lock', $lock, '', false)) {
                return array('success' => false, 'items' => is_array($cached) ? $cached : array(), 'in_progress' => true, 'message' => 'دریافت فهرست در حال انجام است. کمی صبر کنید.');
            }
        }
        try {
            if (is_array($cached)) { set_transient(self::PRODUCTS_CACHE_TRANSIENT, $cached, self::PRODUCTS_CACHE_TTL); }
            $partial = get_transient(self::PARTIAL_STATE_TRANSIENT);
            if (!is_array($partial) || ($partial['origin'] ?? '') !== $origin) {
                $partial = array('origin' => $origin, 'items' => array(), 'next_page' => 1, 'seen' => array(), 'total_count' => null, 'total_pages' => null);
            }
            $started = microtime(true);
            for ($batch = 0; $batch < 3; $batch++) {
                $memory_limit = function_exists('wp_convert_hr_to_bytes') ? wp_convert_hr_to_bytes(ini_get('memory_limit')) : 0;
                if ($memory_limit > 0 && memory_get_usage(true) > $memory_limit * 0.65) {
                    $partial['in_progress'] = false;
                    set_transient(self::PARTIAL_STATE_TRANSIENT, $partial, self::PARTIAL_STATE_TTL);
                    return array('success' => false, 'items' => array(), 'message' => 'فضای پردازش فهرست کافی نیست. با پشتیبانی هی‌مد تماس بگیرید.');
                }
                $page = (int) $partial['next_page'];
                $result = self::fetch_products_page_with_retry(HCI_Connection::url(), HCI_Connection::key(), $page);
                if (!$result['success']) {
                    $partial['in_progress'] = false;
                    set_transient(self::PARTIAL_STATE_TRANSIENT, $partial, self::PARTIAL_STATE_TTL);
                    return array('success' => false, 'items' => $partial['items'], 'partial' => true,
                        'blocked' => !empty($result['blocked']), 'message' => !empty($result['rate_limited'])
                            ? count($partial['items']) . ' ردیف دریافت شد. تعداد درخواست‌ها محدود شده؛ چند دقیقه بعد دوباره ادامه دهید.'
                            : 'دریافت فهرست انجام نشد. دوباره ادامه دهید.');
                }
                $p = $result['pagination'] ?? array();
                $rows = $result['data'];
                $valid = is_array($rows) && isset($p['total'], $p['total_pages']) && is_numeric($p['total']) && is_numeric($p['total_pages']);
                $total = (int) ($p['total'] ?? -1); $pages = (int) ($p['total_pages'] ?? -1);
                $valid = $valid && $total >= 0 && $pages >= 0 && ($total === 0 ? $pages === 0 : $pages > 0)
                    && (!isset($p['page']) || (int) $p['page'] === $page)
                    && ($partial['total_count'] === null || $partial['total_count'] === $total)
                    && ($partial['total_pages'] === null || $partial['total_pages'] === $pages)
                    && ($total === 0 || count($rows) > 0) && count($rows) <= 100;
                if (isset($p['per_page'])) {
                    $size = (int) $p['per_page'];
                    $valid = $valid && $size > 0 && $size <= 100 && $pages === ($total ? (int) ceil($total / max(1, $size)) : 0)
                        && count($rows) === ($page < $pages ? $size : ($total ? $total - ($pages - 1) * $size : 0));
                }
                foreach ((array) $rows as $row) {
                    $id = is_array($row) ? (int) ($row['source_product_id'] ?? 0) : 0;
                    if ($id <= 0 || isset($partial['seen'][$id])) { $valid = false; break; }
                    $partial['seen'][$id] = true;
                }
                if (!$valid) {
                    delete_transient(self::PARTIAL_STATE_TRANSIENT);
                    return array('success' => false, 'items' => is_array($cached) ? $cached : array(), 'message' => 'فهرست دریافتی کامل و هماهنگ نبود. دریافت دوباره را از ابتدا انجام دهید.');
                }
                $partial['total_count'] = $total; $partial['total_pages'] = $pages;
                $partial['items'] = array_merge($partial['items'], $rows);
                $partial['next_page'] = $page + 1;
                if (!self::owns_catalog_lock($token)) { return array('success' => false, 'items' => array(), 'message' => 'دریافت دیگری شروع شده است. دوباره ادامه دهید.'); }
                if ($page >= $pages) {
                    if (count($partial['items']) !== $total) {
                        delete_transient(self::PARTIAL_STATE_TRANSIENT);
                        return array('success' => false, 'items' => array(), 'message' => 'تعداد محصولات دریافتی کامل نیست. دوباره دریافت کنید.');
                    }
                    set_transient(self::PRODUCTS_CACHE_TRANSIENT, $partial['items'], self::PRODUCTS_CACHE_TTL);
                    set_transient('hci_catalog_cache_origin', $origin, self::PRODUCTS_CACHE_TTL);
                    delete_transient(self::PARTIAL_STATE_TRANSIENT);
                    return array('success' => true, 'items' => $partial['items'], 'total_count' => $total,
                        'count' => count(self::catalog_items($partial['items'])), 'from_cache' => false);
                }
                // Persist every page; a crash retries at most this page, never publishes it early.
                $partial['in_progress'] = true;
                set_transient(self::PARTIAL_STATE_TRANSIENT, $partial, self::PARTIAL_STATE_TTL);
                $memory_limit = function_exists('wp_convert_hr_to_bytes') ? wp_convert_hr_to_bytes(ini_get('memory_limit')) : 0;
                if ($memory_limit > 0 && memory_get_usage(true) > $memory_limit * 0.65) {
                    $partial['in_progress'] = false;
                    set_transient(self::PARTIAL_STATE_TRANSIENT, $partial, self::PARTIAL_STATE_TTL);
                    return array('success' => false, 'items' => array(), 'message' => 'فضای پردازش فهرست کافی نیست. با پشتیبانی هی‌مد تماس بگیرید.');
                }
                if (microtime(true) - $started >= 8) { break; }
                usleep(self::$page_delay_us);
            }
            return array('success' => false, 'items' => is_array($cached) ? $cached : array(), 'in_progress' => true, 'message' => 'فهرست هی‌مد در حال دریافت است. دریافت را ادامه دهید.');
        } finally { self::release_catalog_lock($lock); }
    }

    public static function clear_products_cache(): void {
        delete_transient(self::PRODUCTS_CACHE_TRANSIENT);
        delete_transient('hci_catalog_cache_origin');
    }

    /**
     * برای دکمه «ریست داده‌ها»: برخلاف clear_products_cache() (که فقط قبل از
     * یک Fetch تازه صدا زده می‌شود و عمداً حالت جزئی/Rate-Limit را دست‌نخورده
     * می‌گذارد تا واکشی بعدی Resume شود)، اینجا صراحتاً هر دو Transient پاک
     * می‌شوند — چون این یک ریست کامل و آگاهانه است، نه ادامه یک واکشی قبلی.
     */
    public static function clear_all_cache(): int {
        delete_transient('hci_catalog_cache_origin');
        $cleared = 0;
        if (get_transient(self::PRODUCTS_CACHE_TRANSIENT) !== false) {
            delete_transient(self::PRODUCTS_CACHE_TRANSIENT);
            $cleared++;
        }
        if (get_transient(self::PARTIAL_STATE_TRANSIENT) !== false) {
            delete_transient(self::PARTIAL_STATE_TRANSIENT);
            $cleared++;
        }
        return $cleared;
    }

    /**
     * فقط تغییرات (price/stock/is_active) از یک نقطه‌ی زمانی به بعد — برای
     * سینک روزانه. برخلاف get_all_products() هیچ‌چیز Cache نمی‌شود (هر بار
     * Cursor فرق می‌کند) و پیشرفت جزئی بین صفحات هم persist نمی‌شود چون
     * تصمیم Retry (۰۶:۰۰ → ۰۶:۰۵ → ۰۶:۱۵) یک لایه بالاتر (HCI_Sync) گرفته
        * می‌شود: با شکست، کل Delta با همان Cursor دوباره از صفحه ۱ خوانده می‌شود
     * (چون Cursor جلو نرفته، این عملیات Idempotent است).
     */
    public static function get_delta_products(string $updated_after): array {
        $unavailable = self::unavailable();
        if ($unavailable !== null) {
            return array_merge(array('success' => false, 'items' => array()), $unavailable);
        }
        $api_url = HCI_Connection::url();
        $api_key = HCI_Connection::key();

        $items = array();
        $page = 1;
        $total_pages = 1;

        while ($page <= $total_pages && $page <= self::MAX_PAGES) {
            $url = self::endpoint('/products/delta', array(
                'updated_after' => $updated_after,
                'page' => $page,
                'per_page' => 200,
            ));

            $result = self::request_json_with_retry($url, $api_key, 20);
            if (!$result['success']) {
                return array(
                    'success' => false,
                    'items' => $items,
                    'rate_limited' => !empty($result['rate_limited']),
                    'blocked' => !empty($result['blocked']),
                    'message' => $result['message'],
                );
            }

            if (!is_array($result['data']) || !isset($result['pagination']['total_pages'])) {
                return array('success' => false, 'items' => array(), 'message' => 'پاسخ تغییرات کامل نیست. دوباره تلاش کنید.');
            }
            $page_items = is_array($result['data']) ? $result['data'] : array();
            $items = array_merge($items, $page_items);
            $total_pages = (int) ($result['pagination']['total_pages'] ?? $page);
            $page++;

            if (empty($page_items)) {
                break;
            }
            if ($page <= $total_pages && $page <= self::MAX_PAGES) {
                usleep(self::$page_delay_us);
            }
        }

        if ($page <= $total_pages) {
            return array('success' => false, 'items' => array(), 'message' => 'تغییرات کامل دریافت نشد. بررسی کامل محصولات را انجام دهید.');
        }
        return array('success' => true, 'items' => $items);
    }

    /**
     * وضعیت تازه‌ی یک محصول از مبدا (قیمت/موجودی/تنوع‌ها) — فقط یک درخواست
     * کوچک برای همان یک محصول، برای لحظه‌ی Import.
     *
     * @return array{success:bool,configured:bool,not_found:bool,item:?array,message:string}
     */
    public static function get_product(int $source_product_id): array {
        $unavailable = self::unavailable();
        if ($unavailable !== null) {
            return array_merge(array('success' => false, 'configured' => !empty($unavailable['blocked']), 'not_found' => false, 'item' => null), $unavailable);
        }
        $api_url = HCI_Connection::url();
        $api_key = HCI_Connection::key();
        $url = self::endpoint('/products/' . $source_product_id);
        $result = self::request_json_with_retry($url, $api_key, 15);
        if (!$result['success']) {
            return array(
                'success' => false,
                'configured' => true,
                'not_found' => ($result['status'] ?? 0) === 404,
                'item' => null,
                'blocked' => !empty($result['blocked']),
                'message' => (string) ($result['message'] ?? ''),
            );
        }
        $item = is_array($result['data']) ? $result['data'] : null;
        return array('success' => $item !== null, 'configured' => true, 'not_found' => false, 'item' => $item, 'message' => '');
    }

    /**
     * وضعیت Full Sync مبدا از /health — فقط برای تصمیم «الان سینک کنم یا کمی صبر کنم».
     * @return array{success:bool,full_sync_status:string,stale:bool,last_tick_at:string,progress_percent:int}
     */
    public static function get_source_health(): array {
        if (self::unavailable() !== null) {
            return array('success' => false, 'full_sync_status' => '', 'stale' => false, 'last_tick_at' => '', 'progress_percent' => 0);
        }
        $result = self::request_json(self::endpoint('/health'), HCI_Connection::key(), 10);
        if (!$result['success'] || !is_array($result['data'])) {
            return array('success' => false, 'full_sync_status' => '', 'stale' => false, 'last_tick_at' => '', 'progress_percent' => 0);
        }
        $data = $result['data'];
        $status = (string) ($data['full_sync_status'] ?? '');
        return array(
            'success' => true,
            'full_sync_status' => $status,
            // مبدا قدیمی این فیلدها را ندارد؛ آنجا همان «running» عادی حساب می‌شود.
            'stale' => !empty($data['stale']) || $status === 'stalled',
            'last_tick_at' => (string) ($data['last_tick_at'] ?? ''),
            'progress_percent' => (int) ($data['progress_percent'] ?? 0),
        );
    }

    /**
     * وضعیت فعلی چند محصول مشخص (تا ۱۰۰ شناسه) — برای «تطبیق کامل».
     * @return array{success:bool,items:array,missing:int[],not_supported:bool,message:string}
     */
    public static function get_products_batch(array $source_product_ids): array {
        $unavailable = self::unavailable();
        if ($unavailable !== null) {
            return array_merge(array('success' => false, 'items' => array(), 'missing' => array(), 'not_supported' => false), $unavailable);
        }
        $api_url = HCI_Connection::url();
        $api_key = HCI_Connection::key();
        $ids = array_values(array_unique(array_filter(array_map('intval', $source_product_ids))));
        $url = self::endpoint('/products/batch', array('ids' => implode(',', $ids)));
        $result = self::request_json_with_retry($url, $api_key, 20);
        if (!$result['success']) {
            return array(
                'success' => false,
                'items' => array(),
                'missing' => array(),
                'not_supported' => ($result['status'] ?? 0) === 404,
                'blocked' => !empty($result['blocked']),
                'message' => (string) ($result['message'] ?? ''),
            );
        }
        return array(
            'success' => true,
            'items' => is_array($result['data']) ? $result['data'] : array(),
            'missing' => array_map('intval', (array) ($result['missing'] ?? array())),
            'not_supported' => false,
            'message' => '',
        );
    }

    private static function fetch_products_page_with_retry(string $api_url, string $api_key, int $page): array {
        $url = self::endpoint('/products', array(
            'page' => $page,
            'per_page' => 100,
            'include_inactive' => 'false',
        ));
        $memory_limit = function_exists('wp_convert_hr_to_bytes') ? wp_convert_hr_to_bytes(ini_get('memory_limit')) : 0;
        $response_limit = $memory_limit > 0 ? max(262144, min(8388608, (int) (($memory_limit - memory_get_usage(true)) / 10))) : 8388608;
        return self::request_json_with_retry($url, $api_key, 8, $response_limit);
    }

    /**
     * تنها جای ساخت آدرس درخواست به هی‌مد. آدرس پایه دو شکل دارد:
     *   - https://host/wp-json/hmw/v1        ← مسیر به انتهای مسیر آدرس اضافه می‌شود
     *   - https://host/?rest_route=/hmw/v1   ← مسیر به انتهای مقدار rest_route اضافه می‌شود
     * پارامترهای کوئری (page، ids، …) همیشه با add_query_arg اضافه می‌شوند تا هرگز
     * یک «?»ی دوم آدرس را خراب نکند.
     *
     * @param array<string,scalar> $query
     */
    public static function endpoint(string $path, array $query = array(), ?string $base = null): string {
        $base = trim($base ?? HCI_Connection::url());
        $path = '/' . ltrim($path, '/');
        $base = (string) preg_replace('/#.*$/', '', $base);

        if (preg_match('/([?&])rest_route=([^&]*)/', $base, $m, PREG_OFFSET_CAPTURE)) {
            $route = rtrim(rawurldecode($m[2][0]), '/') . $path;
            $encoded = str_replace('%2F', '/', rawurlencode($route));
            $url = substr($base, 0, $m[2][1]) . $encoded . substr($base, $m[2][1] + strlen($m[2][0]));
        } else {
            $qpos = strpos($base, '?');
            $head = $qpos === false ? $base : substr($base, 0, $qpos);
            $tail = $qpos === false ? '' : substr($base, $qpos);
            $url = rtrim($head, '/') . $path . $tail;
        }
        return $query ? add_query_arg($query, $url) : $url;
    }

    /**
     * @return array{blocked?:bool,message:string}|null  null یعنی می‌شود درخواست زد.
     */
    private static function unavailable(): ?array {
        if (HCI_Connection::is_blocked()) {
            return array('blocked' => true, 'message' => HCI_Connection::blocked_message());
        }
        if (!HCI_Connection::is_configured()) {
            return array('blocked' => false, 'message' => HCI_Connection::unavailable_message());
        }
        return null;
    }

    private static function request_json_with_retry(string $url, string $api_key, int $timeout, int $response_limit = 0): array {
        $result = self::request_json($url, $api_key, $timeout, $response_limit);

        // کلید نامعتبر (مثلاً بعد از صدور دوباره در مبدا): یک‌بار فعال‌سازی خودکار و تکرار همان درخواست.
        if (!$result['success'] && in_array($result['code'] ?? '', array('hmw_api_invalid_key', 'hmw_api_missing_key'), true)
            && HCI_Connection::allow_reactivation() && HCI_Connection::activate()['success']) {
            $result = self::request_json($url, HCI_Connection::key(), $timeout, $response_limit);
        }

        if (($result['status'] ?? null) !== 429) {
            return $result;
        }

        sleep(self::$rate_limit_retry_delay_s);
        $retry = self::request_json($url, $api_key, $timeout, $response_limit);
        if (($retry['status'] ?? null) === 429) {
            $retry['rate_limited'] = true;
        }
        return $retry;
    }

    private static function request_json(string $url, string $api_key, int $timeout, int $response_limit = 0): array {
        $response = wp_remote_get($url, array(
            'timeout' => $timeout,
            'limit_response_size' => $response_limit > 0 ? $response_limit : null,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Accept' => 'application/json',
            ),
        ));

        if (is_wp_error($response)) {
            // متن خطای شبکه ممکن است آدرس مبدا را داشته باشد؛ نشان داده/ذخیره نمی‌شود.
            return array('success' => false, 'message' => 'ارتباط با سرور هی‌مد ممکن نشد.', 'status' => 0, 'code' => 'unreachable');
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $json = json_decode($body, true);

        if ($status < 200 || $status >= 300 || !is_array($json) || empty($json['success'])) {
            $code = is_array($json) ? (string) ($json['code'] ?? ($json['error']['code'] ?? '')) : '';
            if ($code === 'hmw_site_disabled') {
                HCI_Connection::mark_disabled();
                return array('success' => false, 'message' => HCI_Connection::blocked_message(), 'status' => $status, 'code' => $code, 'blocked' => true);
            }
            return array(
                'success' => false,
                'message' => HCI_Connection::scrub(sprintf('پاسخ سرور هی‌مد: HTTP %d%s', $status, self::extract_error_message($json, $response))),
                'status' => $status,
                'code' => $code,
            );
        }

        $prefix = is_array($json['server'] ?? null) ? (string) ($json['server']['sku_prefix'] ?? '') : '';
        if ($prefix !== '' && HCI_Import::valid_sku_prefix($prefix) && $prefix !== (string) get_option(HCI_Import::SKU_PREFIX_OPTION, '')) {
            update_option(HCI_Import::SKU_PREFIX_OPTION, $prefix, false);
        }

        return array(
            'success' => true,
            'data' => $json['data'] ?? null,
            'pagination' => $json['pagination'] ?? array(),
            'missing' => $json['missing'] ?? array(),
            'status' => $status,
        );
    }

    /**
     * ارسال JSON به مبدا (مثلاً گزارش فروش). هیچ خطایی نمی‌اندازد؛ نتیجه را برمی‌گرداند.
     * @return array{success:bool,status:int,code:string,blocked?:bool}
     */
    public static function post_json(string $path, array $body, int $timeout = 25): array {
        if (self::unavailable() !== null) {
            return array('success' => false, 'status' => 0, 'code' => 'unavailable');
        }
        $send = static function (string $key) use ($path, $body, $timeout) {
            return wp_remote_post(self::endpoint($path), array(
                'timeout' => $timeout,
                'headers' => array('Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json', 'Content-Type' => 'application/json'),
                'body' => wp_json_encode($body),
            ));
        };
        $response = $send(HCI_Connection::key());
        if (is_wp_error($response)) {
            return array('success' => false, 'status' => 0, 'code' => 'unreachable');
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        $code = is_array($json) ? (string) ($json['code'] ?? ($json['error']['code'] ?? '')) : '';
        if (in_array($code, array('hmw_api_invalid_key', 'hmw_api_missing_key'), true) && HCI_Connection::allow_reactivation() && HCI_Connection::activate()['success']) {
            $response = $send(HCI_Connection::key());
            if (is_wp_error($response)) {
                return array('success' => false, 'status' => 0, 'code' => 'unreachable');
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $json = json_decode((string) wp_remote_retrieve_body($response), true);
            $code = is_array($json) ? (string) ($json['code'] ?? ($json['error']['code'] ?? '')) : '';
        }
        if ($code === 'hmw_site_disabled') {
            HCI_Connection::mark_disabled();
            return array('success' => false, 'status' => $status, 'code' => $code, 'blocked' => true);
        }
        $ok = $status >= 200 && $status < 300 && is_array($json) && !empty($json['success']);
        return array('success' => $ok, 'status' => $status, 'code' => $code);
    }

    /**
     * بررسی سبک /health برای صفحه‌ی اتصال و بررسی روزانه؛ بدون فعال‌سازی خودکار.
     * @return array{ok:bool,code:string}
     */
    public static function probe(): array {
        if (HCI_Connection::url() === '' || HCI_Connection::key() === '') {
            return array('ok' => false, 'code' => 'hmw_api_missing_key');
        }
        $result = self::request_json(self::endpoint('/health'), HCI_Connection::key(), 10);
        return array('ok' => !empty($result['success']), 'code' => (string) ($result['code'] ?? ''));
    }

    private static function extract_error_message($json, $response): string {
        $message = '';
        if (is_array($json)) {
            if (!empty($json['error']['message'])) {
                $message = (string) $json['error']['message'];
            } elseif (!empty($json['message'])) {
                $message = (string) $json['message'];
            }
        }
        if ($message === '') {
            $message = wp_remote_retrieve_response_message($response);
        }
        return $message !== '' ? ' — ' . $message : '';
    }

    public static function test_connection(string $api_url, string $api_key): array {
        $api_url = trim($api_url);
        $api_key = trim($api_key);

        if ($api_url === '' || $api_key === '') {
            return array('success' => false, 'message' => HCI_Connection::unavailable_message());
        }

        $url = self::endpoint('/health', array(), $api_url);
        $response = wp_remote_get($url, array(
            'timeout' => 10,
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Accept' => 'application/json',
            ),
        ));

        if (is_wp_error($response)) {
            return array('success' => false, 'message' => 'ارتباط با سرور هی‌مد ممکن نشد.');
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $json = json_decode($body, true);

        if ($status < 200 || $status >= 300) {
            // خطاهای Auth (permission_callback) به شکل استاندارد WP_Error سریالایز
            // می‌شوند: {"code","message","data":{"status"}} — نه شکل سفارشی
            // {"error":{"message"}} که فقط برای خطاهای سطح Handler استفاده شده.
            // هر دو شکل باید هندل شوند وگرنه دلیل واقعی خطا (مثل کلید نامعتبر)
            // بی‌صدا با پیام عمومی HTTP جایگزین می‌شود.
            return array(
                'success' => false,
                'message' => HCI_Connection::scrub(sprintf('پاسخ سرور هی‌مد: HTTP %d%s', $status, self::extract_error_message($json, $response))),
                'status' => $status,
            );
        }

        if (!is_array($json) || empty($json['success'])) {
            return array('success' => false, 'message' => 'پاسخ سرور هی‌مد معتبر نبود.', 'status' => $status);
        }

        return array(
            'success' => true,
            'message' => 'اتصال موفق بود.',
            'status' => $status,
            'data' => $json['data'] ?? null,
        );
    }
}
