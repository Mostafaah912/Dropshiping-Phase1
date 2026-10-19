<?php
HCI_Report::clear_cache();
delete_option(HCI_Report::UNSUPPORTED_OPTION); delete_option(HCI_Report::FAILURES_OPTION);
$t0 = microtime(true);
$res = HCI_Report::run();
echo 'RUN=' . json_encode($res) . ' secs=' . round(microtime(true) - $t0, 2) . ' peak_mb=' . round(memory_get_peak_usage() / 1048576, 1) . "\n";
echo 'LAST=' . json_encode(get_option(HCI_Report::LAST_OPTION)) . "\n";
