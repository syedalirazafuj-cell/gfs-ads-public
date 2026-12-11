<?php
declare(strict_types=1);
if (!hash_equals('d0ce49cbed7acea1d5c620a5e1231ace70412afc4685b260d71a606722afc914', hash('sha256', (string)($_GET['k'] ?? '')))) { http_response_code(404); exit; }
require __DIR__ . '/app_bootstrap.php';
header('Content-Type: text/plain; charset=utf-8');
$token = (string)cfg('meta.access_token','');
$acct  = 'act_' . (string)cfg('meta.ad_account_id','');
$ver   = (string)cfg('meta.api_version','v21.0');
$page  = (string)cfg('meta.page_id','');
if ($page === '') $page = '1387083464486978';
function req(string $method, string $path, array $params = []): array {
    global $token, $ver;
    $url = "https://graph.facebook.com/$ver$path";
    $params['access_token'] = $token;
    $ch = curl_init();
    if ($method === 'GET') { $url .= '?' . http_build_query($params); }
    else { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params)); }
    curl_setopt_array($ch, [CURLOPT_URL=>$url, CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>120]);
    $body = curl_exec($ch); curl_close($ch);
    $d = json_decode((string)$body, true);
    return is_array($d) ? $d : ['raw'=>(string)$body];
}
$campaign='52719153061617'; $adset='52719153069617';
$existing = req('GET', "/$adset/ads", ['fields'=>'id,name,status,effective_status','limit'=>'50']);
echo "existing_ads: " . json_encode($existing, JSON_UNESCAPED_UNICODE) . "\n";
$have = count($existing['data'] ?? []);
$videos = [
 ['GaN Charger Arabic 2','1199421433038171'],
 ['GaN Charger Arabic 3','1494420439420811'],
 ['GaN Charger Arabic 6','3788455781292084'],
 ['GaN Charger English 6','1189269096971059'],
];
$text = 'شاحن GaN فائق السرعة 120W مع كابلات مدمجة USB-C وLightning — اشحن جهازين في وقت واحد. شحن مجاني والدفع عند الاستلام.';
$head = 'شاحن GaN 120W فائق السرعة';
$desc = 'توصيل مجاني لجميع دول الخليج — الدفع عند الاستلام';
$link = 'https://globalfreesouq.com/products/portable-gan-flash-fast-charger';
if ($have === 0) {
  $i = 0;
  foreach ($videos as [$name,$vid]) {
    $i++;
    $pic = req('GET', "/$vid", ['fields'=>'picture']);
    $vd = ['video_id'=>$vid,'message'=>$text,'title'=>$head,'link_description'=>$desc,
           'call_to_action'=>['type'=>'SHOP_NOW','value'=>['link'=>$link]]];
    if (!empty($pic['picture'])) $vd['image_url'] = $pic['picture'];
    $spec = ['page_id'=>$page,'video_data'=>$vd];
    $cr = req('POST', "/$acct/adcreatives", ['name'=>"GaN Charger — Creative $i ($name)",'object_story_spec'=>json_encode($spec, JSON_UNESCAPED_UNICODE)]);
    echo "creative$i ($name): " . json_encode($cr, JSON_UNESCAPED_UNICODE) . "\n";
    if (empty($cr['id'])) continue;
    $ad = req('POST', "/$acct/ads", ['name'=>"GaN Charger — $name",'adset_id'=>$adset,
        'creative'=>json_encode(['creative_id'=>$cr['id']]),'status'=>'PAUSED']);
    echo "ad$i ($name): " . json_encode($ad, JSON_UNESCAPED_UNICODE) . "\n";
  }
} else {
  echo "SKIP creation: $have ads already exist\n";
}
echo "verify_campaign: " . json_encode(req('GET',"/$campaign",['fields'=>'id,name,status,effective_status,lifetime_budget,daily_budget']), JSON_UNESCAPED_UNICODE) . "\n";
echo "verify_adset: " . json_encode(req('GET',"/$adset",['fields'=>'id,name,status,effective_status,start_time,end_time,targeting']), JSON_UNESCAPED_UNICODE) . "\n";
echo "verify_ads: " . json_encode(req('GET',"/$adset/ads",['fields'=>'id,name,status,effective_status,creative{id,name}','limit'=>'50']), JSON_UNESCAPED_UNICODE) . "\n";
echo "DONE\n";
