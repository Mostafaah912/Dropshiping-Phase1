<?php
set_time_limit(280);
delete_option(HCI_Report::STATE_OPTION); HCI_Report::clear_cache();
$t0 = microtime(true);
$body = HCI_Report::build_body(wp_date('Y-m-d', strtotime('-44 days')), wp_date('Y-m-d', strtotime('-31 days')));
echo 'COLLECT_14_DAYS secs=' . round(microtime(true) - $t0, 2) . ' rows=' . count($body['rows']) . ' peak_mb=' . round(memory_get_peak_usage() / 1048576, 1) . "\n";
$t0 = microtime(true);
$res = HCI_Report::run();
echo 'FULL_RUN=' . json_encode($res) . ' secs=' . round(microtime(true) - $t0, 2) . ' peak_mb=' . round(memory_get_peak_usage() / 1048576, 1) . "\n";
echo 'MEMORY_LIMIT=' . ini_get('memory_limit') . "\n";
