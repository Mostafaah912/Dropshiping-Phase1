<?php

defined('ABSPATH') || exit;

final class HMW_Sync {
    private const FULL_STATE_OPTION = 'hmw_full_sync_state';
    private const CATEGORY_OPTION = 'hmw_source_category_map';
    private const LOCK_TRANSIENT = 'hmw_sync_lock';
    private const CRON_HOOK = 'hmw_daily_full_sync';
    private const CONTINUE_HOOK = 'hmw_full_continue';
    private const LEGACY_CRON_HOOK = 'hmw_daily_incremental_sync';
    private const LEGACY_CONTINUE_HOOK = 'hmw_incremental_continue';
    private const PER_PAGE = 100;
    private const STOP_MARGIN_MS = 2000;
    private const KICK_ACTION = 'hmw_full_kick';
    private const TOKEN_TTL = 120;
    private const LB_PENDING_OPTION = 'hmw_loopback_pending_since';
    private const LB_OK_OPTION = 'hmw_loopback_ok_at';
    private const LB_ERROR_OPTION = 'hmw_loopback_error';
    private const LB_FAIL_AFTER = 90;
    private const KICK_IDLE_SECONDS = 60;
    private const KICK_GUARD_TRANSIENT = 'hmw_kick_guard';
    private const KICK_GUARD_SECONDS = 30;

    private const STALE_SECONDS = 600;
    private const MAX_RUN_SECONDS = 21600;
    private const START_DAY_OPTION = 'hmw_full_start_day';
    private const ORPHANS_VERSION_OPTION = 'hmw_orphans_closed_ver';
    private const INCOMPLETE_NOTE_STUCK = 'این اجرا مدت زیادی بدون حرکت ماند و ناتمام بسته شد.';
    private const INCOMPLETE_NOTE_LONG = 'این اجرا بیش از ۶ ساعت طول کشید و ناتمام بسته شد.';

    private static bool $kick_checked = false;

    /** فقط برای تست: بودجه‌ی زمانی هر Tick (میلی‌ثانیه). */
    private static ?int $budget_override_ms = null;

    /** فقط برای تست: زمان فعلی ثابت/دستی. */
    private static ?int $now_override = null;

    public static function set_time_budget_for_tests(?int $ms): void {
        self::$budget_override_ms = $ms;
    }

    public static function set_now_for_tests(?int $ts): void {
        self::$now_override = $ts;
    }

    public static function now(): int {
        return self::$now_override ?? time();
    }

    public static function init(): void {
        add_action('wp_ajax_nopriv_' . self::KICK_ACTION, array(__CLASS__, 'ajax_kick'));
        add_action('wp_ajax_' . self::KICK_ACTION, array(__CLASS__, 'ajax_kick'));
        // هر درخواست واقعی (API مشتری‌ها، بازدید عادی، هر صفحه‌ی ادمین) بعد از ارسال پاسخ،
        // اگر Full Sync مدتی بی‌حرکت مانده باشد آن را دوباره راه می‌اندازد.
        add_action('shutdown', array(__CLASS__, 'on_shutdown'));

        // ردیف‌های قدیمیِ «در حال اجرا» که هیچ اجرای فعالی پشتشان نیست، یک بار بسته می‌شوند.
        if ((string) get_option(self::ORPHANS_VERSION_OPTION, '') !== HMW_VERSION) {
            self::close_orphan_logs();
            update_option(self::ORPHANS_VERSION_OPTION, HMW_VERSION, true);
        }
    }

    public static function reset_request_flags_for_tests(): void {
        self::$kick_checked = false;
    }

    public static function on_shutdown(): void {
        try {
            self::maybe_kick();
        } catch (\Throwable $e) {
            // راه‌انداز کمکی هرگز نباید پاسخ درخواست اصلی را خراب کند.
        }
    }

    /**
     * راه‌انداز دوم: اگر Full Sync در حال اجراست و بیش از ۶۰ ثانیه حرکتی نبوده،
     * یک Loopback غیرمسدودکننده می‌فرستد. فقط وقتی Loopback خراب است و میزبان
     * fastcgi_finish_request دارد، خودِ Tick بعد از ارسال پاسخ اجرا می‌شود؛ در هر دو حالت
     * پاسخ درخواست اصلی کند نمی‌شود.
     */
    public static function maybe_kick(): bool {
        if (self::$kick_checked) {
            return false;
        }
        self::$kick_checked = true;

        $action = isset($_REQUEST['action']) ? (string) $_REQUEST['action'] : '';
        if ($action === self::KICK_ACTION || $action === 'hmw_full_tick') {
            return false; // خودِ راه‌اندازها
        }

        $state = self::get_state();
        if (($state['status'] ?? 'idle') === 'running') {
            $last = (int) ($state['last_tick_at'] ?? ($state['started_ts'] ?? 0));
            if ((self::now() - $last) <= self::KICK_IDLE_SECONDS) {
                return false;
            }
        } elseif (!self::due_for_autostart($state)) {
            return false;
        }
        if (get_transient(self::KICK_GUARD_TRANSIENT)) {
            return false;
        }
        set_transient(self::KICK_GUARD_TRANSIENT, self::now(), self::KICK_GUARD_SECONDS);

        $can_finish = function_exists('fastcgi_finish_request');
        if ($can_finish) {
            fastcgi_finish_request(); // پاسخ مشتری همین‌جا کامل ارسال شده است
        }
        if (!self::loopback_status()['failed']) {
            self::dispatch_loopback();
            self::schedule_full_continue();
            return true;
        }
        self::schedule_full_continue();
        if ($can_finish) {
            self::drive('request');
            return true;
        }
        return false;
    }

