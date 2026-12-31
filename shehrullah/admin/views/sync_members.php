<?php

if (!is_user_a(SUPER_ADMIN)) {
    do_redirect_with_message('/home', 'Redirected as tried to access unauthorized area.');
}

require_once __DIR__ . '/../../../fmb/vendor/autoload.php';

use JamaatReport\JamaatMembersSync;
use JamaatReport\JamaatOnlineClient;

$summary = null;
$error = null;

if (is_post() && ($_POST['action'] ?? '') === 'sync') {
    set_time_limit(0);
    try {
        $config = require __DIR__ . '/../../../jamaat/config/config.php';
        $jo = $config['jamaatonline'];
        $db = new \PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $client = new JamaatOnlineClient($jo['base_url'], $jo['username'], $jo['password']);
        $sync = new JamaatMembersSync($db, $client);
        $summary = $sync->sync();
    } catch (\Throwable $e) {
        error_log('[shehrullah/sync_members] ' . $e->getMessage());
        $error = $e->getMessage();
    }
}

setAppData('sync_summary', $summary);
setAppData('sync_error', $error);

function content_display()
{
    $summary = getAppData('sync_summary');
    $error = getAppData('sync_error');
    $url = getAppData('BASE_URI');
    ?>
    <section class="content">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Sync Jamaat Members</h3>
            </div>
            <div class="card-body">
                <p>Fetches the full JamaatOnline member roster (HOF + FM) and refreshes contact details from thalilist on HOF rows.</p>
                <form action="sync_members" method="post">
                    <input type="hidden" name="action" value="sync">
                    <button class="btn btn-primary" type="submit">Sync Now <i class="bi bi-arrow-clockwise"></i></button>
                </form>
                <?php if ($error !== null): ?>
                    <div class="alert alert-danger mt-3 mb-0"><?= htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if ($summary !== null): ?>
                    <div class="alert alert-success mt-3 mb-0">
                        Sync complete:
                        <?= (int) $summary['roster'] ?> roster members,
                        <?= (int) $summary['details'] ?> profiles (<?= (int) ($summary['skippedDetails'] ?? 0) ?> skipped),
                        <?= (int) $summary['upserted'] ?> upserted,
                        <?= (int) $summary['contactsOverlaid'] ?> HOF contact overlays,
                        <?= (int) $summary['deactivated'] ?> deactivated.
                    </div>
                <?php endif; ?>
                <p class="mt-3 mb-0"><a href="<?= htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') ?>/home">Back to Home</a></p>
            </div>
        </div>
    </section>
    <?php
}
