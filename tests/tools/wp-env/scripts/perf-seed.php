<?php
// داده‌ی حجیم آزمایشی: N محصول واردشده + M سفارش (در چند نوبت تا از زمان درخواست نگذرد)
set_time_limit(280);
$np = (int) ($_GET['products'] ?? 200); $no = (int) ($_GET['orders'] ?? 500);
$t0 = microtime(true);
$have = (int) get_option('perf_products', 0);
for ($i = $have + 1; $i <= $np && microtime(true) - $t0 < 120; $i++) {
    $p = new WC_Product_Simple(); $p->set_name('محصول آزمایشی ' . $i); $p->set_regular_price((string) (10000 + $i)); $p->set_sku('perf-' . $i); $p->save();
    update_post_meta($p->get_id(), '_hci_source_product_id', 1000 + $i);
    update_option('perf_products', $i, false); update_option('perf_product_ids', array_merge((array) get_option('perf_product_ids', array()), array($p->get_id())), false);
}
$ids = (array) get_option('perf_product_ids', array());
$orders = (int) get_option('perf_orders', 0);
for ($j = $orders + 1; $j <= $no && microtime(true) - $t0 < 240 && count($ids) >= 1; $j++) {
    $o = wc_create_order(array('status' => 'pending'));
    $o->add_product(wc_get_product($ids[$j % count($ids)]), 1 + $j % 3);
    $o->set_date_created(strtotime('-' . ($j % 40) . ' days'));
    $o->calculate_totals(); $o->set_status($j % 9 === 0 ? 'cancelled' : ($j % 2 ? 'completed' : 'processing')); $o->save();
    update_option('perf_orders', $j, false);
}
echo 'PRODUCTS=' . get_option('perf_products') . ' ORDERS=' . get_option('perf_orders') . ' secs=' . round(microtime(true) - $t0, 1) . "\n";
