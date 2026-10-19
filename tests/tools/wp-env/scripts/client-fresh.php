<?php
// مشتری «تازه»: همه‌ی ورودها و محصولات واردشده پاک می‌شوند، سپس همان جریان client-setup.php روی مبدای داده‌شده
$r = HCI_Admin::delete_imported_if_confirmed(HCI_Admin::DELETE_CONFIRM_WORD);
HCI_Admin::reset_data();
delete_option(HCI_Import::SKU_PREFIX_OPTION);
echo 'CLEANED=' . json_encode($r) . "\n";
include __DIR__ . '/client-setup.php';
