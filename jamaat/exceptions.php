<?php
declare(strict_types=1);

use JamaatReport\MemberContacts;

if (empty($canGrantException)) {
    http_response_code(403);
    exit;
}

header('Cache-Control: private, no-store');
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT) ?: 0;
$status = in_array($_GET['status'] ?? '', ['active', 'revoked'], true) ? $_GET['status'] : '';
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$url = static fn(int $p): string => '?' . http_build_query([
    'view' => 'exceptions', 'search' => $search, 'year' => $year ?: '', 'status' => $status, 'page' => $p,
]);
$notice = $_SESSION['exception_notice'] ?? null;
unset($_SESSION['exception_notice']);
$error = null;
$years = $rows = [];
$size = 20;
try {
    $db = MemberContacts::connection();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (($_POST['action'] ?? '') !== 'revoke_exception'
            || !is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrfToken, $_POST['csrf_token'])
            || !is_string($_POST['id'] ?? null) || !ctype_digit($_POST['id'])
            || !is_string($_POST['year'] ?? null) || !ctype_digit($_POST['year'])
            || !is_string($_POST['sabeel_no'] ?? null)) {
            http_response_code(403);
            exit('Invalid request. Reload the exceptions page and try again.');
        }
        $changed = jamaat_revoke($db, $loggedInEmail, $_POST['id'], $_POST['sabeel_no'], (int) $_POST['year']);
        $_SESSION['exception_notice'] = $changed
            ? 'Exception revoked for Sabeel ' . $_POST['sabeel_no'] . ' for ' . $_POST['year'] . ' AH.'
            : 'This approval is no longer active. No changes were made.';
        header('Location: ' . $url($page), true, 303);
        exit;
    }

    $years = $db->query('SELECT DISTINCT `year` FROM kl_shehrullah_exceptions ORDER BY `year` DESC')->fetchAll(PDO::FETCH_COLUMN);
    $where = ' FROM kl_shehrullah_exceptions WHERE 1=1';
    $params = [];
    if ($search !== '') {
        $where .= ' AND sabeel_no = ?';
        $params[] = $search;
    }
    if ($year) {
        $where .= ' AND `year` = ?';
        $params[] = $year;
    }
    if ($status !== '') {
        $where .= ' AND is_active = ?';
        $params[] = (int) ($status === 'active');
    }
    $count = $db->prepare('SELECT COUNT(*)' . $where);
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / $size));
    $page = min($pages, $page);
    $offset = ($page - 1) * $size;
    $list = $db->prepare('SELECT id, sabeel_no, `year`, granted_by, granted_at, reason, is_active, revoked_by, revoked_at'
        . $where . " ORDER BY granted_at DESC, id DESC LIMIT $size OFFSET $offset");
    $list->execute($params);
    $rows = $list->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log('[jamaat] Exception management failed: ' . $ex->getMessage());
    $error = 'Could not complete the request. Reload the list to check the current status.';
}

