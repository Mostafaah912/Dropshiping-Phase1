<?php
/**
 * ارسال گزارش فروش برای هی‌مد.
 *
 * هی‌مد از سفارش‌های سایت شما چیزی نمی‌بیند؛ پس بعد از هر بروزرسانی، این افزونه فقط «اعداد تجمیعی روزانه» را می‌فرستد:
 *  - تعداد محصولات واردشده (کل، موجود، حذف‌شده)
 *  - برای هر روز و هر محصول هی‌مد: تعداد فروش (واحد)، تعداد سفارش، مبلغ فروش (تومان)
 * هیچ نام، تلفن، ایمیل، آدرس، شماره‌ی سفارش یا محتوای سبد خرید فرستاده نمی‌شود.
 *
 * «فروش» = سفارش‌های «تکمیل‌شده» و «در حال انجام» (وضعیت‌های پرداخت‌شده‌ی ووکامرس). لغوشده، ناموفق، مردود و در انتظار
 * پرداخت حساب نمی‌شوند. استرداد از تعداد و مبلغ همان قلم کم می‌شود. مبلغ بدون مالیات و هزینه‌ی ارسال است.
 */
if (!defined('ABSPATH')) {
    exit;
}

final class HCI_Report {
    public const HOOK = 'hci_send_report';
    public const GROUP = 'hci-report';
    public const STATE_OPTION = 'hci_report_state';
    public const FAILURES_OPTION = 'hci_report_failures';
    public const UNSUPPORTED_OPTION = 'hci_report_unsupported_until';
    public const LAST_OPTION = 'hci_report_last';
    public const WINDOW_DAYS = 45;
    public const CHUNK_DAYS = 14;
    public const ORDERS_PER_PAGE = 100;
    public const TIME_BUDGET_SECONDS = 20;
    public const RETRY_DELAYS = array(3600, 10800, 21600);
    /** فقط برای آزمایش: زمان مجاز هر اجرا (ثانیه) را عوض می‌کند. */
    public static ?int $time_budget = null;
    private const LOCK = 'hci_report_running';

    /** جمله‌ی شفافیت برای مشتری (صفحه‌ی اتصال و آموزش)؛ با رفتار واقعی همین کلاس یکی است. */
    public const PRIVACY_NOTE = 'برای پیگیری سفارش‌ها، تعداد محصولات واردشده و تعداد فروش آن‌ها برای هی‌مد فرستاده می‌شود. نام و اطلاعات خریداران هرگز فرستاده نمی‌شود.';

    /** @var array<string,array{0:int,1:int}> */
    private static array $source_cache = array();

    public static function init(): void {
        add_action(self::HOOK, array(__CLASS__, 'run'));
    }

    /** بعد از هر بروزرسانی موفق: ارسال در پس‌زمینه (کاربر هیچ‌وقت منتظر آن نمی‌ماند). */
    public static function after_sync(): void {
        try {
            self::schedule(30);
        } catch (Throwable $e) {
            // ارسال گزارش هرگز نباید بروزرسانی را خراب کند.
        }
    }

