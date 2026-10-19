<?php
use Automattic\WooCommerce\Utilities\FeaturesUtil;
$ids = FeaturesUtil::get_compatible_plugins_for_feature('custom_order_tables');
echo 'HPOS_COMPATIBLE_LIST=' . json_encode($ids) . "\n";
$incompatible = FeaturesUtil::get_incompatible_plugins('custom_order_tables', array('heymode-client-importer/heymode-client-importer.php' => array()));
echo 'HEYMODE_INCOMPATIBLE=' . json_encode($incompatible) . "\n";
