<?php
echo 'PERF_PRODUCTS=' . get_option('perf_products') . ' PERF_ORDERS=' . get_option('perf_orders') . ' ORDER_COUNT=' . array_sum((array) wp_count_posts('shop_order')) . "\n";
