<?php
declare(strict_types=1);

/** Bill families shown as filters. Each family lists the specific types a poster can pick. */
const CATEGORY_GROUPS = [
    'Health'          => ['Medical', 'Medication', 'Dental'],
    'Utilities'       => ['Electricity', 'Water', 'Gas', 'Internet', 'Phone'],
    'Housing'         => ['Rent', 'Repairs'],
    'Transport'       => ['Car', 'Transport'],
    'Family & school' => ['Childcare', 'School fees'],
    'Personal'        => ['Food', 'Clothing', 'Loan', 'Other'],
];

function all_categories(): array
{
    return array_merge(...array_values(CATEGORY_GROUPS));
}

function category_group(string $category): string
{
    foreach (CATEGORY_GROUPS as $group => $list) {
        if (in_array($category, $list, true)) {
            return $group;
        }
    }
    return 'Personal';
}

/** Reads ?group= or body group. Returns null for "all", or the list of types in that family. */
function requested_group_categories(string $group): ?array
{
    if ($group === '') {
        return null;
    }
    if (!isset(CATEGORY_GROUPS[$group])) {
        fail('Unknown category.');
    }
    return CATEGORY_GROUPS[$group];
}

function in_clause(array $values): string
{
    return implode(',', array_fill(0, count($values), '?'));
}

function bill_public(array $r): array
{
    $items = $r['items_json'] ? json_decode($r['items_json'], true) : null;
    return [
        'id'        => (int) $r['id'],
        'biller'    => $r['biller'],
        'category'  => $r['category'],
        'group'     => category_group((string) $r['category']),
        'amount'    => (int) $r['amount_cents'],
        'fee'       => service_fee((int) $r['amount_cents']),
        'due'       => $r['due_date'],
        'story'     => $r['story'],
        'name'      => $r['first_name'],
        'items'     => is_array($items) ? $items : [['Amount due', (int) $r['amount_cents']]],
        'image'     => $r['image'] ? true : false,
        'sample'    => (bool) $r['is_sample'],
    ];
}

/* ---------- Billionaire ---------- */

function require_member(): array
{
    $u = require_user('billionaire');
    if ($u['joined_at'] === null) {
        fail('Join with a joining deposit first.', 403, ['needs_join' => true]);
    }
    return $u;
}

function api_deck(): void
{
    $u = require_member();
    $uid = (int) $u['id'];
    $cats = requested_group_categories(str_field($_GET, 'group', 30));

    $sql = "SELECT * FROM bills WHERE status = 'open' AND id NOT IN (SELECT bill_id FROM swipes WHERE user_id = ?)";
    $params = [$uid];
    if ($cats) {
        $sql .= ' AND category IN (' . in_clause($cats) . ')';
        $params = array_merge($params, $cats);
    }
    $st = db()->prepare($sql . ' ORDER BY due_date ASC, id ASC LIMIT 30');
    $st->execute($params);
    $bills = array_map('bill_public', $st->fetchAll());

    // How many unseen bills each family has, for the filter chips
    $cs = db()->prepare("SELECT category, COUNT(*) AS n FROM bills WHERE status = 'open' AND id NOT IN (SELECT bill_id FROM swipes WHERE user_id = ?) GROUP BY category");
    $cs->execute([$uid]);
    $counts = array_fill_keys(array_keys(CATEGORY_GROUPS), 0);
    foreach ($cs->fetchAll() as $row) {
        $counts[category_group((string) $row['category'])] += (int) $row['n'];
    }

    $sk = "SELECT COUNT(*) FROM swipes s JOIN bills b ON b.id = s.bill_id WHERE s.user_id = ? AND s.action = 'pass' AND b.status = 'open'";
    $skParams = [$uid];
    if ($cats) {
        $sk .= ' AND b.category IN (' . in_clause($cats) . ')';
        $skParams = array_merge($skParams, $cats);
    }
    $skipped = db()->prepare($sk);
    $skipped->execute($skParams);

    ok(['bills' => $bills, 'counts' => $counts, 'skipped' => (int) $skipped->fetchColumn(), 'balance' => balance_cents($uid)]);
}

function api_deck_reset(): void
{
    $u = require_member();
    $cats = requested_group_categories(str_field(body(), 'group', 30));
    $sql = "DELETE FROM swipes WHERE user_id = ? AND action = 'pass'";
    $params = [$u['id']];
    if ($cats) {
        $sql .= ' AND bill_id IN (SELECT id FROM bills WHERE category IN (' . in_clause($cats) . '))';
        $params = array_merge($params, $cats);
    }
    db()->prepare($sql)->execute($params);
    ok();
}

