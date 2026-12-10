<?php
declare(strict_types=1);

/**
 * Payment layer.
 *  - demo : a simulated checkout page. No real money. For trying the app out.
 *  - chapa: real payments through Chapa's hosted checkout (https://developer.chapa.co).
 * Card, bank and mobile-money details are only ever entered on the provider's own page.
 * This app never sees or stores them.
 */

function create_payment(array $user, string $purpose, int $amountCents): array
{
    $tx = 'bs-' . bin2hex(random_bytes(10));
    $st = db()->prepare('INSERT INTO payments (tx_ref,user_id,purpose,amount_cents,currency,provider,created_at) VALUES (?,?,?,?,?,?,?)');
    $st->execute([$tx, $user['id'], $purpose, $amountCents, strtoupper((string) cfg('currency', 'USD')), provider(), now()]);
    return ['tx_ref' => $tx, 'amount_cents' => $amountCents];
}

function payment_checkout_url(array $user, array $pay, string $purpose): string
{
    if (provider() === 'demo') {
        return app_url() . '/pay/demo?tx=' . urlencode($pay['tx_ref']);
    }
    return chapa_initialize($user, $pay, $purpose);
}

function chapa_http(string $method, string $path, ?array $json = null): array
{
    $key = (string) (cfg('chapa')['secret_key'] ?? '');
    if ($key === '') {
        throw new RuntimeException('Chapa secret key is not set in config.php.');
    }
    $ch = curl_init('https://api.chapa.co' . $path);
    $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_CUSTOMREQUEST  => $method,
    ];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($json);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) {
        throw new RuntimeException('Could not reach Chapa: ' . $err);
    }
    $data = json_decode((string) $raw, true);
    return ['code' => $code, 'data' => is_array($data) ? $data : []];
}

function chapa_initialize(array $user, array $pay, string $purpose): string
{
    $parts = preg_split('/\s+/', trim((string) $user['name']), 2);
    $res = chapa_http('POST', '/v1/transaction/initialize', [
        'amount'       => number_format($pay['amount_cents'] / 100, 2, '.', ''),
        'currency'     => strtoupper((string) cfg('currency', 'USD')),
        'email'        => $user['email'],
        'first_name'   => $parts[0] ?? 'Member',
        'last_name'    => $parts[1] ?? 'BillSwipe',
        'tx_ref'       => $pay['tx_ref'],
        'callback_url' => app_url() . '/api/webhooks/chapa',
        'return_url'   => app_url() . '/pay/return?tx=' . urlencode($pay['tx_ref']),
        'customization' => [
            'title'       => 'BillSwipe',
            'description' => $purpose === 'join' ? 'Joining deposit' : 'Wallet top up',
        ],
    ]);
    $url = $res['data']['data']['checkout_url'] ?? '';
    if (($res['data']['status'] ?? '') !== 'success' || $url === '') {
        error_log('Chapa initialize failed: ' . json_encode($res['data']));
        throw new RuntimeException('The payment provider refused the request. Try again in a moment.');
    }
    return $url;
}

/** Ask the provider whether a transaction really succeeded. Returns true only on a confirmed match. */
function payment_confirmed_by_provider(array $pay): bool
{
    if ($pay['provider'] === 'demo') {
        return false; // demo payments are completed by the demo confirm button only
    }
    try {
        $res = chapa_http('GET', '/v1/transaction/verify/' . rawurlencode($pay['tx_ref']));
    } catch (Throwable $e) {
        error_log('Chapa verify error: ' . $e->getMessage());
        return false;
    }
    $d = $res['data']['data'] ?? [];
    if (($res['data']['status'] ?? '') !== 'success' || strtolower((string) ($d['status'] ?? '')) !== 'success') {
        return false;
    }
    $paidCents = (int) round(((float) ($d['amount'] ?? 0)) * 100);
    return ($d['tx_ref'] ?? '') === $pay['tx_ref']
        && $paidCents === (int) $pay['amount_cents']
        && strtoupper((string) ($d['currency'] ?? '')) === strtoupper((string) $pay['currency']);
}

