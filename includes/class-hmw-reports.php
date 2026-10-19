<?php

defined('ABSPATH') || exit;

/**
 * گزارش فروش سایت‌های مشتری: دریافت امن، ذخیره‌ی جایگزین‌شونده (idempotent) و پرسش‌ها.
 * مبدا هرگز خودش نمی‌فهمد در سایت مشتری چه فروخته شده؛ افزونه‌ی مشتری فقط اعداد تجمیعی روزانه می‌فرستد
 * (بدون نام، تلفن، ایمیل، آدرس یا شماره‌ی سفارش).
 */
final class HMW_Reports {
    public const MAX_BODY = 1048576;
    public const MAX_ROWS = 5000;
    public const MAX_DAYS = 62;
    public const STALE_DAYS = 3;
    private const MAX_COUNT = 1000000;
    private const MAX_REVENUE = 10000000000000;

    // ------------------------------------------------------------------ دریافت

    public static function rest_report(WP_REST_Request $request): WP_REST_Response {
        // فقط سایتی که با کلید اختصاصی خودش احراز شده؛ دامنه همیشه از احراز می‌آید، نه از بدنه.
        $site = HMW_Sites::$current;
        if ($site === null) {
            return self::error('hmw_report_site_required', 'گزارش فقط از سایت‌های دارای کلید اختصاصی پذیرفته می‌شود.', 403);
        }
        $raw = (string) $request->get_body();
        if (strlen($raw) > self::MAX_BODY) {
            return self::error('hmw_report_too_large', 'حجم گزارش بیش از حد مجاز است.', 413);
        }
        $body = json_decode($raw, true);
        if (!is_array($body)) {
            return self::error('hmw_report_invalid', 'قالب گزارش درست نیست.', 400);
        }
        $valid = self::validate($body, HMW_Jalali::today_tehran());
        if ($valid['error'] !== '') {
            return self::error('hmw_report_invalid', $valid['error'], 400);
        }
        $result = self::store((int) $site['id'], $valid);
        return new WP_REST_Response(array('success' => true, 'data' => $result), 200);
    }

    private static function error(string $code, string $message, int $status): WP_REST_Response {
        return new WP_REST_Response(array('success' => false, 'error' => array('code' => $code, 'message' => $message)), $status);
    }

    /** عدد صحیح نامنفی یا null (برای ورودی JSON که ممکن است رشته یا اعشار باشد). */
    private static function count_value($value, int $max): ?int {
        if (is_int($value)) {
            $n = $value;
        } elseif (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            $n = (int) $value;
        } elseif (is_string($value) && preg_match('/^\d{1,16}$/', $value)) {
            $n = (int) $value;
        } else {
            return null;
        }
        return $n >= 0 && $n <= $max ? $n : null;
    }