function api_pass(int $billId): void
{
    $u = require_member();
    $st = db()->prepare("SELECT id FROM bills WHERE id = ? AND status = 'open'");
    $st->execute([$billId]);
    if (!$st->fetchColumn()) {
        fail('That bill is no longer available.', 409);
    }
    db()->prepare(sql_insert_ignore() . " INTO swipes (user_id,bill_id,action,created_at) VALUES (?,?, 'pass', ?)")->execute([$u['id'], $billId, now()]);
    ok();
}

function api_pay(int $billId): void
{
    $u = require_member();
    $uid = (int) $u['id'];
    $pdo = db();
    db_begin();
    try {
        // Lock this member's row first, so two taps at once cannot both spend the same balance.
        $lock = $pdo->prepare('SELECT id FROM users WHERE id = ?' . sql_lock());
        $lock->execute([$uid]);
        $lock->fetchAll();
        $st = $pdo->prepare("SELECT * FROM bills WHERE id = ? AND status = 'open'" . sql_lock());
        $st->execute([$billId]);
        $bill = $st->fetch();
        if (!$bill) {
            $pdo->exec('ROLLBACK');
            fail('Someone else just paid that bill, or it was removed.', 409);
        }
        $done = $pdo->prepare("SELECT action FROM swipes WHERE user_id = ? AND bill_id = ?");
        $done->execute([$uid, $billId]);
        if ($done->fetchColumn() === 'pay') {
            $pdo->exec('ROLLBACK');
            fail('You already paid this bill.', 409);
        }
        $sample = (bool) $bill['is_sample'];
        if ($sample && provider() !== 'demo') {
            $pdo->exec('ROLLBACK');
            fail('Sample bills can only be paid in demo mode.', 403);
        }
        $amount = (int) $bill['amount_cents'];
        $fee = service_fee($amount);
        $need = $amount + $fee;
        $bal = balance_cents($uid);
        if ($bal < $need) {
            $pdo->exec('ROLLBACK');
            fail('Your wallet is short. Add funds to pay this bill.', 402, ['short' => $need - $bal]);
        }
        $ref = make_ref();
        ledger_add($uid, 'bill_payment', -$amount, $ref, 'Paid ' . $bill['biller'] . ' for ' . $bill['first_name'], $billId);
        ledger_add($uid, 'service_fee', -$fee, $ref, 'Service fee', $billId);
        $pdo->prepare("REPLACE INTO swipes (user_id,bill_id,action,ref,amount_cents,fee_cents,created_at) VALUES (?,?, 'pay', ?,?,?,?)")
            ->execute([$uid, $billId, $ref, $amount, $fee, now()]);
        if (!$sample) {
            $pdo->prepare("UPDATE bills SET status = 'paid', paid_by = ?, paid_ref = ?, paid_at = ?, fee_cents = ? WHERE id = ?")
                ->execute([$uid, $ref, now(), $fee, $billId]);
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $x) {}
        error_log('Pay error: ' . $e->getMessage());
        fail('Something went wrong. You were not charged. Try again.', 500);
    }
    ok(['ref' => $ref, 'amount' => $amount, 'fee' => $fee, 'balance' => balance_cents($uid)]);
}

function api_wallet(): void
{
    $u = require_user('billionaire');
    $st = db()->prepare('SELECT kind,amount_cents,ref,label,created_at FROM ledger WHERE user_id = ? ORDER BY id DESC LIMIT 60');
    $st->execute([$u['id']]);
    ok(['balance' => balance_cents((int) $u['id']), 'entries' => $st->fetchAll()]);
}