/** Credit the wallet once. Safe to call many times for the same payment. */
function complete_payment(string $txRef): array
{
    $pdo = db();
    db_begin();
    try {
        $st = $pdo->prepare('SELECT * FROM payments WHERE tx_ref = ?' . sql_lock());
        $st->execute([$txRef]);
        $p = $st->fetch();
        if (!$p) {
            $pdo->exec('ROLLBACK');
            return ['status' => 'missing'];
        }
        if ($p['status'] === 'success') {
            $pdo->exec('COMMIT');
            return ['status' => 'success', 'already' => true, 'purpose' => $p['purpose']];
        }
        $uid = (int) $p['user_id'];
        $amount = (int) $p['amount_cents'];
        if ($p['purpose'] === 'join') {
            $fee = min($amount, (int) cfg('membership_fee_cents', 2500));
            ledger_add($uid, 'deposit', $amount, $txRef, 'Joining deposit');
            ledger_add($uid, 'membership_fee', -$fee, $txRef, 'Membership fee');
            $pdo->prepare('UPDATE users SET joined_at = COALESCE(joined_at, ?) WHERE id = ?')->execute([now(), $uid]);
        } else {
            ledger_add($uid, 'deposit', $amount, $txRef, 'Wallet top up');
        }
        $pdo->prepare("UPDATE payments SET status = 'success', completed_at = ? WHERE id = ?")->execute([now(), $p['id']]);
        $pdo->exec('COMMIT');
        return ['status' => 'success', 'already' => false, 'purpose' => $p['purpose']];
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function find_payment(string $txRef): ?array
{
    $st = db()->prepare('SELECT * FROM payments WHERE tx_ref = ?');
    $st->execute([$txRef]);
    $r = $st->fetch();
    return $r ?: null;
}

/* ---------- Routes ---------- */

/** Wallet checkout: creates a pending payment and returns where to send the person. */
function api_wallet_checkout(): void
{
    $u = require_user('billionaire');
    $b = body();
    $purpose = str_field($b, 'purpose', 10);
    $amount = (int) ($b['amount_cents'] ?? 0);
    $joined = $u['joined_at'] !== null;

    if ($purpose === 'join') {
        if ($joined) {
            fail('You have already joined.');
        }
        if (!in_array($amount, array_map('intval', cfg('join_tiers', [])), true)) {
            fail('Choose one of the joining deposit options.');
        }
    } elseif ($purpose === 'topup') {
        if (!$joined) {
            fail('Join first with a joining deposit.');
        }
        if (!in_array($amount, array_map('intval', cfg('topup_tiers', [])), true)) {
            fail('Choose one of the top up amounts.');
        }
    } else {
        fail('Unknown payment type.');
    }

    $pay = create_payment($u, $purpose, $amount);
    try {
        $url = payment_checkout_url($u, $pay, $purpose);
    } catch (Throwable $e) {
        error_log('Checkout error: ' . $e->getMessage());
        db()->prepare("UPDATE payments SET status = 'failed' WHERE tx_ref = ?")->execute([$pay['tx_ref']]);
        fail('We could not start the payment. Try again in a moment.', 502);
    }
    ok(['checkout_url' => $url, 'tx_ref' => $pay['tx_ref']]);
}

/** Demo checkout page (simulated). */
function page_demo_pay(): void
{
    if (provider() !== 'demo') {
        http_response_code(404);
        echo 'Not found';
        return;
    }
    $u = current_user();
    $tx = (string) ($_GET['tx'] ?? '');
    $pay = $tx !== '' ? find_payment($tx) : null;
    if (!$u || !$pay || (int) $pay['user_id'] !== (int) $u['id']) {
        http_response_code(403);
        echo 'This checkout belongs to a different account. Log in again.';
        return;
    }
    send_security_headers();
    header('Cache-Control: no-store');
    $pageTitle = 'Demo checkout';
    require ROOT . '/src/templates/demo_pay.php';
}

function page_demo_confirm(): void
{
    if (provider() !== 'demo' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(404);
        return;
    }
    require_csrf();
    $u = current_user();
    $tx = (string) ($_POST['tx'] ?? '');
    $pay = $tx !== '' ? find_payment($tx) : null;
    if (!$u || !$pay || (int) $pay['user_id'] !== (int) $u['id']) {
        http_response_code(403);
        echo 'This checkout belongs to a different account.';
        return;
    }
    if (isset($_POST['cancel'])) {
        db()->prepare("UPDATE payments SET status = 'failed' WHERE tx_ref = ? AND status = 'pending'")->execute([$tx]);
        $_SESSION['flash'] = ['type' => 'info', 'text' => 'Payment cancelled. Nothing was charged.'];
        header('Location: ' . base_path() . '/app#' . ($pay['purpose'] === 'join' ? 'join' : 'wallet'));
        return;
    }
    $r = complete_payment($tx);
    $_SESSION['flash'] = ['type' => 'ok', 'text' => flash_text((string) $pay['purpose']), 'joined' => $pay['purpose'] === 'join'];
    header('Location: ' . base_path() . '/app#' . ($pay['purpose'] === 'join' ? 'deck' : 'wallet'));
}

function flash_text(string $purpose): string
{
    return $purpose === 'join' ? 'You are in. Your wallet is ready.' : 'Funds added to your wallet.';
}

/** Where Chapa sends the person back to. We verify with Chapa before crediting anything. */
function page_pay_return(): void
{
    $u = current_user();
    $tx = (string) ($_GET['tx'] ?? '');
    $pay = $tx !== '' ? find_payment($tx) : null;
    $target = base_path() . '/app#wallet';
    if ($pay) {
        $target = base_path() . '/app#' . ($pay['purpose'] === 'join' ? 'deck' : 'wallet');
        if (payment_confirmed_by_provider($pay)) {
            complete_payment($tx);
            $_SESSION['flash'] = ['type' => 'ok', 'text' => flash_text((string) $pay['purpose']), 'joined' => $pay['purpose'] === 'join'];
        } elseif ($pay['status'] === 'success') {
            $_SESSION['flash'] = ['type' => 'ok', 'text' => flash_text((string) $pay['purpose']), 'joined' => $pay['purpose'] === 'join'];
        } else {
            $_SESSION['flash'] = ['type' => 'info', 'text' => 'We have not received confirmation yet. Your balance updates as soon as the payment clears.'];
        }
    }
    header('Location: ' . $target);
}

/** Server-to-server notification from Chapa. */
function api_webhook_chapa(): void
{
    if (provider() !== 'chapa') {
        fail('Not enabled.', 404);
    }
    $raw = file_get_contents('php://input') ?: '';
    $secret = (string) (cfg('chapa')['webhook_secret'] ?? '');
    if ($secret !== '') {
        $sig = $_SERVER['HTTP_X_CHAPA_SIGNATURE'] ?? ($_SERVER['HTTP_CHAPA_SIGNATURE'] ?? '');
        $calc = hash_hmac('sha256', $raw, $secret);
        if (!is_string($sig) || $sig === '' || !hash_equals($calc, $sig)) {
            fail('Bad signature.', 401);
        }
    }
    $j = json_decode($raw, true);
    $tx = is_array($j) ? (string) ($j['tx_ref'] ?? ($j['trx_ref'] ?? '')) : '';
    $pay = $tx !== '' ? find_payment($tx) : null;
    if (!$pay) {
        ok(); // nothing to do; do not leak which references exist
    }
    // Never trust the webhook body alone: confirm with Chapa directly.
    if (payment_confirmed_by_provider($pay)) {
        complete_payment($tx);
    }
    ok();
}
