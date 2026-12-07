<?php
/**
 * Product Profiles — the saved per-product defaults behind the New
 * Campaign form's AUTO mode. MAIN role only (guests never see this page).
 *
 * One profile per product: landing page, countries, and the per-platform
 * settings + texts the Auto mode fills the campaign form with. Everything
 * filled by Auto stays editable in the form itself — a profile is only a
 * starting point, never a lock.
 *
 * Needs the product_profiles table — run
 * sql/migration-2026-12-07-product-profiles.sql once in phpMyAdmin.
 * Until then this page shows a calm "setup pending" note and nothing else
 * in the dashboard is affected.
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireMain();

$countries = ['SA' => 'Saudi Arabia', 'AE' => 'United Arab Emirates', 'OM' => 'Oman', 'QA' => 'Qatar', 'KW' => 'Kuwait', 'BH' => 'Bahrain'];
$ttAgeAll  = ['AGE_18_24' => '18–24', 'AGE_25_34' => '25–34', 'AGE_35_44' => '35–44', 'AGE_45_54' => '45–54', 'AGE_55_100' => '55+'];
$errors = [];
$done = null;

// ---- Table present? ---------------------------------------------------------
$tableOk = false;
$profiles = [];
try {
    $profiles = Database::pdo()->query(
        'SELECT id, product, countries, landing_url, meta_daily_budget, tiktok_daily_budget, updated_at
           FROM product_profiles ORDER BY product'
    )->fetchAll();
    $tableOk = true;
} catch (Throwable $ignored) {
    $tableOk = false;
}

// Known product names (library + past campaigns) — suggestions for a new
// profile's name, so it matches the spelling Auto mode will look up.
$knownProducts = [];
try {
    $knownProducts = Database::pdo()->query(
        "SELECT product FROM (
             SELECT DISTINCT product FROM creatives
             UNION
             SELECT DISTINCT product FROM campaigns
         ) t WHERE product <> '' ORDER BY product"
    )->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $ignored) {
}

/** Trim a list of posted strings, dropping the empty ones (max 5). */
$cleanList = static function ($v): array {
    $out = [];
    foreach ((array)$v as $item) {
        $item = trim((string)$item);
        if ($item !== '') $out[] = $item;
    }
    return array_slice($out, 0, 5);
};
/** DB money value → form string ('' when NULL). */
$money = static function ($v): string {
    return $v === null ? '' : (string)(float)$v;
};
/** Posted money string → float|null ('' becomes NULL). */
$toMoney = static function ($v): ?float {
    $v = trim((string)$v);
    return $v === '' ? null : (float)$v;
};

// ---- Blank profile (the campaign form's own defaults) -----------------------
$blank = [
    'id' => 0, 'product' => '', 'landing_url' => '', 'countries' => [],
    'meta_daily_budget' => '', 'meta_advantage_campaign_budget' => 0,
    'meta_age_min' => 18, 'meta_age_max' => 65, 'meta_gender' => 'all',
    'meta_advantage_placements' => 1, 'meta_placement_facebook' => 1, 'meta_placement_instagram' => 1,
    'meta_catalogue_ads' => 0, 'meta_bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'meta_cost_goal' => '',
    'meta_interests' => '', 'meta_ad_texts' => [], 'meta_headlines' => [], 'meta_description' => '',
    'meta_cta' => 'SHOP_NOW',
    'tiktok_daily_budget' => '', 'tiktok_age_groups' => array_keys($ttAgeAll), 'tiktok_gender' => 'all',
    'tiktok_catalogue_ads' => 0, 'tiktok_bid_type' => 'BID_TYPE_NO_BID', 'tiktok_bid_price' => '',
    'tiktok_interest_note' => '', 'tiktok_ad_text' => '', 'tiktok_cta' => 'SHOP_NOW',
];

