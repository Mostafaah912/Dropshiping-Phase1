<?php

defined('ABSPATH') || exit;

/**
 * صفحه‌ی «گزارش‌ها» در افزونه‌ی ادمین: جدول همه‌ی دامنه‌ها، جزئیات هر دامنه با نمودار و خروجی CSV.
 * فقط مدیر؛ همه‌ی خروجی‌ها escape، فرم‌ها و دانلودها با nonce، پرسش‌ها prepare شده‌اند.
 */
final class HMW_Reports_Page {
    public const SLUG = 'heymode-wholesale-reports';
    private const CAPABILITY = 'manage_options';

    public static function init(): void {
        add_action('admin_post_hmw_reports_csv', array(__CLASS__, 'handle_csv'));
    }

    public static function url(array $args = array()): string {
        return add_query_arg(array_merge(array('page' => self::SLUG), $args), admin_url('admin.php'));
    }

    // ------------------------------------------------------------------ فیلتر زمان

    /**
     * @param array<string,mixed> $get ورودی خام (مثل $_GET)
     * @return array{from:?string,to:?string,label:string,errors:string[],quick:string,mode:string,from_text:string,to_text:string}
     */
    public static function resolve_filter(array $get, ?string $today = null): array {
        $today = $today ?? HMW_Jalali::today_tehran();
        $text = static fn (string $k): string => isset($get[$k]) ? trim(sanitize_text_field((string) $get[$k])) : '';
        $quick = $text('quick');
        $mode = $text('mode');
        $errors = array();
        $from = null;
        $to = null;
        $label = 'همه‌ی زمان‌ها';
        $day = static fn (string $base, int $minus): string => gmdate('Y-m-d', strtotime($base . ' UTC') - $minus * 86400);

        if (in_array($quick, array('today', '7', '30', 'month', 'all'), true)) {
            $mode = 'range';
            if ($quick === 'today') {
                [$from, $to, $label] = array($today, $today, 'امروز');
            } elseif ($quick === '7') {
                [$from, $to, $label] = array($day($today, 6), $today, '۷ روز اخیر');
            } elseif ($quick === '30') {
                [$from, $to, $label] = array($day($today, 29), $today, '۳۰ روز اخیر');
            } elseif ($quick === 'month') {
                [$from, $to, $label] = array(HMW_Jalali::month_start($today), $today, 'این ماه');
            }
            return array('from' => $from, 'to' => $to, 'label' => $label, 'errors' => array(), 'quick' => $quick, 'mode' => 'range',
                'from_text' => $from ? HMW_Jalali::short($from) : '', 'to_text' => $to ? HMW_Jalali::short($to) : '');
        }
        if ($quick === '' && $mode === '' && !isset($get['from']) && !isset($get['to'])) {
            // پیش‌فرض: ۳۰ روز اخیر
            return self::resolve_filter(array('quick' => '30'), $today);
        }
        $from_text = $text('from');
        $to_text = $text('to');
        if ($from_text !== '' && ($from = HMW_Jalali::parse($from_text)) === null) {
            $errors[] = 'تاریخ شروع درست نیست؛ لطفاً مثل ۱۴۰۵/۰۷/۲۰ بنویسید.';
        }
        if ($to_text !== '' && ($to = HMW_Jalali::parse($to_text)) === null) {
            $errors[] = 'تاریخ پایان درست نیست؛ لطفاً مثل ۱۴۰۵/۰۷/۲۰ بنویسید.';
        }
        if ($mode === 'until') {
            $from = null;
            if ($to === null && $errors === array()) {
                $errors[] = 'برای «از اول تا تاریخ» یک تاریخ پایان بنویسید.';
            }
        } else {
            $mode = 'range';
        }
        if ($from !== null && $to !== null && $from > $to) {
            [$from, $to] = array($to, $from);
            $errors[] = 'تاریخ شروع بعد از پایان بود؛ جابه‌جا شد.';
        }
        if ($from !== null && $to !== null) {
            $label = 'از ' . HMW_Jalali::format($from) . ' تا ' . HMW_Jalali::format($to);
        } elseif ($to !== null) {
            $label = ($mode === 'until' ? 'از اول تا ' : 'تا ') . HMW_Jalali::format($to);
        } elseif ($from !== null) {
            $label = 'از ' . HMW_Jalali::format($from) . ' به بعد';
        }
        return array('from' => $from, 'to' => $to, 'label' => $label, 'errors' => $errors, 'quick' => '', 'mode' => $mode,
            'from_text' => $from ? HMW_Jalali::short($from) : $from_text, 'to_text' => $to ? HMW_Jalali::short($to) : $to_text);
    }

