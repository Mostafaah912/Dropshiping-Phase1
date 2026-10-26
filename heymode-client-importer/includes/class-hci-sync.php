<?php

defined('ABSPATH') || exit;

final class HCI_Sync {
    private const CAPABILITY = 'manage_woocommerce';
    public const DAILY_HOOK = 'hci_daily_sync_run';
    // نوبت ساعت ۰۶:۰۰ تهران. جدا از DAILY_HOOK (Retry/دستی) است تا هر اجرا
    // نوبت بعد را دقیقاً روی ۰۶:۰۰ فردا بگذارد و با تأخیر Pseudo-Cron نلغزد.
    public const SLOT_HOOK = 'hci_daily_sync_slot';
    // تطبیق کامل هفتگی (شبکه ایمنی) — جمعه‌ها ۰۷:۰۰ تهران، بعد از سینک ۰۶:۰۰.
    public const RECONCILE_HOOK = 'hci_weekly_reconcile_slot';
    private const RECONCILE_SUMMARY_OPTION = 'hci_last_reconcile_summary';
    private const RECONCILE_CHUNK = 50;
    private const SCHEDULE_VERSION_OPTION = 'hci_sync_schedule_version';
    private const GROUP = 'hci-sync';
    private const CURSOR_OPTION = 'hci_sync_cursor_gmt';
    private const RETRY_COUNT_OPTION = 'hci_sync_retry_count';
    private const SUMMARY_OPTION = 'hci_last_sync_summary';
    private const HISTORY_OPTION = 'hci_sync_history';
    private const HISTORY_LIMIT = 30;
    private const TIMEZONE = 'Asia/Tehran';
    /** ساعت بروزرسانی روزانه (تهران) و ساعت/روز هفته‌ی بررسی کامل (روز هفته به‌صورت ISO: ۱ دوشنبه … ۵ جمعه … ۷ یکشنبه). صفحه‌ی آموزش هم از همین‌ها می‌خواند. */
    public const DAILY_HOUR = 6;
    public const RECONCILE_HOUR = 7;
    public const RECONCILE_WEEKDAY = 5;
    // فقط برای نمایش «در حال بروزرسانی…» در صفحه؛ منطق اجرا و زمان‌بندی از آن استفاده نمی‌کند.
    private const RUNNING_TRANSIENT = 'hci_sync_running';
    private const RUNNING_TTL = 15 * MINUTE_IN_SECONDS;

    public static function init(): void {
        add_action('init', array(__CLASS__, 'ensure_scheduled'));
        add_action(self::DAILY_HOOK, array(__CLASS__, 'run_daily_sync'));
        add_action(self::SLOT_HOOK, array(__CLASS__, 'run_scheduled_slot'));
        add_action(self::RECONCILE_HOOK, array(__CLASS__, 'run_scheduled_reconcile'));
        add_action('admin_post_hci_reconcile_now', array(__CLASS__, 'handle_reconcile_now'));
        add_action('admin_menu', array(__CLASS__, 'admin_menu'), 20);
        add_action('admin_post_hci_sync_now', array(__CLASS__, 'handle_sync_now'));
        add_action('admin_post_hci_manual_return', array(__CLASS__, 'handle_manual_return'));
    }

    /**
     * نزدیک‌ترین ۰۶:۰۰ تهران که کاملاً بعد از $now باشد.
     */
    public static function next_slot_timestamp(?int $now = null): int {
        $tz = new DateTimeZone(self::TIMEZONE);
        $current = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($tz);
        $next = $current->setTime(self::DAILY_HOUR, 0, 0);
        if ($next <= $current) {
            $next = $next->modify('+1 day')->setTime(self::DAILY_HOUR, 0, 0);
        }
        return $next->getTimestamp();
    }

    public static function ensure_scheduled(): void {
        if (!function_exists('as_schedule_single_action') || !function_exists('as_next_scheduled_action')) {
            return;
        }
        // نصب‌های قبلی یک زمان‌بندی تکرارشونده روی DAILY_HOOK دارند که نوبت بعد
        // را از زمان اجرای واقعی می‌سازد و می‌لغزد؛ یک‌بار پاکش می‌کنیم.
        if ((int) get_option(self::SCHEDULE_VERSION_OPTION, 1) < 2) {
            if (function_exists('as_unschedule_all_actions')) {
                as_unschedule_all_actions(self::DAILY_HOOK);
            }
            update_option(self::SCHEDULE_VERSION_OPTION, 2, false);
        }
        if (!as_next_scheduled_action(self::RECONCILE_HOOK, array(), self::GROUP)) {
            as_schedule_single_action(self::next_reconcile_timestamp(), self::RECONCILE_HOOK, array(), self::GROUP);
        }
        if (as_next_scheduled_action(self::SLOT_HOOK, array(), self::GROUP)) {
            return;
        }
        as_schedule_single_action(self::next_slot_timestamp(), self::SLOT_HOOK, array(), self::GROUP);
    }

    /**
     * نزدیک‌ترین جمعه ۰۷:۰۰ تهران که کاملاً بعد از $now باشد.
     */
    public static function next_reconcile_timestamp(?int $now = null): int {
        $tz = new DateTimeZone(self::TIMEZONE);
        $current = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($tz);
        $candidate = $current->setTime(self::RECONCILE_HOUR, 0, 0)->modify('+' . ((self::RECONCILE_WEEKDAY - (int) $current->format('N') + 7) % 7) . ' days');
        if ($candidate <= $current) {
            $candidate = $candidate->modify('+7 days');
        }
        return $candidate->setTime(self::RECONCILE_HOUR, 0, 0)->getTimestamp();
    }

    public static function run_scheduled_reconcile(?int $now = null): array {
        if (function_exists('as_schedule_single_action') && function_exists('as_next_scheduled_action')
            && !as_next_scheduled_action(self::RECONCILE_HOOK, array(), self::GROUP)) {
            as_schedule_single_action(self::next_reconcile_timestamp($now), self::RECONCILE_HOOK, array(), self::GROUP);
        }
        return self::run_full_reconcile(false);
    }

