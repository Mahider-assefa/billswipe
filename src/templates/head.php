<?php
/** Shared <head> tags. Expects $pageTitle and optional $pageDesc. */
$desc = $pageDesc ?? 'Post a bill. A bored billionaire swipes right to pay it. The money goes straight to the biller.';
?>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= h($pageTitle) ?></title>
<meta name="description" content="<?= h($desc) ?>">
<meta name="theme-color" content="#0e1118">
<meta name="color-scheme" content="dark">
<link rel="manifest" href="<?= h(base_path()) ?>/manifest.webmanifest">
<link rel="icon" type="image/png" sizes="32x32" href="<?= h(asset('assets/icons/favicon-32.png')) ?>">
<link rel="apple-touch-icon" href="<?= h(asset('assets/icons/apple-touch-icon.png')) ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="BillSwipe">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta property="og:type" content="website">
<meta property="og:title" content="<?= h($pageTitle) ?>">
<meta property="og:description" content="<?= h($desc) ?>">
<meta property="og:image" content="<?= h(app_url()) ?>/assets/og.png">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta name="twitter:card" content="summary_large_image">
<link rel="preload" href="<?= h(base_path()) ?>/assets/fonts/anton-latin-400-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="<?= h(base_path()) ?>/assets/fonts/dm-sans-latin-500-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="<?= h(asset('assets/app.css')) ?>">
