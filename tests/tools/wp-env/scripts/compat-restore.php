<?php
update_option('active_plugins', (array) get_option('hci_test_saved_active', array()), false);
echo 'RESTORED=' . json_encode(get_option('active_plugins')) . "\n";