jamaat_render_head('Shehrullah Exceptions', 'jamaat-app');
jamaat_topbar($loggedInEmail, $isAdmin, $canGrantException, true);
?>
<main class="jamaat-main container py-4 py-md-5">
    <?php if ($notice || $error): ?>
        <p role="status" class="jamaat-card jamaat-card-accent bg-white p-3"><?= e($error ?? $notice) ?></p>
    <?php endif; ?>
    <form method="get" class="card jamaat-card jamaat-card-accent p-3 p-md-4 mb-4">
        <input type="hidden" name="view" value="exceptions">
        <div class="row g-3 align-items-end">
            <div class="col-12 col-lg">
                <label for="search" class="form-label fw-semibold">Sabeel No.</label>
                <input class="form-control" id="search" name="search" maxlength="20" value="<?= e($search) ?>">
            </div>
            <div class="col-6 col-lg">
                <label for="year" class="form-label fw-semibold">Hijri year</label>
                <select class="form-select" name="year" id="year">
                    <option value="">All years</option>
                    <?php foreach ($years as $y): ?>
                        <option value="<?= (int) $y ?>" <?= (int) $y === $year ? 'selected' : '' ?>><?= (int) $y ?> AH</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-lg">
                <label for="status" class="form-label fw-semibold">Status</label>
                <select class="form-select" name="status" id="status">
                    <option value="">All statuses</option>
                    <option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="revoked" <?= $status === 'revoked' ? 'selected' : '' ?>>Revoked</option>
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button class="btn btn-jamaat"><i class="bi bi-search me-1" aria-hidden="true"></i>Search</button>
                <a class="btn btn-jamaat-outline" href="?view=exceptions">Reset</a>
            </div>
        </div>
    </form>
    <?php if (!$error): ?>
    <section class="card jamaat-card overflow-hidden">
        <div class="d-flex align-items-center justify-content-between p-3 p-md-4" style="color:var(--jamaat-primary-dark)">
            <h2 class="h5 mb-0">Exception history</h2>
            <span class="badge badge-soft"><?= $total ?> <?= $total === 1 ? 'record' : 'records' ?></span>
        </div>
        <?php if (!$rows): ?>
            <p class="text-center text-body-secondary py-4">No exceptions found.</p>
        <?php endif; ?>
        <?php foreach ($rows as $row): ?>
            <article class="border-top p-3 p-md-4 text-break" style="--bs-border-color:var(--jamaat-line)">
                <div class="row g-3 align-items-start">
                    <div class="col-lg-3">
                        <h3 class="h6 fw-bold">Sabeel <?= e($row['sabeel_no']) ?> &middot; <?= (int) $row['year'] ?> AH</h3>
                        <span class="badge badge-soft" <?= $row['is_active'] ? '' : 'style="color:#914b17;background:#fff5ec;border-color:var(--jamaat-accent)"' ?>>
                            <?= $row['is_active'] ? 'Active' : 'Revoked' ?>
                        </span>
                    </div>
                    <div class="col-lg-3">
                        <strong>Reason</strong>
                        <div style="white-space:pre-wrap"><?= e($row['reason'] ?? 'No reason recorded') ?></div>
                    </div>
                    <div class="col-lg-3">
                        <strong>Granted by</strong>
                        <div><?= e($row['granted_by']) ?></div>
                        <small class="text-body-secondary"><?= e($row['granted_at']) ?></small>
                    </div>
                    <div class="col-lg-3">
                        <?php if ($row['is_active']): ?>
                            <button class="btn btn-jamaat-revoke" type="button" aria-haspopup="dialog"
                                data-id="<?= (int) $row['id'] ?>" data-sabeel="<?= e($row['sabeel_no']) ?>"
                                data-year="<?= (int) $row['year'] ?>">Revoke Exception</button>
                        <?php else: ?>
                            <strong>Revoked by</strong>
                            <div><?= e($row['revoked_by'] ?? 'Not recorded') ?></div>
                            <small class="text-body-secondary"><?= e($row['revoked_at'] ?? '') ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
        <?php if ($pages > 1): ?>
            <nav class="border-top p-3 d-flex align-items-center justify-content-center gap-3" aria-label="Exception history">
                <?php if ($page > 1): ?><a class="btn btn-jamaat-outline" href="<?= e($url($page - 1)) ?>">Previous</a><?php endif; ?>
                Page <?= $page ?> of <?= $pages ?>
                <?php if ($page < $pages): ?><a class="btn btn-jamaat-outline" href="<?= e($url($page + 1)) ?>">Next</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <dialog id="revokeDialog" class="border-0 rounded shadow p-4" aria-labelledby="revokeTitle">
        <form method="post">
            <h2 class="h5" id="revokeTitle">Revoke exception for <span></span>?</h2>
            <p>The form button will be available only when dues are clear.</p>
            <input type="hidden" name="action" value="revoke_exception">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="sabeel_no">
            <input type="hidden" name="year">
            <input type="hidden" name="id">
            <div class="d-flex flex-wrap justify-content-end gap-2">
                <button type="button" class="btn btn-jamaat-outline" autofocus>Cancel</button>
                <button class="btn btn-jamaat-revoke btn-jamaat-revoke-solid">Confirm Revocation</button>
            </div>
        </form>
    </dialog>
</main>
<script>
(() => {
    const dialog = document.getElementById('revokeDialog');
    const fields = dialog.querySelector('form').elements;
    dialog.querySelector('button[type=button]').onclick = () => dialog.close();
    document.querySelectorAll('button[data-sabeel]').forEach(button => {
        button.onclick = () => {
            const {id, sabeel, year} = button.dataset;
            fields.namedItem('id').value = id;
            fields.namedItem('year').value = year;
            fields.namedItem('sabeel_no').value = sabeel;
            dialog.querySelector('h2 span').textContent = 'Sabeel ' + sabeel + ' · ' + year + ' AH';
            dialog.showModal();
        };
    });
})();
</script>
<?php jamaat_render_footer(); ?>
