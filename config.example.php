<?php
/**
 * BillSwipe configuration TEMPLATE.
 *
 * 1. Copy this file to config.php
 * 2. Edit the values below
 * 3. Never commit config.php (it is listed in .gitignore)
 *
 * Amounts are in cents of the currency below (25000 = 250.00).
 */
return [
    'app_name'   => 'BillSwipe',
    'version'    => '1.0.0',          // bump to refresh cached CSS/JS on phones

    // Set to your public address if auto-detection is wrong, e.g. 'https://billswipe.example.com'
    'app_url'    => '',

    // Money
    'currency'             => 'USD',
    'membership_fee_cents' => 2500,   // One-time fee taken out of the first deposit
    'service_rate'         => 0.025,  // Added on top of every bill a billionaire pays
    'join_tiers'           => [25000, 50000, 100000],
    'topup_tiers'          => [10000, 25000, 50000, 100000],
    'max_bill_cents'       => 500000, // Largest bill a person can post

    // Bills
    'auto_approve' => true,   // true: bills go live at once. false: an admin approves each one first (use false in production)
    'seed_demo'    => true,   // Adds 10 clearly labelled sample bills on first run (set false in production)

    // Payments: 'demo' (simulated checkout, no real money) or 'chapa' (real payments)
    'payment_provider' => 'demo',
    'chapa' => [
        'secret_key'     => '',   // From your Chapa dashboard
        'webhook_secret' => '',   // Secret hash you set for webhooks in Chapa
    ],

    // First admin, created the first time the database is made. CHANGE BOTH.
    'admin_email'    => 'admin@example.com',
    'admin_password' => 'change-this-before-first-run',

    // Database: 'mysql' (XAMPP, MariaDB, most hosts) or 'sqlite' (one file, no setup).
    'db' => [
        'driver'  => 'mysql',
        'host'    => '127.0.0.1',
        'port'    => 3306,
        'name'    => 'billswipe',
        'user'    => 'root',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    'db_path'     => __DIR__ . '/storage/billswipe.sqlite', // used only when driver is 'sqlite'

    // Storage (keep these outside public web access)
    'upload_dir'  => __DIR__ . '/storage/uploads',
    'session_dir' => __DIR__ . '/storage/sessions',
    'session_name'=> 'billswipe',
];
