<?php
// One-off capability probe for the faststart fix. Token-guarded, self-deleting.
if (!isset($_GET['t']) || !hash_equals('6aad218432fda63a878c31f369b397df', (string)$_GET['t'])) { http_response_code(404); exit; }
header('Content-Type: application/json');
$out = [];
$out['php'] = PHP_VERSION;
$out['exec_enabled'] = function_exists('exec') && !in_array('exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
$out['shell_exec_enabled'] = function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
$out['ziparchive'] = class_exists('ZipArchive');
if ($out['exec_enabled']) { $r = []; $c = 0; exec('which ffmpeg ffprobe 2>/dev/null', $r, $c); $out['ffmpeg_paths'] = $r; }
if ($out['shell_exec_enabled']) { $out['ffmpeg_version'] = trim((string)shell_exec('ffmpeg -version 2>/dev/null | head -1')); }
$uploads = dirname(__DIR__) . '/storage/uploads';
$out['uploads_dir'] = $uploads;
$out['uploads_exists'] = is_dir($uploads);
if ($out['uploads_exists']) {
    $files = glob($uploads . '/*.mp4') ?: [];
    $out['mp4_count'] = count($files);
    $out['uploads_writable'] = is_writable($uploads);
    $out['free_disk_gb'] = round(disk_free_space($uploads) / 1e9, 2);
}
echo json_encode($out, JSON_PRETTY_PRINT);
unlink(__FILE__);
