<?php

defined('ABSPATH') || exit;

/**
 * تاریخ شمسی و قالب عدد فارسی برای گزارش‌ها. الگوریتم تبدیل میلادی←شمسی همان است که در افزونه‌ی مشتری
 * (HCI_UI::gregorian_to_jalali) آزمایش شده؛ تبدیل برعکس با آزمایش رفت‌وبرگشت برای هر روز ۱۳۸۰ تا ۱۴۲۰ بررسی می‌شود.
 */
final class HMW_Jalali {
    public const MONTHS = array('فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند');

    public static function digits(string $text): string {
        return strtr($text, array('0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'));
    }

    public static function latin_digits(string $text): string {
        return strtr($text, array('۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'));
    }

    /** عدد فارسی با جداکننده‌ی هزارگان («٬») و بدون اعشار. */
    public static function number($value): string {
        return self::digits(str_replace(',', '٬', number_format((float) $value, 0, '.', ',')));
    }

    public static function toman($value): string {
        return self::number($value) . ' تومان';
    }

    /** @return array{0:int,1:int,2:int} */
    public static function from_gregorian(int $gy, int $gm, int $gd): array {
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

    /** @return array{0:int,1:int,2:int} */
    public static function to_gregorian(int $jy, int $jm, int $jd): array {
        $jy += 1595;
        $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4) + $jd + (($jm < 7) ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $days--;
            $gy += 100 * intdiv($days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $feb = (($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0) ? 29 : 28;
        $months = array(0, 31, $feb, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31);
        $gm = 0;
        while ($gm < 13 && $gd > $months[$gm]) {
            $gd -= $months[$gm];
            $gm++;
        }
        return array($gy, $gm, $gd);
    }

    /** «۱۴۰۵/۰۷/۲۰» یا «1405-7-20» ← «2026-10-12» (null اگر معتبر نباشد، مثلاً ۳۱ اسفند در سال غیرکبیسه). */
    public static function parse(string $text): ?string {
        $text = self::latin_digits(trim($text));
        if (!preg_match('#^(\d{4})[/\-.](\d{1,2})[/\-.](\d{1,2})$#', $text, $m)) {
            return null;
        }
        [$jy, $jm, $jd] = array((int) $m[1], (int) $m[2], (int) $m[3]);
        if ($jy < 1300 || $jy > 1500 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
            return null;
        }
        [$gy, $gm, $gd] = self::to_gregorian($jy, $jm, $jd);
        if (self::from_gregorian($gy, $gm, $gd) !== array($jy, $jm, $jd)) {
            return null; // روز وجود ندارد (رفت‌وبرگشت یکی نشد)
        }
        return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
    }

    /** «2026-10-12» ← «۲۰ مهر ۱۴۰۵». */
    public static function format(string $ymd, bool $with_year = true): string {
        if (!preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $ymd, $m)) {
            return '-';
        }
        [$jy, $jm, $jd] = self::from_gregorian((int) $m[1], (int) $m[2], (int) $m[3]);
        return self::digits((string) $jd) . ' ' . self::MONTHS[$jm - 1] . ($with_year ? ' ' . self::digits((string) $jy) : '');
    }

    /** «2026-10-12» ← «۱۴۰۵/۰۷/۲۰» (برای فیلدهای فیلتر). */
    public static function short(string $ymd): string {
        if (!preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $ymd, $m)) {
            return '';
        }
        [$jy, $jm, $jd] = self::from_gregorian((int) $m[1], (int) $m[2], (int) $m[3]);
        return self::digits(sprintf('%04d/%02d/%02d', $jy, $jm, $jd));
    }

    /** از رشته‌ی زمان UTC دیتابیس: «۲۰ مهر ۱۴۰۵، ساعت ۱۴:۰۵» به وقت تهران. */
    public static function format_utc(?string $utc, bool $with_time = true): string {
        $ts = !empty($utc) ? strtotime($utc . ' UTC') : false;
        if (!$ts) {
            return '-';
        }
        $d = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(defined('HMW_TIMEZONE') ? HMW_TIMEZONE : 'Asia/Tehran'));
        $text = self::format($d->format('Y-m-d'));
        return $with_time ? $text . '، ساعت ' . self::digits($d->format('H:i')) : $text;
    }

    public static function today_tehran(): string {
        return (new DateTimeImmutable('now', new DateTimeZone(defined('HMW_TIMEZONE') ? HMW_TIMEZONE : 'Asia/Tehran')))->format('Y-m-d');
    }

    /** اول ماه شمسی جاری (میلادی) برای گزینه‌ی «این ماه». */
    public static function month_start(string $ymd): string {
        [$gy, $gm, $gd] = array_map('intval', explode('-', $ymd));
        [$jy, $jm] = self::from_gregorian($gy, $gm, $gd);
        [$sy, $sm, $sd] = self::to_gregorian($jy, $jm, 1);
        return sprintf('%04d-%02d-%02d', $sy, $sm, $sd);
    }
}
