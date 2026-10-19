<?php
// عکس از وضعیت: افزونه‌ی فعال، تنظیمات، ردیف‌های ردیابی و محصولات؛ برای مقایسه بین نسخه‌ها
global $wpdb;
$snap = array();
$snap['version'] = defined('HCI_VERSION') ? HCI_VERSION : '?';
foreach (array('hci_conn_source_url', 'hci_conn_key', 'hci_price_fixed_amount', 'hci_price_percent', 'hci_default_post_status') as $o) { $snap['opt'][$o] = get_option($o); }
$snap['db_version'] = get_option('hci_db_version');
$snap['map'] = $wpdb->get_results('SELECT source_product_id, source_variation_id, dest_product_id, dest_variation_id, dest_sku, import_status FROM ' . HCI_DB::product_map_table() . ' ORDER BY id', ARRAY_A);
$prods = array();
foreach (wc_get_products(array('limit' => -1, 'type' => array('simple', 'variable', 'variation'), 'status' => 'any')) as $p) { $prods[$p->get_id()] = array($p->get_type(), $p->get_sku(), $p->get_regular_price(), $p->get_name()); }
ksort($prods); $snap['products'] = $prods;
$snap['plugin_active'] = is_plugin_active('heymode-client-importer/heymode-client-importer.php');
if (!empty($_GET['pages'])) {
    ob_start(); $_GET['page'] = 'heymode-client-importer'; $_GET['tab'] = 'connection'; HCI_Admin::render_page(); $c = ob_get_clean();
    $snap['connection_page_ok'] = strpos($c, 'hci-app') !== false;
    ob_start(); $_GET['tab'] = 'pricing'; HCI_Admin::render_page(); $pr = ob_get_clean();
    $snap['pricing_page_shows_saved_values'] = strpos($pr, 'value="7000"') !== false && strpos($pr, 'value="12"') !== false;
    ob_start(); HCI_Sync::render_page(); $s = ob_get_clean(); $snap['sync_page_ok'] = strpos($s, 'hci-app') !== false;
}
echo json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
