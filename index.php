<?php
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireLogin();

$metaStatus   = platform_status('meta');
$tiktokStatus = platform_status('tiktok');

$dbReady = true;
$totals = ['spend' => 0.0, 'results' => 0.0, 'impressions' => 0, 'clicks' => 0];
$byPlatform = ['meta' => null, 'tiktok' => null];
$recentRows = ['meta' => [], 'tiktok' => []];
$localCampaigns = [];

try {
    $pdo = Database::pdo();
    $since = date('Y-m-d', strtotime('-30 days'));

    $stmt = $pdo->prepare(
        'SELECT platform,
                COALESCE(SUM(spend),0) AS spend,
                COALESCE(SUM(results),0) AS results,
                COALESCE(SUM(impressions),0) AS impressions,
                COALESCE(SUM(clicks),0) AS clicks
           FROM campaign_daily_stats WHERE stat_date >= ? GROUP BY platform'
    );
    $stmt->execute([$since]);
    foreach ($stmt->fetchAll() as $r) {
        $byPlatform[$r['platform']] = $r;
        $totals['spend']       += (float)$r['spend'];
        $totals['results']     += (float)$r['results'];
        $totals['impressions'] += (int)$r['impressions'];
        $totals['clicks']      += (int)$r['clicks'];
    }

    $stmt = $pdo->prepare(
        'SELECT campaign_name, stat_date, impressions, clicks, spend, currency, results
           FROM campaign_daily_stats WHERE platform = ? AND stat_date >= ?
          ORDER BY stat_date DESC, spend DESC LIMIT 15'
    );
    foreach (['meta', 'tiktok'] as $p) {
        $stmt->execute([$p, $since]);
        $recentRows[$p] = $stmt->fetchAll();
    }

    $localCampaigns = $pdo->query(
        'SELECT c.*, cr.title AS creative_title
           FROM campaigns c LEFT JOIN creatives cr ON cr.id = c.creative_id
          ORDER BY c.created_at DESC LIMIT 25'
    )->fetchAll();
} catch (Throwable $ex) {
    $dbReady = false;
}

function money(float $v): string { return number_format($v, 2); }
function cpp(float $spend, float $results): string
{
    return $results > 0 ? number_format($spend / $results, 2) : '—';
}

/* Daily-spend chart data — aggregated from the rows already loaded above
   (pure presentation: CSS bars, no JavaScript, CSP-safe height classes). */
$chartDays = [];
foreach (['meta', 'tiktok'] as $p) {
    foreach ($recentRows[$p] as $r) {
        $d = $r['stat_date'];
        $chartDays[$d][$p] = ($chartDays[$d][$p] ?? 0.0) + (float)$r['spend'];
    }
}
ksort($chartDays);
$chartDays = array_slice($chartDays, -14, 14, true);
$chartMax = 0.0;
foreach ($chartDays as $vals) {
    $chartMax = max($chartMax, (float)($vals['meta'] ?? 0), (float)($vals['tiktok'] ?? 0));
}
function bar_class(float $v, float $max): string
{
    if ($max <= 0 || $v <= 0) return 'h-0';
    $pct = (int)(round(($v / $max) * 20) * 5);
    return 'h-' . max(5, min(100, $pct));
}

$pageTitle = 'Dashboard';
require __DIR__ . '/_header.php';
?>

<?php if (!$dbReady): ?>
<div class="alert">The database is not set up yet. Import <code>sql/schema.sql</code> and fill in <code>private/config.php</code> (see README.md).</div>
<?php endif; ?>

<?php if ($user['role'] === 'main'): ?>
<section class="card create-panel">
    <h2>Create a campaign</h2>
    <p class="muted">Choose where it will run. Every campaign is prepared <strong>paused</strong> and launches only after your approval.</p>
    <div class="create-choices">
        <a class="btn btn-gold" href="campaign_new.php?run=both">Both platforms — Meta + TikTok</a>
        <a class="btn btn-navy" href="campaign_new.php?run=meta">Meta only</a>
        <a class="btn btn-navy" href="campaign_new.php?run=tiktok">TikTok only</a>
    </div>
</section>
<?php endif; ?>