    public static function activate(): void {
        HMW_DB::create_tables();
        self::ensure_options();
        self::ensure_cron_schedule();
        flush_rewrite_rules(false);
    }

    public static function deactivate(): void {
        self::clear_cron_schedule();
    }

    public static function ensure_options(): void {
        if (get_option(self::FULL_STATE_OPTION, null) === null) {
            add_option(self::FULL_STATE_OPTION, array('status' => 'idle'), '', false);
        }
    }

    public static function get_state(): array {
        $state = get_option(self::FULL_STATE_OPTION, array('status' => 'idle'));
        return is_array($state) ? $state : array('status' => 'idle');
    }

    public static function ensure_cron_schedule(): void {
        // پاک‌سازی رویدادهای نسخه‌های قبلی که Incremental را اجرا می‌کردند.
        self::unschedule_all(self::LEGACY_CRON_HOOK);
        self::unschedule_all(self::LEGACY_CONTINUE_HOOK);

        if (!wp_next_scheduled(self::CRON_HOOK)) {
            $tz = new DateTimeZone(HMW_TIMEZONE);
            $now = new DateTimeImmutable('now', $tz);
            $next = $now->setTime(4, 0, 0);
            if ($next <= $now) {
                $next = $next->modify('+1 day');
            }
            wp_schedule_event($next->getTimestamp(), 'daily', self::CRON_HOOK);
        }
    }

    public static function clear_cron_schedule(): void {
        self::unschedule_all(self::CRON_HOOK);
        self::unschedule_all(self::CONTINUE_HOOK);
        self::unschedule_all(self::LEGACY_CRON_HOOK);
        self::unschedule_all(self::LEGACY_CONTINUE_HOOK);
    }

    public static function cron_full(): void {
        self::mark_cron_seen();
        $state = self::get_state();

        if (($state['status'] ?? 'idle') === 'running') {
            $result = self::tick_full();
            if (($result['state']['status'] ?? 'idle') === 'running') {
                self::schedule_full_continue();
                if (empty($result['busy'])) {
                    self::dispatch_loopback();
                }
            }
            return;
        }

        if (self::tehran_started_today()) {
            return; // امروز از راه‌اندازی دیگری شروع شده؛ دوبار شروع نمی‌شود
        }
        $result = self::start_full_sync('cron');
        if (!empty($result['success'])) {
            $tick = self::tick_full();
            if (($tick['state']['status'] ?? 'idle') === 'running') {
                self::continue_chain();
            }
        }
    }

    public static function cron_full_continue(): void {
        self::mark_cron_seen();
        $state = self::get_state();
        if (($state['status'] ?? 'idle') !== 'running') {
            self::unschedule_full_continue();
            return;
        }

        $result = self::tick_full();
        if (($result['state']['status'] ?? 'idle') === 'running') {
            // پشتیبان WP-Cron همیشه می‌ماند؛ اگر Tick دیگری قفل را دارد (busy) همان
            // Tick بعد از پایانش خودش ادامه می‌دهد، پس فقط بعد از کار واقعی Loopback می‌زنیم.
            self::schedule_full_continue();
            if (empty($result['busy'])) {
                self::dispatch_loopback();
            }
        }
    }

    /**
     * ادامه‌ی Full Sync بدون هیچ بازدیدکننده: هم درخواست Loopback غیرمسدودکننده
     * به خود سایت (راه اصلی)، هم رویداد WP-Cron (پشتیبان).
     */
    public static function continue_chain(): void {
        self::schedule_full_continue();
        self::dispatch_loopback();
    }

    /** یک Tick از هر مسیری که فراخوانی شود (Loopback، درخواست‌ها، دکمه‌ی ادمین). */
    public static function drive(string $source = 'request'): array {
        self::close_orphan_logs();
        $recovered = self::recover($source);
        $state = $recovered['state'];

        if (($state['status'] ?? 'idle') !== 'running') {
            // بعد از بستن اجرای بیش از ۶ ساعته، اجرای تازه بدون توجه به «امروز شروع شده» آغاز می‌شود.
            if (!$recovered['restart'] && !self::due_for_autostart($state)) {
                return array('ran' => false, 'state' => $state);
            }
            $started = self::start_full_sync('system');
            if (empty($started['success'])) {
                return array('ran' => false, 'state' => self::get_state());
            }
        }

        $result = self::tick_full();
        $ran = empty($result['busy']);
        if ($ran && (($result['state']['status'] ?? 'idle') === 'running')) {
            self::continue_chain();
        }
        return array('ran' => $ran, 'state' => $result['state'] ?? self::get_state(), 'source' => $source);
    }

    private const CRON_SEEN_OPTION = 'hmw_cron_seen_at';

    private static function mark_cron_seen(): void {
        update_option(self::CRON_SEEN_OPTION, self::now(), false);
    }

    /** آیا در ۲۶ ساعت گذشته WP-Cron (واقعی یا بازدیدمحور) یکی از رویدادهای ما را اجرا کرده است؟ */
    public static function cron_seen_recently(): bool {
        $seen = (int) get_option(self::CRON_SEEN_OPTION, 0);
        return $seen > 0 && (self::now() - $seen) <= 26 * HOUR_IN_SECONDS;
    }

