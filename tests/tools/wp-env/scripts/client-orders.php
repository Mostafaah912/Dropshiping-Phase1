<?php
// سفارش‌های آزمایشی واقعی (با HPOS یا بدون آن، هر چه وردپرس انتخاب کرده) و اجرای ارسال گزارش
use Automattic\WooCommerce\Utilities\OrderUtil;
echo 'HPOS=' . json_encode(OrderUtil::custom_orders_table_usage_is_enabled()) . "\n";
$simple = wc_get_product((int) HCI_DB::get_map_row(10)['dest_product_id']);
$variable = wc_get_product((int) HCI_DB::get_map_row(20)['dest_product_id']);
$var1 = wc_get_product(current($variable->get_children()));
$plain = new WC_Product_Simple(); $plain->set_name('محصول غیر هی‌مد'); $plain->set_regular_price('5000'); $plain->save();

function mk(string $status, string $daysAgo, array $lines, array $extra = array()) {
    $o = wc_create_order(array('status' => 'pending'));
    foreach ($lines as [$p, $q]) { $o->add_product($p, $q); }
    $o->set_billing_email('buyer@secret-mail.test'); $o->set_billing_phone('09120000000'); $o->set_billing_first_name('خریدار'); $o->set_billing_address_1('خیابان سری');
    $o->set_date_created(strtotime("-$daysAgo days"));
    $o->calculate_totals();
    $o->set_status($status);
    $o->save();
    return $o;
}
$made = array();
$made['A completed simple x2'] = mk('completed', '3', array(array($simple, 2)));
$made['B processing variation x3'] = mk('processing', '3', array(array($var1, 3), array($plain, 4)));
$made['C cancelled'] = mk('cancelled', '3', array(array($simple, 9)));
$made['D failed'] = mk('failed', '3', array(array($simple, 9)));
$made['E pending'] = mk('pending', '3', array(array($simple, 9)));
$made['F on-hold'] = mk('on-hold', '3', array(array($simple, 9)));
$d = mk('completed', '2', array(array($simple, 4)));
$items = $d->get_items();
$first_id = array_key_first($items);
$refund = wc_create_refund(array('order_id' => $d->get_id(), 'amount' => 120000, 'line_items' => array($first_id => array('qty' => 1, 'refund_total' => 120000))));
echo 'REFUND=' . (is_wp_error($refund) ? $refund->get_error_message() : 'ok') . "\n";
$made['D2 completed partial refund 1 of 4'] = $d;
$g = mk('completed', '2', array(array($simple, 1)));
$gid = array_key_first($g->get_items());
wc_create_refund(array('order_id' => $g->get_id(), 'amount' => 120000, 'line_items' => array($gid => array('qty' => 1, 'refund_total' => 120000))));
$made['G completed full refund'] = $g;
foreach ($made as $label => $o) { $o = wc_get_order($o->get_id()); echo "ORDER {$o->get_id()} {$label} status={$o->get_status()} total={$o->get_total()}\n"; }

HCI_Report::clear_cache();
delete_option(HCI_Report::STATE_OPTION); delete_option(HCI_Report::UNSUPPORTED_OPTION); delete_option(HCI_Report::FAILURES_OPTION);
$t0 = microtime(true);
$res = HCI_Report::run();
echo 'RUN=' . json_encode($res) . ' secs=' . round(microtime(true) - $t0, 2) . "\n";
echo 'LAST=' . json_encode(get_option(HCI_Report::LAST_OPTION)) . "\n";
$body = HCI_Report::build_body(wp_date('Y-m-d', strtotime('-5 days')), wp_date('Y-m-d'));
echo 'BODY=' . json_encode($body, JSON_UNESCAPED_UNICODE) . "\n";
$json = json_encode($body, JSON_UNESCAPED_UNICODE);
foreach (array('secret-mail', '0912', 'خریدار', 'خیابان') as $leak) { echo 'LEAK_CHECK ' . $leak . '=' . (stripos($json, $leak) === false ? 'none' : 'FOUND') . "\n"; }
