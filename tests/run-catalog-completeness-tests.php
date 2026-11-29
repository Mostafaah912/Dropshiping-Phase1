<?php
/** Local-only regression: real client logic, stub HTTP, in-memory SQLite. */
require_once __DIR__ . '/bootstrap.php';
HCI_Source_Client::configure_delays_for_tests(0, 0);
update_option('hci_api_url', 'https://catalog.invalid/wp-json/hmw/v1');
update_option('hci_api_key', 'fixture');
$GLOBALS['__stub_get_responder'] = static function ($url) {
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $q);
    $page = (int) ($q['page'] ?? 1);
    $items = array();
    for ($i = ($page - 1) * 100 + 1; $i <= min($page * 100, 3100); $i++) {
        $items[] = array('source_product_id' => $i, 'product_type' => 'simple', 'name' => $i === 3100 ? 'ریمل زرشکی آخر' : 'کالا ' . $i, 'sku' => 'test-' . $i);
    }
    return array('response' => array('code' => 200), 'body' => json_encode(array('success' => true, 'data' => $items, 'pagination' => array('page' => $page, 'per_page' => 100, 'total' => 3100, 'total_pages' => 31))));
};
$r = HCI_Source_Client::get_all_products(true);
for ($n = 0; !empty($r['in_progress']) && $n < 40; $n++) { $r = HCI_Source_Client::get_all_products(true); }
test_assert(!empty($r['success']) && count($r['items']) === 3100, '31 pages: complete catalog contains 3100 rows');
test_assert(in_array(3100, array_column($r['items'], 'source_product_id'), true), 'eligible page-31 product survives fetch');
$page31_filter=new ReflectionMethod('HCI_Products','filter_items');
test_assert(array_column($page31_filter->invoke(null,HCI_Source_Client::catalog_items($r['items']),'ریمل زرشکی آخر',0,'',false,array()),'source_product_id')===array(3100),'page-31 product is searchable in full catalog');
$fixture = array(
 array('source_product_id'=>101,'product_type'=>'simple','name'=>'ریمل زرشکی','sku'=>'P-101'),
 array('source_product_id'=>102,'product_type'=>'variable','name'=>'ریمل رنگی','sku'=>'P-102','variations'=>array(array('variation_id'=>202,'sku'=>'V-202','attributes'=>array(array('name'=>'رنگ','option'=>'زرشکی'))))),
 array('source_product_id'=>103,'product_type'=>'simple','name'=>'ريمل زرشكي','sku'=>'P-103'),
 array('source_product_id'=>104,'product_type'=>'simple','name'=>'خط چشم زرشکی','sku'=>'P-104'),
 array('source_product_id'=>105,'product_type'=>'simple','name'=>'ریمل مشکی','sku'=>'P-105'),
);
$filter = new ReflectionMethod('HCI_Products','filter_items');
$search = static fn($q) => array_column($filter->invoke(null,$fixture,$q,0,'',false,array()),'source_product_id');
test_assert($search('زرشکی') === array(101,102,103,104), 'burgundy finds all four parents including variation-only and Arabic forms');
test_assert($search('ریمل زرشکی') === array(101,102,103), 'all words match related title/variation data');
test_assert($search('V-202') === array(102), 'variation SKU finds parent once');
test_assert($search('P-103') === array(103), 'parent SKU searchable');
test_assert($search('  رِیمل‌ زرشكي ') === array(101,102,103), 'diacritics, whitespace, ZWNJ and Arabic letters normalize');
// The old UI counts raw rows in the success notice, parents in the grid.
$GLOBALS['wpdb'] = hci_test_create_product_map_db();
$rows = array();
for ($i=1; $i<=2244; $i++) { $rows[] = array('source_product_id'=>$i,'product_type'=>$i===1?'variable':'simple','name'=>'کالا '.$i,'sku'=>'F-'.$i,'price'=>'10','stock_status'=>'instock','image_url'=>null,'category_path'=>array()); }
for ($i=1; $i<=756; $i++) { $rows[] = array('source_product_id'=>5000+$i,'parent_product_id'=>1,'product_type'=>'variation','name'=>'رنگ','sku'=>'X-'.$i); }
set_transient('hci_products_cache', $rows, 600);
set_transient('hci_refresh_result_' . get_current_user_id(), array('success'=>true,'count'=>count($rows)),60);
$_GET=array('hci_notice'=>'cache_refreshed');
ob_start(); HCI_Products::render_grid_page(); $html=ob_get_clean();
test_assert(str_contains($html, '۲٬۲۴۴ محصول در دسترس است'), '3000 raw rows: success notice counts 2244 unique parents');
test_assert(str_contains($html, '۲٬۲۴۴ محصول پیدا شد'), 'unfiltered grid counts the same 2244 parents');

