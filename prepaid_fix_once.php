<?php
declare(strict_types=1);
require __DIR__ . '/app_bootstrap.php';
header('Content-Type: application/json');
$KEY = 'cb770771b47bcc1c3c3910e0aa5a96c5';
if (!hash_equals($KEY, (string)($_GET['key'] ?? ''))) { http_response_code(404); exit('{}'); }
$mode = (string)($_GET['mode'] ?? 'check');
$token = (string)cfg('meta.access_token', '');
$acct = (string)cfg('meta.ad_account_id', '');
$ver = (string)cfg('meta.api_version', 'v21.0');
function req($method, $path, $params = []) {
    global $token, $ver;
    $url = 'https://graph.facebook.com/' . $ver . $path;
    $params['access_token'] = $token;
    $ch = curl_init();
    if ($method === 'GET') { $url .= '?' . http_build_query($params); }
    else { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params)); }
    curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
    $body = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return ['code' => $code, 'data' => json_decode((string)$body, true)];
}
$fields = 'id,name,status,effective_status,creative{id,name,object_story_spec}';
$pre = req('GET', '/52718126068217/ads', ['fields' => $fields, 'limit' => 50]);
$cod = req('GET', '/52715781431217/ads', ['fields' => $fields, 'limit' => 100]);
$out = ['prepaid_ads' => [], 'tea67_ads' => []];
foreach (($pre['data']['data'] ?? []) as $a) {
    $out['prepaid_ads'][] = ['id' => $a['id'], 'name' => $a['name'], 'status' => $a['status'] ?? null,
        'effective_status' => $a['effective_status'] ?? null, 'creative_id' => $a['creative']['id'] ?? null];
}
$tea = null;
foreach (($cod['data']['data'] ?? []) as $a) {
    if (preg_match('/Tea\s*[67]\b/i', $a['name'])) {
        $vd = $a['creative']['object_story_spec']['video_data'] ?? [];
        $out['tea67_ads'][] = ['id' => $a['id'], 'name' => $a['name'], 'status' => $a['status'] ?? null,
            'effective_status' => $a['effective_status'] ?? null, 'video_id' => $vd['video_id'] ?? null];
        if (preg_match('/Tea\s*6\b/i', $a['name']) && !empty($vd['video_id'])) $tea = $a;
    }
}
if ($mode !== 'apply') { echo json_encode($out, JSON_UNESCAPED_UNICODE); exit; }
// ---- apply ----
foreach (($pre['data']['data'] ?? []) as $a) {
    if ($a['name'] === 'Prepaid Tea 6') { $out['result'] = 'already_exists'; $out['new_ad'] = $a['id']; echo json_encode($out, JSON_UNESCAPED_UNICODE); exit; }
}
if ($tea === null) { $out['error'] = 'tea67_video_not_found'; echo json_encode($out); exit; }
$template = null;
foreach (($pre['data']['data'] ?? []) as $a) {
    if ($a['id'] !== '52718126068417' && ($a['effective_status'] ?? '') === 'ACTIVE') { $template = $a; break; }
}
if ($template === null) { $out['error'] = 'no_active_template_ad'; echo json_encode($out); exit; }
$tspec = $template['creative']['object_story_spec'] ?? [];
$tvd = $tspec['video_data'] ?? [];
$videoId = $tea['creative']['object_story_spec']['video_data']['video_id'];
$pic = req('GET', '/' . $videoId, ['fields' => 'picture']);
$vd = ['video_id' => $videoId];
if (!empty($pic['data']['picture'])) $vd['image_url'] = $pic['data']['picture'];
foreach (['message', 'title', 'link_description', 'call_to_action'] as $k) {
    if (isset($tvd[$k])) $vd[$k] = $tvd[$k];
}
$spec = ['page_id' => $tspec['page_id'] ?? cfg('meta.page_id', ''), 'video_data' => $vd];
if (!empty($tspec['instagram_actor_id'])) $spec['instagram_actor_id'] = $tspec['instagram_actor_id'];
$cr = req('POST', '/act_' . $acct . '/adcreatives', ['name' => 'Prepaid Tea 6 — Creative', 'object_story_spec' => json_encode($spec)]);
if (empty($cr['data']['id'])) { $out['error'] = 'creative_failed'; $out['detail'] = $cr['data']['error']['message'] ?? $cr['code']; echo json_encode($out, JSON_UNESCAPED_UNICODE); exit; }
$ad = req('POST', '/act_' . $acct . '/ads', ['name' => 'Prepaid Tea 6', 'adset_id' => '52718126068217',
    'creative' => json_encode(['creative_id' => $cr['data']['id']]), 'status' => 'ACTIVE']);
if (empty($ad['data']['id'])) { $out['error'] = 'ad_failed'; $out['detail'] = $ad['data']['error']['message'] ?? $ad['code']; echo json_encode($out, JSON_UNESCAPED_UNICODE); exit; }
$out['new_ad'] = $ad['data']['id']; $out['creative_id'] = $cr['data']['id']; $out['source_ad'] = $tea['name'];
$pause = req('POST', '/52718126068417', ['status' => 'PAUSED']);
$out['rejected_pause'] = $pause['data'];
sleep(3);
$verify = req('GET', '/52718126068217/ads', ['fields' => 'id,name,status,effective_status', 'limit' => 50]);
$out['verify'] = $verify['data']['data'] ?? [];
echo json_encode($out, JSON_UNESCAPED_UNICODE);
