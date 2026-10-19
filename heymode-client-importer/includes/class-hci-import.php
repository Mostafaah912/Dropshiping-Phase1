<?php

defined('ABSPATH') || exit;

final class HCI_Import {
    private const CAPABILITY = 'manage_woocommerce';
    public const ACTION_HOOK = 'hci_import_product';
    public const GROUP = 'hci-import';
    private const SKU_SOURCE_PREFIX = 'hmp';
    private const SKU_DEST_PREFIX = 'vsp-';
    public const SKU_PREFIX_OPTION = 'hci_sku_prefix';
    private const IMAGE_URL_META_KEY = '_hci_source_image_url';
    // این دو کلید متا برای دکمه «ریست داده‌ها» عمومی‌اند: HCI_Admin با آن‌ها
    // فقط محصولات/تصاویری را که واقعاً همین پلاگین ساخته پیدا و (در صورت
    // درخواست صریح) حذف می‌کند.
    public const SOURCE_PRODUCT_META_KEY = '_hci_source_product_id';
    public const IMAGE_META_KEY = '_hci_imported';

    // ردیفی که همین الان این درخواست پردازشش می‌کند (برای ضربان قفل).
    private static int $heartbeat_id = 0;

    // ورود محصول متغیر «همه یا هیچ» است: اگر بعد از این تعداد تلاش خودکار هنوز
    // همه‌ی تنوع‌ها ساخته نشده باشند، هرچه همین اجرا ساخته پاک می‌شود.
    private const VARIATION_ATTEMPTS = 2;
    private const CLEANUP_DONE_OPTION = 'hci_incomplete_cleanup_done';
    private const CLEANUP_RESULT_OPTION = 'hci_incomplete_cleanup_result';
    private const CLEANUP_BATCH = 25;

    /**
     * آنچه فقط همین اجرای ورود ساخته (تصویر تازه‌دانلودشده، دسته‌ی تازه‌ساخته، تنوع تازه)
     * تا در صورت شکست فقط همین‌ها پاک شود، نه چیزی که از قبل در فروشگاه بوده.
     * @var array{images:int[],terms:int[],variations:int[]}
     */
    private static array $run = array('images' => array(), 'terms' => array(), 'variations' => array());

    private static function reset_run(): void {
        self::$run = array('images' => array(), 'terms' => array(), 'variations' => array());
    }
    private const IMAGE_TIMEOUT_SECONDS = 20;

    private static function heartbeat(): void {
        if (self::$heartbeat_id > 0) {
            HCI_DB::touch_processing(self::$heartbeat_id);
        }
    }

    public static function init(): void {
        add_action(self::ACTION_HOOK, array(__CLASS__, 'process_import_action'), 10, 1);
        add_action('wp_ajax_hci_queue_import', array(__CLASS__, 'ajax_queue_import'));
        add_action('wp_ajax_hci_queue_batch_import', array(__CLASS__, 'ajax_queue_batch_import'));
        add_action('wp_ajax_hci_poll_import_status', array(__CLASS__, 'ajax_poll_import_status'));
        add_action('wp_ajax_hci_import_next', array(__CLASS__, 'ajax_import_next'));
        add_action('wp_ajax_hci_repair_variations', array(__CLASS__, 'ajax_repair_variations'));
        // محصولی که مشتری از ووکامرس پاک/Trash می‌کند از شمارش و سینک خارج می‌شود.
        add_action('wp_trash_post', array(__CLASS__, 'on_post_removed'));
        add_action('before_delete_post', array(__CLASS__, 'on_post_removed'));
        add_action('untrashed_post', array(__CLASS__, 'on_post_restored'));
        add_action('admin_init', array(__CLASS__, 'maybe_cleanup_incomplete_products'));
        add_action('admin_init', array(__CLASS__, 'maybe_normalize_stored_prices'));
        add_filter('woocommerce_price_trim_zeros', array('HCI_Pricing', 'trim_zeros'));
    }

    public static function on_post_removed($post_id): void {
        HCI_DB::mark_removed_by_dest_id((int) $post_id);
    }

    public static function on_post_restored($post_id): void {
        HCI_DB::restore_removed_by_dest_id((int) $post_id);
    }

    // =========================================================================
    // AJAX — صف‌بندی و Polling (بدون هیچ درخواست به منبع، فقط جدول ردیابی)
    // =========================================================================