// Fault injection uses only the stub transport; old complete cache must survive.
function cf_response(array $rows, array $pagination): array {
 return array('response'=>array('code'=>200), 'body'=>json_encode(array('success'=>true,'data'=>$rows,'pagination'=>$pagination)));
}
function cf_setup(int $total, string $mode = ''): void {
 HCI_Source_Client::clear_all_cache();
 update_option('hci_api_url','https://catalog.invalid/wp-json/hmw/v1'); update_option('hci_api_key','fixture');
 $GLOBALS['__stub_get_responder']=static function($url) use($total,$mode) {
  parse_str(parse_url($url,PHP_URL_QUERY) ?? '',$q); $page=(int)($q['page']??1); $per=(int)($q['per_page']??100);
  if($mode==='timeout' && $page===2) return new WP_Error('http_request_failed','synthetic timeout');
  $rows=array();$from=($mode==='repeat' && $page===2)?1:($page-1)*$per+1;
  for($i=$from;$i<=$from+$per-1 && $i<=$total;$i++) $rows[]=array('source_product_id'=>$i,'name'=>'کالا '.$i,'product_type'=>'simple','sku'=>'C-'.$i);
  $p=array('page'=>$page,'per_page'=>$per,'total'=>$total,'total_pages'=>(int)ceil($total/$per));
  if($mode==='incomplete' && $page===2) array_pop($rows);
  if($mode==='ambiguous') $p=array();
  if($mode==='changing' && $page===2) $p['total']++;
  return cf_response($rows,$p);
 };
}
function cf_finish(): array { $r=HCI_Source_Client::get_all_products(true); for($i=0;!empty($r['in_progress'])&&$i<100;$i++) $r=HCI_Source_Client::get_all_products(true);return $r; }
cf_setup(3100);
$old=array(array('source_product_id'=>90001,'product_type'=>'simple','name'=>'قبلی'));
set_transient('hci_products_cache',$old,600);
$start=count($GLOBALS['__test_last_requested_urls']);$r=HCI_Source_Client::get_all_products(true);
test_assert(!empty($r['in_progress']) && count($GLOBALS['__test_last_requested_urls'])-$start===3,'one call processes at most three catalog pages');
test_assert(get_transient('hci_products_cache')===$old,'staging never replaces complete cache mid-fetch');
cf_setup(100);$completed=cf_finish();$requests=count($GLOBALS['__test_last_requested_urls']);
$continuation=HCI_Products::refresh_catalog(true);
test_assert($continuation['success'] && $continuation['count']===100 && count($GLOBALS['__test_last_requested_urls'])===$requests,'late continuation from another tab reuses completed job without starting a new refresh');
cf_setup(3000); $r=cf_finish();
test_assert($r['success'] && count($r['items'])===3000,'exactly 30 pages is complete');
cf_setup(0);$r=cf_finish();test_assert($r['success'] && $r['items']===array(),'valid empty catalog is complete');
foreach(array('repeat','incomplete','ambiguous','changing','timeout') as $mode) {
 cf_setup(3100,$mode);$old=array(array('source_product_id'=>90001,'product_type'=>'simple','name'=>'فهرست قبلی'));
 set_transient('hci_products_cache',$old,600);$r=cf_finish();
 test_assert(!$r['success'], $mode.': never claims complete success');
 test_assert(get_transient('hci_products_cache')===$old,$mode.': complete cache remains unchanged');
 if($mode==='timeout') {
  $saved=get_transient('hci_products_partial_state');test_assert($saved['next_page']===2,'timeout checkpoints next page 2');
  $GLOBALS['__stub_get_responder']=static function($url) {parse_str(parse_url($url,PHP_URL_QUERY)??'',$q);$p=(int)$q['page'];$rows=array();for($i=($p-1)*100+1;$i<=min($p*100,3100);$i++)$rows[]=array('source_product_id'=>$i,'product_type'=>$i===1?'variable':'simple','name'=>'کالا '.$i);return cf_response($rows,array('page'=>$p,'per_page'=>100,'total'=>3100,'total_pages'=>31));};
  $r=cf_finish();test_assert($r['success'] && count($r['items'])===3100,'timeout retry resumes to validated completion');
 }
}
cf_setup(100);add_option('hci_catalog_fetch_lock',array('token'=>'other-worker','expires'=>time()+120),'',false);
$requests=count($GLOBALS['__test_last_requested_urls']);$r=HCI_Source_Client::get_all_products(true);
test_assert(!$r['success'] && !empty($r['in_progress']) && count($GLOBALS['__test_last_requested_urls'])===$requests,'concurrent worker cannot fetch or overwrite');
delete_option('hci_catalog_fetch_lock');
cf_setup(100);
$base=$GLOBALS['__stub_get_responder'];$GLOBALS['__stub_get_responder']=static function($url)use($base){$r=$base($url);update_option('hci_catalog_fetch_lock',array('token'=>'replacement','expires'=>time()+120));return $r;};
$r=HCI_Source_Client::get_all_products(true);
test_assert(!$r['success'] && get_transient('hci_products_cache')===false,'superseded worker cannot publish');
test_assert(get_option('hci_catalog_fetch_lock')['token']==='replacement','old worker does not release new lock');delete_option('hci_catalog_fetch_lock');

