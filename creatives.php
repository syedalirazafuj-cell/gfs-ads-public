<?php
/**
 * Creative Library — every product video in one place, added once and
 * reused on both platforms. Guests can VIEW the list; only MAIN can upload.
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireLogin();
$isMain = $user['role'] === 'main';

$errors = [];
$done = null;

if ($isMain && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::verify();
    $title   = trim((string)($_POST['title'] ?? ''));
    $product = trim((string)($_POST['product'] ?? ''));
    $notes   = trim((string)($_POST['notes'] ?? ''));

    if ($title === '') $errors[] = 'Please give the video a title.';
    if (!isset($_FILES['video']) || $_FILES['video']['error'] === UPLOAD_ERR_NO_FILE) {
        $errors[] = 'Please choose the video file.';
    }

    if (!$errors) {
        $file = $_FILES['video'];
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'Upload failed (code ' . (int)$file['error'] . ').';
        } else {
            $maxBytes = (int)cfg('app.upload_max_mb', 200) * 1024 * 1024;
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->file($file['tmp_name']) ?: '';
            $allowed = ['video/mp4', 'video/quicktime', 'video/webm', 'video/x-m4v'];
            if ($file['size'] > $maxBytes) {
                $errors[] = 'The file is too large (limit ' . (int)cfg('app.upload_max_mb', 200) . ' MB).';
            } elseif (!in_array($mime, $allowed, true)) {
                $errors[] = 'Only video files are allowed (MP4, MOV, WEBM).';
            } else {
                $ext = pathinfo((string)$file['name'], PATHINFO_EXTENSION) ?: 'mp4';
                $stored = bin2hex(random_bytes(8)) . '_' . time() . '.' . preg_replace('/[^A-Za-z0-9]/', '', $ext);
                $dest = GFS_ADS_HOME . '/storage/uploads/' . $stored;
                if (!move_uploaded_file($file['tmp_name'], $dest)) {
                    $errors[] = 'Could not save the file on the server.';
                } else {
                    $stmt = Database::pdo()->prepare(
                        'INSERT INTO creatives (title, product, file_name, original_name, mime, size_bytes, notes, uploaded_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->execute([$title, $product, $stored, (string)$file['name'], $mime, (int)$file['size'], $notes ?: null, (int)$user['id']]);
                    $done = 'The video has been added to the library.';
                }
            }
        }
    }
}

$items = [];
try {
    $items = Database::pdo()->query('SELECT * FROM creatives ORDER BY created_at DESC')->fetchAll();
} catch (Throwable $ignored) {
}

$pageTitle = 'Creative Library';
require __DIR__ . '/_header.php';
?>
<section class="card">
    <h1>Creative Library</h1>
    <p class="muted">All product videos in one place. Add a video once — then it can be used on Meta and TikTok.</p>

    <?php foreach ($errors as $err): ?><div class="alert"><?= e($err) ?></div><?php endforeach; ?>
    <?php if ($done): ?><div class="ok"><?= e($done) ?></div><?php endif; ?>

    <?php if ($isMain): ?>
    <form method="post" action="creatives.php" enctype="multipart/form-data" class="upload-form">
        <?= Csrf::field() ?>
        <label>Video title
            <input type="text" name="title" required placeholder="e.g. Ginseng — the winning video">
        </label>
        <label>Product
            <input type="text" name="product" placeholder="e.g. Ginseng Five Treasure Tea">
        </label>
        <label>Video file
            <input type="file" name="video" accept="video/*" required>
        </label>
        <label>Notes (optional)
            <input type="text" name="notes" placeholder="e.g. Best performer on Meta">
        </label>
        <button type="submit" class="btn btn-gold">Upload video</button>
    </form>
    <?php endif; ?>

    <?php if (!$items): ?>
        <p class="muted">The library is empty for now.</p>
    <?php else: ?>
    <div class="table-scroll">
    <table class="mini">
        <tr><th>Title</th><th>Product</th><th>File</th><th>Size</th><th>Notes</th><th>Date added</th></tr>
        <?php foreach ($items as $it): ?>
        <tr>
            <td><?= e($it['title']) ?></td>
            <td><?= e($it['product']) ?></td>
            <td><?= e($it['original_name']) ?></td>
            <td><?= number_format(((int)$it['size_bytes']) / 1048576, 1) ?> MB</td>
            <td><?= e($it['notes'] ?? '') ?></td>
            <td><?= e($it['created_at']) ?></td>
        </tr>
        <?php endforeach; ?>
    </table>
    </div>
    <?php endif; ?>
</section>
<?php require __DIR__ . '/_footer.php'; ?>
