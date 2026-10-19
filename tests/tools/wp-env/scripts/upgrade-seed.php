<?php
// ساخت وضع «مشتری قدیمی» با نسخه‌ی فعلی افزونه و مبدای آزمایشی واقعی: اتصال، قیمت‌گذاری، دو محصول واردشده (ساده + متغیر)
$origin = (string) ($_GET['origin'] ?? 'http://127.0.0.1:9401');
update_option('hci_conn_source_url', $origin . '/?rest_route=/hmw/v1', false);
update_option('hci_conn_key', (string) ($_GET['key'] ?? ''), false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
HCI_DB::ensure_schema();
HCI_Pricing::save(7000.0, 12.0, 'publish');
$list = HCI_Source_Client::get_all_products(true);
echo 'LIST_OK=' . json_encode($list['success']) . ' COUNT=' . count($list['items'] ?? array()) . "\n";
$build = new ReflectionMethod('HCI_Products', 'build_product_json_entry'); $build->setAccessible(true);
$queue = new ReflectionMethod('HCI_Import', 'queue_single'); $queue->setAccessible(true);
foreach (($list['items'] ?? array()) as $item) {
    $id = (int) $item['source_product_id'];
    if (!in_array($id, array(10, 20), true)) { continue; }
    $queue->invoke(null, $id, $item['sku'] ?? null, wp_json_encode($build->invoke(null, $item)));
    HCI_Import::process_import_action($id);
}
echo "SEEDED\n";
