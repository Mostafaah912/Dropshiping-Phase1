<?php
// Local-only synthetic catalog. No outgoing application HTTP is allowed.
define('HCI_SOURCE_URL','https://catalog.invalid/wp-json/hmw/v1');
add_filter('pre_http_request',static function($pre,$args,$url){
 if (!str_starts_with($url,'https://catalog.invalid/')) return new WP_Error('fixture_network_blocked','isolated test: outbound blocked');
 if(get_option('hci_fixture_fail',false)) return new WP_Error('fixture_timeout','synthetic timeout');
 parse_str(parse_url($url,PHP_URL_QUERY)??'',$q);$page=max(1,(int)($q['page']??1));$all=array();
 for($i=1;$i<=3100;$i++){
  $names=array(101=>'ریمل زرشکی',102=>'ریمل رنگی',103=>'ريمل زرشكي',104=>'خط چشم زرشکی',106=>'سایه رنگی');
  $all[]=array('source_product_id'=>$i,'product_type'=>in_array($i,array(102,106))?'variable':'simple','source_status'=>'publish','is_active'=>true,
   'name'=>$names[$i]??'کالای آزمایشی '.$i,'sku'=>'P-'.$i,'price'=>'10000','stock_status'=>$i%2?'instock':'outofstock','stock_quantity'=>null,'image_url'=>null,'category_path'=>array(array('id'=>1,'name'=>'آرایشی')),
   'variations'=>in_array($i,array(102,106))?array(array('variation_id'=>$i===102?5001:5002,'sku'=>$i===102?'V-5001':'V-5002','price'=>'12000','attributes'=>array(array('name'=>'رنگ','option'=>'زرشکی')))):array());
 }
 for($i=1;$i<=756;$i++)$all[]=array('source_product_id'=>5000+$i,'parent_product_id'=>$i===2?106:102,'product_type'=>'variation','is_active'=>true,'source_status'=>'publish','sku'=>'V-'.(5000+$i),'name'=>'تنوع آزمایشی','attributes'=>array(array('name'=>'رنگ','option'=>$i<=2?'زرشکی':'آبی')),'price'=>'12000');
 return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array(),'body'=>wp_json_encode(array('success'=>true,'data'=>array_slice($all,($page-1)*100,100),'pagination'=>array('page'=>$page,'per_page'=>100,'total'=>count($all),'total_pages'=>(int)ceil(count($all)/100)))));
},10,3);
add_action('plugins_loaded',static function(){
 update_option('hci_conn_key','synthetic-key',false);update_option('hci_conn_state',array('status'=>'connected'),false);
},1);
add_action('admin_init',static function(){
 if(current_user_can('manage_options') && isset($_GET['fixture_failure']))update_option('hci_fixture_fail',$_GET['fixture_failure']==='1',false);
});
