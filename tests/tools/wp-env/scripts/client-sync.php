<?php
// بروزرسانی دستی واقعی روی مبدای آزمایشی (HTTP واقعی) و سپس ارسال گزارش
$s = HCI_Sync::run_daily_sync(true);
echo 'SYNC=' . json_encode(array('success' => $s['success'] ?? null, 'checked' => $s['checked'] ?? null, 'price_updated' => $s['price_updated'] ?? null, 'message' => $s['message'] ?? ''), JSON_UNESCAPED_UNICODE) . "\n";
echo 'REPORT_SCHEDULED=' . json_encode(function_exists('as_next_scheduled_action') ? (bool) as_next_scheduled_action(HCI_Report::HOOK) : null) . "\n";
