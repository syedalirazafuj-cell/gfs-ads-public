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

$pageTitle = 'Log in';
$user = null;
require __DIR__ . '/_header.php';
?>
<section class="card login-card">
    <img src="assets/img/logo.png" alt="Global Free Souq" class="logo-big">
    <h1>Log in</h1>
    <p class="muted">Global Free Souq ads dashboard — Meta and TikTok in one place</p>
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
        <button type="submit" class="btn btn-gold wide">Log in</button>
    </form>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
