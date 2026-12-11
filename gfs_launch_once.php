<?php
// One-time keyed launch script v2: activate campaign + ad set (ads already ACTIVE).
declare(strict_types=1);
if (!hash_equals('0b483670c8d13b3668bc7a4c776b73ee', (string)($_GET['k'] ?? ''))) {
    http_response_code(404);
    exit('not found');
}
require __DIR__ . '/app_bootstrap.php';

$token = (string)cfg('meta.access_token', '');
$ver = (string)cfg('meta.api_version', 'v21.0');
$campaign = '52719153061617';
$adset = '52719153069617';
$ads = ['52719154678817', '52719154685017', '52719154694017', '52719154705817'];
$out = [];

function gcall(string $ver, string $token, string $id, ?array $post, string $fields = ''): array {
    $url = "https://graph.facebook.com/$ver/$id";
    $ch = curl_init();
    if ($post === null) {
        $url .= '?fields=' . urlencode($fields) . '&access_token=' . urlencode($token);
        curl_setopt($ch, CURLOPT_URL, $url);
    } else {
        $post['access_token'] = $token;
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);
    $body = curl_exec($ch);
    curl_close($ch);
    $j = json_decode((string)$body, true);
    return is_array($j) ? $j : ['raw' => $body];
}

foreach ([['campaign', $campaign], ['adset', $adset]] as [$label, $id]) {
    for ($try = 1; $try <= 4; $try++) {
        $r = gcall($ver, $token, $id, ['status' => 'ACTIVE']);
        $out["activate_{$label}_try$try"] = $r;
        if (empty($r['error'])) break;
        sleep(35);
    }
    sleep(5);
}

$out['final_campaign'] = gcall($ver, $token, $campaign, null, 'name,status,effective_status,daily_budget,lifetime_budget,start_time,stop_time');
sleep(3);
$out['final_adset'] = gcall($ver, $token, $adset, null, 'name,status,effective_status,daily_budget,lifetime_budget,start_time,end_time');
foreach ($ads as $ad) {
    sleep(2);
    $out['final_ad_' . $ad] = gcall($ver, $token, $ad, null, 'name,status,effective_status');
}

header('Content-Type: application/json');
echo json_encode($out, JSON_PRETTY_PRINT);
