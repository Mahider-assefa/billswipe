<?php
declare(strict_types=1);

function db_driver(): string
{
    $d = (string) (cfg('db', [])['driver'] ?? 'mysql');
    return $d === 'sqlite' ? 'sqlite' : 'mysql';
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    if (db_driver() === 'sqlite') {
        $path = (string) cfg('db_path');
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0750, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 8000');
    } else {
        $pdo = mysql_connect_or_create();
    }
    migrate($pdo);
    return $pdo;
}

function mysql_connect_or_create(): PDO
{
    $c = cfg('db', []);
    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        PDO::MYSQL_ATTR_FOUND_ROWS   => true, // rowCount() counts matched rows, like SQLite
    ];
    $charset = (string) ($c['charset'] ?? 'utf8mb4');
    $base = 'mysql:host=' . ($c['host'] ?? '127.0.0.1') . ';port=' . (int) ($c['port'] ?? 3306) . ';charset=' . $charset;
    $name = (string) ($c['name'] ?? 'billswipe');
    if (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        throw new RuntimeException('Database name in config.php may only contain letters, numbers and underscores.');
    }
    try {
        $pdo = new PDO($base . ';dbname=' . $name, (string) ($c['user'] ?? 'root'), (string) ($c['pass'] ?? ''), $opts);
    } catch (PDOException $e) {
        if ((int) $e->getCode() !== 1049) { // 1049 = unknown database
            throw $e;
        }
        // First run on XAMPP: create the database for the person.
        $root = new PDO($base, (string) ($c['user'] ?? 'root'), (string) ($c['pass'] ?? ''), $opts);
        $root->exec('CREATE DATABASE IF NOT EXISTS `' . $name . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo = new PDO($base . ';dbname=' . $name, (string) ($c['user'] ?? 'root'), (string) ($c['pass'] ?? ''), $opts);
    }
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

/* Small differences between MySQL and SQLite, kept in one place. */
function db_begin(): void
{
    db()->exec(db_driver() === 'mysql' ? 'START TRANSACTION' : 'BEGIN IMMEDIATE');
}
function sql_lock(): string
{
    return db_driver() === 'mysql' ? ' FOR UPDATE' : '';
}
function sql_insert_ignore(): string
{
    return db_driver() === 'mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
}

function migrate(PDO $pdo): void
{
    if (!schema_exists($pdo)) {
        create_schema($pdo);
    }
    ensure_admin($pdo);
    ensure_samples($pdo);
}

function schema_exists(PDO $pdo): bool
{
    if (db_driver() === 'sqlite') {
        return (int) $pdo->query('PRAGMA user_version')->fetchColumn() >= 1;
    }
    return (bool) $pdo->query("SHOW TABLES LIKE 'payments'")->fetchColumn();
}

function create_schema(PDO $pdo): void
{
    $mysql = db_driver() === 'mysql';
    $pk = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $bigpk = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $uint = $mysql ? 'INT UNSIGNED' : 'INTEGER';
    $dt = $mysql ? 'DATETIME' : 'TEXT';
    $date = $mysql ? 'DATE' : 'TEXT';
    $str = fn(int $n) => $mysql ? "VARCHAR($n)" : 'TEXT';
    $engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $nocase = $mysql ? '' : ' COLLATE NOCASE';

    $statements = [
        "CREATE TABLE IF NOT EXISTS users (
            id $pk,
            role {$str(20)} NOT NULL,
            name {$str(120)} NOT NULL,
            email {$str(190)} NOT NULL UNIQUE$nocase,
            password_hash {$str(255)} NOT NULL,
            joined_at $dt NULL,
            created_at $dt NOT NULL
        )$engine",
        "CREATE TABLE IF NOT EXISTS ledger (
            id $bigpk,
            user_id $uint NOT NULL,
            kind {$str(30)} NOT NULL,
            amount_cents BIGINT NOT NULL,
            ref {$str(80)} NOT NULL,
            bill_id $uint NULL,
            label {$str(200)} NOT NULL,
            created_at $dt NOT NULL" . ($mysql ? ",
            KEY ledger_user (user_id, id),
            CONSTRAINT fk_ledger_user FOREIGN KEY (user_id) REFERENCES users(id)" : '') . "
        )$engine",
        "CREATE TABLE IF NOT EXISTS bills (
            id $pk,
            user_id $uint NOT NULL,
            biller {$str(120)} NOT NULL,
            category {$str(30)} NOT NULL,
            amount_cents BIGINT NOT NULL,
            due_date $date NOT NULL,
            story {$str(500)} NOT NULL DEFAULT '',
            first_name {$str(60)} NOT NULL DEFAULT '',
            image {$str(80)} NULL,
            biller_account {$str(200)} NULL,
            items_json TEXT NULL,
            status {$str(20)} NOT NULL DEFAULT 'pending',
            is_sample TINYINT NOT NULL DEFAULT 0,
            paid_by $uint NULL,
            paid_ref {$str(80)} NULL,
            paid_at $dt NULL,
            fee_cents BIGINT NULL,
            settled_at $dt NULL,
            settle_ref {$str(200)} NULL,
            thanks {$str(300)} NULL,
            reject_reason {$str(300)} NULL,
            created_at $dt NOT NULL" . ($mysql ? ",
            KEY bills_status (status, due_date),
            KEY bills_user (user_id),
            CONSTRAINT fk_bills_user FOREIGN KEY (user_id) REFERENCES users(id)" : '') . "
        )$engine",
        "CREATE TABLE IF NOT EXISTS swipes (
            user_id $uint NOT NULL,
            bill_id $uint NOT NULL,
            action {$str(10)} NOT NULL,
            ref {$str(80)} NULL,
            amount_cents BIGINT NULL,
            fee_cents BIGINT NULL,
            created_at $dt NOT NULL,
            PRIMARY KEY (user_id, bill_id)" . ($mysql ? ",
            CONSTRAINT fk_swipes_user FOREIGN KEY (user_id) REFERENCES users(id),
            CONSTRAINT fk_swipes_bill FOREIGN KEY (bill_id) REFERENCES bills(id)" : '') . "
        )$engine",
        "CREATE TABLE IF NOT EXISTS payments (
            id $pk,
            tx_ref {$str(64)} NOT NULL UNIQUE,
            user_id $uint NOT NULL,
            purpose {$str(10)} NOT NULL,
            amount_cents BIGINT NOT NULL,
            currency {$str(8)} NOT NULL,
            provider {$str(20)} NOT NULL,
            status {$str(10)} NOT NULL DEFAULT 'pending',
            created_at $dt NOT NULL,
            completed_at $dt NULL" . ($mysql ? ",
            CONSTRAINT fk_pay_user FOREIGN KEY (user_id) REFERENCES users(id)" : '') . "
        )$engine",
        "CREATE TABLE IF NOT EXISTS login_attempts (
            id $pk,
            ip {$str(45)} NOT NULL,
            email {$str(190)} NOT NULL,
            created_at $dt NOT NULL" . ($mysql ? ",
            KEY attempts_lookup (ip, created_at),
            KEY attempts_email (email, created_at)" : '') . "
        )$engine",
    ];
    if (!$mysql) {
        $statements[] = 'CREATE INDEX IF NOT EXISTS ledger_user ON ledger(user_id, id)';
        $statements[] = 'CREATE INDEX IF NOT EXISTS bills_status ON bills(status, due_date)';
        $statements[] = 'CREATE INDEX IF NOT EXISTS attempts_lookup ON login_attempts(ip, created_at)';
    }
    foreach ($statements as $sql) {
        $pdo->exec($sql);
    }
    if (!$mysql) {
        $pdo->exec('PRAGMA user_version = 1');
    }
}

