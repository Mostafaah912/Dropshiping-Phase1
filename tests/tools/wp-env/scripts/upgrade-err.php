<?php
global $wpdb;
foreach ($wpdb->get_results('SELECT source_product_id, import_status, error_message FROM ' . HCI_DB::product_map_table(), ARRAY_A) as $r) { echo json_encode($r, JSON_UNESCAPED_UNICODE) . "\n"; }
echo file_exists(WP_CONTENT_DIR . '/debug.log') ? substr(file_get_contents(WP_CONTENT_DIR . '/debug.log'), -1500) : '';
