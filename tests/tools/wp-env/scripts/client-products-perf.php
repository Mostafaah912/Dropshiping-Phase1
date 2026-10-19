<?php
set_time_limit(250);
$t0 = microtime(true);
$list = HCI_Source_Client::get_all_products(true);
echo 'FETCH_ALL secs=' . round(microtime(true) - $t0, 2) . ' ok=' . json_encode($list['success']) . ' items=' . count($list['items'] ?? array()) . ' peak_mb=' . round(memory_get_peak_usage() / 1048576, 1) . ' msg=' . ($list['message'] ?? '') . "\n";
$t0 = microtime(true);
$_GET = array('page' => 'heymode-client-importer-products');
ob_start(); HCI_Products::render_grid_page(); $html = ob_get_clean();
echo 'RENDER_GRID secs=' . round(microtime(true) - $t0, 2) . ' html_kb=' . round(strlen($html) / 1024) . ' cards=' . substr_count($html, 'class="hci-card') . ' peak_mb=' . round(memory_get_peak_usage() / 1048576, 1) . "\n";
$t0 = microtime(true);
$s = HCI_Sync::run_daily_sync(true);
echo 'SYNC secs=' . round(microtime(true) - $t0, 2) . ' success=' . json_encode($s['success'] ?? null) . ' checked=' . ($s['checked'] ?? '?') . "\n";
