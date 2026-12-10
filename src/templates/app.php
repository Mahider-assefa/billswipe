<!DOCTYPE html>
<html lang="en">
<head>
<?php require __DIR__ . '/head.php'; ?>
</head>
<body class="appbody">
<div id="boot" class="boot" aria-hidden="true"><span class="boot-logo">Bill<b>Swipe</b></span></div>
<div id="app" class="shell" data-base="<?= h(base_path()) ?>" data-v="<?= h(cfg('version', '1')) ?>"></div>
<noscript><p class="noscript">BillSwipe needs JavaScript to run. Turn it on and reload.</p></noscript>
<script src="<?= h(asset('assets/app.js')) ?>" defer></script>
</body>
</html>
