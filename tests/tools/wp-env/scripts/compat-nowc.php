<?php
$active = (array) get_option('active_plugins', array());
update_option('hci_test_saved_active', $active, false);
update_option('active_plugins', array_values(array_filter($active, static fn ($p) => strpos($p, 'woocommerce') === false)), false);
echo 'REMOVED_WC_FROM_ACTIVE=' . json_encode(get_option('active_plugins')) . "\n";
