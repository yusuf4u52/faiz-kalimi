<?php

return [
    'jamaatonline' => [
        'base_url' => 'https://domainname',
        'username' => 'nuser',
        'password' => 'CHANGE_ME',
    ],
    'smtp' => [
        'host' => 'smtp.example.com',
        'port' => 587,
        // 'tls', 'ssl', or '' for an unencrypted connection.
        'encryption' => 'tls',
        'username' => 'reports@example.com',
        'password' => 'CHANGE_ME',
        'from_email' => 'reports@example.com',
        'from_name' => 'Reporting',
    ],
    'report' => [
        'org_name' => 'Jamaat',
        // Avoid the Rupee sign glyph (₹) — not reliably covered by Dompdf's bundled fonts.
        'currency_symbol' => 'Rs. ',
        // UPI Pay/QR controls on the web statement (index.php; the emailed PDF
        // has none). On phones/tablets each row shows the direct Pay link and
        // a QR button; on laptops/desktops the Pay link is hidden and only the
        // QR button is shown. Each entry is
        //   ['vpa' => '...@bank', 'payee_name' => 'Registered name', 'mc' => '7997']
        // where `vpa` and `payee_name` are required (NPCI's UPI Linking Spec
        // marks both `pa` and `pn` mandatory), and `mc` is the optional 4-digit
        // merchant category code encoded in that payee's bank QR (Google Pay's
        // merchant intent docs require it; e.g. HDFC's 7997 for Sabeel/Niyaz
        // and 8641 for FMB). UPI apps display the bank-registered name rather
        // than `pn` since NPCI OC 101A/2025-26.
        // Hoob entries are matched against the Hoob name ignoring case,
        // spacing and punctuation, so add spelling variants as separate keys.
        'upi' => [
            'sabeel' => [
                'vpa' => '',
                'payee_name' => '',
                // 'mc' => '7997',
            ],
            'faiz' => [
                'vpa' => '',
                'payee_name' => '',
            ],
            'madresa' => [
                'vpa' => '',
                'payee_name' => '',
            ],
            'hoob' => [
                // 'annual niyaz' => [
                //     'vpa' => 'example@ybl',
                //     'payee_name' => 'Exact payee name',
                // ],
            ],
        ],
    ],
    // Admin allowlist for index.php (the only jamaat/ file served over HTTP —
    // see .htaccess). No separate login here: index.php reads the SAME PHP
    // session fmb/index.php's Google Sign-In already sets (same domain,
    // cookie path '/', so the session is already shared). Every logged-in
    // user sees their own Sabeel statement; only emails in this list can
    // search any Sabeel. Log in via /fmb/index.php first if needed.
    'access' => [
        'exception_emails' => [
            'yusuf4u52@gmail.com',
        ],
        'allowed_emails' => [
            'yusuf4u52@gmail.com',
        ],
    ],
    // Shared with shehrullah/_access.php to sign the one-time form pass issued
    // by jamaat/index.php only when all dues are clear. Set to a long random
    // secret (e.g. bin2hex(random_bytes(32))).
    'shehrullah' => [
        'token_secret' => 'CHANGE_ME',
    ],
];