    public static function handle_reconcile_now(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }
        check_admin_referer('hci_reconcile_now');
        $summary = self::run_full_reconcile(true);
        wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer-sync', 'hci_notice' => !empty($summary['success']) ? 'reconciled' : 'reconcile_failed'), admin_url('admin.php')));
        exit;
    }

    /**
     * «تطبیق کامل»: فقط محصولات Import‌شده، بدون وابستگی به Cursor، قیمت/موجودی/
     * وضعیت هر کدام با مبدا مقایسه و اصلاح می‌شود (دسته‌های ۵۰تایی، یک درخواست
     * برای هر دسته). Cursor و شمارنده Retry را لمس نمی‌کند.
     */
    public static function run_full_reconcile(bool $manual = true): array {
        $started_at = current_time('mysql', true);
        set_transient(self::RUNNING_TRANSIENT, time(), self::RUNNING_TTL);
        $summary = array(
            'started_at' => $started_at,
            'manual' => $manual,
            'success' => true,
            'checked' => 0,
            'price_updated' => 0,
            'stock_updated' => 0,
            'deactivated' => 0,
            'errors' => 0,
            'missing' => 0,
            'skipped_manual' => 0,
            'message' => '',
            'kind' => 'reconcile',
            'cursor_before' => (string) get_option(self::CURSOR_OPTION, ''),
            'cursor_advanced' => false,
            'error_samples' => array(),
        );

        HCI_DB::reconcile_removed();
        $parent_by_source_id = array();
        foreach (HCI_DB::get_imported_parent_rows() as $prow) {
            $parent_by_source_id[(int) $prow['source_product_id']] = $prow;
        }
        $imported_variations = HCI_DB::get_imported_variation_rows_for_parents(array_keys($parent_by_source_id));

        foreach (array_chunk(array_keys($parent_by_source_id), self::RECONCILE_CHUNK) as $chunk) {
            $batch = HCI_Source_Client::get_products_batch($chunk);
            if (!$batch['success']) {
                $summary['success'] = false;
                $summary['errors']++;
                $summary['code'] = !empty($batch['not_supported']) ? 'reconcile_unsupported' : (!empty($batch['blocked']) ? 'blocked' : 'fetch_failed');
                $summary['message'] = !empty($batch['not_supported'])
                    ? 'افزونه سایت هی‌مد باید آپدیت شود تا بررسی کامل کار کند.'
                    : 'دریافت اطلاعات از هی‌مد ناموفق بود: ' . $batch['message'];
                break;
            }
            $counts = self::apply_items($batch['items'], $parent_by_source_id, $imported_variations);
            foreach (array('checked', 'price_updated', 'stock_updated', 'deactivated', 'errors', 'skipped_manual') as $key) {
                $summary[$key] += $counts[$key];
            }
            $summary['error_samples'] = array_slice(array_merge($summary['error_samples'], $counts['error_samples']), 0, 5);
            $summary['missing'] += count($batch['missing']);
        }

        delete_transient(self::RUNNING_TRANSIENT);
        $summary['finished_at'] = current_time('mysql', true);
        self::push_history($summary);
        update_option(self::RECONCILE_SUMMARY_OPTION, $summary, false);
        return $summary;
    }

    /**
     * اجرای نوبت ۰۶:۰۰: اول نوبت بعدی را روی ۰۶:۰۰ فردا می‌گذارد (تا حتی اگر
     * اجرا وسط کار قطع شد زنجیره نشکند)، شمارنده Retry را برای امروز صفر
     * می‌کند و بعد سینک را اجرا می‌کند.
     */
    public static function run_scheduled_slot(?int $now = null): array {
        if (function_exists('as_schedule_single_action') && function_exists('as_next_scheduled_action')
            && !as_next_scheduled_action(self::SLOT_HOOK, array(), self::GROUP)) {
            as_schedule_single_action(self::next_slot_timestamp($now), self::SLOT_HOOK, array(), self::GROUP);
        }
        update_option(self::RETRY_COUNT_OPTION, 0, false);
        return self::run_daily_sync(false, 'scheduled');
    }

    public static function admin_menu(): void {
        add_submenu_page('heymode-client-importer', 'بروزرسانی قیمت و موجودی', 'بروزرسانی قیمت و موجودی', self::CAPABILITY, 'heymode-client-importer-sync', array(__CLASS__, 'render_page'));
    }

    public static function handle_sync_now(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }
        check_admin_referer('hci_sync_now');
        self::run_daily_sync(true);
        wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer-sync', 'hci_notice' => 'synced'), admin_url('admin.php')));
        exit;
    }

    /**
     * «برگرداندن به بروزرسانی خودکار»: علامت دستی موردهای انتخابی پاک و همان‌ها بلافاصله با هی‌مد یکی می‌شوند
     * (همان مسیر بروزرسانی تکی/گروهی: دریافت وضعیت تازه‌ی والدهایشان و اعمال با apply_items). موردهای دیگری که هنوز
     * علامت دارند (مثل محصول B) با گزینه‌ی «به حال خودش بگذار» همچنان رد می‌شوند. اگر دریافت از هی‌مد ناموفق باشد،
     * هیچ علامتی پاک نمی‌شود.
     *
     * @param int[] $dest_ids شناسه‌ی محصول یا تنوع در فروشگاه
     * @return array<string,mixed>
     */
    public static function return_to_auto(array $dest_ids): array {
        $dest_ids = array_values(array_unique(array_filter(array_map('intval', $dest_ids))));
        $result = array('success' => true, 'returned' => count($dest_ids), 'checked' => 0, 'price_updated' => 0, 'stock_updated' => 0, 'deactivated' => 0, 'errors' => 0, 'skipped_manual' => 0, 'code' => '');
        if (!$dest_ids) {
            return $result;
        }
        $source_ids = array();
        foreach ($dest_ids as $id) {
            $product = wc_get_product($id);
            $owner = $product && $product->get_type() === 'variation' ? (int) $product->get_parent_id() : $id;
            $sid = (int) get_post_meta($owner, HCI_Import::SOURCE_PRODUCT_META_KEY, true);
            if ($sid > 0) {
                $source_ids[$sid] = $sid;
            }
        }
        $items = array();
        foreach (array_chunk(array_values($source_ids), self::RECONCILE_CHUNK) as $chunk) {
            $batch = HCI_Source_Client::get_products_batch($chunk);
            if (!$batch['success']) {
                return array_merge($result, array('success' => false, 'returned' => 0, 'code' => !empty($batch['blocked']) ? 'blocked' : (!empty($batch['not_supported']) ? 'reconcile_unsupported' : 'fetch_failed')));
            }
            $items = array_merge($items, (array) $batch['items']);
        }
        foreach ($dest_ids as $id) {
            HCI_Manual::clear($id);
            // قیمتِ فعلی مبنای مقایسه می‌شود تا همین الان دوباره «تغییر دستی» دیده نشود و بروزرسانی بنویسد.
            $current = wc_get_product($id);
            if ($current) {
                HCI_Manual::remember_written_price($id, (string) $current->get_regular_price());
            }
        }
        $parent_by_source_id = array();
        foreach (HCI_DB::get_imported_parent_rows() as $prow) {
            $parent_by_source_id[(int) $prow['source_product_id']] = $prow;
        }
        $variations = HCI_DB::get_imported_variation_rows_for_parents(array_keys($parent_by_source_id));
        $counts = HCI_Manual::silently(static fn () => self::apply_items($items, $parent_by_source_id, $variations));
        foreach (array('checked', 'price_updated', 'stock_updated', 'deactivated', 'errors', 'skipped_manual') as $key) {
            $result[$key] = (int) $counts[$key];
        }
        return $result;
    }

    public static function handle_manual_return(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }
        check_admin_referer('hci_manual_return');
        $scope = isset($_POST['scope']) ? sanitize_key(wp_unslash($_POST['scope'])) : 'selected';
        $ids = $scope === 'all' ? HCI_Manual::marked_ids() : array_map('intval', (array) wp_unslash($_POST['ids'] ?? array()));
        $notice = 'manual_none';
        if ($ids) {
            $result = self::return_to_auto($ids);
            set_transient('hci_manual_result_' . get_current_user_id(), $result, 5 * MINUTE_IN_SECONDS);
            $notice = !empty($result['success']) ? 'manual_returned' : 'manual_failed';
        }
        wp_safe_redirect(add_query_arg(array('page' => 'heymode-client-importer-sync', 'hci_notice' => $notice), admin_url('admin.php')));
        exit;
    }

    public static function to_persian_digits(string $text): string {
        return HCI_UI::digits($text);
    }

    /**
     * زمان را به فارسی روزمره و به وقت تهران می‌نویسد: «امروز ساعت ۰۹:۰۱»،
     * «دیروز ساعت ۰۶:۰۰»، «فردا ساعت ۰۶:۰۰» یا تاریخ شمسی برای روزهای دیگر.
     */
    public static function format_friendly_time(int $timestamp, ?int $now = null): string {
        return HCI_UI::friendly_time($timestamp, $now);
    }

    // ------------------------------------------------------------------ پیام‌های ساده‌ی خطا

    /**
     * جدول مرکزی «کد خطا ← جمله‌ی ساده و راه‌حل». هیچ پیام خامی به کاربر نشان داده نمی‌شود.
     * @var array<string,string>
     */
    public const FAILURE_TEXT = array(
        'blocked' => 'اتصال شما توسط هی‌مد قطع شده است و تا فعال شدن دوباره چیزی در فروشگاه شما تغییر نمی‌کند. با پشتیبانی هی‌مد تماس بگیرید.',
        'deferred' => 'هی‌مد در حال بروزرسانی اطلاعات خودش است؛ چند دقیقه بعد خودکار دوباره امتحان می‌شود.',
        'rate_limited' => 'هی‌مد موقتاً تعداد درخواست‌ها را محدود کرده است. چند دقیقه بعد دوباره امتحان کنید.',
        'fetch_failed' => 'ارتباط با هی‌مد برقرار نشد. چند دقیقه بعد دوباره امتحان کنید؛ اگر تکرار شد با پشتیبانی هی‌مد تماس بگیرید.',
        'reconcile_unsupported' => 'بخش بررسی کامل در هی‌مد هنوز آماده نیست. با پشتیبانی هی‌مد تماس بگیرید.',
        'partial_errors' => 'بعضی محصولات بروز نشدند. در بروزرسانی بعدی خودکار دوباره امتحان می‌شوند؛ اگر تکرار شد با پشتیبانی هی‌مد تماس بگیرید.',
        'unknown' => 'بروزرسانی کامل نشد. چند دقیقه بعد دوباره امتحان کنید؛ اگر تکرار شد با پشتیبانی هی‌مد تماس بگیرید.',
    );

    /** کد خطای یک اجرا؛ برای اجراهای قدیمی که کد ندارند از روی نشانه‌های دیگر حدس زده می‌شود. */
    public static function failure_code(array $row): string {
        $code = (string) ($row['code'] ?? '');
        if (isset(self::FAILURE_TEXT[$code])) {
            return $code;
        }
        if (!empty($row['blocked'])) {
            return 'blocked';
        }
        if (!empty($row['deferred'])) {
            return 'deferred';
        }
        $message = (string) ($row['message'] ?? '');
        if (strpos($message, 'باید آپدیت شود') !== false) {
            return 'reconcile_unsupported';
        }
        if (strpos($message, 'ناموفق بود') !== false || strpos($message, 'ارتباط') !== false) {
            return 'fetch_failed';
        }
        if (!empty($row['success']) && (int) ($row['errors'] ?? 0) > 0) {
            return 'partial_errors';
        }
        return 'unknown';
    }

    /** جمله‌ی ساده‌ی مشکل یک اجرا (یا رشته‌ی خالی اگر مشکلی نبود). */
    public static function explain_failure(array $row): string {
        $ok = !empty($row['success']) && (int) ($row['errors'] ?? 0) === 0;
        if ($ok) {
            return '';
        }
        return self::FAILURE_TEXT[self::failure_code($row)];
    }

    /** @return array{0:string,1:string} [برچسب فارسی، رنگ: ok|warn|error] */
    public static function result_label(array $row): array {
        if (!empty($row['deferred'])) {
            return array('ناتمام', 'warn');
        }
        if (empty($row['success'])) {
            return array('ناموفق', 'error');
        }
        return (int) ($row['errors'] ?? 0) > 0 ? array('ناتمام', 'warn') : array('موفق', 'ok');
    }

    public static function kind_label(string $kind): string {
        $labels = array('scheduled' => 'خودکار', 'manual' => 'دستی', 'reconcile' => 'بررسی کامل', 'retry' => 'تلاش دوباره خودکار');
        return $labels[$kind] ?? 'خودکار';
    }

    public static function is_running(): bool {
        return get_transient(self::RUNNING_TRANSIENT) !== false;
    }

    /**
     * خلاصه‌ی آخرین بروزرسانی به جمله‌های ساده (بدون اصطلاح فنی).
     * @return string[]
     */
    public static function describe_changes(?array $summary): array {
        if (!is_array($summary)) {
            return array('هنوز بروزرسانی‌ای انجام نشده است.');
        }
        if (empty($summary['success'])) {
            return array('آخرین تلاش برای بروزرسانی انجام نشد. برنامه چند دقیقه بعد خودکار دوباره تلاش می‌کند و تا آن موقع قیمت و موجودی فروشگاه شما دست‌نخورده می‌ماند.');
        }
        $lines = array();
        $price = (int) ($summary['price_updated'] ?? 0);
        $stock = (int) ($summary['stock_updated'] ?? 0);
        $gone = (int) ($summary['deactivated'] ?? 0);
        $errors = (int) ($summary['errors'] ?? 0);
        if ($price > 0) {
            $lines[] = self::to_persian_digits((string) $price) . ' محصول قیمتشان تغییر کرد.';
        }
        if ($stock > 0) {
            $lines[] = self::to_persian_digits((string) $stock) . ' محصول موجودی‌اش تغییر کرد.';
        }
        if ($gone > 0) {
            $lines[] = self::to_persian_digits((string) $gone) . ' محصول دیگر در هی‌مد فروخته نمی‌شود و در فروشگاه شما ناموجود شد.';
        }
        if ($errors > 0) {
            $lines[] = self::to_persian_digits((string) $errors) . ' محصول به‌روز نشد؛ در بروزرسانی بعدی دوباره امتحان می‌شود.';
        }
        if (!$lines) {
            $lines[] = 'در آخرین بروزرسانی چیزی برای تغییر نبود.';
        }
        return $lines;
    }

    /**
     * محتوای کارت بزرگ وضعیت.
     *
     * @param int|null $last_ok_ts آخرین بروزرسانی موفق
     * @return array{state:string,icon:string,title:string,lines:string[],busy:bool}
     */
    public static function status_view(?array $summary, ?int $last_ok_ts, ?int $next_ts, bool $running, ?int $now = null): array {
        $last_line = $last_ok_ts ? 'آخرین بروزرسانی: ' . HCI_UI::friendly_time($last_ok_ts, $now) : 'آخرین بروزرسانی: هنوز انجام نشده';
        $next_line = 'بروزرسانی بعدی: ' . ($next_ts ? HCI_UI::friendly_time($next_ts, $now) : 'هنوز زمان‌بندی نشده');

        if ($running) {
            return array('state' => 'busy', 'icon' => '↻', 'title' => 'در حال بروزرسانی…', 'lines' => array('لطفاً صبر کنید؛ چند لحظه طول می‌کشد.', $last_line), 'busy' => true);
        }
        if (!is_array($summary) && !$last_ok_ts) {
            return array('state' => 'idle', 'icon' => '•', 'title' => 'هنوز بروزرسانی انجام نشده', 'lines' => array($next_line), 'busy' => false);
        }
        $failed = is_array($summary) && (empty($summary['success']) || (int) ($summary['errors'] ?? 0) > 0);
        if ($failed) {
            return array(
                'state' => 'warn',
                'icon' => '!',
                'title' => 'آخرین بروزرسانی کامل نشد',
                'lines' => array(self::explain_failure($summary), $last_line, $next_line),
                'busy' => false,
            );
        }
        return array('state' => 'ok', 'icon' => '✓', 'title' => 'همه چیز به‌روز است', 'lines' => array($last_line, $next_line), 'busy' => false);
    }

    /** آیکون خط‌های کارت وضعیت (از روی آغاز جمله). */
    private static function line_icon(string $line): string {
        if (strpos($line, 'آخرین بروزرسانی') === 0) {
            return 'history';
        }
        if (strpos($line, 'بروزرسانی بعدی') === 0) {
            return 'schedule';
        }
        return 'info';
    }

    private static function status_note(string $kind, string $message, string $icon, bool $alert = false): string {
        return '<div class="hci-note hci-note--' . esc_attr($kind) . '" role="' . ($alert ? 'alert' : 'status') . '">' . HCI_UI::icon($icon) . '<div>' . $message . '</div></div>';
    }

    public static function render_page(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }
        $notice = isset($_GET['hci_notice']) ? sanitize_key(wp_unslash($_GET['hci_notice'])) : '';
        $cursor = (string) get_option(self::CURSOR_OPTION, '');
        $summary = get_option(self::SUMMARY_OPTION, null);
        $summary = is_array($summary) ? $summary : null;
        $next_run = function_exists('as_next_scheduled_action') ? as_next_scheduled_action(self::SLOT_HOOK, array(), self::GROUP) : false;
        $last_ts = $cursor !== '' ? strtotime($cursor . ' UTC') : false;
        HCI_DB::reconcile_removed_throttled();
        $imported_count = count(HCI_DB::get_imported_parent_rows());
        $blocked = HCI_Connection::is_blocked();
        $running = self::is_running();
        $view = self::status_view($summary, $last_ts ?: null, $next_run ? (int) $next_run : null, $running);
        $status_icons = array('ok' => 'check_circle', 'busy' => 'sync', 'warn' => 'warning', 'idle' => 'schedule');

        HCI_UI::page_open('بروزرسانی قیمت و موجودی', 'قیمت و موجودی محصولاتی که از هی‌مد وارد کرده‌اید، خودکار با هی‌مد یکی می‌ماند.', 'sync', '', 'sync');
        HCI_Admin::render_cleanup_notice();

        if ($blocked) {
            echo self::status_note('warn', esc_html(HCI_Connection::blocked_message()), 'block', true);
        }
        if ($notice === 'reconciled') {
            $rs = get_option(self::RECONCILE_SUMMARY_OPTION, null);
            $changes = is_array($rs) ? (int) ($rs['price_updated'] ?? 0) + (int) ($rs['stock_updated'] ?? 0) + (int) ($rs['deactivated'] ?? 0) : 0;
            echo self::status_note('ok', 'بررسی کامل انجام شد'
                . (is_array($rs) ? ' — ' . esc_html(HCI_UI::number((int) ($rs['checked'] ?? 0))) . ' مورد بررسی و ' . esc_html(HCI_UI::number($changes)) . ' تغییر اعمال شد.' : '.'), 'check_circle');
        } elseif ($notice === 'reconcile_failed') {
            $rs = get_option(self::RECONCILE_SUMMARY_OPTION, null);
            echo self::status_note('warn', 'بررسی کامل انجام نشد. ' . esc_html(self::explain_failure(is_array($rs) ? $rs : array())), 'warning', true);
        } elseif ($notice === 'manual_returned' || $notice === 'manual_failed' || $notice === 'manual_none') {
            $mr = get_transient('hci_manual_result_' . get_current_user_id());
            delete_transient('hci_manual_result_' . get_current_user_id());
            if ($notice === 'manual_none') {
                echo self::status_note('info', 'محصولی انتخاب نشده بود.', 'info');
            } elseif ($notice === 'manual_failed') {
                echo self::status_note('warn', 'محصولی برنگشت. ' . esc_html(self::explain_failure(is_array($mr) ? $mr : array())), 'warning', true);
            } else {
                $mr = is_array($mr) ? $mr : array();
                echo self::status_note('ok', esc_html(HCI_UI::number((int) ($mr['returned'] ?? 0)) . ' مورد به بروزرسانی خودکار برگشت و همین الان بروز شد: قیمت ' . HCI_UI::number((int) ($mr['price_updated'] ?? 0)) . ' و موجودی ' . HCI_UI::number((int) ($mr['stock_updated'] ?? 0)) . ' مورد تغییر کرد.'), 'check_circle');
            }
        } elseif ($notice === 'synced') {
            $ok = $summary !== null && !empty($summary['success']) && (int) ($summary['errors'] ?? 0) === 0;
            echo $ok
                ? self::status_note('ok', 'بروزرسانی انجام شد.', 'check_circle')
                : self::status_note('warn', 'بروزرسانی کامل نشد. ' . esc_html(self::explain_failure($summary ?? array())), 'warning', true);
        }
        ?>
        <section class="hci-status hci-status--<?php echo esc_attr($view['state']); ?>" role="status" aria-live="polite">
            <div class="hci-status__icon"><?php echo HCI_UI::icon($status_icons[$view['state']] ?? 'info', $view['busy'] ? 'hci-spin' : ''); ?></div>
            <div class="hci-status__body">
                <h2 class="hci-status__title"><?php echo esc_html($view['title']); ?></h2>
                <div class="hci-status__lines">
                    <?php foreach ($view['lines'] as $line) : ?>
                        <p><?php echo HCI_UI::icon(self::line_icon($line)); ?><?php echo esc_html($line); ?></p>
                    <?php endforeach; ?>
                </div>
                <?php if ($view['busy']) : ?>
                    <div class="hci-progress" role="progressbar" aria-label="در حال بروزرسانی"><span></span></div>
                <?php endif; ?>
            </div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="hci-sync-form" class="hci-status__action">
                <input type="hidden" name="action" value="hci_sync_now">
                <?php wp_nonce_field('hci_sync_now'); ?>
                <button type="submit" class="hci-btn hci-btn--primary" id="hci-sync-btn"<?php echo $running ? ' disabled' : ''; ?>><?php echo HCI_UI::icon('sync'); ?><?php echo $running ? 'در حال بروزرسانی…' : 'بروزرسانی همین الان'; ?></button>
                <span id="hci-sync-msg" class="hci-help" role="status" style="margin:0"></span>
            </form>
        </section>

        <section class="hci-panel" aria-labelledby="hci-how-title">
            <div class="hci-panel__head" style="margin-bottom:12px"><h2 class="hci-panel__title" id="hci-how-title"><?php echo HCI_UI::icon('info'); ?>بروزرسانی چه کار می‌کند؟</h2></div>
            <p>هر روز صبح ساعت <?php echo esc_html(HCI_UI::digits((string) self::DAILY_HOUR)); ?>، قیمت و موجودی محصولاتی که از هی‌مد وارد کرده‌اید با هی‌مد یکی می‌شود. نام، عکس و توضیحات محصول هرگز تغییر نمی‌کند. اگر محصولی در هی‌مد تمام شود یا حذف شود، در سایت شما «ناموجود» می‌شود و پاک نمی‌شود.</p>
            <?php $manual_count = HCI_Manual::count(); ?>
            <div class="hci-note hci-note--warn hci-note--inline" style="margin-bottom:0"><?php echo HCI_UI::icon('notifications_active'); ?><div><strong>نکته مهم:</strong>
                <?php if (HCI_Manual::is_keep()) : ?>
                    محصولاتی که قیمت یا موجودی‌شان را خودتان تغییر دهید بروزرسانی نمی‌شوند. الان <?php echo esc_html(HCI_UI::number($manual_count)); ?> محصول در این حالت است. <a href="#hci-manual-list">دیدن فهرست</a>
                <?php else : ?>
                    اگر قیمت یکی از این محصولات را خودتان در ووکامرس تغییر دهید، در بروزرسانی بعدی دوباره طبق فرمول قیمت‌گذاری برمی‌گردد.
                <?php endif; ?>
            </div></div>
        </section>

        <h2 class="hci-section-title" style="margin-top:0">در آخرین بروزرسانی چه شد؟</h2>
        <?php if ($summary !== null && !empty($summary['success'])) : ?>
            <?php $errs = (int) ($summary['errors'] ?? 0); ?>
            <div class="hci-stats">
                <div class="hci-stat"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number($imported_count)); ?></span><span class="hci-stat__label">محصول از هی‌مد در فروشگاه شما</span></div>
                <div class="hci-stat"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number((int) ($summary['checked'] ?? 0))); ?></span><span class="hci-stat__label">مورد بررسی شد</span></div>
                <div class="hci-stat hci-stat--blue"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number((int) ($summary['price_updated'] ?? 0))); ?></span><span class="hci-stat__label">قیمت تغییر کرد</span></div>
                <div class="hci-stat hci-stat--warn"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number((int) ($summary['stock_updated'] ?? 0))); ?></span><span class="hci-stat__label">موجودی تغییر کرد</span></div>
                <div class="hci-stat"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number((int) ($summary['deactivated'] ?? 0))); ?></span><span class="hci-stat__label">ناموجود شد</span></div>
                <div class="hci-stat <?php echo $errs > 0 ? 'hci-stat--warn' : 'hci-stat--ok'; ?>"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number($errs)); ?></span><span class="hci-stat__label">مشکل داشت</span></div>
                <?php if (HCI_Manual::is_keep() || (int) ($summary['skipped_manual'] ?? 0) > 0) : ?>
                    <div class="hci-stat hci-stat--warn"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number((int) ($summary['skipped_manual'] ?? 0))); ?></span><span class="hci-stat__label">محصول رد شد چون خودتان تغییرش داده‌اید</span></div>
                <?php endif; ?>
            </div>
            <?php if ($errs > 0) : ?>
                <?php echo self::status_note('warn', esc_html(self::FAILURE_TEXT['partial_errors']), 'warning'); ?>
            <?php endif; ?>
        <?php else : ?>
            <div class="hci-stats">
                <div class="hci-stat"><span class="hci-stat__num"><?php echo esc_html(HCI_UI::number($imported_count)); ?></span><span class="hci-stat__label">محصول از هی‌مد در فروشگاه شما</span></div>
            </div>
            <p class="hci-help" style="margin:0 0 24px"><?php echo esc_html($summary === null ? 'هنوز بروزرسانی‌ای انجام نشده است.' : 'در آخرین تلاش چیزی تغییر نکرد؛ قیمت و موجودی فروشگاه شما دست‌نخورده است.'); ?></p>
        <?php endif; ?>

        <?php self::render_manual_card(); ?>

        <details class="hci-details">
            <summary><?php echo HCI_UI::icon('help'); ?>بیشتر بدانید <span class="hci-details__more">مشاهده جزئیات <?php echo HCI_UI::icon('expand_more'); ?></span></summary>
            <div class="hci-details__body">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="hci-reconcile-form" class="hci-subpanel">
                    <span class="hci-subpanel__icon"><?php echo HCI_UI::icon('find_in_page'); ?></span>
                    <div class="hci-subpanel__text">
                        <h3>بررسی کامل همه‌ی محصولات</h3>
                        <p><strong>چه موقع لازم است؟</strong> وقتی حس می‌کنید قیمت یا موجودی جایی درست نیست.</p>
                        <p><strong>چه کار می‌کند؟</strong> قیمت و موجودی همه‌ی محصولات واردشده را یک‌بار دیگر با هی‌مد مقایسه و درست می‌کند.</p>
                        <p><strong>چقدر طول می‌کشد؟</strong> چند دقیقه. صفحه را نبندید یا بعداً برگردید. این بررسی خودکار هم هر هفته <?php echo esc_html(HCI_UI::weekday_plural(self::RECONCILE_WEEKDAY)); ?> انجام می‌شود.</p>
                        <span id="hci-reconcile-msg" class="hci-help" role="status"></span>
                    </div>
                    <input type="hidden" name="action" value="hci_reconcile_now">
                    <?php wp_nonce_field('hci_reconcile_now'); ?>
                    <button type="submit" class="hci-btn" id="hci-reconcile-btn"<?php echo $running ? ' disabled' : ''; ?>><?php echo HCI_UI::icon('find_in_page'); ?>بررسی کامل همه محصولات</button>
                </form>
                <h3 class="hci-panel__title" style="margin:0 0 12px"><?php echo HCI_UI::icon('history'); ?>تاریخچه‌ی بروزرسانی‌ها</h3>
                <?php self::render_history_table(); ?>
            </div>
        </details>
        <?php
        HCI_UI::page_close();
    }

    private const MANUAL_PER_PAGE = 20;

    /** کارت «محصولاتی که خودتان تغییر داده‌اید» (فقط با گزینه‌ی «به حال خودش بگذار» یا وقتی علامتی هست). */
    private static function render_manual_card(): void {
        $count = HCI_Manual::count();
        if (!HCI_Manual::is_keep() && $count === 0) {
            return;
        }
        $search = isset($_GET['hci_ms']) ? sanitize_text_field(wp_unslash($_GET['hci_ms'])) : '';
        $page = isset($_GET['hci_mp']) ? max(1, (int) $_GET['hci_mp']) : 1;
        $data = HCI_Manual::rows($search, $page, self::MANUAL_PER_PAGE);
        $base = admin_url('admin.php?page=heymode-client-importer-sync');
        ?>
        <section class="hci-panel" id="hci-manual-list" aria-labelledby="hci-manual-title">
            <div class="hci-panel__head">
                <h2 class="hci-panel__title" id="hci-manual-title"><?php echo HCI_UI::icon('lock'); ?>محصولاتی که خودتان تغییر داده‌اید</h2>
                <span class="hci-chip hci-chip--warn"><?php echo esc_html(HCI_UI::number($count)); ?> مورد</span>
            </div>
            <?php if ($count === 0) : ?>
                <p class="hci-help" style="margin:0">هیچ محصولی را خودتان تغییر نداده‌اید یا همه‌شان بروزرسانی می‌شوند.</p>
            <?php else : ?>
                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="hci-field" style="max-width:none;margin-bottom:16px;display:flex;gap:8px;flex-wrap:wrap">
                    <input type="hidden" name="page" value="heymode-client-importer-sync">
                    <label class="screen-reader-text" for="hci_ms">جستجو در نام یا کد محصول</label>
                    <input type="text" id="hci_ms" name="hci_ms" value="<?php echo esc_attr($search); ?>" placeholder="جستجو در نام یا کد محصول" style="max-width:360px">
                    <button type="submit" class="hci-btn">جستجو</button>
                </form>
                <?php if (!$data['rows']) : ?>
                    <p class="hci-help">محصولی با این جستجو پیدا نشد.</p>
                <?php else : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" id="hci-manual-form">
                    <input type="hidden" name="action" value="hci_manual_return">
                    <?php wp_nonce_field('hci_manual_return'); ?>
                    <div class="hci-table-wrap">
                    <table class="hci-table" id="hci-manual-table">
                        <thead><tr><th><span class="screen-reader-text">انتخاب</span></th><th>نام</th><th>چه چیزی تغییر کرده</th><th>زمان تغییر</th><th>قیمت فعلی در سایت شما</th><th>قیمت طبق هی‌مد و فرمول</th></tr></thead>
                        <tbody>
                        <?php foreach ($data['rows'] as $row) : ?>
                            <tr>
                                <td data-label=""><input type="checkbox" name="ids[]" value="<?php echo esc_attr((string) $row['id']); ?>" aria-label="انتخاب <?php echo esc_attr($row['name']); ?>"></td>
                                <td data-label="نام"><a href="<?php echo esc_url(admin_url('post.php?post=' . (int) $row['owner_id'] . '&action=edit')); ?>"><?php echo esc_html($row['name']); ?></a>
                                    <?php if ($row['inactive']) : ?><br><span class="hci-tag hci-tag--warn"><?php echo HCI_UI::icon('warning'); ?>در هی‌مد دیگر موجود نیست</span><?php endif; ?></td>
                                <td data-label="چه چیزی تغییر کرده"><?php if ($row['price'] > 0) : ?><span class="hci-tag hci-tag--info">قیمت</span> <?php endif; ?><?php if ($row['stock'] > 0) : ?><span class="hci-tag hci-tag--info">موجودی</span><?php endif; ?></td>
                                <td data-label="زمان تغییر"><?php echo esc_html(HCI_UI::jalali_date((int) $row['at'])); ?></td>
                                <td data-label="قیمت فعلی در سایت شما"><?php echo esc_html($row['current'] !== '' ? HCI_UI::price((float) $row['current']) : '—'); ?></td>
                                <td data-label="قیمت طبق هی‌مد و فرمول"><?php echo esc_html($row['source_price'] !== null ? HCI_UI::price((float) $row['source_price']) : 'هنوز مشخص نیست'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                    <div class="hci-actions" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px">
                        <button type="submit" name="scope" value="selected" class="hci-btn hci-btn--primary" id="hci-manual-selected"><?php echo HCI_UI::icon('sync'); ?>برگرداندن انتخاب‌شده‌ها به بروزرسانی خودکار</button>
                        <button type="submit" name="scope" value="all" class="hci-btn" id="hci-manual-all">برگرداندن همه</button>
                    </div>
                    <div class="hci-progress" id="hci-manual-progress" role="progressbar" aria-label="در حال بروزرسانی" hidden><span></span></div>
                </form>
                <?php if ($data['pages'] > 1) : ?>
                    <nav class="hci-pager" aria-label="صفحه‌بندی" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:16px">
                        <?php for ($p = 1; $p <= $data['pages']; $p++) : ?>
                            <a class="hci-btn<?php echo $p === $data['page'] ? ' hci-btn--primary' : ''; ?>" style="min-width:44px;padding:0 12px" href="<?php echo esc_url(add_query_arg(array('hci_ms' => $search, 'hci_mp' => $p), $base) . '#hci-manual-list'); ?>"<?php echo $p === $data['page'] ? ' aria-current="page"' : ''; ?>><?php echo esc_html(HCI_UI::number($p)); ?></a>
                        <?php endfor; ?>
                    </nav>
                <?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function render_history_table(): void {
        $history = self::get_history();
        $to_ts = static function ($utc): ?int {
            $ts = is_string($utc) && $utc !== '' ? strtotime($utc . ' UTC') : false;
            return $ts ? (int) $ts : null;
        };
        $num = static fn ($v): string => HCI_UI::number((int) $v);
        $result_icons = array('ok' => 'check_circle', 'warn' => 'warning', 'error' => 'error');
        ?>
        <div class="hci-table-wrap">
        <table class="hci-table" id="hci-history-table">
            <thead><tr><th>زمان</th><th>چه نوعی</th><th>نتیجه</th><th>چند محصول بررسی شد</th><th>قیمت تغییر کرد</th><th>موجودی تغییر کرد</th><th>ناموجود شد</th><th>مشکل</th><th>توضیح</th></tr></thead>
            <tbody>
            <?php if (!$history) : ?>
                <tr><td colspan="9" data-label="">هنوز بروزرسانی‌ای ثبت نشده است.</td></tr>
            <?php endif; ?>
            <?php foreach ($history as $row) : ?>
                <?php [$result_text, $result_class] = self::result_label($row); $started = $to_ts($row['started_at'] ?? ''); ?>
                <tr>
                    <td data-label="زمان"><?php echo esc_html($started ? HCI_UI::jalali_date($started) : '—'); ?></td>
                    <td data-label="چه نوعی"><span class="hci-tag hci-tag--kind"><?php echo esc_html(self::kind_label((string) ($row['kind'] ?? ''))); ?></span></td>
                    <td data-label="نتیجه"><span class="hci-tag hci-tag--<?php echo esc_attr($result_class); ?>"><?php echo HCI_UI::icon($result_icons[$result_class] ?? 'info'); ?><?php echo esc_html($result_text); ?></span></td>
                    <td data-label="چند محصول بررسی شد"><?php echo esc_html($num($row['checked'] ?? 0)); ?></td>
                    <td data-label="قیمت تغییر کرد"><?php echo esc_html($num($row['price_updated'] ?? 0)); ?></td>
                    <td data-label="موجودی تغییر کرد"><?php echo esc_html($num($row['stock_updated'] ?? 0)); ?></td>
                    <td data-label="ناموجود شد"><?php echo esc_html($num($row['deactivated'] ?? 0)); ?></td>
                    <td data-label="مشکل"><?php echo esc_html($num($row['errors'] ?? 0)); ?></td>
                    <td data-label="توضیح"><?php $why = self::explain_failure($row); echo esc_html($why !== '' ? $why : '—'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php
    }

    /**
     * موتور اصلی سینک — چه با Cron روزانه صدا زده شود چه دستی (Sync Now).
     * فقط قیمت/موجودی محصولات از قبل Import‌شده (طبق wp_hci_product_map) را
     * به‌روز می‌کند؛ هیچ محصول جدیدی هرگز اینجا ساخته نمی‌شود.
     */
    public static function run_daily_sync(bool $manual = false, string $kind = ''): array {
        if ($kind === '') {
            // اجرای Action Scheduler روی DAILY_HOOK یعنی Retry؛ WP-CLI/دکمه دستی manual است.
            $kind = $manual ? 'manual' : 'retry';
        }
        // Cursor از «قبل از شروع درخواست» گرفته می‌شود، نه بعد از پایان —
        // وگرنه تغییراتی که دقیقاً حین اجرای این درخواست در منبع رخ می‌دهند
        // (بین لحظه‌ی شروع و پایان) هرگز در Delta بعدی نمی‌آمدند.
        $request_started_at = current_time('mysql', true);
        set_transient(self::RUNNING_TRANSIENT, time(), self::RUNNING_TTL);
        $cursor = (string) get_option(self::CURSOR_OPTION, '');
        if ($cursor === '') {
            $cursor = '1970-01-01 00:00:00';
        }

        // قطع‌شده توسط هی‌مد (D1): هیچ تغییری در قیمت/موجودی/محصولات؛ فقط بررسی سبک
        // روزانه (یا دکمه دستی) برای فهمیدن فعال‌شدن دوباره، و بدون Retry.
        if (HCI_Connection::is_blocked() && $kind !== 'retry') {
            HCI_Connection::refresh(true);
        }
        if (HCI_Connection::is_blocked()) {
            return self::finish(array(
                'started_at' => $request_started_at,
                'manual' => $manual,
                'success' => false,
                'blocked' => true,
                'checked' => 0,
                'price_updated' => 0,
                'stock_updated' => 0,
                'deactivated' => 0,
                'errors' => 0,
                'message' => HCI_Connection::blocked_message(),
                'code' => 'blocked',
                'kind' => $kind,
                'cursor_before' => $cursor,
                'cursor_advanced' => false,
                'error_samples' => array(),
            ), false);
        }

        // Full Sync ساعت ۰۴:۰۰ مبدا ممکن است طول بکشد؛ اگر مبدا واقعاً در حال حرکت
        // است فقط «یک بار» (۵ دقیقه) صبر می‌کنیم و بعد بی‌خیال می‌شویم چون Cursor امن
        // است. اگر مبدا گیرکرده باشد (بیش از ۱۰ دقیقه بدون حرکت) اصلاً صبر نمی‌کنیم.
        // دستی هیچ‌وقت منتظر نمی‌ماند.
        if (!$manual && (int) get_option(self::RETRY_COUNT_OPTION, 0) < 1) {
            $health = HCI_Source_Client::get_source_health();
            if (!empty($health['success']) && $health['full_sync_status'] === 'running' && empty($health['stale'])) {
                self::schedule_retry();
                return self::finish(array(
                    'started_at' => $request_started_at,
                    'manual' => $manual,
                    'success' => false,
                    'deferred' => true,
                    'checked' => 0,
                    'price_updated' => 0,
                    'stock_updated' => 0,
                    'deactivated' => 0,
                    'errors' => 0,
                    'message' => 'هی‌مد در حال بروزرسانی اطلاعات خودش است؛ چند دقیقه بعد خودکار دوباره امتحان می‌شود.',
                    'code' => 'deferred',
                    'kind' => $kind,
                    'cursor_before' => $cursor,
                    'cursor_advanced' => false,
                    'error_samples' => array(),
                ), false);
            }
        }

        $result = HCI_Source_Client::get_delta_products($cursor);

        if (!$result['success']) {
            // Sync Now دستی از سهمیه Retry روزانه مصرف نمی‌کند؛ قطع‌شدن توسط هی‌مد هم Retry ندارد.
            if (!$manual && empty($result['blocked'])) {
                self::schedule_retry();
            }
            return self::finish(array(
                'started_at' => $request_started_at,
                'manual' => $manual,
                'success' => false,
                'checked' => 0,
                'price_updated' => 0,
                'stock_updated' => 0,
                'deactivated' => 0,
                'errors' => 1,
                'message' => !empty($result['blocked']) ? (string) $result['message'] : 'دریافت تغییرات از هی‌مد ناموفق بود: ' . ($result['message'] ?? ''),
                'blocked' => !empty($result['blocked']),
                'code' => !empty($result['blocked']) ? 'blocked' : (!empty($result['rate_limited']) ? 'rate_limited' : 'fetch_failed'),
                'kind' => $kind,
                'cursor_before' => $cursor,
                'cursor_advanced' => false,
                'error_samples' => array(),
            ), false);
        }

        // محصول پاک/Trash‌شده توسط مشتری نباید در شمارش و اعمال سینک بماند.
        HCI_DB::reconcile_removed();
        $imported_parents = HCI_DB::get_imported_parent_rows();
        $parent_by_source_id = array();
        foreach ($imported_parents as $prow) {
            $parent_by_source_id[(int) $prow['source_product_id']] = $prow;
        }
        $imported_variations = HCI_DB::get_imported_variation_rows_for_parents(array_keys($parent_by_source_id));

        $counts = self::apply_items((array) $result['items'], $parent_by_source_id, $imported_variations);
        $checked = $counts['checked'];
        $price_updated = $counts['price_updated'];
        $stock_updated = $counts['stock_updated'];
        $deactivated = $counts['deactivated'];
        $errors = $counts['errors'];
        $skipped_manual = $counts['skipped_manual'];
        $error_samples = $counts['error_samples'];

        // Cursor فقط وقتی جلو می‌رود که هیچ محصولی خطا نداده باشد؛ وگرنه
        // محصول خطادار دور بعد دوباره در Delta می‌آید (همان‌طور که پیام صفحه
        // می‌گوید «دوباره امتحان می‌شود»). اعمال دوباره بدون تغییر، بی‌ضرر است.
        $cursor_advanced = $errors === 0;
        if ($cursor_advanced) {
            update_option(self::CURSOR_OPTION, $request_started_at, false);
        }

        return self::finish(array(
            'started_at' => $request_started_at,
            'manual' => $manual,
            'success' => true,
            'checked' => $checked,
            'price_updated' => $price_updated,
            'stock_updated' => $stock_updated,
            'deactivated' => $deactivated,
            'errors' => $errors,
            'skipped_manual' => $skipped_manual,
            'message' => '',
            'kind' => $kind,
            'cursor_before' => $cursor,
            'cursor_advanced' => $cursor_advanced,
            'error_samples' => $error_samples,
        ), true);
    }

    /**
     * قاعده مشترک اعمال آیتم‌های مبدا (هم Delta روزانه هم تطبیق کامل).
     * @return array{checked:int,price_updated:int,stock_updated:int,deactivated:int,errors:int,error_samples:string[]}
     */
    private static function apply_items(array $items, array $parent_by_source_id, array $imported_variations): array {
        $checked = 0;
        $price_updated = 0;
        $stock_updated = 0;
        $deactivated = 0;
        $errors = 0;
        $skipped_manual = 0;
        $error_samples = array();
        $note = static function (Throwable $e) use (&$error_samples): void {
            if (count($error_samples) < 5) {
                $error_samples[] = mb_substr($e->getMessage(), 0, 200);
            }
        };

        foreach ($items as $item) {
            $source_id = (int) ($item['source_product_id'] ?? 0);
            $parent_row = $parent_by_source_id[$source_id] ?? null;

            $variation_rows = $imported_variations[$source_id] ?? array();
            $is_variable_parent = false;
            if ($parent_row) {
                $checked++;
                $parent_product = wc_get_product((int) $parent_row['dest_product_id']);
                $is_variable_parent = $variation_rows || ($parent_product && $parent_product->get_type() === 'variable');
                $parent_active = isset($item['is_active']) ? (bool) $item['is_active'] : true;

                $parent_manual = $is_variable_parent && HCI_Manual::parent_is_manual((int) $parent_row['dest_product_id']);
                if ($is_variable_parent && !$parent_active && !$parent_manual) {
                    // والد Variable در مبدا غیرفعال شد: مبدا تنوع‌هایش را در delta
                    // نمی‌فرستد، پس همه تنوع‌های وارد‌شده اینجا ناموجود می‌شوند.
                    try {
                        $deactivated += self::deactivate_variable_family($parent_row, $variation_rows) ? 1 : 0;
                    } catch (Throwable $e) {
                        $errors++;
                        $note($e);
                    }
                    continue;
                }

                if ($is_variable_parent) {
                    // والد Variable قیمت/موجودی مستقل ندارد؛ فقط از روی تنوع‌ها
                    // (refresh_variable_parent) حساب می‌شود. اگر والد دوباره فعال
                    // شده و delta تنوع‌ها را نیاورده، وضعیتشان تازه از مبدا می‌آید.
                    if (empty($item['variations']) && $parent_product && $parent_product->get_stock_status() === 'outofstock') {
                        $fresh = HCI_Source_Client::get_product($source_id);
                        if (!empty($fresh['success'])) {
                            $item['variations'] = (array) ($fresh['item']['variations'] ?? array());
                        } else {
                            $errors++;
                        }
                    }
                } else {
                    try {
                        $outcome = self::apply_item_update((int) $parent_row['dest_product_id'], $item);
                        $price_updated += $outcome['price_updated'] ? 1 : 0;
                        $stock_updated += $outcome['stock_updated'] ? 1 : 0;
                        $deactivated += $outcome['deactivated'] ? 1 : 0;
                        $skipped_manual += !empty($outcome['skipped_manual']) ? 1 : 0;
                    } catch (Throwable $e) {
                        $errors++;
                        $note($e);
                    }
                }
            }

            $variation_row_by_id = array();
            foreach ($variation_rows as $vrow) {
                $variation_row_by_id[(int) $vrow['source_variation_id']] = $vrow;
            }
            $any_variation_changed = false;
            foreach ((array) ($item['variations'] ?? array()) as $variation_item) {
                $source_variation_id = (int) ($variation_item['variation_id'] ?? 0);
                $vrow = $variation_row_by_id[$source_variation_id] ?? null;
                if (!$vrow) {
                    continue;
                }
                $checked++;
                try {
                    $outcome = self::apply_item_update((int) $vrow['dest_variation_id'], $variation_item);
                    $price_updated += $outcome['price_updated'] ? 1 : 0;
                    $stock_updated += $outcome['stock_updated'] ? 1 : 0;
                    $deactivated += $outcome['deactivated'] ? 1 : 0;
                    $skipped_manual += !empty($outcome['skipped_manual']) ? 1 : 0;
                    $any_variation_changed = $any_variation_changed || $outcome['price_updated'] || $outcome['stock_updated'] || $outcome['deactivated'];
                } catch (Throwable $e) {
                    $errors++;
                    $note($e);
                }
            }
            // وضعیت والد Variable از روی تنوع‌ها دوباره حساب می‌شود.
            if ($any_variation_changed && $parent_row && !HCI_Manual::parent_is_manual((int) $parent_row['dest_product_id'])) {
                try {
                    HCI_Import::refresh_variable_parent(
                        (int) $parent_row['dest_product_id'],
                        array_map(static fn (array $r): int => (int) $r['dest_variation_id'], $variation_rows)
                    );
                } catch (Throwable $e) {
                    $errors++;
                    $note($e);
                }
            }
        }

        return compact('checked', 'price_updated', 'stock_updated', 'deactivated', 'errors', 'error_samples', 'skipped_manual');
    }

    /**
     * همه تنوع‌های وارد‌شده یک والد Variable را ناموجود می‌کند و وضعیت والد را
     * از روی آن‌ها تازه می‌کند. خروجی: آیا چیزی واقعاً تغییر کرد.
     */
    private static function deactivate_variable_family(array $parent_row, array $variation_rows): bool {
        $changed = false;
        foreach ($variation_rows as $vrow) {
            $variation = wc_get_product((int) $vrow['dest_variation_id']);
            if ($variation && HCI_Manual::is_keep() && HCI_Manual::is_manual((int) $vrow['dest_variation_id'])) {
                HCI_Manual::remember_source((int) $vrow['dest_variation_id'], null, false);
                continue; // تنوعی که خودتان تغییر داده‌اید رد می‌شود
            }
            if ($variation && $variation->get_stock_status() !== 'outofstock') {
                $variation->set_stock_status('outofstock');
                HCI_Manual::silently(static fn () => $variation->save());
                $changed = true;
            }
        }
        $parent = wc_get_product((int) $parent_row['dest_product_id']);
        if ($parent && $parent->get_stock_status() !== 'outofstock') {
            $changed = true;
        }
        HCI_Manual::silently(static fn () => HCI_Import::refresh_variable_parent(
            (int) $parent_row['dest_product_id'],
            array_map(static fn (array $r): int => (int) $r['dest_variation_id'], $variation_rows)
        ));
        return $changed;
    }

    /**
     * برای دکمه «ریست داده‌ها»: شمارنده Retry را پاک می‌کند تا اگر Action
     * Scheduler هم مستقلاً پاک شده، یک زنجیره Backoff نیمه‌کاره باقی نماند
     * (اجرای بعدی از تلاش اول/۵ دقیقه شروع می‌شود، نه از جایی که رها شده بود).
     */
    public static function reset_retry_state(): void {
        delete_option(self::RETRY_COUNT_OPTION);
    }

    /**
     * ۳۰ اجرای آخر سینک (جدیدترین اول) — برای ریشه‌یابی «سینک درست کار نمی‌کند».
     * @return array<int,array<string,mixed>>
     */
    public static function get_history(): array {
        $history = get_option(self::HISTORY_OPTION, array());
        return is_array($history) ? array_values($history) : array();
    }

    private static function push_history(array $summary): void {
        $history = self::get_history();
        array_unshift($history, $summary);
        update_option(self::HISTORY_OPTION, array_slice($history, 0, self::HISTORY_LIMIT), false);
    }

    private static function finish(array $summary, bool $success): array {
        delete_transient(self::RUNNING_TRANSIENT);
        $summary['finished_at'] = current_time('mysql', true);
        self::push_history($summary);
        update_option(self::RETRY_COUNT_OPTION, $success ? 0 : (int) get_option(self::RETRY_COUNT_OPTION, 0), false);
        update_option(self::SUMMARY_OPTION, $summary, false);
        if ($success && class_exists('HCI_Report')) {
            HCI_Report::after_sync(); // ارسال گزارش فروش در پس‌زمینه؛ هرگز خطا یا تأخیر نمی‌آورد
        }
        return $summary;
    }

    /**
     * ۰۶:۰۰ (یا هر لحظه‌ای که Sync دستی/خودکار fail شود) → ۵ دقیقه بعد →
     * ۱۰ دقیقه‌ی دیگر (یعنی ۱۵ دقیقه از تلاش اول) → تسلیم تا اجرای بعدیِ
     * برنامه‌ریزی‌شده. Cursor در مسیر شکست اصلاً لمس نمی‌شود (بالاتر، فقط در
     * مسیر موفقیت update_option می‌شود)، پس این عملیات کاملاً Idempotent است.
     */
    private static function schedule_retry(): void {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        $retry_count = (int) get_option(self::RETRY_COUNT_OPTION, 0);
        if ($retry_count >= 2) {
            return;
        }
        $delay = $retry_count === 0 ? (5 * MINUTE_IN_SECONDS) : (10 * MINUTE_IN_SECONDS);
        update_option(self::RETRY_COUNT_OPTION, $retry_count + 1, false);
        as_schedule_single_action(time() + $delay, self::DAILY_HOOK, array(), self::GROUP);
    }

    /**
     * فقط Price/Stock را روی یک محصول/Variation مقصد به‌روز می‌کند — هرگز
     * نام/توضیح/تصویر/دسته‌بندی. اگر is_active=false باشد (محصول در منبع
     * غیرفعال/حذف/Draft شده)، فقط Out of Stock می‌شود و قیمت اصلاً لمس
     * نمی‌شود. فقط وقتی مقدار واقعاً تغییر کرده save() صدا زده می‌شود.
     */
    private static function apply_item_update(int $dest_id, array $item): array {
        $outcome = array('price_updated' => false, 'stock_updated' => false, 'deactivated' => false, 'skipped_manual' => false);
        if ($dest_id <= 0) {
            return $outcome;
        }
        $product = wc_get_product($dest_id);
        if (!$product) {
            return $outcome;
        }

        // تغییر دستی کارمند (با گزینه‌ی «به حال خودش بگذار»): قیمت و موجودی این مورد کاملاً رد می‌شود.
        if (HCI_Manual::should_skip($product, $item)) {
            $outcome['skipped_manual'] = true;
            return $outcome;
        }

        $is_active = array_key_exists('is_active', $item) ? (bool) $item['is_active'] : true;
        if (!$is_active) {
            if ($product->get_stock_status() !== 'outofstock') {
                $product->set_stock_status('outofstock');
                HCI_Manual::silently(static fn () => $product->save());
                $outcome['deactivated'] = true;
            }
            HCI_Manual::clear($dest_id);
            return $outcome;
        }

        $changed = false;

        $raw_price = HCI_Pricing::normalize_raw_price($item['price'] ?? null);
        if ($raw_price !== null) {
            $new_price = HCI_Pricing::format_store_price(HCI_Pricing::resolve_price((float) $raw_price));
            $current = (string) $product->get_regular_price();
            if ($current !== $new_price) {
                $product->set_regular_price($new_price);
                $product->set_price($new_price);
                $changed = true;
                // مقدار قبلی فقط به‌خاطر قالب (مثل «449991.0000») فرق داشت: بی‌صدا درست می‌شود و «تغییر قیمت» شمرده نمی‌شود.
                $outcome['price_updated'] = !(is_numeric($current) && HCI_Pricing::format_store_price((float) $current) === $new_price);
            }
        }

        // مبدا قدیمی (نه عدد، نه وضعیت): چیزی برای به‌روزرسانی موجودی نداریم.
        $stock_unknown = ($item['stock_quantity'] ?? null) === null && empty($item['stock_status']);
        if (array_key_exists('stock_quantity', $item) && !$stock_unknown) {
            // همان قاعده مشترک Import: stock_quantity=NULL یعنی مدیریت
            // موجودی در مبدا خاموش است — manage_stock را روشن نمی‌کند، فقط
            // stock_status خام مبدا را منعکس می‌کند (نه outofstock حدسی).
            $stock_changed = HCI_Import::apply_stock($product, $item['stock_quantity'] ?? null, $item['stock_status'] ?? null);
            if ($stock_changed) {
                $changed = true;
                $outcome['stock_updated'] = true;
            }
        }

        if ($changed) {
            HCI_Manual::silently(static fn () => $product->save());
        }
        if ($raw_price !== null) {
            HCI_Manual::remember_written_price($dest_id, (string) $product->get_regular_price());
        }
        // با گزینه‌ی «دوباره مطابق هی‌مد»، بروزرسانی بازنویسی کرده و علامت‌های دستی پاک می‌شوند.
        HCI_Manual::clear($dest_id);

        return $outcome;
    }
}
