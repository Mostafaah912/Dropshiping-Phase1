<?php

defined('ABSPATH') || exit;

/**
 * تصویرهای گرافیکی آموزش: SVG درون‌خطی، بدون هیچ فایل تصویر یا منبع خارجی. همه ۳۶۰×۲۰۰، با کلاس‌های CSS
 * (رنگ‌ها از متغیرهای --hci-) تا با تم هماهنگ بمانند. جریان‌ها از راست به چپ‌اند. هر تصویر title و desc فارسی دارد.
 */
final class HCI_Illustrations {
    /** نام ⇒ [عنوان، توضیح] */
    public const TEXTS = array(
        'start' => array('مسیر چهارقدمی', 'چهار کارت از راست به چپ با شماره‌ی یک تا چهار: اتصال، قیمت‌گذاری، انتخاب و ورود محصول، بروزرسانی خودکار.'),
        'connection' => array('اتصال سایت شما با هی‌مد', 'دو کارت: هی‌مد در سمت راست و سایت شما در سمت چپ، با خطی میانشان و علامت تیک سبز. زیر آن چهار حالت اتصال با نشانه: متصل، هنوز فعال نشده، ارتباط ممکن نشد، قطع شده توسط هی‌مد.'),
        'pricing' => array('قیمت فروش چهار مرحله دارد', 'چهار پله از راست به چپ و رو به بالا: قیمت هی‌مد، مبلغ اضافه، درصد سود، و قیمت فروش نهایی با رنگ سبز.'),
        'find' => array('پیدا کردن محصول', 'بالا نوار جستجو و سه فیلتر، پایین شبکه‌ی کارت‌های محصول.'),
        'select' => array('انتخاب محصول', 'چند کارت محصول که دو تایشان تیک خورده و نوار پایین با عدد انتخاب‌شده‌ها و دکمه‌ی مرحله بعد.'),
        'review' => array('بازبینی قبل از ورود', 'یک ردیف محصول با کادر نام، قیمت، و جعبه‌ی توضیح که دو زبانه‌ی دیداری و کد دارد، و نشان زرد حذف بخشی از توضیح.'),
        'import' => array('ورود محصول', 'نوار پیشرفت و سه وضعیت: واردشده با تیک سبز، ناقص با علامت هشدار کهربایی، در صف با ساعت خاکستری؛ کنارش محصولی با رنگ‌ها و اندازه‌های کوچک.'),
        'sell' => array('دکمه‌ی بفروشش', 'کارت محصول با دکمه‌ی بفروشش و فلشی به پنجره‌ای که عکس‌ها، کادرهای نام و توضیح و دکمه‌ی اضافه دارد.'),
        'update' => array('بروزرسانی خودکار', 'هی‌مد در سمت راست، فلشی به چپ، و سایت شما؛ بالای فلش تقویم و ساعت.'),
        'manual' => array('محصولی که خودتان تغییر داده‌اید', 'دو کارت: الف با قفل (بروزرسانی نمی‌شود) و ب با فلش چرخشی (دوباره خودکار می‌شود)، و دکمه‌ی برگرداندن.'),
        'cleanup' => array('پاک‌سازی', 'سطل زباله و کنارش مثلث احتیاط کهربایی با علامت تعجب.'),
        'help' => array('مشکلی پیش آمد؟', 'علامت سؤال بزرگ داخل دایره و کنارش کارتی با تیک سبز یعنی راه‌حل دارد.'),
        'words' => array('معنی کلمه‌ها', 'کتاب بازی که دو صفحه و چند خط دارد.'),
    );

    private static function r(int $x, int $y, int $w, int $h, string $c, int $rx = 8): string {
        return '<rect class="' . $c . '" x="' . $x . '" y="' . $y . '" width="' . $w . '" height="' . $h . '" rx="' . $rx . '"/>';
    }

    private static function c(int $x, int $y, int $r, string $c): string {
        return '<circle class="' . $c . '" cx="' . $x . '" cy="' . $y . '" r="' . $r . '"/>';
    }

    private static function p(string $d, string $c = 'st'): string {
        return '<path class="' . $c . '" d="' . $d . '"/>';
    }

    /** متن کوتاه فارسی یا عدد داخل تصویر. */
    private static function t(int $x, int $y, string $text, string $c = 'txt'): string {
        return '<text class="' . $c . '" x="' . $x . '" y="' . $y . '" text-anchor="middle">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</text>';
    }

