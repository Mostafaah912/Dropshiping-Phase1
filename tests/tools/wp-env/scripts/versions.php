<?php
echo 'WP=' . get_bloginfo('version') . ' PHP=' . PHP_VERSION . ' WC=' . (defined('WC_VERSION') ? WC_VERSION : '?') . ' MYSQL_LIKE=' . ($GLOBALS['wpdb']->db_version() ?? '?') . "\n";
