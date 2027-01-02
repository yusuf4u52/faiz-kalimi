<?php
declare(strict_types=1);

use JamaatReport\MemberContacts;
use JamaatReport\Commitments;

if (empty($canGrantException)) {
    http_response_code(403);
    exit;
}

header('Cache-Control: private, no-store');
$search = is_string($_GET['search'] ?? null) ? trim($_GET['search']) : '';
$year = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT) ?: 0;
$states = ['pending'=>'Pending', 'today'=>'Due today', 'late'=>'Overdue', 'upcoming'=>'Upcoming',
    'cleared'=>'Cleared', 'revoked'=>'Revoked', 'legacy'=>'Needs review'];
$value = static fn(string $key): string => is_string($_GET[$key] ?? null) ? $_GET[$key] : '';
$status = isset($states[$value('status')]) ? $value('status') : '';
$category = isset(Commitments::LABELS[$value('category')]) ? $value('category') : '';
$from = $value('from');
$to = $value('to');
$page = max(1, filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT) ?: 1);
$url = static fn(int $p): string => '?' . http_build_query([
    'view'=>'exceptions', 'search'=>$search, 'year'=>$year ?: '', 'status'=>$status,
    'category'=>$category, 'from'=>$from, 'to'=>$to, 'page'=>$p,
]);
$notice = $_SESSION['exception_notice'] ?? null;
unset($_SESSION['exception_notice']);
$error = null;
$years = $rows = [];
$size = 20;
try {
    $db = MemberContacts::connection();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrfToken, $_POST['csrf_token'])) {
            http_response_code(403);
            exit('Invalid request. Reload the page.');
        }
        if (($_POST['action'] ?? '') === 'follow_up') {
            Commitments::followUp($db, $_POST, $loggedInEmail);
            $_SESSION['exception_notice'] = 'Follow-up saved.';
            header('Location: ' . $url($page), true, 303);
            exit;
        }
        if (($_POST['action'] ?? '') !== 'revoke_exception'
            || !is_string($_POST['id'] ?? null) || !ctype_digit($_POST['id'])
            || !is_string($_POST['year'] ?? null) || !ctype_digit($_POST['year'])
            || !is_string($_POST['sabeel_no'] ?? null)) {
            http_response_code(403);
            exit('Invalid request. Reload the exceptions page and try again.');
        }
        $changed = jamaat_revoke($db, $loggedInEmail, $_POST['id'], $_POST['sabeel_no'], (int) $_POST['year']);
        $_SESSION['exception_notice'] = $changed
            ? 'Exception revoked for Sabeel ' . $_POST['sabeel_no'] . ' for ' . $_POST['year'] . ' AH.'
            : 'The form was submitted or the approval changed. No changes were made.';
        header('Location: ' . $url($page), true, 303);
        exit;
    }

    $years = $db->query('SELECT DISTINCT `year` FROM kl_shehrullah_exceptions ORDER BY `year` DESC')->fetchAll(PDO::FETCH_COLUMN);
    $today = Commitments::today();
    $where = " FROM kl_shehrullah_exceptions x LEFT JOIN kl_shehrullah_exception_details d ON d.exception_id=x.id WHERE 1=1";
    $params = [];
    foreach (['x.sabeel_no ='=>$search, 'x.year ='=>$year, 'd.category ='=>$category,
              'd.commitment_date >='=>$from, 'd.commitment_date <='=>$to] as $condition=>$val) {
        if ($val !== '' && $val !== 0) {
            $where .= " AND $condition ?";
            $params[] = $val;
        }
    }
    $pending = 'x.is_active=1 AND d.id IS NOT NULL AND d.cleared_at IS NULL';
    $criteria = [
        'pending'=>$pending, 'today'=>"$pending AND d.commitment_date='$today'",
        'late'=>"$pending AND d.commitment_date<'$today'", 'upcoming'=>"$pending AND d.commitment_date>'$today'",
        'cleared'=>'d.cleared_at IS NOT NULL', 'revoked'=>'x.is_active=0 AND d.cleared_at IS NULL',
        'legacy'=>'x.is_active=1 AND d.id IS NULL',
    ];
    if ($status !== '') {
        $where .= ' AND ' . $criteria[$status];
    }
    $counts = ["COUNT(DISTINCT CONCAT(x.year, ':', x.sabeel_no)) AS total",
        "COUNT(DISTINCT CASE WHEN $pending THEN x.sabeel_no END) AS households"];
    foreach (['pending','today','late','cleared'] as $key) {
        $counts[] = "COUNT(CASE WHEN {$criteria[$key]} THEN 1 END) AS $key";
    }
    $count = $db->prepare('SELECT ' . implode(',', $counts) . $where);
    $count->execute($params);
    $summary = $count->fetch(PDO::FETCH_ASSOC);
    $total = (int)$summary['total'];
    $pages = max(1, (int)ceil($total / $size));
    $page = min($pages, $page);
    $offset = ($page - 1) * $size;
    // Page whole households by earliest pending commitment, then load all matching details.
    $groups = $db->prepare("SELECT x.sabeel_no, x.year"
        . $where . " GROUP BY x.sabeel_no, x.year
        ORDER BY MIN(CASE WHEN $pending THEN 0 ELSE 1 END),
                 MIN(CASE WHEN $pending THEN d.commitment_date END),
                 MAX(x.id) DESC LIMIT $size OFFSET $offset");
    $groups->execute($params);
    $cards = [];
    $pairs = [];
    $values = $params;
    foreach ($groups as $group) {
        $cards[$group['year'] . ':' . $group['sabeel_no']] = $group + ['exceptions'=>[]];
        $pairs[] = '(?,?)';
        $values[] = $group['sabeel_no'];
        $values[] = $group['year'];
    }
    if ($pairs) {
        $list = $db->prepare('SELECT ' . Commitments::SUBMITTED_SQL . ' AS submitted,
            x.id, x.sabeel_no, x.year, x.is_active, x.revoked_by, x.revoked_at,
            COALESCE(d.granted_by,x.granted_by) granted_by, COALESCE(d.created_at,x.granted_at) granted_at,
            COALESCE(d.reason,x.reason) reason, d.id detail_id, d.category, d.outstanding_amount, d.commitment_date, d.cleared_at'
            . $where . ' AND (x.sabeel_no,x.year) IN (' . implode(',', $pairs) . ')
            ORDER BY x.id DESC, d.created_at DESC, d.commitment_date, d.id');
        $list->execute($values);
        $rows = $list->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $key = $row['year'] . ':' . $row['sabeel_no'];
            $batch = serialize([$row['granted_by'], $row['granted_at'], $row['reason']]);
            $cards[$key]['exceptions'][$row['id']]['batches'][$batch][] = $row;
            if (!$row['cleared_at']) {
                $cards[$key]['exceptions'][$row['id']]['uncleared'] = true;
            }
        }
    }
    $history = [];
    $ids = array_filter(array_column($rows, 'detail_id'));
    if ($ids) {
        $notes = $db->prepare('SELECT * FROM kl_shehrullah_exception_followups WHERE detail_id IN ('
            . implode(',',array_fill(0,count($ids),'?')) . ') ORDER BY id DESC');
        $notes->execute(array_values($ids));
        foreach ($notes as $entry) {
            $history[$entry['detail_id']][] = $entry;
        }
    }
} catch (DomainException $ex) {
    $_SESSION['exception_notice'] = $ex->getMessage();
    header('Location: ' . $url($page), true, 303);
    exit;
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
                    <?php foreach ($states as $key=>$label): ?>
                        <option value="<?= $key ?>" <?= $status === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-lg-3">
                <label class="form-label fw-semibold" for="category">Category</label>
                <select id="category" name="category" class="form-select">
                    <option value="">All categories</option>
                    <?php foreach (Commitments::LABELS as $key=>$label): ?>
                        <option value="<?= $key ?>" <?= $category === $key ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="w-100 m-0"></div>
            <?php foreach (['from'=>'Commitment from','to'=>'Through'] as $key=>$label): ?>
                <div class="col-12 col-md-4">
                    <label class="form-label fw-semibold" for="<?= $key ?>"><?= $label ?></label>
                    <input type="date" class="form-control" id="<?= $key ?>" name="<?= $key ?>" value="<?= e($value($key)) ?>">
                </div>
            <?php endforeach; ?>
            <div class="col-auto d-flex gap-2">
                <button class="btn btn-jamaat"><i class="bi bi-search me-1" aria-hidden="true"></i>Search</button>
                <a class="btn btn-jamaat-outline" href="?view=exceptions">Reset</a>
            </div>
        </div>
    </form>
    <?php if (!$error): ?>
    <div class="row row-cols-2 row-cols-lg-5 g-2 mb-4">
        <?php foreach (['households'=>'Active Sabeels','pending'=>'Pending','today'=>'Due today','late'=>'Overdue','cleared'=>'Cleared'] as $key=>$label): ?>
            <div class="col"><div class="card jamaat-card p-3 h-100 <?= $key==='late' ? 'jamaat-card-accent' : '' ?>">
                <?= $label ?><strong class="fs-3" style="color:var(--jamaat-primary-dark)"><?= (int)$summary[$key] ?></strong>
            </div></div>
        <?php endforeach; ?>
    </div>
    <section class="card jamaat-card overflow-hidden">
        <div class="d-flex align-items-center justify-content-between p-3 p-md-4" style="color:var(--jamaat-primary-dark)">
            <h2 class="h5 mb-0">Exception history</h2>
            <span class="badge badge-soft"><?= $total ?> <?= $total === 1 ? 'record' : 'records' ?></span>
        </div>
        <?php if (!$rows): ?>
            <p class="text-center text-body-secondary py-4">No exceptions found.</p>
        <?php endif; ?>
        <?php foreach ($cards as $card): ?>
            <article class="border rounded mx-2 mx-md-4 mb-4 overflow-hidden text-break" style="--bs-border-color:var(--jamaat-line)">
                <header class="d-flex flex-wrap align-items-center justify-content-between gap-2 p-3" style="background:var(--jamaat-surface);color:var(--jamaat-primary-dark)">
                    <h3 class="h5 mb-0">Sabeel <?= e($card['sabeel_no']) ?> &middot; <?= (int)$card['year'] ?> AH</h3>
                    <?php if ($isAdmin): ?>
                        <a class="btn btn-sm btn-jamaat-outline" href="?sabeel_no=<?= rawurlencode($card['sabeel_no']) ?>">Open statement</a>
                    <?php endif; ?>
                </header>
                <?php foreach ($card['exceptions'] as $exception): ?>
                    <?php foreach ($exception['batches'] as $items): ?>
                        <?php $grant = $items[0]; ?>
                        <div class="row g-2 mx-0 p-3 border-top">
                            <div class="col-md-5">
                                <strong>Granted by</strong> <?= e($grant['granted_by']) ?>
                                <small class="d-block text-body-secondary"><?= e($grant['granted_at']) ?></small>
                            </div>
                            <div class="col-md-7">
                                <strong>Reason</strong>
                                <div style="white-space:pre-wrap"><?= e($grant['reason'] ?? 'No reason recorded') ?></div>
                            </div>
                        </div>
                        <?php foreach ($items as $row): ?>
                            <?php
                            $open = $row['is_active'] && !$row['cleared_at'] && $row['detail_id'];
                            $state = $row['cleared_at'] ? 'Cleared' : (!$row['is_active'] ? 'Revoked'
                                : ($open ? Commitments::status($row['commitment_date']) : 'Needs review'));
                            ?>
                            <div class="border-top px-3 py-2">
                                <div class="row g-2 align-items-start">
                                    <strong class="col-7 col-lg-2"><?= e(Commitments::LABELS[$row['category']] ?? $row['category'] ?? 'Unassigned') ?></strong>
                                    <div class="col-5 col-lg-2">
                                        <span class="badge badge-soft" <?= in_array($state,['Overdue','Needs review','Revoked'],true) ? 'style="color:#914b17;background:#fff5ec;border-color:var(--jamaat-accent)"' : '' ?>><?= $state ?></span>
                                    </div>
                                    <?php if ($row['detail_id']): ?>
                                        <div class="col-6 col-lg-2">₹<?= number_format((float)$row['outstanding_amount'], 2) ?><small class="d-block text-body-secondary">At approval</small></div>
                                        <div class="col-6 col-lg-3">Due <?= e($row['commitment_date']) ?></div>
                                    <?php endif; ?>
                                    <div class="col-lg-3">
                                        <?php if ($row['cleared_at']): ?>
                                            <small>Clearance detected <?= e($row['cleared_at']) ?></small>
                                        <?php elseif ($open): ?>
                                            <details class="mb-1">
                                                <summary class="fw-semibold" style="color:var(--jamaat-primary)">Follow up / extend date</summary>
                                                <form method="post" class="mt-2">
                                                    <input type="hidden" name="action" value="follow_up">
                                                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                                    <input type="hidden" name="detail_id" value="<?= (int)$row['detail_id'] ?>">
                                                    <input type="hidden" name="previous" value="<?= e($row['commitment_date']) ?>">
                                                    <label class="w-100">Commitment date
                                                        <input type="date" class="form-control" name="revised" required min="<?= e($row['commitment_date']) ?>" value="<?= e($row['commitment_date']) ?>">
                                                    </label>
                                                    <label class="w-100 mt-2">Remarks
                                                        <textarea class="form-control" name="remarks" required maxlength="1000"></textarea>
                                                    </label>
                                                    <button class="btn btn-jamaat mt-2">Save follow-up</button>
                                                </form>
                                            </details>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php if (!empty($history[$row['detail_id']])): ?>
                                <details class="mt-3">
                                    <summary style="color:var(--jamaat-primary-dark)">Follow-up history (<?= count($history[$row['detail_id']]) ?>)</summary>
                                    <?php foreach ($history[$row['detail_id']] as $entry): ?>
                                        <div class="mt-2 p-2 rounded" style="background:var(--jamaat-surface)">
                                            <strong><?= e($entry['recorded_by']) ?></strong> · <?= e($entry['created_at']) ?>
                                            <div><?= e($entry['previous_date']) ?><?= $entry['previous_date'] === $entry['revised_date'] ? '' : ' → ' . e($entry['revised_date']) ?></div>
                                            <?= e($entry['remarks']) ?>
                                        </div>
                                    <?php endforeach; ?>
                                </details>
                            <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    <?php if (!$grant['is_active']): ?>
                        <div class="border-top p-3 small">Revoked by <?= e($grant['revoked_by'] ?? 'Not recorded') ?> &middot; <?= e($grant['revoked_at'] ?? '') ?></div>
                    <?php elseif (!empty($exception['uncleared'])): ?>
                        <div class="border-top d-flex flex-wrap gap-2 align-items-center p-3">
                            <button class="btn btn-jamaat-revoke" type="button" aria-haspopup="dialog"
                                data-id="<?= (int)$grant['id'] ?>" data-sabeel="<?= e($card['sabeel_no']) ?>"
                                data-year="<?= (int)$card['year'] ?>" <?= $grant['submitted'] ? 'disabled' : '' ?>>Revoke entire exception</button>
                            <?php if ($grant['submitted']): ?>
                                <small class="text-body-secondary">The Shehrullah form has been submitted. This exception cannot be revoked.</small>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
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
            <p>This revokes all pending categories for this Sabeel and year.</p>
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