/** DB row → the form-values shape used by the edit form. */
$rowToForm = static function (array $row) use ($money): array {
    $decode = static function ($v): array {
        $a = json_decode((string)($v ?? ''), true);
        return is_array($a) ? array_values(array_map(static fn($s) => (string)$s, $a)) : [];
    };
    $split = static function ($v): array {
        $v = trim((string)($v ?? ''));
        return $v === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $v)), static fn($s) => $s !== ''));
    };
    return [
        'id' => (int)$row['id'],
        'product' => (string)$row['product'],
        'landing_url' => (string)($row['landing_url'] ?? ''),
        'countries' => $split($row['countries']),
        'meta_daily_budget' => $money($row['meta_daily_budget']),
        'meta_advantage_campaign_budget' => (int)$row['meta_advantage_campaign_budget'],
        'meta_age_min' => (int)$row['meta_age_min'],
        'meta_age_max' => (int)$row['meta_age_max'],
        'meta_gender' => (string)$row['meta_gender'],
        'meta_advantage_placements' => (int)$row['meta_advantage_placements'],
        'meta_placement_facebook' => (int)$row['meta_placement_facebook'],
        'meta_placement_instagram' => (int)$row['meta_placement_instagram'],
        'meta_catalogue_ads' => (int)$row['meta_catalogue_ads'],
        'meta_bid_strategy' => (string)$row['meta_bid_strategy'],
        'meta_cost_goal' => $money($row['meta_cost_goal']),
        'meta_interests' => (string)($row['meta_interests'] ?? ''),
        'meta_ad_texts' => $decode($row['meta_ad_texts']),
        'meta_headlines' => $decode($row['meta_headlines']),
        'meta_description' => (string)($row['meta_description'] ?? ''),
        'meta_cta' => (string)$row['meta_cta'],
        'tiktok_daily_budget' => $money($row['tiktok_daily_budget']),
        'tiktok_age_groups' => $split($row['tiktok_age_groups']),
        'tiktok_gender' => (string)$row['tiktok_gender'],
        'tiktok_catalogue_ads' => (int)$row['tiktok_catalogue_ads'],
        'tiktok_bid_type' => (string)$row['tiktok_bid_type'],
        'tiktok_bid_price' => $money($row['tiktok_bid_price']),
        'tiktok_interest_note' => (string)($row['tiktok_interest_note'] ?? ''),
        'tiktok_ad_text' => (string)($row['tiktok_ad_text'] ?? ''),
        'tiktok_cta' => (string)$row['tiktok_cta'],
    ];
};

$pf = $blank;
$showForm = false;

