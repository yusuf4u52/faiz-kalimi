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
        // UPI payment options on the web statement (index.php; the emailed PDF
        // and printed report have no payment controls). Pay opens a sheet
        // listing each payable item. Phones put "Pay in UPI app" first;
        // laptops put "Show QR" first, with the other option still available.
        // Each entry is
        //   ['vpa' => '...@bank', 'payee_name' => 'Exact name', 'mc' => '5411']
        // where `mc` is optional. Both `vpa` and `payee_name` are required for
        // that section's options to appear; leave empty/omit to hide them.
        // Hoob entries are matched against the Hoob name ignoring case,
        // spacing and punctuation, so add spelling variants as separate keys.
        'upi' => [
            'sabeel' => [
                'vpa' => '',
                'payee_name' => '',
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
        'allowed_emails' => [
            'yusuf4u52@gmail.com',
        ],
    ],
];