    /** دایره‌ی شماره‌دار (هماهنگ با قدم‌های متن). */
    private static function n(int $x, int $y, int $num): string {
        return self::c($x, $y, 11, 'pri') . self::t($x, $y + 4, HCI_UI::digits((string) $num), 'wht');
    }

    /** تیک سبز. */
    private static function ok(int $x, int $y): string {
        return self::c($x, $y, 11, 'ok-s') . self::p('M' . ($x - 5) . ' ' . $y . 'l4 4 7-8', 'st st-ok');
    }

    /** فلش به سمت چپ. */
    private static function arrow(int $x1, int $x2, int $y, string $c = 'st st-p'): string {
        return self::p('M' . $x1 . ' ' . $y . 'H' . $x2 . 'M' . ($x2 + 8) . ' ' . ($y - 6) . 'L' . $x2 . ' ' . $y . 'L' . ($x2 + 8) . ' ' . ($y + 6), $c);
    }

    /** نوارهای خاکستری به‌جای متن. */
    private static function lines(int $x, int $y, int $w, int $count, int $gap = 10): string {
        $o = '';
        for ($i = 0; $i < $count; $i++) {
            $o .= self::r($x, $y + $i * $gap, $i === $count - 1 ? (int) ($w * 0.6) : $w, 5, 'ln', 2);
        }
        return $o;
    }

    /** کارت محصول کوچک. */
    private static function product(int $x, int $y, int $w = 60, bool $ticked = false): string {
        $o = self::r($x, $y, $w, 66, 'card') . self::r($x + 6, $y + 6, $w - 12, 28, 'pri-s', 4) . self::lines($x + 6, $y + 42, $w - 12, 2, 9);
        if ($ticked) {
            $o .= self::r($x + $w - 20, $y + 8, 14, 14, 'pri', 3) . self::p('M' . ($x + $w - 17) . ' ' . ($y + 15) . 'l3 3 5-6', 'st st-w');
        } elseif ($w > 0) {
            $o .= self::r($x + $w - 20, $y + 8, 14, 14, 'card', 3);
        }
        return $o;
    }

    public static function render(string $name): string {
        if (!isset(self::TEXTS[$name])) {
            return '';
        }
        [$title, $desc] = self::TEXTS[$name];
        $id = 'hci-ill-' . $name;
        $body = preg_replace_callback('/class="([^"]+)"/', static fn (array $m): string => 'class="' . implode(' ', array_map(static fn (string $c): string => 'hci-ill-' . $c, explode(' ', $m[1]))) . '"', self::body($name));
        return '<svg class="hci-ill" viewBox="0 0 360 200" role="img" aria-labelledby="' . $id . '-t ' . $id . '-d" focusable="false" preserveAspectRatio="xMidYMid meet">'
            . '<title id="' . $id . '-t">' . esc_html($title) . '</title><desc id="' . $id . '-d">' . esc_html($desc) . '</desc>'
            . '<rect class="hci-ill-bg" width="360" height="200" rx="12"/>' . $body . '</svg>';
    }

