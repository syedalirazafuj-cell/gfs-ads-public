<?php
require __DIR__ . '/app_bootstrap.php';
Auth::logout();
header('Location: login.php');
exit;
