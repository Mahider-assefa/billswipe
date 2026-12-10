<?php
declare(strict_types=1);

function current_user(): ?array
{
    static $loaded = false, $user = null;
    if ($loaded) {
        return $user;
    }
    $loaded = true;
    $id = (int) ($_SESSION['uid'] ?? 0);
    if ($id > 0) {
        $st = db()->prepare('SELECT id, role, name, email, joined_at, created_at FROM users WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        $user = $row ?: null;
    }
    return $user;
}

function require_user(?string $role = null): array
{
    $u = current_user();
    if (!$u) {
        fail('Log in to continue.', 401);
    }
    if ($role !== null && $u['role'] !== $role) {
        fail('This page is for a different kind of account.', 403);
    }
    return $u;
}

function login_user(int $id): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $id;
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
}

function public_user(?array $u): ?array
{
    if (!$u) {
        return null;
    }
    return [
        'id'     => (int) $u['id'],
        'role'   => $u['role'],
        'name'   => $u['name'],
        'email'  => $u['email'],
        'joined' => $u['joined_at'] !== null,
    ];
}

function too_many_attempts(string $email): bool
{
    $since = gmdate('Y-m-d H:i:s', time() - 900);
    $st = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE created_at > ? AND (ip = ? OR email = ?)');
    $st->execute([$since, client_ip(), strtolower($email)]);
    return (int) $st->fetchColumn() >= 10;
}

function record_failed_attempt(string $email): void
{
    $st = db()->prepare('INSERT INTO login_attempts (ip,email,created_at) VALUES (?,?,?)');
    $st->execute([client_ip(), strtolower($email), now()]);
    db()->exec("DELETE FROM login_attempts WHERE created_at < '" . gmdate('Y-m-d H:i:s', time() - 86400) . "'");
}

function api_register(): void
{
    $b = body();
    $name = str_field($b, 'name', 60);
    $email = strtolower(str_field($b, 'email', 120));
    $pw = (string) ($b['password'] ?? '');
    $role = str_field($b, 'role', 20);

    if ($name === '') {
        fail('Enter your name.');
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail('Enter a valid email address.');
    }
    if (strlen($pw) < 8) {
        fail('Use a password with at least 8 characters.');
    }
    if (!in_array($role, ['poster', 'billionaire'], true)) {
        fail('Choose whether you have a bill or want to pay bills.');
    }
    if (too_many_attempts($email)) {
        fail('Too many attempts. Try again in a few minutes.', 429);
    }
    $st = db()->prepare('SELECT 1 FROM users WHERE email = ?');
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        record_failed_attempt($email);
        fail('That email already has an account. Log in instead.', 409);
    }
    $ins = db()->prepare('INSERT INTO users (role,name,email,password_hash,created_at) VALUES (?,?,?,?,?)');
    $ins->execute([$role, $name, $email, password_hash($pw, PASSWORD_DEFAULT), now()]);
    login_user((int) db()->lastInsertId());
    ok(me_payload());
}

function api_login(): void
{
    $b = body();
    $email = strtolower(str_field($b, 'email', 120));
    $pw = (string) ($b['password'] ?? '');
    if ($email === '' || $pw === '') {
        fail('Enter your email and password.');
    }
    if (too_many_attempts($email)) {
        fail('Too many attempts. Try again in a few minutes.', 429);
    }
    $st = db()->prepare('SELECT id, password_hash FROM users WHERE email = ?');
    $st->execute([$email]);
    $row = $st->fetch();
    if (!$row || !password_verify($pw, $row['password_hash'])) {
        record_failed_attempt($email);
        fail('Email or password is wrong.', 401);
    }
    login_user((int) $row['id']);
    ok(me_payload());
}

function api_logout(): void
{
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(24));
    ok(['csrf' => csrf_token()]);
}

function me_payload(): array
{
    $u = current_user();
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    $out = [
        'user'  => public_user($u),
        'csrf'  => csrf_token(),
        'flash' => $flash,
        'config' => [
            'currency'       => cfg('currency', 'USD'),
            'groups'         => CATEGORY_GROUPS,
            'membershipFee'  => (int) cfg('membership_fee_cents', 2500),
            'serviceRate'    => (float) cfg('service_rate', 0.025),
            'joinTiers'      => array_values(cfg('join_tiers', [])),
            'topupTiers'     => array_values(cfg('topup_tiers', [])),
            'maxBill'        => (int) cfg('max_bill_cents', 500000),
            'provider'       => provider(),
            'autoApprove'    => (bool) cfg('auto_approve', true),
        ],
    ];
    if ($u && $u['role'] === 'billionaire') {
        $out['balance'] = balance_cents((int) $u['id']);
    }
    return $out;
}