$sort=new ReflectionMethod('HCI_Products','sort_items');
$ranked=$sort->invoke(null,array($fixture[1],$fixture[0]),'newest','ریمل زرشکی',false);
test_assert($ranked[0]['source_product_id']===101,'exact title ranks first by default');
$ranked=$sort->invoke(null,array(array_merge($fixture[1],array('price'=>'1')),array_merge($fixture[0],array('price'=>'10'))),'cheapest','ریمل زرشکی',true);
test_assert($ranked[0]['source_product_id']===102,'explicit sort overrides relevance');
$extra=array('source_product_id'=>106,'product_type'=>'variable','name'=>'سایه','variations'=>array(array('sku'=>'A','attributes'=>array(array('option'=>'زرشکی'))),array('sku'=>'B','attributes'=>array(array('option'=>'اکلیلی')))));
test_assert($filter->invoke(null,array($extra),'زرشکی اکلیلی',0,'',false,array())===array(),'unrelated sibling variations do not combine search words');
test_assert($search('طلایی')===array(),'unrelated query returns no matches');
$filtered=$filter->invoke(null,$fixture,'زرشکی',0,'',true,array(102=>true));
test_assert(array_column($filtered,'source_product_id')===array(101,103,104),'imported filter applied after full-catalog search');
$policy=HCI_Source_Client::catalog_items(array(
 $fixture[0],$fixture[0],array_merge($fixture[1],array('stock_status'=>'outofstock')),
 array('source_product_id'=>800,'product_type'=>'simple','is_active'=>false),
 array('source_product_id'=>801,'product_type'=>'simple','source_status'=>'draft'),
 array('source_product_id'=>802,'product_type'=>'grouped'),
 array('source_product_id'=>203,'parent_product_id'=>102,'product_type'=>'variation','sku'=>'V-203','attributes'=>array(array('name'=>'رنگ','option'=>'آبی')))
));
test_assert(array_column($policy,'source_product_id')===array(101,102),'dedup, inactive, draft and unsupported types; out-of-stock parent remains');
test_assert(count($policy[1]['variations'])===2,'standalone variation attaches to variable parent without extra card');

