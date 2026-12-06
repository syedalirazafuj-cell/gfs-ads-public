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
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<header class="topbar">
  <div class="topbar-in">
    <div class="brand">
        <img src="assets/img/logo.png" alt="Global Free Souq" class="logo">
        <div>
            <div class="brand-name">Global Free <span class="gold">Souq</span></div>
            <div class="brand-sub">Ads Dashboard — Meta &amp; TikTok</div>
        </div>
    </div>
    <?php if ($user): ?>
    <nav class="nav">
        <a href="index.php" class="nav-link">Dashboard</a>
        <a href="creatives.php" class="nav-link">Creative Library</a>
        <?php if ($user['role'] === 'main'): ?>
        <a href="campaign_new.php" class="btn btn-gold">+ New Campaign</a>
        <?php endif; ?>
        <span class="who"><?= e($user['display_name']) ?> · <?= $user['role'] === 'main' ? 'Main account' : 'Guest — view only' ?></span>
        <a href="logout.php" class="nav-link">Log out</a>
    </nav>
    <?php endif; ?>
  </div>
</header>
<main class="wrap">
