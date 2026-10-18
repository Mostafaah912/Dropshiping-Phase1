<?php

defined('ABSPATH') || exit;

final class HCI_Pricing {
    private const FIXED_AMOUNT_OPTION = 'hci_price_fixed_amount';
    private const PERCENT_OPTION = 'hci_price_percent';
    private const DEFAULT_STATUS_OPTION = 'hci_default_post_status';
    private const ALLOWED_STATUSES = array('draft', 'publish');

    public static function get_fixed_amount(): float {
        return (float) get_option(self::FIXED_AMOUNT_OPTION, 0);
    }

    public static function get_percent(): float {
        return (float) get_option(self::PERCENT_OPTION, 0);
    }

    public static function get_default_post_status(): string {
        $status = (string) get_option(self::DEFAULT_STATUS_OPTION, 'draft');
        return in_array($status, self::ALLOWED_STATUSES, true) ? $status : 'draft';
    }

    public static function save(float $fixed_amount, float $percent, string $default_status): void {
        update_option(self::FIXED_AMOUNT_OPTION, $fixed_amount, false);
        update_option(self::PERCENT_OPTION, $percent, false);
        update_option(
            self::DEFAULT_STATUS_OPTION,
            in_array($default_status, self::ALLOWED_STATUSES, true) ? $default_status : 'draft',
            false
        );
    }

    /**
     * لایه‌ی resolve فرمول قیمت. فعلاً فقط فرمول سراسری را برمی‌گرداند؛ پارامتر
     * $category_id برای Override بعدی per-category در فاز ۲/۳ نگه داشته شده و
     * در این فاز نادیده گرفته می‌شود.
     */
    public static function resolve_price(float $hmp_price, ?int $category_id = null): float {
        return self::apply_global_formula($hmp_price);
    }

    private static function apply_global_formula(float $hmp_price): float {
        return ($hmp_price + self::get_fixed_amount()) * (1 + (self::get_percent() / 100));
    }

    /**
     * گرد کردن فقط برای «نمایش» قیمت: نزدیک‌ترین تومان، نیم به بالا (floor(x + 0.5)).
     * عمداً به‌جای round() است تا نتیجه روی همه‌ی نسخه‌های PHP و برابر Math.floor(x + 0.5)
     * در پیش‌نمایش صفحه (assets/hci-admin.js) باشد. قیمتی که در ووکامرس ذخیره می‌شود
     * همان resolve_price() بدون گرد کردن است و خودِ ووکامرس هنگام نمایش گرد می‌کند.
     */
    public static function round_display(float $value): int {
        return (int) floor($value + 0.5);
    }

    /**
     * مراحل محاسبه‌ی قیمت برای کارت «ببینید قیمت چطور می‌شود». همان فرمول resolve_price
     * با مبلغ و درصد داده‌شده؛ نتیجه‌ی final با round_display(resolve_price) یکی است.
     *
     * @return array{base:int,fixed:int,subtotal:int,profit:int,final:int}
     */
    public static function explain(float $base, float $fixed, float $percent): array {
        $subtotal = $base + $fixed;
        $final = self::round_display($subtotal * (1 + ($percent / 100)));
        $shown_subtotal = self::round_display($subtotal);
        return array(
            'base' => self::round_display($base),
            'fixed' => self::round_display($fixed),
            'subtotal' => $shown_subtotal,
            'profit' => $final - $shown_subtotal, // مراحل نمایش‌داده‌شده همیشه با هم جمع می‌شوند
            'final' => $final,
        );
    }

