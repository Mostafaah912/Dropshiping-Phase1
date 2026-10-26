<?php

defined('ABSPATH') || exit;

final class HMW_REST_API {
    private const NAMESPACE = 'hmw/v1';
    private const KEY_HASH_OPTION = 'hmw_api_key_hash';
    private const KEY_PREFIX_OPTION = 'hmw_api_key_prefix';
    private const KEY_CREATED_OPTION = 'hmw_api_key_created_at';
    private const IP_ALLOWLIST_OPTION = 'hmw_api_ip_allowlist';
    private const REVOKED_OPTION = 'hmw_api_revoked_at';
    private const LEGACY_ENABLED_OPTION = 'hmw_legacy_key_enabled';
    private const FAIL_LIMIT = 30;
    private const ACTIVATION_IP_LIMIT = 20;
    private const ACTIVATION_DOMAIN_LIMIT = 5;
    private const RATE_LIMIT = 120;
    private const RATE_WINDOW = 60;

    public static function init(): void {
        // The wholesale site has a global REST authentication hardening rule.
        // Let only our own /hmw/v1/* routes reach WordPress' normal REST routing;
        // the endpoint permission_callback still enforces the HMW API key.
        add_filter('rest_authentication_errors', array(__CLASS__, 'allow_hmw_route'), 99999);
        add_action('rest_api_init', array(__CLASS__, 'register_routes'));
    }

    public static function allow_hmw_route($result) {
        if (self::is_hmw_request()) {
            return null;
        }
        return $result;
    }

    private static function is_hmw_request(): bool {
        $route = isset($_GET['rest_route']) ? (string) wp_unslash($_GET['rest_route']) : '';
        if ($route !== '') {
            $route = '/' . ltrim(rawurldecode($route), '/');
            return (bool) preg_match('#^/hmw/v1(?:/|$)#', $route);
        }

        $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $path = parse_url($request_uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return false;
        }

        $prefix = function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json';
        return (bool) preg_match(
            '#/' . preg_quote($prefix, '#') . '/hmw/v1(?:/|$)#',
            $path
        );
    }

