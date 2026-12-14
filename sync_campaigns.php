<?php
declare(strict_types=1);
// Campaign discovery sync (CLI only, run from cron alongside pull_stats.php).
// pull_stats.php only upserts rows returned by the platforms' reporting APIs,
// so a newly created campaign with no delivery yet never appears on the
// campaigns page (which lists campaign_daily_stats), and it never updates
// platform_connections.last_sync_at. This script lists every campaign in the
// connected ad accounts, ensures a row for today exists for each one
// (without overwriting metrics), and stamps last_sync_at on success.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/app_bootstrap.php';

function http_json(string $url, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $decoded = is_string($body) ? json_decode($body, true) : null;
    return [$status, is_array($decoded) ? $decoded : []];
}

function account_id_for(PDO $pdo, string $platform): string
{
    $stmt = $pdo->prepare('SELECT account_id FROM platform_connections WHERE platform = ? LIMIT 1');
    $stmt->execute([$platform]);
    return (string) ($stmt->fetchColumn() ?: '');
}

function currency_for(PDO $pdo, string $platform): string
{
    $stmt = $pdo->prepare('SELECT currency FROM campaign_daily_stats WHERE platform = ? AND currency <> \'\' LIMIT 1');
    $stmt->execute([$platform]);
    return (string) ($stmt->fetchColumn() ?: 'QAR');
}

function ensure_campaign(PDO $pdo, string $platform, string $accountId, string $campaignId, string $name, string $status, string $currency): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO campaign_daily_stats '
        . '(platform, campaign_id, campaign_name, status, stat_date, impressions, clicks, spend, results, currency) '
        . 'VALUES (?, ?, ?, ?, ?, 0, 0, 0, 0, ?) '
        . 'ON DUPLICATE KEY UPDATE campaign_name = VALUES(campaign_name), status = VALUES(status)'
    );
    $stmt->execute([$platform, $campaignId, $name, $status, date('Y-m-d'), $currency]);
}

function mark_synced(PDO $pdo, string $platform): void
{
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare('UPDATE platform_connections SET last_sync_at = ?, updated_at = ? WHERE platform = ?');
    $stmt->execute([$now, $now, $platform]);
}

$pdo = Database::pdo();

// --- TikTok: list all campaigns in the connected advertiser account ---
try {
    $token = (string) (cfg('tiktok.access_token') ?? '');
    $advertiserId = (string) (cfg('tiktok.advertiser_id') ?? '');
    if ($advertiserId === '') {
        $advertiserId = account_id_for($pdo, 'tiktok');
    }
    if ($token === '' || $advertiserId === '') {
        echo "TikTok: skipped (missing token or advertiser id)\n";
    } else {
        $currency = currency_for($pdo, 'tiktok');
        $found = 0;
        $page = 1;
        do {
            $url = 'https://business-api.tiktok.com/open_api/v1.3/campaign/get/?'
                . http_build_query(['advertiser_id' => $advertiserId, 'page' => $page, 'page_size' => 100]);
            [$status, $data] = http_json($url, ['Access-Token: ' . $token, 'Content-Type: application/json']);
            if ($status !== 200 || (int) ($data['code'] ?? -1) !== 0) {
                echo 'TikTok: campaign list failed (HTTP ' . $status . ', code ' . ($data['code'] ?? '?') . '): '
                    . (string) ($data['message'] ?? 'unknown error') . "\n";
                $found = -1;
                break;
            }
            $list = $data['data']['list'] ?? [];
            foreach ($list as $campaign) {
                $campaignId = (string) ($campaign['campaign_id'] ?? '');
                if ($campaignId === '') {
                    continue;
                }
                $name = (string) ($campaign['campaign_name'] ?? $campaignId);
                $campaignStatus = (string) ($campaign['operation_status'] ?? $campaign['status'] ?? '');
                ensure_campaign($pdo, 'tiktok', $advertiserId, $campaignId, $name, $campaignStatus, $currency);
                $found++;
                echo 'TikTok campaign: ' . $campaignId . ' | ' . $name . ' | ' . $campaignStatus . "\n";
            }
            $totalPage = (int) ($data['data']['page_info']['total_page'] ?? 1);
            $page++;
        } while ($page <= $totalPage);
        if ($found >= 0) {
            mark_synced($pdo, 'tiktok');
            echo 'TikTok: ' . $found . " campaign(s) ensured for today, last_sync_at updated\n";
        }
    }
} catch (Throwable $e) {
    echo 'TikTok: error (' . get_class($e) . ': ' . $e->getMessage() . ")\n";
}

// --- Meta: list all campaigns in the connected ad account ---
try {
    $token = (string) (cfg('meta.access_token') ?? '');
    $accountId = (string) (cfg('meta.ad_account_id') ?? '');
    if ($accountId === '') {
        $accountId = account_id_for($pdo, 'meta');
    }
    $accountId = preg_replace('/^act_/', '', $accountId);
    if ($token === '' || $accountId === '') {
        echo "Meta: skipped (missing token or ad account id)\n";
    } else {
        $currency = currency_for($pdo, 'meta');
        $found = 0;
        $url = 'https://graph.facebook.com/v21.0/act_' . $accountId . '/campaigns?'
            . http_build_query(['fields' => 'id,name,effective_status', 'limit' => 200, 'access_token' => $token]);
        while ($url !== '') {
            [$status, $data] = http_json($url);
            if ($status !== 200 || isset($data['error'])) {
                echo 'Meta: campaign list failed (HTTP ' . $status . '): '
                    . (string) ($data['error']['message'] ?? 'unknown error') . "\n";
                $found = -1;
                break;
            }
            foreach (($data['data'] ?? []) as $campaign) {
                $campaignId = (string) ($campaign['id'] ?? '');
                if ($campaignId === '') {
                    continue;
                }
                $name = (string) ($campaign['name'] ?? $campaignId);
                $campaignStatus = (string) ($campaign['effective_status'] ?? '');
                ensure_campaign($pdo, 'meta', $accountId, $campaignId, $name, $campaignStatus, $currency);
                $found++;
                echo 'Meta campaign: ' . $campaignId . ' | ' . $name . ' | ' . $campaignStatus . "\n";
            }
            $url = (string) ($data['paging']['next'] ?? '');
        }
        if ($found >= 0) {
            mark_synced($pdo, 'meta');
            echo 'Meta: ' . $found . " campaign(s) ensured for today, last_sync_at updated\n";
        }
    }
} catch (Throwable $e) {
    echo 'Meta: error (' . get_class($e) . ': ' . $e->getMessage() . ")\n";
}

echo 'sync_campaigns done at ' . date('Y-m-d H:i:s') . "\n";