function api_receipts(): void
{
    $u = require_member();
    $st = db()->prepare("SELECT s.ref, s.amount_cents, s.fee_cents, s.created_at, b.id AS bill_id, b.biller, b.first_name, b.thanks, b.status, b.is_sample
        FROM swipes s JOIN bills b ON b.id = s.bill_id WHERE s.user_id = ? AND s.action = 'pay' ORDER BY s.created_at DESC, s.bill_id DESC LIMIT 100");
    $st->execute([$u['id']]);
    $rows = $st->fetchAll();
    $total = 0;
    foreach ($rows as $r) {
        $total += (int) $r['amount_cents'];
    }
    ok(['receipts' => $rows, 'total' => $total]);
}

/* ---------- Poster ---------- */

function save_bill_image(array $file): ?string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
        fail('The photo could not be uploaded. Try a smaller image.');
    }
    if (($file['size'] ?? 0) > 6 * 1024 * 1024) {
        fail('That photo is over 6 MB. Try a smaller one.');
    }
    $info = @getimagesize($file['tmp_name']);
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        fail('Upload a JPG, PNG or WebP photo.');
    }
    $dir = (string) cfg('upload_dir');
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $name = bin2hex(random_bytes(14)) . '.jpg';
    $dest = $dir . '/' . $name;

    if (function_exists('imagecreatefromstring')) {
        // Re-encode: strips location data (EXIF) and anything hidden inside the file.
        $src = @imagecreatefromstring((string) file_get_contents($file['tmp_name']));
        if ($src === false) {
            fail('That photo could not be read.');
        }
        $w = imagesx($src);
        $hgt = imagesy($src);
        $max = 1600;
        if ($w > $max || $hgt > $max) {
            $scale = $max / max($w, $hgt);
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($hgt * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $hgt);
            imagedestroy($src);
            $src = $dst;
        } else {
            $flat = imagecreatetruecolor($w, $hgt);
            imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $src, 0, 0, 0, 0, $w, $hgt);
            imagedestroy($src);
            $src = $flat;
        }
        imagejpeg($src, $dest, 82);
        imagedestroy($src);
    } elseif (!move_uploaded_file($file['tmp_name'], $dest)) {
        fail('The photo could not be saved.', 500);
    }
    return $name;
}