    public static function register_routes(): void {
        register_rest_route(self::NAMESPACE, '/health', array(
            'methods' => WP_REST_Server::READABLE,
            'callback' => array(__CLASS__, 'health'),
            'permission_callback' => array(__CLASS__, 'authorize'),
        ));

        // فعال‌سازی سایت مشتری: بدون کلید؛ همه‌ی بررسی‌ها داخل activate() است.
        register_rest_route(self::NAMESPACE, '/activate', array(
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'activate'),
                'permission_callback' => '__return_true',
            ),
        ));

        // گزارش فروش از افزونه‌ی مشتری: فقط با کلید اختصاصی سایت (بدون مسیر بی‌احراز).
        register_rest_route(self::NAMESPACE, '/report', array(
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array('HMW_Reports', 'rest_report'),
                'permission_callback' => array(__CLASS__, 'authorize'),
            ),
        ));

        register_rest_route(self::NAMESPACE, '/products', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'products'),
                'permission_callback' => array(__CLASS__, 'authorize'),
                'args' => self::product_args(),
            ),
        ));

        register_rest_route(self::NAMESPACE, '/products/delta', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'products_delta'),
                'permission_callback' => array(__CLASS__, 'authorize'),
                'args' => array(
                    'updated_after' => array('required' => true, 'sanitize_callback' => 'sanitize_text_field'),
                    'page' => array('default' => 1, 'sanitize_callback' => 'absint'),
                    'per_page' => array('default' => 100, 'sanitize_callback' => 'absint'),
                ),
            ),
        ));

        // تطبیق کامل مشتری: وضعیت چند محصول مشخص (بدون Cursor) در یک درخواست.
        register_rest_route(self::NAMESPACE, '/products/batch', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'products_batch'),
                'permission_callback' => array(__CLASS__, 'authorize'),
                'args' => array(
                    'ids' => array('required' => true, 'sanitize_callback' => 'sanitize_text_field'),
                ),
            ),
        ));

        register_rest_route(self::NAMESPACE, '/products/(?P<id>\d+)', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'product'),
                'permission_callback' => array(__CLASS__, 'authorize'),
                'args' => array(
                    'id' => array('required' => true, 'sanitize_callback' => 'absint'),
                ),
            ),
        ));
    }

    // ------------------------------------------------------------------ فعال‌سازی + اثبات مالکیت دامنه

    private static function activation_failure(int $status = 403): WP_REST_Response {
        if ($status === 429) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'hmw_api_rate_limited', 'message' => 'تعداد درخواست‌ها بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.'),
            ), 429);
        }
        // یک پاسخ یکسان برای همه‌ی شکست‌ها: ثبت‌نشده، غیرفعال، فعال‌شده یا اثبات ناموفق.
        return new WP_REST_Response(array(
            'success' => false,
            'error' => array('code' => 'hmw_activation_failed', 'message' => 'فعال‌سازی ممکن نشد.'),
        ), 403);
    }

    /**
     * POST /activate {domain, secret}. فقط دامنه‌ی از قبل ثبت‌شده و «آماده فعال‌سازی»
     * و فقط بعد از اثبات مالکیت: مبدا یک challenge تصادفی به مسیر عمومی همان
     * دامنه می‌فرستد و باید HMAC(secret, challenge) برگردد. کلید یک‌بار صادر می‌شود.
     */
    public static function activate(WP_REST_Request $request): WP_REST_Response {
        if (!self::is_secure_request()) {
            return self::activation_failure();
        }
        $ip = self::client_ip();
        if (!HMW_Rate_Limiter::allow('act_ip_' . $ip, self::ACTIVATION_IP_LIMIT, HOUR_IN_SECONDS)) {
            HMW_Sites::log_reject('activation_rate_limited_ip');
            return self::activation_failure(429);
        }

        $domain = HMW_Sites::normalize_domain((string) $request->get_param('domain'));
        $secret = (string) $request->get_param('secret');
        if ($domain === null || !preg_match('/^[a-f0-9]{64}$/', $secret)) {
            HMW_Sites::log_reject('activation_invalid_request');
            return self::activation_failure();
        }
        if (!HMW_Rate_Limiter::allow('act_dom_' . $domain, self::ACTIVATION_DOMAIN_LIMIT, 15 * MINUTE_IN_SECONDS)) {
            HMW_Sites::log_reject('activation_rate_limited_domain', $domain);
            return self::activation_failure(429);
        }

        $site = HMW_Sites::find_by_domain($domain);
        if ($site === null || $site['status'] !== HMW_Sites::STATUS_PENDING || !empty($site['key_hash'])) {
            HMW_Sites::log_reject('activation_rejected', $domain);
            return self::activation_failure();
        }

        if (!self::verify_domain_ownership($domain, $secret)) {
            HMW_Sites::log_reject('activation_proof_failed', $domain);
            return self::activation_failure();
        }

        $key = HMW_Sites::issue_key_if_pending((int) $site['id']);
        if ($key === null) {
            HMW_Sites::log_reject('activation_race_lost', $domain);
            return self::activation_failure();
        }
        return new WP_REST_Response(array('success' => true, 'data' => array('api_key' => $key)), 200);
    }

    /**
     * درخواست برگشتی: GET https://{domain}/?rest_route=/hci/v1/ownership&challenge=…
     * با wp_safe_remote_get (IP داخلی/پورت غیرمجاز مسدود)، timeout کوتاه و بدون Redirect.
     * نشانی را فقط از «دامنه‌ی ثبت‌شده» می‌سازد، نه از ورودی کلاینت. اگر سایت فقط با
     * www پاسخ می‌دهد، آن را هم امتحان می‌کند.
     */
    private static function verify_domain_ownership(string $domain, string $secret): bool {
        $challenge = bin2hex(random_bytes(32));
        $expected = hash_hmac('sha256', $challenge, $secret);
        foreach (array($domain, 'www.' . $domain) as $host) {
            $url = add_query_arg(array('rest_route' => '/hci/v1/ownership', 'challenge' => $challenge), 'https://' . $host . '/');
            $response = wp_safe_remote_get($url, array('timeout' => 5, 'redirection' => 0, 'sslverify' => true));
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                continue;
            }
            $json = json_decode((string) wp_remote_retrieve_body($response), true);
            $proof = is_array($json) && isset($json['proof']) && is_string($json['proof']) ? $json['proof'] : '';
            if ($proof !== '' && hash_equals($expected, $proof)) {
                return true;
            }
        }
        return false;
    }

    public static function authorize(WP_REST_Request $request) {
        HMW_Sites::$current = null;

        if (!self::is_secure_request()) {
            HMW_Sites::log_reject('https_required');
            return new WP_Error('hmw_https_required', 'این API فقط با HTTPS در دسترس است.', array('status' => 403));
        }

        if (!self::ip_allowed()) {
            return new WP_Error('hmw_api_ip_denied', 'دسترسی از این IP مجاز نیست.', array('status' => 403));
        }

        $token = self::extract_token($request);
        if ($token === '') {
            return new WP_Error('hmw_api_missing_key', 'API Key ارسال نشده است.', array('status' => 401));
        }

        // حدس‌زدن کلید: محدودیت جدا بر اساس IP، فقط روی تلاش‌های ناموفق.
        if (HMW_Rate_Limiter::peek('fail_' . self::client_ip()) !== null
            && (int) HMW_Rate_Limiter::peek('fail_' . self::client_ip())['count'] >= self::FAIL_LIMIT
            && time() - (int) HMW_Rate_Limiter::peek('fail_' . self::client_ip())['start'] < self::RATE_WINDOW) {
            HMW_Sites::log_reject('rate_limited_ip');
            return new WP_Error('hmw_api_rate_limited', 'تعداد درخواست‌ها بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.', array('status' => 429));
        }

        $site = HMW_Sites::find_by_key($token);
        $bucket = null;
        if ($site !== null) {
            if ($site['status'] !== HMW_Sites::STATUS_ACTIVE) {
                HMW_Sites::log_reject('site_disabled', (string) $site['domain']);
                return new WP_Error('hmw_site_disabled', 'دسترسی این سایت توسط هی‌مد غیرفعال شده است.', array('status' => 403));
            }
            $bucket = 'site_' . (int) $site['id'];
        } elseif (self::legacy_enabled() && self::legacy_key_matches($token)) {
            $bucket = 'legacy';
        } else {
            HMW_Rate_Limiter::allow('fail_' . self::client_ip(), self::FAIL_LIMIT, self::RATE_WINDOW);
            HMW_Sites::log_reject('invalid_key');
            return new WP_Error('hmw_api_invalid_key', 'API Key نامعتبر است.', array('status' => 401));
        }

        // Rate Limit بر اساس کلید/سایت (نه IP: پشت CDN همه مشتری‌ها یک IP دارند).
        if (!HMW_Rate_Limiter::allow($bucket, self::RATE_LIMIT, self::RATE_WINDOW)) {
            HMW_Sites::log_reject('rate_limited_key', $site['domain'] ?? null);
            return new WP_Error('hmw_api_rate_limited', 'تعداد درخواست‌ها بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.', array('status' => 429));
        }

        if ($site !== null) {
            HMW_Sites::$current = $site;
            HMW_Sites::touch_seen($site);
        }
        return true;
    }

    public static function is_secure_request(): bool {
        return is_ssl() || (defined('HMW_ALLOW_INSECURE_HTTP') && HMW_ALLOW_INSECURE_HTTP === true);
    }

    /**
     * IP درخواست‌دهنده. پشت CDN/پراکسی فقط وقتی هدر مورد اعتماد صریحاً با ثابت
     * HMW_TRUSTED_IP_HEADER (مثلاً HTTP_CF_CONNECTING_IP) تعریف شده باشد خوانده می‌شود.
     */
    public static function client_ip(): string {
        if (defined('HMW_TRUSTED_IP_HEADER') && is_string(HMW_TRUSTED_IP_HEADER) && !empty($_SERVER[HMW_TRUSTED_IP_HEADER])) {
            $candidate = trim(explode(',', (string) $_SERVER[HMW_TRUSTED_IP_HEADER])[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
        return isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : 'unknown';
    }

    // ------------------------------------------------------------------ کلید مشترک قدیمی (سازگاری)

    /**
     * پیش‌فرض (گزینه ذخیره‌نشده): روشن. ثابت HMW_FORCE_LEGACY_KEY در wp-config
     * راه اضطراری برگشت است و همیشه آن را روشن می‌کند.
     */
    public static function legacy_enabled(): bool {
        if (defined('HMW_FORCE_LEGACY_KEY') && HMW_FORCE_LEGACY_KEY === true) {
            return true;
        }
        return (string) get_option(self::LEGACY_ENABLED_OPTION, '1') !== '0';
    }

    /**
     * خاموش‌کردن فقط با تأیید دوباره؛ روشن‌کردن همیشه آزاد است (راه برگشت).
     */
    public static function set_legacy_enabled(bool $enabled, bool $confirmed): bool {
        if (!$enabled && !$confirmed) {
            return false;
        }
        update_option(self::LEGACY_ENABLED_OPTION, $enabled ? '1' : '0', false);
        return true;
    }

    private static function legacy_key_matches(string $token): bool {
        $stored_hash = (string) get_option(self::KEY_HASH_OPTION, '');
        return $stored_hash !== '' && hash_equals($stored_hash, hash('sha256', $token));
    }

    public static function products(WP_REST_Request $request): WP_REST_Response {
        global $wpdb;
        $table = HMW_DB::products_table();

        $page = max(1, (int) $request->get_param('page'));
        $per_page = min(100, max(1, (int) $request->get_param('per_page')));
        $offset = ($page - 1) * $per_page;

        $where = array('1=1');
        $params = array();

        $include_inactive = rest_sanitize_boolean($request->get_param('include_inactive'));
        if (!$include_inactive) {
            $where[] = 'is_active = 1';
        }

        $type = sanitize_key((string) $request->get_param('type'));
        if ($type !== '') {
            $allowed = array('simple', 'variable', 'variation');
            if (!in_array($type, $allowed, true)) {
                return new WP_REST_Response(array(
                    'success' => false,
                    'error' => array('code' => 'invalid_type', 'message' => 'type نامعتبر است.'),
                ), 400);
            }
            $where[] = 'product_type = %s';
            $params[] = $type;
        }

        $sku = trim((string) $request->get_param('sku'));
        if ($sku !== '') {
            $where[] = 'sku = %s';
            $params[] = $sku;
        }

        $source_id = (int) $request->get_param('source_product_id');
        if ($source_id > 0) {
            $where[] = 'source_product_id = %d';
            $params[] = $source_id;
        }

        $parent_id = (int) $request->get_param('parent_product_id');
        if ($parent_id > 0) {
            $where[] = 'parent_product_id = %d';
            $params[] = $parent_id;
        }

        $stock_status = sanitize_key((string) $request->get_param('stock_status'));
        if ($stock_status !== '') {
            $allowed_stock = array('instock', 'outofstock', 'onbackorder');
            if (!in_array($stock_status, $allowed_stock, true)) {
                return new WP_REST_Response(array(
                    'success' => false,
                    'error' => array('code' => 'invalid_stock_status', 'message' => 'stock_status نامعتبر است.'),
                ), 400);
            }
            $where[] = 'stock_status = %s';
            $params[] = $stock_status;
        }

        $updated_after = self::parse_utc_datetime($request->get_param('updated_after'));
        if ($request->get_param('updated_after') !== null && $updated_after === null) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'invalid_updated_after', 'message' => 'updated_after باید تاریخ معتبر ISO 8601 یا Y-m-d H:i:s باشد.'),
            ), 400);
        }
        if ($updated_after !== null) {
            $where[] = 'updated_at > %s';
            $params[] = $updated_after;
        }

        $modified_after = self::parse_utc_datetime($request->get_param('modified_after'));
        if ($request->get_param('modified_after') !== null && $modified_after === null) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'invalid_modified_after', 'message' => 'modified_after باید تاریخ معتبر ISO 8601 یا Y-m-d H:i:s باشد.'),
            ), 400);
        }
        if ($modified_after !== null) {
            $where[] = 'source_modified_gmt > %s';
            $params[] = $modified_after;
        }

        $where_sql = implode(' AND ', $where);
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        $data_sql = "SELECT source_product_id, parent_product_id, product_type, source_status, sku, name, price, stock_quantity, stock_status, manage_stock, image_url, product_url, category_path, short_description, gallery, category_ids, attributes, source_modified_gmt, is_active, last_synced_at, updated_at FROM {$table} WHERE {$where_sql} ORDER BY source_product_id ASC LIMIT %d OFFSET %d";

        if ($params) {
            $total = (int) $wpdb->get_var($wpdb->prepare($count_sql, $params));
            $rows = $wpdb->get_results($wpdb->prepare($data_sql, array_merge($params, array($per_page, $offset))), ARRAY_A);
        } else {
            $total = (int) $wpdb->get_var($count_sql);
            $rows = $wpdb->get_results($wpdb->prepare($data_sql, $per_page, $offset), ARRAY_A);
        }

        if (!is_array($rows)) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'db_error', 'message' => 'خطا در خواندن دیتابیس.'),
            ), 500);
        }

        $category_map = HMW_Sync::get_cached_category_map();
        $variable_ids = array();
        foreach ($rows as $r) {
            if (($r['product_type'] ?? '') === 'variable') {
                $variable_ids[] = (int) $r['source_product_id'];
            }
        }
        $variations_by_parent = $variable_ids ? HMW_DB::get_variation_rows_for_parents($variable_ids, $include_inactive) : array();

        $items = array_map(static function (array $row) use ($category_map, $variations_by_parent): array {
            return HMW_REST_API::format_product($row, $category_map, $variations_by_parent);
        }, $rows);
        $total_pages = $total > 0 ? (int) ceil($total / $per_page) : 0;

        $response = array(
            'success' => true,
            'data' => $items,
            'pagination' => array(
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'total_pages' => $total_pages,
                'has_next' => $page < $total_pages,
                'has_previous' => $page > 1 && $total > 0,
            ),
            'filters' => array(
                'include_inactive' => $include_inactive,
                'type' => $type !== '' ? $type : null,
                'sku' => $sku !== '' ? $sku : null,
                'source_product_id' => $source_id > 0 ? $source_id : null,
                'parent_product_id' => $parent_id > 0 ? $parent_id : null,
                'stock_status' => $stock_status !== '' ? $stock_status : null,
                'updated_after' => $updated_after,
                'modified_after' => $modified_after,
            ),
            'server' => array(
                'generated_at_utc' => gmdate('c'),
                'generated_at_tehran' => wp_date('c', time(), new DateTimeZone(HMW_TIMEZONE)),
                'plugin_version' => HMW_VERSION,
                // پیشوند SKU مخصوص دامنه‌ی احراز‌شده‌ی همین درخواست (برای کلید مشترک قدیمی: vsp-)
                'sku_prefix' => HMW_Sites::current_sku_prefix(),
            ),
        );

        return new WP_REST_Response($response, 200);
    }

    public static function product(WP_REST_Request $request): WP_REST_Response {
        global $wpdb;
        $id = (int) $request->get_param('id');
        $table = HMW_DB::products_table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT source_product_id, parent_product_id, product_type, source_status, sku, name, price, stock_quantity, stock_status, manage_stock, image_url, product_url, category_path, short_description, gallery, category_ids, attributes, source_modified_gmt, is_active, last_synced_at, updated_at FROM {$table} WHERE source_product_id = %d LIMIT 1",
            $id
        ), ARRAY_A);

        if (!$row) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'not_found', 'message' => 'محصول پیدا نشد.'),
            ), 404);
        }

        $include_inactive = rest_sanitize_boolean($request->get_param('include_inactive'));
        if ((int) $row['is_active'] !== 1 && !$include_inactive) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'not_found', 'message' => 'محصول فعال نیست.'),
            ), 404);
        }

        $category_map = HMW_Sync::get_cached_category_map();
        $variations_by_parent = array();
        if (($row['product_type'] ?? '') === 'variable') {
            $variations_by_parent = HMW_DB::get_variation_rows_for_parents(array((int) $row['source_product_id']), $include_inactive);
        }

        return new WP_REST_Response(array(
            'success' => true,
            'data' => self::format_product($row, $category_map, $variations_by_parent),
            'server' => array(
                'generated_at_utc' => gmdate('c'),
                'generated_at_tehran' => wp_date('c', time(), new DateTimeZone(HMW_TIMEZONE)),
                'plugin_version' => HMW_VERSION,
                // پیشوند SKU مخصوص دامنه‌ی احراز‌شده‌ی همین درخواست (برای کلید مشترک قدیمی: vsp-)
                'sku_prefix' => HMW_Sites::current_sku_prefix(),
            ),
        ), 200);
    }

    public static function health(WP_REST_Request $request): WP_REST_Response {
        global $wpdb;
        $table = HMW_DB::products_table();
        $full_state = HMW_Sync::get_state();
        // «در حال اجرا» ولی بیش از ۱۰ دقیقه بی‌حرکت ⇒ برای مشتری «running» گفته نمی‌شود تا منتظر نماند.
        $full_stale = HMW_Sync::is_stale($full_state);
        $full_status = (string) ($full_state['status'] ?? 'idle');
        $last_tick = HMW_Sync::last_tick_at($full_state);
        $last_log = $wpdb->get_row(
            'SELECT status, started_at, finished_at, products_fetched, products_updated, products_deactivated, errors_count FROM ' . HMW_DB::sync_logs_table() . " WHERE sync_type = 'full' ORDER BY id DESC LIMIT 1",
            ARRAY_A
        );

        $table_exists = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = %s',
            $table
        )) > 0;

        return new WP_REST_Response(array(
            'success' => true,
            'data' => array(
                'api' => 'ok',
                'database' => $table_exists ? 'ok' : 'missing',
                'full_sync_status' => $full_stale ? 'stalled' : $full_status,
                'last_tick_at' => $last_tick > 0 ? gmdate('c', $last_tick) : null,
                'progress_percent' => HMW_Sync::progress_percent($full_state),
                'stale' => $full_stale,
                'total_records' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}"),
                'active_records' => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE is_active = 1"),
                'last_full_sync' => $last_log ? array(
                    'status' => $last_log['status'],
                    'started_at_utc' => $last_log['started_at'],
                    'finished_at_utc' => $last_log['finished_at'],
                    'products_fetched' => (int) $last_log['products_fetched'],
                    'products_updated' => (int) $last_log['products_updated'],
                    'products_deactivated' => (int) $last_log['products_deactivated'],
                    'errors_count' => (int) $last_log['errors_count'],
                ) : null,
            ),
            'server' => array(
                'generated_at_utc' => gmdate('c'),
                'generated_at_tehran' => wp_date('c', time(), new DateTimeZone(HMW_TIMEZONE)),
                'plugin_version' => HMW_VERSION,
                // پیشوند SKU مخصوص دامنه‌ی احراز‌شده‌ی همین درخواست (برای کلید مشترک قدیمی: vsp-)
                'sku_prefix' => HMW_Sites::current_sku_prefix(),
            ),
        ), 200);
    }

    /**
     * درخواست Loopback به Endpoint سلامت خودِ همین سایت (بدون هدر Authorization)
     * تا بین دو حالت کاملاً متفاوت تشخیص بدهد: «مسیر REST این پلاگین اصلاً
     * توسط وردپرس شناخته نشده» (rest_no_route — معمولاً یعنی Permalinks بعد
     * از نصب/آپدیت نیاز به یک‌بار Save دارند، یا یک پلاگین امنیتی/فایروال کل
     * /wp-json/ را مسدود کرده) در برابر «مسیر سالم است، فقط Auth رد شد»
     * (۴۰۱/۵۰۳ — یعنی permission_callback واقعاً اجرا شده). rest_url() کاملاً
     * مستقل از دامنه نصب است، پس این تست روی هر ساب‌دامینی بدون تغییر کار می‌کند.
     */
    public static function self_test(): array {
        $url = rest_url(self::NAMESPACE . '/health');
        $response = wp_remote_get($url, array('timeout' => 10));

        if (is_wp_error($response)) {
            return array(
                'ok' => false,
                'code' => 'connection_error',
                'message' => 'درخواست Loopback به REST API همین سایت ناموفق بود: ' . $response->get_error_message(),
                'url' => $url,
            );
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode(wp_remote_retrieve_body($response), true);

        if ($status === 404 && is_array($json) && ($json['code'] ?? '') === 'rest_no_route') {
            return array(
                'ok' => false,
                'code' => 'rest_no_route',
                'message' => 'مسیر REST این پلاگین هنوز توسط وردپرس شناخته نشده. معمولاً یعنی Permalinks نیاز به Flush دارند (Settings ← Permalinks ← Save Changes، بدون تغییر گزینه‌ها)، یا یک پلاگین امنیتی/فایروال کل /wp-json/ را مسدود کرده — ربطی به این پلاگین یا دامنهٔ نصب ندارد.',
                'url' => $url,
                'status' => $status,
            );
        }

        if (in_array($status, array(200, 401, 503), true)) {
            return array(
                'ok' => true,
                'code' => 'route_ok',
                'message' => 'مسیر REST این پلاگین سالم است و توسط وردپرس شناخته می‌شود.',
                'url' => $url,
                'status' => $status,
            );
        }

        return array(
            'ok' => false,
            'code' => 'unexpected_status',
            'message' => sprintf('پاسخ غیرمنتظره از خودِ سایت: HTTP %d.', $status),
            'url' => $url,
            'status' => $status,
        );
    }

    public static function generate_key(): string {
        $raw = 'hmw_' . wp_generate_uuid4() . '_' . bin2hex(random_bytes(24));
        $key = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        update_option(self::KEY_HASH_OPTION, hash('sha256', $key), false);
        update_option(self::KEY_PREFIX_OPTION, substr($key, 0, 12), false);
        update_option(self::KEY_CREATED_OPTION, current_time('mysql', true), false);
        delete_option(self::REVOKED_OPTION);
        return $key;
    }

    public static function revoke_key(): void {
        delete_option(self::KEY_HASH_OPTION);
        delete_option(self::KEY_PREFIX_OPTION);
        update_option(self::REVOKED_OPTION, current_time('mysql', true), false);
    }

    public static function is_configured(): bool {
        return (string) get_option(self::KEY_HASH_OPTION, '') !== '';
    }

    public static function get_key_prefix(): string {
        return (string) get_option(self::KEY_PREFIX_OPTION, '');
    }

    public static function get_key_created_at(): string {
        return (string) get_option(self::KEY_CREATED_OPTION, '');
    }

    public static function get_ip_allowlist(): array {
        $value = get_option(self::IP_ALLOWLIST_OPTION, array());
        return is_array($value) ? array_values(array_filter(array_map('trim', $value))) : array();
    }

    public static function set_ip_allowlist(string $text): void {
        $lines = preg_split('/[\r\n,]+/', $text) ?: array();
        $ips = array();
        foreach ($lines as $line) {
            $ip = trim($line);
            if ($ip === '') {
                continue;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $ips[] = $ip;
            }
        }
        update_option(self::IP_ALLOWLIST_OPTION, array_values(array_unique($ips)), false);
    }

    public static function extract_token(WP_REST_Request $request): string {
        $authorization = trim((string) $request->get_header('authorization'));
        if ($authorization !== '' && preg_match('/^Bearer\s+(.+)$/i', $authorization, $matches)) {
            return trim($matches[1]);
        }
        $header = trim((string) $request->get_header('x-hmw-api-key'));
        return $header;
    }

    private static function ip_allowed(): bool {
        $allowlist = self::get_ip_allowlist();
        if (!$allowlist) {
            return true;
        }
        $remote = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';
        return $remote !== '' && in_array($remote, $allowlist, true);
    }

    private static function parse_utc_datetime($value): ?string {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $raw = trim((string) $value);
        try {
            $dt = new DateTimeImmutable($raw, new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            return null;
        }
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function format_db_datetime_as_iso($value): ?string {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $ts = strtotime((string) $value . ' UTC');
        return $ts === false ? null : gmdate('c', $ts);
    }

    private static function product_args(): array {
        return array(
            'page' => array('default' => 1, 'sanitize_callback' => 'absint'),
            'per_page' => array('default' => 100, 'sanitize_callback' => 'absint'),
            'include_inactive' => array('default' => false, 'sanitize_callback' => 'rest_sanitize_boolean'),
            'type' => array('default' => '', 'sanitize_callback' => 'sanitize_key'),
            'sku' => array('default' => '', 'sanitize_callback' => 'sanitize_text_field'),
            'source_product_id' => array('default' => 0, 'sanitize_callback' => 'absint'),
            'parent_product_id' => array('default' => 0, 'sanitize_callback' => 'absint'),
            'stock_status' => array('default' => '', 'sanitize_callback' => 'sanitize_key'),
            'updated_after' => array('default' => null, 'sanitize_callback' => 'sanitize_text_field'),
            'modified_after' => array('default' => null, 'sanitize_callback' => 'sanitize_text_field'),
        );
    }

    private static function format_product(array $row, array $category_map = array(), array $variations_by_parent = array()): array {
        $category_ids = array();
        if (!empty($row['category_ids'])) {
            $decoded_ids = json_decode((string) $row['category_ids'], true);
            if (is_array($decoded_ids)) {
                $category_ids = array_map('intval', $decoded_ids);
            }
        }
        $category_path = $category_ids ? HMW_Source_API::category_tree($category_ids, $category_map) : array();

        $gallery = array();
        if (!empty($row['gallery'])) {
            $decoded_gallery = json_decode((string) $row['gallery'], true);
            if (is_array($decoded_gallery)) {
                $gallery = array_values(array_map('strval', $decoded_gallery));
            }
        }

        $formatted = array(
            'source_product_id' => (int) $row['source_product_id'],
            'parent_product_id' => !empty($row['parent_product_id']) ? (int) $row['parent_product_id'] : null,
            'product_type' => (string) $row['product_type'],
            'source_status' => (string) $row['source_status'],
            'sku' => $row['sku'] !== null ? (string) $row['sku'] : null,
            'name' => (string) $row['name'],
            'short_description' => (string) ($row['short_description'] ?? ''),
            'price' => $row['price'] !== null ? (string) $row['price'] : null,
            'stock_quantity' => $row['stock_quantity'] !== null ? (float) $row['stock_quantity'] : null,
            'stock_status' => (string) $row['stock_status'],
            'manage_stock' => (bool) $row['manage_stock'],
            'image_url' => $row['image_url'] !== null ? (string) $row['image_url'] : null,
            'gallery' => $gallery,
            'product_url' => $row['product_url'] !== null ? (string) $row['product_url'] : null,
            'category_path' => $category_path,
            'source_modified_gmt' => self::format_db_datetime_as_iso($row['source_modified_gmt']),
            'is_active' => (bool) $row['is_active'],
            'last_synced_at_utc' => (string) $row['last_synced_at'],
            'updated_at_utc' => (string) $row['updated_at'],
        );

        if ((string) $row['product_type'] === 'variable') {
            $attributes = array();
            if (!empty($row['attributes'])) {
                $decoded_attrs = json_decode((string) $row['attributes'], true);
                if (is_array($decoded_attrs)) {
                    $attributes = $decoded_attrs;
                }
            }
            $formatted['attributes'] = $attributes;

            $children = $variations_by_parent[(int) $row['source_product_id']] ?? array();
            $formatted['variations'] = array_map(static function (array $child): array {
                $child_attributes = array();
                if (!empty($child['attributes'])) {
                    $decoded_child_attrs = json_decode((string) $child['attributes'], true);
                    if (is_array($decoded_child_attrs)) {
                        $child_attributes = $decoded_child_attrs;
                    }
                }
                return array(
                    'variation_id' => (int) $child['source_product_id'],
                    'attributes' => $child_attributes,
                    'price' => $child['price'] !== null ? (string) $child['price'] : null,
                    'stock_quantity' => $child['stock_quantity'] !== null ? (float) $child['stock_quantity'] : null,
                    'stock_status' => (string) ($child['stock_status'] ?? ''),
                    'sku' => $child['sku'] !== null ? (string) $child['sku'] : null,
                );
            }, $children);
        }

        return $formatted;
    }

    /**
     * وضعیت فعلی چند محصول مشخص (حداکثر ۱۰۰ شناسه والد) با همه تنوع‌ها —
     * حتی غیرفعال‌ها (با is_active). شناسه‌هایی که در مبدا نیستند در missing
     * می‌آیند تا کلاینت آن‌ها را بی‌صدا تغییر ندهد.
     */
    public static function products_batch(WP_REST_Request $request): WP_REST_Response {
        global $wpdb;
        $raw = (string) $request->get_param('ids');
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), static fn (int $i): bool => $i > 0)));
        if (!$ids || count($ids) > 100) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'invalid_ids', 'message' => 'ids باید فهرستی از ۱ تا ۱۰۰ شناسه محصول (با ویرگول) باشد.'),
            ), 400);
        }

        $table = HMW_DB::products_table();
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $parents = $wpdb->get_results($wpdb->prepare(
            "SELECT source_product_id, product_type, sku, price, stock_quantity, stock_status, is_active FROM {$table} WHERE source_product_id IN ({$placeholders}) AND parent_product_id IS NULL",
            $ids
        ), ARRAY_A);
        $parents = is_array($parents) ? $parents : array();

        $found_ids = array_map(static fn (array $r): int => (int) $r['source_product_id'], $parents);
        $variable_ids = array_map(
            static fn (array $r): int => (int) $r['source_product_id'],
            array_values(array_filter($parents, static fn (array $r): bool => (string) $r['product_type'] === 'variable'))
        );

        $children_by_parent = array();
        if ($variable_ids) {
            $child_placeholders = implode(',', array_fill(0, count($variable_ids), '%d'));
            $children = $wpdb->get_results($wpdb->prepare(
                "SELECT source_product_id, parent_product_id, sku, price, stock_quantity, stock_status, is_active FROM {$table} WHERE parent_product_id IN ({$child_placeholders}) AND product_type = 'variation' ORDER BY source_product_id ASC",
                $variable_ids
            ), ARRAY_A);
            foreach ((array) $children as $child) {
                $children_by_parent[(int) $child['parent_product_id']][] = array(
                    'variation_id' => (int) $child['source_product_id'],
                    'sku' => $child['sku'] !== null ? (string) $child['sku'] : null,
                    'price' => $child['price'] !== null ? (string) $child['price'] : null,
                    'stock_quantity' => $child['stock_quantity'] !== null ? (float) $child['stock_quantity'] : null,
                    'stock_status' => (string) ($child['stock_status'] ?? ''),
                    'is_active' => (bool) $child['is_active'],
                );
            }
        }

        $items = array();
        foreach ($parents as $row) {
            $item = self::delta_item($row);
            $item['product_type'] = (string) $row['product_type'];
            $item['variations'] = $children_by_parent[(int) $row['source_product_id']] ?? array();
            $items[] = $item;
        }

        return new WP_REST_Response(array(
            'success' => true,
            'data' => $items,
            'missing' => array_values(array_diff($ids, $found_ids)),
            'server' => array(
                'generated_at_utc' => gmdate('c'),
                'plugin_version' => HMW_VERSION,
                // پیشوند SKU مخصوص دامنه‌ی احراز‌شده‌ی همین درخواست (برای کلید مشترک قدیمی: vsp-)
                'sku_prefix' => HMW_Sites::current_sku_prefix(),
            ),
        ), 200);
    }

    public static function products_delta(WP_REST_Request $request): WP_REST_Response {
        global $wpdb;
        $table = HMW_DB::products_table();

        $updated_after = self::parse_utc_datetime($request->get_param('updated_after'));
        if ($updated_after === null) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'invalid_updated_after', 'message' => 'updated_after الزامی است و باید تاریخ معتبر ISO 8601 یا Y-m-d H:i:s باشد.'),
            ), 400);
        }

        $page = max(1, (int) $request->get_param('page'));
        $per_page = min(200, max(1, (int) $request->get_param('per_page')));
        $offset = ($page - 1) * $per_page;

        HMW_Sites::touch_sync_current(); // «آخرین سینک» سایت مشتری

        // is_active=1 عمداً اینجا فیلتر نمی‌شود: is_active خودش یکی از
        // compare_fields است، پس لحظه‌ای که محصولی در منبع غیرفعال/حذف
        // می‌شود دقیقاً همان لحظه‌ای است که باید در delta ظاهر شود (تا
        // کلاینت بتواند آن را outofstock کند) — فیلتر قبلی این رکوردها را
        // درست همان لحظه‌ای که مهم بودند، حذف می‌کرد.
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE updated_at > %s",
            $updated_after
        ));

        $changed = $wpdb->get_results($wpdb->prepare(
            "SELECT source_product_id, parent_product_id, sku, price, stock_quantity, stock_status, is_active FROM {$table} WHERE updated_at > %s ORDER BY source_product_id ASC LIMIT %d OFFSET %d",
            $updated_after,
            $per_page,
            $offset
        ), ARRAY_A);
        if (!is_array($changed)) {
            return new WP_REST_Response(array(
                'success' => false,
                'error' => array('code' => 'db_error', 'message' => 'خطا در خواندن دیتابیس.'),
            ), 500);
        }

        $items_by_id = array();
        $base_filled = array();
        $needed_parent_ids = array();

        foreach ($changed as $row) {
            $parent_id = !empty($row['parent_product_id']) ? (int) $row['parent_product_id'] : null;

            if ($parent_id === null) {
                $sid = (int) $row['source_product_id'];
                $items_by_id[$sid] = array_merge(
                    $items_by_id[$sid] ?? array(),
                    self::delta_item($row)
                );
                $base_filled[$sid] = true;
                continue;
            }

            if (!isset($items_by_id[$parent_id])) {
                $items_by_id[$parent_id] = array(
                    'source_product_id' => $parent_id,
                    'sku' => null,
                    'price' => null,
                    'stock_quantity' => null,
                    'stock_status' => null,
                    'is_active' => null,
                    'variations' => array(),
                );
            }
            $items_by_id[$parent_id]['variations'][] = array(
                'variation_id' => (int) $row['source_product_id'],
                'sku' => $row['sku'] !== null ? (string) $row['sku'] : null,
                'price' => $row['price'] !== null ? (string) $row['price'] : null,
                'stock_quantity' => $row['stock_quantity'] !== null ? (float) $row['stock_quantity'] : null,
                'stock_status' => (string) ($row['stock_status'] ?? ''),
                'is_active' => (bool) $row['is_active'],
            );
            if (empty($base_filled[$parent_id])) {
                $needed_parent_ids[] = $parent_id;
            }
        }

        $needed_parent_ids = array_values(array_diff(array_unique($needed_parent_ids), array_keys($base_filled)));
        if ($needed_parent_ids) {
            $placeholders = implode(',', array_fill(0, count($needed_parent_ids), '%d'));
            $parent_rows = $wpdb->get_results($wpdb->prepare(
                "SELECT source_product_id, sku, price, stock_quantity, stock_status, is_active FROM {$table} WHERE source_product_id IN ({$placeholders})",
                $needed_parent_ids
            ), ARRAY_A);
            foreach ((array) $parent_rows as $prow) {
                $pid = (int) $prow['source_product_id'];
                if (!isset($items_by_id[$pid])) {
                    continue;
                }
                $items_by_id[$pid]['sku'] = $prow['sku'] !== null ? (string) $prow['sku'] : null;
                $items_by_id[$pid]['price'] = $prow['price'] !== null ? (string) $prow['price'] : null;
                $items_by_id[$pid]['stock_quantity'] = $prow['stock_quantity'] !== null ? (float) $prow['stock_quantity'] : null;
                $items_by_id[$pid]['stock_status'] = (string) ($prow['stock_status'] ?? '');
                $items_by_id[$pid]['is_active'] = (bool) $prow['is_active'];
            }
        }

        $items = array_values($items_by_id);
        $total_pages = $total > 0 ? (int) ceil($total / $per_page) : 0;

        return new WP_REST_Response(array(
            'success' => true,
            'data' => $items,
            'pagination' => array(
                'page' => $page,
                'per_page' => $per_page,
                'total' => $total,
                'total_pages' => $total_pages,
                'has_next' => $page < $total_pages,
                'has_previous' => $page > 1 && $total > 0,
            ),
            'filters' => array(
                'updated_after' => $updated_after,
            ),
            'server' => array(
                'generated_at_utc' => gmdate('c'),
                'generated_at_tehran' => wp_date('c', time(), new DateTimeZone(HMW_TIMEZONE)),
                'plugin_version' => HMW_VERSION,
                // پیشوند SKU مخصوص دامنه‌ی احراز‌شده‌ی همین درخواست (برای کلید مشترک قدیمی: vsp-)
                'sku_prefix' => HMW_Sites::current_sku_prefix(),
            ),
        ), 200);
    }

    private static function delta_item(array $row): array {
        return array(
            'source_product_id' => (int) $row['source_product_id'],
            'sku' => $row['sku'] !== null ? (string) $row['sku'] : null,
            'price' => $row['price'] !== null ? (string) $row['price'] : null,
            'stock_quantity' => $row['stock_quantity'] !== null ? (float) $row['stock_quantity'] : null,
            'stock_status' => (string) ($row['stock_status'] ?? ''),
            'is_active' => (bool) $row['is_active'],
        );
    }
}
