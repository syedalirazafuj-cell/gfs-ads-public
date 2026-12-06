<?php
/**
 * New Campaign — one simple brief, prepared PAUSED.
 * MAIN role only (guests never see this page or its controls).
 *
 * Flow: the brief is saved locally (one row per chosen platform). If a
 * platform is connected, its client is asked to create the campaign in
 * PAUSED/DISABLE state and the external ID is stored. Until the token
 * phase, rows land as "awaiting_connection" — which is the truthful state.
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireMain();

$countries = ['SA' => 'Saudi Arabia', 'AE' => 'United Arab Emirates', 'OM' => 'Oman', 'QA' => 'Qatar', 'KW' => 'Kuwait', 'BH' => 'Bahrain'];
$errors = [];
$done = null;

$creatives = [];
try {
    $creatives = Database::pdo()->query('SELECT id, title, product FROM creatives ORDER BY created_at DESC')->fetchAll();
} catch (Throwable $ignored) {
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::verify();
    $product   = trim((string)($_POST['product'] ?? ''));
    $platforms = $_POST['platforms'] ?? [];
    $picked    = array_values(array_intersect((array)$_POST['countries'] ?? [], array_keys($countries)));
    $budget    = (float)($_POST['daily_budget'] ?? 0);
    $creativeId = (int)($_POST['creative_id'] ?? 0) ?: null;

    if ($product === '')            $errors[] = 'Please enter the product name.';
    if (!$platforms)                $errors[] = 'Choose where the campaign will run: Meta, TikTok, or both.';
    if (!$picked)                   $errors[] = 'Choose at least one country.';
    if ($budget <= 0)               $errors[] = 'The daily budget must be greater than zero.';

    if (!$errors) {
        $pdo = Database::pdo();
        $made = [];
        foreach ($platforms as $platform) {
            if (!in_array($platform, ['meta', 'tiktok'], true)) continue;
            $currency = $platform === 'meta' ? 'SAR' : 'QAR';
            $name = $product . ' — ' . ucfirst($platform) . ' — ' . date('M Y');
            $status = 'awaiting_connection';
            $externalId = null;

            // If the platform is live, create PAUSED/DISABLED there now.
            $client = $platform === 'meta' ? new MetaAdsClient() : new TikTokAdsClient();
            if ($client->isConfigured()) {
                $brief = [
                    'name' => $name,
                    'daily_budget' => $budget,
                    'daily_budget_minor' => (int)round($budget * 100),
                    'countries' => $picked,
                    'creative_id' => $creativeId,
                ];
                $res = $client->createCampaignDisabled($brief);
                if ($res['ok']) {
                    $status = 'paused';
                    $externalId = $res['data']['id'] ?? ($res['data']['campaign_id'] ?? null);
                } else {
                    $status = 'error';
                }
            }

            $stmt = $pdo->prepare(
                'INSERT INTO campaigns (platform, external_id, name, product, countries, daily_budget, currency, status, creative_id, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $platform, $externalId, $name, $product,
                implode(',', $picked), $budget, $currency, $status,
                $creativeId, (int)$user['id'],
            ]);
            $made[] = ucfirst($platform) . ': ' . $status;
        }
        $done = 'Campaign brief saved — ' . implode(' · ', $made) . '. Nothing is live: campaigns are always created paused and only launch after the owner\'s approval.';
    }
}

$pageTitle = 'New Campaign';
require __DIR__ . '/_header.php';

// Platform pre-selection from the dashboard's create panel:
// ?run=both (default) ticks both platforms, ?run=meta / ?run=tiktok tick one.
$run = (string)($_GET['run'] ?? 'both');
$tickMeta   = $run !== 'tiktok';
$tickTiktok = $run !== 'meta';
?>
<section class="card">
    <h1>New Campaign</h1>
    <p class="muted">One simple form. The campaign is prepared <strong>paused</strong> — it never starts by itself.</p>

    <?php foreach ($errors as $err): ?><div class="alert"><?= e($err) ?></div><?php endforeach; ?>
    <?php if ($done): ?><div class="ok"><?= e($done) ?></div><?php endif; ?>

    <form method="post" action="campaign_new.php">
        <?= Csrf::field() ?>
        <label>Product
            <input type="text" name="product" required placeholder="e.g. Ginseng Five Treasure Tea">
        </label>

        <fieldset>
            <legend>Where will the campaign run?</legend>
            <p class="picker-hint">Tick the platform list below: tick <strong>both</strong> to send the campaign to both platforms, or tick <strong>one</strong> to send it to that platform only.</p>
            <div class="platform-picker">
                <label class="platform-option"><input type="checkbox" name="platforms[]" value="meta" <?= $tickMeta ? 'checked' : '' ?>> <img class="picker-logo" src="assets/img/facebook.svg" alt=""> <span>Meta<span class="small-en">Facebook + Instagram</span></span></label>
                <label class="platform-option"><input type="checkbox" name="platforms[]" value="tiktok" <?= $tickTiktok ? 'checked' : '' ?>> <img class="picker-logo" src="assets/img/tiktok.svg" alt=""> <span>TikTok</span></label>
            </div>
        </fieldset>

        <fieldset>
            <legend>Countries</legend>
            <?php foreach ($countries as $code => $label): ?>
            <label class="check"><input type="checkbox" name="countries[]" value="<?= e($code) ?>" checked> <?= e($label) ?></label>
            <?php endforeach; ?>
        </fieldset>

        <label>Daily budget (per platform — Meta in Saudi Riyal, TikTok in Qatari Riyal)
            <input type="number" name="daily_budget" min="1" step="0.01" required placeholder="e.g. 80">
        </label>

        <label>Video (from the Creative Library)
            <select name="creative_id">
                <option value="0">— choose later —</option>
                <?php foreach ($creatives as $cr): ?>
                <option value="<?= (int)$cr['id'] ?>"><?= e($cr['title']) ?><?= $cr['product'] ? ' · ' . e($cr['product']) : '' ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <p class="muted">Need to add a video first? Open the <a href="creatives.php">Creative Library</a> and upload it there — one upload can be used on both platforms.</p>

        <button type="submit" class="btn btn-gold wide">Prepare campaign (paused)</button>
    </form>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
