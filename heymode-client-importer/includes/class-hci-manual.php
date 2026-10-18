<?php

defined('ABSPATH') || exit;

/**
 * «تغییر دستی»: اگر کارمند قیمت یا موجودی محصول (یا تنوع) واردشده را خودش عوض کند و گزینه‌ی
 * «آن محصول را به حال خودش بگذار» فعال باشد، بروزرسانی خودکار آن را رد می‌کند.
 *
 * تشخیص فقط از مسیرهای «قصد کاربر» است، نه از هر ذخیره‌ی محصول:
 *   ویرایش کامل (woocommerce_admin_process_product_object)، ویرایش تنوع در پیشخوان
 *   (woocommerce_admin_process_variation_object)، ویرایش سریع و گروهی (فقط درخواست‌های دارای
 *   woocommerce_quick_edit_nonce) و REST (woocommerce_rest_pre_insert_*). همه قبل از ذخیره‌اند و
 *   get_changes() فقط مقدارهایی را دارد که واقعاً عوض شده‌اند. کاهش موجودی بعد از سفارش
 *   (wc_update_product_stock) از هیچ‌کدام از این مسیرها نمی‌گذرد، پس محصول پرفروش قفل نمی‌شود.
 *
 * علامت‌ها متای محصول/تنوع‌اند (عقب‌سازگار: بدون علامت = دستی نیست):
 *   _hci_manual_price_at، _hci_manual_stock_at (زمان یونیکس)،
 *   _hci_last_regular (آخرین قیمتی که خودِ افزونه نوشته)، _hci_source_price، _hci_source_active.
 */
final class HCI_Manual {
    public const POLICY_OPTION = 'hci_manual_policy';
    public const POLICY_OVERWRITE = 'overwrite';
    public const POLICY_KEEP = 'keep';
    public const META_PRICE = '_hci_manual_price_at';
    public const META_STOCK = '_hci_manual_stock_at';
    public const META_LAST_REGULAR = '_hci_last_regular';
    public const META_SOURCE_PRICE = '_hci_source_price';
    public const META_SOURCE_ACTIVE = '_hci_source_active';

    /** متن دو انتخاب «اگر خودم قیمت یا موجودی محصولی را تغییر دادم» (صفحه‌ی قیمت‌گذاری و آموزش). */
    public const LABEL_OVERWRITE = 'در بروزرسانی بعدی دوباره مطابق هی‌مد و فرمول قیمت‌گذاری شود';
    public const LABEL_KEEP = 'آن محصول را به حال خودش بگذار و بروزرسانی نکن';
    public const WARN_KEEP = 'محصولی که بروزرسانی نمی‌شود، موجودی هی‌مد را هم دنبال نمی‌کند و ممکن است در هی‌مد تمام شده باشد ولی در سایت شما موجود بماند.';

    private const PRICE_PROPS = array('regular_price', 'sale_price');
    private const STOCK_PROPS = array('stock_quantity', 'stock_status', 'manage_stock');

    /** وقتی بیشتر از صفر است، ذخیره‌های خودِ افزونه «تغییر دستی» حساب نمی‌شوند. */
    private static int $suspend = 0;

    public static function init(): void {
        add_action('woocommerce_admin_process_product_object', array(__CLASS__, 'on_user_edit'), 10, 1);
        add_action('woocommerce_admin_process_variation_object', array(__CLASS__, 'on_user_edit'), 10, 1);
        add_filter('woocommerce_rest_pre_insert_product_object', array(__CLASS__, 'on_rest'), 10, 3);
        add_filter('woocommerce_rest_pre_insert_product_variation_object', array(__CLASS__, 'on_rest'), 10, 3);
        add_action('woocommerce_before_product_object_save', array(__CLASS__, 'on_before_save'), 10, 1);
        add_action('woocommerce_before_product_variation_object_save', array(__CLASS__, 'on_before_save'), 10, 1);
    }

    // ------------------------------------------------------------------ تنظیم

    public static function policy(): string {
        return (string) get_option(self::POLICY_OPTION, self::POLICY_OVERWRITE) === self::POLICY_KEEP ? self::POLICY_KEEP : self::POLICY_OVERWRITE;
    }

    public static function is_keep(): bool {
        return self::policy() === self::POLICY_KEEP;
    }

    public static function save_policy(string $policy): void {
        update_option(self::POLICY_OPTION, $policy === self::POLICY_KEEP ? self::POLICY_KEEP : self::POLICY_OVERWRITE, false);
    }

