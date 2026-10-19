<?php
// نسخه‌ی قدیمی مشتری (۰.۱۲.۱) روی مبدای جدید: فعال‌سازی، اتصال، ورود، بروزرسانی
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$act = activate_plugin('heymode-client-importer/heymode-client-importer.php');
echo 'ACTIVATE=' . (is_wp_error($act) ? $act->get_error_message() : 'ok') . ' CODE_VERSION=' . (defined('HCI_VERSION') ? HCI_VERSION : 'not-loaded-yet') . "\n";
if (!defined('HCI_VERSION')) { echo "RELOAD_NEEDED\n"; return; }
update_option('hci_conn_source_url', (string) ($_GET['origin']) . '/?rest_route=/hmw/v1', false);
update_option('hci_conn_key', (string) $_GET['key'], false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
HCI_DB::ensure_schema();
HCI_Pricing::save(0.0, 0.0, 'publish');
$list = HCI_Source_Client::get_all_products(true);
echo 'LIST_OK=' . json_encode($list['success']) . ' COUNT=' . count($list['items'] ?? array()) . "\n";
$build = new ReflectionMethod('HCI_Products', 'build_product_json_entry'); $build->setAccessible(true);
$queue = new ReflectionMethod('HCI_Import', 'queue_single'); $queue->setAccessible(true);
foreach (($list['items'] ?? array()) as $item) {
    $id = (int) $item['source_product_id'];
    if (!in_array($id, array(10, 20), true)) { continue; }
    $queue->invoke(null, $id, $item['sku'] ?? null, wp_json_encode($build->invoke(null, $item)));
    HCI_Import::process_import_action($id);
    $row = HCI_DB::get_map_row($id);
    echo "IMPORTED $id status={$row['import_status']} dest_sku={$row['dest_sku']}\n";
}
$s = HCI_Sync::run_daily_sync(true);
echo 'SYNC_OK=' . json_encode($s['success'] ?? null) . ' CHECKED=' . ($s['checked'] ?? '?') . "\n";
echo 'HAS_REPORT_CLASS=' . json_encode(class_exists('HCI_Report')) . "\n";
