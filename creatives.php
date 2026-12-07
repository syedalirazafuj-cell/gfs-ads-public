<?php
/**
 * Creative Library — every product video in one place, added once and
 * reused on both platforms. Guests can VIEW the list and watch previews;
 * only MAIN can upload.
 *
 * The library holds the Arabic creative for each product. Ankleease is
 * the one exception: it has no Arabic creative, so its English creatives
 * are kept here instead.
 *
 * Videos are stored OUTSIDE the web root (storage/uploads/) and are only
 * ever served through creative_media.php (login required, by ID).
 */
require __DIR__ . '/app_bootstrap.php';
$user = Auth::requireLogin();
$isMain = $user['role'] === 'main';

$errors = [];
$done = null;

// Known product names (from the library and past campaigns) — the upload
// form's Product dropdown, so a creative is always filed under the exact
// name the campaign form will filter by.
$knownProducts = [];
try {
    $knownProducts = Database::pdo()->query(
        "SELECT product FROM (
             SELECT DISTINCT product FROM creatives
             UNION
             SELECT DISTINCT product FROM campaigns
         ) t WHERE product <> '' ORDER BY product"
    )->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $ignored) {
}

if ($isMain && $_SERVER['REQUEST_METHOD'] === 'POST') {
    Csrf::verify();
    $title = trim((string)($_POST['title'] ?? ''));
    $notes = trim((string)($_POST['notes'] ?? ''));

    // Product comes from the dropdown: an existing product, "__new__" (the
    // typed new name wins), or empty (unassigned). The legacy free-text
    // "product" field is still accepted for older cached forms.
    if (isset($_POST['product_choice'])) {
        $choice = (string)$_POST['product_choice'];
        if ($choice === '__new__') {
            $product = trim((string)($_POST['product_new'] ?? ''));
        } elseif ($choice !== '') {
            $product = $choice;
        } else {
            $product = '';
        }
    } else {
        $product = trim((string)($_POST['product'] ?? ''));
    }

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
                    if ($product !== '' && !in_array($product, $knownProducts, true)) {
                        $knownProducts[] = $product;
                        sort($knownProducts);
                    }
                }
            }
        }
    }
}

// Library filter: ?product=<name> for one product, ?product=__unassigned__
// for videos with no product, no parameter for everything.
$filter = isset($_GET['product']) ? (string)$_GET['product'] : null;
$items = [];
try {
    if ($filter === null || $filter === '') {
        $items = Database::pdo()->query('SELECT * FROM creatives ORDER BY created_at DESC')->fetchAll();
    } elseif ($filter === '__unassigned__') {
        $items = Database::pdo()->query("SELECT * FROM creatives WHERE product = '' ORDER BY created_at DESC")->fetchAll();
    } else {
        $stmt = Database::pdo()->prepare('SELECT * FROM creatives WHERE product = ? ORDER BY created_at DESC');
        $stmt->execute([$filter]);
        $items = $stmt->fetchAll();
    }
} catch (Throwable $ignored) {
}

$pageTitle = 'Creative Library';
require __DIR__ . '/_header.php';
?>
<section class="card">
    <h1>Creative Library</h1>
    <p class="muted">All product videos in one place — the Arabic creative for each product, added once and then used on Meta and TikTok. (Ankleease has no Arabic creative, so its English creatives are kept here instead.) Press play on any video to watch it here.</p>

    <?php foreach ($errors as $err): ?><div class="alert"><?= e($err) ?></div><?php endforeach; ?>
    <?php if ($done): ?><div class="ok"><?= e($done) ?></div><?php endif; ?>

    <?php if ($isMain): ?>
    <form method="post" action="creatives.php" enctype="multipart/form-data" class="upload-form">
        <?= Csrf::field() ?>
        <label>Video title
            <input type="text" name="title" required placeholder="e.g. Ginseng — the winning video">
        </label>
        <label>Product
            <select name="product_choice" id="product-choice">
                <option value="">— No product (unassigned) —</option>
                <?php foreach ($knownProducts as $kp): ?>
                <option value="<?= e($kp) ?>"><?= e($kp) ?></option>
                <?php endforeach; ?>
                <option value="__new__">+ New product…</option>
            </select>
        </label>
        <label id="product-new-wrap" hidden>New product name
            <input type="text" name="product_new" placeholder="e.g. Ginseng Five Treasure Tea">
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

    <div class="filter-pills">
        <a href="creatives.php" class="<?= ($filter === null || $filter === '') ? 'on' : '' ?>">All products</a>
        <?php foreach ($knownProducts as $kp): ?>
        <a href="creatives.php?product=<?= urlencode($kp) ?>" class="<?= $filter === $kp ? 'on' : '' ?>"><?= e($kp) ?></a>
        <?php endforeach; ?>
        <a href="creatives.php?product=__unassigned__" class="<?= $filter === '__unassigned__' ? 'on' : '' ?>">Unassigned</a>
    </div>

    <?php if (!$items): ?>
        <p class="muted"><?= ($filter === null || $filter === '') ? 'The library is empty for now.' : 'No videos match this filter.' ?></p>
    <?php else: ?>
    <div class="creative-grid">
        <?php foreach ($items as $it): ?>
        <article class="creative-card">
            <video controls preload="none" playsinline src="creative_media.php?id=<?= (int)$it['id'] ?>"></video>
            <span class="creative-meta">
                <span class="creative-title"><?= e($it['title']) ?></span>
                <span class="muted"><?= $it['product'] !== '' ? e($it['product']) : 'No product assigned' ?> · <?= number_format(((int)$it['size_bytes']) / 1048576, 1) ?> MB</span>
                <span class="muted"><?= e($it['original_name']) ?> · added <?= e($it['created_at']) ?></span>
                <?php if (!empty($it['notes'])): ?><span class="muted"><?= e($it['notes']) ?></span><?php endif; ?>
            </span>
        </article>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</section>
<script src="assets/js/creative_picker.js" defer></script>
<?php require __DIR__ . '/_footer.php'; ?>
