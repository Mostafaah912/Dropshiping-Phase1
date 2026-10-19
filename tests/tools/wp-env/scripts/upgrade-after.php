<?php
// بعد از به‌روزرسانی به نسخه‌ی تازه: بروزرسانی دستی واقعی، ارسال گزارش و اطمینان از اینکه SKUی محصولات قبلی عوض نشده
$s = HCI_Sync::run_daily_sync(true);
echo 'SYNC_OK=' . json_encode($s['success'] ?? null) . ' CHECKED=' . ($s['checked'] ?? '?') . "\n";
HCI_Report::clear_cache(); delete_option(HCI_Report::STATE_OPTION);
echo 'REPORT=' . json_encode(HCI_Report::run()) . "\n";
echo 'SKU_PREFIX_NOW=' . HCI_Import::dest_sku_prefix() . "\n";
foreach (array(10, 20) as $id) { $row = HCI_DB::get_map_row($id); $p = wc_get_product((int) $row['dest_product_id']); echo "OLD_PRODUCT $id sku=" . $p->get_sku() . ' dest_sku=' . $row['dest_sku'] . "\n"; }
