<?php
require __DIR__ . '/app_bootstrap.php';

if (Auth::user()) {
    header('Location: index.php');
    exit;
}

$error = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::verify();
    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    try {
        if (Auth::isLockedOut($username)) {
            $error = 'Too many failed login attempts — please wait 15 minutes and try again.';
        } elseif (Auth::attempt($username, $password)) {
            header('Location: index.php');
            exit;
        } else {
            $error = 'Incorrect username or password.';
        }
    } catch (Throwable $ex) {
        $error = 'Login is not ready yet — the database has not been set up.';
    }
}
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Log in · Global Free Souq</title>
<style>
  * { box-sizing: border-box; }
  html, body { margin: 0; padding: 0; }
  body {
    font-family: "Segoe UI", Tahoma, Arial, sans-serif;
    min-height: 100vh;
    background: linear-gradient(165deg, #1D4A77 0%, #12355B 52%, #0C2743 100%);
    color: #1C2733;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    padding: 28px 16px 22px;
  }
  .login-card {
    background: #FFFFFF;
    width: 100%; max-width: 430px;
    border-radius: 24px;
    border-top: 4px solid #C9A227;
    box-shadow: 0 18px 50px rgba(0,0,0,.35);
    padding: 34px 30px 28px;
    text-align: center;
  }
  .login-logo {
    width: 108px; height: 108px; border-radius: 50%;
    object-fit: contain; background: #fff;
    border: 2.5px solid #C9A227;
    box-shadow: 0 4px 16px rgba(18,53,91,.20);
  }
  .brand-name { font-size: 25px; font-weight: 800; color: #12355B; margin-top: 12px; line-height: 1.25; }
  .brand-name .gold { color: #C9A227; }
  .brand-sub { font-size: 13.5px; color: #64707C; margin-top: 2px; }
  .platform-strip {
    display: flex; align-items: center; justify-content: center; gap: 18px;
    background: #F8FAFC; border: 1px solid #DCE2E8; border-radius: 999px;
    padding: 9px 18px; margin-top: 16px;
  }
  .platform-strip img { width: 22px; height: 22px; display: block; }
  .platform-strip .snap { filter: drop-shadow(0 0 1.5px rgba(0,0,0,.45)); }
  .platform-strip-note { font-size: 12px; color: #64707C; margin-top: 8px; }
  .gold-line { width: 54px; height: 3px; background: #C9A227; border-radius: 999px; margin: 16px auto 18px; }
  .login-card h1 { font-size: 20px; font-weight: 800; color: #12355B; margin: 0 0 6px; }
  .muted { color: #64707C; font-size: 14px; margin: 0 0 14px; }
  .login-note {
    background: #F8FAFC; border: 1px solid #DCE2E8; border-radius: 14px;
    padding: 10px 14px; font-size: 13.5px; color: #64707C; margin-bottom: 18px;
  }
  .alert {
    background: #FBE9E7; color: #8C2B1D; border: 1px solid #EFC4BC;
    border-radius: 14px; padding: 12px 16px; margin-bottom: 14px; font-size: 14.5px; text-align: left;
  }
  form { text-align: left; }
  label { display: block; margin-bottom: 14px; font-size: 14.5px; font-weight: 700; color: #12355B; }
  label input {
    display: block; width: 100%; margin-top: 6px;
    padding: 13px 16px; font-size: 15px; font-weight: 400; color: #1C2733;
    font-family: inherit;
    border: 1.5px solid #DCE2E8; border-radius: 14px; background: #fff;
  }
  label input:focus { outline: none; border-color: #C9A227; box-shadow: 0 0 0 3px #F7EFD2; }
  .btn-gold {
    display: flex; align-items: center; justify-content: center;
    width: 100%; height: 48px; margin-top: 4px;
    border: none; cursor: pointer; border-radius: 999px;
    background: #C9A227; color: #0C2743;
    font-family: inherit; font-size: 16px; font-weight: 700;
    box-shadow: 0 3px 10px rgba(201,162,39,.35);
  }
  .btn-gold:hover { background: #A9881F; color: #fff; }
  .login-foot {
    margin-top: 18px; text-align: center;
    color: rgba(255,255,255,.75); font-size: 12.5px; line-height: 1.6; max-width: 430px;
  }
</style>
</head>
<body>
  <section class="login-card">
    <img src="assets/img/logo.png" alt="Global Free Souq" class="login-logo" width="108" height="108" style="width:108px;height:108px">
    <div class="brand-name">Global Free <span class="gold">Souq</span></div>
    <div class="brand-sub">Ads Dashboard — Meta &amp; TikTok</div>
    <div class="platform-strip">
      <img src="assets/img/facebook.svg" alt="Meta / Facebook" width="22" height="22">
      <img src="assets/img/tiktok.svg" alt="TikTok" width="22" height="22">
      <img src="assets/img/google.svg" alt="Google" width="22" height="22">
      <img src="assets/img/snapchat.svg" alt="Snapchat" class="snap" width="22" height="22">
    </div>
    <div class="platform-strip-note">All your ad platforms — one dashboard</div>
    <div class="gold-line"></div>
    <h1>Log in</h1>
    <p class="muted">Meta and TikTok ads in one place</p>
    <div class="login-note">This dashboard is private. Main account: full access, can create campaigns. Guest account: view only.</div>
    <?php if ($error): ?><div class="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" action="login.php">
        <?= Csrf::field() ?>
        <label>Username
            <input type="text" name="username" required autocomplete="username">
        </label>
        <label>Password
            <input type="password" name="password" required autocomplete="current-password">
        </label>
        <button type="submit" class="btn-gold">Log in</button>
    </form>
  </section>
  <div class="login-foot">Global Free Souq · Unified Ads Dashboard<br>All campaigns are always created paused — no ad ever launches without the owner's approval.</div>
</body>
</html>
