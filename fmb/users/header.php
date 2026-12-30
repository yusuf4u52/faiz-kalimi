<?php if (!headers_sent()) header('Cache-Control: private, no-store, max-age=0'); ?>
<!DOCTYPE html>
<html lang="en">

<head>
    <?php
    $scriptPath = $_SERVER['SCRIPT_NAME'] ?? '';
    $pageSlug = pathinfo($scriptPath, PATHINFO_FILENAME);
    $pageTitles = [
        '/index.php' => 'Faiz al-Mawaid al-Burhaniyah (Kalimi Mohallah - Poona)',
        '/fmb/index.php' => 'Faiz al-Mawaid al-Burhaniyah (Kalimi Mohallah - Poona)',
        '/users/index.php' => 'View Menu',
        '/fmb/users/index.php' => 'View Menu',
    ];
    $pageTitle = $pageTitle ?? ($pageTitles[$scriptPath] ?? ucwords(str_replace(['_', '-'], ' ', $pageSlug)));
    $documentTitle = $documentTitle ?? ($pageTitle . ' - FMB Kalimi');
    $browserTitle = $browserTitle ?? $documentTitle;
    $mainCssPath = __DIR__ . '/../assets/css/main.css';
    $mainCssVersion = file_exists($mainCssPath) ? (string) filemtime($mainCssPath) : '1';
    ?>
    <title><?php echo htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8'); ?></title>
    <meta name="description" content="Faiz al-Mawaid al-Burhaniyah, Kalimi Mohallah - Poona.">
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Alice&family=Source+Sans+3:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
    <link rel="manifest" href="/manifest.json">
    <link rel="icon" href="/assets/img/favicon.png?v=3">
    <link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png?v=3">
    <meta name="apple-mobile-web-app-title" content="Kalimi Jamaat">
    <meta name="theme-color" content="#c36d29">
    <script defer src="/assets/js/portal-pwa.js?v=2"></script>
    <!-- / PWA -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/jqueryui/1.14.1/themes/base/jquery-ui.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" integrity="sha384-sRIl4kxILFvY47J16cr9ZwB07vP4J8+LH7qKQnuqkuIAvNWLzeN8tE5YBujZqJLB" crossorigin="anonymous" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-datepicker/1.10.0/css/bootstrap-datepicker.min.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" />
    <link rel="stylesheet" href="https://cdn.datatables.net/2.3.2/css/dataTables.bootstrap5.css" />
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/3.2.4/css/buttons.bootstrap5.css" />
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/fullcalendar@5.11.5/main.min.css" />
    <link rel="stylesheet" href="/fmb/assets/css/main.css?v=<?php echo htmlspecialchars($mainCssVersion, ENT_QUOTES, 'UTF-8'); ?>" />
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const browserTitle = <?php echo json_encode($browserTitle, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
            const heading = document.querySelector('h1, h2');
            const headingText = heading ? heading.textContent.replace(/\s+/g, ' ').trim() : '';

            if (headingText) {
                document.title = headingText + ' - FMB Kalimi';
            } else if (browserTitle) {
                document.title = browserTitle;
            }
        });
    </script>
</head>

<body>
    <?php require_once dirname(__DIR__, 2) . '/includes/app-switcher.php'; ?>
