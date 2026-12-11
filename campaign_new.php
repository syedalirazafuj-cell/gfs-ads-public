<?php
/**
 * New Campaign — the FULL brief, prepared PAUSED on each chosen platform.
 * MAIN role only (guests never see this page or its controls).
 *
 * The form mirrors what the owner normally picks when he builds a campaign
 * by hand in Meta Ads Manager / TikTok Ads Manager, with his standing
 * defaults baked in:
 *  - Catalogue ads OFF on both platforms (he always removes the catalogue).
 *  - Meta: GFS pixel (1833176984553381) + Purchase event; budget on the
 *    AD SET (Advantage campaign budget OFF unless ticked).
 *  - Campaigns are ALWAYS created PAUSED / DISABLED — never live.
 *
 * Flow: the brief is saved locally (one row per chosen platform, all
 * fields persisted — ad texts/headlines as JSON, everything else in the
 * settings JSON). If a platform is connected, its client runs the full
 * build and the returned external IDs + step log are stored with the row.
 * Until a platform is connected, rows land as "awaiting_connection" —
 * which is the truthful state.
 *
 * NOTE: the campaigns table needs the 2026-12-06 columns for this form —
 * run sql/migration-2026-12-06-campaign-fields.sql once (see README §7).
 *
 * AUTO mode (Dec 2026): the Fill mode toggle at the top switches between
 * Manual (this form exactly as it has always been) and Auto, where picking
 * a product fills the whole form from its saved profile
 * (product_profiles, edited on profiles.php; data via profile_api.php +
 * assets/js/auto_fill.js). Auto only FILLS — every field stays editable,
 * the form is never auto-submitted, and campaigns are still created
 * PAUSED by the unchanged submit path below. If the profiles table is
 * missing, Auto reports "setup pending" and Manual is unaffected.
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireMain();

$countries = ['SA' => 'Saudi Arabia', 'AE' => 'United Arab Emirates', 'OM' => 'Oman', 'QA' => 'Qatar', 'KW' => 'Kuwait', 'BH' => 'Bahrain'];
$errors = [];
$done = null;
$buildNotes = []; // platform => step-log lines from the platform build

$creatives = [];
try {
    $creatives = Database::pdo()->query('SELECT id, title, product, file_name, size_bytes FROM creatives ORDER BY created_at DESC')->fetchAll();
} catch (Throwable $ignored) {
}

// Creative review marks (side table creative_marks — see creatives.php):
// id => 'good' | 'risky' | 'borderline', shown as a badge in the picker
// below. Any failure simply means "no marks" and changes nothing else.
$creativeMarks = [];
try {
    Database::pdo()->exec(
        'CREATE TABLE IF NOT EXISTS creative_marks (
             creative_id INT PRIMARY KEY,
             status VARCHAR(16) NOT NULL,
             updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
         )'
    );
    foreach (Database::pdo()->query('SELECT creative_id, status FROM creative_marks')->fetchAll() as $markRow) {
        $creativeMarks[(int)$markRow['creative_id']] = (string)$markRow['status'];
    }
} catch (Throwable $ignored) {
    $creativeMarks = [];
}

// Badge CSS class + label per review status (same wording as the badge
// in the Creative Library).
$markBadge = static function (string $status): array {
    return [
        'good'       => ['mark-good', '✓ GOOD TO GO'],
        'risky'      => ['mark-risky', '⚠ DO NOT USE — CLAIMS RISK'],
        'borderline' => ['mark-borderline', '◐ BORDERLINE — HELD OUT'],
    ][$status] ?? ['', ''];
};

// Known product names (from the library and past campaigns) — used for the
// Product field's suggestion list and to filter the creative picker, so the
// owner picks the exact spelling a creative was filed under.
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

// Auto-fill profiles (the product_profiles table — see
// sql/migration-2026-12-07-product-profiles.sql). If the table does not
// exist yet, Auto mode simply reports "setup pending" and Manual mode is
// completely unaffected. Profile product names join the suggestion list
// so the owner can pick the exact spelling Auto mode will look up.
$profilesReady = false;
try {
    $profileProducts = Database::pdo()->query('SELECT product FROM product_profiles ORDER BY product')->fetchAll(PDO::FETCH_COLUMN);
    $profilesReady = true;
    $knownProducts = array_values(array_unique(array_merge($knownProducts, $profileProducts)));
    sort($knownProducts);
} catch (Throwable $ignored) {
}

/** Trim a list of posted strings, dropping the empty ones. */
$cleanList = static function ($v): array {
    $out = [];
    foreach ((array)$v as $item) {
        $item = trim((string)$item);
        if ($item !== '') $out[] = $item;
    }
    return $out;
};
/** Posted datetime-local value → 'Y-m-d H:i:s', or null when empty/invalid. */
$toTimestamp = static function ($v): ?string {
    $v = trim((string)$v);
    if ($v === '') return null;
    $t = strtotime($v);
    return $t === false ? null : date('Y-m-d H:i:s', $t);
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::verify();

    // ---- Common brief -------------------------------------------------------
    $product    = trim((string)($_POST['product'] ?? ''));
    $baseName   = trim((string)($_POST['campaign_name'] ?? '')); // optional — Auto mode generates it
    $platforms  = array_values(array_intersect((array)($_POST['platforms'] ?? []), ['meta', 'tiktok']));
    $picked     = array_values(array_intersect((array)($_POST['countries'] ?? []), array_keys($countries)));
    $landingUrl = trim((string)($_POST['landing_url'] ?? ''));
    if ($landingUrl !== '' && !preg_match('#^https?://#i', $landingUrl)) {
        $landingUrl = 'https://' . $landingUrl;
    }
    // Resolve a library creative ID to the record the clients need
    // (stored file + title). Unknown IDs resolve to null; a record whose
    // file is missing keeps an empty file path — the clients log and
    // skip those honestly at build time.
    $resolveCreative = static function (int $id) use ($creatives): ?array {
        if ($id <= 0) return null;
        foreach ($creatives as $cr) {
            if ((int)$cr['id'] === $id) {
                $path = GFS_ADS_HOME . '/storage/uploads/' . (string)$cr['file_name'];
                return [
                    'library_id' => $id,
                    'file'  => is_file($path) ? $path : '',
                    'title' => (string)$cr['title'],
                ];
            }
        }
        return null;
    };

    // ---- Meta ad sets -------------------------------------------------------
    // One or more ad-set blocks, each with its own budget, age range,
    // gender and chosen videos (max 5 per set, max 6 sets). Countries
    // stay shared at the top of the form — every ad set in the campaign
    // targets the same countries.
    $metaAdSets = [];
    foreach ((array)($_POST['meta_adsets'] ?? []) as $rawSet) {
        if (!is_array($rawSet)) continue;
        $setGenderRaw = (string)($rawSet['gender'] ?? 'all');
        $setCreatives = [];
        foreach ((array)($rawSet['creative_ids'] ?? []) as $cid) {
            $rc = $resolveCreative((int)$cid);
            if ($rc !== null) $setCreatives[] = $rc;
            if (count($setCreatives) >= 5) break;
        }
        $metaAdSets[] = [
            'daily_budget' => (float)($rawSet['budget'] ?? 0),
            'age_min' => (int)($rawSet['age_min'] ?? 18),
            'age_max' => (int)($rawSet['age_max'] ?? 65),
            'gender'  => in_array($setGenderRaw, ['all', 'male', 'female'], true) ? $setGenderRaw : 'all',
            'creatives' => $setCreatives,
        ];
        if (count($metaAdSets) >= 6) break;
    }
    if (!$metaAdSets) {
        $metaAdSets[] = ['daily_budget' => 0, 'age_min' => 18, 'age_max' => 65, 'gender' => 'all', 'creatives' => []];
    }

    // ---- TikTok creatives ---------------------------------------------------
    // TikTok's structure: one ad group per chosen video, one ad in each
    // (max 6 videos). None chosen = one ad group without an ad.
    $ttCreatives = [];
    foreach ((array)($_POST['tiktok_creative_ids'] ?? []) as $cid) {
        $rc = $resolveCreative((int)$cid);
        if ($rc !== null) $ttCreatives[] = $rc;
        if (count($ttCreatives) >= 6) break;
    }

    // ---- Meta fields (shared by every ad set; budget, ages and gender
    // live on each ad-set block, parsed above) ------------------------------
    $metaAdvPl     = !empty($_POST['meta_advantage_placements']);
    $metaPlFb      = !empty($_POST['meta_placement_facebook']);
    $metaPlIg      = !empty($_POST['meta_placement_instagram']);
    $metaCatalogue = !empty($_POST['meta_catalogue_ads']);
    $metaAcb       = !empty($_POST['meta_advantage_campaign_budget']);
    $metaBudgetType = (($_POST['meta_budget_type'] ?? 'daily') === 'lifetime') ? 'lifetime' : 'daily';
    $metaBidRaw    = (string)($_POST['meta_bid_strategy'] ?? '');
    $metaBid       = in_array($metaBidRaw, ['LOWEST_COST_WITHOUT_CAP', 'LOWEST_COST_WITH_COST_CAP'], true) ? $metaBidRaw : 'LOWEST_COST_WITHOUT_CAP';
    $metaCostGoal  = (float)($_POST['meta_cost_goal'] ?? 0);
    $metaStart     = $toTimestamp($_POST['meta_start_time'] ?? '');
    $metaEnd       = $toTimestamp($_POST['meta_end_time'] ?? '');
    $metaInterestsText = trim((string)($_POST['meta_interests'] ?? ''));
    $metaInterests = $metaInterestsText === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $metaInterestsText))));
    $metaTexts     = $cleanList($_POST['meta_ad_texts'] ?? []);
    $metaHeadlines = $cleanList($_POST['meta_headlines'] ?? []);
    $metaDesc      = trim((string)($_POST['meta_description'] ?? ''));
    $metaCtaRaw    = (string)($_POST['meta_cta'] ?? '');
    $metaCta       = in_array($metaCtaRaw, ['SHOP_NOW', 'ORDER_NOW', 'LEARN_MORE', 'WHATSAPP_MESSAGE'], true) ? $metaCtaRaw : 'SHOP_NOW';

    // ---- TikTok fields ----------------------------------------------------------
    $ttBudget    = (float)($_POST['tiktok_daily_budget'] ?? 0);
    $ttAgeAll    = ['AGE_18_24', 'AGE_25_34', 'AGE_35_44', 'AGE_45_54', 'AGE_55_100'];
    $ttAges      = array_values(array_intersect((array)($_POST['tiktok_age_groups'] ?? []), $ttAgeAll));
    $ttGenderRaw = (string)($_POST['tiktok_gender'] ?? 'all');
    $ttGender    = in_array($ttGenderRaw, ['all', 'male', 'female'], true) ? $ttGenderRaw : 'all';
    $ttCatalogue = !empty($_POST['tiktok_catalogue_ads']);
    $ttBidRaw    = (string)($_POST['tiktok_bid_type'] ?? '');
    $ttBid       = in_array($ttBidRaw, ['BID_TYPE_NO_BID', 'BID_TYPE_CUSTOM'], true) ? $ttBidRaw : 'BID_TYPE_NO_BID';
    $ttBidPrice  = (float)($_POST['tiktok_bid_price'] ?? 0);
    $ttStart     = $toTimestamp($_POST['tiktok_start_time'] ?? '');
    $ttEnd       = $toTimestamp($_POST['tiktok_end_time'] ?? '');
    $ttInterestNote = trim((string)($_POST['tiktok_interest_note'] ?? ''));
    $ttText      = trim((string)($_POST['tiktok_ad_text'] ?? ''));
    if (mb_strlen($ttText) > 100) $ttText = mb_substr($ttText, 0, 100); // TikTok ad text limit
    $ttCtaRaw    = (string)($_POST['tiktok_cta'] ?? '');
    $ttCta       = in_array($ttCtaRaw, ['SHOP_NOW', 'ORDER_NOW'], true) ? $ttCtaRaw : 'SHOP_NOW';

    // ---- Validation --------------------------------------------------------------
    if ($product === '')  $errors[] = 'Please enter the product name.';
    if (!$platforms)      $errors[] = 'Choose where the campaign will run: Meta, TikTok, or both.';
    if (!$picked)         $errors[] = 'Choose at least one country.';
    if ($landingUrl === '') $errors[] = 'Please enter the landing page URL — the product page the ad sends people to.';
    if (in_array('meta', $platforms, true)) {
        foreach ($metaAdSets as $si => $setDef) {
            $setLabel = 'Meta ad set ' . ($si + 1);
            if (!$metaAcb && $setDef['daily_budget'] <= 0) {
                $errors[] = $setLabel . ': the daily budget must be greater than zero.';
            }
            if ($setDef['age_min'] < 13 || $setDef['age_max'] > 65 || $setDef['age_min'] > $setDef['age_max']) {
                $errors[] = $setLabel . ': check the age range (minimum 13, maximum 65, and the minimum must not be above the maximum).';
            }
        }
        if ($metaAcb && $metaAdSets[0]['daily_budget'] <= 0) {
            $errors[] = 'Meta: with Advantage campaign budget ON, Ad Set 1\'s budget becomes the campaign budget — it must be greater than zero.';
        }
        if ($metaStart !== null && $metaEnd !== null && $metaEnd <= $metaStart) {
            $errors[] = 'Meta: the end time must be after the start time.';
        }
        if ($metaBudgetType === 'lifetime' && !$metaAcb) {
            $errors[] = 'Meta: a lifetime (campaign) budget needs Advantage campaign budget ON.';
        }
        if ($metaBudgetType === 'lifetime' && $metaEnd === null) {
            $errors[] = 'Meta: a lifetime budget needs an end time.';
        }
    }
    if (in_array('tiktok', $platforms, true)) {
        if ($ttBudget <= 0) $errors[] = 'TikTok: the daily budget must be greater than zero.';
        if (!$ttAges)        $errors[] = 'TikTok: choose at least one age group.';
        if ($ttStart !== null && $ttEnd !== null && $ttEnd <= $ttStart) {
            $errors[] = 'TikTok: the end time must be after the start time.';
        }
    }

    if (!$errors) {
        $pdo = Database::pdo();
        $made = [];
        $structure = [];
        // Meta's representative creative for the campaigns row: the first
        // video of the first ad set that has one.
        $firstMetaCreative = null;
        foreach ($metaAdSets as $setDef) {
            if (!empty($setDef['creatives'])) { $firstMetaCreative = $setDef['creatives'][0]; break; }
        }
        foreach ($platforms as $platform) {
            $currency = $platform === 'meta' ? 'SAR' : 'QAR';
            // Campaign name: an owner-typed / Auto-generated name wins.
            // With both platforms ticked, the generated "Meta + TikTok"
            // segment becomes the row's own platform; any other name gets
            // the platform appended so the two rows stay distinguishable.
            // No name given → the long-standing generated name, unchanged.
            if ($baseName !== '') {
                if (count($platforms) > 1) {
                    $name = strpos($baseName, 'Meta + TikTok') !== false
                        ? str_replace('Meta + TikTok', ucfirst($platform), $baseName)
                        : $baseName . ' — ' . ucfirst($platform);
                } else {
                    $name = str_replace('Meta + TikTok', ucfirst($platform), $baseName);
                }
            } else {
                $name = $product . ' — ' . ucfirst($platform) . ' — ' . date('M Y');
            }
            $status = 'awaiting_connection';
            $externalId = null;

            if ($platform === 'meta') {
                // The row's daily budget is the campaign's true daily
                // total: Ad Set 1's budget when it sits on the campaign
                // (Advantage campaign budget), otherwise the sum of the
                // ad sets' budgets.
                $metaTotalBudget = 0.0;
                foreach ($metaAdSets as $setDef) $metaTotalBudget += $setDef['daily_budget'];
                $budget = $metaAcb ? $metaAdSets[0]['daily_budget'] : $metaTotalBudget;
                $creativeId = $firstMetaCreative['library_id'] ?? null;
                $settings = [
                    'landing_url' => $landingUrl,
                    'budget_level' => $metaAcb ? 'campaign' : 'adset',
                    'budget_type' => $metaBudgetType,
                    'bid_strategy' => $metaBid,
                    'cost_goal' => $metaCostGoal > 0 ? $metaCostGoal : null,
                    'age_min' => $metaAdSets[0]['age_min'],
                    'age_max' => $metaAdSets[0]['age_max'],
                    'gender' => $metaAdSets[0]['gender'],
                    'ad_sets' => array_map(static function ($setDef) {
                        return [
                            'daily_budget' => $setDef['daily_budget'],
                            'age_min' => $setDef['age_min'],
                            'age_max' => $setDef['age_max'],
                            'gender' => $setDef['gender'],
                            'creative_ids' => array_map(static fn($c) => $c['library_id'], $setDef['creatives']),
                        ];
                    }, $metaAdSets),
                    'advantage_placements' => $metaAdvPl,
                    'placements' => ['facebook' => $metaPlFb, 'instagram' => $metaPlIg],
                    'catalogue_ads' => $metaCatalogue,
                    'pixel_id' => '1833176984553381',
                    'event' => 'PURCHASE',
                    'start_time' => $metaStart,
                    'end_time' => $metaEnd,
                    'interests_text' => $metaInterestsText,
                    'step_log' => [],
                ];
                $brief = [
                    'name' => $name,
                    'product' => $product,
                    'countries' => $picked,
                    'landing_url' => $landingUrl,
                    'daily_budget' => $budget,
                    'daily_budget_minor' => (int)round($metaAdSets[0]['daily_budget'] * 100),
                    'budget_level' => $metaAcb ? 'campaign' : 'adset',
                    'budget_type' => $metaBudgetType,
                    'bid_strategy' => $metaBid,
                    'cost_goal_minor' => $metaCostGoal > 0 ? (int)round($metaCostGoal * 100) : null,
                    'age_min' => $metaAdSets[0]['age_min'],
                    'age_max' => $metaAdSets[0]['age_max'],
                    'gender' => $metaAdSets[0]['gender'],
                    'ad_sets' => array_map(static function ($setDef) {
                        return [
                            'daily_budget_minor' => (int)round($setDef['daily_budget'] * 100),
                            'age_min' => $setDef['age_min'],
                            'age_max' => $setDef['age_max'],
                            'gender' => $setDef['gender'],
                            'creatives' => $setDef['creatives'],
                        ];
                    }, $metaAdSets),
                    'advantage_placements' => $metaAdvPl,
                    'placements' => ['facebook' => $metaPlFb, 'instagram' => $metaPlIg],
                    'catalogue_ads' => $metaCatalogue,
                    'ad_texts' => $metaTexts,
                    'headlines' => $metaHeadlines,
                    'description' => $metaDesc,
                    'cta' => $metaCta,
                    'start_time' => $metaStart,
                    'end_time' => $metaEnd,
                    'interests' => $metaInterests,
                    'creative_id' => $creativeId,
                    'creative_file' => $firstMetaCreative['file'] ?? null,
                    'creative_title' => $firstMetaCreative['title'] ?? '',
                ];
                $client = new MetaAdsClient();
                $adTextsJson = $metaTexts ? json_encode($metaTexts) : null;
                $headlinesJson = $metaHeadlines ? json_encode($metaHeadlines) : null;
                $descVal = $metaDesc !== '' ? $metaDesc : null;
                $ctaVal = $metaCta;
            } else {
                $budget = $ttBudget;
                $creativeId = $ttCreatives[0]['library_id'] ?? null;
                $settings = [
                    'landing_url' => $landingUrl,
                    'age_groups' => $ttAges,
                    'gender' => $ttGender,
                    'placements' => ['PLACEMENT_TIKTOK'],
                    'search_results' => true,
                    'catalogue_ads' => $ttCatalogue,
                    'creative_ids' => array_map(static fn($c) => $c['library_id'], $ttCreatives),
                    'bid_type' => $ttBid,
                    'bid_price' => $ttBidPrice > 0 ? $ttBidPrice : null,
                    'start_time' => $ttStart,
                    'end_time' => $ttEnd,
                    'interest_note' => $ttInterestNote,
                    'identity' => '@globalfreesouq',
                    'step_log' => [],
                ];
                $brief = [
                    'name' => $name,
                    'product' => $product,
                    'countries' => $picked,
                    'landing_url' => $landingUrl,
                    'daily_budget' => $ttBudget,
                    'age_groups' => $ttAges,
                    'gender_api' => $ttGender === 'male' ? 'GENDER_MALE' : ($ttGender === 'female' ? 'GENDER_FEMALE' : 'GENDER_UNLIMITED'),
                    'bid_type' => $ttBid,
                    'bid_price' => $ttBidPrice > 0 ? $ttBidPrice : null,
                    'start_time' => $ttStart,
                    'end_time' => $ttEnd,
                    'ad_text' => $ttText,
                    'cta' => $ttCta,
                    'catalogue_ads' => $ttCatalogue,
                    'creatives' => $ttCreatives,
                    'creative_id' => $creativeId,
                    'creative_file' => $ttCreatives[0]['file'] ?? null,
                    'creative_title' => $ttCreatives[0]['title'] ?? '',
                ];
                $client = new TikTokAdsClient();
                $adTextsJson = $ttText !== '' ? json_encode([$ttText]) : null;
                $headlinesJson = null;
                $descVal = null;
                $ctaVal = $ttCta;
            }

            // If the platform is live, run the FULL build there now —
            // every object is created PAUSED / DISABLED, never live.
            if ($client->isConfigured()) {
                $res = $client->createCampaignDisabled($brief);
                $settings['step_log'] = $res['data']['step_log'] ?? [];
                if ($settings['step_log']) {
                    $buildNotes[$platform] = $settings['step_log'];
                }
                if (!empty($res['data']) && is_array($res['data'])) {
                    $settings['external'] = array_filter([
                        'campaign_id' => $res['data']['campaign_id'] ?? null,
                        'adset_id'    => $res['data']['adset_id'] ?? null,
                        'adgroup_id'  => $res['data']['adgroup_id'] ?? null,
                        'creative_id' => $res['data']['creative_id'] ?? null,
                        'ad_id'       => $res['data']['ad_id'] ?? null,
                    ]);
                    if (!empty($res['data']['adsets']))   $settings['external']['adsets']   = $res['data']['adsets'];
                    if (!empty($res['data']['adgroups'])) $settings['external']['adgroups'] = $res['data']['adgroups'];
                }
                if ($res['ok']) {
                    $status = 'paused';
                    $externalId = $res['data']['campaign_id'] ?? ($res['data']['id'] ?? null);
                } else {
                    $status = 'error';
                }
            }

            try {
                $stmt = $pdo->prepare(
                    'INSERT INTO campaigns (platform, external_id, name, product, countries, daily_budget, currency, status, creative_id, created_by, landing_url, ad_texts, headlines, ad_description, cta, settings)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $stmt->execute([
                    $platform, $externalId, $name, $product,
                    implode(',', $picked), $budget, $currency, $status,
                    $creativeId, (int)$user['id'],
                    $landingUrl, $adTextsJson, $headlinesJson, $descVal, $ctaVal,
                    json_encode($settings),
                ]);
                $made[] = ucfirst($platform) . ': ' . $status;
                if ($platform === 'meta') {
                    $vids = 0;
                    foreach ($metaAdSets as $setDef) $vids += count($setDef['creatives']);
                    $structure[] = 'Meta: 1 campaign · ' . count($metaAdSets) . ' ad set(s) · ' . $vids . ' video(s)';
                } else {
                    $structure[] = 'TikTok: 1 campaign · ' . max(1, count($ttCreatives)) . ' ad group(s) · ' . count($ttCreatives) . ' video(s)';
                }
            } catch (Throwable $ex) {
                $errors[] = 'Saving the ' . ucfirst($platform) . ' brief failed. If this keeps happening, run sql/migration-2026-12-06-campaign-fields.sql once in phpMyAdmin, then try again.';
                $made[] = ucfirst($platform) . ': save failed';
            }
        }
        if ($made) {
            $done = 'Campaign brief saved — ' . implode(' · ', $made) . '.'
                . ($structure ? ' Structure — ' . implode(' · ', $structure) . '.' : '')
                . ' Nothing is live: campaigns are always created paused and only launch after the owner\'s approval.';
        }
    }
}