    /**
     * اعتبارسنجی فرم قیمت‌گذاری (متن خام کاربر). فقط وقتی errors خالی است ذخیره می‌شود.
     *
     * @param array<string,mixed> $post
     * @return array{values:array{fixed_amount:float,percent:float,default_status:string},errors:string[]}
     */
    public static function validate_form(array $post): array {
        $errors = array();
        $fixed = HCI_UI::parse_number((string) ($post['fixed_amount'] ?? ''));
        $percent = HCI_UI::parse_number((string) ($post['percent'] ?? ''));
        if (trim((string) ($post['fixed_amount'] ?? '')) === '') {
            $errors[] = 'مبلغ اضافه را وارد کنید. اگر نمی‌خواهید چیزی اضافه شود، عدد ۰ را بنویسید.';
        } elseif ($fixed === null) {
            $errors[] = 'به‌نظر می‌رسد مبلغ اضافه عدد نیست؛ لطفاً عدد بنویسید، مثلاً ۵۰۰۰.';
        } elseif ($fixed < 0) {
            $errors[] = 'مبلغ اضافه نمی‌تواند منفی باشد.';
        }
        if (trim((string) ($post['percent'] ?? '')) === '') {
            $errors[] = 'درصد سود را وارد کنید. اگر نمی‌خواهید سودی اضافه شود، عدد ۰ را بنویسید.';
        } elseif ($percent === null) {
            $errors[] = 'به‌نظر می‌رسد درصد سود عدد نیست؛ لطفاً عدد بنویسید، مثلاً ۱۰.';
        } elseif ($percent < 0) {
            $errors[] = 'درصد سود نمی‌تواند منفی باشد.';
        } elseif ($percent > 1000) {
            $errors[] = 'درصد سود خیلی زیاد است. عددی بین ۰ تا ۱۰۰۰ بنویسید.';
        }
        $status = (string) ($post['default_status'] ?? 'draft');
        if (!in_array($status, self::ALLOWED_STATUSES, true)) {
            $errors[] = 'وضعیت محصول بعد از وارد شدن را از فهرست انتخاب کنید.';
            $status = 'draft';
        }
        return array(
            'values' => array('fixed_amount' => (float) ($fixed ?? 0), 'percent' => (float) ($percent ?? 0), 'default_status' => $status),
            'errors' => $errors,
        );
    }

    /**
     * قیمت خام مبدا («449991.0000» از ستون DECIMAL(20,4)) را به رشته‌ی تمیز تبدیل می‌کند:
     * بدون صفر زائد بعد از اعشار («449991»)، اعشار واقعی حفظ («100000.50» ← «100000.5»).
     * خالی، نامعتبر و منفی ⇒ null (یعنی «قیمت مشخص نیست»).
     */
    public static function normalize_raw_price($raw): ?string {
        if ($raw === null || is_bool($raw) || is_array($raw)) {
            return null;
        }
        $text = trim((string) $raw);
        if ($text === '' || !preg_match('/^\d+(\.\d+)?$/', $text)) {
            return null;
        }
        if (strpos($text, '.') !== false) {
            $text = rtrim(rtrim($text, '0'), '.');
        }
        $text = ltrim($text, '0');
        return $text === '' ? '0' : ($text[0] === '.' ? '0' . $text : $text);
    }

    /**
     * رشته‌ای که در ووکامرس ذخیره می‌شود: نزدیک‌ترین تومانِ صحیح (نیم به بالا، همان قاعده‌ی نمایش)،
     * بدون «.0000» و بدون نویز اعشاری شناور (مثل ۴۹۴۹۹۰٫۱۰۰۰۰۰۰۰۰۰۰۳). تنظیم «تعداد رقم اعشار» ووکامرس
     * فقط روی نمایش اثر دارد و مقدار ذخیره‌شده را عوض نمی‌کند.
     */
    public static function format_store_price(float $value): string {
        return (string) self::round_display(max(0.0, $value));
    }

    /** آیا مقدار ذخیره‌شده‌ی قیمت (رشته) عددی و غیرتمیز است؟ مقدار تمیز را برمی‌گرداند، یا null اگر تغییری لازم نیست. */
    public static function clean_stored_price($stored): ?string {
        $text = trim((string) $stored);
        if ($text === '' || !is_numeric($text)) {
            return null;
        }
        $clean = self::format_store_price((float) $text);
        return $clean !== $text ? $clean : null;
    }

    /**
     * فیلتر woocommerce_price_trim_zeros: روی فروشگاه تومانی (IRT/IRR) که تعداد رقم اعشار ووکامرس غیرصفر است،
     * «٫۰۰۰۰» انتهای قیمتِ صحیح نمایش داده نمی‌شود. فقط وقتی همه‌ی ارقام اعشار صفرند حذف می‌شود (خودِ ووکامرس
     * همین‌طور رفتار می‌کند)؛ تنظیم سایت مشتری عوض نمی‌شود. با فیلتر hci_trim_price_zeros قابل خاموش‌کردن است.
     */
    public static function trim_zeros($trim) {
        if ($trim || !function_exists('wc_get_price_decimals') || (int) wc_get_price_decimals() <= 0) {
            return $trim;
        }
        $currency = function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : '';
        if (!in_array($currency, array('IRT', 'IRR', 'IRHT'), true)) {
            return $trim;
        }
        return function_exists('apply_filters') ? (bool) apply_filters('hci_trim_price_zeros', true) : true;
    }
}
