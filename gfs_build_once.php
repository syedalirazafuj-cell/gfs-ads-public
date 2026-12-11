<?php
/** ONE-TIME GaN charger campaign build (11 Dec 2026). Delete after use. */
declare(strict_types=1);
require __DIR__ . '/app_bootstrap.php';
header('Content-Type: text/plain; charset=utf-8');
if (!hash_equals('874c284bb12d0f2fff2b60a2fc701368', (string)($_GET['key'] ?? ''))) { http_response_code(403); exit('no'); }
$mode = (string)($_GET['mode'] ?? 'check');
$src = @file_get_contents(GFS_ADS_HOME . '/src/MetaAdsClient.php') ?: '';
echo 'client_has_thumbnail: ' . (strpos($src, "image_url") !== false ? 'yes' : 'no') . "\n";
echo 'client_has_lifetime: ' . (strpos($src, "lifetime_budget") !== false ? 'yes' : 'no') . "\n";
if ($mode === 'check') exit;

$token = (string)cfg('meta.access_token', '');
$acct  = 'act_' . (string)cfg('meta.ad_account_id', '');
$ver   = (string)cfg('meta.api_version', 'v21.0');
function req(string $method, string $path, array $params = []): array {
    global $token, $ver;
    $url = "https://graph.facebook.com/$ver$path";
    $params['access_token'] = $token;
    $ch = curl_init();
    if ($method === 'GET') { $url .= '?' . http_build_query($params); }
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300]);
    if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $params); }
    if ($method === 'DELETE') { curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE'); curl_setopt($ch, CURLOPT_POSTFIELDS, $params); }
    $body = curl_exec($ch); curl_close($ch);
    $d = json_decode((string)$body, true);
    return is_array($d) ? $d : ['error' => ['message' => 'bad response']];
}
function show(string $label, array $r): void {
    echo $label . ': ' . (isset($r['error']) ? 'ERROR ' . json_encode($r['error']) : json_encode($r)) . "\n";
}

if ($mode === 'delete') {
    foreach (['52719150698017','52719150985817','52719151343417','52719151914417','52719152843417'] as $cid) {
        $ads = req('GET', "/$cid/ads", ['fields' => 'id,status', 'limit' => 50]);
        $ins = req('GET', "/$cid/insights", ['fields' => 'spend']);
        $n = count($ads['data'] ?? []);
        $spend = $ins['data'][0]['spend'] ?? '0';
        echo "$cid ads=$n spend=$spend\n";
        if ($n === 0 && (float)$spend == 0.0) show("delete $cid", req('DELETE', "/$cid"));
        else echo "SKIP delete $cid (not empty)\n";
    }
    exit;
}
if ($mode !== 'build') exit('unknown mode');

// Creatives from library
$pdo = Database::pdo();
$rows = $pdo->query("SELECT id,title,file_name FROM creatives WHERE id IN (179,180,181,182) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $r) echo "creative {$r['id']}: {$r['title']} file={$r['file_name']} exists=" . (is_file(GFS_ADS_HOME . '/storage/uploads/' . $r['file_name']) ? 'yes' : 'NO') . "\n";
if (count($rows) !== 4) exit("library rows missing\n");

// Campaign: CBO lifetime SAR 80, PAUSED
$c = req('POST', "/$acct/campaigns", [
    'name' => 'GaN Charger — CBO — Dec 2026', 'objective' => 'OUTCOME_SALES', 'status' => 'PAUSED',
    'special_ad_categories' => '[]', 'lifetime_budget' => 8000, 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP',
]);
show('campaign', $c);
if (empty($c['id'])) exit;
$cid = $c['id'];

// Ad set PAUSED, 5 countries, 12–14 Dec 2026 Asia/Qatar
$targeting = ['geo_locations' => ['countries' => ['SA','AE','QA','KW','OM']],
    'age_min' => 18, 'age_max' => 65, 'targeting_automation' => ['advantage_audience' => 1]];
$a = req('POST', "/$acct/adsets", [
    'name' => 'Portable GaN Flash Fast Charger — Gulf — Sales', 'campaign_id' => $cid, 'status' => 'PAUSED',
    'billing_event' => 'IMPRESSIONS', 'optimization_goal' => 'OFFSITE_CONVERSIONS',
    'promoted_object' => json_encode(['pixel_id' => '1833176984553381', 'custom_event_type' => 'PURCHASE']),
    'targeting' => json_encode($targeting),
    'start_time' => '2026-12-12T00:00:00+0300', 'end_time' => '2026-12-14T23:59:00+0300',
]);
show('adset', $a);
if (empty($a['id'])) exit;
$asid = $a['id'];

$pageId = (string)cfg('meta.page_id', '');
if ($pageId === '') { $p = req('GET', "/$acct/promote_pages", ['fields' => 'id,name']); $pageId = $p['data'][0]['id'] ?? ''; }
echo "page: $pageId\n";
$ig = (string)cfg('meta.instagram_actor_id', '');
$text = 'شاحن GaN فائق السرعة 120W مع كابلات مدمجة USB-C وLightning — اشحن جهازين في وقت واحد. شحن مجاني والدفع عند الاستلام.';
$head = 'شاحن GaN 120W فائق السرعة';
$n = 0;
foreach ($rows as $r) {
    $n++;
    $file = GFS_ADS_HOME . '/storage/uploads/' . $r['file_name'];
    $v = req('POST', "/$acct/advideos", ['title' => $r['title'], 'source' => new CURLFile($file)]);
    show("video$n", $v);
    if (empty($v['id'])) continue;
    $vid = $v['id']; $pic = '';
    for ($i = 0; $i < 12; $i++) {
        $pr = req('GET', "/$vid", ['fields' => 'picture,status']);
        if (!empty($pr['picture'])) { $pic = $pr['picture']; break; }
        sleep(5);
    }
    echo "video$n thumbnail: " . ($pic ? 'yes' : 'NO') . "\n";
    $vd = ['video_id' => $vid, 'message' => $text, 'title' => $head,
        'call_to_action' => ['type' => 'SHOP_NOW', 'value' => ['link' => 'https://globalfreesouq.com/products/portable-gan-flash-fast-charger']]];
    if ($pic) $vd['image_url'] = $pic;
    $spec = ['page_id' => $pageId, 'video_data' => $vd];
    if ($ig !== '') $spec['instagram_actor_id'] = $ig;
    $cr = req('POST', "/$acct/adcreatives", ['name' => 'Portable GaN Flash Fast Charger — Creative ' . $n, 'object_story_spec' => json_encode($spec)]);
    show("creative$n", $cr);
    if (empty($cr['id'])) continue;
    $ad = req('POST', "/$acct/ads", ['name' => 'Portable GaN Flash Fast Charger — Ad ' . $n, 'adset_id' => $asid,
        'creative' => json_encode(['creative_id' => $cr['id']]), 'status' => 'PAUSED']);
    show("ad$n", $ad);
}
// Verify
show('verify_campaign', req('GET', "/$cid", ['fields' => 'name,status,effective_status,lifetime_budget,daily_budget']));
show('verify_ads', req('GET', "/$cid/ads", ['fields' => 'id,name,status,effective_status', 'limit' => 50]));
echo "DONE campaign=$cid adset=$asid\n";
