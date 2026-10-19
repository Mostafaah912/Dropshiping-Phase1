<?php
$o = HMW_Reports::overview(null, null);
echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
global $wpdb;
echo "DAILY:\n" . json_encode($wpdb->get_results('SELECT * FROM ' . HMW_DB::report_daily_table() . ' ORDER BY day, source_product_id, source_variation_id', ARRAY_A), JSON_UNESCAPED_UNICODE) . "\n";
echo "TABLES:\n" . json_encode($wpdb->get_col("SHOW TABLES LIKE '%hmw_%'")) . "\n";
echo "COLS:\n" . json_encode($wpdb->get_results('SHOW COLUMNS FROM ' . HMW_Sites::table(), ARRAY_A)) . "\n";
