<?php
/**
 * Auto-fill data endpoint for the New Campaign form (MAIN account only).
 *
 *   GET profile_api.php?product=<exact product name>
 *
 * Answers JSON only:
 *   {"found": true,  "profile": { … }}          — the product's saved profile
 *   {"found": false}                            — no profile for that product
 *   {"found": false, "setup_pending": true}     — the product_profiles table
 *                                                 does not exist yet (the
 *                                                 2026-12-07 migration has
 *                                                 not been run); the form
 *                                                 shows a calm note and
 *                                                 Manual mode is unaffected.
 *
 * Read-only: this endpoint never writes anything. The profile is matched
 * by the EXACT product name — the same spelling the Creative Library and
 * past campaigns use (the form's suggestion list offers those spellings).
 */
require __DIR__ . '/app_bootstrap.php';
Auth::requireMain();

header('Content-Type: application/json; charset=utf-8');

$product = trim((string)($_GET['product'] ?? ''));
if ($product === '') {
    echo json_encode(['found' => false]);
    exit;
}

try {
    $stmt = Database::pdo()->prepare('SELECT * FROM product_profiles WHERE product = ?');
    $stmt->execute([$product]);
    $row = $stmt->fetch();
} catch (Throwable $ignored) {
    // Table missing (migration pending) or DB hiccup — never a hard error.
    echo json_encode(['found' => false, 'setup_pending' => true]);
    exit;
}

if (!$row) {
    echo json_encode(['found' => false]);
    exit;
}

$list = static function ($v): array {
    $v = trim((string)($v ?? ''));
    return $v === '' ? [] : array_values(array_filter(array_map('trim', explode(',', $v)), static fn($s) => $s !== ''));
};
$jsonList = static function ($v): array {
    $a = json_decode((string)($v ?? ''), true);
    return is_array($a) ? array_values(array_map(static fn($s) => (string)$s, $a)) : [];
};
$num = static function ($v) {
    return $v === null ? null : (float)$v;
};

$profile = [
    'product'     => (string)$row['product'],
    'landing_url' => (string)($row['landing_url'] ?? ''),
    'countries'   => $list($row['countries']),
    'meta' => [
        'daily_budget'              => $num($row['meta_daily_budget']),
        'advantage_campaign_budget' => (bool)(int)$row['meta_advantage_campaign_budget'],
        'age_min'                   => (int)$row['meta_age_min'],
        'age_max'                   => (int)$row['meta_age_max'],
        'gender'                    => (string)$row['meta_gender'],
        'advantage_placements'      => (bool)(int)$row['meta_advantage_placements'],
        'placement_facebook'        => (bool)(int)$row['meta_placement_facebook'],
        'placement_instagram'       => (bool)(int)$row['meta_placement_instagram'],
        'catalogue_ads'             => (bool)(int)$row['meta_catalogue_ads'],
        'bid_strategy'              => (string)$row['meta_bid_strategy'],
        'cost_goal'                 => $num($row['meta_cost_goal']),
        'interests'                 => (string)($row['meta_interests'] ?? ''),
        'ad_texts'                  => $jsonList($row['meta_ad_texts']),
        'headlines'                 => $jsonList($row['meta_headlines']),
        'description'               => (string)($row['meta_description'] ?? ''),
        'cta'                       => (string)$row['meta_cta'],
    ],
    'tiktok' => [
        'daily_budget'  => $num($row['tiktok_daily_budget']),
        'age_groups'    => $list($row['tiktok_age_groups']),
        'gender'        => (string)$row['tiktok_gender'],
        'catalogue_ads' => (bool)(int)$row['tiktok_catalogue_ads'],
        'bid_type'      => (string)$row['tiktok_bid_type'],
        'bid_price'     => $num($row['tiktok_bid_price']),
        'interest_note' => (string)($row['tiktok_interest_note'] ?? ''),
        'ad_text'       => (string)($row['tiktok_ad_text'] ?? ''),
        'cta'           => (string)$row['tiktok_cta'],
    ],
];

echo json_encode(['found' => true, 'profile' => $profile], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