    public static function ajax_queue_import(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => 'Access denied.'), 403);
        }
        check_ajax_referer('hci_queue_import');

        $source_product_id = isset($_POST['source_product_id']) ? (int) $_POST['source_product_id'] : 0;
        $source_sku = isset($_POST['source_sku']) ? sanitize_text_field(wp_unslash($_POST['source_sku'])) : '';
        $entry_json = isset($_POST['entry_json']) ? (string) wp_unslash($_POST['entry_json']) : '';

        $result = self::queue_single($source_product_id, $source_sku !== '' ? $source_sku : null, $entry_json);
        $result['success'] ? wp_send_json_success($result) : wp_send_json_error($result, 400);
    }

    public static function ajax_queue_batch_import(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => 'Access denied.'), 403);
        }
        check_ajax_referer('hci_queue_import');

        $items = json_decode(isset($_POST['items']) ? (string) wp_unslash($_POST['items']) : '', true);
        if (!is_array($items)) {
            wp_send_json_error(array('message' => 'داده نامعتبر است.'), 400);
        }

        $queued = 0;
        $skipped = array();
        foreach ($items as $item) {
            $source_product_id = (int) ($item['source_product_id'] ?? 0);
            $source_sku = !empty($item['source_sku']) ? sanitize_text_field((string) $item['source_sku']) : null;
            $entry_json = isset($item['entry']) ? wp_json_encode($item['entry']) : '';
            $result = self::queue_single($source_product_id, $source_sku, (string) $entry_json);
            if ($result['success']) {
                $queued++;
            } else {
                $skipped[] = array('source_product_id' => $source_product_id, 'message' => $result['message']);
            }
        }

        wp_send_json_success(array('queued' => $queued, 'skipped' => $skipped));
    }

    public static function ajax_poll_import_status(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => 'Access denied.'), 403);
        }
        check_ajax_referer('hci_poll_import_status');

        $ids_raw = isset($_POST['source_product_ids']) ? (string) wp_unslash($_POST['source_product_ids']) : '';
        $ids = array_map('intval', array_filter(explode(',', $ids_raw)));
        wp_send_json_success(array('statuses' => HCI_DB::get_import_statuses($ids)));
    }

    /**
     * محصول را صف‌بندی می‌کند: Snapshot ویرایش‌شده را دائمی ذخیره می‌کند (چون
     * Transient انتخاب فاز ۲ فقط ۳۰ دقیقه عمر دارد و Action Scheduler ممکن
     * است دیرتر اجرا شود) و یک Action مجزا برای همین یک محصول می‌سازد. یک
     * پیش‌بررسی سریع Duplicate اینجا انجام می‌شود تا کاربر فوراً در UI پیام
     * بگیرد؛ بررسی قطعی (شامل لایه سوم SKU مقصد واقعی) داخل خودِ Action در
     * process_import_action() دوباره انجام می‌شود چون فقط همان لحظه معتبر است.
     */
    private static function queue_single(int $source_product_id, ?string $source_sku, string $entry_json): array {
        if ($source_product_id <= 0) {
            return array('success' => false, 'message' => 'source_product_id نامعتبر است.');
        }

        $decoded = json_decode($entry_json, true);
        if (!is_array($decoded)) {
            return array('success' => false, 'message' => 'داده محصول نامعتبر است.');
        }

        $existing_row = HCI_DB::get_map_row($source_product_id);
        if ($existing_row && $existing_row['import_status'] === HCI_DB::STATUS_IMPORTED) {
            return array('success' => false, 'message' => 'این محصول قبلاً وارد فروشگاه شما شده است.', 'duplicate' => true);
        }

        // محصولی که مشتری قبلاً پاکش کرده، از صفر و با محصول تازه ساخته می‌شود.
        HCI_DB::forget_removed($source_product_id);

        // تکراری‌بودن همان لحظه رد می‌شود، نه بعد از ورود به صف.
        $duplicate_message = self::duplicate_reason($source_product_id, $source_sku ?? ($decoded['sku'] ?? null));
        if ($duplicate_message !== null) {
            return array('success' => false, 'message' => $duplicate_message, 'duplicate' => true);
        }

        $sanitized = self::sanitize_payload($decoded);
        $queue = HCI_DB::queue_import($source_product_id, $source_sku, (string) wp_json_encode($sanitized, JSON_UNESCAPED_UNICODE));
        if (!$queue['success']) {
            return array('success' => false, 'message' => $queue['message'] ?? 'خطا در صف‌بندی.');
        }

        if (!function_exists('as_schedule_single_action')) {
            return array('success' => false, 'message' => 'Action Scheduler در دسترس نیست — مطمئن شوید ووکامرس فعال است.');
        }
        as_schedule_single_action(time(), self::ACTION_HOOK, array('source_product_id' => $source_product_id), self::GROUP);

        return array('success' => true, 'message' => 'صف‌بندی شد.');
    }

    private static function sanitize_stock_status($value): ?string {
        $value = is_string($value) ? sanitize_key($value) : '';
        return in_array($value, array('instock', 'outofstock', 'onbackorder'), true) ? $value : null;
    }

    private static function sanitize_payload(array $decoded): array {
        $variations = array();
        foreach ((array) ($decoded['variations'] ?? array()) as $v) {
            $attrs = array();
            foreach ((array) ($v['attributes'] ?? array()) as $a) {
                $name = sanitize_text_field((string) ($a['name'] ?? ''));
                $option = sanitize_text_field((string) ($a['option'] ?? ''));
                if ($name === '' || $option === '') {
                    continue;
                }
                $attrs[] = array('name' => $name, 'option' => $option);
            }
            $variations[] = array(
                'variation_id' => (int) ($v['variation_id'] ?? 0),
                'attributes' => $attrs,
                'price' => HCI_Pricing::normalize_raw_price($v['price'] ?? null),
                'stock_quantity' => isset($v['stock_quantity']) && $v['stock_quantity'] !== null && $v['stock_quantity'] !== '' ? (float) $v['stock_quantity'] : null,
                'stock_status' => self::sanitize_stock_status($v['stock_status'] ?? null),
                'sku' => !empty($v['sku']) ? sanitize_text_field((string) $v['sku']) : null,
            );
        }

        $product_type = ($decoded['product_type'] ?? '') === 'variable' ? 'variable' : 'simple';

        return array(
            'name' => sanitize_text_field((string) ($decoded['name'] ?? '')),
            'short_description' => HCI_UI::clean_html((string) ($decoded['short_description'] ?? '')),
            'featured_image' => !empty($decoded['featured_image']) ? esc_url_raw((string) $decoded['featured_image']) : null,
            'images' => array_values(array_filter(array_map(
                static fn ($u): string => esc_url_raw((string) $u),
                (array) ($decoded['images'] ?? array())
            ))),
            'category_path' => array_values(array_filter(array_map(
                static function ($node): ?array {
                    $name = sanitize_text_field((string) ($node['name'] ?? ''));
                    if ($name === '') {
                        return null;
                    }
                    return array(
                        'id' => (int) ($node['id'] ?? 0),
                        'name' => $name,
                        'slug' => sanitize_title((string) ($node['slug'] ?? '')),
                        'parent_id' => isset($node['parent_id']) && $node['parent_id'] !== null ? (int) $node['parent_id'] : null,
                    );
                },
                (array) ($decoded['category_path'] ?? array())
            ))),
            'product_type' => $product_type,
            'sku' => !empty($decoded['sku']) ? sanitize_text_field((string) $decoded['sku']) : null,
            'price' => HCI_Pricing::normalize_raw_price($decoded['price'] ?? null),
            'stock_quantity' => isset($decoded['stock_quantity']) && $decoded['stock_quantity'] !== null && $decoded['stock_quantity'] !== '' ? (float) $decoded['stock_quantity'] : null,
            'stock_status' => self::sanitize_stock_status($decoded['stock_status'] ?? null),
            'variations' => $variations,
        );
    }

    // =========================================================================
    // منطق قابل‌تست به‌تنهایی (بدون نیاز به WooCommerce واقعی)
    // =========================================================================

    /**
     * فقط پیشوند اول hmp به vsp تبدیل می‌شود؛ بقیه رشته و SKUهای بدون این
     * پیشوند دست‌نخورده می‌مانند. hmp-12345 → vsp-12345.
     */
    public static function transform_sku(?string $sku): ?string {
        if ($sku === null || $sku === '') {
            return null;
        }
        if (stripos($sku, self::SKU_SOURCE_PREFIX) === 0) {
            return rtrim(self::dest_sku_prefix(), '-') . substr($sku, strlen(self::SKU_SOURCE_PREFIX));
        }
        return $sku;
    }

    /**
     * پیشوند SKU این سایت. مبدا آن را بر اساس دامنه‌ی احراز‌شده در هر پاسخ می‌فرستد و اینجا نگه داشته می‌شود؛
     * اگر هنوز نرسیده یا مبدا قدیمی است، همان پیش‌فرض قبلی (vsp-). فقط ورودهای بعدی را اثر می‌گذارد.
     */
    public static function dest_sku_prefix(): string {
        $stored = (string) get_option(self::SKU_PREFIX_OPTION, '');
        return self::valid_sku_prefix($stored) ? $stored : self::SKU_DEST_PREFIX;
    }

    public static function valid_sku_prefix(string $prefix): bool {
        return (bool) preg_match('/^[A-Za-z0-9-]{2,11}$/', $prefix) && substr($prefix, -1) === '-' && rtrim($prefix, '-') !== '';
    }

    /**
     * سه لایه: (۱) رکورد 'imported' دیگری با همین source_product_id،
     * (۲) رکورد 'imported' دیگری با همین source_sku، (۳) یک محصول واقعی در
     * ووکامرس مقصد که همین SKU تبدیل‌شده را دارد ولی خودِ محصولِ در حال
     * Retry ما نیست (wc_get_product_id_by_sku). در صورت تشخیص، پیام‌دار
     * برمی‌گرداند؛ اگر Duplicate نبود null.
     */
    public static function check_duplicate(int $current_row_id, int $source_product_id, ?string $source_sku, ?string $dest_sku, int $existing_dest_id): ?string {
        $other = HCI_DB::find_other_imported_row($current_row_id, $source_product_id, $source_sku);
        if ($other) {
            return 'این محصول قبلاً وارد فروشگاه شما شده است.';
        }

        if ($dest_sku !== null && function_exists('wc_get_product_id_by_sku')) {
            $external_id = (int) wc_get_product_id_by_sku($dest_sku);
            if ($external_id > 0 && $external_id !== $existing_dest_id) {
                return 'محصولی با همین کد از قبل در فروشگاه شما هست و با این محصول یکی نیست.';
            }
        }

        return null;
    }

    /**
     * پیش‌بررسی تکراری‌بودن برای صفحه بازبینی و صف‌بندی (همان سه لایه
     * check_duplicate). null یعنی تکراری نیست. ردیف خودِ محصول (تلاش مجدد
     * ناقص/خطادار) تکراری حساب نمی‌شود.
     */
    public static function duplicate_reason(int $source_product_id, ?string $source_sku): ?string {
        $row = HCI_DB::get_map_row($source_product_id);
        $dest_sku = self::transform_sku($source_sku);
        return self::check_duplicate(
            (int) ($row['id'] ?? 0),
            $source_product_id,
            $source_sku,
            $dest_sku,
            !empty($row['dest_product_id']) ? (int) $row['dest_product_id'] : 0
        );
    }

    /**
     * آیا اصلاً دسته‌بندی‌های هی‌مد باید در مقصد ساخته/اعمال شوند؟ تنظیم
     * جدید کارمند: پیش‌فرض بله (رفتار قبلی حفظ شده). «خیر» یعنی هیچ Term‌ای
     * ساخته/جست‌وجو نمی‌شود و محصول دسته پیش‌فرض ووکامرس را می‌گیرد.
     */
    public static function should_apply_categories(): bool {
        // '0' (یا مقدار خالیِ نسخه‌های قبلی) = خاموش؛ گزینه‌ی ساخته‌نشده = روشن.
        return !in_array((string) get_option('hci_apply_categories', '1'), array('0', ''), true);
    }

    /**
     * سلسله‌مراتب را از روی ارجاع صریح parent_id هر Node می‌سازد (نه با
     * فرض این‌که آیتم i همیشه والدِ آیتم i+1 است). رگرسیون قبلی («فقط دسته
     * آخر ساخته می‌شود») از همین فرض ترتیبی می‌آمد: وقتی category_path
     * منبع بیش از یک شاخه دارد (محصول در چند دسته هم‌زمان)، آرایه‌ی مسطح
     * چند شاخه را پشت‌سرهم می‌چیند و زنجیره‌ی ترتیبیِ قدیم آن‌ها را به‌اشتباه
     * زیر هم (نه زیر Parent واقعی‌شان) می‌ساخت. اینجا با یک map از
     * source_id → dest_term_id، هر Node دقیقاً زیر همان Parentی ساخته
     * می‌شود که واقعاً در مبدا داشته.
     *
     * تطبیق دسته موجود «نام دقیق + Parent» است (find_category_term با get_terms؛
     * term_exists برای ریشه قید Parent را نادیده می‌گیرد). Slug فقط برای Termهای *جدید* استفاده می‌شود (همان‌طور که در
     * مبدا ذخیره شده)؛ اگر مبدا Slug نداد (نسخه قدیمی‌تر heymode-wholesale)
     * یا در مقصد قبلاً گرفته شده باشد، وردپرس خودش از روی نام یک Slug
     * یکتا می‌سازد — نیازی به منطق اضافه اینجا نیست.
     *
     * @param array $category_path آرایه‌ی ریشه→برگ از {id, name, slug, parent_id}
     */
    public static function resolve_category_hierarchy(array $category_path): array {
        return self::resolve_category_hierarchy_checked($category_path)['ids'];
    }

    /**
     * مثل resolve_category_hierarchy ولی خطا را هم برمی‌گرداند: اگر ساخت یک
     * دسته شکست بخورد، فرزندانش هرگز زیر والد اشتباه (ریشه/والد بالاتر) ساخته
     * نمی‌شوند و محصول به هیچ دسته‌ای (مثلاً دسته‌ی والد) داده نمی‌شود.
     *
     * @return array{ids:int[],error:?string}
     */
    public static function resolve_category_hierarchy_checked(array $category_path): array {
        $dest_term_id_by_source_id = array();
        $leaf_term_id = 0;
        $failed_names = array();
        $failed_source_ids = array();

        foreach ($category_path as $node) {
            $name = trim((string) ($node['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $source_id = (int) ($node['id'] ?? 0);
            $source_parent_id = isset($node['parent_id']) ? (int) $node['parent_id'] : 0;

            if ($source_parent_id > 0 && !isset($dest_term_id_by_source_id[$source_parent_id])) {
                // والدِ این دسته ساخته/پیدا نشد؛ به‌جای ساختن زیر ریشه، رد می‌شود.
                $failed_names[] = $name;
                if ($source_id > 0) {
                    $failed_source_ids[$source_id] = true;
                }
                continue;
            }
            $dest_parent_id = $source_parent_id > 0 ? $dest_term_id_by_source_id[$source_parent_id] : 0;

            $term_id = self::find_category_term($name, $dest_parent_id);
            if ($term_id <= 0) {
                $insert_args = array('parent' => $dest_parent_id);
                $slug = trim((string) ($node['slug'] ?? ''));
                if ($slug !== '') {
                    $insert_args['slug'] = $slug;
                }
                $inserted = wp_insert_term($name, 'product_cat', $insert_args);
                if (is_wp_error($inserted)) {
                    $failed_names[] = $name;
                    if ($source_id > 0) {
                        $failed_source_ids[$source_id] = true;
                    }
                    continue;
                }
                $term_id = (int) $inserted['term_id'];
                self::$run['terms'][] = $term_id;
            }

            if ($source_id > 0) {
                $dest_term_id_by_source_id[$source_id] = $term_id;
            }
            $leaf_term_id = $term_id;
        }

        if ($failed_names) {
            return array(
                'ids' => array(),
                'error' => 'ساخت دسته‌بندی «' . implode('، ', array_slice($failed_names, 0, 3)) . '» ناموفق بود؛ محصول بدون دسته‌بندی ماند. دوباره تلاش کنید.',
            );
        }
        return array('ids' => $leaf_term_id > 0 ? array($leaf_term_id) : array(), 'error' => null);
    }

    /**
     * تطبیق واقعی «نام دقیق + Parent» (term_exists برای ریشه قید Parent را
     * نادیده می‌گیرد و اول با Slug می‌گردد؛ پس استفاده نمی‌شود).
     */
    private static function find_category_term(string $name, int $parent_id): int {
        $found = get_terms(array(
            'taxonomy' => 'product_cat',
            'hide_empty' => false,
            'parent' => $parent_id,
            'name' => $name,
            'number' => 1,
            'fields' => 'ids',
        ));
        if (is_wp_error($found) || !is_array($found) || empty($found)) {
            return 0;
        }
        return (int) $found[0];
    }

    /**
     * @return string[]
     */
    public static function media_include_paths(): array {
        return array(
            ABSPATH . 'wp-admin/includes/file.php',
            ABSPATH . 'wp-admin/includes/image.php',
            ABSPATH . 'wp-admin/includes/media.php',
        );
    }

    /**
     * در Action Scheduler / WP-Cron توابع رسانه‌ی بخش مدیریت بارگذاری نیستند و
     * media_sideload_image بی‌صدا شکست می‌خورد؛ صریحاً بارگذاری‌شان می‌کنیم.
     */
    private static function load_media_functions(): void {
        if (function_exists('media_sideload_image')) {
            return;
        }
        foreach (self::media_include_paths() as $path) {
            if (file_exists($path)) {
                require_once $path;
            }
        }
    }

    /**
     * دانلود تصویر را با یک URL بین کل Batch (نه فقط یک محصول) دور می‌زند:
     * قبل از دانلود، به‌ازای همین URL در Meta پیوست‌ها جستجو می‌کند. چون هر
     * محصول به‌صورت یک Action Scheduler مجزا (یک درخواست PHP جدا) پردازش
     * می‌شود، این Dedup باید از طریق دیتابیس واقعی باشد، نه یک متغیر حافظه.
     */
    public static function get_or_sideload_image(string $url): int {
        $existing = get_posts(array(
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'meta_key' => self::IMAGE_URL_META_KEY,
            'meta_value' => $url,
            'posts_per_page' => 1,
            'fields' => 'ids',
        ));
        if (!empty($existing[0])) {
            return (int) $existing[0];
        }

        self::load_media_functions();
        if (!function_exists('media_sideload_image')) {
            return 0;
        }
        // دانلود تصویر نباید تا ۳۰۰ ثانیه (پیش‌فرض وردپرس) معطل بماند.
        $timeout_filter = static fn ($timeout): int => self::IMAGE_TIMEOUT_SECONDS;
        add_filter('http_request_timeout', $timeout_filter);
        try {
            $attachment_id = media_sideload_image($url, 0, null, 'id');
        } finally {
            remove_filter('http_request_timeout', $timeout_filter);
        }
        self::heartbeat();
        if (is_wp_error($attachment_id) || !$attachment_id) {
            return 0;
        }
        update_post_meta((int) $attachment_id, self::IMAGE_URL_META_KEY, $url);
        // برای دکمه «ریست داده‌ها»: علامت‌گذاری صریح که این پیوست را خودِ
        // پلاگین دانلود کرده — تا گزینه اختیاری حذف محصولات/تصاویر فقط
        // همین‌ها را پاک کند، نه تصویری که کارمند دستی در رسانه آپلود کرده.
        update_post_meta((int) $attachment_id, self::IMAGE_META_KEY, 1);
        self::$run['images'][] = (int) $attachment_id;
        return (int) $attachment_id;
    }

    // =========================================================================
    // پردازشِ خودِ Action Scheduler — یک محصول در هر Action
    // =========================================================================

    /**
     * هدف Action Scheduler (مسیر پشتیبان — برای وقتی کاربر صفحه بازبینی را
     * بسته و کارگر مرورگر (ajax_import_next) دیگر در حال اجرا نیست). قبل از
     * پردازش، همان Claim اتمیک مسیر AJAX را هم رعایت می‌کند تا اگر آن مسیر
     * از قبل همین محصول را برده و پردازش کرده، اینجا دوباره ساخته نشود.
     */
    public static function process_import_action(int $source_product_id): void {
        HCI_DB::release_stale_locks();
        $claim = HCI_DB::claim_specific($source_product_id);
        if ($claim === null) {
            return; // یا وجود ندارد، یا کس دیگری (مسیر AJAX) از قبل برده/تمام کرده
        }
        self::process_claimed_row($source_product_id);
    }

    /**
     * «ترمیم تنوع‌ها»: فقط تنوع‌های ناقص یک محصول Variable که قبلاً وارد شده
     * دوباره ساخته می‌شود؛ والد و تنوع‌های سالم دست‌نخورده می‌مانند.
     */
    public static function repair_variations(int $source_product_id): array {
        $broken_ids = array_map(static fn (array $r): int => (int) $r['source_product_id'], HCI_DB::get_broken_variable_rows());
        if (!in_array($source_product_id, $broken_ids, true)) {
            return array('success' => false, 'message' => 'این محصول نیازی به ترمیم ندارد.');
        }
        if (!HCI_DB::requeue_for_repair($source_product_id)) {
            return array('success' => false, 'message' => 'این محصول همین الان در حال وارد شدن است.');
        }
        return array('success' => true, 'message' => 'ترمیم شروع شد.');
    }

    public static function ajax_repair_variations(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => 'اجازه دسترسی ندارید.'), 403);
        }
        check_ajax_referer('hci_repair_variations');
        $result = self::repair_variations(isset($_POST['source_product_id']) ? (int) $_POST['source_product_id'] : 0);
        $result['success'] ? wp_send_json_success($result) : wp_send_json_error($result, 400);
    }

    /**
     * برای کارگر سمت مرورگر: قفل‌های قدیمی (>۵ دقیقه) را آزاد می‌کند، یک
     * ردیف queued را اتمیک Claim می‌کند و بلافاصله همان‌جا (Synchronous)
     * پردازش می‌کند — نه در پس‌زمینه — تا JS بلافاصله نتیجه را برای همان
     * ردیف نشان دهد. اگر چیزی برای Claim نبود، done=true برمی‌گرداند.
     */
    public static function ajax_import_next(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => 'Access denied.'), 403);
        }
        check_ajax_referer('hci_import_next');

        HCI_DB::release_stale_locks();
        $claim = HCI_DB::claim_next_queued();
        if ($claim === null) {
            wp_send_json_success(array('done' => true));
        }

        $result = self::process_claimed_row($claim['source_product_id']);
        wp_send_json_success(array(
            'done' => false,
            'source_product_id' => $claim['source_product_id'],
            'import_status' => $result['import_status'],
            'error_message' => $result['error_message'],
            'brand_removed' => (int) ($result['brand_removed'] ?? 0),
        ));
    }

    /**
     * هسته پردازش واقعی یک ردیف که همین الان با موفقیت Claim شده (وضعیت
     * از قبل processing است) — هر دو مسیر (Action Scheduler و AJAX
     * کارگر مرورگر) دقیقاً همین یک تابع را صدا می‌زنند تا منطق ساخت
     * محصول یک‌جا و بدون تکرار بماند. هر مرحله زمان‌گیری و در لاگ خطای
     * وردپرس ثبت می‌شود (برای ریشه‌یابی کندی/خطای واقعی صف).
     */
    private static function process_claimed_row(int $source_product_id): array {
        $previous = self::$heartbeat_id;
        self::$heartbeat_id = $source_product_id;
        try {
            return HCI_Manual::silently(static fn () => self::process_claimed_row_inner($source_product_id));
        } finally {
            self::$heartbeat_id = $previous;
        }
    }

    private static function process_claimed_row_inner(int $source_product_id): array {
        $t0 = microtime(true);
        self::reset_run();
        self::log_step($source_product_id, 'claimed', $t0, $t0);

        $row = HCI_DB::get_map_row($source_product_id);
        if (!$row) {
            return array('import_status' => HCI_DB::STATUS_ERROR, 'error_message' => 'ردیف ردیابی پیدا نشد.');
        }

        $payload = json_decode((string) ($row['import_payload'] ?? ''), true);
        if (!is_array($payload)) {
            $result = array(
                'import_status' => HCI_DB::STATUS_ERROR,
                'error_message' => 'اطلاعات این محصول برای وارد شدن در دسترس نیست. دوباره آن را از فهرست محصولات انتخاب کنید.',
            );
            HCI_DB::save_import_result($source_product_id, $result);
            return $result;
        }

        $product_type = ($payload['product_type'] ?? '') === 'variable' ? 'variable' : 'simple';
        $dest_sku = self::transform_sku($payload['sku'] ?? ($row['source_sku'] ?? null));
        $existing_dest_id = !empty($row['dest_product_id']) ? (int) $row['dest_product_id'] : 0;

        $t_dup = microtime(true);
        $duplicate_message = self::check_duplicate((int) $row['id'], $source_product_id, $row['source_sku'] ?? null, $dest_sku, $existing_dest_id);
        self::log_step($source_product_id, 'duplicate_check', $t_dup, $t0);
        if ($duplicate_message !== null) {
            $result = array('import_status' => HCI_DB::STATUS_DUPLICATE, 'error_message' => $duplicate_message);
            HCI_DB::save_import_result($source_product_id, $result);
            return $result;
        }

        // قیمت/موجودی/تنوع‌ها همین الان تازه از مبدا گرفته می‌شود (نه از
        // اسنپ‌شات مرورگر که ممکن است ساعت‌ها قدیمی باشد)؛ نام/توضیح/تصاویر/
        // دسته از ویرایش کارمند می‌ماند.
        $fresh = self::refresh_payload_from_source($payload, $source_product_id);
        if (isset($fresh['error_message'])) {
            $result = array('import_status' => HCI_DB::STATUS_ERROR, 'error_message' => $fresh['error_message']);
            HCI_DB::save_import_result($source_product_id, $result);
            return $result;
        }
        $payload = $fresh['payload'];
        self::heartbeat();

        $is_new_parent = false;
        $created_parent_id = 0;
        $brand_removed = 0;
        try {
            $product = $existing_dest_id > 0 ? wc_get_product($existing_dest_id) : false;
            $is_new_parent = !$product;
            if (!$product) {
                $product = ($product_type === 'variable') ? new WC_Product_Variable() : new WC_Product_Simple();
            }

            // Draft تا وقتی همه‌چیز (خصوصاً تصاویر) واقعاً موفق شود — طبق
            // خواسته، هیچ‌وقت مستقیم منتشر نمی‌شود.
            $product->set_status('draft');
            $product->set_name((string) ($payload['name'] ?? ''));
            // آخرین مرحله‌ی قبل از ذخیره: خط‌هایی از توضیح کوتاه که نام برند دارند حذف می‌شوند (حتی اگر کارمند خودش نوشته باشد).
            $brand = HCI_Brand_Filter::filter(HCI_UI::clean_html((string) ($payload['short_description'] ?? '')));
            $product->set_short_description($brand['html']);
            $brand_removed = count($brand['removed']);
            if ($brand_removed > 0) {
                HCI_Log::add('brand_removed_from_short_description', array('source_product_id' => $source_product_id, 'lines' => $brand['removed']));
            }
            if (HCI_Brand_Filter::contains_brand((string) ($payload['name'] ?? ''))) {
                HCI_Log::add('brand_term_in_name', array('source_product_id' => $source_product_id, 'note' => 'نام محصول دست‌نخورده ماند'));
            }

            $t_cat = microtime(true);
            $category_error = null;
            if (self::should_apply_categories()) {
                $resolved = self::resolve_category_hierarchy_checked((array) ($payload['category_path'] ?? array()));
                $category_error = $resolved['error'];
                if ($resolved['ids']) {
                    $product->set_category_ids($resolved['ids']);
                }
            }
            self::heartbeat();
            // اگر تنظیم «خیر» باشد، set_category_ids() اصلاً صدا زده نمی‌شود —
            // محصول همان دسته پیش‌فرض ووکامرس (Uncategorized) را می‌گیرد.
            self::log_step($source_product_id, 'categories', $t_cat, $t0);

            $t_img = microtime(true);
            $image_error = self::apply_images($product, $payload);
            self::log_step($source_product_id, 'images', $t_img, $t0);

            $t_save = microtime(true);
            $simple_price_missing = false;
            $parent_id = ($product_type === 'variable')
                ? self::save_variable_product($product, $payload, $dest_sku)
                : self::save_simple_product($product, $payload, $dest_sku, $simple_price_missing);
            self::log_step($source_product_id, 'save', $t_save, $t0);
            self::heartbeat();
            if ($is_new_parent) {
                $created_parent_id = $parent_id;
            }

            // برای دکمه «ریست داده‌ها»: محصولی که این پلاگین می‌سازد (حتی اگر
            // بعداً Partial/Error بماند) باید همیشه قابل شناسایی باشد تا
            // گزینه اختیاری «حذف محصولات ساخته‌شده توسط این پلاگین» فقط
            // همین‌ها را پاک کند، نه هیچ محصول دیگری.
            update_post_meta($parent_id, '_hci_source_product_id', $source_product_id);

            // تنوع‌ها (Variation) عمداً *قبل* از هر بازگشت زودهنگام ساخته
            // می‌شوند: قبلاً اگر دانلود یک تصویر شکست می‌خورد، تابع همین‌جا
            // برمی‌گشت و هیچ Variationای ساخته نمی‌شد (والد Variable بدون تنوع
            // و «ناموجود» می‌ماند).
            $variation_problem = null;
            if ($product_type === 'variable') {
                $t_var = microtime(true);
                $summary = self::build_variations($parent_id, $source_product_id, $payload, $dest_sku);
                if ($is_new_parent && self::variations_incomplete($summary)) {
                    // همه یا هیچ: محصول تازه‌ساخته‌شده با تنوع ناقص در فروشگاه نمی‌ماند.
                    return self::roll_back_new_product($parent_id, $source_product_id, self::incomplete_variations_message($summary), $summary);
                }
                self::refresh_variable_parent($parent_id, $summary['ids']);
                self::log_step($source_product_id, 'variations', $t_var, $t0);
                $variation_problem = self::variation_problem_message($summary);
            }

            $price_problem = $simple_price_missing ? 'قیمت این محصول در هی‌مد مشخص نیست؛ بعد از تعیین قیمت در هی‌مد دوباره تلاش کنید.' : null;
            $problem = trim(implode(' ', array_filter(array($price_problem, $category_error, $image_error, $variation_problem))));
            if ($problem !== '') {
                $result = array(
                    'dest_product_id' => $parent_id,
                    'dest_sku' => $dest_sku,
                    'import_status' => HCI_DB::STATUS_PARTIAL,
                    'error_message' => $problem,
                );
                HCI_DB::save_import_result($source_product_id, $result);
                $result['brand_removed'] = $brand_removed;
                return $result;
            }

            $final_status = HCI_Pricing::get_default_post_status();
            $product = wc_get_product($parent_id);
            $product->set_status($final_status);
            $product->save();

            $result = array(
                'dest_product_id' => $parent_id,
                'dest_sku' => $dest_sku,
                'import_status' => HCI_DB::STATUS_IMPORTED,
                'error_message' => null,
            );
            HCI_DB::save_import_result($source_product_id, $result);
            $result['brand_removed'] = $brand_removed;
            self::log_step($source_product_id, 'done', microtime(true), $t0);
            return $result;
        } catch (Throwable $e) {
            HCI_Log::add('import_exception', array(
                'source_product_id' => $source_product_id,
                'class' => get_class($e),
                'code' => method_exists($e, 'getErrorCode') ? $e->getErrorCode() : $e->getCode(),
                'message' => $e->getMessage(),
                'file' => basename($e->getFile()) . ':' . $e->getLine(),
            ));
            $generic = 'ورود این محصول با مشکل روبه‌رو شد. دوباره تلاش کنید و اگر تکرار شد با پشتیبانی هی‌مد تماس بگیرید.';
            if ($product_type === 'variable' && $created_parent_id > 0) {
                return self::roll_back_new_product($created_parent_id, $source_product_id, $generic, null);
            }
            $result = array('import_status' => HCI_DB::STATUS_ERROR, 'error_message' => $generic);
            HCI_DB::save_import_result($source_product_id, $result);
            return $result;
        }
    }

    // =========================================================================
    // همه یا هیچ: برگرداندن محصول متغیرِ ناقص
    // =========================================================================

    /** @param array<string,mixed> $payload */
    private static function build_variations(int $parent_id, int $source_product_id, array $payload, ?string $parent_dest_sku): array {
        $variations = (array) ($payload['variations'] ?? array());
        $no_sku = array();
        $attempt = 0;
        do {
            $attempt++;
            $summary = self::save_variations($parent_id, $source_product_id, $variations, $parent_dest_sku, $no_sku);
            foreach ($summary['sku_failed_ids'] as $variation_id) {
                $no_sku[(int) $variation_id] = true; // کد تکراری مانع نشود؛ تنوع بدون کد ساخته می‌شود.
            }
            $retry = $summary['failed'] > 0 && $attempt < self::VARIATION_ATTEMPTS;
            if ($retry) {
                HCI_Log::add('variation_retry', array('source_product_id' => $source_product_id, 'attempt' => $attempt, 'failed' => $summary['failed']));
            }
        } while ($retry);
        $summary['attempts'] = $attempt;
        return $summary;
    }

    private static function variations_incomplete(array $summary): bool {
        return $summary['total'] === 0 || count($summary['ids']) < $summary['total'] || $summary['failed'] > 0 || $summary['no_price'] > 0;
    }

    private static function incomplete_variations_message(array $summary): string {
        if ($summary['no_price'] > 0) {
            return 'قیمت بعضی تنوع‌های این محصول در هی‌مد مشخص نیست؛ برای همین محصول به فروشگاه شما اضافه نشد.';
        }
        if ($summary['total'] === 0) {
            return 'برای این محصول در هی‌مد هیچ تنوعی پیدا نشد؛ برای همین به فروشگاه شما اضافه نشد.';
        }
        return 'بعضی تنوع‌های این محصول ساخته نشد؛ برای همین محصول به فروشگاه شما اضافه نشد. دوباره تلاش کنید.';
    }

    /**
     * فقط چیزی را پاک می‌کند که همین اجرا ساخته: محصول والد و تنوع‌هایش، تصویرهای تازه‌دانلودشده
     * که جای دیگری استفاده نمی‌شوند، و دسته‌های تازه‌ساخته که محصول دیگری ندارند. ردیف محصول در
     * فهرست پلاگین با وضعیت «ناقص» می‌ماند (و شناسه‌ی محصول پاک‌شده از آن برداشته می‌شود).
     */
    private static function roll_back_new_product(int $parent_id, int $source_product_id, string $message, ?array $summary): array {
        $counts = self::delete_created_artifacts($parent_id, $source_product_id);
        HCI_Log::add('variable_import_rolled_back', array(
            'source_product_id' => $source_product_id,
            'deleted' => $counts,
            'summary' => $summary === null ? null : array(
                'total' => $summary['total'], 'created_or_kept' => count($summary['ids']), 'failed' => $summary['failed'],
                'no_price' => $summary['no_price'], 'attempts' => $summary['attempts'] ?? 1,
            ),
        ));
        $result = array(
            'dest_product_id' => null,
            'dest_sku' => null,
            'import_status' => HCI_DB::STATUS_PARTIAL,
            'error_message' => $message,
        );
        HCI_DB::save_import_result($source_product_id, $result);
        return $result;
    }

    /** @return array{variations:int,images:int,terms:int} */
    private static function delete_created_artifacts(int $parent_id, int $source_product_id): array {
        $counts = array('variations' => 0, 'images' => 0, 'terms' => 0);

        $variation_ids = array_map('intval', self::$run['variations']);
        foreach (HCI_DB::get_variation_rows($source_product_id) as $row) {
            if (!empty($row['dest_variation_id'])) {
                $variation_ids[] = (int) $row['dest_variation_id'];
            }
        }
        $variation_ids = array_values(array_unique(array_filter($variation_ids)));

        // اول ردیف تنوع‌ها: وگرنه هوک حذف، آن‌ها را «حذف‌شده توسط مشتری» ثبت می‌کرد.
        HCI_DB::delete_variation_rows($source_product_id);
        foreach ($variation_ids as $variation_id) {
            if (wp_delete_post($variation_id, true)) {
                $counts['variations']++;
            }
        }
        wp_delete_post($parent_id, true);

        foreach (array_values(array_unique(self::$run['images'])) as $image_id) {
            if (!self::attachment_in_use((int) $image_id) && wp_delete_attachment((int) $image_id, true)) {
                $counts['images']++;
            }
        }
        foreach (array_reverse(array_values(array_unique(self::$run['terms']))) as $term_id) {
            if (!self::category_in_use((int) $term_id) && !is_wp_error(wp_delete_term((int) $term_id, 'product_cat'))) {
                $counts['terms']++;
            }
        }
        return $counts;
    }

    /** آیا هنوز محصول (یا تنوعی) این تصویر را به‌عنوان تصویر اصلی یا گالری دارد؟ */
    public static function attachment_in_use(int $attachment_id): bool {
        $candidates = (array) get_posts(array(
            'post_type' => array('product', 'product_variation'),
            'post_status' => 'any',
            'fields' => 'ids',
            'posts_per_page' => -1,
            'meta_query' => array(
                'relation' => 'OR',
                array('key' => '_thumbnail_id', 'value' => $attachment_id),
                array('key' => '_product_image_gallery', 'value' => (string) $attachment_id, 'compare' => 'LIKE'),
            ),
        ));
        foreach ($candidates as $post_id) {
            $item = wc_get_product((int) $post_id);
            if (!$item) {
                continue;
            }
            if ((int) $item->get_image_id() === $attachment_id || in_array($attachment_id, array_map('intval', (array) $item->get_gallery_image_ids()), true)) {
                return true;
            }
        }
        return false;
    }

    private static function category_in_use(int $term_id): bool {
        if (function_exists('get_objects_in_term')) {
            $objects = get_objects_in_term(array($term_id), 'product_cat');
            if (!is_wp_error($objects) && !empty($objects)) {
                return true;
            }
        }
        $children = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => false, 'parent' => $term_id, 'fields' => 'ids', 'number' => 1));
        return is_array($children) && !empty($children);
    }

    // =========================================================================
    // اصلاح یک‌باره‌ی قیمت‌های ذخیره‌شده با اعشار زائد («449991.0000»)
    // =========================================================================

    private const PRICE_FIX_DONE_OPTION = 'hci_price_normalize_done';

    public static function maybe_normalize_stored_prices(): void {
        if ((string) get_option(self::PRICE_FIX_DONE_OPTION, '') === '1' || !function_exists('wc_get_product')) {
            return;
        }
        $result = self::normalize_stored_prices(100);
        if ($result['remaining'] === 0) {
            update_option(self::PRICE_FIX_DONE_OPTION, '1', false);
        }
    }

    /**
     * فقط مقدار regular_price و price محصولات/تنوع‌های واردشده را نرمال می‌کند (عدد یکسان، قالب تمیز)؛
     * هیچ چیز دیگری لمس نمی‌شود (نه قیمت تخفیفی، نه موجودی، نه وضعیت).
     *
     * @return array{fixed:int,remaining:int}
     */
    public static function normalize_stored_prices(int $limit): array {
        $fixed = 0;
        $remaining = 0;
        $parents = HCI_DB::get_imported_parent_rows();
        $parent_ids = array_map(static fn (array $r): int => (int) $r['source_product_id'], $parents);
        $variation_rows = $parent_ids ? HCI_DB::get_imported_variation_rows_for_parents($parent_ids) : array();
        $dest_ids = array();
        foreach ($parents as $row) {
            if (!empty($row['dest_product_id'])) {
                $dest_ids[(int) $row['dest_product_id']] = (int) $row['dest_product_id'];
            }
        }
        foreach ($variation_rows as $rows) {
            foreach ($rows as $row) {
                if (!empty($row['dest_variation_id'])) {
                    $dest_ids[(int) $row['dest_variation_id']] = (int) $row['dest_variation_id'];
                }
            }
        }
        $touched_parents = array();
        foreach ($dest_ids as $id) {
            $product = wc_get_product($id);
            if (!$product) {
                continue;
            }
            $regular = HCI_Pricing::clean_stored_price($product->get_regular_price());
            $price = HCI_Pricing::clean_stored_price($product->get_price());
            if ($regular === null && $price === null) {
                continue;
            }
            if ($fixed >= $limit) {
                $remaining++;
                continue;
            }
            if ($regular !== null) {
                $product->set_regular_price($regular);
            }
            if ($price !== null) {
                $product->set_price($price);
            }
            HCI_Manual::silently(static fn () => $product->save());
            $fixed++;
            if ($product->get_type() === 'variation') {
                $touched_parents[(int) $product->get_parent_id()] = true;
            }
        }
        foreach (array_keys($touched_parents) as $parent_id) {
            if (class_exists('WC_Product_Variable') && method_exists('WC_Product_Variable', 'sync')) {
                WC_Product_Variable::sync($parent_id);
            }
            if (function_exists('wc_delete_product_transients')) {
                wc_delete_product_transients($parent_id);
            }
        }
        return array('fixed' => $fixed, 'remaining' => $remaining);
    }

    // =========================================================================
    // مهاجرت یک‌باره: محصولات ناقصِ مانده از نسخه‌های قبلی
    // =========================================================================

    /**
     * فقط محصولاتی پاک می‌شوند که هم‌زمان (الف) متای _hci_source_product_id دارند، (ب) ردیفشان در
     * جدول ردیابی «ناقص» است، (ج) پیش‌نویس‌اند، و (د) متغیرند. محصول منتشرشده یا بدون این متا
     * هرگز لمس نمی‌شود. هر بار حداکثر CLEANUP_BATCH محصول؛ تا تمام نشود در بازدید بعدی ادامه می‌یابد.
     */
    public static function maybe_cleanup_incomplete_products(): void {
        if ((string) get_option(self::CLEANUP_DONE_OPTION, '') === '1' || !function_exists('wc_get_product')) {
            return;
        }
        $deleted = self::cleanup_incomplete_variable_products(self::CLEANUP_BATCH);
        if ($deleted['remaining'] === 0) {
            update_option(self::CLEANUP_DONE_OPTION, '1', false);
        }
        if ($deleted['products'] > 0) {
            $previous = get_option(self::CLEANUP_RESULT_OPTION, array());
            $total = $deleted['products'] + (is_array($previous) ? (int) ($previous['products'] ?? 0) : 0);
            update_option(self::CLEANUP_RESULT_OPTION, array('products' => $total), false);
        }
    }

    /** پیام یک‌بارمصرف برای مدیر («۳ محصول ناقص برداشته شد»)؛ بعد از خواندن پاک می‌شود. */
    public static function pop_cleanup_notice(): ?string {
        $result = get_option(self::CLEANUP_RESULT_OPTION, array());
        if (!is_array($result) || (int) ($result['products'] ?? 0) <= 0) {
            return null;
        }
        delete_option(self::CLEANUP_RESULT_OPTION);
        return HCI_Sync::to_persian_digits((string) (int) $result['products']) . ' محصول ناقص که به‌صورت پیش‌نویس در فروشگاه شما مانده بود پاک شد. این محصول‌ها در فهرست هی‌مد با وضعیت «ناقص» هستند و می‌توانید با «تلاش مجدد» دوباره واردشان کنید.';
    }

    /** @return array{products:int,remaining:int} */
    public static function cleanup_incomplete_variable_products(int $limit): array {
        $deleted = 0;
        $remaining = 0;
        foreach (HCI_DB::get_partial_parent_rows_with_product() as $row) {
            $dest_id = (int) $row['dest_product_id'];
            $source_id = (int) $row['source_product_id'];
            $product = wc_get_product($dest_id);
            if (!$product || $product->get_type() !== 'variable') {
                continue;
            }
            if ((int) get_post_meta($dest_id, self::SOURCE_PRODUCT_META_KEY, true) !== $source_id) {
                continue; // (الف) متای محصول باید با همین ردیف بخواند
            }
            if (get_post_status($dest_id) !== 'draft') {
                continue; // (ج) منتشرشده یا هر وضعیت دیگر لمس نمی‌شود
            }
            if ($deleted >= $limit) {
                $remaining++;
                continue;
            }
            // تصویرهای همین محصول که خودِ پلاگین دانلود کرده و جای دیگری استفاده نمی‌شوند.
            self::reset_run();
            foreach (array_merge(array($product->get_image_id()), (array) $product->get_gallery_image_ids()) as $image_id) {
                if ((int) $image_id > 0 && get_post_meta((int) $image_id, self::IMAGE_META_KEY, true)) {
                    self::$run['images'][] = (int) $image_id;
                }
            }
            $counts = self::delete_created_artifacts($dest_id, $source_id);
            HCI_DB::save_import_result($source_id, array(
                'dest_product_id' => null,
                'dest_sku' => null,
                'import_status' => HCI_DB::STATUS_PARTIAL,
                'error_message' => 'این محصول ناقص بود و از فروشگاه شما برداشته شد. دوباره تلاش کنید.',
            ));
            HCI_Log::add('incomplete_product_cleaned', array('source_product_id' => $source_id, 'dest_product_id' => $dest_id, 'deleted' => $counts));
            $deleted++;
        }
        self::reset_run();
        return array('products' => $deleted, 'remaining' => $remaining);
    }

    /**
     * @return array{payload:array}|array{error_message:string}
     */
    private static function refresh_payload_from_source(array $payload, int $source_product_id): array {
        $fresh = HCI_Source_Client::get_product($source_product_id);
        if (empty($fresh['configured'])) {
            return array('payload' => $payload); // اتصال تنظیم نشده؛ همان اسنپ‌شات
        }
        if (!empty($fresh['not_found'])) {
            return array('error_message' => 'این محصول دیگر در هی‌مد فروخته نمی‌شود، برای همین وارد نشد.');
        }
        if (!empty($fresh['blocked'])) {
            return array('error_message' => HCI_Connection::blocked_message());
        }
        if (empty($fresh['success'])) {
            return array('error_message' => 'ارتباط با هی‌مد برای گرفتن قیمت و موجودی تازه برقرار نشد. کمی بعد دوباره تلاش کنید.');
        }
        $clean = self::sanitize_payload((array) $fresh['item']);
        foreach (array('price', 'stock_quantity', 'stock_status', 'variations') as $field) {
            $payload[$field] = $clean[$field];
        }
        return array('payload' => $payload);
    }

    /**
     * فقط ابزار ریشه‌یابی کندی/خطای واقعی صف (مورد ۴ گزارش تست): مدت هر
     * مرحله و مدت جمعی از لحظه Claim را در لاگ خطای وردپرس ثبت می‌کند.
     * هرگز رفتار Import را تغییر نمی‌دهد و هرگز استثنا پرتاب نمی‌کند.
     */
    private static function debug_logging_enabled(): bool {
        return (defined('WP_DEBUG') && WP_DEBUG) || (string) get_option('hci_debug_log', '') === '1';
    }

    private static function log_step(int $source_product_id, string $step, float $step_started_at, float $overall_started_at): void {
        if (!self::debug_logging_enabled()) {
            return;
        }
        $step_ms = round((microtime(true) - $step_started_at) * 1000, 1);
        $total_ms = round((microtime(true) - $overall_started_at) * 1000, 1);
        error_log(sprintf('[HCI Import] product=%d step=%s step_ms=%s total_ms=%s', $source_product_id, $step, $step_ms, $total_ms));
    }

    /**
     * تصاویر باقی‌مانده بعد از ویرایش کارمند را دانلود و ست می‌کند. اگر یکی
     * شکست خورد بلافاصله متوقف می‌شود (نه ادامه با نادیده‌گرفتن) و پیام خطا
     * برمی‌گرداند تا کالر محصول را Draft/partial نگه دارد؛ هرچه تا همان لحظه
     * موفق دانلود شده (Featured و گالریِ قبل از تصویر شکست‌خورده) همچنان روی
     * محصول ست می‌ماند تا Retry مجبور به دانلود دوباره‌ی آن‌ها نباشد.
     */
    private static function apply_images(WC_Product $product, array $payload): ?string {
        $featured_url = $payload['featured_image'] ?? null;
        $gallery_urls = array_values(array_filter(
            (array) ($payload['images'] ?? array()),
            static fn ($u): bool => $u !== null && $u !== '' && $u !== $featured_url
        ));

        if ($featured_url) {
            $attachment_id = self::get_or_sideload_image((string) $featured_url);
            if ($attachment_id <= 0) {
                return 'دانلود تصویر اصلی محصول ناموفق بود.';
            }
            $product->set_image_id($attachment_id);
        }

        $gallery_ids = array();
        foreach ($gallery_urls as $url) {
            $attachment_id = self::get_or_sideload_image((string) $url);
            if ($attachment_id <= 0) {
                if ($gallery_ids) {
                    $product->set_gallery_image_ids($gallery_ids);
                }
                return 'دانلود یکی از تصاویر گالری ناموفق بود.';
            }
            $gallery_ids[] = $attachment_id;
        }
        $product->set_gallery_image_ids($gallery_ids);

        return null;
    }

    private static function save_simple_product(WC_Product $product, array $payload, ?string $dest_sku, bool &$price_missing = false): int {
        if ($dest_sku !== null) {
            $product->set_sku($dest_sku);
        }

        // قیمت خالی در مبدا ⇒ قیمتی ثبت نمی‌شود (نه ۰)؛ محصول partial می‌ماند.
        $final_price = self::resolved_price($payload['price'] ?? null);
        if ($final_price === null) {
            $price_missing = true;
        } else {
            $price_missing = false;
            $store_price = HCI_Pricing::format_store_price($final_price);
            $product->set_regular_price($store_price);
            $product->set_price($store_price);
        }

        self::apply_stock($product, $payload['stock_quantity'] ?? null, $payload['stock_status'] ?? null);

        $saved_id = (int) $product->save();
        if (!$price_missing) {
            HCI_Manual::remember_written_price($saved_id, (string) $product->get_regular_price());
            HCI_Manual::remember_source($saved_id, HCI_Pricing::normalize_raw_price($payload['price'] ?? null), true);
        }
        return $saved_id;
    }

    /**
     * محصول Parent از نوع Variable: خودِ Parent قیمت/موجودی مجزا ندارد (این‌ها
     * روی هر Variation هستند)، فقط SKU (اگر باشد) و Attributeهای محلی سطح
     * Parent را می‌سازد. Attribute محلی (نه Taxonomy سراسری pa_*) عمداً
     * انتخاب شده: چون این پلاگین به‌صورت کاملاً خودکار مقادیر Attribute را از
     * منبع می‌سازد، اگر Global بود مقادیر محصولات کاملاً نامرتبط (مثلاً «رنگ»
     * یک تیشرت و یک کفش) در یک Taxonomy مشترک سایت قاطی می‌شدند و Import
     * موازی چند محصول ریسک Race Condition روی ساخت هم‌زمان یک Term مشترک
     * داشت. Attribute محلی کاملاً Scope‌شده به همان محصول، امن‌تر است.
     */
    private static function save_variable_product(WC_Product $product, array $payload, ?string $dest_sku): int {
        if ($dest_sku !== null) {
            $product->set_sku($dest_sku);
        }

        $options_by_name = array();
        foreach ((array) ($payload['variations'] ?? array()) as $variation) {
            foreach ((array) ($variation['attributes'] ?? array()) as $attr) {
                $name = trim((string) ($attr['name'] ?? ''));
                $option = trim((string) ($attr['option'] ?? ''));
                if ($name === '' || $option === '') {
                    continue;
                }
                $options_by_name[$name][$option] = true;
            }
        }

        $wc_attributes = array();
        foreach ($options_by_name as $name => $options) {
            $wc_attribute = new WC_Product_Attribute();
            $wc_attribute->set_id(0);
            $wc_attribute->set_name($name);
            $wc_attribute->set_options(array_map('strval', array_keys($options)));
            $wc_attribute->set_visible(true);
            $wc_attribute->set_variation(true);
            $wc_attributes[] = $wc_attribute;
        }
        $product->set_attributes($wc_attributes);

        return (int) $product->save();
    }

    /**
     * @param array<int,bool> $no_sku تنوع‌هایی که تلاش قبلی‌شان به‌خاطر کد (SKU) تکراری خطا داد.
     * @return array{ids:int[],total:int,failed:int,unknown_stock:int,no_price:int,failed_labels:string[],sku_failed_ids:int[]}
     */
    private static function save_variations(int $parent_id, int $parent_source_id, array $variations, ?string $parent_dest_sku = null, array $no_sku = array()): array {
        $summary = array('ids' => array(), 'total' => 0, 'failed' => 0, 'unknown_stock' => 0, 'no_price' => 0, 'failed_labels' => array(), 'sku_failed_ids' => array());
        $used_skus = array();

        foreach ($variations as $variation_payload) {
            $source_variation_id = (int) ($variation_payload['variation_id'] ?? 0);
            if ($source_variation_id <= 0) {
                continue;
            }
            $summary['total']++;
            self::heartbeat();

            try {
                $existing_map = HCI_DB::get_map_row($parent_source_id, $source_variation_id);
                $dest_variation_id = !empty($existing_map['dest_variation_id']) ? (int) $existing_map['dest_variation_id'] : 0;
                $existing_product = $dest_variation_id > 0 ? wc_get_product($dest_variation_id) : false;

                // ترمیم/Retry: تنوعی که قبلاً کامل ساخته شده دوباره ساخته نمی‌شود.
                if ($existing_product && ($existing_map['import_status'] ?? '') === HCI_DB::STATUS_IMPORTED) {
                    $summary['ids'][] = $dest_variation_id;
                    continue;
                }

                $variation_product = $existing_product ?: new WC_Product_Variation();
                $variation_product->set_parent_id($parent_id);
                $variation_product->set_status('publish');

                $attributes_meta = array();
                foreach ((array) ($variation_payload['attributes'] ?? array()) as $attr) {
                    $name = trim((string) ($attr['name'] ?? ''));
                    if ($name === '') {
                        continue;
                    }
                    $attributes_meta[sanitize_title($name)] = trim((string) ($attr['option'] ?? ''));
                }
                $variation_product->set_attributes($attributes_meta);

                $final_price = self::resolved_price($variation_payload['price'] ?? null);
                if ($final_price === null) {
                    // تنوع بدون قیمت با قیمت ۰ ساخته نمی‌شود.
                    $summary['no_price']++;
                    continue;
                }
                $store_price = HCI_Pricing::format_store_price($final_price);
                $variation_product->set_regular_price($store_price);
                $variation_product->set_price($store_price);

                $stock_status = $variation_payload['stock_status'] ?? null;
                $stock_quantity = $variation_payload['stock_quantity'] ?? null;
                if ($stock_status === null && ($stock_quantity === null || $stock_quantity === '')) {
                    // مبدا قدیمی: نه عدد داریم نه وضعیت. instock حدس نمی‌زنیم.
                    $summary['unknown_stock']++;
                }
                self::apply_stock($variation_product, $stock_quantity, $stock_status, false);

                // SKU تنوع فقط وقتی ست می‌شود که واقعاً مال خودِ این تنوع باشد. ووکامرس مبدا در REST برای
                // تنوعِ بدون SKU، SKU والد را برمی‌گرداند؛ ست‌کردنش در مقصد با SKU والد (که قبلاً ذخیره شده)
                // تکراری است و ووکامرس «Invalid or duplicated SKU» می‌دهد (علت ریشه‌ای ناقص ماندن تنوع‌ها).
                $source_variation_sku = $variation_payload['sku'] ?? null;
                $dest_variation_sku = self::transform_sku($source_variation_sku);
                $skip_reason = self::variation_sku_skip_reason($dest_variation_sku, $parent_dest_sku, $dest_variation_id, $used_skus, isset($no_sku[$source_variation_id]));
                if ($skip_reason !== null) {
                    HCI_Log::add('variation_sku_skipped', array(
                        'source_product_id' => $parent_source_id, 'variation_id' => $source_variation_id,
                        'sku' => $dest_variation_sku, 'reason' => $skip_reason,
                    ));
                    $dest_variation_sku = null;
                }
                if ($dest_variation_sku !== null) {
                    $variation_product->set_sku($dest_variation_sku);
                    $used_skus[$dest_variation_sku] = true;
                }

                $saved_dest_variation_id = (int) $variation_product->save();
                if ($saved_dest_variation_id <= 0) {
                    throw new RuntimeException('variation save returned no id');
                }
                if (!$existing_product) {
                    self::$run['variations'][] = $saved_dest_variation_id;
                }
                HCI_Manual::remember_written_price($saved_dest_variation_id, (string) $variation_product->get_regular_price());
                HCI_Manual::remember_source($saved_dest_variation_id, HCI_Pricing::normalize_raw_price($variation_payload['price'] ?? null), true);

                HCI_DB::upsert_variation_map(
                    $parent_source_id,
                    $source_variation_id,
                    $source_variation_sku,
                    $saved_dest_variation_id,
                    $dest_variation_sku,
                    HCI_DB::STATUS_IMPORTED
                );
                $summary['ids'][] = $saved_dest_variation_id;
            } catch (Throwable $e) {
                $summary['failed']++;
                $summary['failed_labels'][] = self::variation_label($variation_payload);
                $code = method_exists($e, 'getErrorCode') ? $e->getErrorCode() : (string) $e->getCode();
                if ($code === 'product_invalid_sku') {
                    $summary['sku_failed_ids'][] = $source_variation_id;
                }
                // علت واقعی هر تنوع در گزارش فنی ثبت می‌شود؛ مشتری فقط جمله‌ی ساده می‌بیند.
                HCI_Log::add('variation_failed', array(
                    'source_product_id' => $parent_source_id,
                    'variation_id' => $source_variation_id,
                    'label' => self::variation_label($variation_payload),
                    'sku' => $variation_payload['sku'] ?? null,
                    'class' => get_class($e),
                    'code' => $code,
                    'message' => $e->getMessage(),
                ));
            }
        }

        return $summary;
    }

    /**
     * چرا SKU این تنوع نباید ست شود (یا null اگر می‌شود ست کرد).
     * @param array<string,bool> $used_skus SKUهای ست‌شده‌ی تنوع‌های همین محصول در همین اجرا
     */
    private static function variation_sku_skip_reason(?string $sku, ?string $parent_dest_sku, int $own_dest_id, array $used_skus, bool $previously_failed): ?string {
        if ($sku === null) {
            return null;
        }
        if ($previously_failed) {
            return 'retry_without_sku';
        }
        if ($parent_dest_sku !== null && $sku === $parent_dest_sku) {
            return 'same_as_parent';
        }
        if (isset($used_skus[$sku])) {
            return 'duplicate_in_product';
        }
        if (function_exists('wc_get_product_id_by_sku')) {
            $owner = (int) wc_get_product_id_by_sku($sku);
            if ($owner > 0 && $owner !== $own_dest_id) {
                return 'used_by_other_product';
            }
        }
        return null;
    }

    private static function variation_label(array $variation_payload): string {
        $options = array();
        foreach ((array) ($variation_payload['attributes'] ?? array()) as $attr) {
            $option = trim((string) ($attr['option'] ?? ''));
            if ($option !== '') {
                $options[] = $option;
            }
        }
        return $options ? implode(' / ', $options) : ('شماره ' . (int) ($variation_payload['variation_id'] ?? 0));
    }

    /**
     * پیام ساده فارسی برای مشکل تنوع‌ها (یا null اگر همه‌چیز درست است).
     */
    private static function variation_problem_message(array $summary): ?string {
        if ($summary['no_price'] > 0) {
            return 'قیمت یک یا چند تنوع این محصول در هی‌مد مشخص نیست؛ آن تنوع‌ها ساخته نشدند.';
        }
        if ($summary['total'] === 0) {
            return 'برای این محصول در هی‌مد هیچ تنوعی پیدا نشد.';
        }
        if ($summary['failed'] > 0 || count($summary['ids']) < $summary['total']) {
            $labels = array_map(static fn (string $l): string => '«' . $l . '»', array_slice($summary['failed_labels'], 0, 5));
            $more = count($summary['failed_labels']) > 5 ? ' و چند مورد دیگر' : '';
            return $labels
                ? 'این تنوع‌ها ساخته نشدند: ' . implode('، ', $labels) . $more . '. دوباره تلاش کنید.'
                : 'ساخت بعضی تنوع‌ها ناموفق بود. دوباره تلاش کنید.';
        }
        if ($summary['unknown_stock'] > 0) {
            return 'موجودی تنوع‌های این محصول از هی‌مد مشخص نیست؛ لازم است پشتیبانی یک همگام‌سازی کامل در هی‌مد انجام دهد.';
        }
        return null;
    }

    /**
     * والد Variable موجودی خودش را مدیریت نمی‌کند؛ وضعیتش از روی تنوع‌ها
     * حساب می‌شود (حداقل یک تنوع موجود ⇒ والد موجود). سپس Sync خودِ
     * ووکامرس و پاک‌کردن کش‌های محصول هم صدا زده می‌شود.
     */
    public static function refresh_variable_parent(int $parent_id, array $variation_dest_ids): void {
        $parent = wc_get_product($parent_id);
        if (!$parent) {
            return;
        }
        $any_in_stock = false;
        foreach ($variation_dest_ids as $vid) {
            $v = wc_get_product((int) $vid);
            if ($v && in_array($v->get_stock_status(), array('instock', 'onbackorder'), true)) {
                $any_in_stock = true;
                break;
            }
        }
        $parent->set_manage_stock(false);
        $parent->set_stock_status($any_in_stock ? 'instock' : 'outofstock');
        HCI_Manual::silently(static fn () => $parent->save());

        if (class_exists('WC_Product_Variable') && method_exists('WC_Product_Variable', 'sync')) {
            WC_Product_Variable::sync($parent_id);
        }
        if (function_exists('wc_delete_product_transients')) {
            wc_delete_product_transients($parent_id);
        }
    }

    private static function resolved_price($raw_price): ?float {
        $clean = HCI_Pricing::normalize_raw_price($raw_price);
        if ($clean === null) {
            return null;
        }
        return HCI_Pricing::resolve_price((float) $clean);
    }

    /**
     * قاعده مشترک موجودی — هم Import هم HCI_Sync از همین یک تابع استفاده
     * می‌کنند تا رفتار جایی دیگر دوباره (و ناهم‌خوان) نوشته نشود:
     *
     *   - stock_quantity عدد مشخص > 0  ⇒ manage_stock=true، همان عدد، instock
     *   - stock_quantity دقیقاً 0      ⇒ manage_stock=true، 0، outofstock
     *   - stock_quantity خالی/NULL     ⇒ manage_stock=false و stock_status
     *     دقیقاً همان چیزی که خودِ مبدا گزارش کرده (نه حدس‌زده از عدد)
     *
     * ریشه باگ گزارش‌شده («مودال: موجود، محصول ساخته‌شده: ناموجود») همین
     * حالت سوم بود: وقتی مدیریت موجودی در مبدا خاموش است، stock_quantity
     * همیشه NULL است، ولی کد قدیم آن را 0 فرض می‌کرد و بدون توجه به
     * stock_status واقعی مبدا (که instock بود) محصول را outofstock می‌ساخت.
     * خروجی bool: آیا واقعاً چیزی روی محصول تغییر کرد (برای شمارنده
     * stock_updated در HCI_Sync لازم است؛ Import آن را نادیده می‌گیرد).
     */
    public static function apply_stock(WC_Product $product, $stock_quantity, ?string $stock_status, bool $unknown_is_instock = true): bool {
        $changed = false;

        if ($stock_quantity !== null && $stock_quantity !== '') {
            $quantity = (float) $stock_quantity;
            $resolved_status = $quantity > 0 ? 'instock' : 'outofstock';
            if (!$product->get_manage_stock()) {
                $product->set_manage_stock(true);
                $changed = true;
            }
            if ((float) $product->get_stock_quantity() !== $quantity) {
                $product->set_stock_quantity($quantity);
                $changed = true;
            }
            if ($product->get_stock_status() !== $resolved_status) {
                $product->set_stock_status($resolved_status);
                $changed = true;
            }
            return $changed;
        }

        // مدیریت موجودی در مبدا خاموش است — عدد دقیقی برای موجودی نداریم،
        // پس اصلاً manage_stock را روشن نمی‌کنیم و فقط وضعیت خام مبدا را
        // منتقل می‌کنیم (پیش‌فرض instock فقط اگر خودِ مبدا هم چیزی نگفته).
        $allowed_statuses = array('instock', 'outofstock', 'onbackorder');
        $resolved_status = in_array($stock_status, $allowed_statuses, true) ? $stock_status : ($unknown_is_instock ? 'instock' : 'outofstock');

        if ($product->get_manage_stock()) {
            $product->set_manage_stock(false);
            $changed = true;
        }
        if ($product->get_stock_status() !== $resolved_status) {
            $product->set_stock_status($resolved_status);
            $changed = true;
        }
        return $changed;
    }
}