// Both rendered counters, search, category, stock, locked filter and page 2.
$grid=array();for($i=1;$i<=2244;$i++)$grid[]=array('source_product_id'=>$i,'name'=>'کالا '.$i,'product_type'=>$i===1?'variable':'simple','sku'=>'F-'.$i,'price'=>'10','stock_status'=>$i%2?'instock':'outofstock','image_url'=>null,'category_path'=>array(array('id'=>$i%2?1:2,'name'=>'دسته')));
for($i=1;$i<=756;$i++)$grid[]=array('source_product_id'=>5000+$i,'parent_product_id'=>1,'product_type'=>'variation');
set_transient('hci_products_cache',$grid,600);
$_GET=array('paged'=>2);ob_start();HCI_Products::render_grid_page();$page2=ob_get_clean();
test_assert(str_contains($page2,'۲٬۲۴۴ محصول پیدا شد'),'page 2 count is full filtered total, not 48');
preg_match_all('/class="hci-card" data-id="(\d+)"/', $page2,$card_ids);
test_assert(array_map('intval',$card_ids[1])===range(49,96),'page 2 renders exactly parent IDs 49..96');
$category=$filter->invoke(null,HCI_Source_Client::catalog_items($grid),'',1,'',false,array());test_assert(count($category)===1122,'category count excludes variations');
$stock=$filter->invoke(null,HCI_Source_Client::catalog_items($grid),'',0,'outofstock',false,array());test_assert(count($stock)===1122,'out-of-stock filter count is correct');
$_GET=array('s'=>'هیچ‌چیز');ob_start();HCI_Products::render_grid_page();$empty=ob_get_clean();test_assert(str_contains($empty,'۰ محصول پیدا شد'),'empty rendered search count is zero');
echo 'COUNT_FIXTURE raw_rows='.count($grid).' eligible_unique='.count(HCI_Source_Client::catalog_items($grid)).' standalone_variations=756 notice=2244 unfiltered_results=2244 category_results='.count($category).' stock_results='.count($stock).' page2_cards='.count($card_ids[1])." empty_results=0\n";

$_GET=array('hci_notice'=>'cache_refreshed');set_transient('hci_refresh_result_'.get_current_user_id(),array('success'=>false),60);ob_start();HCI_Products::render_grid_page();$failed=ob_get_clean();test_assert(str_contains($failed,'فهرست قبلی نمایش داده می‌شود') && !str_contains($failed,'notice-success'),'refresh failure shows old list with no success');

// Delta remains bounded, fails closed at 30 pages and never waits for source full sync.
cf_setup(6200);$r=HCI_Source_Client::get_delta_products('1970-01-01 00:00:00');
test_assert(!$r['success'],'incomplete Delta is a failure rather than silent success');
$GLOBALS['wpdb']=hci_test_create_product_map_db();update_option('hci_sync_cursor_gmt','2026-01-01 00:00:00');
$before=count($GLOBALS['__test_last_requested_urls']);$r=HCI_Sync::run_daily_sync(true);
test_assert(get_option('hci_sync_cursor_gmt')==='2026-01-01 00:00:00','incomplete Delta cannot advance cursor');
$urls=array_slice($GLOBALS['__test_last_requested_urls'],$before);test_assert(count(array_filter($urls,static fn($u)=>str_contains($u,'/health')))===0,'sync does not reintroduce source-full-sync waiting');

// Four checkpoints: actual source sync -> real snapshot SQL -> REST handler -> client cards.
require_once __DIR__.'/hmw-sync-harness.php';
$w=hmw_h_reset(3100);HMW_Sync::start_full_sync('manual');
for($i=0;HMW_Sync::get_state()['status']==='running'&&$i<200;$i++)HMW_Sync::tick_full();
$parents=array_map('intval',$w->get_col('SELECT source_product_id FROM wp_hmw_products WHERE parent_product_id IS NULL ORDER BY source_product_id'));
test_assert($parents===range(1,3100),'upstream eligible IDs 1..3100 all survive snapshot');
test_assert((int)$w->get_var('SELECT COUNT(*) FROM wp_hmw_products')===3472,'snapshot contains 3100 parents plus 372 variation rows');
update_option('hci_api_url','https://catalog.invalid/wp-json/hmw/v1');update_option('hci_api_key','fixture');
HCI_Source_Client::clear_all_cache();
$GLOBALS['__stub_get_responder']=static function($url){parse_str(parse_url($url,PHP_URL_QUERY)??'',$q);$q['include_inactive']=false;$req=new WP_REST_Request($q);$data=HMW_REST_API::products($req)->get_data();return array('response'=>array('code'=>200),'body'=>json_encode($data));};
$r=cf_finish();$cards=HCI_Source_Client::catalog_items($r['items']);
test_assert($r['success'] && count($r['items'])===3472,'all 3472 REST rows reach client beyond 30 pages');
test_assert(array_column($cards,'source_product_id')===$parents,'card IDs equal eligible upstream and snapshot parent IDs exactly');
echo 'CHECKPOINTS: upstream_parents=3100 snapshot_rows=3472 client_rows='.count($r['items']).' cards='.count($cards)." variations=372\n";
echo "PASS: {$GLOBALS['__test_passes']}\nFAIL: {$GLOBALS['__test_failures']}\n";
exit($GLOBALS['__test_failures'] ? 1 : 0);
