<?php
// سایت مشتری آزمایشی: اتصال به مبدای آزمایشی روی پورت ۹۴۰۱، دریافت و ورود دو محصول (ساده و متغیر)
$key = (string) ($_GET['key'] ?? '');
$origin = (string) ($_GET['origin'] ?? 'http://127.0.0.1:9401');
update_option('hci_conn_source_url', $origin . '/?rest_route=/hmw/v1', false);
update_option('hci_conn_key', $key, false);
update_option('hci_conn_state', array('status' => 'connected', 'checked_at' => time()), false);
delete_option(HCI_Import::SKU_PREFIX_OPTION);
HCI_DB::ensure_schema();
HCI_Pricing::save(0.0, 0.0, 'publish');
echo 'PREFIX_BEFORE=' . HCI_Import::dest_sku_prefix() . "\n";
$list = HCI_Source_Client::get_all_products(true);
echo 'LIST_OK=' . json_encode($list['success']) . ' COUNT=' . count($list['items'] ?? array()) . ' MSG=' . ($list['message'] ?? '') . "\n";
echo 'PREFIX_AFTER_LIST=' . HCI_Import::dest_sku_prefix() . "\n";
$build = new ReflectionMethod('HCI_Products', 'build_product_json_entry');
$build->setAccessible(true);
$queue = new ReflectionMethod('HCI_Import', 'queue_single');
$queue->setAccessible(true);
foreach (($list['items'] ?? array()) as $item) {
    $id = (int) $item['source_product_id'];
    $entry = $build->invoke(null, $item);
    $res = $queue->invoke(null, $id, $item['sku'] ?? null, wp_json_encode($entry));
    echo "QUEUE $id " . json_encode($res, JSON_UNESCAPED_UNICODE) . "\n";
    HCI_Import::process_import_action($id);
    $row = HCI_DB::get_map_row($id);
    $p = $row && $row['dest_product_id'] ? wc_get_product((int) $row['dest_product_id']) : null;
    echo "IMPORTED $id status={$row['import_status']} dest_sku={$row['dest_sku']} wc_sku=" . ($p ? $p->get_sku() : '-') . ' type=' . ($p ? $p->get_type() : '-') . ' wc_id=' . ($p ? $p->get_id() : 0) . "\n";
    if ($p && $p->is_type('variable')) {
        foreach ($p->get_children() as $cid) {
            $c = wc_get_product($cid);
            echo "  VARIATION wc_id=$cid sku=" . $c->get_sku() . ' price=' . $c->get_regular_price() . "\n";
        }
    }
}