$pageTitle = 'New Campaign';
require __DIR__ . '/_header.php';

// Platform pre-selection from the dashboard's create panel:
// ?run=both (default) ticks both platforms, ?run=meta / ?run=tiktok tick one.
$run = (string)($_GET['run'] ?? 'both');
$tickMeta   = $run !== 'tiktok';
$tickTiktok = $run !== 'meta';
// One Meta ad-set block. Block 0 carries the canonical input IDs the
// Auto-fill script writes to (meta-daily-budget, meta-age-min,
// meta-age-max, meta-gender); adsets.js clones further blocks from the
// <template> at the bottom of the page (index placeholder __IDX__).
// The video grids inside the blocks are filled by adsets.js from the
// page's creatives JSON, so the card markup lives in exactly one place.
$renderAdSetBlock = static function ($idx, bool $canonical): string {
    $s = (string)$idx;
    $idB   = $canonical ? ' id="meta-daily-budget"' : '';
    $idMin = $canonical ? ' id="meta-age-min"' : '';
    $idMax = $canonical ? ' id="meta-age-max"' : '';
    $idG   = $canonical ? ' id="meta-gender"' : '';
    $html = '<div class="adset-block" data-adset-block>';
    $html .= '<div class="adset-head"><strong class="adset-title">Ad Set ' . ($s === '__IDX__' ? 'N' : (string)((int)$s + 1)) . '</strong>'
        . '<button type="button" class="btn btn-small adset-remove"' . ($canonical ? ' hidden' : '') . '>Remove this ad set</button></div>';
    $html .= '<div class="form-row">'
        . '<label>Daily budget (SAR)<input type="number" name="meta_adsets[' . $s . '][budget]"' . $idB . ' class="adset-budget" min="1" step="0.01" placeholder="e.g. 40"></label>'
        . '<label>Age from<input type="number" name="meta_adsets[' . $s . '][age_min]"' . $idMin . ' min="13" max="65" value="18"></label>'
        . '<label>Age to (65 = 65+)<input type="number" name="meta_adsets[' . $s . '][age_max]"' . $idMax . ' min="13" max="65" value="65"></label>'
        . '</div>';
    $html .= '<label>Gender<select name="meta_adsets[' . $s . '][gender]"' . $idG . '>'
        . '<option value="all" selected>All</option><option value="male">Men</option><option value="female">Women</option></select></label>';
    $html .= '<p class="picker-hint">Pick up to 5 videos for this ad set — each becomes one ad. Press play on any video to watch it first.</p>';
    $html .= '<label class="check"><input type="checkbox" class="grid-product-only" checked> Show only this product\'s videos</label>';
    $html .= '<p class="picker-hint grid-count"></p>';
    $html .= '<div class="creative-grid" data-creative-grid="meta"></div>';
    $html .= '</div>';
    return $html;
};
?>
<section class="card">
    <h1>New Campaign</h1>
    <p class="muted">One form, both platforms — with the same choices you normally make in Ads Manager. The campaign is prepared <strong>paused</strong> — it never starts by itself.</p>

    <?php foreach ($errors as $err): ?><div class="alert"><?= e($err) ?></div><?php endforeach; ?>
    <?php if ($done): ?><div class="ok"><?= e($done) ?></div><?php endif; ?>
    <?php if ($done && $buildNotes): ?>
    <div class="notes">
        <strong>Build notes — what was created on each platform</strong>
        <?php foreach ($buildNotes as $bp => $lines): ?>
        <p class="muted"><?= e(ucfirst($bp)) ?></p>
        <ul>
            <?php foreach ($lines as $ln): ?><li><?= e($ln) ?></li><?php endforeach; ?>
        </ul>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <form method="post" action="campaign_new.php">
        <?= Csrf::field() ?>
        <fieldset>
            <legend>Fill mode</legend>
            <div class="picker-modes">
                <label class="check"><input type="radio" name="fill_mode" value="manual" checked> Manual — I fill everything myself</label>
                <label class="check"><input type="radio" name="fill_mode" value="auto"> Auto — fill the form from the product's saved profile</label>
            </div>
            <p class="picker-hint" id="auto-status" data-setup="<?= $profilesReady ? 'ready' : 'pending' ?>">Manual mode: the form works exactly as it always has. Switch to Auto, then pick a product — its saved settings, texts and countries fill in for you. Everything stays editable, and nothing is created until you press the button at the bottom.<?php if (!$profilesReady): ?> Auto-fill itself is still waiting for one small database step (see the Product Profiles page) — Manual is unaffected.<?php endif; ?></p>
        </fieldset>

        <label>Product
            <input type="text" name="product" id="campaign-product" required list="product-list" placeholder="e.g. Ginseng Five Treasure Tea">
            <datalist id="product-list">
                <?php foreach ($knownProducts as $kp): ?>
                <option value="<?= e($kp) ?>"></option>
                <?php endforeach; ?>
            </datalist>
        </label>
        <?php if ($profilesReady && !empty($profileProducts)): ?>
        <div class="auto-chips" id="auto-chips" hidden>
            <span class="auto-chips-label">Auto mode: tap a product and its saved profile fills the whole form — no typing needed.</span>
            <?php foreach ($profileProducts as $pp): ?>
            <button type="button" class="auto-chip" data-product="<?= e($pp) ?>"><?= e($pp) ?></button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <label>Campaign name (optional)
            <input type="text" name="campaign_name" id="campaign-name" placeholder="Leave empty and the name is made for you">
        </label>
        <p class="picker-hint">In Auto mode the name is made for you — product, platform and date — and you can change it. With both platforms ticked, each saved campaign carries its own platform name.</p>

        <fieldset>
            <legend>Where will the campaign run?</legend>
            <p class="picker-hint">Tick the platform list below: tick <strong>both</strong> to send the campaign to both platforms, or tick <strong>one</strong> to send it to that platform only.</p>
            <div class="platform-picker">
                <label class="platform-option"><input type="checkbox" class="platform-box" name="platforms[]" value="meta" <?= $tickMeta ? 'checked' : '' ?>> <img class="picker-logo" src="assets/img/facebook.svg" alt=""> <span>Meta<span class="small-en">Facebook + Instagram</span></span></label>
                <label class="platform-option"><input type="checkbox" class="platform-box" name="platforms[]" value="tiktok" <?= $tickTiktok ? 'checked' : '' ?>> <img class="picker-logo" src="assets/img/tiktok.svg" alt=""> <span>TikTok</span></label>
            </div>
        </fieldset>

        <fieldset>
            <legend>Countries</legend>
            <?php foreach ($countries as $code => $label): ?>
            <label class="check"><input type="checkbox" class="country-box" name="countries[]" value="<?= e($code) ?>" checked> <?= e($label) ?></label>
            <?php endforeach; ?>
        </fieldset>

        <label>Landing page URL — the product page the ad sends people to
            <input type="url" name="landing_url" id="landing-url" value="https://globalfreesouq.com/products/" placeholder="https://globalfreesouq.com/products/…">
        </label>

        <p class="muted">Videos are picked further down, inside each platform's own section — Meta and TikTok each take their own videos. Need to add a video first? Open the <a href="creatives.php">Creative Library</a> and upload it there — one upload can be used on both platforms.</p>

        <fieldset id="meta-section">
            <legend><img class="picker-logo" src="assets/img/facebook.svg" alt=""> Meta — Facebook + Instagram</legend>

            <label class="check"><input type="checkbox" name="meta_advantage_campaign_budget" id="meta-acb" value="1"> Advantage campaign budget — move the budget to the campaign instead</label>
            <label>Budget type (with Advantage campaign budget ON)
                <select name="meta_budget_type" id="meta-budget-type">
                    <option value="daily" selected>Daily budget</option>
                    <option value="lifetime">Lifetime (campaign) budget — total for the whole run, needs an end time</option>
                </select>
            </label>
            <p class="picker-hint">Leave unticked (your normal setup): every ad set below carries its own daily budget. Ticked: the budget moves to the campaign, and Ad Set 1's budget becomes the campaign budget.</p>

            <fieldset>
                <legend>Placements</legend>
                <label class="check"><input type="checkbox" name="meta_advantage_placements" id="meta-adv-placements" value="1" checked> Advantage+ placements</label>
                <p class="picker-hint">Untick Advantage+ to choose the placements yourself:</p>
                <label class="check"><input type="checkbox" name="meta_placement_facebook" id="meta-pl-fb" value="1" checked> Facebook</label>
                <label class="check"><input type="checkbox" name="meta_placement_instagram" id="meta-pl-ig" value="1" checked> Instagram</label>
            </fieldset>

            <div class="switch-row">
                <span class="switch-label">Catalogue ads — OFF (build without catalogue)</span>
                <label class="switch"><input type="checkbox" name="meta_catalogue_ads" id="meta-catalogue" value="1"><span class="slider"></span></label>
            </div>
            <p class="picker-hint">You always remove the catalogue when you build by hand — this stays OFF unless you switch it on here.</p>

            <p class="fixed-line">Pixel: <strong>GFS (1833176984553381)</strong> · Optimisation event: <strong>Purchase</strong> — fixed for every campaign.</p>

            <label>Bid strategy
                <select name="meta_bid_strategy" id="meta-bid-strategy">
                    <option value="LOWEST_COST_WITHOUT_CAP" selected>Lowest cost (no cap) — your default</option>
                    <option value="LOWEST_COST_WITH_COST_CAP">Cost per result goal</option>
                </select>
            </label>
            <label>Cost goal (SAR per result — only with “Cost per result goal”, optional)
                <input type="number" name="meta_cost_goal" id="meta-cost-goal" min="0" step="0.01" placeholder="e.g. 30">
            </label>

            <div class="form-row">
                <label>Start (optional)
                    <input type="datetime-local" name="meta_start_time">
                </label>
                <label>End (optional)
                    <input type="datetime-local" name="meta_end_time">
                </label>
            </div>

            <label>Detailed targeting — interests (optional, comma-separated)
                <input type="text" name="meta_interests" id="meta-interests" placeholder="e.g. Skin care, Beauty, Herbal tea">
            </label>
            <p class="picker-hint">Names are matched to Meta interest IDs at build time; any name that cannot be matched is saved as text with the campaign instead of failing the build.</p>

            <label>Primary text 1 (the ad uses this one)
                <input type="text" class="meta-ad-text" name="meta_ad_texts[]" placeholder="e.g. شاي الجينسنغ الخمسة كنوز 84.87 ريال بدلاً من 169.74…">
            </label>
            <label>Primary text 2 (optional)
                <input type="text" class="meta-ad-text" name="meta_ad_texts[]">
            </label>
            <label>Primary text 3 (optional)
                <input type="text" class="meta-ad-text" name="meta_ad_texts[]">
            </label>
            <label>Primary text 4 (optional)
                <input type="text" class="meta-ad-text" name="meta_ad_texts[]">
            </label>
            <label>Primary text 5 (optional)
                <input type="text" class="meta-ad-text" name="meta_ad_texts[]">
            </label>

            <label>Headline 1 (the ad uses this one)
                <input type="text" class="meta-headline" name="meta_headlines[]" placeholder="e.g. توصيل مجاني — الدفع عند الاستلام">
            </label>
            <label>Headline 2 (optional)
                <input type="text" class="meta-headline" name="meta_headlines[]">
            </label>
            <label>Headline 3 (optional)
                <input type="text" class="meta-headline" name="meta_headlines[]">
            </label>
            <label>Headline 4 (optional)
                <input type="text" class="meta-headline" name="meta_headlines[]">
            </label>
            <label>Headline 5 (optional)
                <input type="text" class="meta-headline" name="meta_headlines[]">
            </label>

            <label>Description (optional)
                <input type="text" name="meta_description" id="meta-description" placeholder="Shown under the headline on some placements">
            </label>

            <label>Call to action button
                <select name="meta_cta" id="meta-cta">
                    <option value="SHOP_NOW" selected>Shop now</option>
                    <option value="ORDER_NOW">Order now</option>
                    <option value="LEARN_MORE">Learn more</option>
                    <option value="WHATSAPP_MESSAGE">Send WhatsApp message</option>
                </select>
            </label>

            <h3 class="subhead">Ad sets &amp; their videos</h3>
            <p class="picker-hint">One campaign, as many ad sets as you want (up to 6). Every ad set targets the countries ticked at the top of the form and carries its own budget, ages and gender — and up to 5 videos; each video becomes one ad in that ad set, all sharing the texts and headlines above. An ad set with no video picked is created without ads.</p>
            <div id="meta-adsets">
                <?= $renderAdSetBlock(0, true) ?>
            </div>
            <button type="button" class="btn btn-small" id="add-adset">+ Add another ad set</button>
            <p class="picker-hint" id="meta-total-hint"></p>
        </fieldset>

        <fieldset id="tiktok-section">
            <legend><img class="picker-logo" src="assets/img/tiktok.svg" alt=""> TikTok</legend>

            <label>Daily budget (QAR)
                <input type="number" name="tiktok_daily_budget" id="tiktok-daily-budget" min="1" step="0.01" placeholder="e.g. 80">
            </label>

            <fieldset>
                <legend>Age groups</legend>
                <label class="check"><input type="checkbox" class="tiktok-age" name="tiktok_age_groups[]" value="AGE_18_24" checked> 18–24</label>
                <label class="check"><input type="checkbox" class="tiktok-age" name="tiktok_age_groups[]" value="AGE_25_34" checked> 25–34</label>
                <label class="check"><input type="checkbox" class="tiktok-age" name="tiktok_age_groups[]" value="AGE_35_44" checked> 35–44</label>
                <label class="check"><input type="checkbox" class="tiktok-age" name="tiktok_age_groups[]" value="AGE_45_54" checked> 45–54</label>
                <label class="check"><input type="checkbox" class="tiktok-age" name="tiktok_age_groups[]" value="AGE_55_100" checked> 55+</label>
            </fieldset>

            <label>Gender
                <select name="tiktok_gender" id="tiktok-gender">
                    <option value="all" selected>All</option>
                    <option value="male">Male</option>
                    <option value="female">Female</option>
                </select>
            </label>

            <p class="fixed-line">Placements: <strong>TikTok + search results</strong> — fixed. · Identity: <strong>@globalfreesouq</strong> (ads only) — fixed.</p>

            <div class="switch-row">
                <span class="switch-label">Catalogue ads — OFF (build without catalogue)</span>
                <label class="switch"><input type="checkbox" name="tiktok_catalogue_ads" id="tiktok-catalogue" value="1"><span class="slider"></span></label>
            </div>
            <p class="picker-hint">Stays OFF unless you switch it on here — the same rule as Meta.</p>

            <label>Bid strategy
                <select name="tiktok_bid_type" id="tiktok-bid-type">
                    <option value="BID_TYPE_NO_BID" selected>Maximum results — your default</option>
                    <option value="BID_TYPE_CUSTOM">Lowest cost (with a bid)</option>
                </select>
            </label>
            <label>Bid (QAR — only with “Lowest cost”, optional)
                <input type="number" name="tiktok_bid_price" id="tiktok-bid-price" min="0" step="0.01" placeholder="e.g. 5">
            </label>

            <div class="form-row">
                <label>Start (optional)
                    <input type="datetime-local" name="tiktok_start_time">
                </label>
                <label>End (optional)
                    <input type="datetime-local" name="tiktok_end_time">
                </label>
            </div>

            <label>Interest categories — note (optional)
                <input type="text" name="tiktok_interest_note" id="tiktok-interest-note" placeholder="e.g. Beauty & personal care">
            </label>
            <p class="picker-hint">Saved with the campaign record as a note for now.</p>

            <label>Ad text
                <input type="text" name="tiktok_ad_text" id="tiktok-ad-text" maxlength="100" placeholder="e.g. شاي الجينسنغ الخمسة كنوز 84.87 ريال بدلاً من 169.74…">
            </label>
            <p class="picker-hint">Up to 100 characters — TikTok shows one ad text.</p>

            <label>Call to action button
                <select name="tiktok_cta" id="tiktok-cta">
                    <option value="SHOP_NOW" selected>Shop now</option>
                    <option value="ORDER_NOW">Order now</option>
                </select>
            </label>

            <h3 class="subhead">Videos</h3>
            <p class="picker-hint">TikTok's structure is <strong>one ad group per video, one ad in each</strong>. Pick up to 6 videos — every one gets its own ad group at the daily budget above, so the daily total is the budget × the number of videos. None picked = one ad group without an ad.</p>
            <label class="check"><input type="checkbox" class="grid-product-only" checked> Show only this product's videos</label>
            <p class="picker-hint grid-count" id="tiktok-video-summary"></p>
            <div class="creative-grid" data-creative-grid="tiktok"></div>
        </fieldset>

        <button type="submit" class="btn btn-gold wide">Prepare campaign (paused)</button>
    </form>
</section>
<script type="application/json" id="creatives-data"><?= json_encode(array_map(static function ($cr) use ($creativeMarks, $markBadge) {
    $st = $creativeMarks[(int)$cr['id']] ?? '';
    [$bc, $bt] = $st !== '' ? $markBadge($st) : ['', ''];
    return [
        'id' => (int)$cr['id'],
        'title' => (string)$cr['title'],
        'product' => (string)$cr['product'],
        'size' => number_format(((int)$cr['size_bytes']) / 1048576, 1) . ' MB',
        'mark_class' => $bc,
        'mark_text' => $bt,
    ];
}, $creatives), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
<template id="meta-adset-template"><?= $renderAdSetBlock('__IDX__', false) ?></template>
<script src="assets/js/adsets.js" defer></script>
<script src="assets/js/auto_fill.js" defer></script>
<?php require __DIR__ . '/_footer.php'; ?>
