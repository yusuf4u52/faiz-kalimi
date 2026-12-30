<!DOCTYPE html>
<html lang="en">
<head>
    <?php
    $scriptPath = $_SERVER['SCRIPT_NAME'] ?? '';
    $pageSlug = pathinfo($scriptPath, PATHINFO_FILENAME);
    $pageTitle = $pageTitle ?? ucwords(str_replace(['_', '-'], ' ', $pageSlug));
    ?>
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?> - FMB Kalimi</title>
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
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" />
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css" />
    <link rel="stylesheet" href="https://cdn.datatables.net/2.3.2/css/dataTables.bootstrap5.css" />
    <link rel="stylesheet" href="https://cdn.datatables.net/buttons/3.2.4/css/buttons.bootstrap5.css" />
    <link rel="stylesheet" href="/fmb/assets/css/main.css" />
</head>

<body>
    <?php require_once dirname(__DIR__, 2) . '/includes/app-switcher.php'; ?>