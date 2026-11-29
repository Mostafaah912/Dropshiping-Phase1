<?php

defined('ABSPATH') || exit;

final class HCI_Products {
    private const CAPABILITY = 'manage_woocommerce';
    public const PER_PAGE = 48;
    public const SELECTION_TRANSIENT_PREFIX = 'hci_selection_';
    public const SELECTION_TTL = 30 * MINUTE_IN_SECONDS;

    public static function init(): void {
        HCI_Source_Client::migrate_catalog_cache();
        add_action('wp_ajax_hci_refresh_catalog', array(__CLASS__, 'ajax_refresh_catalog'));
        add_action('admin_menu', array(__CLASS__, 'admin_menu'), 20);
        add_action('admin_post_hci_next_step', array(__CLASS__, 'handle_next_step'));
        add_action('admin_post_hci_refresh_products', array(__CLASS__, 'handle_refresh_products'));
        add_action('wp_ajax_hci_remove_review_row', array(__CLASS__, 'ajax_remove_review_row'));
        add_action('wp_ajax_hci_clean_description', array(__CLASS__, 'ajax_clean_description'));
    }

    public static function admin_menu(): void {
        add_submenu_page('heymode-client-importer', 'محصولات', 'محصولات', self::CAPABILITY, 'heymode-client-importer-products', array(__CLASS__, 'render_grid_page'));
        add_submenu_page('heymode-client-importer', 'بازبینی و وارد کردن', 'بازبینی و وارد کردن', self::CAPABILITY, 'heymode-client-importer-review', array(__CLASS__, 'render_review_page'));
    }

