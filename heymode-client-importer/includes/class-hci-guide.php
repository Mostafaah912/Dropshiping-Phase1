<?php

defined('ABSPATH') || exit;

/**
 * زبانه‌ی «آموزش»: درس‌های ساده برای کارمند غیرفنی. متن هر درس از رفتار واقعی کد نوشته شده و هر جا عدد، ساعت یا
 * متنی در خودِ افزونه هست از همان‌جا خوانده می‌شود (HCI_Sync::DAILY_HOUR، HCI_Sync::RECONCILE_*، HCI_Connection::describe_status،
 * HCI_Pricing::explain، HCI_Manual::LABEL_*، HCI_Admin::reset_texts، …) تا آموزش قدیمی نماند.
 */
final class HCI_Guide {
    public const TOUR_META = 'hci_tour_dismissed';

    /** صفحه ⇒ لنگر درس مربوط. */
    private const SCREEN_LESSON = array(
        'connection' => 'lesson-connection',
        'pricing' => 'lesson-pricing',
        'sync' => 'lesson-update',
        'reset' => 'lesson-cleanup',
        'products' => 'lesson-find',
        'review' => 'lesson-review',
        'guide' => 'lesson-start',
    );

    public static function init(): void {
        add_action('admin_post_hci_dismiss_tour', array(__CLASS__, 'handle_dismiss_tour'));
    }

    public static function lesson_anchor(string $screen): string {
        return self::SCREEN_LESSON[$screen] ?? 'lesson-start';
    }

    public static function lesson_url(string $anchor): string {
        return HCI_UI::tab_url('guide') . '#' . $anchor;
    }

    /** لینک کوچک بالای هر صفحه. */
    public static function render_page_link(string $screen): void {
        if (!isset(self::SCREEN_LESSON[$screen]) || $screen === 'guide') {
            return;
        }
        echo '<p class="hci-guide-link"><a href="' . esc_url(self::lesson_url(self::SCREEN_LESSON[$screen])) . '">' . HCI_UI::icon('help') . 'برای راهنمایی، آموزش این بخش را ببینید</a></p>';
    }

    // ------------------------------------------------------------------ نوار «آموزش چهارقدمی»

    public static function tour_visible(): bool {
        return HCI_Connection::status() === HCI_Connection::STATUS_CONNECTED
            && (string) get_user_meta(get_current_user_id(), self::TOUR_META, true) !== '1';
    }

    public static function render_tour_bar(): void {
        if (!self::tour_visible()) {
            return;
        }
        echo '<div class="hci-tour" role="region" aria-label="آموزش"><p>برای شروع، آموزش چهارقدمی را ببینید.</p>';
        echo '<a class="hci-btn hci-btn--primary" href="' . esc_url(self::lesson_url('lesson-start')) . '">دیدن آموزش</a>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="hci_dismiss_tour">';
        wp_nonce_field('hci_dismiss_tour');
        echo '<button type="submit" class="hci-btn">بستن</button></form></div>';
    }

    /** نوار «آموزش چهارقدمی» برای همین کاربر دیگر نمی‌آید. */
    public static function dismiss_tour(int $user_id): void {
        update_user_meta($user_id, self::TOUR_META, '1');
    }

