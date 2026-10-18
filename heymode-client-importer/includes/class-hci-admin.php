<?php

defined('ABSPATH') || exit;

final class HCI_Admin {
    private const CAPABILITY = 'manage_woocommerce';

    public static function requirements_met(): bool {
        return PHP_VERSION_ID >= 80100 && self::woocommerce_active();
    }

    private static function woocommerce_active(): bool {
        if (class_exists('WooCommerce')) {
            return true;
        }
        $active_plugins = (array) get_option('active_plugins', array());
        if (is_multisite()) {
            $active_plugins = array_merge(
                $active_plugins,
                array_keys((array) get_site_option('active_sitewide_plugins', array()))
            );
        }
        return in_array('woocommerce/woocommerce.php', $active_plugins, true);
    }

    public static function activate(): void {
        if (!self::requirements_met()) {
            deactivate_plugins(plugin_basename(HCI_FILE));
            wp_die(
                esc_html__('این پلاگین نیاز به فعال بودن WooCommerce و PHP نسخه 8.1 یا بالاتر دارد.', 'heymode-client-importer'),
                esc_html__('فعال‌سازی ناموفق بود', 'heymode-client-importer'),
                array('back_link' => true)
            );
        }
        HCI_DB::create_tables();
    }

    public static function deactivate(): void {
        // فعلاً چیزی برای پاک‌سازی (Cron/Lock) وجود ندارد؛ Import/Cron در فاز ۲/۳ اضافه می‌شود.
    }

    public static function requirements_notice(): void {
        if (!current_user_can('activate_plugins')) {
            return;
        }
        echo '<div class="notice notice-error"><p>' .
            esc_html__('پلاگین «HeyMode Client Importer» غیرفعال است چون WooCommerce فعال نیست یا نسخه PHP کمتر از 8.1 است.', 'heymode-client-importer') .
            '</p></div>';
    }

    public static function init(): void {
        add_action('admin_menu', array(__CLASS__, 'admin_menu'));
        add_action('admin_post_hci_recheck_connection', array(__CLASS__, 'handle_recheck_connection'));
        add_action('admin_post_hci_save_pricing', array(__CLASS__, 'handle_save_pricing'));
        add_action('admin_post_hci_reset_data', array(__CLASS__, 'handle_reset_data'));
        add_action('admin_post_hci_delete_imported', array(__CLASS__, 'handle_delete_imported'));
    }

    public static function admin_menu(): void {
        add_menu_page(
            'هی‌مد — وارد کردن محصول',
            'هی‌مد',
            self::CAPABILITY,
            'heymode-client-importer',
            array(__CLASS__, 'render_page'),
            'dashicons-download',
            58
        );
    }

    private const TABS = array('connection' => 'اتصال', 'pricing' => 'قیمت‌گذاری', 'reset' => 'پاک‌سازی');

    public static function render_page(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }

        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'connection';
        if (!isset(self::TABS[$tab])) {
            $tab = 'connection';
        }

        $base_url = admin_url('admin.php?page=heymode-client-importer');
        $notice = isset($_GET['hci_notice']) ? sanitize_key(wp_unslash($_GET['hci_notice'])) : '';

        HCI_UI::page_open('هی‌مد — وارد کردن محصول');
        self::render_cleanup_notice();
        self::render_notice($notice);
        HCI_UI::tabs(self::TABS, $tab, $base_url);

