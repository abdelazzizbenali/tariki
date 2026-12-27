<?php
declare(strict_types=1);

// CLI-only first-run setup. Do not expose this script through the web server.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$email = strtolower(trim((string)($argv[1] ?? (getenv('TARIQI_BOOTSTRAP_EMAIL') ?: ''))));
$password = getenv('TARIQI_BOOTSTRAP_PASSWORD') ?: ($argv[2] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !is_string($password) || strlen($password) < 8 || strlen($password) > 72) {
    fwrite(STDERR, "Usage: TARIQI_BOOTSTRAP_PASSWORD='a-strong-password' php scripts/bootstrap-admin.php admin@example.com\n");
    exit(2);
}

try {
    $db = new PDO(
        'mysql:host=' . (getenv('TARIQI_DB_HOST') ?: 'localhost') .
        ';port=' . (getenv('TARIQI_DB_PORT') ?: '3306') .
        ';dbname=' . (getenv('TARIQI_DB_NAME') ?: 'transit_db') . ';charset=utf8mb4',
        getenv('TARIQI_DB_USER') ?: 'root',
        getenv('TARIQI_DB_PASS') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $reserved = $db->prepare('SELECT email FROM customers WHERE email=? UNION SELECT email FROM agencies WHERE email=? LIMIT 1');
    $reserved->execute([$email, $email]);
    if ($reserved->fetchColumn()) {
        throw new RuntimeException('The email belongs to a customer or agency account.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($hash === false) {
        throw new RuntimeException('Could not hash the supplied password.');
    }

    $db->beginTransaction();
    $q = $db->prepare('SELECT staff_id,email,role FROM staff_accounts WHERE email=? FOR UPDATE');
    $q->execute([$email]);
    $account = $q->fetch();
    if ($account && $account['role'] !== 'admin') {
        throw new RuntimeException('The email belongs to a non-administrator staff account.');
    }

    // The SQL fixtures contain a passwordless placeholder administrator. Reuse
    // it for the first real administrator instead of leaving two admin rows.
    if (!$account) {
        $q = $db->prepare("SELECT staff_id,email FROM staff_accounts WHERE staff_id='admin' AND email='admin@example.invalid' AND password_hash IS NULL FOR UPDATE");
        $q->execute();
        $account = $q->fetch();
    }

    if ($account) {
        $db->prepare('UPDATE staff_accounts SET email=?,name=?,role=?,city=NULL,password_hash=?,recovery_hash=NULL,recovery_salt=NULL,active=TRUE WHERE staff_id=?')
            ->execute([$email, 'مدير المنصة', 'admin', $hash, (string)$account['staff_id']]);
        api_revoke_tokens_if_available($db, (string)$account['staff_id']);
    } else {
        $id = 'admin-' . bin2hex(random_bytes(8));
        $db->prepare('INSERT INTO staff_accounts(staff_id,email,name,role,city,password_hash,active) VALUES(?,?,?,?,NULL,?,TRUE)')
            ->execute([$id, $email, 'مدير المنصة', 'admin', $hash]);
    }
    $db->commit();
    echo "Administrator ready for {$email}. Keep the password in a password manager; it is not written to a file.\n";
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'Setup failed: ' . $e->getMessage() . "\n");
    exit(1);
}

// Keep the CLI script independent of the web bootstrap (which starts a session).
function api_revoke_tokens_if_available(PDO $db, string $staffId): void
{
    try {
        $db->prepare('UPDATE account_activation_tokens SET used_at=NOW() WHERE account_type=? AND account_id=? AND used_at IS NULL')
            ->execute(['staff', $staffId]);
    } catch (PDOException $e) {
        // An older installation may not have the security table yet.
    }
}