    // ------------------------------------------------------------------ ذخیره‌های خودِ افزونه

    /** @template T @param callable():T $fn @return T */
    public static function silently(callable $fn) {
        self::$suspend++;
        try {
            return $fn();
        } finally {
            self::$suspend--;
        }
    }

    public static function is_suspended(): bool {
        return self::$suspend > 0;
    }

    // ------------------------------------------------------------------ تشخیص

    /** @param mixed $product */
    public static function on_user_edit($product): void {
        if ($product instanceof WC_Product) {
            self::record_changes($product);
        }
    }

    /** @param mixed $product @return mixed */
    public static function on_rest($product, $request = null, $creating = false) {
        if (!$creating && $product instanceof WC_Product) {
            self::record_changes($product);
        }
        return $product;
    }

    /** ویرایش سریع و گروهی: فقط وقتی درخواست از همان فرم‌های ووکامرس آمده. */
    public static function on_before_save($product): void {
        if (!($product instanceof WC_Product) || !is_admin() || empty($_REQUEST['woocommerce_quick_edit_nonce'])) {
            return;
        }
        self::record_changes($product);
    }

    /** آیا این محصول/تنوع از هی‌مد وارد شده؟ (تنوع: از روی والد) */
    public static function is_tracked(WC_Product $product): bool {
        $id = (int) $product->get_id();
        if ($id <= 0) {
            return false;
        }
        $owner = $product->get_type() === 'variation' ? (int) $product->get_parent_id() : $id;
        return $owner > 0 && (int) get_post_meta($owner, HCI_Import::SOURCE_PRODUCT_META_KEY, true) > 0;
    }

    public static function record_changes(WC_Product $product): void {
        if (self::$suspend > 0 || (defined('DOING_CRON') && DOING_CRON) || !self::is_tracked($product)) {
            return;
        }
        $changes = array_keys((array) $product->get_changes());
        $id = (int) $product->get_id();
        $now = time();
        if (array_intersect($changes, self::PRICE_PROPS)) {
            update_post_meta($id, self::META_PRICE, $now);
        }
        if (array_intersect($changes, self::STOCK_PROPS)) {
            update_post_meta($id, self::META_STOCK, $now);
        }
    }

    /**
     * قیمتی که با ابزار دیگری (که از مسیرهای بالا نمی‌گذرد، مثل افزونه‌ی ویرایش گروهی) عوض شده را هنگام
     * بروزرسانی می‌گیرد: قیمت فعلی با آخرین قیمتی که خودِ افزونه نوشته مقایسه می‌شود. محصولی که قبلاً هیچ
     * مقداری ثبت نشده (واردشده با نسخه‌های قدیمی) مقایسه نمی‌شود.
     */
    public static function detect_price_drift(WC_Product $product): void {
        $id = (int) $product->get_id();
        $last = get_post_meta($id, self::META_LAST_REGULAR, true);
        if ($last === '' || $last === false || $last === null || (int) get_post_meta($id, self::META_PRICE, true) > 0) {
            return;
        }
        if ((string) $product->get_regular_price() !== (string) $last || (string) $product->get_sale_price() !== '') {
            update_post_meta($id, self::META_PRICE, time());
        }
    }

    // ------------------------------------------------------------------ پرسش و پاک‌کردن

    public static function marks(int $id): array {
        $price = (int) get_post_meta($id, self::META_PRICE, true);
        $stock = (int) get_post_meta($id, self::META_STOCK, true);
        return array('price' => $price > 0 ? $price : 0, 'stock' => $stock > 0 ? $stock : 0);
    }

    public static function is_manual(int $id): bool {
        $m = self::marks($id);
        return $m['price'] > 0 || $m['stock'] > 0;
    }

    public static function clear(int $id): void {
        delete_post_meta($id, self::META_PRICE);
        delete_post_meta($id, self::META_STOCK);
    }

    /** بعد از هر نوشتن قیمت توسط افزونه. */
    public static function remember_written_price(int $id, string $price): void {
        update_post_meta($id, self::META_LAST_REGULAR, $price);
    }

    /** آنچه از هی‌مد برای این مورد دیده شد (برای مقایسه در فهرست مدیریت). */
    public static function remember_source(int $id, ?string $raw_price, bool $active): void {
        if ($raw_price !== null) {
            update_post_meta($id, self::META_SOURCE_PRICE, $raw_price);
        }
        update_post_meta($id, self::META_SOURCE_ACTIVE, $active ? 1 : 0);
    }

