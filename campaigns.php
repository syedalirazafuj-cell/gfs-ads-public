<?php
/**
 * Campaigns — per-campaign results, every campaign shown BY NAME with
 * its own figures: a Today line on each list card, and a per-day detail
 * view per campaign with period views (today / last 7 days / last 30
 * days / maximum = all stored rows). Data comes from
 * campaign_daily_stats, filled by cron/pull_stats.php from each
 * platform's own reporting — so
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

    // Period selector: today | 7d | 30d | max (max = all stored rows).
    $rangeLabels = [
        'today' => 'Today',
        '7d'    => 'Last 7 days',
        '30d'   => 'Last 30 days',
        'max'   => 'Maximum',
    ];
    $range = (string)($_GET['range'] ?? '30d');
    if (!isset($rangeLabels[$range])) {
        $range = '30d';
    }
    $today = date('Y-m-d');

    $meta     = null; // most recent stored row — campaign name/status/currency
    $todayRow = null; // today's row, for the always-on Today strip
    $days     = [];   // rows inside the selected period, newest first
    try {
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'SELECT campaign_name, status, currency
               FROM campaign_daily_stats
              WHERE platform = ? AND campaign_id = ?
              ORDER BY stat_date DESC
              LIMIT 1'
        );
        $stmt->execute([$filter, $campaignId]);
        $meta = $stmt->fetch() ?: null;

        $stmt = $pdo->prepare(
            'SELECT stat_date, currency, spend, results, impressions, clicks
               FROM campaign_daily_stats
              WHERE platform = ? AND campaign_id = ? AND stat_date = ?'
        );
        $stmt->execute([$filter, $campaignId, $today]);
        $todayRow = $stmt->fetch() ?: null;

        if ($range === 'max') {
            $stmt = $pdo->prepare(
                'SELECT stat_date, campaign_name, status, currency, spend, results, impressions, clicks
                   FROM campaign_daily_stats
                  WHERE platform = ? AND campaign_id = ?
                  ORDER BY stat_date DESC'
            );
            $stmt->execute([$filter, $campaignId]);
        } elseif ($range === 'today') {
            $stmt = $pdo->prepare(
                'SELECT stat_date, campaign_name, status, currency, spend, results, impressions, clicks
                   FROM campaign_daily_stats
                  WHERE platform = ? AND campaign_id = ? AND stat_date = ?
                  ORDER BY stat_date DESC'
            );
            $stmt->execute([$filter, $campaignId, $today]);
        } else {
            $floor = $range === '7d' ? date('Y-m-d', strtotime('-6 days')) : $since;
            $stmt = $pdo->prepare(
                'SELECT stat_date, campaign_name, status, currency, spend, results, impressions, clicks
                   FROM campaign_daily_stats
                  WHERE platform = ? AND campaign_id = ? AND stat_date >= ?
                  ORDER BY stat_date DESC'
            );
            $stmt->execute([$filter, $campaignId, $floor]);
        }
        $days = $stmt->fetchAll();
    } catch (Throwable $ignored) {
        $meta     = null;
        $todayRow = null;
        $days     = [];
    }
    [$label, $sub, $logoFile] = $platforms[$filter];
    $name = $meta ? (string)$meta['campaign_name'] : '';
    if ($name === '') {
        $name = $campaignId;
    }
    $status   = $meta ? (string)$meta['status'] : '';
    $currency = $meta ? (string)$meta['currency'] : '';

    $rangeUrl = static function (string $r) use ($filter, $campaignId): string {
        return 'campaigns.php?platform=' . urlencode($filter)
             . '&campaign_id=' . urlencode($campaignId)
             . '&range=' . urlencode($r);
    };
    $periodText = [
        'today' => 'today',
        '7d'    => 'last 7 days',
        '30d'   => 'last 30 days',
        'max'   => 'all stored days (maximum)',
    ][$range];
    $totalLabel = [
        'today' => 'Total — today',
        '7d'    => 'Total — 7 days',
        '30d'   => 'Total — 30 days',
        'max'   => 'Total — all time',
    ][$range];

    // Today's figures for the strip (always shown, any selected period).
    $tdSpend   = $todayRow ? (float)$todayRow['spend'] : 0.0;
    $tdResults = $todayRow ? (float)$todayRow['results'] : 0.0;
    $tdImpr    = $todayRow ? (int)$todayRow['impressions'] : 0;
    $tdClicks  = $todayRow ? (int)$todayRow['clicks'] : 0;
    $tdCurrency = $currency;
    if ($todayRow && (string)$todayRow['currency'] !== '') {
        $tdCurrency = (string)$todayRow['currency'];
    }
    $todayHead = 'Today — ' . date('l, j F Y');

    $tSpend = $tResults = 0.0;
    $tImpr = $tClicks = 0;
    $bestSpend   = null; // row with the highest spend in the selected period
    $bestResults = null; // row with the highest results in the selected period
    foreach ($days as $d) {
        $tSpend   += (float)$d['spend'];
        $tResults += (float)$d['results'];
        $tImpr    += (int)$d['impressions'];
        $tClicks  += (int)$d['clicks'];
        if ($bestSpend === null || (float)$d['spend'] > (float)$bestSpend['spend']) {
            $bestSpend = $d;
        }
        if ($bestResults === null || (float)$d['results'] > (float)$bestResults['results']) {
            $bestResults = $d;
        }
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

        <div class="today-strip">
            <div class="today-head"><?= e($todayHead) ?></div>
            <?php if ($todayRow): ?>
            <div class="stat-grid">
                <div class="stat hero"><div class="num"><?= money($tdSpend) ?> <?= e($tdCurrency) ?></div><div class="lbl">Spend — today</div></div>
                <div class="stat"><div class="num"><?= money($tdResults) ?></div><div class="lbl">Results (purchases)</div></div>
                <div class="stat"><div class="num"><?= cpp($tdSpend, $tdResults) ?></div><div class="lbl">Cost per result</div></div>
                <div class="stat"><div class="num"><?= number_format($tdImpr) ?></div><div class="lbl">Impressions</div></div>
                <div class="stat"><div class="num"><?= number_format($tdClicks) ?></div><div class="lbl">Clicks</div></div>
                <div class="stat"><div class="num"><?= ctr($tdClicks, $tdImpr) ?></div><div class="lbl">Click-through rate</div></div>
            </div>
            <?php else: ?>
            <p class="muted">No data synced for today yet.</p>
            <?php endif; ?>
        </div>

        <div class="range-bar">
            <?php foreach ($rangeLabels as $r => $rLabel): ?>
            <a class="btn <?= $range === $r ? 'btn-gold' : 'btn-navy' ?>" href="<?= e($rangeUrl($r)) ?>"><?= e($rLabel) ?></a>
            <?php endforeach; ?>
        </div>

        <p class="muted">Daily results — <?= e($periodText) ?>. Figures are refreshed by the automatic sync.</p>
        <?php if (!$days): ?>
            <div class="pending">
                <div class="pending-title">No data for this period yet</div>
                <p>No daily figures are stored for this campaign in the selected period yet — try another period above, or they will appear after the next automatic sync.</p>
            </div>
        <?php else: ?>
        <div class="table-scroll">
        <table class="mini">
            <tr><th>Date</th><th>Spend</th><th>Results</th><th>Cost per result</th><th>Impressions</th><th>Clicks</th></tr>
            <?php foreach ($days as $d): ?>
            <?php $isToday = (string)$d['stat_date'] === $today; ?>
            <tr<?= $isToday ? ' class="today-row"' : '' ?>>
                <td><?= e($d['stat_date']) ?><?php if ($isToday): ?> <span class="today-tag">Today</span><?php endif; ?></td>
                <td><?= money((float)$d['spend']) ?> <?= e($d['currency']) ?></td>
                <td><?= money((float)$d['results']) ?></td>
                <td><?= cpp((float)$d['spend'], (float)$d['results']) ?></td>
                <td><?= number_format((int)$d['impressions']) ?></td>
                <td><?= number_format((int)$d['clicks']) ?></td>
            </tr>
            <?php endforeach; ?>
            <tr class="total-row">
                <td><?= e($totalLabel) ?></td>
                <td><?= money($tSpend) ?> <?= e($currency) ?></td>
                <td><?= money($tResults) ?></td>
                <td><?= cpp($tSpend, $tResults) ?></td>
                <td><?= number_format($tImpr) ?></td>
                <td><?= number_format($tClicks) ?></td>
            </tr>
        </table>
        </div>
        <?php if ($bestSpend !== null && $bestResults !== null): ?>
        <div class="best-day">
            <h3>Maximum — best day in this period</h3>
            <div class="stat-grid">
                <div class="stat hero"><div class="num"><?= money((float)$bestSpend['spend']) ?> <?= e((string)$bestSpend['currency']) ?></div><div class="lbl">Highest spend — <?= e($bestSpend['stat_date']) ?></div></div>
                <div class="stat"><div class="num"><?= money((float)$bestResults['results']) ?></div><div class="lbl">Highest results — <?= e($bestResults['stat_date']) ?></div></div>
            </div>
        </div>
        <?php endif; ?>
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

// Today's row per campaign, for the "Today" line on each list card.
$todayRows = []; // "platform|campaign_id" => row
try {
    $stmt = Database::pdo()->prepare(
        'SELECT platform, campaign_id, currency, spend, results, impressions, clicks
           FROM campaign_daily_stats
          WHERE stat_date = CURDATE()'
    );
    $stmt->execute();
    foreach ($stmt->fetchAll() as $r) {
        $todayRows[$r['platform'] . '|' . $r['campaign_id']] = $r;
    }
} catch (Throwable $ignored) {
    $todayRows = [];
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
            <?php if ($p === 'tiktok' && platform_status('tiktok')['connected']): ?>
            <div class="pending">
                <div class="pending-title">TikTok connected</div>
                <p>The first automatic sync will fill in the campaign data.</p>
            </div>
            <?php elseif ($p === 'tiktok'): ?>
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
                <?php
                    $tRow = $todayRows[$p . '|' . (string)$c['campaign_id']] ?? null;
                    $tCur = (string)($c['currency'] ?? '');
                    if ($tRow && (string)($tRow['currency'] ?? '') !== '') {
                        $tCur = (string)$tRow['currency'];
                    }
                ?>
                <p class="today-line"><strong>Today:</strong>
                    Spend <?= $tRow ? money((float)$tRow['spend']) . ' ' . e($tCur) : '—' ?>
                    · Results <?= $tRow ? money((float)$tRow['results']) : '—' ?>
                    · Impressions <?= $tRow ? number_format((int)$tRow['impressions']) : '—' ?>
                    · Clicks <?= $tRow ? number_format((int)$tRow['clicks']) : '—' ?>
                </p>
                <p class="campaign-link"><a href="<?= e($detailUrl) ?>">View daily detail →</a></p>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php require __DIR__ . '/_footer.php'; ?>
