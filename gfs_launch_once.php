<?php
// One-time keyed launch script for GaN charger campaign. Delete after use.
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

$out['before_campaign'] = gcall($ver, $token, $campaign, null, 'name,status,effective_status,daily_budget,lifetime_budget,start_time,stop_time');
$out['before_adset'] = gcall($ver, $token, $adset, null, 'name,status,effective_status,daily_budget,lifetime_budget,start_time,end_time');

// 1) Convert campaign to CBO daily SAR 80, no lifetime.
$r = gcall($ver, $token, $campaign, ['daily_budget' => '8000']);
$out['convert_daily_only'] = $r;
if (!empty($r['error'])) {
    $out['convert_daily_clear_lifetime'] = gcall($ver, $token, $campaign, ['daily_budget' => '8000', 'lifetime_budget' => '0']);
}
$chk = gcall($ver, $token, $campaign, null, 'status,effective_status,daily_budget,lifetime_budget,stop_time');
$out['after_convert_campaign'] = $chk;
if (!empty($chk['lifetime_budget']) && (int)$chk['lifetime_budget'] > 0) {
    $out['clear_lifetime_attempt'] = gcall($ver, $token, $campaign, ['lifetime_budget' => '']);
    $out['after_clear_campaign'] = gcall($ver, $token, $campaign, null, 'status,effective_status,daily_budget,lifetime_budget,stop_time');
}

// 2) Ad set: start now, clear end time.
$now = date('c');
$r = gcall($ver, $token, $adset, ['start_time' => $now, 'end_time' => '0']);
$out['adset_dates_zero'] = $r;
if (!empty($r['error'])) {
    $out['adset_dates_empty'] = gcall($ver, $token, $adset, ['start_time' => $now, 'end_time' => '']);
}
$out['after_dates_adset'] = gcall($ver, $token, $adset, null, 'status,effective_status,start_time,end_time,daily_budget,lifetime_budget');

// 3) Activate campaign, ad set, ads.
$out['activate_campaign'] = gcall($ver, $token, $campaign, ['status' => 'ACTIVE']);
$out['activate_adset'] = gcall($ver, $token, $adset, ['status' => 'ACTIVE']);
foreach ($ads as $ad) {
    $out['activate_ad_' . $ad] = gcall($ver, $token, $ad, ['status' => 'ACTIVE']);
}

// 4) Verify.
$out['final_campaign'] = gcall($ver, $token, $campaign, null, 'name,status,effective_status,daily_budget,lifetime_budget,start_time,stop_time');
$out['final_adset'] = gcall($ver, $token, $adset, null, 'name,status,effective_status,daily_budget,lifetime_budget,start_time,end_time');
foreach ($ads as $ad) {
    $out['final_ad_' . $ad] = gcall($ver, $token, $ad, null, 'name,status,effective_status');
}

header('Content-Type: application/json');
echo json_encode($out, JSON_PRETTY_PRINT);