<section class="grid grid-2">
    <?php foreach (['meta' => ['Meta', 'Facebook + Instagram', $metaStatus, 'facebook.svg'], 'tiktok' => ['TikTok', '', $tiktokStatus, 'tiktok.svg']] as $key => [$label, $sub, $st, $logoFile]): ?>
    <div class="card platform-card">
        <div class="platform-head">
            <div class="platform-title">
                <img class="platform-logo" src="assets/img/<?= e($logoFile) ?>" alt="">
                <h2><?= e($label) ?><?php if ($sub): ?> <span class="small-en"><?= e($sub) ?></span><?php endif; ?></h2>
            </div>
            <span class="badge <?= $st['connected'] ? 'badge-ok' : 'badge-wait' ?>">
                <?= $st['connected'] ? 'Connected' : 'Awaiting connection' ?>
            </span>
        </div>
        <?php if ($st['row']): ?>
        <p class="muted">
            Account: <?= e($st['row']['account_name'] ?? '') ?>
            <?php if ($st['row']['account_id']): ?> <span class="latin">(<?= e($st['row']['account_id']) ?>)</span><?php endif; ?><br>
            Last sync: <?= e($st['row']['last_sync_at'] ?? 'not synced yet') ?>
        </p>
        <?php endif; ?>
        <?php $bp = $byPlatform[$key]; ?>
        <div class="stat-grid">
            <div class="stat hero"><div class="num"><?= $bp ? money((float)$bp['spend']) : '0.00' ?></div><div class="lbl">Spend — last 30 days</div></div>
            <div class="stat"><div class="num"><?= $bp ? money((float)$bp['results']) : '0' ?></div><div class="lbl">Results (purchases)</div></div>
            <div class="stat"><div class="num"><?= $bp ? cpp((float)$bp['spend'], (float)$bp['results']) : '—' ?></div><div class="lbl">Cost per result</div></div>
            <div class="stat"><div class="num"><?= $bp ? number_format((int)$bp['impressions']) : '0' ?></div><div class="lbl">Impressions</div></div>
            <div class="stat"><div class="num"><?= $bp ? number_format((int)$bp['clicks']) : '0' ?></div><div class="lbl">Clicks</div></div>
            <div class="stat"><div class="num"><?= $bp && (int)$bp['impressions'] > 0 ? number_format(((int)$bp['clicks'] / (int)$bp['impressions']) * 100, 1) . '%' : '—' ?></div><div class="lbl">Click-through rate</div></div>
        </div>
        <?php if (!$st['connected']): ?>
        <div class="pending">
            <div class="pending-title">Not connected yet — token pending</div>
            <p>This platform is fully built into the dashboard. Its figures will appear here, and campaign creation on it will open automatically, as soon as its connection token is added. Nothing is broken — this step is simply waiting on the platform's approval.</p>
        </div>
        <?php endif; ?>
        <p class="campaigns-link"><a href="campaigns.php?platform=<?= e($key) ?>">View campaigns →</a></p>
    </div>
    <?php endforeach; ?>
</section>

<section class="grid grid-2">
    <?php foreach (['google' => ['Google', 'Search · YouTube · Shopping', 'google.svg', ''], 'snapchat' => ['Snapchat', '', 'snapchat.svg', 'snap-logo']] as [$label, $sub, $logoFile, $logoClass]): ?>
    <div class="card platform-card soon-card">
        <div class="platform-head">
            <div class="platform-title">
                <img class="platform-logo <?= e($logoClass) ?>" src="assets/img/<?= e($logoFile) ?>" alt="">
                <h2><?= e($label) ?><?php if ($sub): ?> <span class="small-en"><?= e($sub) ?></span><?php endif; ?></h2>
            </div>
            <span class="badge badge-wait">Coming soon</span>
        </div>
        <div class="pending">
            <div class="pending-title">Reserved for future campaigns</div>
            <p>This platform is designed into the dashboard from the start. When we begin advertising on <?= e($label) ?>, its figures and campaign creation will open here, in this same design — nothing will need to be rebuilt.</p>
        </div>
    </div>
    <?php endforeach; ?>
</section>

<section class="card">
    <h2>Combined — both platforms together, last 30 days</h2>
    <div class="stat-grid">
        <div class="stat hero"><div class="num"><?= money($totals['spend']) ?></div><div class="lbl">Total spend</div></div>
        <div class="stat hero"><div class="num"><?= money($totals['results']) ?></div><div class="lbl">Total results</div></div>
        <div class="stat"><div class="num"><?= cpp($totals['spend'], $totals['results']) ?></div><div class="lbl">Average cost per result</div></div>
        <div class="stat"><div class="num"><?= number_format($totals['impressions']) ?></div><div class="lbl">Impressions</div></div>
        <div class="stat"><div class="num"><?= number_format($totals['clicks']) ?></div><div class="lbl">Clicks</div></div>
        <div class="stat"><div class="num"><?= $totals['impressions'] > 0 ? number_format(($totals['clicks'] / $totals['impressions']) * 100, 1) . '%' : '—' ?></div><div class="lbl">Click-through rate</div></div>
    </div>
    <p class="muted">Each platform has its own currency (Meta: Saudi Riyal · TikTok: Qatari Riyal). Compare the cost per result on each platform's card above before moving budget between the two platforms.</p>