    private static function valid_day(string $d): bool {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    /**
     * @return array{error:string,from:string,to:string,rows:array<string,array{p:int,v:int,u:int,o:int,r:int,d:string}>,days:array<string,array{u:int,o:int,r:int}>,summary:array{imported:int,current:int,removed:int},client_version:string}
     */
    public static function validate(array $body, string $today): array {
        $fail = static fn (string $why): array => array('error' => $why, 'from' => '', 'to' => '', 'rows' => array(), 'days' => array(), 'summary' => array('imported' => 0, 'current' => 0, 'removed' => 0), 'client_version' => '');
        if ((int) ($body['version'] ?? 0) !== 1) {
            return $fail('نسخه‌ی گزارش پشتیبانی نمی‌شود.');
        }
        $range = $body['range'] ?? null;
        $from = is_array($range) ? (string) ($range['from'] ?? '') : '';
        $to = is_array($range) ? (string) ($range['to'] ?? '') : '';
        if (!self::valid_day($from) || !self::valid_day($to) || $from > $to || $from < '2015-01-01') {
            return $fail('بازه‌ی تاریخ گزارش درست نیست.');
        }
        $span = (int) round((strtotime($to . ' UTC') - strtotime($from . ' UTC')) / 86400) + 1;
        if ($span > self::MAX_DAYS || $to > gmdate('Y-m-d', strtotime($today . ' UTC') + 86400)) {
            return $fail('بازه‌ی تاریخ گزارش بیش از حد مجاز است.');
        }
        $rows_in = $body['rows'] ?? array();
        $days_in = $body['days'] ?? array();
        if (!is_array($rows_in) || !is_array($days_in) || count($rows_in) > self::MAX_ROWS || count($days_in) > self::MAX_DAYS) {
            return $fail('تعداد ردیف‌های گزارش بیش از حد مجاز است.');
        }
        $rows = array();
        foreach ($rows_in as $r) {
            if (!is_array($r)) {
                return $fail('یکی از ردیف‌های گزارش درست نیست.');
            }
            $d = (string) ($r['d'] ?? '');
            $p = self::count_value($r['p'] ?? null, PHP_INT_MAX);
            $v = self::count_value($r['v'] ?? 0, PHP_INT_MAX);
            $u = self::count_value($r['u'] ?? null, self::MAX_COUNT);
            $o = self::count_value($r['o'] ?? null, self::MAX_COUNT);
            $rev = self::count_value($r['r'] ?? null, self::MAX_REVENUE);
            if (!self::valid_day($d) || $d < $from || $d > $to || $p === null || $p < 1 || $v === null || $u === null || $o === null || $rev === null) {
                return $fail('یکی از ردیف‌های گزارش درست نیست.');
            }
            $key = $d . '|' . $p . '|' . $v;
            if (isset($rows[$key])) {
                $rows[$key]['u'] += $u;
                $rows[$key]['o'] += $o;
                $rows[$key]['r'] += $rev;
            } else {
                $rows[$key] = array('d' => $d, 'p' => $p, 'v' => $v, 'u' => $u, 'o' => $o, 'r' => $rev);
            }
        }
        $days = array();
        foreach ($days_in as $r) {
            if (!is_array($r)) {
                return $fail('یکی از ردیف‌های روزانه درست نیست.');
            }
            $d = (string) ($r['d'] ?? '');
            $u = self::count_value($r['u'] ?? null, self::MAX_COUNT);
            $o = self::count_value($r['o'] ?? null, self::MAX_COUNT);
            $rev = self::count_value($r['r'] ?? null, self::MAX_REVENUE);
            if (!self::valid_day($d) || $d < $from || $d > $to || $u === null || $o === null || $rev === null) {
                return $fail('یکی از ردیف‌های روزانه درست نیست.');
            }
            $days[$d] = array('u' => ($days[$d]['u'] ?? 0) + $u, 'o' => ($days[$d]['o'] ?? 0) + $o, 'r' => ($days[$d]['r'] ?? 0) + $rev);
        }
        $sum_in = $body['summary'] ?? null;
        if (!is_array($sum_in)) {
            return $fail('خلاصه‌ی ورود محصول‌ها درست نیست.');
        }
        $imported = self::count_value($sum_in['imported'] ?? null, 10000000);
        $current = self::count_value($sum_in['current'] ?? null, 10000000);
        $removed = self::count_value($sum_in['removed'] ?? null, 10000000);
        if ($imported === null || $current === null || $removed === null) {
            return $fail('خلاصه‌ی ورود محصول‌ها درست نیست.');
        }
        $version = substr(preg_replace('/[^0-9A-Za-z.\-]/', '', (string) ($body['client_version'] ?? '')) ?? '', 0, 20);
        return array('error' => '', 'from' => $from, 'to' => $to, 'rows' => $rows, 'days' => $days, 'summary' => array('imported' => $imported, 'current' => $current, 'removed' => $removed), 'client_version' => $version);
    }

    // ------------------------------------------------------------------ ذخیره

    /**
     * ذخیره با «جایگزینی بازه»: ردیف‌های همین سایت در بازه‌ی گزارش پاک و تازه‌ها نوشته می‌شوند؛ پس ارسال تکراری
     * هیچ عددی را دو برابر نمی‌کند و ردیفی که بعداً صفر شده (مثلاً با استرداد) از بین می‌رود.
     *
     * @return array{accepted:int,ignored:int}
     */
    public static function store(int $site_id, array $valid): array {
        global $wpdb;
        $daily = HMW_DB::report_daily_table();
        $days_t = HMW_DB::report_days_table();
        $summary_t = HMW_DB::report_summary_table();
        $products = HMW_DB::products_table();

        // فقط محصول‌هایی که در مبدا واقعاً وجود دارند.
        $ids = array_values(array_unique(array_map(static fn (array $r): int => $r['p'], $valid['rows'])));
        $known = array();
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '%d'));
            $found = $wpdb->get_col($wpdb->prepare("SELECT source_product_id FROM {$products} WHERE source_product_id IN ({$ph})", $chunk));
            foreach (is_array($found) ? $found : array() as $id) {
                $known[(int) $id] = true;
            }
        }
        $accepted = 0;
        $ignored = 0;
        $values = array();
        foreach ($valid['rows'] as $r) {
            if (!isset($known[$r['p']])) {
                $ignored++;
                continue;
            }
            $accepted++;
            $values[] = $wpdb->prepare('(%d,%s,%d,%d,%d,%d,%d)', $site_id, $r['d'], $r['p'], $r['v'], $r['u'], $r['o'], $r['r']);
        }

        $wpdb->query('BEGIN');
        $wpdb->query($wpdb->prepare("DELETE FROM {$daily} WHERE site_id = %d AND day BETWEEN %s AND %s", $site_id, $valid['from'], $valid['to']));
        $wpdb->query($wpdb->prepare("DELETE FROM {$days_t} WHERE site_id = %d AND day BETWEEN %s AND %s", $site_id, $valid['from'], $valid['to']));
        foreach (array_chunk($values, 200) as $chunk) {
            $wpdb->query("INSERT INTO {$daily} (site_id, day, source_product_id, source_variation_id, units, orders, revenue) VALUES " . implode(',', $chunk));
        }
        $day_values = array();
        foreach ($valid['days'] as $d => $r) {
            $day_values[] = $wpdb->prepare('(%d,%s,%d,%d,%d)', $site_id, $d, $r['u'], $r['o'], $r['r']);
        }
        foreach (array_chunk($day_values, 100) as $chunk) {
            $wpdb->query("INSERT INTO {$days_t} (site_id, day, units, orders, revenue) VALUES " . implode(',', $chunk));
        }

        $now = current_time('mysql', true);
        $existing = $wpdb->get_var($wpdb->prepare("SELECT first_report_at FROM {$summary_t} WHERE site_id = %d", $site_id));
        $row = array(
            'imported_total' => $valid['summary']['imported'],
            'current_count' => $valid['summary']['current'],
            'removed_count' => $valid['summary']['removed'],
            'client_version' => $valid['client_version'] !== '' ? $valid['client_version'] : null,
            'last_report_at' => $now,
            'last_range_to' => $valid['to'],
        );
        if ($existing === null) {
            $wpdb->insert($summary_t, array_merge(array('site_id' => $site_id, 'first_report_at' => $now), $row));
        } else {
            $wpdb->update($summary_t, $row, array('site_id' => $site_id));
        }
        $wpdb->query('COMMIT');
        return array('accepted' => $accepted, 'ignored' => $ignored);
    }

    public static function delete_site_data(int $site_id): void {
        global $wpdb;
        foreach (array(HMW_DB::report_daily_table(), HMW_DB::report_days_table(), HMW_DB::report_summary_table()) as $t) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$t} WHERE site_id = %d", $site_id));
        }
    }

    // ------------------------------------------------------------------ پرسش‌ها

    public const SORTS = array('domain' => 's.domain', 'prefix' => 's.sku_prefix', 'imported' => 'imported_total', 'units' => 'units', 'orders' => 'orders', 'revenue' => 'revenue', 'last' => 'last_report_at');

    /**
     * جدول همه‌ی دامنه‌ها. $from/$to به‌صورت YYYY-MM-DD (null = بدون محدودیت).
     *
     * @return array{rows:array<int,array<string,mixed>>,totals:array{units:int,orders:int,revenue:int,imported:int,current:int}}
     */
    public static function overview(?string $from, ?string $to, string $orderby = 'domain', string $order = 'asc', string $search = ''): array {
        global $wpdb;
        $sites_t = HMW_Sites::table();
        $sum_t = HMW_DB::report_summary_table();
        $days_t = HMW_DB::report_days_table();
        $on = 'd.site_id = s.id';
        $args = array();
        if ($from !== null) {
            $on .= ' AND d.day >= %s';
            $args[] = $from;
        }
        if ($to !== null) {
            $on .= ' AND d.day <= %s';
            $args[] = $to;
        }
        $where = '1=1';
        if ($search !== '') {
            $where = 's.domain LIKE %s';
            $args[] = '%' . $wpdb->esc_like(strtolower($search)) . '%';
        }
        $col = self::SORTS[$orderby] ?? 's.domain';
        $dir = strtolower($order) === 'desc' ? 'DESC' : 'ASC';
        $sql = "SELECT s.id, s.domain, s.sku_prefix, s.status, MAX(sm.imported_total) AS imported_total, MAX(sm.current_count) AS current_count, MAX(sm.removed_count) AS removed_count,
                MAX(sm.last_report_at) AS last_report_at, MAX(sm.client_version) AS client_version,
                COALESCE(SUM(d.units),0) AS units, COALESCE(SUM(d.orders),0) AS orders, COALESCE(SUM(d.revenue),0) AS revenue
            FROM {$sites_t} s LEFT JOIN {$sum_t} sm ON sm.site_id = s.id LEFT JOIN {$days_t} d ON {$on}
            WHERE {$where} GROUP BY s.id, s.domain, s.sku_prefix, s.status ORDER BY {$col} {$dir}, s.domain ASC";
        $rows = $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql, ARRAY_A);
        $rows = is_array($rows) ? $rows : array();
        $totals = array('units' => 0, 'orders' => 0, 'revenue' => 0, 'imported' => 0, 'current' => 0);
        foreach ($rows as &$r) {
            foreach (array('imported_total', 'current_count', 'removed_count', 'units', 'orders', 'revenue') as $k) {
                $r[$k] = $r[$k] === null ? null : (int) $r[$k];
            }
            $totals['units'] += (int) $r['units'];
            $totals['orders'] += (int) $r['orders'];
            $totals['revenue'] += (int) $r['revenue'];
            $totals['imported'] += (int) ($r['imported_total'] ?? 0);
            $totals['current'] += (int) ($r['current_count'] ?? 0);
            $r['status_view'] = self::status_for($r['last_report_at']);
        }
        unset($r);
        return array('rows' => $rows, 'totals' => $totals);
    }

    /** @return array{key:string,label:string} */
    public static function status_for(?string $last_utc, ?int $now = null): array {
        if (empty($last_utc)) {
            return array('key' => 'none', 'label' => 'هنوز گزارشی نرسیده');
        }
        $age = ($now ?? time()) - (int) strtotime($last_utc . ' UTC');
        return $age <= self::STALE_DAYS * 86400 ? array('key' => 'fresh', 'label' => 'به‌روز') : array('key' => 'stale', 'label' => 'قدیمی‌تر از ۳ روز');
    }

    /** فروش روزانه‌ی یک سایت (مرتب بر اساس روز). @return array<int,array{day:string,units:int,orders:int,revenue:int}> */
    public static function site_series(int $site_id, ?string $from, ?string $to): array {
        global $wpdb;
        $sql = 'SELECT day, units, orders, revenue FROM ' . HMW_DB::report_days_table() . ' WHERE site_id = %d';
        $args = array($site_id);
        if ($from !== null) {
            $sql .= ' AND day >= %s';
            $args[] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND day <= %s';
            $args[] = $to;
        }
        $rows = $wpdb->get_results($wpdb->prepare($sql . ' ORDER BY day ASC', $args), ARRAY_A);
        return array_map(static fn (array $r): array => array('day' => (string) $r['day'], 'units' => (int) $r['units'], 'orders' => (int) $r['orders'], 'revenue' => (int) $r['revenue']), is_array($rows) ? $rows : array());
    }

    /** پرفروش‌ها (بر اساس محصول مبدا؛ تنوع‌ها جمع می‌شوند). */
    public static function site_top_products(int $site_id, ?string $from, ?string $to, int $limit = 50): array {
        global $wpdb;
        $sql = 'SELECT d.source_product_id AS pid, SUM(d.units) AS units, SUM(d.orders) AS orders, SUM(d.revenue) AS revenue, MAX(p.name) AS name, MAX(p.sku) AS sku
            FROM ' . HMW_DB::report_daily_table() . ' d LEFT JOIN ' . HMW_DB::products_table() . ' p ON p.source_product_id = d.source_product_id WHERE d.site_id = %d';
        $args = array($site_id);
        if ($from !== null) {
            $sql .= ' AND d.day >= %s';
            $args[] = $from;
        }
        if ($to !== null) {
            $sql .= ' AND d.day <= %s';
            $args[] = $to;
        }
        $sql .= ' GROUP BY d.source_product_id ORDER BY units DESC, revenue DESC LIMIT %d';
        $args[] = max(1, $limit);
        $rows = $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
        return is_array($rows) ? array_map(static fn (array $r): array => array(
            'pid' => (int) $r['pid'], 'name' => (string) ($r['name'] ?? ''), 'sku' => (string) ($r['sku'] ?? ''),
            'units' => (int) $r['units'], 'orders' => (int) $r['orders'], 'revenue' => (int) $r['revenue'],
        ), $rows) : array();
    }

    /** SKUِ محصول برای یک دامنه: hmp-… با پیشوند همان دامنه (همان قاعده‌ی ورود در افزونه‌ی مشتری). */
    public static function sku_for_site(string $source_sku, string $prefix): string {
        if ($source_sku === '') {
            return '';
        }
        return stripos($source_sku, 'hmp') === 0 ? rtrim($prefix, '-') . substr($source_sku, 3) : $source_sku;
    }

    // ------------------------------------------------------------------ CSV

    /** سلول CSV امن: مقدارهای متنی که با = + - @ (یا Tab/CR) شروع می‌شوند فرمول نمی‌شوند. */
    public static function csv_cell($value): string {
        if (is_int($value) || is_float($value)) {
            $text = (string) $value;
        } else {
            $text = (string) $value;
            if ($text !== '' && strpbrk($text[0], "=+-@\t\r") !== false) {
                $text = "'" . $text;
            }
        }
        return '"' . str_replace('"', '""', $text) . '"';
    }

    /** UTF-8 با BOM (فارسی در اکسل درست دیده شود)؛ جداکننده‌ی ویرگول. */
    public static function csv(array $header, array $rows): string {
        $lines = array(implode(',', array_map(array(__CLASS__, 'csv_cell'), $header)));
        foreach ($rows as $row) {
            $lines[] = implode(',', array_map(array(__CLASS__, 'csv_cell'), $row));
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }
}
