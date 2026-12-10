<!DOCTYPE html>
<html lang="en">
<head>
<?php require __DIR__ . '/head.php'; ?>
</head>
<body class="landing">
<header class="l-top">
  <a class="logo" href="<?= h(base_path()) ?>/"><?= h(cfg('app_name')) ?></a>
  <a class="l-login" href="<?= h(base_path()) ?>/app#login">Open app</a>
</header>

<main>
  <section class="hero">
    <p class="eyebrow">A joke that might be a good idea</p>
    <h1>Bored billionaires. Unpaid bills. One swipe.</h1>
    <p class="lead">Post the bill you cannot cover. A billionaire swipes right and pays it. The money goes straight to the biller, so you never have to chase anyone.</p>
    <div class="cta">
      <a class="btn" href="<?= h(base_path()) ?>/app#register-poster">I have a bill</a>
      <a class="btn ghost" href="<?= h(base_path()) ?>/app#register-billionaire">I'm a billionaire</a>
    </div>
    <div class="deck-art" aria-hidden="true">
      <div class="art-card a3"><span>Elm Court Apartments</span><b>$425.00</b></div>
      <div class="art-card a2"><span>Northgrid Power</span><b>$142.00</b></div>
      <div class="art-card a1"><span>Ridgeline Auto</span><b>$350.00</b><i class="art-stamp">PAID</i></div>
    </div>
  </section>

  <section class="l-section">
    <h2>How it works</h2>
    <ol class="steps">
      <li><span><b>Post a bill.</b> A photo, the amount, the due date and one line about your situation. Posting is free.</span></li>
      <li><span><b>A billionaire swipes right.</b> Members fund a wallet with a joining deposit, so every swipe is backed by real balance.</span></li>
      <li><span><b>The biller gets paid.</b> We send the money to your biller and give you a reference number. You never handle the cash.</span></li>
    </ol>
  </section>

  <section class="l-section">
    <h2>Built to be trusted</h2>
    <ul class="checks">
      <li>Bills are reviewed before they go live.</li>
      <li>Card, bank and mobile money details are entered on the payment provider's page. We never see or store them.</li>
      <li>Every payment has a reference number you can follow.</li>
      <li>Install it on your phone like an app. No store needed.</li>
    </ul>
    <div class="cta">
      <a class="btn" href="<?= h(base_path()) ?>/app#register-poster">Post a bill</a>
      <a class="btn ghost" href="<?= h(base_path()) ?>/app#register-billionaire">Become a member</a>
    </div>
  </section>
</main>

<footer class="l-foot">
  <span><?= h(cfg('app_name')) ?></span>
  <?php if (provider() === 'demo'): ?><span>Demo mode: payments are simulated.</span><?php endif; ?>
</footer>
<script src="<?= h(asset('assets/landing.js')) ?>" data-base="<?= h(base_path()) ?>/" defer></script>
</body>
</html>
