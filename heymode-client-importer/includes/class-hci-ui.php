<?php

defined('ABSPATH') || exit;

/**
 * ابزارهای مشترک رابط کاربری: تاریخ شمسی (به وقت تهران)، عدد و قیمت فارسی،
 * و بارگذاری فایل ظاهر (CSS/JS) فقط روی صفحه‌های خودِ پلاگین. هیچ وابستگی به
 * افزونه‌ی دیگری ندارد و هیچ فونت یا فایل خارجی‌ای بارگذاری نمی‌شود.
 */
final class HCI_UI {
    public const TIMEZONE = 'Asia/Tehran';
    private const MONTHS = array('فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند');
    private const PAGE_SLUGS = array('heymode-client-importer', 'heymode-client-importer-products', 'heymode-client-importer-review', 'heymode-client-importer-sync');

    // ------------------------------------------------------------------ عدد و قیمت

    public static function digits(string $text): string {
        return strtr($text, array('0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'));
    }

    /** عدد فارسی با جداکننده‌ی هزارگان («٬»)؛ اعشار فقط اگر خواسته شود. */
    public static function number($value, int $decimals = 0): string {
        $text = number_format((float) $value, $decimals, '.', ',');
        return self::digits(str_replace(array(',', '.'), array('٬', '٫'), $text));
    }

    public static function price($value): string {
        return self::number(HCI_Pricing::round_display((float) $value)) . ' تومان';
    }

    /**
     * ورودی کاربر (ممکن است ارقام فارسی/عربی، «٬» «,» یا «٫» داشته باشد) را به عدد تبدیل می‌کند.
     * null یعنی عدد معتبر نیست.
     */
    public static function parse_number(string $text): ?float {
        $text = trim(strtr($text, array(
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '٬' => '', ',' => '', '٫' => '.', '،' => '',
        )));
        if ($text === '' || !preg_match('/^-?\d+(\.\d+)?$/', $text)) {
            return null;
        }
        return (float) $text;
    }

    /** نام روز هفته (ISO: ۱ دوشنبه … ۷ یکشنبه). */
    public static function weekday_name(int $iso): string {
        $names = array(1 => 'دوشنبه', 2 => 'سه‌شنبه', 3 => 'چهارشنبه', 4 => 'پنجشنبه', 5 => 'جمعه', 6 => 'شنبه', 7 => 'یکشنبه');
        return $names[$iso] ?? '';
    }

    /** «جمعه‌ها» */
    public static function weekday_plural(int $iso): string {
        return self::weekday_name($iso) . '‌ها';
    }

    // ------------------------------------------------------------------ تاریخ شمسی

