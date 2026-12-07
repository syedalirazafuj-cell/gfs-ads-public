<?php
/**
 * Creative video streamer — serves a Creative Library video by its ID.
 *
 * The uploaded files live OUTSIDE the web root (storage/uploads/), so the
 * browser can never reach them directly. This endpoint is the only way in:
 *  - login required (BOTH roles may preview — guests are view-only, and
 *    watching a library video is a view; creating stays MAIN-only);
 *  - the creative is addressed by ID only — never by a file path, so there
 *    is nothing to traverse and no directory to list;
 *  - the stored file name is reduced to its basename and the resolved path
 *    is verified to sit inside storage/uploads/ before anything is read;
 *  - HTTP Range requests are honoured (206 + Content-Range) so the
 *    <video> player can play and seek.
 */
require __DIR__ . '/app_bootstrap.php';
Auth::requireLogin();

// Streaming can take a while; release the session lock so the rest of
// the dashboard stays responsive in the same browser session.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(404);
    exit('Not found.');
}

$row = null;
try {
    $stmt = Database::pdo()->prepare('SELECT * FROM creatives WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch() ?: null;
} catch (Throwable $ignored) {
    $row = null;
}
if (!$row) {
    http_response_code(404);
    exit('Not found.');
}

$uploadsDir = realpath(GFS_ADS_HOME . '/storage/uploads');
$path = $uploadsDir !== false
    ? realpath($uploadsDir . DIRECTORY_SEPARATOR . basename((string)$row['file_name']))
    : false;
if ($uploadsDir === false || $path === false || strpos($path, $uploadsDir) !== 0 || !is_file($path)) {
    http_response_code(404);
    exit('Not found.');
}

// Only ever stream the video types the library accepts.
$allowed = ['video/mp4', 'video/quicktime', 'video/webm', 'video/x-m4v'];
$mime = (string)($row['mime'] ?? '');
if (!in_array($mime, $allowed, true)) {
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detected = $finfo->file($path) ?: '';
    $mime = in_array($detected, $allowed, true) ? $detected : 'application/octet-stream';
}

$size  = (int)filesize($path);
$start = 0;
$end   = $size - 1;
$status = 200;

$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
    if ($m[1] === '' && $m[2] !== '') {
        // Suffix range: the last N bytes.
        $len = (int)$m[2];
        if ($len > 0) {
            $start = max(0, $size - $len);
            $status = 206;
        }
    } elseif ($m[1] !== '') {
        $start = (int)$m[1];
        if ($m[2] !== '') {
            $end = min((int)$m[2], $size - 1);
        }
        if ($start > $end || $start >= $size) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $status = 206;
    }
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

http_response_code($status);
header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($end - $start + 1));
header('Content-Disposition: inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', (string)($row['original_name'] ?: 'video')) . '"');
header('Cache-Control: private, max-age=3600');
if ($status === 206) {
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

$fh = fopen($path, 'rb');
if ($fh === false) {
    http_response_code(500);
    exit;
}
fseek($fh, $start);
$remaining = $end - $start + 1;
while ($remaining > 0 && !feof($fh)) {
    $chunk = fread($fh, (int)min(8192, $remaining));
    if ($chunk === false || $chunk === '') {
        break;
    }
    $remaining -= strlen($chunk);
    echo $chunk;
    flush();
}
fclose($fh);
exit;
