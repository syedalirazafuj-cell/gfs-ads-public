<?php
/**
 * Connections — where the owner connects a platform token (Main account only).
 *
 * The token is pasted HERE by the owner, on his own server: it is written
 * straight into private/config.php (outside the web root) and is NEVER
 * displayed back, logged, or sent anywhere else. After saving, the page runs
 * one live read-only test against the platform API and reports the result.
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireLogin();

$pageTitle = 'Connections';
$message = null;
$messageOk = null;

$metaStatus = platform_status('meta');
$metaAccount = (string)cfg('meta.ad_account_id', '');
if ($metaAccount === '') {
    $metaAccount = '1804827687205315';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($user['role'] ?? '') === 'main') {
    Csrf::verify();
    $token = trim((string)($_POST['meta_token'] ?? ''));
    $accountId = preg_replace('/\D+/', '', (string)($_POST['meta_account_id'] ?? ''));

    if ($token === '' || $accountId === '') {
        $message = 'Please paste the token and keep the ad account ID filled in.';
        $messageOk = false;
    } else {
        $configFile = GFS_ADS_HOME . '/private/config.php';
        $config = require $configFile;
        $config['meta']['access_token'] = $token;
        $config['meta']['ad_account_id'] = $accountId;
        $configContent = "<?php\nreturn " . var_export($config, true) . ";\n";
        $written = file_put_contents($configFile, $configContent);
        if ($written === false) {
            $message = 'The settings file could not be written on the server. Nothing was saved.';
            $messageOk = false;
        } else {
            // Keep the self-protection backup in step (see src/bootstrap.php):
            // the same content goes to <parent of the app home>/gfs-backup/,
            // outside both deployment trees, so a wiped settings file can be
            // restored automatically. Best effort — the live config above is
            // what matters; the backup content is never logged or displayed.
            $backupDir = dirname(GFS_ADS_HOME) . '/gfs-backup';
            if (!is_dir($backupDir)) {
                @mkdir($backupDir, 0775, true);
            }
            @file_put_contents($backupDir . '/config.php', $configContent);
            $GLOBALS['gfs_config'] = $config;
            // One live, read-only test: last 7 days of campaign insights.
            $client = new MetaAdsClient();
            $test = $client->getAccountInsights(date('Y-m-d', strtotime('-7 days')), date('Y-m-d'));
            if (!empty($test['ok'])) {
                $rows = is_array($test['data']['data'] ?? null) ? count($test['data']['data']) : 0;
                try {
                    $stmt = Database::pdo()->prepare(
                        "UPDATE platform_connections
                            SET status = 'connected', account_id = ?, last_sync_at = NOW(),
                                note = 'Token saved from the dashboard Connections page; live test OK.'
                          WHERE platform = 'meta'"
                    );
                    $stmt->execute([$accountId]);
                } catch (Throwable $ignored) {
                    // The config is what matters; the status row is cosmetic.
                }
                $message = 'Meta is connected. The live test read your ad account successfully (' . $rows . ' campaign rows in the last 7 days).';
                $messageOk = true;
                $metaStatus = platform_status('meta');
            } else {
                $message = 'The token was saved, but Meta answered: ' . (string)($test['error'] ?? 'unknown error')
                    . ' — the dashboard will show Meta as not connected until a working token is saved.';
                $messageOk = false;
            }
        }
    }
}

require __DIR__ . '/_header.php';
?>

<?php if ($message !== null): ?>
<div class="card" style="border:2px solid <?= $messageOk ? '#2E7D32' : '#C9A227' ?>; margin-bottom:14px;">
    <strong><?= $messageOk ? 'Done' : 'Note' ?>:</strong> <?= e($message) ?>
</div>
<?php endif; ?>

<section class="card">
    <div class="platform-head">
        <div class="platform-title">
            <img class="platform-logo" src="assets/img/facebook.svg" alt="">
            <h2>Meta <span class="small-en">Facebook + Instagram</span></h2>
        </div>
        <?php if ($metaStatus['connected']): ?>
            <span class="badge badge-ok">Connected</span>
        <?php else: ?>
            <span class="badge badge-wait">Awaiting connection</span>
        <?php endif; ?>
    </div>
    <p>Ad account: <strong>Global Free Souq KSA (<?= e($metaAccount) ?>)</strong></p>

    <?php if (($user['role'] ?? '') !== 'main'): ?>
        <div class="pending">
            <div class="pending-title">Main account only</div>
            <p>Connecting a platform token can only be done from the Main account.</p>
        </div>
    <?php else: ?>
    <form method="post" action="connections.php" class="form">
        <?= Csrf::field() ?>
        <div class="field">
            <label for="meta_token">Meta token (System User token from Business Settings)</label>
            <input type="password" id="meta_token" name="meta_token" autocomplete="off"
                   placeholder="<?= $metaStatus['token_present'] ? 'A token is already saved — paste a new one only to replace it' : 'Paste the token here' ?>">
            <div class="hint">The token is written to the private settings file on this server only. It is never shown again after saving.</div>
        </div>
        <div class="field">
            <label for="meta_account_id">Ad account ID (numbers only)</label>
            <input type="text" id="meta_account_id" name="meta_account_id" value="<?= e($metaAccount) ?>" inputmode="numeric">
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-gold">Save &amp; test connection</button>
        </div>
    </form>
    <?php endif; ?>
</section>

<section class="card soon-card">
    <div class="platform-head">
        <div class="platform-title">
            <img class="platform-logo" src="assets/img/tiktok.svg" alt="">
            <h2>TikTok</h2>
        </div>
        <span class="badge badge-wait">Awaiting connection</span>
    </div>
    <div class="pending">
        <div class="pending-title">Developer approval pending</div>
        <p>TikTok connects the same way — one token, saved here — as soon as the TikTok developer application is approved and the advertiser authorisation is done. Nothing else needs to change.</p>
    </div>
</section>

<?php require __DIR__ . '/_footer.php'; ?>
