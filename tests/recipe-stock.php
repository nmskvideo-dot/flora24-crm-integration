<?php
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__);
define('MINUTE_IN_SECONDS', 60);
function add_action(...$args) {}
function add_filter(...$args) {}
$cache = [];
$now = 0;
function get_transient($key) {
    global $cache, $now;
    return ($cache[$key][1] ?? 0) > $now ? $cache[$key][0] : false;
}
function set_transient($key, $value, $ttl) {
    global $cache, $now;
    $cache[$key] = [$value, $now + $ttl];
    return true;
}
function is_wp_error($result) { return $result instanceof WP_Error; }
function wp_remote_retrieve_header(...$args) { return ''; }
function wp_remote_retrieve_response_code($response) { return 200; }
function wp_remote_retrieve_body($response) { return json_encode($response); }
function wp_remote_get($url, $args) {
    global $row, $urls, $price;
    $urls[] = $url;
    if (strpos($url, '/stock?') !== false) return ['items' => [$row], 'totalCount' => 1];
    return ['products' => [['type'=>'recipe','active'=>true,'id'=>'PRD-1','price'=>$price ?? 100]]];
}
require dirname(__DIR__) . '/flora24-crm-integration.php';
function verify($actual, $expected) {
    static $n = 0;
    ++$n;
    if ($actual !== $expected) throw new Exception("Case $n: " . var_export($actual,true));
}
$a = ['warehouseId'=>'a','qty'=>5,'unfulfilledQty'=>2];
$b = ['warehouseId'=>'b','qty'=>4,'unfulfilledQty'=>2];
$base = ['productId'=>'PRD-1','productType'=>'recipe'];
$row = $base + ['qty'=>5,'warehouses'=>[$a]];
foreach ([
    [[$a],3.0], [[$a,$b],7.0], [[$a,$a],null],
    [[$a,array_merge($b,['unfulfilledQty'=>1])],null],
    [[['warehouseId'=>'a']],0.0], [[['warehouseId'=>'a','qty'=>4]],4.0],
    [[['warehouseId'=>'a','qty'=>2,'unfulfilledQty'=>4]],0.0],
    [[['warehouseId'=>'a','qty'=>2,'unfulfilledQty'=>2]],0.0],
    [[['warehouseId'=>'a','qty'=>null]],false],
    [[['warehouseId'=>'a','qty'=>3,'unfulfilledQty'=>'bad']],false]
] as list($warehouses,$expected)) {
    verify(mflowers_flora24_stock_qty($base + ['warehouses'=>$warehouses]),$expected);
}
verify(mflowers_flora24_stock_qty($base),0.0);
verify(mflowers_flora24_stock_qty($base + ['qty'=>5]),null);
verify(mflowers_flora24_stock_qty(array_merge($row,['productType'=>'goods'])),5.0);
foreach ([[false,'PRD-1',''],[false,'PRD-1','batch'],[true,'','']] as $options) {
    list($catalog,$stocks)=mflowers_flora24_sync_data('test', ...$options);
    $item=$catalog['prd-1'];
    verify($stocks['prd-1'],3.0);
    verify(mflowers_flora24_availability($item,$stocks)[0],'instock');
    verify(mflowers_flora24_availability($item,['prd-1'=>0.0])[0],'outofstock');
    verify(mflowers_flora24_availability($item,[])[0],null);
    verify(mflowers_flora24_availability(array_merge($item,['active'=>false]),$stocks)[0],'outofstock');
}
mflowers_flora24_page('test',100,'',false,true,'','recipe');
verify(end($urls),'https://api.flora24.online/v1/stock?pageSize=100&productTypes=recipe');
// An existing cron catalog must not leak into a new manual run.
$urls = [];
$price = 200;
$first = mflowers_flora24_sync_data('test', false, 'PRD-1', 'run1');
verify($first[0]['prd-1']['price'], 200);
verify(count($urls), 2);
$price = 300;
$row['warehouses'][0]['qty'] = 8;
$now = 3599;
for ($i = 2; $i <= 560; $i++) {
    verify(mflowers_flora24_sync_data('test', false, 'PRD-' . $i, 'run1'), $first);
}
verify(count($urls), 2);
$second = mflowers_flora24_sync_data('test', false, 'PRD-1', 'run2');
verify(count($urls), 4);
verify($second[0]['prd-1']['price'], 300);
verify($second[1]['prd-1'], 6.0);
verify(mflowers_flora24_sync_data('test', false, 'PRD-1', 'run1'), $first);
$now = 3600;
verify(mflowers_flora24_sync_data('test', false, 'PRD-1', 'run1'), $second);
verify(count($urls), 6);
function delete_transient($key) { unset($GLOBALS['cache'][$key]); }
function check_ajax_referer(...$args) {}
function current_user_can($cap) { return $cap === 'manage_woocommerce'; }
function get_option($name, $default) { return 'test'; }
function sanitize_text_field($value) { return $value; }
function wp_send_json_success($data) { throw new RuntimeException(json_encode($data), 200); }
function wp_send_json_error($data) { throw new RuntimeException(json_encode($data), 400); }
function cache_request($batch, $id, $clear, $code = 200) {
    $_POST = ['stock_batch'=>$batch, 'flora_id'=>$id, 'clear'=>$clear ? '1' : '0'];
    try { mflowers_flora24_cache_handler(); }
    catch (RuntimeException $e) {
        verify($e->getCode(), $code);
        return json_decode($e->getMessage(), true);
    }
    throw new Exception('No response');
}
mflowers_flora24_sync_data('test', false, 'PRD-1', 'run3', $info);
foreach (['products','stock'] as $name) {
    verify($info[$name]['source'], 'api');
    verify(abs($info[$name]['expires'] - time() - 3600) <= 1, true);
}
mflowers_flora24_sync_data('test', false, 'PRD-1', 'run3', $info);
verify($info['products']['source'], 'cache');
verify($info['stock']['source'], 'cache');
verify(cache_request('run3', '', false)['cache']['products']['source'], 'stored');
set_transient('mflowers_flora24_sync_lock', '1', 300);
cache_request('run3', '', true, 400);
delete_transient('mflowers_flora24_sync_lock');
verify(cache_request('run3', '', true)['cache']['stock'], null);
verify(cache_request('run3', '', false)['cache']['products'], null);
verify(cache_request('run2', '', false)['cache']['products']['source'], 'stored');
mflowers_flora24_sync_data('test', false, 'PRD-1', 'run3', $info);
verify($info['products']['source'], 'api');
verify($info['stock']['source'], 'api');
mflowers_flora24_sync_data('test', false, 'PRD-1', '', $info);
verify(abs($info['products']['expires'] - time() - 900) <= 1, true);
verify(cache_request('', 'PRD-1', true)['cache']['products'], null);
echo "OK\n";
