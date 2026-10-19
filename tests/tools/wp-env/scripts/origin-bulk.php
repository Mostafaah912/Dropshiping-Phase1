<?php
// سرعت ذخیره‌ی یک دسته‌ی بزرگ گزارش (۱۴ روز × ۲۰۰ محصول) و جدول گزارش با ۲۰۰۰ محصول
set_time_limit(250);
global $wpdb;
$t = HMW_DB::products_table(); $now = gmdate('Y-m-d H:i:s');
$have = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE source_product_id > 1000");
if ($have < 2000) {
    $values = array();
    for ($i = 1001; $i <= 3000; $i++) { $values[] = $wpdb->prepare('(%d,%s,%s,%s,%s,%s,%d,%s,%s,%s)', $i, 'simple', 'publish', 'hmp-' . $i, 'محصول ' . $i, 'instock', 1, $now, $now, $now); }
    foreach (array_chunk($values, 200) as $c) { $wpdb->query("INSERT INTO {$t} (source_product_id, product_type, source_status, sku, name, stock_status, is_active, last_synced_at, created_at, updated_at) VALUES " . implode(',', $c)); }
}
$site = HMW_Sites::find_by_domain('client.test');
$rows = array(); $days = array();
$from = gmdate('Y-m-d', strtotime('-13 days')); $to = gmdate('Y-m-d');
for ($d = 0; $d < 14; $d++) {
    $day = gmdate('Y-m-d', strtotime("-$d days"));
    $days[] = array('d' => $day, 'u' => 600, 'o' => 400, 'r' => 6000000);
    for ($p = 1; $p <= 200; $p++) { $rows[] = array('d' => $day, 'p' => 1000 + $p, 'v' => 0, 'u' => 3, 'o' => 2, 'r' => 30000); }
}
$body = array('version' => 1, 'client_version' => '0.13.0', 'range' => array('from' => $from, 'to' => $to), 'rows' => $rows, 'days' => $days, 'summary' => array('imported' => 2000, 'current' => 2000, 'removed' => 0));
$json = json_encode($body);
$t0 = microtime(true);
$valid = HMW_Reports::validate(json_decode($json, true), HMW_Jalali::today_tehran());
$t1 = microtime(true);
$res = HMW_Reports::store((int) $site['id'], $valid);
$t2 = microtime(true);
echo 'BODY_KB=' . round(strlen($json) / 1024) . ' ROWS=' . count($rows) . ' validate_secs=' . round($t1 - $t0, 3) . ' store_secs=' . round($t2 - $t1, 3) . ' result=' . json_encode($res) . ' peak_mb=' . round(memory_get_peak_usage() / 1048576, 1) . "\n";
$t3 = microtime(true);
$o = HMW_Reports::overview(null, null);
echo 'OVERVIEW_SECS=' . round(microtime(true) - $t3, 3) . ' units=' . $o['totals']['units'] . "\n";
$t3 = microtime(true);
$top = HMW_Reports::site_top_products((int) $site['id'], null, null, 50);
echo 'TOP_PRODUCTS_SECS=' . round(microtime(true) - $t3, 3) . ' n=' . count($top) . "\n";
$again = microtime(true); HMW_Reports::store((int) $site['id'], $valid);
echo 'STORE_AGAIN_SECS=' . round(microtime(true) - $again, 3) . ' (idempotent) daily_rows=' . $wpdb->get_var('SELECT COUNT(*) FROM ' . HMW_DB::report_daily_table()) . "\n";
