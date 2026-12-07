<?php
/**
 * Delete Campaign — MAIN role only (guests get a 403 from
 * Auth::requireMain(); they never see the Delete buttons either).
 *
 * For campaigns CREATED THROUGH THIS DASHBOARD only (rows in the local
 * `campaigns` table, listed on the dashboard home as "Campaigns prepared
 * in this dashboard"). Campaigns that exist only as synced stats
 * (campaign_daily_stats — built in Ads Manager) have no record here and
 * can never be deleted from this page.
 *
 * Flow (POST only — a GET never deletes anything; it only shows the
 * confirmation page, and the POST needs the CSRF token AND the
 * confirmation tick-box):
 *   1. Load the local record. A record stored as "active" is refused
 *      outright (safety rule, local layer).
 *   2. If the record carries a platform campaign ID and that platform is
 *      configured, the campaign's state is read FRESH from the platform:
 *        - status ACTIVE / ENABLE (live) → refuse everything: nothing is
 *          deleted, neither on the platform nor locally; the owner must
 *          pause it in Ads Manager first.
 *        - the read itself fails → stop, keep everything, show the
 *          platform's error plainly (we never delete blind).
 *        - otherwise the campaign is deleted on the platform; if THAT
 *          fails → stop, keep the local record, show the error plainly.
 *      A platform that is not configured is skipped with a clear note in
 *      the result (the record is removed locally only).
 *   3. Local cleanup: the `campaigns` row is deleted, together with its
 *      purely-local synced stat copies in `campaign_daily_stats` (keyed
 *      by the platform campaign ID). `daily_stats` history rows are NOT
 *      deleted — the schema's foreign key sets their campaign_id to
 *      NULL, so the account's daily history stays intact.
 *   4. The deletion is written to the private PHP log (error_log →
 *      private/logs/): campaign name, platform, platform ID, who, when.
 *      No secrets are ever logged.
 *
 * NOTE: the platform step uses MetaAdsClient::fetchCampaign() /
 * deleteCampaign() and TikTokAdsClient::fetchCampaign() /
 * deleteCampaign() (src/). If the server is still running an older src/
 * (the app redeploy is a separate, manual step), method_exists() below
 * stops the deletion with a clear "server update still being applied"
 * message and nothing is deleted — local-only records (no platform ID)
 * are unaffected and delete normally.
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireMain();

$platformLabels = ['meta' => 'Meta', 'tiktok' => 'TikTok'];

$loadRecord = static function (int $id): ?array {
    try {
        $stmt = Database::pdo()->prepare('SELECT * FROM campaigns WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $ignored) {
        return null;
    }
};

/** The platform campaign ID for a record: the column, else settings.external. */
$externalIdOf = static function (array $record): string {
    $externalId = trim((string)($record['external_id'] ?? ''));
    if ($externalId === '') {
        $settings = json_decode((string)($record['settings'] ?? ''), true);
        if (is_array($settings) && !empty($settings['external']['campaign_id'])) {
            $externalId = (string)$settings['external']['campaign_id'];
        }
    }
    return $externalId;
};

$id     = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
$record = $id > 0 ? $loadRecord($id) : null;

