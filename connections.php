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
$tiktokStatus = platform_status('tiktok');
$tiktokAppId = (string)cfg('tiktok.app_id', '');
if ($tiktokAppId === '') {
    $tiktokAppId = '7717778387124633606';
}
$tiktokSecretSaved = (string)cfg('tiktok.app_secret', '') !== '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($user['role'] ?? '') === 'main'
    && (string)($_POST['platform'] ?? '') === 'tiktok') {
    Csrf::verify();
    $appId = preg_replace('/\D+/', '', (string)($_POST['tiktok_app_id'] ?? ''));
    $appSecret = trim((string)($_POST['tiktok_app_secret'] ?? ''));

    if ($appId === '' || ($appSecret === '' && !$tiktokSecretSaved)) {
        $message = 'Please keep the App ID filled in and paste the App Secret from the TikTok developer portal.';
        $messageOk = false;
    } else {
        $configFile = GFS_ADS_HOME . '/private/config.php';
        $config = require $configFile;
        $config['tiktok']['app_id'] = $appId;
        if ($appSecret !== '') {
            $config['tiktok']['app_secret'] = $appSecret;
        }
        $configContent = "<?php\nreturn " . var_export($config, true) . ";\n";
        if (file_put_contents($configFile, $configContent) === false) {
            $message = 'The settings file could not be written on the server. Nothing was saved.';
            $messageOk = false;
        } else {
            $backupDir = dirname(GFS_ADS_HOME) . '/gfs-backup';
            if (!is_dir($backupDir)) {
                @mkdir($backupDir, 0775, true);
            }
            @file_put_contents($backupDir . '/config.php', $configContent);
            $GLOBALS['gfs_config'] = $config;
            $tiktokAppId = $appId;
            $tiktokSecretSaved = true;
            $message = 'TikTok App ID and Secret saved on this server. Now tap "Authorise TikTok account" below and approve.';
            $messageOk = true;
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($user['role'] ?? '') === 'main'
    && (string)($_POST['platform'] ?? 'meta') === 'meta') {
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

<section class="card">
    <div class="platform-head">
        <div class="platform-title">
            <img class="platform-logo" src="assets/img/tiktok.svg" alt="">
            <h2>TikTok</h2>
        </div>
        <?php if ($tiktokStatus['connected']): ?>
            <span class="badge badge-ok">Connected</span>
        <?php else: ?>
            <span class="badge badge-wait">Awaiting connection</span>
        <?php endif; ?>
    </div>
    <p>Developer app: <strong>Global Free Souq Ads Tool (<?= e($tiktokAppId) ?>)</strong> — approved.</p>

    <?php if (($user['role'] ?? '') !== 'main'): ?>
        <div class="pending">
            <div class="pending-title">Main account only</div>
            <p>Connecting TikTok can only be done from the Main account.</p>
        </div>
    <?php else: ?>
    <form method="post" action="connections.php" class="form">
        <?= Csrf::field() ?>
        <input type="hidden" name="platform" value="tiktok">
        <div class="field">
            <label for="tiktok_app_id">App ID</label>
            <input type="text" id="tiktok_app_id" name="tiktok_app_id" value="<?= e($tiktokAppId) ?>" inputmode="numeric">
        </div>
        <div class="field">
            <label for="tiktok_app_secret">App Secret (from the TikTok developer portal, Basic Information)</label>
            <input type="password" id="tiktok_app_secret" name="tiktok_app_secret" autocomplete="off"
                   placeholder="<?= $tiktokSecretSaved ? 'A secret is already saved — paste a new one only to replace it' : 'Paste the App Secret here' ?>">
            <div class="hint">The secret is written to the private settings file on this server only. It is never shown again after saving.</div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-gold">Save App ID &amp; Secret</button>
        </div>
    </form>
    <?php if ($tiktokSecretSaved && !$tiktokStatus['connected']): ?>
    <div class="form-actions" style="margin-top:14px;">
        <a class="btn btn-gold" href="https://business-api.tiktok.com/portal/auth?app_id=<?= e($tiktokAppId) ?>&amp;state=gfs&amp;redirect_uri=<?= urlencode('https://ads.globalfreesouq.com/tiktok_callback.php') ?>">Authorise TikTok account</a>
    </div>
    <div class="hint">Tap the button, sign in with the TikTok ads account, and approve. You will come back here automatically.</div>
    <?php endif; ?>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/_footer.php'; ?>
