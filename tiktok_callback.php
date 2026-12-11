<?php
/**
 * TikTok advertiser authorisation callback.
 *
 * TikTok redirects the owner here with ?auth_code=... after he approves the
 * app. This page exchanges the code (valid 1 hour, single use) for the
 * long-term access token using the App ID/Secret the owner saved on the
 * Connections page, then stores the token in private/config.php (outside
 * the web root). The token and secret are never displayed or logged.
 */
require __DIR__ . '/app_bootstrap.php';

function tt_page(string $title, string $body, bool $ok): void
{
    $color = $ok ? '#2E7D32' : '#B71C1C';
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . ' — Global Free Souq Ads</title></head>'
        . '<body style="font-family:sans-serif;background:#12355B;color:#fff;'
        . 'display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;">'
        . '<div style="background:#fff;color:#12355B;border-radius:16px;padding:28px;'
        . 'max-width:440px;margin:16px;text-align:center;">'
        . '<h2 style="color:' . $color . ';margin-top:0;">' . e($title) . '</h2>'
        . '<p>' . e($body) . '</p>'
        . '<p><a href="connections.php" style="color:#12355B;font-weight:bold;">Back to Connections</a></p>'
        . '</div></body></html>';
    exit;
}

$authCode = trim((string)($_GET['auth_code'] ?? ''));
if ($authCode === '') {
    tt_page('No authorisation code', 'TikTok did not send an authorisation code. Please start again from the Connections page.', false);
}

$appId = (string)cfg('tiktok.app_id', '');
$secret = (string)cfg('tiktok.app_secret', '');
if ($appId === '' || $secret === '') {
    tt_page('App details missing', 'The TikTok App ID and Secret have not been saved yet. Save them on the Connections page first, then authorise again.', false);
}

$ch = curl_init('https://business-api.tiktok.com/open_api/v1.3/oauth2/access_token/');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode([
        'app_id' => $appId,
        'secret' => $secret,
        'auth_code' => $authCode,
    ]),
    CURLOPT_TIMEOUT => 30,
]);
$response = curl_exec($ch);
curl_close($ch);
$data = json_decode((string)$response, true);

if (!is_array($data) || (int)($data['code'] ?? -1) !== 0 || empty($data['data']['access_token'])) {
    $msg = is_array($data) ? (string)($data['message'] ?? 'unknown error') : 'no answer from TikTok';
    tt_page('TikTok connection failed', 'TikTok answered: ' . $msg . ' — nothing was saved. The code can only be used once; please authorise again from the Connections page.', false);
}

$token = (string)$data['data']['access_token'];
$advertiserIds = array_map('strval', (array)($data['data']['advertiser_ids'] ?? []));
$advertiserId = in_array('7715702382172422150', $advertiserIds, true)
    ? '7715702382172422150'
    : (string)($advertiserIds[0] ?? '');

$configFile = GFS_ADS_HOME . '/private/config.php';
$config = require $configFile;
$config['tiktok']['access_token'] = $token;
if ($advertiserId !== '') {
    $config['tiktok']['advertiser_id'] = $advertiserId;
}
$configContent = "<?php\nreturn " . var_export($config, true) . ";\n";
if (file_put_contents($configFile, $configContent) === false) {
    tt_page('Could not save', 'TikTok approved the connection, but the settings file could not be written on the server. Please tell MIR.', false);
}
$backupDir = dirname(GFS_ADS_HOME) . '/gfs-backup';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0775, true);
}
@file_put_contents($backupDir . '/config.php', $configContent);

try {
    $stmt = Database::pdo()->prepare(
        "UPDATE platform_connections
            SET status = 'connected', account_id = ?, last_sync_at = NOW(),
                note = 'TikTok authorisation completed via dashboard callback.'
          WHERE platform = 'tiktok'"
    );
    $stmt->execute([$advertiserId]);
} catch (Throwable $ignored) {
    // The config is what matters; the status row is cosmetic.
}

tt_page('TikTok connected', 'The authorisation is complete and the token is saved on this server. Advertiser account: ' . $advertiserId . '. You can close this page.', true);