    public static function handle_dismiss_tour(): void {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Access denied.', 'heymode-client-importer'));
        }
        check_admin_referer('hci_dismiss_tour');
        self::dismiss_tour(get_current_user_id());
        $back = function_exists('wp_get_referer') ? wp_get_referer() : '';
        wp_safe_redirect($back ? (string) $back : HCI_UI::tab_url('connection'));
        exit;
    }

    // ------------------------------------------------------------------ درس‌ها

    private static function n(int $v): string {
        return HCI_UI::digits((string) $v);
    }

    /**
     * @return array<int,array{id:string,title:string,ill:string,purpose:string,steps:string[],notes:array<int,array{0:string,1:string}>,go:?array{0:string,1:string},extra:string}>
     */
    public static function lessons(): array {
        $daily = self::n(HCI_Sync::DAILY_HOUR);
        $recHour = self::n(HCI_Sync::RECONCILE_HOUR);
        $day = HCI_UI::weekday_name(HCI_Sync::RECONCILE_WEEKDAY);
        $dayPlural = HCI_UI::weekday_plural(HCI_Sync::RECONCILE_WEEKDAY);
        $cacheMin = self::n((int) (HCI_Source_Client::PRODUCTS_CACHE_TTL / MINUTE_IN_SECONDS));
        $perPage = self::n(HCI_Products::PER_PAGE);
        $selMin = self::n((int) (HCI_Products::SELECTION_TTL / MINUTE_IN_SECONDS));
        $url = array(
            'connection' => HCI_UI::tab_url('connection'),
            'pricing' => HCI_UI::tab_url('pricing'),
            'sync' => HCI_UI::tab_url('sync'),
            'reset' => HCI_UI::tab_url('reset'),
            'products' => admin_url('admin.php?page=heymode-client-importer-products'),
            'review' => admin_url('admin.php?page=heymode-client-importer-review'),
        );

        // ---- متن‌هایی که از خودِ افزونه گرفته می‌شوند
        $states = '';
        foreach (array(HCI_Connection::STATUS_CONNECTED, HCI_Connection::STATUS_NOT_ACTIVATED, HCI_Connection::STATUS_UNREACHABLE, HCI_Connection::STATUS_DISABLED) as $st) {
            $d = HCI_Connection::describe_status($st);
            [$chip, $kind] = HCI_UI::chip_for($st);
            $text = $d['headline'] . ($d['reason'] !== '' ? ' — ' . $d['reason'] : '');
            $states .= '<div class="hci-state"><span class="hci-chip hci-chip--' . esc_attr($kind) . '">' . esc_html($chip) . '</span><p class="hci-state__text">' . esc_html($text) . '</p></div>';
        }

        $ex = HCI_Pricing::explain(100000.0, 10000.0, 20.0);
        $example = '<div class="hci-example"><strong>مثال:</strong> قیمت محصول در هی‌مد ' . HCI_UI::number($ex['base']) . ' تومان است، مبلغ اضافه ' . HCI_UI::number($ex['fixed']) . ' تومان و درصد سود ' . self::n(20) . '.<ol>'
            . '<li><span>قیمت هی‌مد</span><span>' . HCI_UI::number($ex['base']) . ' تومان</span></li>'
            . '<li><span>با مبلغ اضافه (+ ' . HCI_UI::number($ex['fixed']) . ')</span><span>' . HCI_UI::number($ex['subtotal']) . ' تومان</span></li>'
            . '<li><span>با ' . self::n(20) . '٪ سود (+ ' . HCI_UI::number($ex['profit']) . ')</span><span>' . HCI_UI::number($ex['final']) . ' تومان</span></li></ol></div>';

        $pricingExtra = $example
            . '<ul class="hci-list"><li><strong>وضعیت محصول بعد از وارد شدن:</strong> «پیش‌نویس» یعنی محصول دیده نمی‌شود تا خودتان منتشرش کنید؛ «منتشر شده» یعنی فوراً در فروشگاه دیده می‌شود.</li>'
            . '<li><strong>دسته‌بندی‌های هی‌مد در فروشگاه من ساخته شود:</strong> اگر خاموش باشد، محصولات در دسته‌ی «دسته‌بندی نشده» می‌روند.</li>'
            . '<li><strong>اگر خودم قیمت یا موجودی محصولی را تغییر دادم:</strong> دو انتخاب دارید. «' . esc_html(HCI_Manual::LABEL_OVERWRITE) . '» (این از قبل فعال است)، یا «' . esc_html(HCI_Manual::LABEL_KEEP) . '». درس «محصولاتی که خودم تغییر داده‌ام» را ببینید.</li></ul>';

        $statuses = array(
            array('آماده', 'هنوز وارد نشده است.'),
            array('در صف…', 'نوبتش نرسیده و منتظر است.'),
            array('در حال وارد شدن…', 'همین الان در حال ساخته شدن است. اگر صفحه را ببندید، ورود در پس‌زمینه ادامه پیدا می‌کند.'),
            array('وارد شد ✓', 'کامل ساخته شد و از فهرست بازبینی می‌رود.'),
            array('ناقص ⚠', 'یک چیزی کم بود (مثلاً عکس یا بعضی رنگ‌ها و سایزها). دلیلش زیر همان کلمه نوشته شده.'),
            array('خطا ✕', 'ورود انجام نشد. دلیلش زیر همان کلمه نوشته شده.'),
            array('تکراری ✕', 'این محصول یا کدی که دارد از قبل در فروشگاه شما هست. دکمه‌اش می‌شود «قابل وارد کردن نیست».'),
        );
        $statusHtml = '';
        foreach ($statuses as [$label, $meaning]) {
            $statusHtml .= '<div class="hci-state"><strong>' . esc_html($label) . '</strong><p class="hci-state__text">' . esc_html($meaning) . '</p></div>';
        }

        $updateExtra = '<ul class="hci-list">'
            . '<li><strong>«بروزرسانی همین الان»</strong> چیزهایی را می‌گیرد که از آخرین بروزرسانی موفق در هی‌مد عوض شده است. زود تمام می‌شود.</li>'
            . '<li><strong>«بررسی کامل»</strong> (داخل «بیشتر بدانید») قیمت و موجودی همه‌ی محصولات واردشده را یک‌بار دیگر با هی‌مد مقایسه می‌کند. چند دقیقه طول می‌کشد؛ صفحه را نبندید. خودکار هم هر هفته ' . esc_html($dayPlural) . ' ساعت ' . $recHour . ' انجام می‌شود.</li>'
            . '<li>اگر محصولی در هی‌مد تمام شود یا حذف شود، در سایت شما «ناموجود» می‌شود و پاک نمی‌شود.</li>'
            . '<li>اگر بروزرسانی انجام نشود، چند دقیقه بعد خودش دوباره تلاش می‌کند و تا آن موقع چیزی در فروشگاه شما عوض نمی‌شود.</li>'
            . '<li>کاشی‌های «در آخرین بروزرسانی چه شد؟»: محصول از هی‌مد در فروشگاه شما، مورد بررسی شد، قیمت تغییر کرد، موجودی تغییر کرد، ناموجود شد، مشکل داشت، و (در حالت «به حال خودش بگذار») محصول رد شد چون خودتان تغییرش داده‌اید.</li></ul>';

        $manualExtra = '<ul class="hci-list">'
            . '<li><strong>«تغییر دستی» حساب می‌شود:</strong> عوض کردن قیمت (یا قیمت تخفیفی) یا موجودی (تعداد یا وضعیت) یک محصول واردشده، در صفحه‌ی ویرایش ووکامرس، ویرایش سریع، ویرایش گروهی یا با برنامه‌های دیگر.</li>'
            . '<li><strong>حساب نمی‌شود:</strong> کم شدن موجودی بعد از فروش، و تغییرهایی که خودِ افزونه می‌دهد. پس محصول پرفروش قفل نمی‌شود.</li>'
            . '<li><strong>مثال:</strong> قیمت محصول الف و موجودی محصول ب را خودتان عوض کرده‌اید. فقط الف را برمی‌گردانید. الف طبق هی‌مد و فرمول می‌شود و ب همان‌طور که شما گذاشته‌اید می‌ماند.</li>'
            . '<li>اگر گزینه‌ی پیش‌فرض را نگه دارید، هر تغییر شما در بروزرسانی بعدی برمی‌گردد.</li></ul>';

        $reset = HCI_Admin::reset_texts();
        $list = static fn (array $items): string => '<ul class="hci-list"><li>' . implode('</li><li>', array_map('esc_html', $items)) . '</li></ul>';
        $cleanupExtra = '<div class="hci-example"><strong>شروع دوباره (بی‌خطر)</strong><p>چه چیزی پاک می‌شود:</p>' . $list($reset['clears'])
            . '<p>چه چیزی دست نمی‌خورد:</p>' . $list($reset['stays']) . '<p><strong>نتیجه‌اش:</strong> ' . esc_html($reset['result']) . '</p></div>'
            . '<div class="hci-example"><strong>حذف محصولاتی که از هی‌مد وارد شده‌اند</strong><p>' . esc_html($reset['delete']) . '</p>'
            . '<p>دکمه‌اش تا وقتی کلمه‌ی «' . esc_html(HCI_Admin::DELETE_CONFIRM_WORD) . '» را ننویسید غیرفعال است. تعداد محصولات را بالای همان کارت می‌نویسد.</p></div>';

        $faq = array(
            array('اتصال برقرار نمی‌شود', 'تب «اتصال» را باز کنید و «بررسی دوباره» را بزنید. اگر نوشته «هنوز فعال نشده»، از هی‌مد بخواهید سایت شما را فعال کند. اگر نوشته «توسط هی‌مد قطع شده»، فقط هی‌مد می‌تواند دوباره وصلش کند.', $url['connection'], 'رفتن به اتصال'),
            array('محصول «ناقص» ماند', 'زیر کلمه‌ی «ناقص» دلیلش نوشته شده. «تلاش مجدد» را بزنید. محصول رنگ‌وسایزدار اگر کامل ساخته نشود، از فروشگاه برداشته می‌شود و فقط ردیفش می‌ماند. اگر نوشته «قیمت بعضی تنوع‌ها در هی‌مد مشخص نیست»، صبر کنید هی‌مد قیمت را بگذارد.', $url['review'], 'رفتن به بازبینی'),
            array('قیمت بروز نشد', 'اول در تب «بروزرسانی» ببینید اتصال برقرار است و «بروزرسانی همین الان» را بزنید. اگر خودتان قیمت آن محصول را عوض کرده‌اید و گزینه‌ی «به حال خودش بگذار» روشن است، بروزرسانی نمی‌شود. محصولی که با «شروع دوباره» فراموش شده هم بروز نمی‌شود.', $url['sync'], 'رفتن به بروزرسانی'),
            array('محصولی پاک شد یا ناموجود شد', 'اگر خودتان محصول را از ووکامرس پاک کنید، هی‌مد دیگر دنبالش نیست و می‌توانید دوباره واردش کنید. اگر محصول در هی‌مد تمام شده یا حذف شده، در سایت شما فقط «ناموجود» می‌شود و پاک نمی‌شود.', $url['sync'], 'رفتن به بروزرسانی'),
            array('محصولم در هی‌مد تمام شده ولی در سایت من موجود است', 'احتمالاً قیمت یا موجودی آن را خودتان عوض کرده‌اید و گزینه‌ی «به حال خودش بگذار» روشن است. در تب «بروزرسانی» کارت «محصولاتی که خودتان تغییر داده‌اید» را باز کنید. اگر کنارش «در هی‌مد دیگر موجود نیست» نوشته، همین است. برش گردانید تا ناموجود شود.', HCI_UI::tab_url('sync') . '#hci-manual-list', 'رفتن به فهرست'),
            array('توضیح محصول بخشی را از دست داد', 'نام هی‌مد در توضیح محصولات فروشگاه شما نمی‌آید؛ خطی که این نام را داشته باشد برداشته می‌شود. در بازبینی، روی نشان زرد «بخشی از توضیح حذف شد» بزنید تا خط‌های حذف‌شده را ببینید.', $url['review'], 'رفتن به بازبینی'),
        );
        $faqHtml = '<div class="hci-faq">';
        foreach ($faq as [$q, $a, $href, $label]) {
            $faqHtml .= '<details><summary>' . esc_html($q) . '</summary><div><p>' . esc_html($a) . '</p><a href="' . esc_url($href) . '">' . esc_html($label) . '</a></div></details>';
        }
        $faqHtml .= '</div>';

        $words = array(
            'واردشده' => 'محصولی که از هی‌مد به فروشگاه شما آمده و هی‌مد دنبالش است.',
            'ناقص' => 'محصولی که ورودش کامل نشد؛ دلیلش کنار آن نوشته شده.',
            'ناموجود' => 'محصولی که در فروشگاه شما قابل خرید نیست چون تمام شده.',
            'بروزرسانی' => 'یکی کردن قیمت و موجودی محصولات شما با هی‌مد.',
            'بررسی کامل' => 'بروزرسانیِ همه‌ی محصولات واردشده با هم، نه فقط چیزهایی که تازه عوض شده.',
            'تغییر دستی' => 'قیمت یا موجودی محصولی که خودتان در ووکامرس عوض کرده‌اید.',
            'محصول متغیر' => 'محصولی که رنگ یا اندازه‌های مختلف دارد؛ هر ترکیب یک قیمت و موجودی دارد.',
            'تنوع' => 'یک رنگ یا یک اندازه‌ی مشخص از محصول متغیر.',
            'توضیح کوتاه' => 'چند خطی که بالای صفحه‌ی محصول در فروشگاه می‌آید.',
            'پیش‌نویس' => 'محصولی که ساخته شده ولی هنوز برای مشتری‌ها دیده نمی‌شود.',
            'دسته‌بندی' => 'گروهی که محصول در آن قرار می‌گیرد؛ مثلاً «تینت لب».',
            'اتصال' => 'ارتباط فروشگاه شما با هی‌مد. بدون آن هیچ محصولی نمی‌آید.',
        );
        $wordsHtml = '<dl class="hci-words">';
        foreach ($words as $w => $m) {
            $wordsHtml .= '<div><dt>' . esc_html($w) . '</dt><dd>' . esc_html($m) . '</dd></div>';
        }
        $wordsHtml .= '</dl>';

        return array(
            array('id' => 'lesson-start', 'title' => 'از کجا شروع کنم؟', 'ill' => 'start',
                'purpose' => 'این افزونه محصولات هی‌مد را به فروشگاه شما می‌آورد. بعد قیمت و موجودی آن‌ها را هر روز بروز نگه می‌دارد.',
                'steps' => array('اتصال: ببینید افزونه به هی‌مد وصل است.', 'قیمت‌گذاری: بگویید قیمت فروش چطور حساب شود.', 'انتخاب و ورود: محصول‌ها را انتخاب کنید و به فروشگاهتان بیاورید.', 'بروزرسانی خودکار: بعد از آن لازم نیست کاری کنید.'),
                'notes' => array(array('تب‌های «اتصال»، «قیمت‌گذاری»، «بروزرسانی»، «پاک‌سازی» و «آموزش» بالای همین صفحه‌اند. «محصولات» را از منوی کناریِ وردپرس، زیر «هی‌مد» باز کنید.', '')),
                'go' => array('رفتن به این صفحه', $url['connection']), 'extra' => ''),
            array('id' => 'lesson-connection', 'title' => 'اتصال به هی‌مد یعنی چه؟', 'ill' => 'connection',
                'purpose' => 'اتصال یعنی فروشگاه شما و هی‌مد همدیگر را می‌شناسند. بدون اتصال هیچ محصولی نمی‌آید و چیزی بروز نمی‌شود.',
                'steps' => array('تب «اتصال» را باز کنید.', 'بخوانید چه نوشته؛ یکی از این چهار حالت است.', 'اگر وصل نبود، «بررسی دوباره» را بزنید.', 'اگر باز هم وصل نشد، همان کاری را که نوشته انجام دهید.'),
                'notes' => array(array('افزونه آدرس یا کلیدی از شما نمی‌خواهد؛ خودش وصل می‌شود. وقتی صفحه‌ی اتصال را باز می‌کنید و وصل نیست، خودش هم دوباره تلاش می‌کند.', ''), array('اگر اتصال از طرف هی‌مد قطع شده باشد، هیچ‌چیز در فروشگاه شما عوض نمی‌شود.', 'warn')),
                'go' => array('رفتن به این صفحه', $url['connection']), 'extra' => $states . '<p class="hci-state__privacy" data-hci-privacy>' . HCI_UI::icon('info') . esc_html(HCI_Report::PRIVACY_NOTE) . '</p>'),
            array('id' => 'lesson-pricing', 'title' => 'قیمت فروش چطور حساب می‌شود؟', 'ill' => 'pricing',
                'purpose' => 'شما قیمت محصول را خودتان نمی‌نویسید. افزونه از قیمت هی‌مد شروع می‌کند، مبلغ اضافه را اضافه می‌کند و بعد درصد سود را روی آن می‌گذارد.',
                'steps' => array('تب «قیمت‌گذاری» را باز کنید.', '«مبلغ اضافه» را بنویسید؛ مثلاً هزینه‌ی بسته‌بندی. اگر نمی‌خواهید، ۰.', '«درصد سود» را بنویسید.', 'سمت چپ ببینید قیمت فروش چطور می‌شود.', '«ذخیره تنظیمات» را بزنید.'),
                'notes' => array(array('قیمت به نزدیک‌ترین تومان گرد می‌شود.', ''), array('محصولی که ناقص وارد شود، در هر حالت منتشر نمی‌شود.', '')),
                'go' => array('رفتن به این صفحه', $url['pricing']), 'extra' => $pricingExtra),
            array('id' => 'lesson-find', 'title' => 'محصولی را چطور پیدا کنم؟', 'ill' => 'find',
                'purpose' => 'صفحه‌ی «محصولات» فهرست محصولات هی‌مد است. هر محصول یک کارت دارد.',
                'steps' => array('از منوی «هی‌مد»، «محصولات» را باز کنید.', 'در کادر جستجو بخشی از نام محصول را بنویسید.', 'دسته، وضعیت انبار و ترتیب را انتخاب کنید؛ اگر خواستید «فقط واردنشده‌ها» را تیک بزنید.', 'روی گوشی این‌ها پشت دکمه‌ی «فیلترها» هستند. «اعمال فیلتر» را بزنید.', 'بالای کارت‌ها می‌نویسد چند محصول پیدا شد.'),
                'notes' => array(array('«دریافت دوباره از هی‌مد» فهرست را تازه می‌کند. برای تند باز شدن صفحه، فهرست تا ' . $cacheMin . ' دقیقه در سایت شما نگه داشته می‌شود. اگر محصول تازه‌ای در هی‌مد آمده، این دکمه را بزنید.', ''), array('در هر صفحه ' . $perPage . ' کارت می‌آید. کارتی که «قبلاً ثبت شده» یا «در حال وارد شدن» دارد انتخاب نمی‌شود.', '')),
                'go' => array('رفتن به این صفحه', $url['products']), 'extra' => ''),
            array('id' => 'lesson-select', 'title' => 'محصول را چطور انتخاب کنم؟', 'ill' => 'select',
                'purpose' => 'انتخاب یعنی می‌گویید این محصول‌ها را می‌خواهم. هنوز چیزی وارد فروشگاه شما نمی‌شود.',
                'steps' => array('روی کارت‌های دلخواه «انتخاب» را تیک بزنید.', 'برای همه‌ی کارت‌های همین صفحه، «انتخاب همه در این صفحه» را تیک بزنید.', 'پایین صفحه نوار می‌آید و می‌نویسد مثلاً «۳ محصول انتخاب شده».', 'می‌خواهید از نو شروع کنید؟ «پاک کردن انتخاب‌ها» را بزنید.', 'آماده بودید «مرحله بعد» را بزنید.'),
                'notes' => array(array('انتخاب‌های شما در همین مرورگر می‌ماند. می‌توانید صفحه را عوض کنید و از صفحه‌های دیگر هم انتخاب کنید.', ''), array('بعد از «مرحله بعد»، فهرست بازبینی ' . $selMin . ' دقیقه نگه داشته می‌شود. اگر خالی بود، دوباره «مرحله بعد» را بزنید.', '')),
                'go' => array('رفتن به این صفحه', $url['products']), 'extra' => ''),
            array('id' => 'lesson-review', 'title' => 'بازبینی قبل از ورود یعنی چه؟', 'ill' => 'review',
                'purpose' => 'اینجا فهرست محصولاتی است که انتخاب کرده‌اید. قبل از ورود می‌توانید نام و توضیح هر کدام را درست کنید.',
                'steps' => array('بعد از «مرحله بعد»، صفحه‌ی «بازبینی و وارد کردن» باز می‌شود.', 'نام محصول را در کادرش عوض کنید.', '«ویرایش توضیح» را بزنید و در پنجره‌ی باز شده بنویسید.', 'بین «دیداری» (متن همان‌طور که دیده می‌شود) و «کد» (برای کسانی که قالب‌بندی را می‌شناسند) جابه‌جا شوید.', '«ذخیره» را بزنید.'),
                'notes' => array(array('قیمت اینجا فقط نشان داده می‌شود (قیمت فروش در سایت شما). برای عوض کردنش به «قیمت‌گذاری» بروید.', ''), array('نام هی‌مد در توضیح محصولات شما نمی‌آید. اگر «بخشی از توضیح حذف شد» دیدید، یعنی خطی که این نام را داشت برداشته شده. روی نشان بزنید تا خط حذف‌شده را ببینید.', '')),
                'go' => array('رفتن به این صفحه', $url['review']), 'extra' => ''),
            array('id' => 'lesson-import', 'title' => 'ورود محصول چطور انجام می‌شود؟', 'ill' => 'import',
                'purpose' => 'ورود یعنی محصول با عکس و دسته‌بندی‌اش در فروشگاه شما ساخته می‌شود. وضعیتش بعد از ورود همان است که در «قیمت‌گذاری» انتخاب کرده‌اید: پیش‌نویس یا منتشر شده.',
                'steps' => array('برای یک محصول «وارد کن» و برای همه «وارد کردن همه» را بزنید.', 'بالای جدول می‌نویسد مثلاً «۲ از ۵»، یعنی از پنج محصول دوتا تمام شده.', 'وضعیت هر ردیف را ببینید.', 'ردیف‌هایی که «وارد شد» دارند از فهرست می‌روند.', 'اگر «ناقص» یا «خطا» بود، «تلاش مجدد» را بزنید.'),
                'notes' => array(array('محصول رنگ‌وسایزدار (محصول متغیر) باید با همه‌ی رنگ‌ها و اندازه‌هایش کامل وارد شود یا اصلاً وارد نشود. افزونه دو بار خودش تلاش می‌کند. اگر نشد، محصول نصفه در فروشگاه نمی‌ماند؛ ردیفش «ناقص» می‌ماند و می‌توانید «تلاش مجدد» بزنید.', 'warn'), array('«حذف از این لیست» فقط ردیف را از فهرست بازبینی برمی‌دارد و محصولی را پاک نمی‌کند. کادر «ترمیم تنوع‌ها» برای محصولات قدیمی است که رنگ و سایزشان ناقص مانده.', '')),
                'go' => array('رفتن به این صفحه', $url['review']), 'extra' => $statusHtml),
            array('id' => 'lesson-sell', 'title' => '«بفروشش» چیست؟', 'ill' => 'sell',
                'purpose' => 'روی هر کارت محصول دکمه‌ی «بفروشش» هست. با آن محصول را قبل از انتخاب آماده می‌کنید.',
                'steps' => array('روی «بفروشش» بزنید تا پنجره باز شود.', 'نام و توضیح را عوض کنید.', 'عکس‌هایی را که نمی‌خواهید با × بردارید و عکس اصلی را انتخاب کنید.', 'دسته‌بندی، قیمت در هی‌مد، موجودی و (برای محصول رنگ‌وسایزدار) جدول تنوع‌ها را ببینید.', '«اضافه» را بزنید.'),
                'notes' => array(array('«اضافه» محصول را با تغییرهای شما به فهرست انتخاب‌ها می‌برد و تیکش را می‌زند. هنوز وارد فروشگاه نشده است.', ''), array('«بستن» بدون هیچ تغییری پنجره را می‌بندد.', '')),
                'go' => array('رفتن به این صفحه', $url['products']), 'extra' => ''),
            array('id' => 'lesson-update', 'title' => 'بروزرسانی خودکار چطور کار می‌کند؟', 'ill' => 'update',
                'purpose' => 'هر روز صبح ساعت ' . $daily . ' (به وقت تهران) قیمت و موجودی محصولاتی که از هی‌مد آورده‌اید با هی‌مد یکی می‌شود. نام، عکس و توضیح محصول هرگز تغییر نمی‌کند.',
                'steps' => array('تب «بروزرسانی» را باز کنید.', 'کارت بالا می‌گوید همه‌چیز به‌روز است یا نه، و آخرین و بعدی کی است.', 'برای بروزرسانی سریع «بروزرسانی همین الان» را بزنید.', 'برای مقایسه‌ی همه‌ی محصولات «بررسی کامل» را بزنید.', '«در آخرین بروزرسانی چه شد؟» را بخوانید.'),
                'notes' => array(array('با تنظیم پیش‌فرض، اگر قیمت محصولی را خودتان عوض کنید در بروزرسانی بعدی دوباره طبق فرمول می‌شود.', 'warn'), array('اگر اتصال از طرف هی‌مد قطع باشد، هیچ‌چیز بروز نمی‌شود.', '')),
                'go' => array('رفتن به این صفحه', $url['sync']), 'extra' => $updateExtra),
            array('id' => 'lesson-manual', 'title' => 'محصولاتی که خودم تغییر داده‌ام', 'ill' => 'manual',
                'purpose' => 'اگر قیمت یا موجودی محصولی را خودتان عوض کنید، افزونه آن را «تغییر دستی» حساب می‌کند. با انتخاب دوم در «قیمت‌گذاری»، چنین محصولی بروزرسانی نمی‌شود.',
                'steps' => array('در «قیمت‌گذاری» گزینه‌ی «' . HCI_Manual::LABEL_KEEP . '» را انتخاب و ذخیره کنید.', 'در تب «بروزرسانی»، کارت «محصولاتی که خودتان تغییر داده‌اید» را ببینید.', 'محصولی را که می‌خواهید دوباره خودکار شود تیک بزنید.', '«برگرداندن انتخاب‌شده‌ها به بروزرسانی خودکار» را بزنید؛ همان لحظه بروز می‌شود.', 'برای همه‌ی محصولات «برگرداندن همه» را بزنید.'),
                'notes' => array(array(HCI_Manual::WARN_KEEP, 'warn')),
                'go' => array('رفتن به این صفحه', $url['pricing']), 'extra' => $manualExtra),
            array('id' => 'lesson-cleanup', 'title' => 'پاک‌سازی چیست؟', 'ill' => 'cleanup',
                'purpose' => 'پاک‌سازی دو کار جدا دارد. یکی بی‌خطر است و یکی محصولات را برای همیشه پاک می‌کند.',
                'steps' => array('تب «پاک‌سازی» را باز کنید.', 'متن کارت اول، «شروع دوباره (بی‌خطر)»، را بخوانید.', 'برای حذف محصولات، شمارشی را که بالای کارت قرمز نوشته ببینید: «در حال حاضر … محصول از هی‌مد در فروشگاه شما هست».', 'کلمه‌ی «' . HCI_Admin::DELETE_CONFIRM_WORD . '» را بنویسید تا دکمه روشن شود.', '«حذف برای همیشه» را بزنید.'),
                'notes' => array(array('حذف محصولات برگشت ندارد. محصولات همراه با عکس‌هایشان پاک می‌شوند و محصولات دیگر فروشگاه شما دست نمی‌خورد.', 'warn'), array('قبل از «شروع دوباره» بدانید: بعد از آن قیمت و موجودی محصولات قبلی دیگر خودکار بروز نمی‌شود. حذف خودِ افزونه از وردپرس هم محصولات را پاک نمی‌کند؛ فقط تنظیمات افزونه پاک می‌شود.', '')),
                'go' => array('رفتن به این صفحه', $url['reset']), 'extra' => $cleanupExtra),
            array('id' => 'lesson-help', 'title' => 'مشکلی پیش آمد، چه کنم؟', 'ill' => 'help',
                'purpose' => 'بیشتر مشکل‌ها راه‌حل ساده دارند. سؤال خودتان را پیدا کنید.',
                'steps' => array('سؤال مناسب را باز کنید.', 'جواب را بخوانید.', 'روی لینک زیرش بزنید تا به همان جا بروید.'),
                'notes' => array(), 'go' => null, 'extra' => $faqHtml),
            array('id' => 'lesson-words', 'title' => 'معنی کلمه‌ها', 'ill' => 'words',
                'purpose' => 'این کلمه‌ها را در صفحه‌های افزونه می‌بینید. هرکدام یعنی این:',
                'steps' => array(), 'notes' => array(), 'go' => null, 'extra' => $wordsHtml),
        );
    }

    // ------------------------------------------------------------------ نمایش

    private static function path_steps(): array {
        return array(
            array('اتصال', 'ببینید به هی‌مد وصل هستید.', 'lesson-connection', 'link'),
            array('قیمت‌گذاری', 'بگویید قیمت فروش چطور حساب شود.', 'lesson-pricing', 'calculate'),
            array('انتخاب و ورود', 'محصول‌ها را انتخاب و وارد کنید.', 'lesson-find', 'find_in_page'),
            array('بروزرسانی خودکار', 'قیمت و موجودی هر روز بروز می‌شود.', 'lesson-update', 'sync'),
        );
    }

    public static function render_page(): void {
        $lessons = self::lessons();
        HCI_UI::page_open('آموزش', 'هر قسمت را کوتاه و ساده توضیح داده‌ایم. از بالا شروع کنید یا مستقیم بروید سراغ چیزی که می‌خواهید.', 'guide');
        ?>
        <ol class="hci-path" aria-label="مسیر چهارقدمی">
            <?php foreach (self::path_steps() as $i => [$title, $text, $anchor, $icon]) : ?>
                <li class="hci-path__item"><a href="#<?php echo esc_attr($anchor); ?>">
                    <?php echo HCI_UI::icon($icon); ?>
                    <span class="hci-path__num"><?php echo esc_html(self::n($i + 1)); ?></span>
                    <span class="hci-path__title"><?php echo esc_html($title); ?></span>
                    <span class="hci-path__text"><?php echo esc_html($text); ?></span>
                </a></li>
            <?php endforeach; ?>
        </ol>
        <nav aria-label="فهرست درس‌ها"><ul class="hci-toc">
            <?php foreach ($lessons as $i => $l) : ?>
                <li><a href="#<?php echo esc_attr($l['id']); ?>"><?php echo esc_html(self::n($i + 1) . '. ' . $l['title']); ?></a></li>
            <?php endforeach; ?>
        </ul></nav>
        <?php foreach ($lessons as $i => $l) : ?>
            <details class="hci-lesson" id="<?php echo esc_attr($l['id']); ?>"<?php echo $i === 0 ? ' open' : ''; ?>>
                <summary><span class="hci-lesson__no"><?php echo esc_html(self::n($i + 1)); ?></span><?php echo esc_html($l['title']); ?><?php echo HCI_UI::icon('expand_more'); ?></summary>
                <div class="hci-lesson__body">
                    <div class="hci-lesson__art"><?php echo HCI_Illustrations::render($l['ill']); ?></div>
                    <h3 class="hci-lesson__h">این قسمت برای چیست؟</h3>
                    <p><?php echo esc_html($l['purpose']); ?></p>
                    <?php if ($l['steps']) : ?>
                        <h3 class="hci-lesson__h">چطور انجامش بدهم؟</h3>
                        <ol class="hci-lesson__steps"><?php foreach ($l['steps'] as $step) : ?><li><span><?php echo esc_html($step); ?></span></li><?php endforeach; ?></ol>
                    <?php endif; ?>
                    <?php if ($l['extra'] !== '') : ?><div class="hci-lesson__extra"><?php echo $l['extra']; // phpcs:ignore WordPress.Security.EscapeOutput -- همه‌ی بخش‌ها هنگام ساخت escape شده‌اند ?></div><?php endif; ?>
                    <?php foreach ($l['notes'] as $j => [$note, $kind]) : ?>
                        <?php if ($j === 0) : ?><h3 class="hci-lesson__h">یادتان باشد</h3><?php endif; ?>
                        <div class="hci-note hci-note--<?php echo $kind === 'warn' ? 'warn' : 'info'; ?> hci-lesson__tip" role="note"><?php echo HCI_UI::icon($kind === 'warn' ? 'warning' : 'info'); ?><p><?php echo esc_html($note); ?></p></div>
                    <?php endforeach; ?>
                    <?php if ($l['go']) : ?><p class="hci-lesson__go"><a class="hci-btn hci-btn--primary" href="<?php echo esc_url($l['go'][1]); ?>"><?php echo esc_html($l['go'][0]); ?></a></p><?php endif; ?>
                </div>
            </details>
        <?php endforeach;
        HCI_UI::page_close();
    }
}