// ---- Save -------------------------------------------------------------------
if ($tableOk && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::verify();
    $id        = (int)($_POST['profile_id'] ?? 0);
    $product   = trim((string)($_POST['product'] ?? ''));
    $landingUrl = trim((string)($_POST['landing_url'] ?? ''));
    if ($landingUrl !== '' && !preg_match('#^https?://#i', $landingUrl)) {
        $landingUrl = 'https://' . $landingUrl;
    }
    $picked = array_values(array_intersect((array)($_POST['countries'] ?? []), array_keys($countries)));

    $metaBudget = $toMoney($_POST['meta_daily_budget'] ?? '');
    $metaAgeMin = (int)($_POST['meta_age_min'] ?? 18);
    $metaAgeMax = (int)($_POST['meta_age_max'] ?? 65);
    $metaGenderRaw = (string)($_POST['meta_gender'] ?? 'all');
    $metaGender = in_array($metaGenderRaw, ['all', 'male', 'female'], true) ? $metaGenderRaw : 'all';
    $metaBidRaw = (string)($_POST['meta_bid_strategy'] ?? '');
    $metaBid = in_array($metaBidRaw, ['LOWEST_COST_WITHOUT_CAP', 'LOWEST_COST_WITH_COST_CAP'], true) ? $metaBidRaw : 'LOWEST_COST_WITHOUT_CAP';
    $metaCostGoal = $toMoney($_POST['meta_cost_goal'] ?? '');
    $metaTexts = $cleanList($_POST['meta_ad_texts'] ?? []);
    $metaHeadlines = $cleanList($_POST['meta_headlines'] ?? []);
    $metaCtaRaw = (string)($_POST['meta_cta'] ?? '');
    $metaCta = in_array($metaCtaRaw, ['SHOP_NOW', 'ORDER_NOW', 'LEARN_MORE', 'WHATSAPP_MESSAGE'], true) ? $metaCtaRaw : 'SHOP_NOW';

    $ttBudget = $toMoney($_POST['tiktok_daily_budget'] ?? '');
    $ttAges = array_values(array_intersect((array)($_POST['tiktok_age_groups'] ?? []), array_keys($ttAgeAll)));
    $ttGenderRaw = (string)($_POST['tiktok_gender'] ?? 'all');
    $ttGender = in_array($ttGenderRaw, ['all', 'male', 'female'], true) ? $ttGenderRaw : 'all';
    $ttBidRaw = (string)($_POST['tiktok_bid_type'] ?? '');
    $ttBid = in_array($ttBidRaw, ['BID_TYPE_NO_BID', 'BID_TYPE_CUSTOM'], true) ? $ttBidRaw : 'BID_TYPE_NO_BID';
    $ttBidPrice = $toMoney($_POST['tiktok_bid_price'] ?? '');
    $ttText = trim((string)($_POST['tiktok_ad_text'] ?? ''));
    if (mb_strlen($ttText) > 100) $ttText = mb_substr($ttText, 0, 100);
    $ttCtaRaw = (string)($_POST['tiktok_cta'] ?? '');
    $ttCta = in_array($ttCtaRaw, ['SHOP_NOW', 'ORDER_NOW'], true) ? $ttCtaRaw : 'SHOP_NOW';

    if ($product === '') $errors[] = 'Please enter the product name — it must match the name used in the Creative Library and campaigns exactly.';
    if ($metaAgeMin < 13 || $metaAgeMax > 65 || $metaAgeMin > $metaAgeMax) {
        $errors[] = 'Meta: check the age range (minimum 13, maximum 65, and the minimum must not be above the maximum).';
    }
    if (($metaBudget !== null && $metaBudget < 0) || ($ttBudget !== null && $ttBudget < 0)) {
        $errors[] = 'Budgets cannot be negative — leave a budget empty if the profile should not set one.';
    }

    // Keep the submitted values on screen when there is an error.
    $pf = [
        'id' => $id, 'product' => $product, 'landing_url' => $landingUrl, 'countries' => $picked,
        'meta_daily_budget' => $metaBudget === null ? '' : (string)$metaBudget,
        'meta_advantage_campaign_budget' => !empty($_POST['meta_advantage_campaign_budget']) ? 1 : 0,
        'meta_age_min' => $metaAgeMin, 'meta_age_max' => $metaAgeMax, 'meta_gender' => $metaGender,
        'meta_advantage_placements' => !empty($_POST['meta_advantage_placements']) ? 1 : 0,
        'meta_placement_facebook' => !empty($_POST['meta_placement_facebook']) ? 1 : 0,
        'meta_placement_instagram' => !empty($_POST['meta_placement_instagram']) ? 1 : 0,
        'meta_catalogue_ads' => !empty($_POST['meta_catalogue_ads']) ? 1 : 0,
        'meta_bid_strategy' => $metaBid,
        'meta_cost_goal' => $metaCostGoal === null ? '' : (string)$metaCostGoal,
        'meta_interests' => trim((string)($_POST['meta_interests'] ?? '')),
        'meta_ad_texts' => $metaTexts, 'meta_headlines' => $metaHeadlines,
        'meta_description' => trim((string)($_POST['meta_description'] ?? '')),
        'meta_cta' => $metaCta,
        'tiktok_daily_budget' => $ttBudget === null ? '' : (string)$ttBudget,
        'tiktok_age_groups' => $ttAges, 'tiktok_gender' => $ttGender,
        'tiktok_catalogue_ads' => !empty($_POST['tiktok_catalogue_ads']) ? 1 : 0,
        'tiktok_bid_type' => $ttBid,
        'tiktok_bid_price' => $ttBidPrice === null ? '' : (string)$ttBidPrice,
        'tiktok_interest_note' => trim((string)($_POST['tiktok_interest_note'] ?? '')),
        'tiktok_ad_text' => $ttText, 'tiktok_cta' => $ttCta,
    ];
    $showForm = true;

    if (!$errors) {
        $values = [
            $product, $landingUrl !== '' ? $landingUrl : null, implode(',', $picked),
            $metaBudget, $pf['meta_advantage_campaign_budget'], $metaAgeMin, $metaAgeMax, $metaGender,
            $pf['meta_advantage_placements'], $pf['meta_placement_facebook'], $pf['meta_placement_instagram'],
            $pf['meta_catalogue_ads'], $metaBid, $metaCostGoal,
            trim((string)($_POST['meta_interests'] ?? '')) ?: null,
            $metaTexts ? json_encode($metaTexts) : null,
            $metaHeadlines ? json_encode($metaHeadlines) : null,
            trim((string)($_POST['meta_description'] ?? '')) ?: null,
            $metaCta,
            $ttBudget, implode(',', $ttAges), $ttGender, $pf['tiktok_catalogue_ads'], $ttBid, $ttBidPrice,
            trim((string)($_POST['tiktok_interest_note'] ?? '')) ?: null,
            $ttText !== '' ? $ttText : null, $ttCta,
        ];
        try {
            if ($id > 0) {
                $stmt = Database::pdo()->prepare(
                    'UPDATE product_profiles SET
                        product = ?, landing_url = ?, countries = ?,
                        meta_daily_budget = ?, meta_advantage_campaign_budget = ?, meta_age_min = ?, meta_age_max = ?,
                        meta_gender = ?, meta_advantage_placements = ?, meta_placement_facebook = ?, meta_placement_instagram = ?,
                        meta_catalogue_ads = ?, meta_bid_strategy = ?, meta_cost_goal = ?, meta_interests = ?,
                        meta_ad_texts = ?, meta_headlines = ?, meta_description = ?, meta_cta = ?,
                        tiktok_daily_budget = ?, tiktok_age_groups = ?, tiktok_gender = ?, tiktok_catalogue_ads = ?,
                        tiktok_bid_type = ?, tiktok_bid_price = ?, tiktok_interest_note = ?, tiktok_ad_text = ?, tiktok_cta = ?
                     WHERE id = ?'
                );
                $values[] = $id;
                $stmt->execute($values);
                $done = 'Profile saved for “' . $product . '”.';
            } else {
                $stmt = Database::pdo()->prepare(
                    'INSERT INTO product_profiles
                        (product, landing_url, countries,
                         meta_daily_budget, meta_advantage_campaign_budget, meta_age_min, meta_age_max,
                         meta_gender, meta_advantage_placements, meta_placement_facebook, meta_placement_instagram,
                         meta_catalogue_ads, meta_bid_strategy, meta_cost_goal, meta_interests,
                         meta_ad_texts, meta_headlines, meta_description, meta_cta,
                         tiktok_daily_budget, tiktok_age_groups, tiktok_gender, tiktok_catalogue_ads,
                         tiktok_bid_type, tiktok_bid_price, tiktok_interest_note, tiktok_ad_text, tiktok_cta)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute($values);
                $pf['id'] = (int)Database::pdo()->lastInsertId();
                $done = 'Profile created for “' . $product . '”.';
            }
            // Refresh the list so the saved profile shows at once.
            $profiles = Database::pdo()->query(
                'SELECT id, product, countries, landing_url, meta_daily_budget, tiktok_daily_budget, updated_at
                   FROM product_profiles ORDER BY product'
            )->fetchAll();
        } catch (Throwable $ex) {
            $errors[] = 'Saving failed. If a profile with exactly this product name already exists, edit it from the list below instead.';
        }
    }
}

// ---- Edit / new selection -----------------------------------------------------
if ($tableOk && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (isset($_GET['new'])) {
        $pf = $blank;
        $showForm = true;
    } elseif (isset($_GET['edit'])) {
        $stmt = Database::pdo()->prepare('SELECT * FROM product_profiles WHERE id = ?');
        $stmt->execute([(int)$_GET['edit']]);
        $row = $stmt->fetch();
        if ($row) {
            $pf = $rowToForm($row);
            $showForm = true;
        }
    }
}

$pageTitle = 'Product Profiles';
require __DIR__ . '/_header.php';
?>
<section class="card">
    <h1>Product Profiles</h1>
    <p class="muted">The saved settings behind the New Campaign form's <strong>Auto</strong> mode. Pick a product in Auto mode and its profile fills the whole form — landing page, countries, budgets, targeting, texts — leaving only the video to choose. Everything Auto fills stays editable in the form, and nothing is ever created until you press the form's own button.</p>

    <?php foreach ($errors as $err): ?><div class="alert"><?= e($err) ?></div><?php endforeach; ?>
    <?php if ($done): ?><div class="ok"><?= e($done) ?></div><?php endif; ?>

    <?php if (!$tableOk): ?>
    <div class="pending">
        <div class="pending-title">Setup pending — one small database step</div>
        <p>Auto-fill needs its profiles table. Run <strong>sql/migration-2026-12-07-product-profiles.sql</strong> once in phpMyAdmin (select the dashboard database → Import). It creates the table and seeds the seven products' profiles. Until then, the New Campaign form's Manual mode works exactly as before.</p>
    </div>
    <?php else: ?>

    <?php if (!$showForm): ?>
    <p><a href="profiles.php?new=1" class="btn btn-gold">+ New profile</a></p>
    <?php endif; ?>

    <?php if (!$profiles): ?>
        <p class="muted">No profiles yet — create the first one and Auto mode will start filling the campaign form for that product.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table class="mini">
        <tr><th>Product</th><th>Countries</th><th>Landing page</th><th>Meta budget</th><th>TikTok budget</th><th>Updated</th><th></th></tr>
        <?php foreach ($profiles as $pr): ?>
        <tr>
            <td><strong><?= e($pr['product']) ?></strong></td>
            <td><?= e($pr['countries'] !== '' ? $pr['countries'] : '—') ?></td>
            <td><?= $pr['landing_url'] ? e($pr['landing_url']) : '—' ?></td>
            <td><?= $pr['meta_daily_budget'] !== null ? e($money($pr['meta_daily_budget'])) . ' SAR' : '—' ?></td>
            <td><?= $pr['tiktok_daily_budget'] !== null ? e($money($pr['tiktok_daily_budget'])) . ' QAR' : '—' ?></td>
            <td><?= e($pr['updated_at']) ?></td>
            <td><a href="profiles.php?edit=<?= (int)$pr['id'] ?>">Edit</a></td>
        </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <p class="picker-hint">A profile with only countries filled is a starting point — Auto fills what the profile has and leaves the rest for you.</p>
    <?php endif; ?>

    <?php if ($showForm): ?>
    <h2><?= $pf['id'] > 0 ? 'Edit profile' : 'New profile' ?></h2>
    <form method="post" action="profiles.php">
        <?= Csrf::field() ?>
        <input type="hidden" name="profile_id" value="<?= (int)$pf['id'] ?>">
        <label>Product name — must match the Creative Library / campaign spelling exactly
            <input type="text" name="product" required list="profile-product-list" value="<?= e($pf['product']) ?>" placeholder="e.g. Ginseng Five Treasure Tea">
            <datalist id="profile-product-list">
                <?php foreach ($knownProducts as $kp): ?>
                <option value="<?= e($kp) ?>"></option>
                <?php endforeach; ?>
            </datalist>
        </label>

        <fieldset>
            <legend>Countries this product sells in</legend>
            <?php foreach ($countries as $code => $label): ?>
            <label class="check"><input type="checkbox" name="countries[]" value="<?= e($code) ?>" <?= in_array($code, $pf['countries'], true) ? 'checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
        </fieldset>

        <label>Landing page URL — the product page the ad sends people to
            <input type="url" name="landing_url" value="<?= e($pf['landing_url']) ?>" placeholder="https://globalfreesouq.com/products/…">
        </label>

        <fieldset>
            <legend><img class="picker-logo" src="assets/img/facebook.svg" alt=""> Meta — Facebook + Instagram</legend>

            <label>Daily budget (SAR) — leave empty if Auto should not set one
                <input type="number" name="meta_daily_budget" min="0" step="0.01" value="<?= e($pf['meta_daily_budget']) ?>" placeholder="e.g. 80">
            </label>
            <label class="check"><input type="checkbox" name="meta_advantage_campaign_budget" value="1" <?= $pf['meta_advantage_campaign_budget'] ? 'checked' : '' ?>> Advantage campaign budget — budget on the campaign instead of the ad set</label>

            <div class="form-row">
                <label>Age from
                    <input type="number" name="meta_age_min" min="13" max="65" value="<?= (int)$pf['meta_age_min'] ?>">
                </label>
                <label>Age to (65 = 65+)
                    <input type="number" name="meta_age_max" min="13" max="65" value="<?= (int)$pf['meta_age_max'] ?>">
                </label>
            </div>

            <label>Gender
                <select name="meta_gender">
                    <option value="all" <?= $pf['meta_gender'] === 'all' ? 'selected' : '' ?>>All</option>
                    <option value="male" <?= $pf['meta_gender'] === 'male' ? 'selected' : '' ?>>Men</option>
                    <option value="female" <?= $pf['meta_gender'] === 'female' ? 'selected' : '' ?>>Women</option>
                </select>
            </label>

            <fieldset>
                <legend>Placements</legend>
                <label class="check"><input type="checkbox" name="meta_advantage_placements" value="1" <?= $pf['meta_advantage_placements'] ? 'checked' : '' ?>> Advantage+ placements</label>
                <label class="check"><input type="checkbox" name="meta_placement_facebook" value="1" <?= $pf['meta_placement_facebook'] ? 'checked' : '' ?>> Facebook</label>
                <label class="check"><input type="checkbox" name="meta_placement_instagram" value="1" <?= $pf['meta_placement_instagram'] ? 'checked' : '' ?>> Instagram</label>
            </fieldset>

            <div class="switch-row">
                <span class="switch-label">Catalogue ads — OFF (build without catalogue)</span>
                <label class="switch"><input type="checkbox" name="meta_catalogue_ads" value="1" <?= $pf['meta_catalogue_ads'] ? 'checked' : '' ?>><span class="slider"></span></label>
            </div>

            <label>Bid strategy
                <select name="meta_bid_strategy">
                    <option value="LOWEST_COST_WITHOUT_CAP" <?= $pf['meta_bid_strategy'] === 'LOWEST_COST_WITHOUT_CAP' ? 'selected' : '' ?>>Lowest cost (no cap) — your default</option>
                    <option value="LOWEST_COST_WITH_COST_CAP" <?= $pf['meta_bid_strategy'] === 'LOWEST_COST_WITH_COST_CAP' ? 'selected' : '' ?>>Cost per result goal</option>
                </select>
            </label>
            <label>Cost goal (SAR per result — only with “Cost per result goal”, optional)
                <input type="number" name="meta_cost_goal" min="0" step="0.01" value="<?= e($pf['meta_cost_goal']) ?>" placeholder="e.g. 30">
            </label>

            <label>Detailed targeting — interests (optional, comma-separated)
                <input type="text" name="meta_interests" value="<?= e($pf['meta_interests']) ?>" placeholder="e.g. Skin care, Beauty, Herbal tea">
            </label>

            <?php for ($i = 0; $i < 5; $i++): ?>
            <label>Primary text <?= $i + 1 ?><?= $i === 0 ? ' (the ad uses this one)' : ' (optional)' ?>
                <input type="text" name="meta_ad_texts[]" value="<?= e($pf['meta_ad_texts'][$i] ?? '') ?>">
            </label>
            <?php endfor; ?>

            <?php for ($i = 0; $i < 5; $i++): ?>
            <label>Headline <?= $i + 1 ?><?= $i === 0 ? ' (the ad uses this one)' : ' (optional)' ?>
                <input type="text" name="meta_headlines[]" value="<?= e($pf['meta_headlines'][$i] ?? '') ?>">
            </label>
            <?php endfor; ?>

            <label>Description (optional)
                <input type="text" name="meta_description" value="<?= e($pf['meta_description']) ?>" placeholder="Shown under the headline on some placements">
            </label>

            <label>Call to action button
                <select name="meta_cta">
                    <option value="SHOP_NOW" <?= $pf['meta_cta'] === 'SHOP_NOW' ? 'selected' : '' ?>>Shop now</option>
                    <option value="ORDER_NOW" <?= $pf['meta_cta'] === 'ORDER_NOW' ? 'selected' : '' ?>>Order now</option>
                    <option value="LEARN_MORE" <?= $pf['meta_cta'] === 'LEARN_MORE' ? 'selected' : '' ?>>Learn more</option>
                    <option value="WHATSAPP_MESSAGE" <?= $pf['meta_cta'] === 'WHATSAPP_MESSAGE' ? 'selected' : '' ?>>Send WhatsApp message</option>
                </select>
            </label>
        </fieldset>

        <fieldset>
            <legend><img class="picker-logo" src="assets/img/tiktok.svg" alt=""> TikTok</legend>

            <label>Daily budget (QAR) — leave empty if Auto should not set one
                <input type="number" name="tiktok_daily_budget" min="0" step="0.01" value="<?= e($pf['tiktok_daily_budget']) ?>" placeholder="e.g. 80">
            </label>

            <fieldset>
                <legend>Age groups</legend>
                <?php foreach ($ttAgeAll as $code => $label): ?>
                <label class="check"><input type="checkbox" name="tiktok_age_groups[]" value="<?= e($code) ?>" <?= in_array($code, $pf['tiktok_age_groups'], true) ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </fieldset>

            <label>Gender
                <select name="tiktok_gender">
                    <option value="all" <?= $pf['tiktok_gender'] === 'all' ? 'selected' : '' ?>>All</option>
                    <option value="male" <?= $pf['tiktok_gender'] === 'male' ? 'selected' : '' ?>>Male</option>
                    <option value="female" <?= $pf['tiktok_gender'] === 'female' ? 'selected' : '' ?>>Female</option>
                </select>
            </label>

            <div class="switch-row">
                <span class="switch-label">Catalogue ads — OFF (build without catalogue)</span>
                <label class="switch"><input type="checkbox" name="tiktok_catalogue_ads" value="1" <?= $pf['tiktok_catalogue_ads'] ? 'checked' : '' ?>><span class="slider"></span></label>
            </div>

            <label>Bid strategy
                <select name="tiktok_bid_type">
                    <option value="BID_TYPE_NO_BID" <?= $pf['tiktok_bid_type'] === 'BID_TYPE_NO_BID' ? 'selected' : '' ?>>Maximum results — your default</option>
                    <option value="BID_TYPE_CUSTOM" <?= $pf['tiktok_bid_type'] === 'BID_TYPE_CUSTOM' ? 'selected' : '' ?>>Lowest cost (with a bid)</option>
                </select>
            </label>
            <label>Bid (QAR — only with “Lowest cost”, optional)
                <input type="number" name="tiktok_bid_price" min="0" step="0.01" value="<?= e($pf['tiktok_bid_price']) ?>" placeholder="e.g. 5">
            </label>

            <label>Interest categories — note (optional)
                <input type="text" name="tiktok_interest_note" value="<?= e($pf['tiktok_interest_note']) ?>" placeholder="e.g. Beauty & personal care">
            </label>

            <label>Ad text (up to 100 characters)
                <input type="text" name="tiktok_ad_text" maxlength="100" value="<?= e($pf['tiktok_ad_text']) ?>">
            </label>

            <label>Call to action button
                <select name="tiktok_cta">
                    <option value="SHOP_NOW" <?= $pf['tiktok_cta'] === 'SHOP_NOW' ? 'selected' : '' ?>>Shop now</option>
                    <option value="ORDER_NOW" <?= $pf['tiktok_cta'] === 'ORDER_NOW' ? 'selected' : '' ?>>Order now</option>
                </select>
            </label>
        </fieldset>

        <button type="submit" class="btn btn-gold wide">Save profile</button>
        <p class="campaign-link"><a href="profiles.php">← Back to the profile list</a></p>
    </form>
    <?php endif; ?>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
