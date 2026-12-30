<?php
// Public payment page for FMB dues. Linked from the Musaid WhatsApp message
// (users/follow-up/musaid-followup.php) because WhatsApp does not make
// upi:// links tappable, but it does make https:// links tappable.
// Upload this file to the fmb root (next to index.php and the assets folder).
// It shows only the bank/QR image and the UPI ID — no member data, no login.

const PAY_UPI_ID   = 'dawoodibohrajamattru.62428145@hdfcbank';
const PAY_UPI_NAME = 'DAWOODI BOHRA JAMAT TRUST KALIMI MOHALLA POONA FMB';
const PAY_UPI_NOTE = 'FMB Hoob Payment';

$upiLink = 'upi://pay?pa=' . rawurlencode(PAY_UPI_ID) . '&pn=' . rawurlencode(PAY_UPI_NAME) . '&cu=INR&tn=' . rawurlencode(PAY_UPI_NOTE);
// '@' is allowed unescaped in a UPI deep link and some apps are picky about %40.
$upiLink = str_replace('%40', '@', $upiLink);

header('X-Robots-Tag: noindex, nofollow');

$mainCssPath = __DIR__ . '/assets/css/main.css';
$mainCssVersion = file_exists($mainCssPath) ? (string) filemtime($mainCssPath) : '1';
?><!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#c36d29">
    <title>Pay FMB Hoob - FMB Kalimi</title>
    <link rel="icon" href="/fmb/assets/img/logo.avif" />
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Alice&family=Source+Sans+3:ital,wght@0,200..900;1,200..900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css" />
    <!-- Site default stylesheet (same file users/header.php loads), cache-busted by file time -->
    <link rel="stylesheet" href="/fmb/assets/css/main.css?v=<?php echo htmlspecialchars($mainCssVersion, ENT_QUOTES, 'UTF-8'); ?>" />
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap-icons/1.11.3/font/bootstrap-icons.min.css">
</head>

<body>
    <?php require_once dirname(__DIR__, 1) . '/includes/app-switcher.php'; ?>
    <div class="container mt-4 pb-4">
        <div class="row">
            <div class="col-12 offset-sm-2 col-sm-8 offset-lg-3 col-lg-6">
                <div class="card shadow-sm">
                    <div class="card-body text-center">
                        <h4 class="mb-3">FMB Hoob Payment</h4>
                        <img class="img-fluid mx-auto d-block mb-3" src="/fmb/assets/img/fmb-account.avif"
                            alt="FMB bank details and QR code" width="900" height="548" />

                        <a class="btn btn-light btn-lg w-100 mb-3" href="<?php echo htmlspecialchars($upiLink, ENT_QUOTES, 'UTF-8'); ?>">Pay Now</a>
                        <p class="small text-muted mb-3">Tap <strong>Pay Now</strong> on your phone to open your UPI app
                            (GPay, PhonePe, Paytm, etc.). On a computer, scan the QR code above or use the UPI ID below.</p>

                        <div class="input-group mb-2">
                            <input type="text" class="form-control text-center" id="upiId" readonly
                                value="<?php echo htmlspecialchars(PAY_UPI_ID, ENT_QUOTES, 'UTF-8'); ?>">
                            <button class="btn btn-light" type="button" id="copyUpi">Copy</button>
                        </div>
                        <p class="small text-muted mb-0">Payee: <?php echo htmlspecialchars(PAY_UPI_NAME, ENT_QUOTES, 'UTF-8'); ?></p>
                        <hr>
                        <p class="small mb-0">After paying, send the screenshot to
                            <strong>+91 74998 60950</strong> along with your Sabeel Number.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
        document.getElementById('copyUpi').addEventListener('click', function () {
            var btn = this, input = document.getElementById('upiId');
            function done() { btn.textContent = 'Copied'; setTimeout(function () { btn.textContent = 'Copy'; }, 2000); }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(input.value).then(done, function () { input.select(); document.execCommand('copy'); done(); });
            } else { input.select(); document.execCommand('copy'); done(); }
        });
    </script>
</body>

</html>