    /** پیشرفت تقریبی ۰ تا ۱۰۰: نیمه‌ی اول محصولات، نیمه‌ی دوم تنوع‌ها. */
    public static function progress_percent(array $state): int {
        $status = (string) ($state['status'] ?? 'idle');
        if ($status === 'success') {
            return 100;
        }
        if ($status !== 'running') {
            return 0;
        }
        if (($state['phase'] ?? 'products') === 'variations') {
            $total = max(1, (int) ($state['variation_parent_total'] ?? 0));
            $done = min($total, (int) ($state['variation_parent_index'] ?? 0));
            return (int) min(99, 50 + floor(50 * $done / $total));
        }
        $total_pages = (int) ($state['total_pages'] ?? 0);
        if ($total_pages <= 0) {
            return 0;
        }
        $done_pages = max(0, min($total_pages, (int) ($state['page'] ?? 1) - 1));
        return (int) min(50, floor(50 * $done_pages / $total_pages));
    }

    /** «۳ دقیقه پیش» با ارقام فارسی. */
    public static function relative_fa(int $seconds): string {
        $seconds = max(0, $seconds);
        if ($seconds < 60) {
            return 'چند ثانیه پیش';
        }
        if ($seconds < 3600) {
            $n = (int) floor($seconds / 60);
            $unit = 'دقیقه';
        } elseif ($seconds < 86400) {
            $n = (int) floor($seconds / 3600);
            $unit = 'ساعت';
        } else {
            $n = (int) floor($seconds / 86400);
            $unit = 'روز';
        }
        return HMW_Jalali::digits((string) $n) . ' ' . $unit . ' پیش';
    }

    public static function status_label(string $status): string {
        $labels = array(
            'idle' => 'آماده',
            'running' => 'در حال اجرا',
            'success' => 'موفق',
            'error' => 'ناموفق',
            'cancelled' => 'لغو شده',
            'incomplete' => 'ناتمام',
        );
        return $labels[$status] ?? 'نامشخص';
    }

    /**
     * دکمه‌ی «ادامه بده» در صفحه‌ی ادمین: قفل مانده را آزاد می‌کند، راه‌اندازهای
     * خودکار را دوباره فعال می‌کند و یک Tick اجرا می‌کند.
     */
    public static function resume_now(): array {
        delete_transient(self::LOCK_TRANSIENT);
        delete_transient(self::KICK_GUARD_TRANSIENT);
        delete_option(self::LB_PENDING_OPTION);
        delete_option(self::LB_ERROR_OPTION);
        self::$kick_checked = false;
        $result = self::drive('admin');
        if (!empty(self::get_state()['status']) && self::get_state()['status'] === 'running') {
            self::schedule_full_continue();
        }
        return $result;
    }

    /** زمان آخرین حرکت واقعی (ثانیه‌ی یونیکس)؛ برای State قدیمی بدون این فیلد، زمان شروع. */
    public static function last_tick_at(array $state): int {
        $last = (int) ($state['last_tick_at'] ?? 0);
        return $last > 0 ? $last : self::started_ts($state);
    }

    public static function started_ts(array $state): int {
        if (!empty($state['started_ts'])) {
            return (int) $state['started_ts'];
        }
        $t = !empty($state['started_at']) ? strtotime((string) $state['started_at'] . ' UTC') : false;
        return $t ? (int) $t : 0;
    }

    public static function is_stale(array $state, ?int $now = null): bool {
        if (($state['status'] ?? 'idle') !== 'running') {
            return false;
        }
        return (($now ?? self::now()) - self::last_tick_at($state)) > self::STALE_SECONDS;
    }

    /**
     * اجرای گیرکرده را درست می‌کند: بیش از ۶ ساعت ⇒ ناتمام بسته می‌شود (و در صورت
     * سررسید اجرای تازه شروع می‌شود)؛ بیش از ۱۰ دقیقه بی‌حرکتی ⇒ قفل آزاد می‌شود و
     * از همان Checkpoint ادامه می‌دهد (از اول شروع نمی‌شود).
     */
    private static function recover(string $source): array {
        $state = self::get_state();
        if (($state['status'] ?? 'idle') !== 'running') {
            return array('state' => $state, 'restart' => false);
        }
        $now = self::now();
        $started = self::started_ts($state);

        if ($started > 0 && ($now - $started) > self::MAX_RUN_SECONDS) {
            self::finish_log($state, 'incomplete', self::INCOMPLETE_NOTE_LONG);
            $state['status'] = 'incomplete';
            self::unschedule_full_continue();
            delete_transient(self::LOCK_TRANSIENT);
            update_option(self::FULL_STATE_OPTION, $state, false);
            return array('state' => $state, 'restart' => HMW_Source_API::is_configured());
        }

        if (self::is_stale($state, $now)) {
            delete_transient(self::LOCK_TRANSIENT);
            $state['resume_count'] = (int) ($state['resume_count'] ?? 0) + 1;
            $state['resumed_at'] = $now;
            // خط لاگ همین ردیفِ جدول «چند Full Sync آخر» (error_log سرور عمداً استفاده نمی‌شود).
            $state['notes'] = array_slice(array_merge((array) ($state['notes'] ?? array()), array('ادامه پیدا کرد چون متوقف مانده بود (راه‌انداز: ' . $source . ')')), -5);
            update_option(self::FULL_STATE_OPTION, $state, false);
            self::update_log_progress($state);
        }
        return array('state' => $state, 'restart' => false);
    }

    /** ردیف‌های «در حال اجرا»ی بدون اجرای فعال (و قدیمی‌تر از ۱۰ دقیقه) را «ناتمام» می‌بندد. */
    public static function close_orphan_logs(): int {
        global $wpdb;
        $state = self::get_state();
        $active = (($state['status'] ?? 'idle') === 'running') ? (string) ($state['run_uuid'] ?? '') : '';
        $now = self::now();
        $closed = $wpdb->query($wpdb->prepare(
            'UPDATE ' . HMW_DB::sync_logs_table() . " SET status = 'incomplete', finished_at = %s, error_summary = %s WHERE sync_type = 'full' AND status = 'running' AND started_at < %s AND run_uuid <> %s",
            gmdate('Y-m-d H:i:s', $now),
            self::INCOMPLETE_NOTE_STUCK,
            gmdate('Y-m-d H:i:s', $now - self::STALE_SECONDS),
            $active
        ));
        return is_int($closed) ? $closed : 0;
    }

