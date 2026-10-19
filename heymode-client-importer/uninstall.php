<?php
/**
 * حذف افزونه از وردپرس.
 *
 * پاک می‌شود: همه‌ی تنظیمات و حافظه‌ی موقت افزونه (اتصال، قیمت‌گذاری، وضعیت بروزرسانی و گزارش، فهرست ذخیره‌شده، انتخاب‌ها)،
 * نشان «آموزش را ببینید» کاربران و کارهای زمان‌بندی‌شده‌ی افزونه.
 *
 * نمی‌ماند/پاک نمی‌شود (عمدی): محصولات واردشده در فروشگاه و جدول ردیابی ورودها (hci_product_map).
 * محصولات واردشده محصول‌های عادی فروشگاه شمایند و بی‌خبر پاک نمی‌شوند؛ اگر کسی آن‌ها را هم نمی‌خواهد، پیش از حذف افزونه
 * از تب «پاک‌سازی» گزینه‌ی «حذف برای همیشه» را می‌زند (در درس «پاک‌سازی چیست؟» هم نوشته شده).
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

// همه‌ی گزینه‌ها و حافظه‌های موقت با پیشوند hci_ (از جمله نام‌های قدیمی نسخه‌های پیشین).
$like_plain = $wpdb->esc_like('hci_') . '%';
$like_transient = $wpdb->esc_like('_transient_hci_') . '%';
$like_transient_timeout = $wpdb->esc_like('_transient_timeout_hci_') . '%';
$names = $wpdb->get_col($wpdb->prepare(
    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
    $like_plain,
    $like_transient,
    $like_transient_timeout
));
foreach ((array) $names as $name) {
    delete_option((string) $name);
}

// نشان «آموزش چهارقدمی را ببینید» که برای هر کاربر ذخیره شده بود.
delete_metadata('user', 0, 'hci_tour_dismissed', '', true);

// کارهای زمان‌بندی‌شده‌ی افزونه (ورود محصول، بروزرسانی روزانه/هفتگی، ارسال گزارش).
$hooks = array('hci_import_product', 'hci_daily_sync_run', 'hci_daily_sync_slot', 'hci_weekly_reconcile_slot', 'hci_send_report');
foreach ($hooks as $hook) {
    if (function_exists('as_unschedule_all_actions')) {
        as_unschedule_all_actions($hook);
    }
    wp_clear_scheduled_hook($hook);
}