    private static function body(string $name): string {
        switch ($name) {
            case 'start':
                $o = '';
                foreach (array(1 => 272, 2 => 184, 3 => 96, 4 => 8) as $i => $x) {
                    $o .= self::r($x, 52, 80, 100, 'card') . self::n($x + 66, 52, $i);
                    if ($i < 4) { $o .= self::arrow($x - 2, $x - 8, 102, 'st st-p'); }
                }
                // ۱ اتصال: دو حلقه
                $o .= self::c(312, 98, 11, 'st-ring') . self::c(332, 98, 11, 'st-ring') . self::lines(286, 128, 56, 2, 9);
                // ۲ ماشین‌حساب
                $o .= self::r(214, 76, 40, 44, 'pri-s', 6) . self::r(220, 82, 28, 10, 'card', 2) . self::c(224, 104, 3, 'pri') . self::c(234, 104, 3, 'pri') . self::c(244, 104, 3, 'pri') . self::c(224, 113, 3, 'pri') . self::c(234, 113, 3, 'pri') . self::c(244, 113, 3, 'ok');
                // ۳ محصول با تیک
                $o .= self::product(112, 74, 48, true) . self::lines(110, 136, 52, 1);
                // ۴ ساعت
                $o .= self::c(48, 98, 20, 'st-ring') . self::p('M48 86v12l8 5') . self::lines(22, 128, 52, 2, 9);
                return $o;
            case 'connection':
                return self::r(236, 24, 108, 64, 'card') . self::r(16, 24, 108, 64, 'card') . self::r(252, 36, 76, 14, 'pri', 4) . self::r(32, 36, 76, 14, 'pri-s', 4)
                    . self::lines(252, 60, 76, 2) . self::lines(32, 60, 76, 2) . self::p('M236 56H124', 'st st-ok') . self::ok(180, 56)
                    // چهار حالت
                    . self::c(300, 138, 18, 'ok-s') . self::p('M291 138l6 6 12-14', 'st st-ok')
                    . self::c(220, 138, 18, 'ln') . self::c(210, 138, 3, 'ln2') . self::c(220, 138, 3, 'ln2') . self::c(230, 138, 3, 'ln2')
                    . self::p('M140 122l20 34h-40z', 'wn-s') . self::p('M140 134v10M140 150v1', 'st st-wn')
                    . self::c(60, 138, 18, 'bad-s') . self::p('M48 126l24 24M72 126l-24 24', 'st st-bad')
                    . self::lines(278, 168, 44, 1) . self::lines(198, 168, 44, 1) . self::lines(118, 168, 44, 1) . self::lines(38, 168, 44, 1);
            case 'pricing':
                $o = '';
                $steps = array(array(272, 120, 'pri-s'), array(184, 96, 'pri-s'), array(96, 72, 'wn-s'), array(8, 44, 'ok-s'));
                foreach ($steps as $i => [$x, $y, $c]) {
                    $o .= self::r($x, $y, 80, 176 - $y, $c, 8) . self::n($x + 66, $y, $i + 1);
                }
                return $o . self::t(312, 160, '۱۰۰٬۰۰۰', 'txt-s') . self::t(224, 160, '+', 'txt') . self::t(136, 160, '٪', 'txt') . self::t(48, 160, '=', 'txt') . self::p('M44 70l6 6 10-12', 'st st-ok');
            case 'find':
                return self::r(16, 14, 328, 54, 'card') . self::r(200, 24, 132, 18, 'bg', 6) . self::c(322, 33, 5, 'st-ring') . self::r(120, 24, 66, 18, 'bg', 6) . self::r(30, 24, 76, 18, 'bg', 6) . self::r(200, 48, 56, 10, 'pri', 5)
                    . self::n(338, 24, 2) . self::n(22, 24, 3) . self::n(344, 82, 5) . self::product(268, 82, 76) . self::product(142, 82, 76) . self::product(16, 82, 76) . self::lines(272, 154, 66, 1) . self::lines(146, 154, 66, 1) . self::lines(20, 154, 66, 1);
            case 'select':
                return self::product(268, 20, 76, true) . self::product(142, 20, 76, true) . self::product(16, 20, 76, false)
                    . self::r(16, 124, 328, 56, 'card') . self::r(24, 134, 96, 36, 'pri', 8) . self::t(72, 157, '→', 'wht') . self::c(318, 152, 12, 'pri-s') . self::t(318, 157, '۲', 'txt') . self::r(200, 146, 90, 8, 'ln', 4) . self::n(344, 20, 1) . self::n(318, 124, 3) . self::n(24, 124, 5);
            case 'review':
                return self::r(16, 16, 328, 168, 'card') . self::r(232, 28, 100, 22, 'bg', 6) . self::lines(232, 62, 100, 1) . self::r(124, 28, 90, 22, 'ok-s', 6) . self::r(28, 28, 80, 22, 'bg', 6)
                    . self::r(28, 72, 304, 68, 'bg', 8) . self::r(244, 62, 40, 16, 'pri', 6) . self::r(194, 62, 40, 16, 'card', 6) . self::lines(40, 92, 268, 3, 12)
                    . self::r(204, 150, 128, 22, 'wn-s', 11) . self::n(338, 28, 2) . self::n(338, 100, 3) . self::n(290, 70, 4);
            case 'import':
                return self::r(16, 16, 328, 32, 'card') . self::r(24, 26, 312, 12, 'pri-s', 6) . self::r(160, 26, 176, 12, 'pri', 6)
                    . self::r(236, 64, 96, 40, 'ok-s', 20) . self::p('M254 84l6 6 12-12', 'st st-ok') . self::r(132, 64, 96, 40, 'wn-s', 20) . self::p('M180 74l-10 20h20z', 'st st-wn') . self::r(28, 64, 96, 40, 'ln', 20) . self::c(76, 84, 9, 'st-ring')
                    . self::r(16, 120, 328, 64, 'card') . self::r(268, 132, 64, 40, 'pri-s', 6) . self::c(252, 140, 6, 'bad') . self::c(236, 140, 6, 'pri') . self::c(220, 140, 6, 'ok') . self::r(214, 154, 22, 14, 'ln', 3) . self::r(242, 154, 22, 14, 'ln', 3) . self::lines(28, 140, 150, 3, 12) . self::n(344, 32, 2) . self::n(344, 84, 3);
            case 'sell':
                return self::product(262, 40, 82) . self::r(272, 124, 62, 22, 'pri', 11) . self::arrow(256, 214, 100) . self::r(16, 16, 190, 168, 'card')
                    . self::r(26, 26, 40, 30, 'pri-s', 4) . self::r(72, 26, 40, 30, 'pri-s', 4) . self::p('M42 40l3 3 5-6', 'st st-ok') . self::r(118, 26, 40, 30, 'pri-s', 4) . self::t(166, 38, '×', 'txt')
                    . self::r(26, 68, 170, 18, 'bg', 5) . self::r(26, 94, 170, 40, 'bg', 5) . self::lines(32, 104, 150, 2) . self::r(26, 146, 80, 26, 'pri', 13) . self::r(114, 146, 60, 26, 'ln', 13) . self::n(344, 135, 1) . self::n(206, 30, 3) . self::n(206, 78, 2) . self::n(20, 146, 5);
            case 'update':
                return self::r(256, 54, 88, 92, 'card') . self::r(16, 54, 88, 92, 'card') . self::r(264, 64, 72, 14, 'pri', 4) . self::lines(268, 92, 64, 3, 12) . self::r(24, 64, 72, 14, 'ok', 4) . self::lines(28, 92, 64, 3, 12)
                    . self::arrow(248, 112, 100) . self::r(150, 14, 60, 50, 'card') . self::r(150, 14, 60, 14, 'pri', 6) . self::c(165, 40, 3, 'ln2') . self::c(180, 40, 3, 'ln2') . self::c(195, 40, 3, 'pri') . self::c(165, 52, 3, 'ln2') . self::c(180, 52, 3, 'ln2')
                    . self::c(180, 150, 20, 'card') . self::p('M180 138v12l8 5') . self::n(218, 14, 2) . self::n(180, 90, 3);
            case 'manual':
                return self::r(236, 20, 108, 100, 'card') . self::r(16, 20, 108, 100, 'card') . self::t(290, 44, 'الف') . self::t(70, 44, 'ب')
                    . self::lines(248, 58, 84, 2) . self::lines(28, 58, 84, 2) . self::r(278, 88, 24, 20, 'wn', 4) . self::p('M284 88v-6a6 6 0 0 1 12 0v6', 'st st-wn')
                    . self::p('M52 92a14 14 0 1 1 6 12M52 92l-2-8M52 92l8-2', 'st st-p') . self::r(88, 142, 184, 40, 'pri', 20) . self::arrow(250, 200, 162, 'st st-w') . self::n(344, 20, 3) . self::n(272, 142, 4);
            case 'cleanup':
                return self::r(200, 70, 90, 100, 'pri-s', 8) . self::r(190, 54, 110, 14, 'pri-s', 6) . self::r(228, 44, 34, 12, 'pri-s', 4) . self::r(218, 86, 8, 68, 'card', 4) . self::r(246, 86, 8, 68, 'card', 4) . self::r(264, 86, 8, 68, 'card', 4)
                    . self::p('M96 50l56 100H40z', 'wn-s') . self::p('M96 82v32M96 130v2', 'st st-wn');
            case 'help':
                return self::c(248, 100, 58, 'pri-s') . self::t(248, 124, '؟', 'txt-xl') . self::r(28, 56, 112, 88, 'card') . self::ok(60, 88) . self::lines(80, 82, 48, 1) . self::lines(80, 98, 48, 1) . self::lines(40, 116, 88, 2);
            case 'words':
                return self::p('M180 50C150 36 100 36 60 46v108c40-10 90-10 120 4z', 'card') . self::p('M180 50c30-14 80-14 120-4v108c-40-10-90-10-120 4z', 'card')
                    . self::lines(200, 66, 80, 6, 14) . self::lines(76, 66, 80, 6, 14) . self::r(206, 62, 22, 8, 'pri', 3) . self::r(82, 62, 22, 8, 'wn', 3);
        }
        return '';
    }
}