    /** ساعت ۰۴:۰۰ تهرانِ امروز گذشته، امروز هنوز شروع نشده و چیزی در حال اجرا نیست؟ */
    public static function due_for_autostart(?array $state = null): bool {
        $state = $state ?? self::get_state();
        if (($state['status'] ?? 'idle') === 'running') {
            return false;
        }
        if (self::tehran_started_today()) {
            return false;
        }
        return self::tehran_after_four() && HMW_Source_API::is_configured();
    }

    private static function tehran_after_four(): bool {
        $tz = new DateTimeZone(HMW_TIMEZONE);
        $now = (new DateTimeImmutable('@' . self::now()))->setTimezone($tz);
        return $now >= $now->setTime(4, 0, 0);
    }

    private static function tehran_today(): string {
        return (new DateTimeImmutable('@' . self::now()))->setTimezone(new DateTimeZone(HMW_TIMEZONE))->format('Y-m-d');
    }

    private static function tehran_started_today(): bool {
        return (string) get_option(self::START_DAY_OPTION, '') === self::tehran_today();
    }

    private static function mark_started_today(): void {
        if (self::tehran_after_four()) {
            update_option(self::START_DAY_OPTION, self::tehran_today(), true);
        }
    }

    public static function make_token(?int $now = null): string {
        $ts = $now ?? self::now();
        return $ts . '.' . hash_hmac('sha256', self::KICK_ACTION . '|' . $ts, self::token_key());
    }

    public static function verify_token(string $token, ?int $now = null): bool {
        if (!preg_match('/^(\d{9,12})\.([a-f0-9]{64})$/', $token, $m)) {
            return false;
        }
        $now = $now ?? self::now();
        $ts = (int) $m[1];
        if ($ts > $now + 30 || ($now - $ts) > self::TOKEN_TTL) {
            return false;
        }
        $expected = hash_hmac('sha256', self::KICK_ACTION . '|' . $ts, self::token_key());
        return hash_equals($expected, $m[2]);
    }

    private static function token_key(): string {
        if (function_exists('wp_salt')) {
            return (string) wp_salt('auth');
        }
        return defined('AUTH_KEY') ? (string) AUTH_KEY : '';
    }

    /**
     * درخواست غیرمسدودکننده به خود سایت برای اجرای Tick بعدی. چون جواب را
     * نمی‌خوانیم، «رسیدن» درخواست را از سمت گیرنده (ajax_kick) ثبت می‌کنیم؛
     * اگر بیش از LB_FAIL_AFTER ثانیه از اولین درخواست بی‌جواب بگذرد، Loopback
     * خراب فرض می‌شود و صفحه‌ی ادمین توصیه‌ی Cron Job واقعی را نشان می‌دهد.
     */
    public static function dispatch_loopback(): bool {
        $now = self::now();
        if ((int) get_option(self::LB_PENDING_OPTION, 0) === 0) {
            update_option(self::LB_PENDING_OPTION, $now, false);
        }
        $response = wp_remote_post(admin_url('admin-ajax.php'), array(
            'blocking' => false,
            'timeout' => 0.01,
            'redirection' => 0,
            'sslverify' => apply_filters('https_local_ssl_verify', false),
            'body' => array('action' => self::KICK_ACTION, 'token' => self::make_token($now)),
        ));
        if (is_wp_error($response)) {
            update_option(self::LB_ERROR_OPTION, $now, false);
            return false;
        }
        return true;
    }

    /** @return array{failed:bool,last_ok_at:int} */
    public static function loopback_status(?int $now = null): array {
        $now = $now ?? self::now();
        $pending = (int) get_option(self::LB_PENDING_OPTION, 0);
        $error = (int) get_option(self::LB_ERROR_OPTION, 0);
        $failed = ($pending > 0 && ($now - $pending) > self::LB_FAIL_AFTER) || $error > 0;
        return array('failed' => $failed, 'last_ok_at' => (int) get_option(self::LB_OK_OPTION, 0));
    }

    public static function handle_kick_request(string $token): array {
        if (!self::verify_token($token)) {
            return array('accepted' => false);
        }
        delete_option(self::LB_PENDING_OPTION);
        delete_option(self::LB_ERROR_OPTION);
        update_option(self::LB_OK_OPTION, self::now(), false);
        return array('accepted' => true) + self::drive('loopback');
    }