    /**
     * تصمیم بروزرسانی برای یک مورد: آیا باید رد شود؟ (فقط با گزینه‌ی «به حال خودش بگذار»).
     * با گزینه‌ی «دوباره مطابق هی‌مد» هرگز رد نمی‌شود و علامت‌ها بعد از بازنویسی پاک می‌شوند (کالر).
     *
     * @param array<string,mixed> $item آیتم مبدا
     */
    public static function should_skip(WC_Product $product, array $item): bool {
        $id = (int) $product->get_id();
        $active = array_key_exists('is_active', $item) ? (bool) $item['is_active'] : true;
        self::remember_source($id, HCI_Pricing::normalize_raw_price($item['price'] ?? null), $active);
        if (!self::is_keep()) {
            return false;
        }
        self::detect_price_drift($product);
        return self::is_manual($id);
    }

    /** آیا والد متغیر (در حالت نگه‌داشتن) علامت دستی دارد؟ (وضعیت والد از تنوع‌ها حساب می‌شود، نه بازنویسی) */
    public static function parent_is_manual(int $parent_id): bool {
        return self::is_keep() && self::is_manual($parent_id);
    }

    // ------------------------------------------------------------------ فهرست مدیریت

    /** @return int[] */
    public static function marked_ids(): array {
        $ids = array();
        foreach (array(self::META_PRICE, self::META_STOCK) as $key) {
            foreach ((array) get_posts(array('post_type' => array('product', 'product_variation'), 'post_status' => 'any', 'meta_key' => $key, 'posts_per_page' => -1, 'fields' => 'ids')) as $id) {
                $ids[(int) $id] = true;
            }
        }
        $out = array();
        foreach (array_keys($ids) as $id) {
            if (self::is_manual($id)) {
                $out[] = $id;
            }
        }
        sort($out);
        return $out;
    }

    public static function count(): int {
        return count(self::marked_ids());
    }

    /**
     * @return array{rows:array<int,array<string,mixed>>,total:int,pages:int,page:int}
     */
    public static function rows(string $search = '', int $page = 1, int $per_page = 20): array {
        $rows = array();
        $needle = HCI_Brand_Filter::normalize($search);
        foreach (self::marked_ids() as $id) {
            $product = function_exists('wc_get_product') ? wc_get_product($id) : false;
            if (!$product) {
                continue;
            }
            $is_variation = $product->get_type() === 'variation';
            $owner_id = $is_variation ? (int) $product->get_parent_id() : $id;
            $owner = $is_variation ? wc_get_product($owner_id) : $product;
            $name = $owner ? $owner->get_name() : $product->get_name();
            if ($is_variation) {
                $values = array_values(array_filter(array_map('strval', (array) $product->get_attributes())));
                $name .= $values ? ' — ' . implode('، ', $values) : '';
            }
            $sku = (string) $product->get_sku() . ' ' . ($owner ? (string) $owner->get_sku() : '');
            if ($needle !== '' && strpos(HCI_Brand_Filter::normalize($name . ' ' . $sku), $needle) === false) {
                continue;
            }
            $marks = self::marks($id);
            $source = get_post_meta($id, self::META_SOURCE_PRICE, true);
            $rows[] = array(
                'id' => $id,
                'owner_id' => $owner_id,
                'name' => $name,
                'price' => $marks['price'],
                'stock' => $marks['stock'],
                'at' => max($marks['price'], $marks['stock']),
                'current' => (string) $product->get_regular_price(),
                'source_price' => ($source === '' || $source === false) ? null : HCI_Pricing::format_store_price(HCI_Pricing::resolve_price((float) $source)),
                'inactive' => (string) get_post_meta($id, self::META_SOURCE_ACTIVE, true) === '0',
            );
        }
        usort($rows, static fn (array $a, array $b): int => $b['at'] <=> $a['at'] ?: $a['id'] <=> $b['id']);
        $total = count($rows);
        $per_page = max(1, $per_page);
        $pages = max(1, (int) ceil($total / $per_page));
        $page = min(max(1, $page), $pages);
        return array('rows' => array_slice($rows, ($page - 1) * $per_page, $per_page), 'total' => $total, 'pages' => $pages, 'page' => $page);
    }
}