    /**
     * تبدیل میلادی به شمسی (الگوریتم حسابی چرخه‌ی ۳۳ ساله؛ بدون وابستگی به افزونه‌ی دیگر).
     * @return array{0:int,1:int,2:int} [سال، ماه، روز]
     */
    public static function gregorian_to_jalali(int $gy, int $gm, int $gd): array {
        $cumulative = array(0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334);
        if ($gy > 1600) {
            $jy = 979;
            $gy -= 1600;
        } else {
            $jy = 0;
            $gy -= 621;
        }
        $gy2 = $gm > 2 ? $gy + 1 : $gy;
        $days = (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) - 80 + $gd + $cumulative[$gm - 1];
        $jy += 33 * intdiv($days, 12053);
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }
        return array($jy, $jm, $jd);
    }

    /** @return array{0:int,1:int,2:int,3:int,4:int} [سال، ماه، روز، ساعت، دقیقه] شمسی به وقت تهران */
    public static function jalali_parts(int $timestamp): array {
        $moment = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone(self::TIMEZONE));
        $j = self::gregorian_to_jalali((int) $moment->format('Y'), (int) $moment->format('n'), (int) $moment->format('j'));
        return array($j[0], $j[1], $j[2], (int) $moment->format('G'), (int) $moment->format('i'));
    }

    /** «۲۶ مهر ۱۴۰۵، ساعت ۱۱:۵۲» (یا بدون ساعت). */
    public static function jalali_date(int $timestamp, bool $with_time = true): string {
        [$jy, $jm, $jd, $h, $min] = self::jalali_parts($timestamp);
        $text = self::digits((string) $jd) . ' ' . self::MONTHS[$jm - 1] . ' ' . self::digits((string) $jy);
        if ($with_time) {
            $text .= '، ساعت ' . self::digits(sprintf('%02d:%02d', $h, $min));
        }
        return $text;
    }

    /** «امروز ساعت ۱۱:۵۲»، «دیروز …»، «فردا …»، وگرنه تاریخ کامل شمسی. */
    public static function friendly_time(int $timestamp, ?int $now = null): string {
        $tz = new DateTimeZone(self::TIMEZONE);
        $moment = (new DateTimeImmutable('@' . $timestamp))->setTimezone($tz);
        $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone($tz)->setTime(0, 0, 0);
        $diff_days = (int) round(($moment->setTime(0, 0, 0)->getTimestamp() - $today->getTimestamp()) / DAY_IN_SECONDS);
        $clock = self::digits($moment->format('H:i'));
        if ($diff_days === 0) {
            return 'امروز ساعت ' . $clock;
        }
        if ($diff_days === -1) {
            return 'دیروز ساعت ' . $clock;
        }
        if ($diff_days === 1) {
            return 'فردا ساعت ' . $clock;
        }
        return self::jalali_date($timestamp);
    }

    // ------------------------------------------------------------------ پاک‌سازی HTML توضیح

    private const DANGEROUS_TAGS = array('script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'form', 'input', 'button', 'textarea', 'select', 'svg', 'math', 'base', 'frame', 'frameset', 'applet');

    /**
     * پاک‌سازی HTML توضیح کوتاه (قبل از ذخیره و هنگام نمایش): اول wp_kses_post وردپرس، بعد یک گذر دوم که
     * تگ‌های خطرناک (script، iframe، …)، همه‌ی on-attribute‌ها، style و آدرس‌های javascript:/data: را حذف می‌کند.
     */
    public static function clean_html(string $html): string {
        if (trim($html) === '') {
            return '';
        }
        $html = function_exists('wp_kses_post') ? (string) wp_kses_post($html) : $html;
        if (!class_exists('DOMDocument')) {
            return strip_tags($html, '<p><br><strong><b><em><i><u><ul><ol><li><a><h1><h2><h3><h4><h5><h6><table><thead><tbody><tr><td><th><blockquote><img><span><div>');
        }
        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><html><body><div id="hci-clean-root">' . $html . '</div></body></html>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $dom->getElementById('hci-clean-root');
        if (!$root) {
            return '';
        }
        foreach (self::DANGEROUS_TAGS as $tag) {
            foreach (iterator_to_array($dom->getElementsByTagName($tag)) as $node) {
                $node->parentNode->removeChild($node);
            }
        }
        foreach (iterator_to_array($dom->getElementsByTagName('*')) as $el) {
            foreach (iterator_to_array($el->attributes) as $attr) {
                $name = strtolower($attr->name);
                $value = strtolower((string) preg_replace('/[\s\x00-\x1f]+/', '', $attr->value));
                if (strpos($name, 'on') === 0 || $name === 'style' || (in_array($name, array('href', 'src', 'xlink:href', 'action', 'formaction', 'data', 'poster'), true) && preg_match('/^(javascript|data|vbscript):/', $value))) {
                    $el->removeAttribute($attr->name);
                }
            }
        }
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $dom->saveHTML($child);
        }
        return trim($out);
    }

    // ------------------------------------------------------------------ ظاهر

    public static function init(): void {
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_filter('admin_body_class', array(__CLASS__, 'body_class'));
    }

    public static function is_plugin_hook(string $hook): bool {
        foreach (self::PAGE_SLUGS as $slug) {
            if (substr($hook, -strlen($slug)) === $slug) {
                return true;
            }
        }
        return false;
    }

    /** رنگ پس‌زمینه‌ی صفحه فقط روی صفحه‌های خودِ پلاگین (کلاس روی body). */
    public static function body_class($classes) {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ($page !== '' && in_array($page, self::PAGE_SLUGS, true)) {
            return trim((string) $classes) . ' hci-screen';
        }
        return $classes;
    }

    /** فایل ظاهر فقط روی صفحه‌های خودِ پلاگین بارگذاری می‌شود. */
    public static function enqueue($hook): void {
        if (!is_string($hook) || !self::is_plugin_hook($hook)) {
            return;
        }
        wp_enqueue_style('hci-admin', HCI_URL . 'assets/css/hci-admin.css', array(), HCI_VERSION);
        wp_enqueue_script('hci-admin', HCI_URL . 'assets/js/hci-admin.js', array(), HCI_VERSION, true);
        // ویرایشگر توضیح کوتاه فقط روی صفحه‌های «محصولات» و «بازبینی» (با ویرایشگر داخلی وردپرس).
        if (substr($hook, -strlen('heymode-client-importer-products')) === 'heymode-client-importer-products' || substr($hook, -strlen('heymode-client-importer-review')) === 'heymode-client-importer-review') {
            if (function_exists('wp_enqueue_editor')) {
                wp_enqueue_editor();
            }
            wp_enqueue_script('hci-editor', HCI_URL . 'assets/js/hci-editor.js', array(), HCI_VERSION, true);
        }
    }

    // ------------------------------------------------------------------ آیکون

    /** @var array<string,string>|null */
    private static ?array $icons = null;

    /** آیکون درون‌خطی (SVG) با aria-hidden؛ نام ناشناخته رشته‌ی خالی برمی‌گرداند. */
    public static function icon(string $name, string $class = ''): string {
        if (self::$icons === null) {
            self::$icons = (array) require __DIR__ . '/hci-icons.php';
        }
        if (!isset(self::$icons[$name])) {
            return '';
        }
        return '<svg class="hci-icon' . ($class !== '' ? ' ' . esc_attr($class) : '') . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' . self::$icons[$name] . '"/></svg>';
    }

    /** @return string[] نام همه‌ی آیکون‌های موجود */
    public static function icon_names(): array {
        self::icon('tune');
        return array_keys((array) self::$icons);
    }

    // ------------------------------------------------------------------ هدر، تب‌ها، صفحه

    private const TAB_DEFS = array(
        'connection' => array('اتصال', 'link'),
        'pricing' => array('قیمت‌گذاری', 'calculate'),
        'sync' => array('بروزرسانی', 'sync'),
        'reset' => array('پاک‌سازی', 'delete_sweep'),
        'guide' => array('آموزش', 'help'),
    );

    public static function tab_url(string $key): string {
        if ($key === 'sync') {
            return admin_url('admin.php?page=heymode-client-importer-sync');
        }
        return add_query_arg('tab', $key, admin_url('admin.php?page=heymode-client-importer'));
    }

    /** چیپ وضعیت واقعی اتصال (بدون هیچ درخواستی؛ فقط وضعیت ذخیره‌شده). @return array{0:string,1:string,2:string} [متن، رنگ، آیکون] */
    public static function connection_chip(): array {
        return self::chip_for(HCI_Connection::status());
    }

    /** @return array{0:string,1:string,2:string} */
    public static function chip_for(string $status): array {
        switch ($status) {
            case HCI_Connection::STATUS_CONNECTED:
                return array('متصل', 'ok', 'check_circle');
            case HCI_Connection::STATUS_DISABLED:
                return array('قطع شده توسط هی‌مد', 'bad', 'block');
            case HCI_Connection::STATUS_UNREACHABLE:
                return array('ارتباط ممکن نیست', 'warn', 'warning');
            default:
                return array('متصل نیست', 'bad', 'error');
        }
    }

    /**
     * شروع صفحه: لفاف راست‌به‌چپ، هدر (داخل لفاف، نه fixed)، تب‌ها (لینک واقعی) و عنوان صفحه.
     * $active یکی از connection|pricing|sync|reset یا خالی (صفحه‌های محصولات).
     */
    public static function page_open(string $title, string $subtitle = '', string $active = '', string $eyebrow = '', string $guide_screen = ''): void {
        [$chip_text, $chip_class, $chip_icon] = self::connection_chip();
        echo '<div class="wrap hci-app" dir="rtl" lang="fa">';
        echo HCI_Notices::render_bar();
        echo '<header class="hci-appbar"><div class="hci-header">';
        echo '<div class="hci-brand"><span class="hci-brand__logo">' . self::icon('tune') . '</span><div><p class="hci-brand__title">تنظیمات هی‌مد</p><p class="hci-brand__sub">مدیریت یکپارچه افزونه</p></div></div>';
        echo '<span class="hci-chip hci-chip--' . esc_attr($chip_class) . '" role="status">' . self::icon($chip_icon) . esc_html($chip_text) . '</span>';
        echo '</div>';
        echo '<nav class="hci-tabs" aria-label="بخش‌های هی‌مد">';
        foreach (self::TAB_DEFS as $key => [$label, $icon]) {
            $is_active = $key === $active;
            echo '<a href="' . esc_url(self::tab_url($key)) . '" class="hci-tab' . ($is_active ? ' hci-tab--active' : '') . '"' . ($is_active ? ' aria-current="page"' : '') . '>' . self::icon($icon) . esc_html($label) . '</a>';
        }
        echo '</nav></header>';
        echo '<div class="hci-page-head">';
        if ($eyebrow !== '') {
            echo '<p class="hci-eyebrow">' . self::icon('calculate') . esc_html($eyebrow) . '</p>';
        }
        echo '<h1 class="hci-page-title">' . esc_html($title) . '</h1>';
        if ($subtitle !== '') {
            echo '<p class="hci-page-lead">' . esc_html($subtitle) . '</p>';
        }
        if ($guide_screen !== '') {
            HCI_Guide::render_page_link($guide_screen);
        }
        echo '</div>';
        if ($active !== 'guide') {
            HCI_Guide::render_tour_bar();
        }
    }

    public static function page_close(): void {
        echo '<footer class="hci-footer">افزونه هی‌مد وردپرس • نسخه ' . esc_html(self::digits(HCI_VERSION)) . '</footer></div>';
    }
}

if (!function_exists('hci_icon')) {
    /** آیکون درون‌خطی؛ مثلاً hci_icon('sync'). */
    function hci_icon(string $name, string $class = ''): string {
        return HCI_UI::icon($name, $class);
    }
}