    public static function ajax_kick(): void {
        $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        if (!self::verify_token($token)) {
            status_header(403);
            echo 'forbidden';
            exit;
        }
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(90);
        }
        header('Content-Type: text/plain; charset=utf-8');
        echo 'ok';
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } else {
            @flush();
        }
        self::handle_kick_request($token);
        exit;
    }

    public static function start_full_sync(string $trigger = 'manual'): array {
        self::ensure_options();
        HMW_DB::ensure_schema();
        if (!HMW_Source_API::is_configured()) {
            return array('success' => false, 'message' => 'Credentialهای WooCommerce تنظیم نشده‌اند.');
        }
        if (self::is_any_sync_running()) {
            return array('success' => false, 'message' => 'Sync دیگری در حال اجرا است.');
        }

        global $wpdb;
        $run_uuid = wp_generate_uuid4();
        $started_at = gmdate('Y-m-d H:i:s', self::now());

        $ok = $wpdb->insert(HMW_DB::sync_logs_table(), array(
            'run_uuid' => $run_uuid,
            'sync_type' => 'full',
            'trigger_type' => in_array($trigger, array('manual', 'cron'), true) ? $trigger : 'system',
            'status' => 'running',
            'started_at' => $started_at,
            'created_at' => $started_at,
        ));
        if ($ok === false) {
            return array('success' => false, 'message' => 'ساخت لاگ Full Sync ناموفق بود.');
        }

        self::refresh_category_map(true);

        $state = array(
            'status' => 'running',
            'run_uuid' => $run_uuid,
            'log_id' => (int) $wpdb->insert_id,
            'phase' => 'products',
            'page' => 1,
            'total_pages' => 0,
            'index' => 0,
            'variation_parent_index' => 0,
            'variation_parent_total' => 0,
            'variation_parent_ids' => array(),
            'variation_page' => 1,
            'variation_index' => 0,
            'products_fetched' => 0,
            'products_inserted' => 0,
            'products_updated' => 0,
            'products_unchanged' => 0,
            'products_deactivated' => 0,
            'errors_count' => 0,
            'errors' => array(),
            'api_requests' => 0,
            'started_at' => $started_at,
            'started_ts' => self::now(),
            'last_tick_at' => self::now(),
        );
        update_option(self::FULL_STATE_OPTION, $state, false);
        self::mark_started_today();
        return array('success' => true, 'state' => $state);
    }

    public static function cancel_full_sync(): array {
        $state = self::get_state();
        if (($state['status'] ?? 'idle') !== 'running') {
            return array('success' => false, 'message' => 'Full Sync فعالی وجود ندارد.');
        }
        self::finish_log($state, 'cancelled');
        self::unschedule_full_continue();
        $state['status'] = 'cancelled';
        update_option(self::FULL_STATE_OPTION, $state, false);
        self::mark_started_today();
        return array('success' => true, 'state' => $state);
    }

    public static function tick_full(): array {
        $state = self::get_state();
        if (($state['status'] ?? 'idle') !== 'running') {
            return array('success' => true, 'state' => $state, 'finished' => true);
        }
        if (get_transient(self::LOCK_TRANSIENT)) {
            return array('success' => true, 'state' => $state, 'busy' => true, 'finished' => false);
        }
        set_transient(self::LOCK_TRANSIENT, self::now(), 90);
        try {
            return self::process_full_tick($state) + array('processed' => true);
        } finally {
            delete_transient(self::LOCK_TRANSIENT);
        }
    }

    private static function process_full_tick(array $state): array {
        $runtime = microtime(true);
        $units = 0; // هر Tick دست‌کم یک واحد کار انجام می‌دهد (حتی با بودجه‌ی زمانی خیلی کم).
        $categories = self::get_category_map();
        if (!$categories['success']) {
            return self::fail_full($state, $categories['message']);
        }

        // هر دو Phase تا رسیدن به مرز Time Budget (should_checkpoint) در همان
        // Tick ادامه می‌دهند و چند صفحه/چند Parent را پردازش می‌کنند؛ قبلاً هر
        // Tick فقط دقیقاً یک صفحه (در Variations: یک صفحه از یک Parent) پردازش
        // می‌شد و بلافاصله برمی‌گشت. در اجرای Cron که هر Tick با ۵ ثانیه فاصله
        // زمان‌بندی می‌شود، این یعنی بیشترِ زمان صرف صبر بین Tickها می‌شد نه
        // پردازش واقعی — bottleneck اصلی Full Sync، به‌خصوص فاز Variations.
        if (($state['phase'] ?? '') === 'products') {
            while (true) {
                if ($units > 0 && self::should_checkpoint($runtime)) {
                    self::save_full($state);
                    return array('success' => true, 'state' => $state, 'finished' => false);
                }

                $result = HMW_Source_API::get_products_page((int) $state['page'], self::PER_PAGE);
                $state['api_requests'] += (int) ($result['api_requests'] ?? 0);
                if (!$result['success']) {
                    return self::fail_full($state, $result['message']);
                }
                $items = is_array($result['data']) ? $result['data'] : array();
                $state['total_pages'] = !empty($result['headers']['total_pages']) ? (int) $result['headers']['total_pages'] : (int) $state['page'];

                $payloads = array();
                $non_variable_ids = array();
                foreach ($items as $item) {
                    $payloads[] = self::product_payload($item, null, $categories['map'], $state['run_uuid']);
                    if (($item['type'] ?? '') !== 'variable') {
                        $non_variable_ids[] = (int) ($item['id'] ?? 0);
                    }
                }

                if ($payloads) {
                    // یک Bulk Upsert برای کل صفحه، به‌جای یک SELECT + یک INSERT/UPDATE
                    // جداگانه برای هر محصول (همان الگویی که فاز Variations قبلاً داشت).
                    $bulk = HMW_DB::bulk_upsert_products($payloads);
                    if (!$bulk['success']) {
                        return self::fail_full($state, $bulk['message']);
                    }
                    $state['products_fetched'] += count($payloads);
                    $state['products_inserted'] += (int) ($bulk['inserted'] ?? 0);
                    $state['products_updated'] += (int) ($bulk['updated'] ?? 0);
                    $state['products_unchanged'] += (int) ($bulk['unchanged'] ?? 0);
                }
                if ($non_variable_ids) {
                    $state['products_deactivated'] += HMW_DB::deactivate_variations_of_parents($non_variable_ids, $state['run_uuid']);
                }

                $is_last_page = empty($items) || count($items) < self::PER_PAGE || (int) $state['page'] >= (int) $state['total_pages'];
                if ($is_last_page) {
                    $state['variation_parent_ids'] = HMW_DB::get_active_variable_parent_ids();
                    $state['variation_parent_index'] = 0;
                    $state['variation_parent_total'] = count($state['variation_parent_ids']);
                    $state['variation_page'] = 1;
                    $state['variation_index'] = 0;
                    $state['phase'] = 'variations';
                    self::save_full($state);
                    return array('success' => true, 'state' => $state, 'finished' => false);
                }
                $state['page']++;
                $units++;
            }
        }

        if (($state['phase'] ?? '') === 'variations') {
            $parent_ids = array_values(array_map('intval', (array) ($state['variation_parent_ids'] ?? array())));
            $parent_map = null;

            while (true) {
                $parent_index = (int) ($state['variation_parent_index'] ?? 0);

                if ($parent_index >= count($parent_ids)) {
                    $state['products_deactivated'] += HMW_DB::finalize_full_sync($state['run_uuid']);
                    self::finish_log($state, 'success');
                    $state['status'] = 'success';
                    $state['last_tick_at'] = self::now();
                    self::unschedule_full_continue();
                    update_option(self::FULL_STATE_OPTION, $state, false);
                    return array('success' => true, 'state' => $state, 'finished' => true);
                }

                if ($units > 0 && self::should_checkpoint($runtime)) {
                    self::save_full($state);
                    return array('success' => true, 'state' => $state, 'finished' => false);
                }

                // والدهای Variable را یک‌بار در هر Tick (نه یک‌بار در هر Parent) Bulk
                // می‌خوانیم؛ قبلاً get_product_row() به ازای هر Parent یک SELECT
                // جداگانه اجرا می‌کرد (N+1) که همراه با محدودیت «یک صفحه در هر Tick»
                // دلیل اصلی کندی فاز Variations بود.
                if ($parent_map === null) {
                    $parent_map = array();
                    foreach (HMW_DB::get_variable_parent_rows() as $row) {
                        $parent_map[(int) $row['source_product_id']] = $row;
                    }
                }

                $parent_id = $parent_ids[$parent_index];
                $parent = $parent_map[$parent_id] ?? null;
                if (!$parent) {
                    $state['variation_parent_index']++;
                    $state['variation_page'] = 1;
                    $state['variation_index'] = 0;
                    continue;
                }

                $result = HMW_Source_API::get_variations_page($parent_id, (int) $state['variation_page'], self::PER_PAGE);
                $state['api_requests'] += (int) ($result['api_requests'] ?? 0);
                if (!$result['success']) {
                    return self::fail_full($state, $result['message']);
                }
                $items = is_array($result['data']) ? $result['data'] : array();
                $state['total_pages'] = !empty($result['headers']['total_pages']) ? (int) $result['headers']['total_pages'] : (int) $state['variation_page'];

                $payloads = array();
                foreach ($items as $variation) {
                    $payloads[] = self::variation_payload($variation, $parent, $state['run_uuid']);
                }

                if ($payloads) {
                    $bulk = HMW_DB::bulk_upsert_products($payloads);
                    if (!$bulk['success']) {
                        return self::fail_full($state, $bulk['message']);
                    }
                    $state['products_fetched'] += count($payloads);
                    $state['products_inserted'] += (int) ($bulk['inserted'] ?? 0);
                    $state['products_updated'] += (int) ($bulk['updated'] ?? 0);
                    $state['products_unchanged'] += (int) ($bulk['unchanged'] ?? 0);
                }
                $state['variation_index'] = count($items);

                if (empty($items) || (int) $state['variation_page'] >= (int) $state['total_pages']) {
                    $state['products_deactivated'] += HMW_DB::deactivate_variations_not_seen($parent_id, $state['run_uuid']);
                    $state['variation_parent_index']++;
                    $state['variation_page'] = 1;
                    $state['variation_index'] = 0;
                } else {
                    $state['variation_page']++;
                    $state['variation_index'] = 0;
                }
                $units++;
            }
        }

        return self::fail_full($state, 'Phase مربوط به Full Sync نامعتبر است.');
    }

    private static function product_payload(array $product, ?array $parent, array $category_map, string $run_uuid): array {
        $category_ids = array();
        if (!empty($product['categories']) && is_array($product['categories'])) {
            foreach ($product['categories'] as $category) {
                if (isset($category['id'])) {
                    $category_ids[] = (int) $category['id'];
                }
            }
        }

        $category_path = $category_ids ? HMW_Source_API::category_path($category_ids, $category_map) : '';

        $gallery = array();
        if (!empty($product['images']) && is_array($product['images'])) {
            foreach (array_slice($product['images'], 1) as $image) {
                if (!empty($image['src'])) {
                    $gallery[] = (string) $image['src'];
                }
            }
        }

        $attributes = array();
        if (!empty($product['attributes']) && is_array($product['attributes'])) {
            foreach ($product['attributes'] as $attribute) {
                $attributes[] = array(
                    'name' => (string) ($attribute['name'] ?? ''),
                    'options' => isset($attribute['options']) && is_array($attribute['options'])
                        ? array_values(array_map('strval', $attribute['options']))
                        : array(),
                );
            }
        }

        return array(
            'source_product_id' => (int) ($product['id'] ?? 0),
            'parent_product_id' => !empty($product['parent']) ? (int) $product['parent'] : 0,
            'product_type' => (string) ($product['type'] ?? 'simple'),
            'source_status' => (string) ($product['status'] ?? 'publish'),
            'sku' => ($product['sku'] ?? '') !== '' ? (string) $product['sku'] : null,
            'name' => (string) ($product['name'] ?? ''),
            'price' => ($product['price'] ?? '') !== '' ? (string) $product['price'] : null,
            'stock_quantity' => array_key_exists('stock_quantity', $product) && $product['stock_quantity'] !== null ? (string) $product['stock_quantity'] : null,
            'stock_status' => (string) ($product['stock_status'] ?? 'outofstock'),
            'manage_stock' => !empty($product['manage_stock']) ? 1 : 0,
            'image_url' => self::product_image_url($product, $parent),
            'product_url' => !empty($product['permalink']) ? (string) $product['permalink'] : null,
            'category_path' => $category_path,
            'short_description' => (string) ($product['short_description'] ?? ''),
            'gallery' => $gallery ? wp_json_encode($gallery, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
            'category_ids' => $category_ids ? wp_json_encode(array_values(array_unique($category_ids))) : '',
            'attributes' => $attributes ? wp_json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
            'source_modified_gmt' => self::normalize_gmt($product['date_modified_gmt'] ?? null),
            'is_active' => (($product['status'] ?? 'publish') === 'publish') ? 1 : 0,
            'run_uuid' => $run_uuid,
        );
    }

    private static function variation_payload(array $variation, array $parent, string $run_uuid): array {
        $variation['type'] = 'variation';
        $variation['parent'] = (int) ($parent['source_product_id'] ?? 0);
        $variation['name'] = self::variation_name($parent, $variation);
        $variation['permalink'] = $variation['permalink'] ?? ($parent['product_url'] ?? null);
        $parent_category_path = (string) ($parent['category_path'] ?? '');
        // ووکامرس مبدا در REST برای manage_stock هر Variation یا true/false
        // برمی‌گرداند یا رشته 'parent' (موجودی از والد ارث برده می‌شود). عدد
        // موجودی فقط وقتی خودِ Variation موجودی را مدیریت می‌کند معتبر است؛
        // در حالت 'parent' مقدار stock_quantity در واقع عدد والد است و نباید
        // به‌عنوان موجودی این Variation ذخیره شود. stock_status ووکامرس همیشه
        // همان وضعیت «مؤثر» (چیزی که به مشتری نشان می‌دهد) است.
        $own_stock = ($variation['manage_stock'] ?? false) === true;

        $attributes = array();
        if (!empty($variation['attributes']) && is_array($variation['attributes'])) {
            foreach ($variation['attributes'] as $attribute) {
                $attributes[] = array(
                    'name' => (string) ($attribute['name'] ?? ''),
                    'option' => (string) ($attribute['option'] ?? ''),
                );
            }
        }

        return array(
            'source_product_id' => (int) ($variation['id'] ?? 0),
            'parent_product_id' => (int) ($variation['parent'] ?? 0),
            'product_type' => 'variation',
            'source_status' => (string) ($variation['status'] ?? 'publish'),
            'sku' => ($variation['sku'] ?? '') !== '' ? (string) $variation['sku'] : null,
            'name' => (string) $variation['name'],
            'price' => ($variation['price'] ?? '') !== '' ? (string) $variation['price'] : null,
            'stock_quantity' => $own_stock && array_key_exists('stock_quantity', $variation) && $variation['stock_quantity'] !== null ? (string) $variation['stock_quantity'] : null,
            'stock_status' => in_array($variation['stock_status'] ?? '', array('instock', 'outofstock', 'onbackorder'), true) ? (string) $variation['stock_status'] : 'outofstock',
            'manage_stock' => $own_stock ? 1 : 0,
            'image_url' => self::product_image_url($variation, $parent),
            'product_url' => !empty($variation['permalink']) ? (string) $variation['permalink'] : (string) ($parent['product_url'] ?? ''),
            'category_path' => $parent_category_path,
            'attributes' => $attributes ? wp_json_encode($attributes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
            'source_modified_gmt' => self::normalize_gmt($variation['date_modified_gmt'] ?? null),
            'is_active' => (($variation['status'] ?? 'publish') === 'publish') ? 1 : 0,
            'run_uuid' => $run_uuid,
        );
    }

    private static function product_image_url(array $product, ?array $parent): ?string {
        if (!empty($product['images'][0]['src'])) {
            return (string) $product['images'][0]['src'];
        }
        if (!empty($product['image']['src'])) {
            return (string) $product['image']['src'];
        }
        if ($parent && !empty($parent['image_url'])) {
            return (string) $parent['image_url'];
        }
        return null;
    }

    private static function variation_name(array $parent, array $variation): string {
        $base = (string) ($parent['name'] ?? '');
        $parts = array();
        if (!empty($variation['attributes']) && is_array($variation['attributes'])) {
            foreach ($variation['attributes'] as $attribute) {
                $name = trim((string) ($attribute['name'] ?? ''));
                $option = trim((string) ($attribute['option'] ?? ''));
                if ($name !== '' && $option !== '') {
                    $parts[] = $name . ': ' . $option;
                }
            }
        }
        if ($parts) {
            return $base . ' — ' . implode(' | ', $parts);
        }
        $description = !empty($variation['description']) ? trim(wp_strip_all_tags((string) $variation['description'])) : '';
        return $description !== '' ? $base . ' — ' . $description : $base . ' — Variation #' . (int) ($variation['id'] ?? 0);
    }

    private static function normalize_gmt($value): ?string {
        if (empty($value)) {
            return null;
        }
        $ts = strtotime((string) $value);
        return $ts === false ? null : gmdate('Y-m-d H:i:s', $ts);
    }

    public static function get_cached_category_map(): array {
        $cached = get_option(self::CATEGORY_OPTION, array());
        return is_array($cached) ? $cached : array();
    }

    private static function get_category_map(): array {
        $cached = get_option(self::CATEGORY_OPTION, null);
        if (is_array($cached) && !empty($cached)) {
            return array('success' => true, 'map' => $cached);
        }
        return self::refresh_category_map(true);
    }

    private static function refresh_category_map(bool $force = false): array {
        if (!$force) {
            $cached = get_option(self::CATEGORY_OPTION, null);
            if (is_array($cached) && !empty($cached)) {
                return array('success' => true, 'map' => $cached);
            }
        }
        $result = HMW_Source_API::get_categories_map();
        if (!$result['success']) {
            return $result;
        }
        update_option(self::CATEGORY_OPTION, $result['map'], false);
        return array('success' => true, 'map' => $result['map']);
    }

    private static function should_checkpoint(float $runtime_start): bool {
        return ((microtime(true) - $runtime_start) * 1000) >= (self::time_budget_ms() - self::STOP_MARGIN_MS);
    }

    /**
     * بودجه‌ی زمانیِ هر Tick بر اساس max_execution_time میزبان (حداکثر ۲۵ ثانیه).
     * برای ۳۰ ثانیه همان ۱۸ ثانیه‌ی قبلی می‌شود.
     */
    public static function time_budget_ms(): int {
        if (self::$budget_override_ms !== null) {
            return self::$budget_override_ms;
        }
        $max = (int) ini_get('max_execution_time');
        if ($max <= 0) {
            return 20000;
        }
        return (int) min(25000, max(8000, $max * 1000 - 12000));
    }

    private static function is_any_sync_running(): bool {
        return (self::get_state()['status'] ?? 'idle') === 'running';
    }

    private static function increment_action(array &$state, string $action): void {
        if ($action === 'inserted') {
            $state['products_inserted']++;
        } elseif ($action === 'updated') {
            $state['products_updated']++;
        } elseif ($action === 'unchanged') {
            $state['products_unchanged']++;
        }
    }

    private static function save_full(array &$state): void {
        $state['last_tick_at'] = self::now();
        self::update_log_progress($state);
        update_option(self::FULL_STATE_OPTION, $state, false);
    }

    private static function update_log_progress(array $state): void {
        global $wpdb;
        $log_id = (int) ($state['log_id'] ?? 0);
        if (!$log_id) {
            return;
        }
        $wpdb->update(
            HMW_DB::sync_logs_table(),
            array(
                'products_fetched' => (int) ($state['products_fetched'] ?? 0),
                'products_inserted' => (int) ($state['products_inserted'] ?? 0),
                'products_updated' => (int) ($state['products_updated'] ?? 0),
                'products_unchanged' => (int) ($state['products_unchanged'] ?? 0),
                'products_deactivated' => (int) ($state['products_deactivated'] ?? 0),
                'errors_count' => (int) ($state['errors_count'] ?? 0),
                'error_summary' => !empty($state['errors']) ? implode("\n", array_slice((array) $state['errors'], -10)) : (!empty($state['notes']) ? implode("\n", (array) $state['notes']) : null),
                'api_requests' => (int) ($state['api_requests'] ?? 0),
            ),
            array('id' => $log_id)
        );
    }

    private static function finish_log(array $state, string $status, ?string $note = null): void {
        global $wpdb;
        $log_id = (int) ($state['log_id'] ?? 0);
        if (!$log_id) {
            return;
        }
        $finished_at = gmdate('Y-m-d H:i:s', self::now());
        $started_ts = !empty($state['started_at']) ? strtotime((string) $state['started_at'] . ' UTC') : self::now();
        $duration = max(0, (int) round((microtime(true) - (float) ($state['_runtime_started'] ?? microtime(true))) * 1000));
        if ($started_ts) {
            $duration = max(0, ((int) $finished_at === 0 ? 0 : (strtotime($finished_at . ' UTC') - $started_ts) * 1000));
        }
        $wpdb->update(
            HMW_DB::sync_logs_table(),
            array(
                'status' => $status,
                'finished_at' => $finished_at,
                'duration_ms' => $duration,
                'products_fetched' => (int) ($state['products_fetched'] ?? 0),
                'products_inserted' => (int) ($state['products_inserted'] ?? 0),
                'products_updated' => (int) ($state['products_updated'] ?? 0),
                'products_unchanged' => (int) ($state['products_unchanged'] ?? 0),
                'products_deactivated' => (int) ($state['products_deactivated'] ?? 0),
                'errors_count' => (int) ($state['errors_count'] ?? 0),
                'error_summary' => !empty($state['errors']) ? implode("\n", array_slice((array) $state['errors'], -10)) : ($note ?? (!empty($state['notes']) ? implode("\n", (array) $state['notes']) : null)),
                'error_details' => !empty($state['errors']) ? wp_json_encode($state['errors'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                'api_requests' => (int) ($state['api_requests'] ?? 0),
            ),
            array('id' => $log_id)
        );
    }

    private static function fail_full(array $state, string $message): array {
        $state['errors_count']++;
        $state['errors'][] = $message;
        self::finish_log($state, 'error');
        $state['status'] = 'error';
        self::unschedule_full_continue();
        update_option(self::FULL_STATE_OPTION, $state, false);
        return array('success' => false, 'state' => $state, 'finished' => true, 'message' => $message);
    }
    private static function schedule_full_continue(): void {
        if (!wp_next_scheduled(self::CONTINUE_HOOK)) {
            wp_schedule_single_event(self::now() + 5, self::CONTINUE_HOOK);
        }
    }

    private static function unschedule_full_continue(): void {
        self::unschedule_all(self::CONTINUE_HOOK);
    }

    private static function unschedule_all(string $hook): void {
        while ($timestamp = wp_next_scheduled($hook)) {
            wp_unschedule_event($timestamp, $hook);
        }
    }
}