    /** @return array<string,string> */
    private static function filter_args(array $f): array {
        if ($f['quick'] !== '') {
            return array('quick' => $f['quick']);
        }
        $a = array('mode' => $f['mode']);
        if ($f['from_text'] !== '') {
            $a['from'] = $f['from_text'];
        }
        if ($f['to_text'] !== '') {
            $a['to'] = $f['to_text'];
        }
        return $a;
    }

    // ------------------------------------------------------------------ CSV

    public static function handle_csv(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-wholesale'));
        }
        check_admin_referer('hmw_reports_csv');
        $get = wp_unslash($_GET);
        $f = self::resolve_filter($get);
        $view = isset($get['view']) ? sanitize_key((string) $get['view']) : 'overview';
        $site_id = isset($get['site']) ? (int) $get['site'] : 0;
        [$name, $content] = self::build_csv($view, $f, $site_id, $get);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        echo $content; // phpcs:ignore WordPress.Security.EscapeOutput -- CSV با سلول‌های امن‌شده
        exit;
    }

    /** @return array{0:string,1:string} [نام فایل، محتوا] */
    public static function build_csv(string $view, array $f, int $site_id, array $get = array()): array {
        $stamp = gmdate('Ymd');
        if ($view === 'site_products' || $view === 'site_days') {
            $site = HMW_Sites::find($site_id);
            if (!$site) {
                return array("heymode-report-{$stamp}.csv", HMW_Reports::csv(array('پیام'), array(array('دامنه پیدا نشد.'))));
            }
            if ($view === 'site_days') {
                $rows = array();
                foreach (HMW_Reports::site_series($site_id, $f['from'], $f['to']) as $r) {
                    $rows[] = array(HMW_Jalali::latin_digits(HMW_Jalali::short($r['day'])), $r['units'], $r['orders'], $r['revenue']);
                }
                return array("heymode-report-{$site['domain']}-days-{$stamp}.csv", HMW_Reports::csv(array('روز (شمسی)', 'تعداد فروش (واحد)', 'تعداد سفارش', 'مبلغ فروش (تومان)'), $rows));
            }
            $prefix = HMW_Sites::sku_prefix_for($site);
            $rows = array();
            foreach (HMW_Reports::site_top_products($site_id, $f['from'], $f['to'], 1000) as $r) {
                $rows[] = array($r['name'], HMW_Reports::sku_for_site($r['sku'], $prefix), $r['units'], $r['orders'], $r['revenue']);
            }
            return array("heymode-report-{$site['domain']}-products-{$stamp}.csv", HMW_Reports::csv(array('نام محصول', 'SKU', 'تعداد فروش (واحد)', 'تعداد سفارش', 'مبلغ فروش (تومان)'), $rows));
        }
        $data = HMW_Reports::overview($f['from'], $f['to'], isset($get['orderby']) ? (string) $get['orderby'] : 'domain', isset($get['order']) ? (string) $get['order'] : 'asc', isset($get['q']) ? sanitize_text_field((string) $get['q']) : '');
        $rows = array();
        foreach ($data['rows'] as $r) {
            $rows[] = array($r['domain'], $r['sku_prefix'], $r['imported_total'] ?? '', $r['current_count'] ?? '', $r['removed_count'] ?? '', $r['units'], $r['orders'], $r['revenue'],
                $r['last_report_at'] ? HMW_Jalali::latin_digits(HMW_Jalali::short(substr((string) $r['last_report_at'], 0, 10))) : '', $r['status_view']['label']);
        }
        $t = $data['totals'];
        $rows[] = array('جمع کل', '', $t['imported'], $t['current'], '', $t['units'], $t['orders'], $t['revenue'], '', '');
        return array("heymode-report-overview-{$stamp}.csv", HMW_Reports::csv(array('دامنه', 'پیشوند SKU', 'محصولات واردشده', 'موجود در سایت', 'حذف‌شده یا ناموجود', 'تعداد فروش (واحد)', 'تعداد سفارش', 'مبلغ فروش (تومان)', 'آخرین گزارش (شمسی)', 'وضعیت'), $rows));
    }

    private static function csv_url(string $view, array $f, array $extra = array()): string {
        return wp_nonce_url(add_query_arg(array_merge(array('action' => 'hmw_reports_csv', 'view' => $view), self::filter_args($f), $extra), admin_url('admin-post.php')), 'hmw_reports_csv');
    }

    // ------------------------------------------------------------------ صفحه

    private static function style(): string {
        return '<style>
.hmw-reports{max-width:1300px}
.hmw-reports .hmw-card{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 16px;margin:12px 0}
.hmw-reports .hmw-chips a{display:inline-block;margin:2px 0 2px 6px;padding:6px 12px;border:1px solid #c3c4c7;border-radius:999px;text-decoration:none;min-height:20px}
.hmw-reports .hmw-chips a[aria-current="true"]{background:#2271b1;color:#fff;border-color:#2271b1}
.hmw-reports .hmw-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch}
.hmw-reports table.widefat th,.hmw-reports table.widefat td{white-space:nowrap}
.hmw-reports .hmw-num{text-align:left;direction:ltr;unicode-bidi:plaintext}
.hmw-reports .hmw-badge{display:inline-block;padding:2px 10px;border-radius:999px;font-weight:600}
.hmw-reports .hmw-badge--fresh{background:#e6f4ea;color:#0a5c1a}
.hmw-reports .hmw-badge--stale{background:#fff3d6;color:#6b4a00}
.hmw-reports .hmw-badge--none{background:#f0f0f1;color:#50575e}
.hmw-reports .hmw-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}
.hmw-reports .hmw-stats div{background:#f6f7f7;border-radius:8px;padding:10px 12px}
.hmw-reports .hmw-stats strong{display:block;font-size:20px}
.hmw-reports summary{cursor:pointer;font-weight:600;min-height:32px}
.hmw-reports input[type=text]{min-height:36px}
.hmw-reports .hmw-chart{width:100%;height:auto;max-width:100%}
@media (max-width:782px){.hmw-reports .button{min-height:40px;line-height:38px}.hmw-reports .hmw-chips a{padding:10px 14px}}
</style>';
    }

    public static function render_page(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-wholesale'));
        }
        $get = wp_unslash($_GET);
        $f = self::resolve_filter($get);
        echo '<div class="wrap hmw-reports" dir="rtl" lang="fa">' . self::style();
        $site_id = isset($get['site']) ? (int) $get['site'] : 0;
        if ($site_id > 0 && ($site = HMW_Sites::find($site_id))) {
            self::render_site($site, $f, $get);
        } else {
            self::render_overview($f, $get);
        }
        echo '</div>';
    }

    private static function render_filters(array $f, array $hidden = array()): void {
        $quicks = array('today' => 'امروز', '7' => '۷ روز اخیر', '30' => '۳۰ روز اخیر', 'month' => 'این ماه', 'all' => 'همه‌ی زمان‌ها');
        echo '<details class="hmw-card" open><summary>بازه‌ی زمان: ' . esc_html($f['label']) . '</summary>';
        foreach ($f['errors'] as $err) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($err) . '</p></div>';
        }
        echo '<p class="hmw-chips" role="group" aria-label="بازه‌های آماده">';
        foreach ($quicks as $k => $label) {
            echo '<a href="' . esc_url(self::url(array_merge($hidden, array('quick' => $k)))) . '"' . ($f['quick'] === (string) $k ? ' aria-current="true"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</p>';
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '">';
        foreach ($hidden as $k => $v) {
            echo '<input type="hidden" name="' . esc_attr((string) $k) . '" value="' . esc_attr((string) $v) . '">';
        }
        echo '<label>از تاریخ<br><input type="text" name="from" value="' . esc_attr($f['mode'] === 'until' ? '' : $f['from_text']) . '" placeholder="۱۴۰۵/۰۷/۰۱" inputmode="numeric" dir="ltr" style="width:130px"></label>';
        echo '<label>تا تاریخ<br><input type="text" name="to" value="' . esc_attr($f['to_text']) . '" placeholder="۱۴۰۵/۰۷/۳۰" inputmode="numeric" dir="ltr" style="width:130px"></label>';
        echo '<label style="display:flex;gap:6px;align-items:center;min-height:36px"><input type="checkbox" name="mode" value="until"' . ($f['mode'] === 'until' ? ' checked' : '') . '> همه‌ی زمان‌ها تا این تاریخ (از اول تا «تا تاریخ»)</label>';
        echo '<button class="button button-primary" type="submit">نمایش</button></form>';
        echo '<p class="description">تاریخ را شمسی بنویسید؛ مثلاً ۱۴۰۵/۰۷/۲۰. «تا آن تاریخ» یعنی مجموع فروش از اول تا همان روز.</p>';
        echo '</details>';
    }

    private static function sort_link(string $key, string $label, string $current, string $dir, array $f, string $q): string {
        $next = ($current === $key && $dir === 'asc') ? 'desc' : 'asc';
        $args = array_merge(self::filter_args($f), array('orderby' => $key, 'order' => $next));
        if ($q !== '') {
            $args['q'] = $q;
        }
        $arrow = $current === $key ? ($dir === 'asc' ? ' ▲' : ' ▼') : '';
        return '<a href="' . esc_url(self::url($args)) . '">' . esc_html($label . $arrow) . '</a>';
    }

    private static function render_overview(array $f, array $get): void {
        $orderby = isset($get['orderby']) && isset(HMW_Reports::SORTS[(string) $get['orderby']]) ? (string) $get['orderby'] : 'domain';
        $dir = isset($get['order']) && strtolower((string) $get['order']) === 'desc' ? 'desc' : 'asc';
        $q = isset($get['q']) ? sanitize_text_field((string) $get['q']) : '';
        $data = HMW_Reports::overview($f['from'], $f['to'], $orderby, $dir, $q);
        $t = $data['totals'];

        echo '<h1>گزارش‌ها</h1>';
        echo '<p>برای هر دامنه نشان می‌دهد چند محصول وارد کرده و در بازه‌ی انتخابی چند تا فروخته است. این اعداد را خودِ افزونه‌ی هر سایت مشتری می‌فرستد؛ نام و اطلاعات خریداران هرگز فرستاده نمی‌شود.</p>';
        self::render_filters($f);

        echo '<div class="hmw-card"><form method="get" action="' . esc_url(admin_url('admin.php')) . '" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '">';
        foreach (self::filter_args($f) as $k => $v) {
            echo '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr((string) $v) . '">';
        }
        echo '<label class="screen-reader-text" for="hmw_q">جستجوی دامنه</label><input type="text" id="hmw_q" name="q" value="' . esc_attr($q) . '" placeholder="جستجوی دامنه" dir="ltr">';
        echo '<button class="button" type="submit">جستجو</button>';
        echo '<a class="button" href="' . esc_url(self::csv_url('overview', $f, array('orderby' => $orderby, 'order' => $dir, 'q' => $q))) . '">دریافت فایل اکسل (CSV)</a>';
        echo '</form></div>';

        if (!$data['rows']) {
            echo '<div class="hmw-card"><p>' . ($q !== '' ? 'دامنه‌ای با این نام پیدا نشد.' : 'هنوز دامنه‌ای ثبت نشده است. از بخش «سایت‌های مشتری» دامنه اضافه کنید.') . '</p></div>';
            return;
        }
        $has_report = (bool) array_filter($data['rows'], static fn (array $r): bool => !empty($r['last_report_at']));
        if (!$has_report) {
            echo '<div class="notice notice-info inline"><p>هنوز هیچ دامنه‌ای گزارشی نفرستاده است. گزارش‌ها بعد از بروزرسانی روزانه‌ی هر سایت (ساعت ۶ صبح) می‌رسد و نسخه‌ی افزونه‌ی مشتری باید ۰.۱۳.۰ یا بالاتر باشد.</p></div>';
        }
        echo '<div class="hmw-card hmw-scroll"><table class="widefat striped"><caption class="screen-reader-text">گزارش دامنه‌ها؛ ' . esc_html($f['label']) . '</caption><thead><tr>';
        $cols = array('domain' => 'دامنه', 'prefix' => 'پیشوند SKU', 'imported' => 'محصولات واردشده', 'units' => 'تعداد فروش (واحد)', 'orders' => 'تعداد سفارش', 'revenue' => 'مبلغ فروش', 'last' => 'آخرین گزارش');
        foreach ($cols as $key => $label) {
            echo '<th scope="col"' . ($orderby === $key ? ' aria-sort="' . ($dir === 'asc' ? 'ascending' : 'descending') . '"' : '') . '>' . self::sort_link($key, $label, $orderby, $dir, $f, $q) . '</th>';
        }
        echo '<th scope="col">وضعیت</th></tr></thead><tbody>';
        foreach ($data['rows'] as $r) {
            $imp = $r['imported_total'] === null ? '-' : HMW_Jalali::number($r['imported_total']) . ' (فعلی ' . HMW_Jalali::number((int) $r['current_count']) . ')';
            echo '<tr><td dir="ltr"><a href="' . esc_url(self::url(array_merge(self::filter_args($f), array('site' => (int) $r['id'])))) . '">' . esc_html((string) $r['domain']) . '</a></td>';
            echo '<td dir="ltr"><code>' . esc_html((string) $r['sku_prefix']) . '</code></td>';
            echo '<td class="hmw-num">' . esc_html($imp) . '</td>';
            echo '<td class="hmw-num">' . esc_html(HMW_Jalali::number($r['units'])) . '</td>';
            echo '<td class="hmw-num">' . esc_html(HMW_Jalali::number($r['orders'])) . '</td>';
            echo '<td class="hmw-num">' . esc_html(HMW_Jalali::toman($r['revenue'])) . '</td>';
            echo '<td>' . esc_html($r['last_report_at'] ? HMW_Jalali::format_utc((string) $r['last_report_at']) : '-') . '</td>';
            echo '<td><span class="hmw-badge hmw-badge--' . esc_attr($r['status_view']['key']) . '">' . esc_html($r['status_view']['label']) . '</span></td></tr>';
        }
        echo '</tbody><tfoot><tr><th scope="row">جمع کل</th><td></td><td class="hmw-num">' . esc_html(HMW_Jalali::number($t['imported']) . ' (فعلی ' . HMW_Jalali::number($t['current']) . ')') . '</td>';
        echo '<td class="hmw-num">' . esc_html(HMW_Jalali::number($t['units'])) . '</td><td class="hmw-num">' . esc_html(HMW_Jalali::number($t['orders'])) . '</td><td class="hmw-num">' . esc_html(HMW_Jalali::toman($t['revenue'])) . '</td><td></td><td></td></tr></tfoot></table></div>';
    }

    private static function render_site(array $site, array $f, array $get): void {
        $id = (int) $site['id'];
        $prefix = HMW_Sites::sku_prefix_for($site);
        $metric = isset($get['metric']) && $get['metric'] === 'revenue' ? 'revenue' : 'units';
        $one = HMW_Reports::overview($f['from'], $f['to'], 'domain', 'asc', '');
        $row = null;
        foreach ($one['rows'] as $r) {
            if ((int) $r['id'] === $id) {
                $row = $r;
            }
        }
        $series = HMW_Reports::site_series($id, $f['from'], $f['to']);
        $top = HMW_Reports::site_top_products($id, $f['from'], $f['to'], 50);
        echo '<p><a href="' . esc_url(self::url(self::filter_args($f))) . '">← بازگشت به همه‌ی دامنه‌ها</a></p>';
        echo '<h1 dir="ltr" style="text-align:right">' . esc_html((string) $site['domain']) . '</h1>';
        self::render_filters($f, array('site' => $id));
        if (!$row || empty($row['last_report_at'])) {
            echo '<div class="hmw-card"><p>این دامنه هنوز گزارشی نفرستاده است (احتمالاً نسخه‌ی افزونه‌اش قدیمی است).</p><p class="description">پیشوند SKU این دامنه: <code dir="ltr">' . esc_html($prefix) . '</code></p></div>';
            return;
        }
        echo '<div class="hmw-card hmw-stats">';
        $cells = array('محصولات واردشده' => HMW_Jalali::number((int) $row['imported_total']), 'موجود در سایت' => HMW_Jalali::number((int) $row['current_count']), 'حذف‌شده یا ناموجود' => HMW_Jalali::number((int) $row['removed_count']),
            'تعداد فروش (واحد)' => HMW_Jalali::number($row['units']), 'تعداد سفارش' => HMW_Jalali::number($row['orders']), 'مبلغ فروش' => HMW_Jalali::toman($row['revenue']));
        foreach ($cells as $label => $value) {
            echo '<div><span>' . esc_html($label) . '</span><strong>' . esc_html($value) . '</strong></div>';
        }
        echo '</div>';
        echo '<p class="description">آخرین گزارش: ' . esc_html(HMW_Jalali::format_utc((string) $row['last_report_at'])) . ' — پیشوند SKU: <code dir="ltr">' . esc_html($prefix) . '</code>'
            . ($row['client_version'] ? ' — نسخه‌ی افزونه‌ی مشتری: ' . esc_html(HMW_Jalali::digits((string) $row['client_version'])) : '') . '</p>';

        echo '<div class="hmw-card"><h2 style="margin-top:0">فروش روزانه</h2><p class="hmw-chips">';
        foreach (array('units' => 'تعداد فروش', 'revenue' => 'مبلغ فروش') as $k => $label) {
            echo '<a href="' . esc_url(self::url(array_merge(self::filter_args($f), array('site' => $id, 'metric' => $k)))) . '"' . ($metric === $k ? ' aria-current="true"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</p>' . self::chart_svg($series, $metric) . '</div>';

        echo '<div class="hmw-card"><h2 style="margin-top:0">محصولات پرفروش</h2><p>';
        echo '<a class="button" href="' . esc_url(self::csv_url('site_products', $f, array('site' => $id))) . '">دریافت فایل اکسل (محصولات)</a> ';
        echo '<a class="button" href="' . esc_url(self::csv_url('site_days', $f, array('site' => $id))) . '">دریافت فایل اکسل (روزانه)</a></p>';
        if (!$top) {
            echo '<p>در این بازه فروشی ثبت نشده است.</p></div>';
            return;
        }
        echo '<div class="hmw-scroll"><table class="widefat striped"><thead><tr><th scope="col">نام محصول</th><th scope="col">SKU</th><th scope="col">تعداد فروش (واحد)</th><th scope="col">تعداد سفارش</th><th scope="col">مبلغ فروش</th></tr></thead><tbody>';
        foreach ($top as $p) {
            echo '<tr><td>' . esc_html($p['name'] !== '' ? $p['name'] : 'محصول ' . HMW_Jalali::digits((string) $p['pid'])) . '</td><td dir="ltr"><code>' . esc_html(HMW_Reports::sku_for_site($p['sku'], $prefix)) . '</code></td>';
            echo '<td class="hmw-num">' . esc_html(HMW_Jalali::number($p['units'])) . '</td><td class="hmw-num">' . esc_html(HMW_Jalali::number($p['orders'])) . '</td><td class="hmw-num">' . esc_html(HMW_Jalali::toman($p['revenue'])) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    /**
     * نمودار میله‌ای ساده (SVG درون‌خطی، بدون کتابخانه). اگر بیش از ۶۲ روز باشد، هفتگی جمع می‌شود.
     * @param array<int,array{day:string,units:int,orders:int,revenue:int}> $series
     */
    public static function chart_svg(array $series, string $metric): string {
        if (!$series) {
            return '<p>در این بازه فروشی ثبت نشده است.</p>';
        }
        $bars = array();
        if (count($series) > HMW_Reports::MAX_DAYS) {
            $start = strtotime($series[0]['day'] . ' UTC');
            foreach ($series as $s) {
                $week = intdiv((int) ((strtotime($s['day'] . ' UTC') - $start) / 86400), 7);
                $bars[$week]['day'] = $bars[$week]['day'] ?? $s['day'];
                $bars[$week]['v'] = ($bars[$week]['v'] ?? 0) + $s[$metric];
            }
            $bars = array_values($bars);
            $unit = 'هفته';
        } else {
            foreach ($series as $s) {
                $bars[] = array('day' => $s['day'], 'v' => $s[$metric]);
            }
            $unit = 'روز';
        }
        $max = max(1, max(array_column($bars, 'v')));
        $w = 760;
        $h = 240;
        $pad_l = 8;
        $pad_b = 36;
        $pad_t = 24;
        $n = count($bars);
        $slot = ($w - $pad_l * 2) / $n;
        $bw = max(2.0, min(34.0, $slot * 0.7));
        $label = $metric === 'revenue' ? 'مبلغ فروش (تومان)' : 'تعداد فروش (واحد)';
        $svg = '<svg class="hmw-chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-labelledby="hmw-ch-t hmw-ch-d"><title id="hmw-ch-t">نمودار ' . esc_html($label) . '</title>';
        $svg .= '<desc id="hmw-ch-d">' . esc_html('نمودار میله‌ای ' . $label . ' به تفکیک ' . $unit . '؛ بیشترین مقدار ' . HMW_Jalali::number($max)) . '</desc>';
        $svg .= '<text x="' . ($w - $pad_l) . '" y="14" text-anchor="end" font-size="12" fill="#50575e">' . esc_html('بیشترین: ' . HMW_Jalali::number($max)) . '</text>';
        $svg .= '<line x1="' . $pad_l . '" y1="' . ($h - $pad_b) . '" x2="' . ($w - $pad_l) . '" y2="' . ($h - $pad_b) . '" stroke="#8c8f94"/>';
        $every = max(1, (int) ceil($n / 8));
        foreach ($bars as $i => $b) {
            // راست‌به‌چپ: قدیمی‌ترین روز سمت راست
            $x = $w - $pad_l - ($i + 1) * $slot + ($slot - $bw) / 2;
            $bh = $b['v'] > 0 ? max(2.0, ($h - $pad_b - $pad_t) * $b['v'] / $max) : 0.0;
            $y = $h - $pad_b - $bh;
            $title = HMW_Jalali::format($b['day']) . ': ' . HMW_Jalali::number($b['v']);
            $svg .= '<rect x="' . round($x, 1) . '" y="' . round($y, 1) . '" width="' . round($bw, 1) . '" height="' . round($bh, 1) . '" fill="#2271b1"><title>' . esc_html($title) . '</title></rect>';
            if ($i % $every === 0) {
                $svg .= '<text x="' . round($x + $bw / 2, 1) . '" y="' . ($h - 14) . '" text-anchor="middle" font-size="11" fill="#50575e">' . esc_html(HMW_Jalali::format($b['day'], false)) . '</text>';
            }
        }
        return $svg . '</svg>';
    }
}
