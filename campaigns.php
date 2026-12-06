<?php
/**
 * Campaigns — per-campaign results for the last 30 days, one section per
 * platform, every campaign shown BY NAME with its own figures, and a
 * per-day detail view per campaign. Data comes from campaign_daily_stats,
 * filled by cron/pull_stats.php from each platform's own reporting — so
 * this covers ALL campaigns in the ad account (including ones built in
 * Ads Manager), not only campaigns prepared in this dashboard.
 * View-only page: both the Main and the Guest login may use it.
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireLogin();

function money(float $v): string { return number_format($v, 2); }
function cpp(float $spend, float $results): string
{
    return $results > 0 ? number_format($spend / $results, 2) : '—';
}
function ctr(int $clicks, int $impressions): string
{
    return $impressions > 0 ? number_format(($clicks / $impressions) * 100, 1) . '%' : '—';
}
function status_badge(string $status): string
{
    if ($status === '') {
        return '<span class="badge badge-wait">—</span>';
    }
    $ok = in_array(strtoupper($status), ['ACTIVE', 'ENABLE', 'DELIVERY_OK', 'STATUS_DELIVERY_OK'], true);
    return '<span class="badge ' . ($ok ? 'badge-ok' : 'badge-wait') . '">' . e($status) . '</span>';
}

$platforms = [
    'meta'   => ['Meta', 'Facebook + Instagram', 'facebook.svg'],
    'tiktok' => ['TikTok', '', 'tiktok.svg'],
];

$filter = (string)($_GET['platform'] ?? '');
if (!isset($platforms[$filter])) {
    $filter = '';
}
$campaignId = trim((string)($_GET['campaign_id'] ?? ''));
$since = date('Y-m-d', strtotime('-29 days'));

// ---------------------------------------------------------------- detail view
if ($campaignId !== '' && $filter !== '') {
    $pageTitle = 'Campaign detail';
    $days = [];
    try {
        $stmt = Database::pdo()->prepare(
            'SELECT stat_date, campaign_name, status, currency, spend, results, impressions, clicks
               FROM campaign_daily_stats
              WHERE platform = ? AND campaign_id = ? AND stat_date >= ?
              ORDER BY stat_date DESC'
        );
        $stmt->execute([$filter, $campaignId, $since]);
        $days = $stmt->fetchAll();
    } catch (Throwable $ignored) {
        $days = [];
    }
    [$label, $sub, $logoFile] = $platforms[$filter];
    $name = $days ? (string)$days[0]['campaign_name'] : '';
    if ($name === '') {
        $name = $campaignId;
    }
    $status   = $days ? (string)$days[0]['status'] : '';
    $currency = $days ? (string)$days[0]['currency'] : '';
    $tSpend = $tResults = 0.0;
    $tImpr = $tClicks = 0;
    foreach ($days as $d) {
        $tSpend   += (float)$d['spend'];
        $tResults += (float)$d['results'];
        $tImpr    += (int)$d['impressions'];
        $tClicks  += (int)$d['clicks'];
    }

    require __DIR__ . '/_header.php';
    ?>
    <p class="back-line"><a href="campaigns.php?platform=<?= e($filter) ?>">← Back to campaigns</a></p>

    <section class="card">
        <div class="platform-head">
            <div class="platform-title">
                <img class="platform-logo" src="assets/img/<?= e($logoFile) ?>" alt="">
                <h2><?= e($label) ?><?php if ($sub): ?> <span class="small-en"><?= e($sub) ?></span><?php endif; ?></h2>
            </div>
            <?= status_badge($status) ?>
        </div>
        <h1 class="campaign-name"><?= e($name) ?></h1>
        <p class="muted">Daily results — last 30 days. Figures are refreshed by the automatic sync.</p>
        <?php if (!$days): ?>
            <div class="pending">
                <div class="pending-title">No data yet</div>
                <p>No daily figures are stored for this campaign yet — they will appear after the next automatic sync.</p>
            </div>
        <?php else: ?>
        <div class="table-scroll">
        <table class="mini">
            <tr><th>Date</th><th>Spend</th><th>Results</th><th>Cost per result</th><th>Impressions</th><th>Clicks</th></tr>
            <?php foreach ($days as $d): ?>
            <tr>
                <td><?= e($d['stat_date']) ?></td>
                <td><?= money((float)$d['spend']) ?> <?= e($d['currency']) ?></td>
                <td><?= money((float)$d['results']) ?></td>
                <td><?= cpp((float)$d['spend'], (float)$d['results']) ?></td>
                <td><?= number_format((int)$d['impressions']) ?></td>
                <td><?= number_format((int)$d['clicks']) ?></td>
            </tr>
            <?php endforeach; ?>
            <tr class="total-row">
                <td>Total — 30 days</td>
                <td><?= money($tSpend) ?> <?= e($currency) ?></td>
                <td><?= money($tResults) ?></td>
                <td><?= cpp($tSpend, $tResults) ?></td>
                <td><?= number_format($tImpr) ?></td>
                <td><?= number_format($tClicks) ?></td>
            </tr>
        </table>
        </div>
        <?php endif; ?>
    </section>
    <?php
    require __DIR__ . '/_footer.php';
    exit;
}

// ------------------------------------------------------------------ list view
$pageTitle = 'Campaigns';

$byPlatform = ['meta' => [], 'tiktok' => []];
try {
    $pdo = Database::pdo();
    // Every sync re-pulls the last 30 days and refreshes the name/status on
    // each stored row, so MAX() below carries each campaign's current name,
    // status and currency.
    $stmt = $pdo->prepare(
        'SELECT campaign_id,
                MAX(campaign_name) AS campaign_name,
                MAX(status) AS status,
                MAX(currency) AS currency,
                COALESCE(SUM(spend), 0) AS spend,
                COALESCE(SUM(results), 0) AS results,
                COALESCE(SUM(impressions), 0) AS impressions,
                COALESCE(SUM(clicks), 0) AS clicks
           FROM campaign_daily_stats
          WHERE platform = ? AND stat_date >= ?
          GROUP BY campaign_id
          ORDER BY spend DESC'
    );
    foreach (['meta', 'tiktok'] as $p) {
        $stmt->execute([$p, $since]);
        $byPlatform[$p] = $stmt->fetchAll();
    }
} catch (Throwable $ignored) {
    // Table not imported yet — both sections show their "no data" panels.
    $byPlatform = ['meta' => [], 'tiktok' => []];
}

$shown = $filter === '' ? ['meta', 'tiktok'] : [$filter];

require __DIR__ . '/_header.php';
?>

<div class="card filter-bar">
    <div class="create-choices">
        <a class="btn <?= $filter === '' ? 'btn-gold' : 'btn-navy' ?>" href="campaigns.php">All platforms</a>
        <a class="btn <?= $filter === 'meta' ? 'btn-gold' : 'btn-navy' ?>" href="campaigns.php?platform=meta">Meta</a>
        <a class="btn <?= $filter === 'tiktok' ? 'btn-gold' : 'btn-navy' ?>" href="campaigns.php?platform=tiktok">TikTok</a>
    </div>
    <p class="muted">Every campaign in the ad account, by name — last 30 days, refreshed by the automatic sync.</p>
</div>

<?php foreach ($shown as $p): ?>
    <?php [$label, $sub, $logoFile] = $platforms[$p]; ?>
    <section class="card platform-card">
        <div class="platform-head">
            <div class="platform-title">
                <img class="platform-logo" src="assets/img/<?= e($logoFile) ?>" alt="">
                <h2><?= e($label) ?><?php if ($sub): ?> <span class="small-en"><?= e($sub) ?></span><?php endif; ?></h2>
            </div>
        </div>
        <?php if (!$byPlatform[$p]): ?>
            <?php if ($p === 'tiktok'): ?>
            <div class="pending">
                <div class="pending-title">Awaiting connection</div>
                <p>Campaign data will appear here once TikTok is connected.</p>
            </div>
            <?php else: ?>
            <div class="pending">
                <div class="pending-title">No campaign data yet</div>
                <p>The first automatic sync will fill this in.</p>
            </div>
            <?php endif; ?>
        <?php else: ?>
            <?php foreach ($byPlatform[$p] as $c): ?>
            <?php
                $cName = (string)($c['campaign_name'] ?? '');
                if ($cName === '') {
                    $cName = (string)$c['campaign_id'];
                }
                $detailUrl = 'campaigns.php?platform=' . urlencode($p) . '&campaign_id=' . urlencode((string)$c['campaign_id']);
            ?>
            <div class="campaign-row">
                <div class="platform-head">
                    <h3 class="campaign-title"><a href="<?= e($detailUrl) ?>"><?= e($cName) ?></a></h3>
                    <?= status_badge((string)($c['status'] ?? '')) ?>
                </div>
                <div class="stat-grid">
                    <div class="stat hero"><div class="num"><?= money((float)$c['spend']) ?> <?= e((string)($c['currency'] ?? '')) ?></div><div class="lbl">Spend — last 30 days</div></div>
                    <div class="stat"><div class="num"><?= money((float)$c['results']) ?></div><div class="lbl">Results (purchases)</div></div>
                    <div class="stat"><div class="num"><?= cpp((float)$c['spend'], (float)$c['results']) ?></div><div class="lbl">Cost per result</div></div>
                    <div class="stat"><div class="num"><?= number_format((int)$c['impressions']) ?></div><div class="lbl">Impressions</div></div>
                    <div class="stat"><div class="num"><?= number_format((int)$c['clicks']) ?></div><div class="lbl">Clicks</div></div>
                    <div class="stat"><div class="num"><?= ctr((int)$c['clicks'], (int)$c['impressions']) ?></div><div class="lbl">Click-through rate</div></div>
                </div>
                <p class="campaign-link"><a href="<?= e($detailUrl) ?>">View daily detail →</a></p>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php require __DIR__ . '/_footer.php'; ?>