    private static function guard(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }
    }

    private static function selection_key(): string {
        return self::SELECTION_TRANSIENT_PREFIX . get_current_user_id();
    }

    // =========================================================================
    // صفحه گرید محصولات
    // =========================================================================

    public static function render_grid_page(): void {
        self::guard();

        $notice = isset($_GET['hci_notice']) ? sanitize_key(wp_unslash($_GET['hci_notice'])) : '';

        $refresh_result = $notice === 'cache_refreshed' ? get_transient('hci_refresh_result_' . get_current_user_id()) : false;
        if ($notice === 'cache_refreshed') { delete_transient('hci_refresh_result_' . get_current_user_id()); }
        $failed_refresh = is_array($refresh_result) && empty($refresh_result['success']) && empty($refresh_result['in_progress']);
        $fetch = $failed_refresh && get_transient('hci_products_cache') === false
            ? array('success' => false, 'items' => array()) : HCI_Source_Client::get_all_products();
        if (!$fetch['success']) {
            self::render_shell_start();
            if (!empty($fetch['in_progress'])) { self::render_catalog_progress(); }
            else {
                $why = !empty($fetch['blocked']) ? HCI_Connection::blocked_message() : (!HCI_Connection::is_configured() ? HCI_Connection::unavailable_message() : 'دریافت فهرست انجام نشد. دوباره دریافت کنید.');
                echo '<div class="notice notice-error" role="alert"><p>' . esc_html($why) . '</p></div>';
            }
            self::render_refresh_button();
            self::render_shell_end();
            return;
        }
        $items = HCI_Source_Client::catalog_items($fetch['items']);

        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
        $category_id = isset($_GET['category']) ? (int) $_GET['category'] : 0;
        $stock = isset($_GET['stock']) ? sanitize_key(wp_unslash($_GET['stock'])) : '';
        $only_not_imported = !empty($_GET['only_not_imported']);
        $sort = isset($_GET['sort']) ? sanitize_key(wp_unslash($_GET['sort'])) : '';
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        // «قفل‌شده» = واقعاً Import‌شده یا الان در صف/پردازش (نه هر رکورد با هر
        // وضعیتی — یک Import شکست‌خورده/Partial نباید کارت را برای همیشه
        // غیرقابل‌انتخاب کند؛ کارمند باید بتواند از همین گرید دوباره تلاش کند).
        // محصولی که مشتری از ووکامرس پاک کرده، قبل از محاسبه‌ی قفل‌ها آزاد می‌شود.
        HCI_DB::reconcile_removed_throttled();
        $locked_ids = array_flip(HCI_DB::get_grid_locked_source_ids());
        // «ردیابی‌شده» = هر رکوردی با هر وضعیتی — فقط برای پاک‌سازی خودکار
        // انتخاب‌های محلی (localStorage) که دیگر معتبر نیستند (چون یک تلاش
        // Import قبلی، موفق یا ناموفق، از قبل برای آن‌ها ثبت شده).
        $tracked_ids = array_flip(HCI_DB::get_imported_source_ids());

        $filtered = self::filter_items($items, $search, $category_id, $stock, $only_not_imported, $locked_ids);
        $sorted = self::sort_items($filtered, $sort, $search, !empty($_GET['sort']));

        $total = count($sorted);
        $total_pages = max(1, (int) ceil($total / self::PER_PAGE));
        $paged = min($paged, $total_pages);
        $page_items = array_slice($sorted, ($paged - 1) * self::PER_PAGE, self::PER_PAGE);

        $categories = self::collect_categories($items);

        self::render_shell_start();

        if (is_array($refresh_result) && !empty($refresh_result['success'])) {
            echo '<div class="notice notice-success is-dismissible" role="status"><p>'
                . esc_html('فهرست هی‌مد به‌روز شد. ' . HCI_UI::number(count($items)) . ' محصول در دسترس است.') . '</p></div>';
        } elseif (is_array($refresh_result) && empty($refresh_result['in_progress'])) {
            echo '<div class="notice notice-error is-dismissible" role="alert"><p>دریافت دوباره انجام نشد. فهرست قبلی نمایش داده می‌شود. برای ادامه دوباره تلاش کنید.</p></div>';
        }
        if (!empty($fetch['in_progress']) || !empty($refresh_result['in_progress'])) { self::render_catalog_progress(); }

        self::render_filter_bar($search, $category_id, $stock, $only_not_imported, $sort, $categories);

        echo '<div class="hci-resultbar"><p class="hci-resultbar__count" id="hci-result-count" role="status">' . esc_html(HCI_UI::number($total)) . ' محصول پیدا شد</p>';
        self::render_refresh_button();
        echo '</div>';

        if ($total === 0) {
            echo '<section class="hci-panel hci-empty" role="status"><span class="hci-empty__icon">' . HCI_UI::icon('search') . '</span>';
            echo '<h2>محصولی با این فیلتر پیدا نشد</h2><p class="hci-help">جستجو یا فیلترها را عوض کنید، یا همه‌ی فیلترها را پاک کنید.</p>';
            echo '<a class="hci-btn hci-btn--primary" href="' . esc_url(admin_url('admin.php?page=heymode-client-importer-products')) . '">' . HCI_UI::icon('close') . 'پاک کردن فیلترها</a></section>';
            self::render_shell_end();
            return;
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="hci-grid-form" class="hci-gridform">';
        echo '<input type="hidden" name="action" value="hci_next_step">';
        wp_nonce_field('hci_next_step');
        echo '<div class="hci-gridhead"><label class="hci-check"><input type="checkbox" id="hci-select-all-page"> انتخاب همه در این صفحه</label></div>';
        echo '<div class="hci-selbar" id="hci-selbar" hidden role="region" aria-label="محصولات انتخاب‌شده">';
        echo '<strong id="hci-selection-counter" class="hci-selbar__count" aria-live="polite"></strong>';
        echo '<span class="hci-selbar__actions"><button type="button" class="hci-btn" id="hci-clear-selection">' . HCI_UI::icon('close') . 'پاک کردن انتخاب‌ها</button>';
        echo '<button type="submit" class="hci-btn hci-btn--primary">مرحله بعد ←</button></span></div>';
        echo '<textarea name="selection_json" id="hci-selection-json" style="display:none"></textarea>';

        $page_statuses = HCI_DB::get_import_statuses(array_map(
            static fn (array $item): int => (int) ($item['source_product_id'] ?? 0),
            $page_items
        ));

        echo '<div class="hci-grid">';
        foreach ($page_items as $item) {
            $item_id = (int) ($item['source_product_id'] ?? 0);
            $item_status = $page_statuses[$item_id]['import_status'] ?? null;
            $badge_text = $item_status === HCI_DB::STATUS_QUEUED || $item_status === HCI_DB::STATUS_PROCESSING
                ? 'در حال وارد شدن'
                : 'قبلاً ثبت شده';
            self::render_card($item, isset($locked_ids[$item_id]), $badge_text);
        }
        echo '</div>';

        echo '</form>';

        self::render_pagination($paged, $total_pages);
        self::render_modal();
        self::render_editor_dialog();
        self::render_grid_script($page_items, array_keys($tracked_ids));

        self::render_shell_end();
    }

    private static function normalize_search(string $text): string {
        $text = strtr(mb_strtolower($text, 'UTF-8'), array('ي'=>'ی', 'ى'=>'ی', 'ك'=>'ک', "\u{200C}"=>' ', "\u{200D}"=>' ', "\u{00A0}"=>' '));
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text) ?? '';
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** All tokens belong to one parent, or that parent's data plus one variation. */
    private static function matches_search(array $item, string $query): bool {
        $query = self::normalize_search($query);
        if ($query === '') { return true; }
        $attributes = static function (array $attrs): string {
            $parts = array();
            foreach ($attrs as $attr) {
                if (!is_array($attr)) { continue; }
                $parts[] = (string) ($attr['name'] ?? '');
                $parts[] = (string) ($attr['option'] ?? '');
                foreach ((array) ($attr['options'] ?? array()) as $option) { if (is_scalar($option)) { $parts[] = (string) $option; } }
            }
            return implode(' ', $parts);
        };
        $base = ($item['name'] ?? '') . ' ' . ($item['sku'] ?? '') . ' ' . $attributes((array) ($item['attributes'] ?? array()));
        $candidates = array($base);
        foreach ((array) ($item['variations'] ?? array()) as $v) {
            if (isset($v['is_active']) && !$v['is_active']) { continue; }
            $candidates[] = $base . ' ' . ($v['name'] ?? '') . ' ' . ($v['sku'] ?? '') . ' ' . $attributes((array) ($v['attributes'] ?? array()));
        }
        $tokens = explode(' ', $query);
        foreach ($candidates as $text) {
            $text = self::normalize_search($text);
            $matched = true;
            foreach ($tokens as $token) { if (mb_strpos($text, $token) === false) { $matched = false; break; } }
            if ($matched) { return true; }
        }
        return false;
    }

    private static function search_rank(array $item, string $query): int {
        $q = self::normalize_search($query);
        if ($q === '') { return 0; }
        if (self::normalize_search((string) ($item['sku'] ?? '')) === $q) { return 3; }
        foreach (($item['variations'] ?? array()) as $v) {
            if (self::normalize_search((string) ($v['sku'] ?? '')) === $q) { return 3; }
        }
        return self::normalize_search((string) ($item['name'] ?? '')) === $q ? 2 : 0;
    }

    private static function filter_items(array $items, string $search, int $category_id, string $stock, bool $only_not_imported, array $imported_ids): array {
        return array_values(array_filter($items, static function (array $item) use ($search, $category_id, $stock, $only_not_imported, $imported_ids): bool {
            if (!self::matches_search($item, $search)) {
                return false;
            }
            if ($category_id > 0) {
                $found = false;
                foreach ((array) ($item['category_path'] ?? array()) as $node) {
                    if ((int) ($node['id'] ?? 0) === $category_id) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    return false;
                }
            }
            if ($stock !== '' && ($item['stock_status'] ?? '') !== $stock) {
                return false;
            }
            if ($only_not_imported && isset($imported_ids[(int) ($item['source_product_id'] ?? 0)])) {
                return false;
            }
            return true;
        }));
    }

    private static function sort_items(array $items, string $sort, string $search = '', bool $explicit = false): array {
        $items = array_values($items);
        usort($items, static function (array $a, array $b) use ($sort, $search, $explicit): int {
            if (!$explicit && $search !== '') {
                $rank = self::search_rank($b, $search) <=> self::search_rank($a, $search);
                if ($rank !== 0) { return $rank; }
            }
            switch ($sort) {
                case 'oldest':
                    return self::modified_ts($a) <=> self::modified_ts($b);
                case 'cheapest':
                    return self::price_val($a) <=> self::price_val($b);
                case 'priciest':
                    return self::price_val($b) <=> self::price_val($a);
                case 'newest':
                default:
                    return self::modified_ts($b) <=> self::modified_ts($a);
            }
        });
        return $items;
    }

    private static function modified_ts(array $item): int {
        $value = $item['source_modified_gmt'] ?? null;
        if (!$value) {
            return 0;
        }
        $ts = strtotime((string) $value);
        return $ts === false ? 0 : $ts;
    }

    private static function price_val(array $item): float {
        return $item['price'] !== null && $item['price'] !== '' ? (float) $item['price'] : 0.0;
    }

    private static function collect_categories(array $items): array {
        $categories = array();
        foreach ($items as $item) {
            foreach ((array) ($item['category_path'] ?? array()) as $node) {
                $id = (int) ($node['id'] ?? 0);
                if ($id > 0 && !isset($categories[$id])) {
                    $categories[$id] = (string) ($node['name'] ?? '');
                }
            }
        }
        asort($categories, SORT_STRING | SORT_FLAG_CASE);
        return $categories;
    }

    private static function render_shell_start(): void {
        HCI_UI::page_open('محصولات هی‌مد', '', '', '', 'products');
        HCI_Admin::render_cleanup_notice();
    }

    private static function render_shell_end(): void {
        echo '</div>';
    }

    private static function render_refresh_button(): void {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="hci-refresh" id="hci-refresh-form">';
        echo '<input type="hidden" name="action" value="hci_refresh_products">';
        wp_nonce_field('hci_refresh_products');
        echo '<button type="submit" class="hci-btn" id="hci-refresh-btn">' . HCI_UI::icon('refresh') . 'دریافت دوباره از هی‌مد</button>';
        echo '<span class="hci-help">فهرست محصولات را دوباره از هی‌مد می‌گیرد.</span>';
        echo '</form>';
    }

    /** نوار جستجو و فیلتر: کارت سفید، فیلدهای پر ۴۴ پیکسلی، روی موبایل فیلترها پشت دکمه‌ی «فیلترها». */
    private static function render_filter_bar(string $search, int $category_id, string $stock, bool $only_not_imported, string $sort, array $categories): void {
        $active = ($category_id > 0 ? 1 : 0) + ($stock !== '' ? 1 : 0) + ($sort !== '' && $sort !== 'newest' ? 1 : 0) + ($only_not_imported ? 1 : 0);
        ?>
        <section class="hci-panel hci-toolbar" aria-label="جستجو و فیلتر محصولات">
        <form method="get" class="hci-filters" id="hci-filter-form">
            <input type="hidden" name="page" value="heymode-client-importer-products">
            <div class="hci-filters__top">
                <div class="hci-field hci-field--search">
                    <label for="hci-search" class="screen-reader-text">جستجو در نام، کد یا رنگ محصول</label>
                    <span class="hci-input-icon"><?php echo HCI_UI::icon('search'); ?><input type="search" id="hci-search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="جستجو در نام، کد یا رنگ محصول" enterkeyhint="search" autocomplete="off"></span>
                </div>
                <button type="button" class="hci-btn hci-filter-toggle" id="hci-filter-toggle" aria-expanded="false" aria-controls="hci-filter-sheet"><?php echo HCI_UI::icon('filter_list'); ?>فیلترها<?php if ($active > 0) : ?> <span class="hci-badge" aria-label="<?php echo esc_attr(HCI_UI::number($active) . ' فیلتر فعال'); ?>"><?php echo esc_html(HCI_UI::number($active)); ?></span><?php endif; ?></button>
            </div>
            <div class="hci-sheet-backdrop" id="hci-sheet-backdrop" hidden></div>
            <div class="hci-filter-sheet" id="hci-filter-sheet" role="group" aria-label="فیلترها">
                <div class="hci-sheet-head"><strong>فیلترها</strong><button type="button" class="hci-btn hci-sheet-close" id="hci-sheet-close" aria-label="بستن"><?php echo HCI_UI::icon('close'); ?></button></div>
                <div class="hci-filters__grid">
                    <div class="hci-field">
                        <label for="hci-category">دسته‌ها</label>
                        <div class="hci-select"><select id="hci-category" name="category">
                            <option value="0">همه دسته‌ها</option>
                            <?php foreach ($categories as $id => $name) : ?>
                                <option value="<?php echo esc_attr((string) $id); ?>" <?php selected($category_id, $id); ?>><?php echo esc_html($name); ?></option>
                            <?php endforeach; ?>
                        </select><?php echo HCI_UI::icon('expand_more'); ?></div>
                    </div>
                    <div class="hci-field">
                        <label for="hci-stock">وضعیت انبار</label>
                        <div class="hci-select"><select id="hci-stock" name="stock">
                            <option value="">همه وضعیت‌های انبار</option>
                            <option value="instock" <?php selected($stock, 'instock'); ?>>موجود</option>
                            <option value="outofstock" <?php selected($stock, 'outofstock'); ?>>ناموجود</option>
                        </select><?php echo HCI_UI::icon('expand_more'); ?></div>
                    </div>
                    <div class="hci-field">
                        <label for="hci-sort">ترتیب</label>
                        <div class="hci-select"><select id="hci-sort" name="sort">
                            <option value="" <?php selected($sort, ''); ?>>پیشنهادی</option>
                            <option value="newest" <?php selected($sort, 'newest'); ?>>جدیدترین</option>
                            <option value="oldest" <?php selected($sort, 'oldest'); ?>>قدیمی‌ترین</option>
                            <option value="cheapest" <?php selected($sort, 'cheapest'); ?>>ارزان‌ترین</option>
                            <option value="priciest" <?php selected($sort, 'priciest'); ?>>گران‌ترین</option>
                        </select><?php echo HCI_UI::icon('expand_more'); ?></div>
                    </div>
                    <div class="hci-field hci-field--check">
                        <label class="hci-check"><input type="checkbox" name="only_not_imported" value="1" <?php checked($only_not_imported); ?>> فقط واردنشده‌ها</label>
                    </div>
                </div>
                <div class="hci-filters__actions">
                    <button type="submit" class="hci-btn hci-btn--primary" id="hci-filter-apply"><?php echo HCI_UI::icon('filter_list'); ?>اعمال فیلتر</button>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=heymode-client-importer-products')); ?>" class="hci-btn">پاک کردن فیلترها</a>
                </div>
            </div>
        </form>
        </section>
        <?php
    }

    /** توضیح کوتاه: متن ذخیره‌شده (textarea مخفی)، پیش‌نمایش رندرشده و دکمه‌ی «ویرایش توضیح». */
    private static function render_desc_field(string $value, string $id = '', string $class = ''): void {
        $clean = HCI_UI::clean_html($value);
        ?>
        <div class="hci-desc">
            <textarea<?php echo $id !== '' ? ' id="' . esc_attr($id) . '"' : ''; ?> class="hci-desc__source<?php echo $class !== '' ? ' ' . esc_attr($class) : ''; ?>" hidden aria-hidden="true" tabindex="-1"><?php echo esc_textarea($clean); ?></textarea>
            <div class="hci-desc__preview" aria-label="پیش‌نمایش توضیح کوتاه"><?php echo $clean !== '' ? $clean : '<span class="hci-desc__empty">توضیحی نوشته نشده است</span>'; ?></div>
            <button type="button" class="hci-btn hci-desc__edit"><?php echo HCI_UI::icon('edit'); ?>ویرایش توضیح</button>
        </div>
        <?php
    }

    /** پنجره‌ی ویرایش توضیح کوتاه (یکی در هر صفحه): زبانه‌های «دیداری» و «کد». */
    private static function render_editor_dialog(): void {
        ?>
        <div class="hci-editor-overlay" id="hci-editor-overlay" hidden role="dialog" aria-modal="true" aria-labelledby="hci-editor-title" data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('hci_clean_description')); ?>">
            <div class="hci-editor">
                <div class="hci-editor__head">
                    <h2 id="hci-editor-title">ویرایش توضیح کوتاه</h2>
                    <div class="hci-editor__tabs" role="tablist">
                        <button type="button" role="tab" id="hci-editor-tab-visual" class="hci-tab hci-tab--active" aria-selected="true">دیداری</button>
                        <button type="button" role="tab" id="hci-editor-tab-code" class="hci-tab" aria-selected="false">کد</button>
                    </div>
                </div>
                <div class="hci-editor__body">
                    <p class="hci-note hci-note--info hci-note--inline" id="hci-editor-notice" hidden role="status"></p>
                    <div id="hci-editor-visual-wrap"><textarea id="hci-editor-visual" rows="10"></textarea></div>
                    <textarea id="hci-editor-code" class="hci-editor__code" rows="12" dir="ltr" hidden aria-label="کد توضیح"></textarea>
                    <div class="hci-note hci-note--warn hci-note--inline" id="hci-editor-warning" hidden role="status"></div>
                </div>
                <div class="hci-editor__foot">
                    <button type="button" class="hci-btn hci-btn--primary" id="hci-editor-save">ذخیره</button>
                    <button type="button" class="hci-btn" id="hci-editor-cancel">انصراف</button>
                </div>
            </div>
        </div>
        <?php
    }

    /** پاک‌سازی و حذف نام برند برای پنجره‌ی ویرایش (سمت سرور). */
    public static function ajax_clean_description(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => 'Access denied.'), 403);
        }
        check_ajax_referer('hci_clean_description');
        $html = isset($_POST['html']) ? (string) wp_unslash($_POST['html']) : '';
        $filtered = HCI_Brand_Filter::filter(HCI_UI::clean_html($html));
        wp_send_json_success(array('html' => $filtered['html'], 'removed' => $filtered['removed']));
    }

    private static function render_card(array $item, bool $locked, string $badge_text = 'قبلاً ثبت شده'): void {
        $id = (int) ($item['source_product_id'] ?? 0);
        $image = $item['image_url'] ?? '';
        $name = (string) ($item['name'] ?? '');
        $price = HCI_Pricing::normalize_raw_price($item['price'] ?? null) !== null ? HCI_UI::number((float) $item['price']) . ' تومان' : '-';
        $is_variable = ($item['product_type'] ?? '') === 'variable';
        ?>
        <div class="hci-card" data-id="<?php echo esc_attr((string) $id); ?>">
            <?php if ($is_variable) : ?>
                <div class="hci-card-badge-variable">متغیر</div>
            <?php endif; ?>
            <div class="hci-card-image">
                <?php if ($image) : ?>
                    <img src="<?php echo esc_url($image); ?>" alt="">
                <?php else : ?>
                    <div class="hci-card-noimage">بدون تصویر</div>
                <?php endif; ?>
            </div>
            <div class="hci-card-name"><?php echo esc_html($name); ?></div>
            <div class="hci-card-price"><?php echo esc_html((string) $price); ?></div>
            <div class="hci-card-actions">
                <label>
                    <input type="checkbox" class="hci-card-checkbox" data-id="<?php echo esc_attr((string) $id); ?>" <?php disabled($locked); ?>>
                    انتخاب
                </label>
                <button type="button" class="button hci-sell-btn" data-id="<?php echo esc_attr((string) $id); ?>" <?php disabled($locked); ?>>بفروشش</button>
            </div>
            <?php if ($locked) : ?>
                <div class="hci-card-badge"><?php echo esc_html($badge_text); ?></div>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function render_pagination(int $paged, int $total_pages): void {
        if ($total_pages <= 1) {
            return;
        }
        echo '<p class="hci-pagination">';
        for ($p = 1; $p <= $total_pages; $p++) {
            $url = add_query_arg(array_merge($_GET, array('paged' => $p)), admin_url('admin.php'));
            if ($p === $paged) {
                printf('<strong style="margin:0 4px">%s</strong>', esc_html(HCI_UI::number($p)));
            } else {
                printf('<a href="%s" style="margin:0 4px">%s</a>', esc_url($url), esc_html(HCI_UI::number($p)));
            }
        }
        echo '</p>';
    }

    private static function render_modal(): void {
        ?>
        <div id="hci-modal-overlay" class="hci-modal-overlay" style="display:none">
            <div class="hci-modal">
                <h2>بفروشش</h2>
                <table class="form-table">
                    <tbody>
                        <tr><th>نام</th><td><input type="text" id="hci-modal-name" class="regular-text" style="width:100%"></td></tr>
                        <tr><th>توضیح کوتاه</th><td data-label="توضیح کوتاه"><?php self::render_desc_field('', 'hci-modal-desc', ''); ?></td></tr>
                        <tr><th>گالری تصاویر</th><td><div id="hci-modal-gallery"></div></td></tr>
                        <tr><th>سلسله دسته‌بندی</th><td id="hci-modal-categories"></td></tr>
                        <tr><th>قیمت محاسبه‌شده</th><td id="hci-modal-price"></td></tr>
                        <tr><th>وضعیت انبار</th><td id="hci-modal-stock"></td></tr>
                        <tr id="hci-modal-variations-row" style="display:none">
                            <th>تنوع‌ها</th>
                            <td>
                                <table class="widefat striped hci-variations-table">
                                    <thead><tr><th>ترکیب</th><th>قیمت خام</th><th>موجودی</th></tr></thead>
                                    <tbody id="hci-modal-variations-tbody"></tbody>
                                </table>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p>
                    <button type="button" class="button button-primary" id="hci-modal-add">اضافه</button>
                    <button type="button" class="button" id="hci-modal-close">بستن</button>
                </p>
            </div>
        </div>
        <style>
            .hci-grid { display:grid; grid-template-columns:repeat(4,1fr); gap:16px; margin-top:12px; }
            .hci-card { border:1px solid #e3e9ee; background:#fff; padding:12px; border-radius:4px; position:relative; }
            .hci-card-image { height:140px; display:flex; align-items:center; justify-content:center; overflow:hidden; margin-bottom:8px; background:#eff4fa; }
            .hci-card-image img { max-width:100%; max-height:100%; }
            .hci-card-noimage { color:#5d5f70; font-size:12px; }
            .hci-card-name { font-weight:600; margin-bottom:4px; min-height:38px; }
            .hci-card-price { color:#3858e9; margin-bottom:8px; }
            .hci-card-actions { display:flex; justify-content:space-between; align-items:center; gap:6px; flex-wrap:wrap; }
            .hci-card-badge { position:absolute; top:8px; left:8px; background:#ba1a1a; color:#fff; font-size:11px; padding:2px 6px; border-radius:3px; }
            .hci-card-badge-variable { position:absolute; top:8px; right:8px; background:#3858e9; color:#fff; font-size:11px; padding:2px 6px; border-radius:3px; z-index:2; }
            .hci-variations-table th, .hci-variations-table td { padding:4px 8px; font-size:12px; }
            .hci-modal-overlay { position:fixed; inset:0; background:rgba(0,0,0,.5); z-index:100000; display:flex; align-items:center; justify-content:center; }
            .hci-modal { background:#fff; padding:24px; max-width:640px; width:92%; max-height:85vh; overflow:auto; border-radius:4px; }
            .hci-gallery-item { display:inline-block; position:relative; margin:4px; text-align:center; }
            .hci-gallery-item img { width:80px; height:80px; object-fit:cover; display:block; }
            .hci-gallery-remove { position:absolute; top:-6px; right:-6px; background:#ba1a1a; color:#fff; border:none; border-radius:50%; width:20px; height:20px; cursor:pointer; }
        </style>
        <?php
    }

    /**
     * یک آیتم محصول (خروجی /products مبدا) را به شکل مختصر برای JSON تعبیه‌شده
     * در صفحه گرید تبدیل می‌کند. برای product_type=variable، آرایه‌ی variations
     * (که خودِ API مبدا از قبل با {variation_id, attributes, price,
     * stock_quantity, sku} برمی‌گرداند) هم منتقل می‌شود تا هم مودال «بفروشش»
     * و هم جدول بازبینی (بعد از عبور از localStorage/selection_json) به آن
     * دسترسی داشته باشند؛ برای simple این آرایه همیشه خالی است.
     */
    private static function build_product_json_entry(array $item): array {
        $id = (int) ($item['source_product_id'] ?? 0);
        // category_names فقط برای نمایش (مودال/جدول بازبینی) است. category_path
        // ساختار کامل (id/name/slug/parent_id) را برای ساخت درست سلسله‌مراتب
        // توسط resolve_category_hierarchy() نگه می‌دارد — نه فقط نام‌های مسطح،
        // چون همان فرض ترتیبی/مسطح باعث باگ «فقط دسته آخر ساخته می‌شود» بود.
        $category_names = array_map(static fn ($n) => (string) ($n['name'] ?? ''), (array) ($item['category_path'] ?? array()));
        $category_path = array_map(static function (array $n): array {
            return array(
                'id' => (int) ($n['id'] ?? 0),
                'name' => (string) ($n['name'] ?? ''),
                'slug' => (string) ($n['slug'] ?? ''),
                'parent_id' => $n['parent_id'] ?? null,
            );
        }, (array) ($item['category_path'] ?? array()));
        $product_type = (string) ($item['product_type'] ?? 'simple');

        $variations = array();
        if ($product_type === 'variable') {
            foreach ((array) ($item['variations'] ?? array()) as $variation) {
                $variations[] = array(
                    'variation_id' => (int) ($variation['variation_id'] ?? 0),
                    'attributes' => (array) ($variation['attributes'] ?? array()),
                    'price' => HCI_Pricing::normalize_raw_price($variation['price'] ?? null),
                    'stock_quantity' => $variation['stock_quantity'] ?? null,
                    'stock_status' => (string) ($variation['stock_status'] ?? ''),
                    'sku' => $variation['sku'] ?? null,
                );
            }
        }

        // خط‌هایی از توضیح کوتاه که نام برند دارند همین‌جا حذف می‌شوند و در brand_removed می‌مانند (برای هشدار بازبینی).
        $brand = HCI_Brand_Filter::filter(HCI_UI::clean_html((string) ($item['short_description'] ?? '')));

        return array(
            'id' => $id,
            'name' => (string) ($item['name'] ?? ''),
            'short_description' => $brand['html'],
            'brand_removed' => $brand['removed'],
            'sku' => $item['sku'] ?? null,
            'price' => HCI_Pricing::normalize_raw_price($item['price'] ?? null),
            'stock_status' => (string) ($item['stock_status'] ?? ''),
            'stock_quantity' => $item['stock_quantity'] ?? null,
            'category_names' => $category_names,
            'category_path' => $category_path,
            'image_url' => $item['image_url'],
            'gallery' => (array) ($item['gallery'] ?? array()),
            'product_type' => $product_type,
            'variations' => $variations,
        );
    }

    private static function render_grid_script(array $page_items, array $tracked_ids = array()): void {
        $products_json = array();
        foreach ($page_items as $item) {
            $id = (int) ($item['source_product_id'] ?? 0);
            $products_json[$id] = self::build_product_json_entry($item);
        }
        ?>
        <script>
        (function () {
            const PRODUCTS = <?php echo wp_json_encode($products_json, JSON_UNESCAPED_UNICODE); ?>;
            // شناسه‌هایی که همین الان حداقل یک رکورد (با هر وضعیتی — موفق یا
            // ناموفق) در جدول ردیابی دارند. اگر یکی از این‌ها هنوز در
            // localStorage به‌عنوان «انتخاب‌شده» مانده، یعنی این یک انتخاب
            // قدیمی/بی‌اعتبار از یک تلاش قبلی است — نه اینکه واقعاً دوباره
            // انتخاب شده — پس باید از selection پاک شود (نه اینکه دوباره
            // Import صف‌بندی شود).
            const TRACKED_IDS = <?php echo wp_json_encode(array_values(array_map('strval', $tracked_ids))); ?>;
            const CURRENT_USER_ID = <?php echo (int) get_current_user_id(); ?>;
            const STORAGE_KEY = 'hci_selection_v1_' + CURRENT_USER_ID;

            function loadSelection() {
                try {
                    const raw = localStorage.getItem(STORAGE_KEY);
                    return raw ? JSON.parse(raw) : {};
                } catch (e) { return {}; }
            }
            function saveSelection(sel) {
                try { localStorage.setItem(STORAGE_KEY, JSON.stringify(sel)); } catch (e) {}
            }

            let selection = loadSelection();

            // پاک‌سازی خودکار: هر ایدی‌ای در selection محلی که الان در دیتابیس
            // سرور هم ردیابی می‌شود (چه Import شده، چه در صف، چه حتی خطا
            // خورده) دیگر یک «انتخاب تازه» محسوب نمی‌شود.
            (function purgeStaleSelection() {
                let changed = false;
                TRACKED_IDS.forEach(function (id) {
                    if (selection[id]) {
                        delete selection[id];
                        changed = true;
                    }
                });
                if (changed) { saveSelection(selection); }
            })();

            function defaultEntry(product) {
                // «انتخاب Featured» و «حذف از گالری» دو وضعیت کاملاً مستقل‌اند:
                // images همیشه فهرست کامل و یکتای همه تصاویر (شامل خودِ تصویر
                // اصلی) است، و featured_image فقط یک اشاره‌گر به یکی از
                // همان‌هاست — نه یک لیست جدا که با عوض شدن featured، عضو
                // قبلی‌اش برای همیشه گم شود.
                const gallery = (product.gallery || []).slice();
                const images = product.image_url
                    ? [product.image_url].concat(gallery.filter(function (u) { return u !== product.image_url; }))
                    : gallery;
                return {
                    source_product_id: product.id,
                    name: product.name,
                    short_description: product.short_description,
                    sku: product.sku,
                    price: product.price,
                    stock_quantity: product.stock_quantity,
                    stock_status: product.stock_status,
                    category_names: product.category_names,
                    category_path: product.category_path || [],
                    featured_image: product.image_url || images[0] || null,
                    images: images,
                    product_type: product.product_type,
                    variations: product.variations || [],
                };
            }

            function updateSelectionCounter() {
                const el = document.getElementById('hci-selection-counter');
                if (!el) return;
                const count = Object.keys(selection).length;
                el.textContent = count > 0 ? (new Intl.NumberFormat('fa-IR').format(count) + ' محصول انتخاب شده') : '';
                const bar = document.getElementById('hci-selbar');
                if (bar) { bar.hidden = count === 0; }
                const wrap = document.getElementById('hci-grid-form');
                if (wrap && wrap.classList) { wrap.classList.toggle('hci-has-selection', count > 0); }
            }

            function syncCheckboxes() {
                document.querySelectorAll('.hci-card-checkbox').forEach(function (cb) {
                    const id = cb.getAttribute('data-id');
                    cb.checked = !!selection[id];
                });
                updateSelectionCounter();
            }
            syncCheckboxes();

            document.querySelectorAll('.hci-card-checkbox').forEach(function (cb) {
                cb.addEventListener('change', function () {
                    const id = cb.getAttribute('data-id');
                    if (cb.checked) {
                        if (!selection[id]) {
                            selection[id] = defaultEntry(PRODUCTS[id]);
                        }
                    } else {
                        delete selection[id];
                    }
                    saveSelection(selection);
                    updateSelectionCounter();
                });
            });

            const clearBtn = document.getElementById('hci-clear-selection');
            if (clearBtn) {
                clearBtn.addEventListener('click', function () {
                    selection = {};
                    saveSelection(selection);
                    syncCheckboxes();
                });
            }

            const selectAll = document.getElementById('hci-select-all-page');
            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    document.querySelectorAll('.hci-card-checkbox:not(:disabled)').forEach(function (cb) {
                        if (cb.checked !== selectAll.checked) {
                            cb.checked = selectAll.checked;
                            cb.dispatchEvent(new Event('change'));
                        }
                    });
                });
            }

            // ---- Modal ----
            const overlay = document.getElementById('hci-modal-overlay');
            let currentProductId = null;
            let modalState = null;

            function renderGallery() {
                const container = document.getElementById('hci-modal-gallery');
                container.innerHTML = '';

                // modalState.images همیشه فهرست کامل تصاویر است (شامل خودِ
                // تصویر اصلی)؛ featured_image فقط اشاره‌گر است، نه یک لیست
                // جدا — پس اینجا هیچ بازسازی/فیلتر جداگانه‌ای لازم نیست.
                modalState.images.forEach(function (url) {
                    const wrap = document.createElement('div');
                    wrap.className = 'hci-gallery-item';

                    const img = document.createElement('img');
                    img.src = url;
                    wrap.appendChild(img);

                    const isFeatured = (url === modalState.featured_image);

                    const radioLabel = document.createElement('label');
                    radioLabel.style.cssText = 'display:block;font-size:11px;cursor:pointer';
                    const radio = document.createElement('input');
                    radio.type = 'radio';
                    radio.name = 'hci-featured';
                    radio.checked = isFeatured;
                    radio.addEventListener('change', function () {
                        // فقط اشاره‌گر featured_image عوض می‌شود — تصویر قبلی
                        // همچنان در modalState.images می‌ماند، مگر با ✕ حذف شود.
                        modalState.featured_image = url;
                        renderGallery();
                    });
                    radioLabel.appendChild(radio);
                    radioLabel.appendChild(document.createTextNode(isFeatured ? ' تصویر اصلی' : ' انتخاب به‌عنوان اصلی'));
                    wrap.appendChild(document.createElement('br'));
                    wrap.appendChild(radioLabel);

                    const removeBtn = document.createElement('button');
                    removeBtn.type = 'button';
                    removeBtn.className = 'hci-gallery-remove';
                    removeBtn.textContent = '×';
                    removeBtn.addEventListener('click', function () {
                        modalState.images = modalState.images.filter(function (u) { return u !== url; });
                        if (isFeatured) {
                            // اگر خودِ تصویر اصلی حذف شد، اولین تصویر باقی‌مانده اصلی می‌شود.
                            modalState.featured_image = modalState.images[0] || null;
                        }
                        renderGallery();
                    });
                    wrap.appendChild(removeBtn);

                    container.appendChild(wrap);
                });
            }

            // موجودی هر تنوع: عدد، «موجود»، «ناموجود»، یا «نامشخص» (مبدا قدیمی)
            function variationStockText(v) {
                const q = v.stock_quantity;
                if (q !== null && q !== undefined && q !== '') {
                    return Number(q).toLocaleString('fa-IR') + ' عدد';
                }
                if (v.stock_status === 'instock') return 'موجود';
                if (v.stock_status === 'outofstock') return 'ناموجود';
                if (v.stock_status === 'onbackorder') return 'پیش‌سفارش';
                return 'نامشخص';
            }

            // قیمت خام (حتی «449991.0000») به عدد فارسی با جداکننده و «تومان»
            function hciFaPrice(raw) {
                const n = Math.floor(parseFloat(String(raw)) + 0.5);
                return isNaN(n) ? '-' : new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 0 }).format(n) + ' تومان';
            }

            function renderVariations(product) {
                const row = document.getElementById('hci-modal-variations-row');
                const tbody = document.getElementById('hci-modal-variations-tbody');
                tbody.innerHTML = '';

                if (product.product_type !== 'variable' || !product.variations || !product.variations.length) {
                    row.style.display = 'none';
                    return;
                }
                row.style.display = '';

                product.variations.forEach(function (v) {
                    const tr = document.createElement('tr');

                    const attrText = (v.attributes || []).map(function (a) {
                        return (a.name || '') + ': ' + (a.option || '');
                    }).join('، ') || '-';

                    const tdAttr = document.createElement('td');
                    tdAttr.textContent = attrText;

                    const tdPrice = document.createElement('td');
                    tdPrice.textContent = (v.price !== null && v.price !== undefined && v.price !== '') ? hciFaPrice(v.price) : '-';

                    const tdStock = document.createElement('td');
                    tdStock.textContent = variationStockText(v);

                    tr.appendChild(tdAttr);
                    tr.appendChild(tdPrice);
                    tr.appendChild(tdStock);
                    tbody.appendChild(tr);
                });
            }

            document.querySelectorAll('.hci-sell-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const id = btn.getAttribute('data-id');
                    const product = PRODUCTS[id];
                    if (!product) return;
                    currentProductId = id;
                    modalState = selection[id] ? JSON.parse(JSON.stringify(selection[id])) : defaultEntry(product);

                    document.getElementById('hci-modal-name').value = modalState.name;
                    document.getElementById('hci-modal-desc').value = modalState.short_description;
                    if (typeof HciEditor !== 'undefined' && HciEditor.refresh) { HciEditor.refresh(document.getElementById('hci-modal-desc')); }
                    document.getElementById('hci-modal-categories').textContent = (product.category_names || []).join(' > ') || '-';
                    document.getElementById('hci-modal-price').textContent = (product.price !== null && product.price !== '' ? hciFaPrice(product.price) : '-') + ' (قیمت در هی‌مد؛ قیمت فروش در سایت شما در مرحله‌ی بازبینی محاسبه می‌شود)';
                    document.getElementById('hci-modal-stock').textContent = product.stock_status === 'instock' ? 'موجود' : 'ناموجود';
                    renderGallery();
                    renderVariations(product);
                    overlay.style.display = 'flex';
                });
            });

            document.getElementById('hci-modal-close').addEventListener('click', function () {
                overlay.style.display = 'none';
            });

            document.getElementById('hci-modal-add').addEventListener('click', function () {
                if (!currentProductId) return;
                modalState.name = document.getElementById('hci-modal-name').value;
                modalState.short_description = document.getElementById('hci-modal-desc').value;
                selection[currentProductId] = modalState;
                saveSelection(selection);
                const cb = document.querySelector('.hci-card-checkbox[data-id="' + currentProductId + '"]');
                if (cb && !cb.disabled) { cb.checked = true; }
                updateSelectionCounter();
                overlay.style.display = 'none';
            });

            document.getElementById('hci-grid-form').addEventListener('submit', function () {
                document.getElementById('hci-selection-json').value = JSON.stringify(selection);
            });
        })();
        </script>
        <?php
    }

    // =========================================================================
    // انتقال انتخاب به مرحله بعد (بازبینی)
    // =========================================================================

    public static function handle_next_step(): void {
        self::guard();
        check_admin_referer('hci_next_step');

        $raw = isset($_POST['selection_json']) ? (string) wp_unslash($_POST['selection_json']) : '';
        $decoded = json_decode($raw, true);
        $selection = is_array($decoded) ? $decoded : array();

        set_transient(self::selection_key(), $selection, self::SELECTION_TTL);
        wp_safe_redirect(admin_url('admin.php?page=heymode-client-importer-review'));
        exit;
    }

    /**
     * ردیف‌های کاملاً واردشده را از انتخاب ذخیره‌شده کاربر برمی‌دارد و باقی را برمی‌گرداند.
     */
    private static function prune_imported_rows(array $selection, array $statuses): array {
        $changed = false;
        foreach (array_keys($selection) as $id) {
            if (($statuses[(int) $id]['import_status'] ?? null) === HCI_DB::STATUS_IMPORTED) {
                unset($selection[$id]);
                $changed = true;
            }
        }
        if ($changed) {
            set_transient(self::selection_key(), $selection, self::SELECTION_TTL);
        }
        return $selection;
    }

    /**
     * «حذف از این لیست»: فقط از انتخاب ذخیره‌شده همین کاربر برداشته می‌شود.
     * ردیفی که در صف یا در حال وارد شدن است حذف نمی‌شود (باید اول کارش تمام شود).
     */
    public static function ajax_remove_review_row(): void {
        if (!current_user_can(self::CAPABILITY)) {
            wp_send_json_error(array('message' => 'اجازه دسترسی ندارید.'), 403);
        }
        check_ajax_referer('hci_remove_review_row');

        $id = isset($_POST['source_product_id']) ? (int) $_POST['source_product_id'] : 0;
        $statuses = HCI_DB::get_import_statuses(array($id));
        $status = $statuses[$id]['import_status'] ?? null;
        if (in_array($status, array(HCI_DB::STATUS_QUEUED, HCI_DB::STATUS_PROCESSING), true)) {
            wp_send_json_error(array('message' => 'این محصول در حال وارد شدن است. بعد از پایان کار می‌توانید آن را از لیست حذف کنید.'), 409);
        }

        $selection = get_transient(self::selection_key());
        if (is_array($selection) && isset($selection[$id])) {
            unset($selection[$id]);
            set_transient(self::selection_key(), $selection, self::SELECTION_TTL);
        }
        wp_send_json_success(array('removed' => $id));
    }

    private static function render_catalog_progress(): void {
        echo '<div class="notice notice-info hci-catalog-progress" role="status" data-nonce="' . esc_attr(wp_create_nonce('hci_refresh_catalog')) . '"><p>فهرست هی‌مد در حال دریافت است. اگر صفحه را بستید، با دکمهٔ دریافت دوباره ادامه دهید.</p></div>';
    }

    public static function refresh_catalog(bool $continue = false): array {
        // Another tab may have completed the shared job since our last request.
        // A continuation must read that result instead of starting a new refresh.
        $pending = get_transient('hci_products_partial_state') !== false || get_option('hci_catalog_fetch_lock', false) !== false;
        $result = HCI_Source_Client::get_all_products(!$continue || $pending);
        return array('success' => !empty($result['success']), 'in_progress' => !empty($result['in_progress']),
            'count' => !empty($result['success']) ? count(HCI_Source_Client::catalog_items($result['items'])) : 0,
            'message' => $result['message'] ?? '');
    }

    public static function ajax_refresh_catalog(): void {
        self::guard();
        check_ajax_referer('hci_refresh_catalog');
        $result = self::refresh_catalog(true);
        set_transient('hci_refresh_result_' . get_current_user_id(), $result, MINUTE_IN_SECONDS);
        wp_send_json_success($result);
    }

    public static function handle_refresh_products(): void {
        self::guard();
        check_admin_referer('hci_refresh_products');
        $result = self::refresh_catalog();
        set_transient('hci_refresh_result_' . get_current_user_id(), $result, MINUTE_IN_SECONDS);
        wp_safe_redirect(add_query_arg('hci_notice', 'cache_refreshed', admin_url('admin.php?page=heymode-client-importer-products')));
        exit;
    }

    // =========================================================================
    // صفحه بازبینی (جدول اکسل‌مانند) — بدون ساخت واقعی محصول در ووکامرس
    // =========================================================================

    /**
     * برای محصول simple یک عدد قیمت نهایی (فرمول‌شده) برمی‌گرداند. برای
     * variable، چون هر Variation قیمت خام خودش را دارد، به‌جای یک عدد
     * گمراه‌کننده، بازه‌ی (کمترین تا بیشترین قیمتِ فرمول‌شده) را برمی‌گرداند و
     * ریز قیمت هر Variation را در 'title' (Tooltip بومی مرورگر، بدون نیاز به
     * JS اضافه) می‌گذارد — کم‌هزینه‌ترین راه سازگار با ساختار فعلی جدول.
     */
    public static function variation_stock_text(array $variation): string {
        $q = $variation['stock_quantity'] ?? null;
        if ($q !== null && $q !== '') {
            return HCI_Sync::to_persian_digits((string) (float) $q) . ' عدد';
        }
        switch ($variation['stock_status'] ?? '') {
            case 'instock':
                return 'موجود';
            case 'outofstock':
                return 'ناموجود';
            case 'onbackorder':
                return 'پیش‌سفارش';
        }
        return 'نامشخص';
    }

    private static function compute_price_display(array $entry): array {
        $is_variable = ($entry['product_type'] ?? 'simple') === 'variable';
        $variations = (array) ($entry['variations'] ?? array());

        if ($is_variable && $variations) {
            $final_prices = array();
            $tooltip_lines = array();
            foreach ($variations as $variation) {
                $raw = $variation['price'] ?? null;
                if ($raw === null || $raw === '') {
                    continue;
                }
                $final = HCI_Pricing::resolve_price((float) $raw);
                $final_prices[] = $final;
                $attr_text = implode('، ', array_map(
                    static fn (array $a): string => (string) ($a['name'] ?? '') . ': ' . (string) ($a['option'] ?? ''),
                    (array) ($variation['attributes'] ?? array())
                ));
                $label = $attr_text !== '' ? $attr_text : ('تنوع شماره ' . HCI_UI::number((int) ($variation['variation_id'] ?? 0)));
                $tooltip_lines[] = $label . ' = ' . HCI_UI::number($final) . ' — ' . self::variation_stock_text((array) $variation);
            }

            if ($final_prices) {
                $min = min($final_prices);
                $max = max($final_prices);
                return array(
                    'display' => ($min === $max) ? HCI_UI::number($min) : HCI_UI::number($min) . ' – ' . HCI_UI::number($max),
                    'title' => implode("\n", $tooltip_lines),
                    'is_range' => $min !== $max,
                );
            }

            return array('display' => '-', 'title' => '', 'is_range' => false);
        }

        $raw_price = $entry['price'] ?? null;
        $final_price = ($raw_price !== null && $raw_price !== '') ? HCI_Pricing::resolve_price((float) $raw_price) : null;
        return array(
            'display' => $final_price !== null ? HCI_UI::number($final_price) : '-',
            'title' => '',
            'is_range' => false,
        );
    }

    /**
     * محصولات متغیری که «وارد شده» ولی تنوع‌هایشان ناقص است، با دکمه ترمیم.
     */
    private static function render_repair_box(): void {
        $broken = HCI_DB::get_broken_variable_rows();
        if (!$broken) {
            return;
        }
        ?>
        <div class="notice notice-warning inline" style="max-width:900px">
            <p><strong>این محصولات وارد شده‌اند ولی رنگ/سایزهایشان (تنوع‌ها) کامل ساخته نشده است:</strong></p>
            <ul>
                <?php foreach ($broken as $row) : ?>
                    <li>
                        <?php echo esc_html((string) ($row['payload_name'] ?? ('محصول ' . $row['source_product_id']))); ?>
                        <button type="button" class="button hci-repair-btn" data-id="<?php echo esc_attr((string) $row['source_product_id']); ?>" style="margin-right:8px">ترمیم تنوع‌ها</button>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <script>
        (function () {
            const ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
            const repairNonce = <?php echo wp_json_encode(wp_create_nonce('hci_repair_variations')); ?>;
            const nextNonce = <?php echo wp_json_encode(wp_create_nonce('hci_import_next')); ?>;
            function post(params) {
                return fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(params).toString() }).then(function (r) { return r.json(); });
            }
            function drain() {
                return post({ action: 'hci_import_next', _ajax_nonce: nextNonce }).then(function (d) {
                    if (d && d.success && d.data && !d.data.done) { return drain(); }
                });
            }
            document.querySelectorAll('.hci-repair-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    btn.disabled = true;
                    btn.textContent = 'در حال ترمیم...';
                    post({ action: 'hci_repair_variations', _ajax_nonce: repairNonce, source_product_id: btn.getAttribute('data-id') })
                        .then(function (d) {
                            if (!d || !d.success) { throw new Error('fail'); }
                            return drain();
                        })
                        .then(function () { location.reload(); })
                        .catch(function () { btn.disabled = false; btn.textContent = 'ترمیم تنوع‌ها'; alert('ترمیم انجام نشد. دوباره تلاش کنید.'); });
                });
            });
        })();
        </script>
        <?php
    }

    public static function render_review_page(): void {
        self::guard();

        $selection = get_transient(self::selection_key());
        HCI_UI::page_open('بازبینی و وارد کردن', '', '', '', 'review');
        HCI_Admin::render_cleanup_notice();
        self::render_repair_box();

        if (!is_array($selection) || !$selection) {
            echo '<p>چیزی برای بازبینی انتخاب نشده. <a href="' . esc_url(admin_url('admin.php?page=heymode-client-importer-products')) . '">بازگشت به محصولات</a></p></div>';
            return;
        }

        // وضعیت واقعی هر ردیف از جدول ردیابی (نه صرفاً «آیا رکوردی وجود
        // دارد») — چون حالا یک ردیف می‌تواند queued/processing/error/partial
        // هم باشد، نه فقط imported.
        $statuses = HCI_DB::get_import_statuses(array_keys($selection));

        // محصولی که کاملاً وارد شده دیگر «در حال بررسی» نیست: از لیست حذف
        // می‌شود (نه فقط دکمه‌اش غیرفعال) تا جدول فقط کارهای باقی‌مانده را نشان دهد.
        $selection = self::prune_imported_rows($selection, $statuses);
        if (!$selection) {
            echo '<p>همه محصولات انتخاب‌شده با موفقیت وارد شدند و چیزی برای بازبینی باقی نمانده. <a href="' . esc_url(admin_url('admin.php?page=heymode-client-importer-products')) . '">بازگشت به محصولات</a></p></div>';
            return;
        }

        ?>
        <p>
            <button type="button" class="button button-primary" id="hci-import-batch">وارد کردن همه</button>
            <strong id="hci-import-counter" style="margin-right:10px"></strong>
        </p>
        <div class="hci-table-wrap"><table class="widefat striped hci-rtable" style="max-width:1200px">
            <thead>
                <tr>
                    <th>ردیف</th><th>عکس</th><th>نام</th><th>سلسله دسته‌بندی</th><th>قیمت</th><th>توضیح کوتاه</th><th>وضعیت</th><th>عملیات</th>
                </tr>
            </thead>
            <tbody>
                <?php $row_number = 1; foreach ($selection as $source_product_id => $entry) :
                    $source_product_id = (int) $source_product_id;
                    $source_sku = (string) ($entry['sku'] ?? '');
                    $status_row = $statuses[$source_product_id] ?? null;
                    $status = $status_row['import_status'] ?? null;
                    $status_message = (string) ($status_row['error_message'] ?? '');
                    $is_duplicate = false;
                    if (!in_array($status, array(HCI_DB::STATUS_IMPORTED, HCI_DB::STATUS_QUEUED, HCI_DB::STATUS_PROCESSING), true)) {
                        // پیش‌بررسی تکراری‌بودن همین الان (نه بعد از صف‌بندی).
                        $duplicate_message = HCI_Import::duplicate_reason($source_product_id, $source_sku !== '' ? $source_sku : null);
                        if ($duplicate_message !== null) {
                            $is_duplicate = true;
                            $status = HCI_DB::STATUS_DUPLICATE;
                            $status_message = $duplicate_message;
                        } elseif ($status === HCI_DB::STATUS_DUPLICATE) {
                            $status = null; // مانع قبلی برطرف شده
                            $status_message = '';
                        }
                    }
                    $is_blocked = in_array($status, array(HCI_DB::STATUS_QUEUED, HCI_DB::STATUS_PROCESSING), true);
                    $price_display = self::compute_price_display($entry);
                    // توضیح کوتاه برای نمایش: خط‌های دارای نام برند حذف و هشدار ساده برای کارمند.
                    $brand_now = HCI_Brand_Filter::filter(HCI_UI::clean_html((string) ($entry['short_description'] ?? '')));
                    $entry['short_description'] = $brand_now['html'];
                    $brand_lines = array_values(array_unique(array_merge(array_map('strval', (array) ($entry['brand_removed'] ?? array())), $brand_now['removed'])));

                    $entry_payload = array(
                        'name' => $entry['name'] ?? '',
                        'short_description' => $entry['short_description'] ?? '',
                        'featured_image' => $entry['featured_image'] ?? null,
                        'images' => $entry['images'] ?? array(),
                        'category_names' => $entry['category_names'] ?? array(),
                        'category_path' => $entry['category_path'] ?? array(),
                        'product_type' => $entry['product_type'] ?? 'simple',
                        'variations' => $entry['variations'] ?? array(),
                        'sku' => $source_sku !== '' ? $source_sku : null,
                        'price' => $entry['price'] ?? null,
                        'stock_quantity' => $entry['stock_quantity'] ?? null,
                        'stock_status' => $entry['stock_status'] ?? null,
                    );
                    ?>
                    <tr data-id="<?php echo esc_attr((string) $source_product_id); ?>" data-sku="<?php echo esc_attr($source_sku); ?>" data-entry="<?php echo esc_attr((string) wp_json_encode($entry_payload)); ?>">
                        <td data-label="ردیف"><?php echo esc_html(HCI_UI::number($row_number++)); ?></td>
                        <td data-label="عکس"><?php if (!empty($entry['featured_image'])) : ?><img src="<?php echo esc_url($entry['featured_image']); ?>" style="width:48px;height:48px;object-fit:cover"><?php endif; ?></td>
                        <td data-label="نام"><input type="text" class="hci-review-name" value="<?php echo esc_attr((string) ($entry['name'] ?? '')); ?>" style="width:100%"></td>
                        <td data-label="سلسله دسته‌بندی"><?php echo esc_html(implode(' > ', (array) ($entry['category_names'] ?? array()))); ?></td>
                        <td data-label="قیمت"<?php echo $price_display['title'] !== '' ? ' title="' . esc_attr($price_display['title']) . '"' : ''; ?>>
                            <?php echo esc_html($price_display['display']); ?>
                            <?php if ($price_display['is_range']) : ?><br><span style="font-size:10px;color:#5d5f70">(چند قیمتی — برای دیدن جزئیات، نشانگر را روی قیمت نگه دارید)</span><?php endif; ?>
                        </td>
                        <td><?php self::render_desc_field((string) ($entry['short_description'] ?? ''), '', 'hci-review-desc'); ?>
                            <?php if ($brand_lines) : ?>
                                <details class="hci-brand-note"><summary><?php echo HCI_UI::icon('warning'); ?>بخشی از توضیح حذف شد</summary>
                                    <ul><?php foreach ($brand_lines as $line) : ?><li><?php echo esc_html($line); ?></li><?php endforeach; ?></ul>
                                </details>
                            <?php endif; ?></td>
                        <td class="hci-status-cell" data-label="وضعیت" data-id="<?php echo esc_attr((string) $source_product_id); ?>">
                            <?php echo self::render_status_badge($status, $status_message); ?>
                        </td>
                        <td data-label="عملیات" class="hci-rtable__actions">
                            <?php if ($is_blocked) : ?>
                                <button type="button" class="button" disabled>در حال وارد شدن…</button>
                            <?php elseif ($is_duplicate) : ?>
                                <button type="button" class="button" disabled>قابل وارد کردن نیست</button>
                            <?php else : ?>
                                <button type="button" class="button hci-import-btn" data-id="<?php echo esc_attr((string) $source_product_id); ?>">
                                    <?php echo in_array($status, array(HCI_DB::STATUS_ERROR, HCI_DB::STATUS_PARTIAL), true) ? 'تلاش مجدد' : 'وارد کن'; ?>
                                </button>
                            <?php endif; ?>
                            <button type="button" class="button-link hci-remove-row" data-id="<?php echo esc_attr((string) $source_product_id); ?>" style="margin-right:8px;color:#ba1a1a"
                                <?php echo $is_blocked ? 'disabled title="این محصول در حال وارد شدن است؛ بعد از پایان کار می‌توانید آن را از لیست حذف کنید."' : 'title="فقط از این لیست برداشته می‌شود؛ به محصول شما آسیبی نمی‌زند."'; ?>>حذف از این لیست</button>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=heymode-client-importer-products')); ?>">بازگشت به محصولات</a></p>
        <?php self::render_editor_dialog(); ?>
        </div>
        <script>
        (function () {
            const queueNonce = <?php echo wp_json_encode(wp_create_nonce('hci_queue_import')); ?>;
            const pollNonce = <?php echo wp_json_encode(wp_create_nonce('hci_poll_import_status')); ?>;
            const importNextNonce = <?php echo wp_json_encode(wp_create_nonce('hci_import_next')); ?>;
            const ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
            const SELECTION_STORAGE_KEY = 'hci_selection_v1_' + <?php echo (int) get_current_user_id(); ?>;

            // به محض این‌که محصولی واقعاً به صف Import رفت، دیگر یک «انتخاب
            // باز» در صفحه محصولات نیست — همان‌جا از localStorage (که صفحه
            // محصولات هم از همین کلید می‌خواند) پاک می‌شود تا بعد از بازگشت
            // به گرید، دوباره به‌اشتباه تیک‌خورده/قابل Import دیده نشود.
            function removeFromLocalSelection(id) {
                try {
                    const raw = localStorage.getItem(SELECTION_STORAGE_KEY);
                    if (!raw) return;
                    const sel = JSON.parse(raw);
                    if (sel && Object.prototype.hasOwnProperty.call(sel, String(id))) {
                        delete sel[String(id)];
                        localStorage.setItem(SELECTION_STORAGE_KEY, JSON.stringify(sel));
                    }
                } catch (e) { /* localStorage در دسترس نیست — بی‌ضرر نادیده گرفته می‌شود */ }
            }

            const removeNonce = <?php echo wp_json_encode(wp_create_nonce('hci_remove_review_row')); ?>;

            // ردیفی که کامل وارد شده یا کارمند کنارش گذاشته، از جدول برداشته می‌شود.
            function removeRow(id) {
                const row = document.querySelector('tr[data-id="' + id + '"]');
                if (row) { row.remove(); }
                removeFromLocalSelection(id);
                if (!document.querySelector('tr[data-id]')) {
                    const table = document.querySelector('table.widefat');
                    if (table) {
                        const note = document.createElement('p');
                        note.textContent = 'چیزی برای بازبینی باقی نمانده.';
                        table.parentNode.replaceChild(note, table);
                    }
                }
            }

            document.querySelectorAll('.hci-remove-row').forEach(function (b) {
                b.addEventListener('click', function () {
                    if (b.disabled) return;
                    const id = b.getAttribute('data-id');
                    const body = new URLSearchParams();
                    body.set('action', 'hci_remove_review_row');
                    body.set('_ajax_nonce', removeNonce);
                    body.set('source_product_id', id);
                    fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            if (d && d.success) { removeRow(id); }
                            else { alert((d && d.data && d.data.message) ? d.data.message : 'حذف انجام نشد. دوباره تلاش کنید.'); }
                        })
                        .catch(function () { alert('ارتباط برقرار نشد. دوباره تلاش کنید.'); });
                });
            });

            const pendingIds = new Set();
            let totalQueued = 0;
            let doneCount = 0;
            let pollTimer = null;

            const statusLabels = {
                imported: { text: 'وارد شد ✓', color: '#006d3d' },
                duplicate: { text: 'تکراری ✕', color: '#ba1a1a' },
                error: { text: 'خطا ✕', color: '#ba1a1a' },
                partial: { text: 'ناقص ⚠', color: '#975900' },
                processing: { text: 'در حال وارد شدن…', color: '#5d5f70' },
                queued: { text: 'در صف…', color: '#5d5f70' }
            };

            function updateCounter() {
                const el = document.getElementById('hci-import-counter');
                if (el) el.textContent = totalQueued > 0 ? (doneCount + ' از ' + totalQueued) : '';
            }

            function setRowStatus(id, statusKey, message) {
                const cell = document.querySelector('.hci-status-cell[data-id="' + id + '"]');
                if (!cell) return;
                const info = statusLabels[statusKey] || { text: statusKey, color: '#5d5f70' };
                cell.innerHTML = '';
                const span = document.createElement('span');
                span.style.color = info.color;
                span.style.fontWeight = 'bold';
                span.textContent = info.text;
                if (message) { span.title = message; }
                cell.appendChild(span);
                if (message && statusKey !== 'imported') {
                    const note = document.createElement('div');
                    note.className = 'hci-status-msg';
                    note.style.cssText = 'font-size:11px;color:#444655;margin-top:2px;max-width:260px';
                    note.textContent = message;
                    cell.appendChild(note);
                }
            }

            function markQueuedUI(id) {
                setRowStatus(id, 'queued', '');
                const btn = document.querySelector('.hci-import-btn[data-id="' + id + '"]');
                if (btn) { btn.disabled = true; btn.textContent = 'در صف…'; }
            }

            function poll() {
                if (pendingIds.size === 0) {
                    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
                    return;
                }
                const body = new URLSearchParams();
                body.set('action', 'hci_poll_import_status');
                body.set('_ajax_nonce', pollNonce);
                body.set('source_product_ids', Array.from(pendingIds).join(','));
                fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        if (!d || !d.success) return;
                        const statuses = d.data.statuses || {};
                        Object.keys(statuses).forEach(function (id) {
                            const info = statuses[id];
                            const status = info.import_status;
                            if (status === 'processing') {
                                setRowStatus(id, 'processing', '');
                                return;
                            }
                            if (['imported', 'duplicate', 'error', 'partial'].indexOf(status) === -1) {
                                return;
                            }
                            setRowStatus(id, status, info.error_message || '');
                            const btn = document.querySelector('.hci-import-btn[data-id="' + id + '"]');
                            if (btn) {
                                if (status === 'error' || status === 'partial') {
                                    btn.disabled = false;
                                    btn.textContent = 'تلاش مجدد';
                                } else {
                                    btn.remove();
                                }
                            }
                            if (status === 'imported') { removeRow(id); }
                            if (pendingIds.has(id)) {
                                pendingIds.delete(id);
                                doneCount++;
                                updateCounter();
                            }
                        });
                    });
            }

            function startPolling() {
                if (pollTimer) return;
                pollTimer = setInterval(poll, 2000);
                poll();
            }

            // «کارگر سمت مرورگر»: به‌جای منتظرِ صرفِ WP-Cron/Action Scheduler
            // Loopback ماندن (که ممکن است تا بازدید بعدی سایت اصلاً اجرا
            // نشود)، همین‌جا JS پشت‌سرهم و تک‌به‌تک hci_import_next را صدا
            // می‌زند؛ هر بار دقیقاً یک محصول از صف پردازش و نتیجه‌اش بلافاصله
            // در همان ردیف نشان داده می‌شود. Action Scheduler به‌عنوان
            // پشتیبان (وقتی کاربر تب را می‌بندد) با همان Claim اتمیک می‌ماند
            // — یک ردیف هرگز دوبار پردازش نمی‌شود.
            let importWorkerRunning = false;
            let brandRemovedProducts = 0;
            function showBrandNote() {
                let el = document.getElementById('hci-brand-summary');
                if (!el) {
                    el = document.createElement('div');
                    el.id = 'hci-brand-summary';
                    el.className = 'hci-note hci-note--warn';
                    el.setAttribute('role', 'status');
                    const counter = document.getElementById('hci-import-counter');
                    counter.parentNode.parentNode.insertBefore(el, counter.parentNode.nextSibling);
                }
                el.textContent = 'از توضیح ' + new Intl.NumberFormat('fa-IR').format(brandRemovedProducts) + ' محصول، بخشی که نام هی‌مد داشت حذف شد.';
            }
            function runImportWorkerStep() {
                const body = new URLSearchParams();
                body.set('action', 'hci_import_next');
                body.set('_ajax_nonce', importNextNonce);
                fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        if (!d || !d.success || !d.data || d.data.done) {
                            importWorkerRunning = false;
                            return;
                        }
                        const id = String(d.data.source_product_id);
                        const status = d.data.import_status;
                        if (d.data.brand_removed > 0) { brandRemovedProducts++; showBrandNote(); }
                        setRowStatus(id, status, d.data.error_message || '');
                        const btn = document.querySelector('.hci-import-btn[data-id="' + id + '"]');
                        if (btn) {
                            if (status === 'error' || status === 'partial') {
                                btn.disabled = false;
                                btn.textContent = 'تلاش مجدد';
                            } else {
                                btn.remove();
                            }
                        }
                        if (status === 'imported') { removeRow(id); }
                        if (pendingIds.has(id)) {
                            pendingIds.delete(id);
                            doneCount++;
                            updateCounter();
                        }
                        runImportWorkerStep();
                    })
                    .catch(function () { importWorkerRunning = false; });
            }
            function startImportWorker() {
                if (importWorkerRunning) return;
                importWorkerRunning = true;
                runImportWorkerStep();
            }

            function buildEntry(row) {
                let entry = {};
                try { entry = JSON.parse(row.getAttribute('data-entry') || '{}'); } catch (e) { entry = {}; }
                const nameInput = row.querySelector('.hci-review-name');
                const descInput = row.querySelector('.hci-review-desc');
                entry.name = nameInput ? nameInput.value : entry.name;
                entry.short_description = descInput ? descInput.value : entry.short_description;
                return entry;
            }

            document.querySelectorAll('.hci-import-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    const row = btn.closest('tr');
                    const id = row.getAttribute('data-id');
                    btn.disabled = true;

                    const body = new URLSearchParams();
                    body.set('action', 'hci_queue_import');
                    body.set('_ajax_nonce', queueNonce);
                    body.set('source_product_id', id);
                    body.set('source_sku', row.getAttribute('data-sku') || '');
                    body.set('entry_json', JSON.stringify(buildEntry(row)));

                    fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            if (d && d.success) {
                                totalQueued++;
                                pendingIds.add(id);
                                markQueuedUI(id);
                                removeFromLocalSelection(id);
                                updateCounter();
                                startPolling();
                                startImportWorker();
                            } else {
                                btn.disabled = false;
                                alert((d && d.data && d.data.message) ? d.data.message : 'خطا در صف‌بندی.');
                            }
                        })
                        .catch(function () {
                            btn.disabled = false;
                            alert('خطا در ارتباط.');
                        });
                });
            });

            const batchBtn = document.getElementById('hci-import-batch');
            if (batchBtn) {
                batchBtn.addEventListener('click', function () {
                    const items = [];
                    const rows = [];
                    document.querySelectorAll('.hci-import-btn:not(:disabled)').forEach(function (btn) {
                        const row = btn.closest('tr');
                        items.push({
                            source_product_id: parseInt(row.getAttribute('data-id'), 10),
                            source_sku: row.getAttribute('data-sku') || '',
                            entry: buildEntry(row)
                        });
                        rows.push(row);
                    });
                    if (!items.length) { return; }
                    batchBtn.disabled = true;

                    const body = new URLSearchParams();
                    body.set('action', 'hci_queue_batch_import');
                    body.set('_ajax_nonce', queueNonce);
                    body.set('items', JSON.stringify(items));

                    fetch(ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() })
                        .then(function (r) { return r.json(); })
                        .then(function (d) {
                            batchBtn.disabled = false;
                            if (!d || !d.success) { alert('خطا در صف‌بندی دسته‌ای.'); return; }
                            const skippedIds = (d.data.skipped || []).map(function (s) { return String(s.source_product_id); });
                            rows.forEach(function (row) {
                                const id = row.getAttribute('data-id');
                                if (skippedIds.indexOf(id) === -1) {
                                    totalQueued++;
                                    pendingIds.add(id);
                                    markQueuedUI(id);
                                    removeFromLocalSelection(id);
                                } else {
                                    const btn = row.querySelector('.hci-import-btn');
                                    if (btn) { btn.disabled = false; }
                                }
                            });
                            updateCounter();
                            startPolling();
                            startImportWorker();
                        })
                        .catch(function () {
                            batchBtn.disabled = false;
                            alert('خطا در ارتباط.');
                        });
                });
            }
        })();
        </script>
        <?php
    }

    private static function render_status_badge(?string $status, string $message): string {
        $map = array(
            HCI_DB::STATUS_IMPORTED => array('وارد شد ✓', '#006d3d'),
            HCI_DB::STATUS_DUPLICATE => array('تکراری ✕', '#ba1a1a'),
            HCI_DB::STATUS_ERROR => array('خطا ✕', '#ba1a1a'),
            HCI_DB::STATUS_PARTIAL => array('ناقص ⚠', '#975900'),
            HCI_DB::STATUS_PROCESSING => array('در حال وارد شدن…', '#5d5f70'),
            HCI_DB::STATUS_QUEUED => array('در صف…', '#5d5f70'),
        );
        if ($status === null || !isset($map[$status])) {
            return '<span style="color:#5d5f70">آماده</span>';
        }
        [$label, $color] = $map[$status];
        $title = $message !== '' ? ' title="' . esc_attr($message) . '"' : '';
        // علت مشکل مستقیم در خود ردیف دیده شود (نه فقط با Hover).
        $visible = $message !== '' && $status !== HCI_DB::STATUS_IMPORTED
            ? '<div class="hci-status-msg" style="font-size:11px;color:#444655;margin-top:2px;max-width:260px">' . esc_html($message) . '</div>'
            : '';
        return '<span style="color:' . esc_attr($color) . ';font-weight:bold"' . $title . '>' . esc_html($label) . '</span>' . $visible;
    }
}