function api_bill_create(): void
{
    $u = require_user('poster');
    $b = body();

    $recent = db()->prepare("SELECT COUNT(*) FROM bills WHERE user_id = ? AND created_at > ?");
    $recent->execute([$u['id'], gmdate('Y-m-d H:i:s', time() - 86400)]);
    if ((int) $recent->fetchColumn() >= 10) {
        fail('You can post up to 10 bills a day. Try again tomorrow.', 429);
    }

    $biller = str_field($b, 'biller', 60);
    $category = str_field($b, 'category', 20);
    $story = str_field($b, 'story', 160);
    $first = str_field($b, 'first_name', 20);
    $account = str_field($b, 'biller_account', 80);
    $amountCents = (int) round(((float) str_replace(',', '', (string) ($b['amount'] ?? '0'))) * 100);
    $dueDays = max(0, min(90, (int) ($b['due_days'] ?? 7)));

    if ($biller === '') {
        fail('Add who the bill is from.');
    }
    if (!in_array($category, all_categories(), true)) {
        $category = 'Other';
    }
    if ($amountCents < 100) {
        fail('Enter an amount of at least 1.00.');
    }
    if ($amountCents > (int) cfg('max_bill_cents', 500000)) {
        fail('That amount is above the limit for one bill.');
    }
    if ($first === '') {
        $first = explode(' ', $u['name'])[0];
    }

    $image = save_bill_image($_FILES['image'] ?? ['error' => UPLOAD_ERR_NO_FILE]);
    $status = cfg('auto_approve', true) ? 'open' : 'pending';

    $st = db()->prepare('INSERT INTO bills (user_id,biller,category,amount_cents,due_date,story,first_name,image,biller_account,status,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$u['id'], $biller, $category, $amountCents, gmdate('Y-m-d', time() + 86400 * $dueDays), $story, $first, $image, $account !== '' ? $account : null, $status, now()]);
    ok(['id' => (int) db()->lastInsertId(), 'status' => $status]);
}

function api_bills_mine(): void
{
    $u = require_user('poster');
    $st = db()->prepare("SELECT b.*, p.name AS payer FROM bills b LEFT JOIN users p ON p.id = b.paid_by WHERE b.user_id = ? ORDER BY b.id DESC LIMIT 100");
    $st->execute([$u['id']]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[] = [
            'id'      => (int) $r['id'],
            'biller'  => $r['biller'],
            'amount'  => (int) $r['amount_cents'],
            'due'     => $r['due_date'],
            'status'  => $r['status'],
            'payer'   => $r['status'] === 'paid' || $r['status'] === 'settled' ? ($r['payer'] ?: 'A billionaire') : null,
            'ref'     => $r['paid_ref'],
            'paidAt'  => $r['paid_at'],
            'thanks'  => $r['thanks'],
            'reason'  => $r['reject_reason'],
            'image'   => $r['image'] ? true : false,
        ];
    }
    ok(['bills' => $out]);
}

function api_bill_thanks(int $billId): void
{
    $u = require_user('poster');
    $note = str_field(body(), 'note', 140);
    if ($note === '') {
        fail('Write a short thank you note.');
    }
    $st = db()->prepare("UPDATE bills SET thanks = ? WHERE id = ? AND user_id = ? AND status IN ('paid','settled')");
    $st->execute([$note, $billId, $u['id']]);
    if ($st->rowCount() === 0) {
        fail('You can thank someone once the bill is paid.', 409);
    }
    ok();
}

/* ---------- Images ---------- */

function route_media(int $billId): void
{
    $u = current_user();
    if (!$u) {
        http_response_code(401);
        return;
    }
    $st = db()->prepare('SELECT user_id, image, status FROM bills WHERE id = ?');
    $st->execute([$billId]);
    $bill = $st->fetch();
    if (!$bill || !$bill['image']) {
        http_response_code(404);
        return;
    }
    $allowed = $u['role'] === 'admin'
        || (int) $bill['user_id'] === (int) $u['id']
        || ($u['role'] === 'billionaire' && $u['joined_at'] !== null && in_array($bill['status'], ['open', 'paid', 'settled'], true));
    if (!$allowed) {
        http_response_code(403);
        return;
    }
    $path = rtrim((string) cfg('upload_dir'), '/') . '/' . basename((string) $bill['image']);
    if (!is_file($path)) {
        http_response_code(404);
        return;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
}

/* ---------- Admin ---------- */

function api_admin_overview(): void
{
    require_user('admin');
    $pdo = db();
    $pending = $pdo->query("SELECT b.*, u.name AS poster, u.email AS poster_email FROM bills b JOIN users u ON u.id = b.user_id WHERE b.status = 'pending' ORDER BY b.id ASC")->fetchAll();
    $payouts = $pdo->query("SELECT b.*, u.name AS poster, p.name AS payer FROM bills b JOIN users u ON u.id = b.user_id LEFT JOIN users p ON p.id = b.paid_by WHERE b.status = 'paid' AND b.is_sample = 0 ORDER BY b.paid_at ASC")->fetchAll();
    $stats = [
        'users'      => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role IN ('poster','billionaire')")->fetchColumn(),
        'members'    => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'billionaire' AND joined_at IS NOT NULL")->fetchColumn(),
        'deposits'   => (int) $pdo->query("SELECT COALESCE(SUM(amount_cents),0) FROM ledger WHERE kind = 'deposit'")->fetchColumn(),
        'fees'       => (int) $pdo->query("SELECT COALESCE(-SUM(amount_cents),0) FROM ledger WHERE kind IN ('membership_fee','service_fee')")->fetchColumn(),
        'paidBills'  => (int) $pdo->query("SELECT COUNT(*) FROM bills WHERE status IN ('paid','settled') AND is_sample = 0")->fetchColumn(),
        'owed'       => (int) $pdo->query("SELECT COALESCE(SUM(amount_cents),0) FROM bills WHERE status = 'paid' AND is_sample = 0")->fetchColumn(),
    ];
    $map = function ($r) {
        return [
            'id' => (int) $r['id'], 'biller' => $r['biller'], 'category' => $r['category'], 'amount' => (int) $r['amount_cents'],
            'due' => $r['due_date'], 'story' => $r['story'], 'name' => $r['first_name'], 'poster' => $r['poster'] ?? '',
            'posterEmail' => $r['poster_email'] ?? '', 'account' => $r['biller_account'], 'image' => $r['image'] ? true : false,
            'payer' => $r['payer'] ?? null, 'ref' => $r['paid_ref'], 'paidAt' => $r['paid_at'],
        ];
    };
    ok(['stats' => $stats, 'pending' => array_map($map, $pending), 'payouts' => array_map($map, $payouts), 'provider' => provider()]);
}

function api_admin_review(int $billId, string $action): void
{
    require_user('admin');
    if ($action === 'approve') {
        $st = db()->prepare("UPDATE bills SET status = 'open', reject_reason = NULL WHERE id = ? AND status = 'pending'");
        $st->execute([$billId]);
    } else {
        $reason = str_field(body(), 'reason', 120);
        $st = db()->prepare("UPDATE bills SET status = 'rejected', reject_reason = ? WHERE id = ? AND status = 'pending'");
        $st->execute([$reason !== '' ? $reason : 'This bill could not be verified.', $billId]);
    }
    if ($st->rowCount() === 0) {
        fail('That bill is not waiting for review.', 409);
    }
    ok();
}

function api_admin_settle(int $billId): void
{
    require_user('admin');
    $ref = str_field(body(), 'reference', 80);
    if ($ref === '') {
        fail('Enter the reference from your payment to the biller.');
    }
    $st = db()->prepare("UPDATE bills SET status = 'settled', settled_at = ?, settle_ref = ? WHERE id = ? AND status = 'paid'");
    $st->execute([now(), $ref, $billId]);
    if ($st->rowCount() === 0) {
        fail('That bill is not waiting for a payout.', 409);
    }
    ok();
}
