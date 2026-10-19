<?php
// مبدای آزمایشی: دو محصول (ساده و متغیر) + یک دامنه‌ی مشتری با پیشوند abc-
global $wpdb;
HMW_DB::ensure_schema();
$t = HMW_DB::products_table();
$wpdb->query("DELETE FROM {$t}");
$now = gmdate('Y-m-d H:i:s');
$rows = array(
    array(10, null, 'simple', 'hmp-10', 'کرم مرطوب‌کننده', '120000', 10),
    array(20, null, 'variable', 'hmp-20', 'تیشرت رنگی', null, null),
    array(21, 20, 'variation', 'hmp-20-1', 'تیشرت مشکی', '250000', 5),
    array(22, 20, 'variation', 'hmp-20-2', 'تیشرت قرمز', '300000', 5),
);
foreach ($rows as [$id, $parent, $type, $sku, $name, $price, $stock]) {
    $wpdb->insert($t, array('source_product_id' => $id, 'parent_product_id' => $parent, 'product_type' => $type, 'source_status' => 'publish', 'sku' => $sku, 'name' => $name,
        'price' => $price, 'stock_quantity' => $stock, 'stock_status' => 'instock', 'manage_stock' => 1, 'is_active' => 1, 'attributes' => $type === 'variation' ? json_encode(array(array('name' => 'رنگ', 'option' => $id === 21 ? 'مشکی' : 'قرمز'))) : null,
        'last_synced_at' => $now, 'created_at' => $now, 'updated_at' => $now, 'category_path' => '[]', 'gallery' => '[]', 'category_ids' => '[]'));
}
$domain = $_GET['domain'] ?? 'client.test';
$prefix = $_GET['prefix'] ?? 'abc';
$existing = HMW_Sites::find_by_domain(HMW_Sites::normalize_domain($domain));
if ($existing) { HMW_Sites::delete((int) $existing['id']); }
$add = HMW_Sites::add($domain, 'آزمایش', $prefix);
echo 'ADD=' . json_encode($add, JSON_UNESCAPED_UNICODE) . "\n";
echo 'KEY=' . HMW_Sites::issue_key((int) $add['id']) . "\n";
echo 'VERSION=' . HMW_VERSION . "\n";
