<?php
/** Shared page header. Expects $pageTitle and the logged-in $user (or null).
 *  Store pattern: navy/gold branding, prominent logo, pill buttons (README §6).
 *  Internal tool — English UI, LTR. */
$user = $user ?? Auth::user();
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle ?? 'Dashboard') ?> · Global Free Souq</title>
<link rel="stylesheet" href="assets/css/style.css?v=5">
<style>
  /* Critical guards: even if the stylesheet is cached or blocked, the
     header and logo can never render at natural (huge) size. */
  body { margin: 0; font-family: "Segoe UI", Tahoma, Arial, sans-serif; }
  .topbar { background: #12355B; border-bottom: 3px solid #C9A227; }
  .logo { width: 62px; height: 62px; border-radius: 50%; object-fit: contain; background: #fff; }
  img { max-width: 100%; }
</style>
<style>
<?php readfile(__DIR__ . '/assets/css/style.css'); ?>
</style>
</head>
<body>
<header class="topbar">
  <div class="topbar-in">
    <div class="brand">
        <img src="assets/img/logo.png" alt="Global Free Souq" class="logo" width="62" height="62" style="width:62px;height:62px">
        <div>
            <div class="brand-name">Global Free <span class="gold">Souq</span></div>
            <div class="brand-sub">Ads Dashboard — Meta &amp; TikTok</div>
        </div>
    </div>
    <?php if ($user): ?>
    <nav class="nav">
        <a href="index.php" class="nav-link">Dashboard</a>
        <a href="campaigns.php" class="nav-link">Campaigns</a>
        <a href="creatives.php" class="nav-link">Creative Library</a>
        <?php if ($user['role'] === 'main'): ?>
        <a href="campaign_new.php" class="btn btn-gold">+ New Campaign</a>
        <a href="profiles.php" class="nav-link">Product Profiles</a>
        <a href="connections.php" class="nav-link">Connections</a>
        <?php endif; ?>
        <span class="who"><?= e($user['display_name']) ?> · <?= $user['role'] === 'main' ? 'Main account' : 'Guest — view only' ?></span>
        <a href="logout.php" class="nav-link">Log out</a>
    </nav>
    <?php endif; ?>
  </div>
</header>
<main class="wrap">
