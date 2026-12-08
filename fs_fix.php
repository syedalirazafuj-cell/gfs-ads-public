<?php
// One-off faststart fixer for the Creative Library videos. Token-guarded.
// Moves each MP4's moov atom in front of its media data (pure rearrangement
// + chunk-offset patch, the classic qtfaststart operation) so strict mobile
// players (Samsung Internet) start playback immediately. Every file is
// written to a temp file first, structurally verified (same size, same box
// list, moov before mdat, at least one chunk offset patched), and only then
// atomically renamed over the original. Already-faststart files are skipped.
// Processes a slice of the sorted file list per call; self-deletes when the
// caller passes done=1 after the final slice.
if (!isset($_GET['t']) || !hash_equals('752fcfc3b2d7bda24755a15c684d1d02', (string)$_GET['t'])) { http_response_code(404); exit; }
@set_time_limit(0);
header('Content-Type: application/json');

$uploads = dirname(__DIR__) . '/storage/uploads';
$files = glob($uploads . '/*.mp4') ?: [];
sort($files);
$start = max(0, (int)($_GET['start'] ?? 0));
$n = max(1, min(10, (int)($_GET['n'] ?? 3)));
$slice = array_slice($files, $start, $n);
$results = [];

function fs_read_boxes($fh, $filesize) {
    $boxes = []; $pos = 0;
    while ($pos + 8 <= $filesize) {
        fseek($fh, $pos);
        $hdr = fread($fh, 8);
        if (strlen($hdr) < 8) break;
        $size32 = unpack('N', substr($hdr, 0, 4))[1];
        $type = substr($hdr, 4, 4);
        $header = 8;
        if ($size32 === 1) {
            $ext = fread($fh, 8);
            $hi = unpack('N', substr($ext, 0, 4))[1];
            $lo = unpack('N', substr($ext, 4, 4))[1];
            $size = $hi * 4294967296 + $lo; $header = 16;
        } elseif ($size32 === 0) { $size = $filesize - $pos; }
        else { $size = $size32; }
        if ($size < $header || $pos + $size > $filesize) break;
        $boxes[] = ['type' => $type, 'offset' => $pos, 'size' => $size, 'header' => $header];
        $pos += $size;
    }
    return $boxes;
}

function fs_patch_offsets(&$buf, $start, $end, $delta, &$patched) {
    static $containers = ['moov' => 1, 'trak' => 1, 'mdia' => 1, 'minf' => 1, 'stbl' => 1, 'edts' => 1, 'dinf' => 1, 'mvex' => 1];
    $pos = $start;
    while ($pos + 8 <= $end) {
        $size32 = unpack('N', substr($buf, $pos, 4))[1];
        $type = substr($buf, $pos + 4, 4);
        $header = 8;
        if ($size32 === 1) {
            $hi = unpack('N', substr($buf, $pos + 8, 4))[1];
            $lo = unpack('N', substr($buf, $pos + 12, 4))[1];
            $size = $hi * 4294967296 + $lo; $header = 16;
        } elseif ($size32 === 0) { $size = $end - $pos; }
        else { $size = $size32; }
        if ($size < $header || $pos + $size > $end) break;
        $dataStart = $pos + $header;
        if ($type === 'stco') {
            $count = unpack('N', substr($buf, $dataStart + 4, 4))[1];
            for ($i = 0; $i < $count; $i++) {
                $o = $dataStart + 8 + $i * 4;
                $v = unpack('N', substr($buf, $o, 4))[1] + $delta;
                $buf = substr_replace($buf, pack('N', $v), $o, 4);
                $patched++;
            }
        } elseif ($type === 'co64') {
            $count = unpack('N', substr($buf, $dataStart + 4, 4))[1];
            for ($i = 0; $i < $count; $i++) {
                $o = $dataStart + 8 + $i * 8;
                $hi = unpack('N', substr($buf, $o, 4))[1];
                $lo = unpack('N', substr($buf, $o + 4, 4))[1];
                $v = $hi * 4294967296 + $lo + $delta;
                $buf = substr_replace($buf, pack('NN', intdiv($v, 4294967296), $v % 4294967296), $o, 8);
                $patched++;
            }
        } elseif (isset($containers[$type])) {
            fs_patch_offsets($buf, $dataStart, $pos + $size, $delta, $patched);
        }
        $pos += $size;
    }
}