    public static function schedule(int $delay): void {
        if (get_transient('hci_report_scheduled')) {
            return;
        }
        set_transient('hci_report_scheduled', 1, max(30, $delay));
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delay, self::HOOK, array(), self::GROUP);
        } elseif (function_exists('wp_schedule_single_event')) {
            wp_schedule_single_event(time() + $delay, self::HOOK);
        }
    }

    /** پاک‌سازی وضعیت ارسال (بعد از «پاک‌سازی» داده‌ها، ارسال از نو شروع شود). */
    public static function reset_state(): void {
        foreach (array(self::STATE_OPTION, self::FAILURES_OPTION, self::UNSUPPORTED_OPTION, self::LAST_OPTION) as $opt) {
            delete_option($opt);
        }
        delete_transient(self::LOCK);
        delete_transient('hci_report_scheduled');
    }

    // ------------------------------------------------------------------ اجرا

    /** @return array{ok:bool,code:string,chunks?:int,rows?:int,more?:bool} */
    public static function run(): array {
        try {
            return self::run_inner();
        } catch (Throwable $e) {
            self::note('exception', false);
            return array('ok' => false, 'code' => 'exception');
        }
    }

    private static function run_inner(): array {
        delete_transient('hci_report_scheduled');
        if (!HCI_Connection::is_configured() || HCI_Connection::is_blocked()) {
            return array('ok' => false, 'code' => 'unavailable');
        }
        if (time() < (int) get_option(self::UNSUPPORTED_OPTION, 0)) {
            return array('ok' => false, 'code' => 'unsupported');
        }
        if (!function_exists('wc_get_orders') || get_transient(self::LOCK)) {
            return array('ok' => false, 'code' => 'busy');
        }
        set_transient(self::LOCK, 1, 5 * MINUTE_IN_SECONDS);
        try {
            return self::send_chunks();
        } finally {
            delete_transient(self::LOCK);
        }
    }

    private static function send_chunks(): array {
        $started = microtime(true);
        $today = self::today();
        $state = get_option(self::STATE_OPTION, array());
        $state = is_array($state) ? $state : array();
        $done = !empty($state['backfill_done']);
        $window_start = self::add_days($today, -(self::WINDOW_DAYS - 1));
        $from = $done ? $window_start : (self::valid_day((string) ($state['cursor'] ?? '')) ? (string) $state['cursor'] : self::first_day($window_start));
        $chunks = 0;
        $rows = 0;

        while ($from <= $today) {
            if ($chunks > 0 && microtime(true) - $started > (self::$time_budget ?? self::TIME_BUDGET_SECONDS)) {
                self::schedule(30); // ادامه‌ی همین کار؛ هیچ ردیفی دوباره‌شماری نمی‌شود (جایگزینی بازه).
                return array('ok' => true, 'code' => 'partial', 'chunks' => $chunks, 'rows' => $rows, 'more' => true);
            }
            $to = min($today, self::add_days($from, self::CHUNK_DAYS - 1));
            $body = self::build_body($from, $to);
            $result = HCI_Source_Client::post_json('report', $body);
            if (!$result['success']) {
                return self::handle_failure($result, $chunks, $rows);
            }
            $chunks++;
            $rows += count($body['rows']);
            $from = self::add_days($to, 1);
            if (!$done) {
                $state['cursor'] = $from;
                update_option(self::STATE_OPTION, $state, false);
            }
        }
        $state['backfill_done'] = true;
        $state['cursor'] = $today;
        $state['last_sent_at'] = time();
        update_option(self::STATE_OPTION, $state, false);
        update_option(self::FAILURES_OPTION, 0, false);
        self::note('ok', true);
        return array('ok' => true, 'code' => 'ok', 'chunks' => $chunks, 'rows' => $rows);
    }

    /** شکست بی‌سروصدا: هیچ خطایی به کاربر نشان داده نمی‌شود؛ بعداً دوباره تلاش می‌شود. */
    private static function handle_failure(array $result, int $chunks, int $rows): array {
        $status = (int) ($result['status'] ?? 0);
        $code = (string) ($result['code'] ?? '');
        // مبدا هنوز مسیر گزارش ندارد (قدیمی): یک روز نادیده گرفته می‌شود.
        if ($status === 404 || $status === 405 || $code === 'rest_no_route') {
            update_option(self::UNSUPPORTED_OPTION, time() + DAY_IN_SECONDS, false);
            self::note('unsupported', false);
            return array('ok' => false, 'code' => 'unsupported', 'chunks' => $chunks, 'rows' => $rows);
        }
        // پاسخ‌هایی که تکرار فایده ندارد (دسترسی بسته/گزارش نامعتبر): تا بروزرسانی بعدی صبر می‌شود.
        if (in_array($status, array(400, 401, 403, 413), true) || !empty($result['blocked'])) {
            self::note('rejected', false);
            return array('ok' => false, 'code' => 'rejected', 'chunks' => $chunks, 'rows' => $rows);
        }
        $failures = (int) get_option(self::FAILURES_OPTION, 0);
        if ($failures < count(self::RETRY_DELAYS)) {
            update_option(self::FAILURES_OPTION, $failures + 1, false);
            self::schedule(self::RETRY_DELAYS[$failures]);
        }
        self::note('retry', false);
        return array('ok' => false, 'code' => 'retry', 'chunks' => $chunks, 'rows' => $rows);
    }

    private static function note(string $code, bool $ok): void {
        update_option(self::LAST_OPTION, array('at' => time(), 'ok' => $ok, 'code' => $code), false);
    }

    // ------------------------------------------------------------------ ساخت گزارش

    /** @return array<string,mixed> */
    public static function build_body(string $from, string $to): array {
        $data = self::collect($from, $to);
        return array(
            'version' => 1,
            'client_version' => HCI_VERSION,
            'range' => array('from' => $from, 'to' => $to),
            'rows' => $data['rows'],
            'days' => $data['days'],
            'summary' => self::summary(),
        );
    }

    /**
     * فروش واردشده‌های هی‌مد در بازه (به وقت سایت). سازگار با HPOS و روش قدیمی (فقط از wc_get_orders).
     *
     * @return array{rows:array<int,array{d:string,p:int,v:int,u:int,o:int,r:int}>,days:array<int,array{d:string,u:int,o:int,r:int}>}
     */
    public static function collect(string $from, string $to): array {
        $tz = function_exists('wp_timezone') ? wp_timezone() : new DateTimeZone((string) (function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC'));
        $start = (new DateTimeImmutable($from . ' 00:00:00', $tz))->getTimestamp();
        $end = (new DateTimeImmutable($to . ' 23:59:59', $tz))->getTimestamp();
        $statuses = self::paid_statuses();
        $divide = function_exists('get_woocommerce_currency') && get_woocommerce_currency() === 'IRR' ? 10 : 1; // ریال ← تومان
        $rows = array();
        $days = array();
        $page = 1;
        do {
            $orders = wc_get_orders(array(
                'type' => 'shop_order',
                'status' => $statuses,
                'date_created' => $start . '...' . $end,
                'limit' => self::ORDERS_PER_PAGE,
                'paged' => $page,
                'orderby' => 'date',
                'order' => 'ASC',
                'return' => 'objects',
            ));
            $orders = is_array($orders) ? $orders : array();
            foreach ($orders as $order) {
                $created = $order->get_date_created();
                if (!$created) {
                    continue;
                }
                $day = $created->date('Y-m-d');
                if ($day < $from || $day > $to) {
                    continue;
                }
                $seen_keys = array();
                $order_units = 0;
                $order_revenue = 0.0;
                foreach ($order->get_items('line_item') as $item_id => $item) {
                    [$p, $v] = self::source_ids((int) $item->get_product_id(), (int) $item->get_variation_id());
                    if ($p <= 0) {
                        continue; // محصول هی‌مد نیست
                    }
                    $units = max(0.0, (float) $item->get_quantity() - abs((float) $order->get_qty_refunded_for_item($item_id)));
                    $revenue = max(0.0, (float) $item->get_total() - abs((float) $order->get_total_refunded_for_item($item_id))) / $divide;
                    if ($units <= 0 && $revenue <= 0) {
                        continue; // کاملاً مسترد شده
                    }
                    $key = $day . '|' . $p . '|' . $v;
                    $rows[$key] = $rows[$key] ?? array('d' => $day, 'p' => $p, 'v' => $v, 'u' => 0, 'o' => 0, 'r' => 0.0);
                    $rows[$key]['u'] += (int) round($units);
                    $rows[$key]['r'] += $revenue;
                    if (!isset($seen_keys[$key])) {
                        $seen_keys[$key] = true;
                        $rows[$key]['o']++;
                    }
                    $order_units += (int) round($units);
                    $order_revenue += $revenue;
                }
                if ($seen_keys) {
                    $days[$day] = $days[$day] ?? array('d' => $day, 'u' => 0, 'o' => 0, 'r' => 0.0);
                    $days[$day]['u'] += $order_units;
                    $days[$day]['o']++;
                    $days[$day]['r'] += $order_revenue;
                }
            }
            $page++;
        } while (count($orders) >= self::ORDERS_PER_PAGE);

        ksort($rows);
        ksort($days);
        foreach ($rows as &$r) {
            $r['r'] = (int) round($r['r']);
        }
        unset($r);
        foreach ($days as &$r) {
            $r['r'] = (int) round($r['r']);
        }
        unset($r);
        return array('rows' => array_values($rows), 'days' => array_values($days));
    }

    /** @return string[] */
    private static function paid_statuses(): array {
        $statuses = function_exists('wc_get_is_paid_statuses') ? (array) wc_get_is_paid_statuses() : array('processing', 'completed');
        $statuses = array_values(array_unique(array_merge(array('processing', 'completed'), array_map('strval', $statuses))));
        return array_map(static fn (string $s): string => strpos($s, 'wc-') === 0 ? $s : 'wc-' . $s, $statuses);
    }

    /** @return array{0:int,1:int} [شناسه‌ی محصول هی‌مد، شناسه‌ی تنوع هی‌مد (۰ برای ساده)] */
    private static function source_ids(int $product_id, int $variation_id): array {
        $key = $product_id . ':' . $variation_id;
        if (isset(self::$source_cache[$key])) {
            return self::$source_cache[$key];
        }
        $p = $product_id > 0 ? (int) get_post_meta($product_id, HCI_Import::SOURCE_PRODUCT_META_KEY, true) : 0;
        if ($p <= 0 && $product_id > 0) {
            $p = HCI_DB::source_product_id_by_dest($product_id);
        }
        $v = 0;
        if ($p > 0 && $variation_id > 0) {
            $v = HCI_DB::source_variation_id_by_dest($variation_id);
        }
        return self::$source_cache[$key] = array($p, $v);
    }

    public static function clear_cache(): void {
        self::$source_cache = array();
    }

    /** @return array{imported:int,current:int,removed:int} */
    public static function summary(): array {
        $rows = HCI_DB::reportable_parent_rows();
        $removed = 0;
        foreach ($rows as $row) {
            $dest = (int) ($row['dest_product_id'] ?? 0);
            $status = $dest > 0 && function_exists('get_post_status') ? get_post_status($dest) : false;
            if ($row['import_status'] === HCI_DB::STATUS_REMOVED || $status === false || $status === 'trash') {
                $removed++;
            }
        }
        $total = count($rows);
        return array('imported' => $total, 'current' => $total - $removed, 'removed' => $removed);
    }

    // ------------------------------------------------------------------ تاریخ

    private static function today(): string {
        return function_exists('wp_date') ? (string) wp_date('Y-m-d') : gmdate('Y-m-d');
    }

    private static function valid_day(string $d): bool {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    public static function add_days(string $ymd, int $days): string {
        return gmdate('Y-m-d', strtotime($ymd . ' UTC') + $days * 86400);
    }

    /** روز اولین ورود؛ اگر محصولی وارد نشده، ابتدای پنجره‌ی اخیر. */
    private static function first_day(string $fallback): string {
        $first = HCI_DB::first_import_at();
        if ($first === null) {
            return $fallback;
        }
        $ts = strtotime($first . ' UTC');
        $day = $ts ? (function_exists('wp_date') ? (string) wp_date('Y-m-d', $ts) : gmdate('Y-m-d', $ts)) : $fallback;
        return $day < '2015-01-01' ? $fallback : $day;
    }
}