/** Creates the first admin from config.php once, as soon as a real password is set. */
function ensure_admin(PDO $pdo): void
{
    $pw = (string) cfg('admin_password', '');
    $email = strtolower((string) cfg('admin_email', ''));
    if ($pw === '' || $pw === 'change-me' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    if ((int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0) {
        return;
    }
    $st = $pdo->prepare(sql_insert_ignore() . ' INTO users (role,name,email,password_hash,created_at) VALUES (?,?,?,?,?)');
    $st->execute(['admin', 'Admin', $email, password_hash($pw, PASSWORD_DEFAULT), now()]);
}

function ensure_samples(PDO $pdo): void
{
    if (cfg('seed_demo', false) && (int) $pdo->query('SELECT COUNT(*) FROM bills')->fetchColumn() === 0) {
        seed_samples($pdo);
    }
}

function seed_samples(PDO $pdo): void
{
    $st = $pdo->prepare(sql_insert_ignore() . ' INTO users (role,name,email,password_hash,created_at) VALUES (?,?,?,?,?)');
    $st->execute(['poster', 'Sample bills', 'samples@billswipe.invalid', password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), now()]);
    $uid = (int) $pdo->query("SELECT id FROM users WHERE email = 'samples@billswipe.invalid'")->fetchColumn();

    $samples = [
        ['Dana', 'Northgrid Power', 'Electricity', 2, [['Usage, 612 kWh', 11840], ['Delivery', 1720], ['Late fee', 640]], 'Two kids, one broken AC and a rate hike. I just need the lights on through the week.', 'Thank you. I can sleep tonight.'],
        ['Marcus', 'Elm Court Apartments', 'Rent', 5, [['Rent shortfall', 38000], ['Late fee', 4500]], 'My hours got cut this month. My landlord is patient, but not this patient.', 'You have no idea what this does for my week.'],
        ['Priya', 'St. Anselm Clinic', 'Medical', 12, [['Urgent care visit', 64000], ['Lab work', 18500], ['Facility fee', 3500]], 'Went in for a sprained wrist. Left with a bill that looks like a phone number.', 'I cried a little. Thank you.'],
        ['Tomás', 'Ridgeline Auto', 'Car', 1, [['Brake pads and rotors', 21200], ['Labor', 12000], ['Shop supplies', 1800]], 'I need the car for night shift and they are holding it until I pay.', 'Back on the road tonight. Thank you.'],
        ['Joy', 'Kestrel Mobile', 'Phone', 4, [['Unlimited plan', 5500], ['Taxes and fees', 1025]], 'Every job interview calls this number. Please do not let it get cut off.', 'I got the interview call. Thank you.'],
        ['Ben', 'Paws & Claws Vet', 'Medical', 9, [['Dental cleaning', 21000], ['Medication', 6500]], 'My dog Biscuit ate a sock. Biscuit is fine. My bank account is not.', 'Biscuit says thank you. He is sorry about the sock.'],
        ['Amara', 'Brightpath Servicing', 'Loan', 6, [['Monthly payment', 31000]], 'Seven years in and I have paid more than I borrowed. One month off would feel like a holiday.', 'A month off. I can hardly believe it.'],
        ['Leo', 'Fiberly Internet', 'Internet', 3, [['Gigabit plan', 5999]], 'I work from home. No internet means no paycheck, which means no internet.', 'Back online. Thank you.'],
        ['Sofia', 'Little Oaks Daycare', 'Childcare', 7, [['Weekly tuition', 42000], ['Late pickup fees', 3500]], 'Traffic was bad twice. The daycare kept count.', 'The kids and I thank you.'],
        ['Hank', 'Clearwater Utility', 'Water', 10, [['Water', 3150], ['Sewer', 2280]], 'Retired, fixed income. The pipes and the budget disagree.', 'God bless you.'],
    ];
    $ins = $pdo->prepare('INSERT INTO bills (user_id,biller,category,amount_cents,due_date,story,first_name,items_json,status,is_sample,thanks,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($samples as $s) {
        $total = array_sum(array_map(fn($i) => $i[1], $s[4]));
        $ins->execute([$uid, $s[1], $s[2], $total, gmdate('Y-m-d', time() + 86400 * $s[3]), $s[5], $s[0], json_encode($s[4]), 'open', 1, $s[6], now()]);
    }
}

function balance_cents(int $userId): int
{
    $st = db()->prepare('SELECT COALESCE(SUM(amount_cents),0) FROM ledger WHERE user_id = ?');
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

function ledger_add(int $userId, string $kind, int $cents, string $ref, string $label, ?int $billId = null): void
{
    $st = db()->prepare('INSERT INTO ledger (user_id,kind,amount_cents,ref,bill_id,label,created_at) VALUES (?,?,?,?,?,?,?)');
    $st->execute([$userId, $kind, $cents, $ref, $billId, $label, now()]);
}
