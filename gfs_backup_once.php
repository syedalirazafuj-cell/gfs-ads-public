<?php
/**
 * TEMPORARY one-time helper — DELETE THIS FILE FROM THE SERVER RIGHT AFTER USE.
 *
 * Creates the first self-protection backup of the private settings file:
 * copies GFS_ADS_HOME/private/config.php to
 * <parent of the app home>/gfs-backup/config.php (the folder sits outside
 * both deployment trees; src/bootstrap.php restores from it automatically
 * if a deployment ever wipes the live settings file, and the Connections
 * page refreshes it on every token save from then on).
 *
 * Usage: log nothing, visit this page once in the browser, confirm it says
 * "backup done", then delete the file from the server immediately.
 * It refuses to run when the real private/config.php does not exist.
 */
require __DIR__ . '/app_bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

$configFile = GFS_ADS_HOME . '/private/config.php';
if (!is_file($configFile)) {
    // No real settings file yet (bootstrap would fall back to the example) —
    // there is nothing worth backing up.
    echo 'backup failed';
    exit;
}

$backupDir  = dirname(GFS_ADS_HOME) . '/gfs-backup';
$backupFile = $backupDir . '/config.php';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0775, true);
}

echo @copy($configFile, $backupFile) ? 'backup done' : 'backup failed';
