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

    // ------------------------------------------------------------------ ظاهر

    public static function init(): void {
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
    }

    public static function is_plugin_hook(string $hook): bool {
        foreach (self::PAGE_SLUGS as $slug) {
            if (substr($hook, -strlen($slug)) === $slug) {
                return true;
            }
        }
        return false;
    }

    /** فایل ظاهر فقط روی صفحه‌های خودِ پلاگین بارگذاری می‌شود. */
    public static function enqueue($hook): void {
        if (!is_string($hook) || !self::is_plugin_hook($hook)) {
            return;
        }
        wp_enqueue_style('hci-admin', HCI_URL . 'assets/hci-admin.css', array(), HCI_VERSION);
        wp_enqueue_script('hci-admin', HCI_URL . 'assets/hci-admin.js', array(), HCI_VERSION, true);
    }

    /** شروع صفحه: لفاف راست‌به‌چپ، عنوان فارسی ساده (بدون شماره‌ی نسخه). */
    public static function page_open(string $title, string $subtitle = ''): void {
        echo '<div class="wrap hci-wrap" dir="rtl" lang="fa"><h1 class="hci-title">' . esc_html($title) . '</h1>';
        if ($subtitle !== '') {
            echo '<p class="hci-subtitle">' . esc_html($subtitle) . '</p>';
        }
    }

    public static function page_close(): void {
        echo '<p class="hci-footer">نسخه ' . esc_html(self::digits(HCI_VERSION)) . '</p></div>';
    }

    /** نوار زبانه‌ها. @param array<string,string> $tabs کلید ⇒ عنوان */
    public static function tabs(array $tabs, string $active, string $base_url): void {
        echo '<nav class="hci-tabs" aria-label="بخش‌ها">';
        foreach ($tabs as $key => $label) {
            echo '<a href="' . esc_url(add_query_arg('tab', $key, $base_url)) . '" class="hci-tab' . ($key === $active ? ' hci-tab--active' : '') . '"' . ($key === $active ? ' aria-current="page"' : '') . '>' . esc_html($label) . '</a>';
        }
        echo '</nav>';
    }
}