$errors  = [];
$notes   = [];   // informational lines shown with the outcome
$deleted = null; // summary array after a successful deletion

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::verify();

    if (!$record) {
        $errors[] = 'That campaign record could not be found — it may already have been deleted.';
    } elseif (empty($_POST['confirm_delete'])) {
        $errors[] = 'Please tick the confirmation box first — deleting cannot be undone.';
    } else {
        $platform   = (string)$record['platform'];
        $label      = $platformLabels[$platform] ?? ucfirst($platform);
        $name       = (string)$record['name'];
        $externalId = $externalIdOf($record);
        $stop       = null; // a refusal/failure message — nothing gets deleted
        $platformDeleted = false;

        // Safety rule, local layer: never delete a record stored as live.
        if ((string)$record['status'] === 'active') {
            $stop = 'This campaign is marked ACTIVE in the dashboard, so it cannot be deleted here. Pause it first, then delete it. Nothing was deleted.';
        }

        // ---- Platform step -------------------------------------------------
        if ($stop === null && $externalId !== '') {
            $client = $platform === 'meta' ? new MetaAdsClient() : new TikTokAdsClient();
            if (!$client->isConfigured()) {
                $notes[] = $label . ' is not connected, so nothing could be deleted on ' . $label . ' itself — only the dashboard record is being removed. If this campaign still exists in ' . $label . ' Ads Manager, delete it there too.';
            } elseif (!method_exists($client, 'fetchCampaign') || !method_exists($client, 'deleteCampaign')) {
                $stop = 'Deleting on ' . $label . ' needs a small server update that is still being applied to the dashboard app files. Nothing was deleted — the record is unchanged. Please try again once that update is in place.';
            } else {
                $fetch = $client->fetchCampaign($externalId);
                if (!$fetch['ok']) {
                    $stop = 'Could not check this campaign on ' . $label . ': ' . (string)($fetch['error'] ?? 'unknown error') . ' Nothing was deleted — the record is unchanged, so you can try again.';
                } else {
                    $live        = false;
                    $alreadyGone = false;
                    if ($platform === 'meta') {
                        $eff = strtoupper((string)($fetch['data']['effective_status'] ?? ($fetch['data']['status'] ?? '')));
                        $live        = $eff === 'ACTIVE';
                        $alreadyGone = $eff === 'DELETED';
                    } else {
                        $d = $fetch['data'] ?? null;
                        if (!is_array($d)) {
                            $alreadyGone = true; // TikTok returned no row for this ID
                        } else {
                            $live        = strtoupper((string)($d['operation_status'] ?? '')) === 'ENABLE';
                            $alreadyGone = strtoupper((string)($d['secondary_status'] ?? '')) === 'CAMPAIGN_STATUS_DELETE';
                        }
                    }

                    if ($live) {
                        $stop = 'This campaign is LIVE on ' . $label . ' right now, so it cannot be deleted here. Pause it in ' . $label . ' Ads Manager first, then come back and delete it. Nothing was deleted.';
                    } elseif ($alreadyGone) {
                        $platformDeleted = true;
                        $notes[] = 'The campaign was already deleted on ' . $label . ' — only the dashboard record needed removing.';
                    } else {
                        $del = $client->deleteCampaign($externalId);
                        if (!$del['ok']) {
                            $stop = $label . ' refused the deletion: ' . (string)($del['error'] ?? 'unknown error') . ' Nothing was deleted — the dashboard record is unchanged, so you can try again.';
                        } else {
                            $platformDeleted = true;
                            $notes[] = 'Deleted on ' . $label . ' (campaign ID ' . $externalId . ') — its ad sets / ad groups and ads went with it.';
                        }
                    }
                }
            }
        }

        // ---- Local cleanup ---------------------------------------------------
        if ($stop !== null) {
            $errors[] = $stop;
        } else {
            $localOk = true;
            // Purely-local dependent rows: the synced per-day stat copies
            // for this platform campaign. Best effort — a missing stats
            // table must never block removing the record itself.
            if ($externalId !== '') {
                try {
                    $stmt = Database::pdo()->prepare('DELETE FROM campaign_daily_stats WHERE platform = ? AND campaign_id = ?');
                    $stmt->execute([$platform, $externalId]);
                } catch (Throwable $ignored) {
                }
            }
            try {
                $stmt = Database::pdo()->prepare('DELETE FROM campaigns WHERE id = ?');
                $stmt->execute([(int)$record['id']]);
                if ($stmt->rowCount() < 1) {
                    $localOk = false;
                }
            } catch (Throwable $ignored) {
                $localOk = false;
            }

            if (!$localOk) {
                $errors[] = $platformDeleted
                    ? 'The campaign was deleted on ' . $label . ', but removing the dashboard record failed — the record is still listed. Deleting it again will only remove the record (the platform step will find the campaign already gone).'
                    : 'Removing the dashboard record failed — nothing was deleted. Please try again.';
            } else {
                error_log(sprintf(
                    'Campaign deleted via dashboard: name="%s" platform=%s local_id=%d external_id=%s platform_deleted=%s by=%s at=%s',
                    $name,
                    $platform,
                    (int)$record['id'],
                    $externalId !== '' ? $externalId : '-',
                    $platformDeleted ? 'yes' : 'no',
                    (string)($user['username'] ?? ''),
                    date('Y-m-d H:i:s')
                ));
                $deleted = [
                    'name'       => $name,
                    'platform'   => $label,
                    'externalId' => $externalId,
                ];
                $record = null; // the confirmation form must not render again
            }
        }
    }
}

