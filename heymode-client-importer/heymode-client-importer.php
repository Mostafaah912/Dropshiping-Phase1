<?php
/**
 * Plugin Name: HeyMode Client Importer
 * Description: محصولات عمده‌ی هی‌مد را به فروشگاه شما می‌آورد و قیمت و موجودی‌شان را هر روز به‌روز نگه می‌دارد.
 * Version: 0.14.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC requires at least: 9.0
 * Author: HeyMode
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: heymode-client-importer
 */

defined('ABSPATH') || exit;

if (!defined('HCI_VERSION')) define('HCI_VERSION', '0.14.0');
if (!defined('HCI_FILE')) define('HCI_FILE', __FILE__);
// آدرس پایه‌ی هی‌مد. شکل ?rest_route= عمداً انتخاب شده چون مسیر /wp-json/ روی
// سرور هی‌مد در سطح وب‌سرور 404 می‌دهد (توضیح در README). ثابت HCI_SOURCE_URL در
// wp-config فقط برای تست/استیجینگ است و آدرس پیش‌فرض را کنار می‌زند.
if (!defined('HCI_DEFAULT_SOURCE_URL')) define('HCI_DEFAULT_SOURCE_URL', 'https://wholesale.heymode.ir/?rest_route=/hmw/v1');
if (!defined('HCI_DIR')) define('HCI_DIR', plugin_dir_path(__FILE__));
if (!defined('HCI_URL')) define('HCI_URL', plugin_dir_url(__FILE__));

require_once HCI_DIR . 'includes/class-hci-log.php';
require_once HCI_DIR . 'includes/class-hci-db.php';
require_once HCI_DIR . 'includes/class-hci-connection.php';
require_once HCI_DIR . 'includes/class-hci-source-client.php';
require_once HCI_DIR . 'includes/class-hci-pricing.php';
require_once HCI_DIR . 'includes/class-hci-brand-filter.php';
require_once HCI_DIR . 'includes/class-hci-manual.php';
require_once HCI_DIR . 'includes/class-hci-ui.php';
require_once HCI_DIR . 'includes/class-hci-illustrations.php';
require_once HCI_DIR . 'includes/class-hci-admin.php';
require_once HCI_DIR . 'includes/class-hci-products.php';
require_once HCI_DIR . 'includes/class-hci-import.php';
require_once HCI_DIR . 'includes/class-hci-sync.php';
require_once HCI_DIR . 'includes/class-hci-guide.php';
require_once HCI_DIR . 'includes/class-hci-report.php';
require_once HCI_DIR . 'includes/class-hci-notices.php';
require_once HCI_DIR . 'includes/class-hci-cli.php';

// اعلام سازگاری با جدول‌های جدید سفارش ووکامرس (HPOS)؛ گزارش فروش فقط با wc_get_orders کار می‌کند.
add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', HCI_FILE, true);
    }
});

register_activation_hook(HCI_FILE, array('HCI_Admin', 'activate'));
register_activation_hook(HCI_FILE, array('HCI_Connection', 'on_plugin_activation'));
register_deactivation_hook(HCI_FILE, array('HCI_Admin', 'deactivate'));

add_action('plugins_loaded', static function (): void {
    if (!HCI_Admin::requirements_met()) {
        add_action('admin_notices', array('HCI_Admin', 'requirements_notice'));
        return;
    }
    HCI_DB::ensure_schema();
    HCI_UI::init();
    HCI_Guide::init();
    HCI_Report::init();
    HCI_Notices::init();
    HCI_Admin::init();
    HCI_Connection::init();
    HCI_Products::init();
    HCI_Import::init();
    HCI_Manual::init();
    HCI_Sync::init();
});
