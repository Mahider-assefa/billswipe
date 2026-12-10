<!DOCTYPE html>
<html lang="en">
<head>
<?php require __DIR__ . '/head.php'; ?>
</head>
<body class="landing">
<main class="checkout">
  <a class="backlink" href="<?= h(base_path()) ?>/app#<?= $pay['purpose'] === 'join' ? 'join' : 'wallet' ?>">&larr; Back to the app</a>
  <p class="eyebrow">Demo checkout</p>
  <h1><?= $pay['purpose'] === 'join' ? 'Joining deposit' : 'Add funds' ?></h1>
  <div class="demo-note">This is a simulated checkout. Nothing is charged and no card, bank or phone details are asked for. Switch <code>payment_provider</code> to <code>chapa</code> in config.php for real payments.</div>

  <div class="breakdown">
    <div class="ln"><span><?= $pay['purpose'] === 'join' ? 'Joining deposit' : 'Add to wallet' ?></span><span><?= h(money((int) $pay['amount_cents'])) ?></span></div>
    <?php if ($pay['purpose'] === 'join'): $fee = min((int) $pay['amount_cents'], (int) cfg('membership_fee_cents', 2500)); ?>
      <div class="ln"><span>One-time membership fee</span><span>-<?= h(money($fee)) ?></span></div>
      <div class="ln total"><span>Wallet starts at</span><span><?= h(money((int) $pay['amount_cents'] - $fee)) ?></span></div>
    <?php else: ?>
      <div class="ln total"><span>You pay</span><span><?= h(money((int) $pay['amount_cents'])) ?></span></div>
    <?php endif; ?>
  </div>

  <form method="post" action="<?= h(base_path()) ?>/pay/demo/confirm" class="stack">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="tx" value="<?= h($pay['tx_ref']) ?>">
    <fieldset class="opts col">
      <legend class="lbl">Payment method</legend>
      <label class="opt method"><input type="radio" name="method" value="card" checked>Card<small>Visa, Mastercard and others</small></label>
      <label class="opt method"><input type="radio" name="method" value="bank">Bank transfer<small>Pay from your bank account</small></label>
      <label class="opt method"><input type="radio" name="method" value="mobile">Mobile money<small>Pay from your phone wallet</small></label>
    </fieldset>
    <div class="actions">
      <button class="btn ghost" type="submit" name="cancel" value="1">Cancel</button>
      <button class="btn" type="submit">Confirm demo payment</button>
    </div>
  </form>
</main>
</body>
</html>