        if ($tab === 'pricing') {
            self::render_pricing_tab();
        } elseif ($tab === 'reset') {
            self::render_reset_tab();
        } else {
            self::render_connection_tab();
        }
        HCI_UI::page_close();
    }

    private static function render_notice(string $notice): void {
        if ($notice === 'connection_checked') {
            echo '<div class="hci-note hci-note--info" role="status">اتصال دوباره بررسی شد.</div>';
        } elseif ($notice === 'pricing_saved') {
            echo '<div class="hci-note hci-note--ok" role="status">تنظیمات ذخیره شد.</div>';
        } elseif ($notice === 'pricing_invalid') {
            $form = get_transient('hci_pricing_form_' . get_current_user_id());
            $errors = is_array($form) ? (array) ($form['errors'] ?? array()) : array();
            echo '<div class="hci-note hci-note--error" role="alert"><strong>تنظیمات ذخیره نشد.</strong><ul>';
            foreach ($errors as $error) {
                echo '<li>' . esc_html((string) $error) . '</li>';
            }
            echo '</ul></div>';
        } elseif ($notice === 'data_reset') {
            $reset_result = get_transient('hci_reset_result_' . get_current_user_id());
            delete_transient('hci_reset_result_' . get_current_user_id());
            $reset_result = is_array($reset_result) ? $reset_result : array();
            echo '<div class="hci-note hci-note--ok" role="status">' . esc_html(self::describe_reset_result($reset_result)) . '</div>';
            // انتخاب‌های محلی مرورگر (صفحه محصولات) هم پاک می‌شود تا چک‌باکس‌های قدیمی دوباره تیک‌خورده دیده نشوند.
            echo '<script>try { localStorage.removeItem("hci_selection_v1_' . (int) get_current_user_id() . '"); } catch (e) {}</script>';
        } elseif ($notice === 'imported_deleted') {
            $result = get_transient('hci_reset_result_' . get_current_user_id());
            delete_transient('hci_reset_result_' . get_current_user_id());
            echo '<div class="hci-note hci-note--ok" role="status">' . esc_html(self::describe_delete_result(is_array($result) ? $result : array())) . '</div>';
        } elseif ($notice === 'delete_confirm_mismatch') {
            echo '<div class="hci-note hci-note--error" role="alert">کلمه‌ی «' . esc_html(self::DELETE_CONFIRM_WORD) . '» را درست ننوشتید، برای همین هیچ محصولی پاک نشد.</div>';
        }
    }

    /** پیام یک‌بارمصرف مهاجرت محصولات ناقص قبلی (فقط یک‌بار نشان داده می‌شود). */
    public static function render_cleanup_notice(): void {
        $message = HCI_Import::pop_cleanup_notice();
        if ($message !== null) {
            echo '<div class="hci-note hci-note--warn" role="status">' . esc_html($message) . '</div>';
        }
    }

    private static function render_connection_tab(): void {
        // باز شدن صفحه وقتی وصل نیست: تلاش خودکار (حداکثر هر ۱۰ دقیقه).
        HCI_Connection::refresh_on_page_open();
        $info = HCI_Connection::describe();
        ?>
        <section class="hci-panel" aria-labelledby="hci-conn-title">
            <h2 id="hci-conn-title">اتصال به هی‌مد</h2>
            <p class="hci-note <?php echo $info['ok'] ? 'hci-note--ok' : 'hci-note--error'; ?>" style="margin:0 0 12px">
                <strong><?php echo $info['ok'] ? '✓ ' : '✕ '; ?><?php echo esc_html($info['headline']); ?></strong>
                <?php if ($info['reason'] !== '') : ?>
                    <br><?php echo esc_html($info['reason']); ?>
                <?php endif; ?>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="hci_recheck_connection">
                <?php wp_nonce_field('hci_recheck_connection'); ?>
                <button type="submit" class="button button-primary">بررسی دوباره</button>
            </form>
        </section>
        <?php
    }

    /** مقدار عددی را برای نمایش داخل کادر ورودی می‌نویسد (مثلاً «5000» یا «7.5»). */
    private static function input_number(float $value): string {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    private static function render_pricing_tab(): void {
        $form = get_transient('hci_pricing_form_' . get_current_user_id());
        $form = is_array($form) && !empty($form['errors']) && isset($_GET['hci_notice']) && sanitize_key(wp_unslash($_GET['hci_notice'])) === 'pricing_invalid' ? $form : null;
        $fixed_text = $form ? (string) ($form['raw']['fixed_amount'] ?? '') : self::input_number(HCI_Pricing::get_fixed_amount());
        $percent_text = $form ? (string) ($form['raw']['percent'] ?? '') : self::input_number(HCI_Pricing::get_percent());
        $default_status = $form ? (string) ($form['raw']['default_status'] ?? 'draft') : HCI_Pricing::get_default_post_status();

        $sample = 100000;
        $calc = HCI_Pricing::explain((float) $sample, (float) (HCI_UI::parse_number($fixed_text) ?? 0), (float) (HCI_UI::parse_number($percent_text) ?? 0));
        $percent_shown = HCI_UI::number(HCI_UI::parse_number($percent_text) ?? 0, 0);
        ?>
        <p class="hci-lead">قیمت فروش محصولات در سایت شما چطور حساب شود؟</p>
        <p class="hci-formula">قیمت فروش = (قیمت هی‌مد + مبلغ اضافه) و بعد درصد سود روی آن</p>

        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="hci-panel" novalidate>
            <input type="hidden" name="action" value="hci_save_pricing">
            <?php wp_nonce_field('hci_save_pricing'); ?>

            <div class="hci-field">
                <label for="hci_fixed_amount">مبلغ اضافه (تومان)</label>
                <input type="text" inputmode="decimal" id="hci_fixed_amount" name="fixed_amount" value="<?php echo esc_attr($fixed_text); ?>" aria-describedby="hci_fixed_help" autocomplete="off">
                <p class="hci-help" id="hci_fixed_help">هزینه‌ای که به قیمت هر محصول اضافه می‌شود، مثلاً هزینه‌ی بسته‌بندی. اگر نمی‌خواهید، ۰ بنویسید.</p>
            </div>

            <div class="hci-field">
                <label for="hci_percent">درصد سود</label>
                <input type="text" inputmode="decimal" id="hci_percent" name="percent" value="<?php echo esc_attr($percent_text); ?>" aria-describedby="hci_percent_help" autocomplete="off">
                <p class="hci-help" id="hci_percent_help">این درصد روی قیمت (بعد از اضافه شدن مبلغ اضافه) حساب می‌شود. مثلاً ۱۰ یعنی ده درصد.</p>
            </div>

            <div class="hci-field">
                <label for="hci_default_status">وضعیت محصول بعد از وارد شدن</label>
                <select id="hci_default_status" name="default_status" aria-describedby="hci_status_help">
                    <option value="draft" <?php selected($default_status, 'draft'); ?>>پیش‌نویس (نمایش داده نمی‌شود تا خودتان منتشر کنید)</option>
                    <option value="publish" <?php selected($default_status, 'publish'); ?>>منتشر شده (فوراً در فروشگاه دیده می‌شود)</option>
                </select>
                <p class="hci-help" id="hci_status_help">محصولی که ناقص وارد شود، در هر حالت منتشر نمی‌شود.</p>
            </div>

            <div class="hci-field">
                <label class="hci-check" for="hci_apply_categories">
                    <input type="checkbox" id="hci_apply_categories" name="apply_categories" value="1" aria-describedby="hci_cat_help" <?php checked(HCI_Import::should_apply_categories()); ?>>
                    <span>دسته‌بندی‌های هی‌مد در فروشگاه من ساخته شود</span>
                </label>
                <p class="hci-help" id="hci_cat_help">اگر خاموش باشد، محصولات در دسته‌ی «دسته‌بندی نشده» قرار می‌گیرند.</p>
            </div>

            <button type="submit" class="button button-primary">ذخیره تنظیمات</button>
        </form>

        <section class="hci-panel hci-preview" aria-labelledby="hci-preview-title">
            <h2 id="hci-preview-title">ببینید قیمت چطور می‌شود</h2>
            <div class="hci-field">
                <label for="hci_sample_price">اگر قیمت محصول در هی‌مد این‌قدر باشد (تومان)</label>
                <input type="text" inputmode="decimal" id="hci_sample_price" value="<?php echo esc_attr((string) $sample); ?>" autocomplete="off">
            </div>
            <p class="hci-help" style="margin:0">قیمت فروش در سایت شما:</p>
            <p class="hci-preview__result" id="hci_preview_result" aria-live="polite"><?php echo esc_html(HCI_UI::number($calc['final']) . ' تومان'); ?></p>
            <ol class="hci-steps" id="hci_preview_steps" style="list-style:none">
                <li><?php echo esc_html(HCI_UI::number($calc['base']) . ' + ' . HCI_UI::number($calc['fixed']) . ' = ' . HCI_UI::number($calc['subtotal']) . ' تومان'); ?></li>
                <li><?php echo esc_html($percent_shown . '٪ سود روی ' . HCI_UI::number($calc['subtotal']) . ' = ' . HCI_UI::number($calc['profit']) . ' تومان'); ?></li>
                <li><?php echo esc_html(HCI_UI::number($calc['subtotal']) . ' + ' . HCI_UI::number($calc['profit']) . ' = ' . HCI_UI::number($calc['final']) . ' تومان'); ?></li>
            </ol>
            <p class="hci-help">قیمت به نزدیک‌ترین تومان گرد می‌شود.</p>
        </section>
        <?php
    }

    private const DELETE_CONFIRM_WORD = 'حذف';

    public static function describe_reset_result(array $r): string {
        $n = static fn ($v): string => HCI_UI::number((int) $v);
        $rows = (int) ($r['rows_cleared'] ?? 0);
        $queued = (int) ($r['queue_cleared'] ?? 0);
        $parts = array();
        if ($rows > 0) {
            $parts[] = $n($rows) . ' محصول ثبت‌شده پاک شد.';
        } else {
            $parts[] = 'محصول ثبت‌شده‌ای وجود نداشت که پاک شود.';
        }
        if ($queued > 0) {
            $parts[] = $n($queued) . ' محصولِ در انتظار وارد شدن هم لغو شد.';
        }
        if (isset($r['deleted_products'])) {
            $parts[] = $n($r['deleted_products']) . ' محصول و ' . $n($r['deleted_images'] ?? 0) . ' تصویر از فروشگاه شما حذف شد.';
        }
        return implode(' ', $parts);
    }

    public static function describe_delete_result(array $r): string {
        $products = (int) ($r['deleted_products'] ?? 0);
        if ($products === 0) {
            return 'محصولی از هی‌مد در فروشگاه شما نبود که پاک شود.';
        }
        $text = HCI_UI::number($products) . ' محصول';
        $images = (int) ($r['deleted_images'] ?? 0);
        if ($images > 0) {
            $text .= ' و ' . HCI_UI::number($images) . ' عکس';
        }
        return $text . ' پاک شد.';
    }

    private static function render_reset_tab(): void {
        $count = self::count_plugin_created_products();
        ?>
        <p class="hci-lead">اینجا می‌توانید اطلاعات هی‌مد را پاک کنید. دو کار کاملاً جدا هست؛ هرکدام دکمه‌ی خودش را دارد.</p>

        <section class="hci-panel" aria-labelledby="hci-reset-title">
            <h2 id="hci-reset-title">شروع دوباره (بی‌خطر)</h2>
            <p><strong>چه چیزی پاک می‌شود:</strong></p>
            <ul style="list-style:disc;margin:0 22px 10px 0">
                <li>فهرستی که هی‌مد از محصولات واردشده نگه داشته</li>
                <li>انتخاب‌های نیمه‌کاره‌ی شما و محصولاتی که در صف وارد شدن بودند</li>
                <li>فهرست ذخیره‌شده‌ی محصولات هی‌مد (دوباره از هی‌مد گرفته می‌شود)</li>
            </ul>
            <p><strong>چه چیزی دست نمی‌خورد:</strong> همه‌ی محصولات فعلی فروشگاه شما، و تنظیمات اتصال و قیمت‌گذاری.</p>
            <p><strong>نتیجه‌اش:</strong> بعد از این، هی‌مد دیگر محصولات قبلی را «واردشده از هی‌مد» نمی‌شناسد؛ برای همین قیمت و موجودی آن‌ها خودکار بروزرسانی نمی‌شود. اگر همان محصول را دوباره وارد کنید و کدش در فروشگاه شما باشد، هی‌مد اجازه نمی‌دهد دوباره ساخته شود؛ محصولاتِ بدون کد ممکن است دوباره ساخته شوند.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('فهرست محصولات واردشده و صف وارد کردن پاک شود؟ محصولات فروشگاه شما دست نمی‌خورد.');">
                <input type="hidden" name="action" value="hci_reset_data">
                <?php wp_nonce_field('hci_reset_data'); ?>
                <button type="submit" class="button">شروع دوباره</button>
            </form>
        </section>

        <section class="hci-panel hci-panel--danger" aria-labelledby="hci-delete-title">
            <h2 id="hci-delete-title">حذف محصولاتی که از هی‌مد وارد شده‌اند</h2>
            <p class="hci-lead" style="color:inherit"><strong>
                <?php echo $count > 0
                    ? 'در حال حاضر ' . esc_html(HCI_UI::number($count)) . ' محصول از هی‌مد در فروشگاه شما هست.'
                    : 'در حال حاضر محصولی از هی‌مد در فروشگاه شما نیست.'; ?>
            </strong></p>
            <p>این محصولات همراه با عکس‌هایشان برای همیشه پاک می‌شوند و برگشت ندارد. محصولات دیگر فروشگاه شما دست نمی‌خورد.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="hci_delete_imported">
                <?php wp_nonce_field('hci_delete_imported'); ?>
                <div class="hci-field">
                    <label for="hci-delete-confirm-text">برای تأیید، کلمه‌ی «<?php echo esc_html(self::DELETE_CONFIRM_WORD); ?>» را بنویسید</label>
                    <input type="text" id="hci-delete-confirm-text" name="delete_confirm_text" data-word="<?php echo esc_attr(self::DELETE_CONFIRM_WORD); ?>" autocomplete="off">
                </div>
                <button type="submit" id="hci-delete-submit" class="button hci-btn-danger" disabled<?php echo $count === 0 ? ' data-empty="1"' : ''; ?>>حذف برای همیشه</button>
            </form>
        </section>
        <?php
    }

    /**
     * منطق واقعی ریست — جدا از handle_reset_data() (که Nonce/Capability را
     * چک و در پایان Redirect+exit می‌کند) تا مستقل و بدون HTTP قابل تست باشد.
     * خروجی تعداد واقعی هر مورد پاک‌شده را برمی‌گرداند تا پیام موفقیت هرگز
     * یک جمله ثابت/گمراه‌کننده نباشد.
     */
    public static function reset_data(): array {
        // قبل از truncate شمرده می‌شود — بعد از آن دیگر قابل شمارش نیست.
        $queue_cleared = HCI_DB::count_queued_or_processing();
        $rows_cleared = HCI_DB::truncate_product_map();

        if (function_exists('as_unschedule_all_actions')) {
            // فقط با Hook (بدون args/group) صدا زده می‌شود تا همه نمونه‌های
            // زمان‌بندی‌شده آن Hook — صرف‌نظر از آرگومان‌هایشان — پاک شوند؛
            // چون هر دو Hook کاملاً مختص این پلاگین‌اند، اثری روی Action
            // Scheduler سایر پلاگین‌ها/ووکامرس ندارد. زمان‌بندی روزانه سینک
            // بلافاصله در اجرای بعدی init() دوباره خودش را می‌سازد.
            as_unschedule_all_actions(HCI_Import::ACTION_HOOK);
            as_unschedule_all_actions(HCI_Sync::DAILY_HOOK);
            as_unschedule_all_actions(HCI_Sync::SLOT_HOOK);
            as_unschedule_all_actions(HCI_Sync::RECONCILE_HOOK);
        }
        HCI_Sync::reset_retry_state();

        $cache_cleared = HCI_Source_Client::clear_all_cache();
        $selection_cleared = self::clear_all_selection_transients();

        return array(
            'rows_cleared' => $rows_cleared,
            'queue_cleared' => $queue_cleared,
            'cache_cleared' => $cache_cleared,
            'selection_cleared' => $selection_cleared,
        );
    }

    /**
     * هیچ فهرست مرکزی‌ای از «کدام کاربران Selection ذخیره‌شده دارند» وجود
     * ندارد (Transient است، نه یک جدول)، پس همه کاربرهای واقعی سایت را
     * می‌گیریم و برای هر کدام کلید مخصوص همان کاربر را چک می‌کنیم — به‌جای
     * یک Query خام روی wp_options که با ساختار داخلی Transient/Object Cache
     * (که ممکن است اصلاً SQL نباشد) شکننده می‌شد.
     */
    private static function clear_all_selection_transients(): int {
        if (!function_exists('get_users')) {
            return 0;
        }
        $user_ids = (array) get_users(array('fields' => 'ID'));
        $cleared = 0;
        foreach ($user_ids as $user_id) {
            $key = HCI_Products::SELECTION_TRANSIENT_PREFIX . (int) $user_id;
            if (get_transient($key) !== false) {
                delete_transient($key);
                $cleared++;
            }
        }
        return $cleared;
    }

    /**
     * شناسه‌ی محصولاتی که واقعاً این پلاگین ساخته و هنوز در فروشگاه هستند: متای
     * _hci_source_product_id (در هر وضعیتی، از جمله پیش‌نویس)، یا برای رکوردهای
     * قدیمی‌تر از قبل از اضافه‌شدن این متا، dest_product_id جدول ردیابی.
     *
     * @return int[]
     */
    public static function plugin_created_product_ids(): array {
        $meta_ids = array();
        if (function_exists('get_posts')) {
            $meta_ids = array_map('intval', (array) get_posts(array(
                'post_type' => 'product',
                'post_status' => 'any',
                'meta_key' => HCI_Import::SOURCE_PRODUCT_META_KEY,
                'posts_per_page' => -1,
                'fields' => 'ids',
            )));
        }
        $legacy_ids = array_filter(HCI_DB::get_all_dest_product_ids(), static fn (int $id): bool => get_post_status($id) !== false);
        return array_values(array_unique(array_merge($meta_ids, $legacy_ids)));
    }

    public static function count_plugin_created_products(): int {
        return count(self::plugin_created_product_ids());
    }

    /**
     * فقط محصولاتی که واقعاً این پلاگین ساخته (دیدن plugin_created_product_ids) و فقط
     * تصاویری که همین پلاگین دانلود کرده (متای _hci_imported) و بعد از حذف محصولات هیچ
     * محصول دیگری از آن‌ها استفاده نمی‌کند حذف می‌شوند. ردیف‌های ردیابی این محصولات «حذف‌شده»
     * می‌شوند تا دوباره قابل وارد شدن باشند؛ ردیف‌های «ناقص» بدون محصول (کار ۳) دست نمی‌خورند.
     */
    public static function delete_plugin_created_products(): array {
        $all_ids = self::plugin_created_product_ids();

        $deleted_products = 0;
        $image_ids = array();

        foreach ($all_ids as $product_id) {
            if (function_exists('wc_get_product')) {
                $product = wc_get_product($product_id);
                if ($product) {
                    foreach (array_merge(array($product->get_image_id()), (array) $product->get_gallery_image_ids()) as $image_id) {
                        // فقط تصویری که خودِ پلاگین دانلود کرده — نه تصویری که کارمند دستی از رسانه انتخاب کرده بود.
                        if ((int) $image_id > 0 && get_post_meta((int) $image_id, HCI_Import::IMAGE_META_KEY, true)) {
                            $image_ids[(int) $image_id] = true;
                        }
                    }
                }
            }
            if (function_exists('wp_delete_post') && wp_delete_post($product_id, true)) {
                $deleted_products++;
                HCI_DB::mark_removed_by_dest_id($product_id);
            }
        }

        $deleted_images = 0;
        foreach (array_keys($image_ids) as $image_id) {
            if (HCI_Import::attachment_in_use($image_id)) {
                continue; // محصول دیگری (که حذف نشد) هنوز از این تصویر استفاده می‌کند
            }
            if (function_exists('wp_delete_attachment') && wp_delete_attachment($image_id, true)) {
                $deleted_images++;
            }
        }

        return array('deleted_products' => $deleted_products, 'deleted_images' => $deleted_images);
    }

    /** «شروع دوباره»: فقط فهرست‌ها و صف پاک می‌شود؛ هیچ محصولی از فروشگاه حذف نمی‌شود. */
    public static function handle_reset_data(): void {
        self::guard('hci_reset_data');
        $result = self::reset_data();
        set_transient('hci_reset_result_' . get_current_user_id(), $result, MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer', 'tab' => 'reset', 'hci_notice' => 'data_reset'), admin_url('admin.php')));
        exit;
    }

    /**
     * منطق حذف با تأیید سمت سرور (جدا از handle_* که Redirect+exit می‌کند تا قابل تست باشد).
     * اگر کلمه‌ی تأیید درست نباشد هیچ‌چیز پاک نمی‌شود و null برمی‌گردد.
     *
     * @return array{deleted_products:int,deleted_images:int}|null
     */
    public static function delete_imported_if_confirmed(string $confirm_text): ?array {
        if (trim($confirm_text) !== self::DELETE_CONFIRM_WORD) {
            return null;
        }
        return self::delete_plugin_created_products();
    }

    /** «حذف محصولاتی که از هی‌مد وارد شده‌اند»: سمت سرور هم کلمه‌ی تأیید بررسی می‌شود. */
    public static function handle_delete_imported(): void {
        self::guard('hci_delete_imported');
        $result = self::delete_imported_if_confirmed(isset($_POST['delete_confirm_text']) ? (string) wp_unslash($_POST['delete_confirm_text']) : '');
        if ($result === null) {
            wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer', 'tab' => 'reset', 'hci_notice' => 'delete_confirm_mismatch'), admin_url('admin.php')));
            exit;
        }
        set_transient('hci_reset_result_' . get_current_user_id(), $result, MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer', 'tab' => 'reset', 'hci_notice' => 'imported_deleted'), admin_url('admin.php')));
        exit;
    }

    public static function handle_recheck_connection(): void {
        self::guard('hci_recheck_connection');
        HCI_Connection::refresh(true);
        wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer', 'tab' => 'connection', 'hci_notice' => 'connection_checked'), admin_url('admin.php')));
        exit;
    }

    public static function handle_save_pricing(): void {
        self::guard('hci_save_pricing');
        $post = wp_unslash($_POST);
        $errors = self::save_pricing_settings($post);
        if ($errors) {
            set_transient('hci_pricing_form_' . get_current_user_id(), array('errors' => $errors, 'raw' => $post), 5 * MINUTE_IN_SECONDS);
            $notice = 'pricing_invalid';
        } else {
            delete_transient('hci_pricing_form_' . get_current_user_id());
            $notice = 'pricing_saved';
        }
        wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer', 'tab' => 'pricing', 'hci_notice' => $notice), admin_url('admin.php')));
        exit;
    }

    /**
     * ذخیره تنظیمات قیمت‌گذاری/دسته‌بندی از داده‌ی ارسالی فرم، بعد از اعتبارسنجی.
     * اگر ورودی نامعتبر باشد هیچ‌چیز ذخیره نمی‌شود و پیام‌های فارسی ساده برمی‌گردد.
     * گزینه دسته‌بندی همیشه '0' یا '1' ذخیره می‌شود (update_option با false روی گزینه‌ی
     * ساخته‌نشده در وردپرس بی‌اثر است).
     *
     * @return string[] پیام‌های خطا (خالی یعنی ذخیره شد)
     */
    public static function save_pricing_settings(array $post): array {
        $checked = HCI_Pricing::validate_form($post);
        if ($checked['errors']) {
            return $checked['errors'];
        }
        $values = $checked['values'];
        HCI_Pricing::save($values['fixed_amount'], $values['percent'], $values['default_status']);
        update_option('hci_apply_categories', !empty($post['apply_categories']) ? '1' : '0', false);
        return array();
    }

    private static function guard(string $nonce_action): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }
        check_admin_referer($nonce_action);
    }
}
