<?php
// حذف واقعی افزونه از وردپرس (اجرای uninstall.php) و بررسی آنچه می‌ماند
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
$before_products = count(wc_get_products(array('limit' => -1, 'status' => 'any', 'type' => array('simple', 'variable'))));
$before_rows = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'hci_product_map');
update_user_meta(get_current_user_id(), 'hci_tour_dismissed', '1');
set_transient('hci_products_cache', array(1), 600);
$before_opts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'hci\\_%' OR option_name LIKE '\\_transient\\_hci\\_%'");
deactivate_plugins('heymode-client-importer/heymode-client-importer.php');
$res = delete_plugins(array('heymode-client-importer/heymode-client-importer.php'));
$after_opts = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'hci\\_%' OR option_name LIKE '\\_transient\\_hci\\_%'");
echo 'DELETE_RESULT=' . json_encode($res === true ? true : (is_wp_error($res) ? $res->get_error_message() : $res)) . "\n";
echo "OPTIONS before=$before_opts after=$after_opts\n";
echo 'USER_META_LEFT=' . json_encode(get_user_meta(get_current_user_id(), 'hci_tour_dismissed', true)) . "\n";
$after_products = count(wc_get_products(array('limit' => -1, 'status' => 'any', 'type' => array('simple', 'variable'))));
$after_rows = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $wpdb->prefix . 'hci_product_map');
echo "PRODUCTS before=$before_products after=$after_products\n";
echo "TRACKING_ROWS before=$before_rows after=$after_rows\n";
echo 'PLUGIN_FILES_EXIST=' . json_encode(file_exists(WP_PLUGIN_DIR . '/heymode-client-importer/heymode-client-importer.php')) . "\n";