</section>

<?php if ($chartDays): ?>
<section class="card">
    <h2>Daily spend — last <?= count($chartDays) ?> days</h2>
    <div class="chart">
        <?php foreach ($chartDays as $day => $vals): ?>
        <div class="col">
            <span class="val"><?= isset($vals['meta']) ? money((float)$vals['meta']) : '' ?></span>
            <div class="bar navy <?= bar_class((float)($vals['meta'] ?? 0), $chartMax) ?>"></div>
            <span class="val"><?= isset($vals['tiktok']) ? money((float)$vals['tiktok']) : '' ?></span>
            <div class="bar <?= bar_class((float)($vals['tiktok'] ?? 0), $chartMax) ?>"></div>
            <span class="day"><?= e(date('d/m', strtotime($day))) ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="legend">
        <span><span class="dot dot-navy"></span>Meta</span>
        <span><span class="dot dot-gold"></span>TikTok</span>
    </div>
</section>
<?php endif; ?>

<?php foreach (['meta' => 'Meta — latest daily results', 'tiktok' => 'TikTok — latest daily results'] as $key => $label): ?>
<section class="card">
    <h2><?= e($label) ?></h2>
    <?php if (!$recentRows[$key]): ?>
        <div class="pending">
            <div class="pending-title">No data yet</div>
            <p><?= $key === 'meta'
                ? ($metaStatus['connected'] ? 'Daily results will appear here as soon as syncing starts.' : 'Results will appear here as soon as the Meta connection is complete.')
                : ($tiktokStatus['connected'] ? 'Daily results will appear here as soon as syncing starts.' : 'Results will appear here as soon as the TikTok connection is complete.') ?></p>
        </div>
    <?php else: ?>
    <div class="table-scroll">
    <table class="mini">
        <tr><th>Date</th><th>Campaign</th><th>Spend</th><th>Results</th><th>Cost per result</th><th>Impressions</th><th>Clicks</th></tr>
        <?php foreach ($recentRows[$key] as $r): ?>
        <tr>
            <td><?= e($r['stat_date']) ?></td>
            <td><?= e($r['campaign_name']) ?></td>
            <td><?= money((float)$r['spend']) ?> <?= e($r['currency']) ?></td>
            <td><?= money((float)$r['results']) ?></td>
            <td><?= cpp((float)$r['spend'], (float)$r['results']) ?></td>
            <td><?= number_format((int)$r['impressions']) ?></td>
            <td><?= number_format((int)$r['clicks']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
</section>
<?php endforeach; ?>

<section class="card">
    <h2>Campaigns prepared in this dashboard</h2>
    <?php if (!$localCampaigns): ?>
        <p class="muted">No campaigns yet.<?php if ($user['role'] === 'main'): ?> Use the "+ New Campaign" button to prepare your first campaign — it is saved as a draft and only ever reaches a platform paused, after approval.<?php endif; ?></p>
    <?php else: ?>
    <div class="table-scroll">
    <table class="mini">
        <tr><th>Prepared on</th><th>Platform</th><th>Name</th><th>Product</th><th>Countries</th><th>Daily budget</th><th>Video</th><th>Status</th><?php if ($user['role'] === 'main'): ?><th>Actions</th><?php endif; ?></tr>
        <?php foreach ($localCampaigns as $c): ?>
        <tr>
            <td><?= e($c['created_at']) ?></td>
            <td><?= $c['platform'] === 'meta' ? 'Meta' : 'TikTok' ?></td>
            <td><?= e($c['name']) ?></td>
            <td><?= e($c['product']) ?></td>
            <td><?= e($c['countries']) ?></td>
            <td><?= money((float)$c['daily_budget']) ?> <?= e($c['currency']) ?></td>
            <td><?= e($c['creative_title'] ?? '—') ?></td>
            <td><?php if ($c['status'] === 'awaiting_connection'): ?><span class="badge badge-wait">Awaiting connection</span><?php elseif ($c['status'] === 'paused'): ?><span class="badge badge-ok">Paused — ready</span><?php else: ?><span class="badge badge-wait"><?= e($c['status']) ?></span><?php endif; ?></td>
            <?php if ($user['role'] === 'main'): ?>
            <td><a class="btn btn-danger btn-small" href="campaign_delete.php?id=<?= (int)$c['id'] ?>">Delete</a></td>
            <?php endif; ?>
        </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/_footer.php'; ?>