function fs_copy_range($in, $out, $offset, $length) {
    fseek($in, $offset);
    $left = $length;
    while ($left > 0) {
        $chunk = fread($in, (int)min(1048576, $left));
        if ($chunk === false || $chunk === '') return false;
        fwrite($out, $chunk);
        $left -= strlen($chunk);
    }
    return true;
}

foreach ($slice as $path) {
    $name = basename($path);
    $filesize = filesize($path);
    $fh = fopen($path, 'rb');
    if ($fh === false) { $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'open failed']; continue; }
    $boxes = fs_read_boxes($fh, $filesize);
    $moov = null; $mdat = null;
    foreach ($boxes as $b) {
        if ($b['type'] === 'moov' && $moov === null) $moov = $b;
        if ($b['type'] === 'mdat' && $mdat === null) $mdat = $b;
    }
    if ($moov === null || $mdat === null) { fclose($fh); $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'moov/mdat not found']; continue; }
    if ($moov['offset'] < $mdat['offset']) { fclose($fh); $results[] = ['file' => $name, 'status' => 'already']; continue; }
    if ($moov['size'] > 67108864) { fclose($fh); $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'moov too large']; continue; }

    fseek($fh, $moov['offset']);
    $moovBuf = fread($fh, $moov['size']);
    if (strlen($moovBuf) !== (int)$moov['size']) { fclose($fh); $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'moov read failed']; continue; }
    $patched = 0;
    fs_patch_offsets($moovBuf, $moov['header'], $moov['size'], (int)$moov['size'], $patched);
    if ($patched === 0) { fclose($fh); $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'no chunk offsets found']; continue; }

    $tmp = $uploads . '/.fs_tmp_' . $name;
    $out = fopen($tmp, 'wb');
    if ($out === false) { fclose($fh); $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'temp open failed']; continue; }
    $ok = true;
    $ftyp = ($boxes[0]['type'] === 'ftyp') ? $boxes[0] : null;
    if ($ftyp) $ok = fs_copy_range($fh, $out, $ftyp['offset'], $ftyp['size']);
    if ($ok) $ok = (fwrite($out, $moovBuf) === strlen($moovBuf));
    if ($ok) {
        foreach ($boxes as $b) {
            if ($b['type'] === 'moov') continue;
            if ($ftyp && $b['offset'] === $ftyp['offset']) continue;
            if (!fs_copy_range($fh, $out, $b['offset'], $b['size'])) { $ok = false; break; }
        }
    }
    fclose($out); fclose($fh);
    if (!$ok) { unlink($tmp); $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'write failed']; continue; }

    // Verify the temp file before it replaces the original.
    $vfh = fopen($tmp, 'rb');
    $vsize = filesize($tmp);
    $vboxes = fs_read_boxes($vfh, $vsize);
    fclose($vfh);
    $vmoov = null; $vmdat = null;
    foreach ($vboxes as $b) {
        if ($b['type'] === 'moov' && $vmoov === null) $vmoov = $b;
        if ($b['type'] === 'mdat' && $vmdat === null) $vmdat = $b;
    }
    $sig = function ($list) { $s = []; foreach ($list as $b) $s[] = $b['type'] . ':' . $b['size']; sort($s); return implode(',', $s); };
    if ($vsize !== $filesize || $vmoov === null || $vmdat === null || $vmoov['offset'] >= $vmdat['offset'] || $sig($vboxes) !== $sig($boxes)) {
        unlink($tmp);
        $results[] = ['file' => $name, 'status' => 'error', 'detail' => 'verification failed'];
        continue;
    }
    rename($tmp, $path);
    $results[] = ['file' => $name, 'status' => 'fixed', 'patched_offsets' => $patched];
}

$done = ($start + count($slice)) >= count($files);
echo json_encode(['total' => count($files), 'start' => $start, 'processed' => count($slice), 'done_all' => $done, 'results' => $results]);
if (!empty($_GET['done']) && $done) { unlink(__FILE__); }