$pageTitle = 'Delete Campaign';
require __DIR__ . '/_header.php';
?>

<p class="back-line"><a href="index.php">← Back to the dashboard</a></p>

<section class="card">
    <h1>Delete Campaign</h1>

    <?php foreach ($errors as $err): ?><div class="alert"><?= e($err) ?></div><?php endforeach; ?>

    <?php if ($deleted): ?>
        <div class="ok">
            Deleted: <strong><?= e($deleted['name']) ?></strong> (<?= e($deleted['platform']) ?>)<?php if ($deleted['externalId'] !== ''): ?> — platform campaign ID <?= e($deleted['externalId']) ?><?php endif; ?>.
            The dashboard record and its synced daily figures in this dashboard were removed.
        </div>
        <?php foreach ($notes as $n): ?><p class="muted"><?= e($n) ?></p><?php endforeach; ?>
        <p><a class="btn btn-navy" href="index.php">Back to the dashboard</a></p>

    <?php elseif (!$record): ?>
        <div class="pending">
            <div class="pending-title">Campaign not found</div>
            <p>That campaign record does not exist in this dashboard — it may already have been deleted. Campaigns that were built in Ads Manager (not through this dashboard) are never listed here and cannot be deleted from this page.</p>
        </div>
        <p><a class="btn btn-navy" href="index.php">Back to the dashboard</a></p>

    <?php else: ?>
        <?php
            $platform   = (string)$record['platform'];
            $label      = $platformLabels[$platform] ?? ucfirst($platform);
            $externalId = $externalIdOf($record);
            $statusText = [
                'draft_local'         => 'Draft (dashboard only)',
                'awaiting_connection' => 'Awaiting connection',
                'paused'              => 'Paused — ready',
                'active'              => 'Active',
                'archived'            => 'Archived',
                'error'               => 'Build error',
            ][(string)$record['status']] ?? (string)$record['status'];
        ?>
        <p class="muted">You are about to delete a campaign that was prepared in this dashboard. Please check it is the right one — <strong>deleting cannot be undone</strong>.</p>

        <div class="table-scroll">
        <table class="mini">
            <tr><th>Campaign</th><td><?= e($record['name']) ?></td></tr>
            <tr><th>Platform</th><td><?= e($label) ?></td></tr>
            <tr><th>Product</th><td><?= e($record['product']) ?></td></tr>
            <tr><th>Countries</th><td><?= e($record['countries']) ?></td></tr>
            <tr><th>Daily budget</th><td><?= number_format((float)$record['daily_budget'], 2) ?> <?= e($record['currency']) ?></td></tr>
            <tr><th>Dashboard status</th><td><?= e($statusText) ?></td></tr>
            <tr><th>Prepared on</th><td><?= e($record['created_at']) ?></td></tr>
            <?php if ($externalId !== ''): ?>
            <tr><th><?= e($label) ?> campaign ID</th><td><?= e($externalId) ?></td></tr>
            <?php endif; ?>
        </table>
        </div>

        <?php if ($externalId !== ''): ?>
        <p>Because this campaign was also created on <?= e($label) ?>, it will be deleted <strong>there first</strong> — its ad sets / ad groups and ads go with it — and then the dashboard record is removed. If the campaign turns out to be <strong>live</strong> on <?= e($label) ?>, nothing is deleted at all: you will be asked to pause it in Ads Manager first.</p>
        <?php else: ?>
        <p>This campaign exists <strong>only in this dashboard</strong> (it was never created on a platform), so only the dashboard record is removed.</p>
        <?php endif; ?>

        <form method="post" action="campaign_delete.php">
            <?= Csrf::field() ?>
            <input type="hidden" name="id" value="<?= (int)$record['id'] ?>">
            <label class="check"><input type="checkbox" name="confirm_delete" value="1"> Yes — delete this campaign<?= $externalId !== '' ? ' on ' . e($label) . ' and' : '' ?> in this dashboard. I understand this cannot be undone.</label>
            <div class="create-choices">
                <button type="submit" class="btn btn-danger">Delete campaign</button>
                <a class="btn btn-navy" href="index.php">Cancel — keep it</a>
            </div>
        </form>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/_footer.php'; ?>
