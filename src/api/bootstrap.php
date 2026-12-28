<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';

/*
 * Shared HTTP, database, session and account-token helpers.
 * Keep this file server-side only; it is never included by browser JavaScript.
 */
date_default_timezone_set('Africa/Algiers');

if (session_status() === PHP_SESSION_NONE) {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

// Release the per-session file lock after a request has finished all session
// reads/writes. Callers must not modify $_SESSION after releasing the lock.
function api_release_session_lock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function api_out(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function api_error(int $status, string $message, string $code = 'error'): void
{
    api_out($status, ['ok' => false, 'message' => $message, 'code' => $code]);
}

function api_db(): PDO
{
    static $db = null;
    if ($db instanceof PDO) {
        return $db;
    }

    try {
        $db = tariki_db_connect();
    } catch (Throwable $e) {
        error_log('Tariqi database connection failed: ' . $e->getMessage());
        api_error(500, 'تعذر الاتصال بقاعدة البيانات. راجع إعدادات الخادم.');
    }
    return $db;
}

function api_input(): array
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        api_error(405, 'الطريقة غير مدعومة.');
    }
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (stripos($contentType, 'application/json') === false) {
        api_error(415, 'يجب إرسال البيانات بتنسيق JSON.');
    }
    $raw = file_get_contents('php://input');
    $body = json_decode($raw === false ? '' : $raw, true);
    if (!is_array($body)) {
        api_error(400, 'البيانات المرسلة غير صالحة.');
    }
    return $body;
}

function api_email(mixed $value): string
{
    return strtolower(trim((string)$value));
}

function api_valid_password(mixed $password): bool
{
    // PASSWORD_DEFAULT currently uses bcrypt; avoid silent truncation at 72 bytes.
    return is_string($password) && strlen($password) >= 8 && strlen($password) <= 72;
}

function api_password_hash(string $password): string
{
    return password_hash($password, PASSWORD_DEFAULT);
}

function api_fingerprint(?string $passwordHash): string
{
    // A server-side revision fingerprint revokes other sessions after a password change.
    return hash('sha256', (string)$passwordHash);
}

function api_clear_customer_session(): void
{
    unset($_SESSION['customer_id'], $_SESSION['customer_password_fingerprint']);
}

function api_clear_agency_session(): void
{
    unset($_SESSION['agency_id'], $_SESSION['agency_password_fingerprint']);
}

function api_clear_staff_session(): void
{
    unset($_SESSION['staff_id'], $_SESSION['staff_password_fingerprint']);
}

function api_set_customer_session(array $customer): void
{
    session_regenerate_id(true);
    api_clear_agency_session();
    api_clear_staff_session();
    $_SESSION['customer_id'] = (int)$customer['customer_id'];
    $_SESSION['customer_password_fingerprint'] = api_fingerprint($customer['password_hash'] ?? null);
}

function api_set_agency_session(array $agency): void
{
    session_regenerate_id(true);
    api_clear_customer_session();
    api_clear_staff_session();
    $_SESSION['agency_id'] = (string)$agency['agency_id'];
    $_SESSION['agency_password_fingerprint'] = api_fingerprint($agency['password_hash'] ?? null);
}

function api_set_staff_session(array $staff): void
{
    session_regenerate_id(true);
    api_clear_customer_session();
    api_clear_agency_session();
    $_SESSION['staff_id'] = (string)$staff['staff_id'];
    $_SESSION['staff_password_fingerprint'] = api_fingerprint($staff['password_hash'] ?? null);
}

function api_public_user(PDO $db, array $customer): array
{
    if (array_key_exists('wilaya', $customer)) {
        $wilaya = (string)($customer['wilaya'] ?? '');
    } else {
        $q = api_prepare($db, 'SELECT city FROM customer_addresses WHERE customer_id=? AND is_default=TRUE LIMIT 1');
        $q->execute([(int)$customer['customer_id']]);
        $wilaya = (string)($q->fetchColumn() ?: '');
    }
    return [
        'name' => trim((string)($customer['first_name'] ?? '') . ' ' . (string)($customer['last_name'] ?? '')),
        'email' => (string)$customer['email'],
        'phone' => (string)($customer['phone'] ?? ''),
        'wilaya' => $wilaya,
    ];
}

function api_public_agency(array $agency): array
{
    return [
        'agencyId' => (string)$agency['agency_id'],
        'name' => (string)$agency['name'],
        'email' => (string)$agency['email'],
        'type' => (string)$agency['transport_type'],
        'status' => (string)$agency['status'],
    ];
}

function api_public_staff(array $staff): array
{
    return [
        'email' => (string)$staff['email'],
        'name' => (string)$staff['name'],
        'role' => (string)$staff['role'],
        'city' => $staff['city'] === null ? null : (string)$staff['city'],
    ];
}

function api_require_customer(PDO $db): array
{
    if (empty($_SESSION['customer_id'])) {
        api_error(401, 'سجّل الدخول أولاً.');
    }
    $q = api_prepare($db,
        'SELECT c.*, (SELECT city FROM customer_addresses ' .
        'WHERE customer_id=c.customer_id AND is_default=TRUE LIMIT 1) AS wilaya ' .
        'FROM customers c WHERE c.customer_id=? LIMIT 1'
    );
    $q->execute([(int)$_SESSION['customer_id']]);
    $customer = $q->fetch();
    $fingerprint = $_SESSION['customer_password_fingerprint'] ?? '';
    if (
        !$customer ||
        ($customer['status'] ?? '') !== 'active' ||
        !is_string($fingerprint) ||
        $fingerprint === '' ||
        !hash_equals($fingerprint, api_fingerprint($customer['password_hash'] ?? null))
    ) {
        api_clear_customer_session();
        api_error(401, 'انتهت الجلسة أو تم إيقاف الحساب. سجّل الدخول من جديد.');
    }
    return $customer;
}

function api_optional_customer(PDO $db): ?array
{
    if (empty($_SESSION['customer_id'])) {
        return null;
    }
    $q = api_prepare($db,
        'SELECT c.*, (SELECT city FROM customer_addresses ' .
        'WHERE customer_id=c.customer_id AND is_default=TRUE LIMIT 1) AS wilaya ' .
        'FROM customers c WHERE c.customer_id=? LIMIT 1'
    );
    $q->execute([(int)$_SESSION['customer_id']]);
    $customer = $q->fetch();
    $fingerprint = $_SESSION['customer_password_fingerprint'] ?? '';
    if (
        !$customer ||
        ($customer['status'] ?? '') !== 'active' ||
        !is_string($fingerprint) ||
        $fingerprint === '' ||
        !hash_equals($fingerprint, api_fingerprint($customer['password_hash'] ?? null))
    ) {
        api_clear_customer_session();
        return null;
    }
    return $customer;
}

function api_require_agency(PDO $db): array
{
    if (empty($_SESSION['agency_id'])) {
        api_error(401, 'سجّل الدخول إلى الوكالة أولاً.');
    }
    $q = api_prepare($db,
        'SELECT a.*, x.password_hash FROM agencies a ' .
        'JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.agency_id=? LIMIT 1'
    );
    $q->execute([(string)$_SESSION['agency_id']]);
    $agency = $q->fetch();
    $fingerprint = $_SESSION['agency_password_fingerprint'] ?? '';
    if (
        !$agency ||
        ($agency['status'] ?? '') !== 'approved' ||
        !is_string($fingerprint) ||
        $fingerprint === '' ||
        !hash_equals($fingerprint, api_fingerprint($agency['password_hash'] ?? null))
    ) {
        api_clear_agency_session();
        api_error(401, 'انتهت جلسة الوكالة أو تم إيقاف حسابها. سجّل الدخول من جديد.');
    }
    return $agency;
}

function api_optional_agency(PDO $db): ?array
{
    if (empty($_SESSION['agency_id'])) {
        return null;
    }
    $q = api_prepare($db,
        'SELECT a.*, x.password_hash FROM agencies a ' .
        'JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.agency_id=? LIMIT 1'
    );
    $q->execute([(string)$_SESSION['agency_id']]);
    $agency = $q->fetch();
    $fingerprint = $_SESSION['agency_password_fingerprint'] ?? '';
    if (
        !$agency || ($agency['status'] ?? '') !== 'approved' ||
        !is_string($fingerprint) || $fingerprint === '' ||
        !hash_equals($fingerprint, api_fingerprint($agency['password_hash'] ?? null))
    ) {
        api_clear_agency_session();
        return null;
    }
    return $agency;
}

function api_optional_staff(PDO $db): ?array
{
    if (empty($_SESSION['staff_id'])) {
        return null;
    }
    $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE staff_id=? AND active=TRUE LIMIT 1');
    $q->execute([(string)$_SESSION['staff_id']]);
    $staff = $q->fetch();
    $fingerprint = $_SESSION['staff_password_fingerprint'] ?? '';
    if (
        !$staff || !is_string($fingerprint) || $fingerprint === '' ||
        !hash_equals($fingerprint, api_fingerprint($staff['password_hash'] ?? null))
    ) {
        api_clear_staff_session();
        return null;
    }
    return $staff;
}

function api_require_staff(PDO $db): array
{
    if (empty($_SESSION['staff_id'])) {
        api_error(401, 'سجّل الدخول أولاً.');
    }
    $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE staff_id=? AND active=TRUE LIMIT 1');
    $q->execute([(string)$_SESSION['staff_id']]);
    $staff = $q->fetch();
    $fingerprint = $_SESSION['staff_password_fingerprint'] ?? '';
    if (
        !$staff ||
        !is_string($fingerprint) ||
        $fingerprint === '' ||
        !hash_equals($fingerprint, api_fingerprint($staff['password_hash'] ?? null))
    ) {
        api_clear_staff_session();
        api_error(401, 'انتهت الجلسة أو تم إيقاف الحساب. سجّل الدخول من جديد.');
    }
    return $staff;
}

function api_random_token(int $bytes = 32): string
{
    return bin2hex(random_bytes($bytes));
}

function api_normalize_token(mixed $token): string
{
    return strtolower(preg_replace('/[^a-f0-9]/i', '', (string)$token) ?? '');
}

function api_display_token(string $token): string
{
    return strtoupper(implode('-', str_split($token, 4)));
}

function api_token_hash(mixed $token): string
{
    $normalized = api_normalize_token($token);
    if (strlen($normalized) < 32) {
        return hash('sha256', 'invalid:' . $normalized);
    }
    return hash('sha256', $normalized);
}

/*
 * Tokens are stored only as hashes. Activation and recovery tokens are single-use
 * and expire; issuing a new token revokes earlier unused tokens for that purpose.
 */
function api_issue_token(PDO $db, string $accountType, string $accountId, string $purpose, int $ttlSeconds = 86400): array
{
    if (!in_array($accountType, ['customer', 'agency', 'staff'], true) || !in_array($purpose, ['activation', 'recovery'], true)) {
        throw new InvalidArgumentException('Invalid token type.');
    }
    $raw = api_random_token($purpose === 'activation' ? 32 : 16);
    // TIMESTAMPTZ is stored in UTC. Do not write an Africa/Algiers wall-clock
    // string without an offset, which would add an unintended hour to the TTL.
    $expires = gmdate('Y-m-d H:i:s', time() + $ttlSeconds) . '+00';
    // Revoke old tokens and insert the replacement in one atomic statement.
    // This also avoids leaving a newly issued token behind after a failed write.
    $q = api_prepare($db,
        'WITH revoked AS (' .
        'UPDATE account_activation_tokens SET used_at=NOW() ' .
        'WHERE account_type=? AND account_id=? AND purpose=? AND used_at IS NULL' .
        ') INSERT INTO account_activation_tokens(token_hash,account_type,account_id,purpose,expires_at) ' .
        'VALUES(?,?,?,?,?)'
    );
    $q->execute([$accountType, $accountId, $purpose, hash('sha256', $raw), $accountType, $accountId, $purpose, $expires]);
    return ['token' => $raw, 'display' => api_display_token($raw), 'expiresAt' => $expires];
}

function api_revoke_tokens(PDO $db, string $accountType, string $accountId, ?string $purpose = null): void
{
    if ($purpose === null) {
        $q = api_prepare($db, 'UPDATE account_activation_tokens SET used_at=NOW() WHERE account_type=? AND account_id=? AND used_at IS NULL');
        $q->execute([$accountType, $accountId]);
    } else {
        $q = api_prepare($db, 'UPDATE account_activation_tokens SET used_at=NOW() WHERE account_type=? AND account_id=? AND purpose=? AND used_at IS NULL');
        $q->execute([$accountType, $accountId, $purpose]);
    }
}

function api_token_account(PDO $db, mixed $token, string $purpose): ?array
{
    // Let PostgreSQL compare TIMESTAMPTZ values in the database timezone.
    // PHP strtotime() must not interpret a database timestamp in another zone.
    $q = api_prepare($db,
        'SELECT account_type,account_id,purpose,expires_at,used_at FROM account_activation_tokens ' .
        'WHERE token_hash=? AND purpose=? AND used_at IS NULL AND expires_at>NOW() LIMIT 1'
    );
    $q->execute([api_token_hash($token), $purpose]);
    $row = $q->fetch();
    return $row ?: null;
}

function api_consume_token(PDO $db, string $accountType, string $accountId, string $purpose, mixed $token): void
{
    $hash = api_token_hash($token);
    // Join an existing transaction when the caller is saving the account at the
    // same time. Otherwise retain the standalone single-use behavior.
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $q = api_prepare($db,
            'SELECT * FROM account_activation_tokens ' .
            'WHERE token_hash=? AND account_type=? AND account_id=? AND purpose=? ' .
            'AND used_at IS NULL AND expires_at>NOW() FOR UPDATE'
        );
        $q->execute([$hash, $accountType, $accountId, $purpose]);
        $row = $q->fetch();
        if (!$row) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        $update = api_prepare($db,
            'UPDATE account_activation_tokens SET used_at=NOW() ' .
            'WHERE token_hash=? AND used_at IS NULL AND expires_at>NOW()'
        );
        $update->execute([$hash]);
        if ($update->rowCount() !== 1) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        if ($ownsTransaction) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function api_account_link(string $accountType, string $email, string $token, string $mode = 'reset'): string
{
    $query = http_build_query([
        'mode' => $mode,
        'type' => $accountType,
        'email' => api_email($email),
        'token' => $token,
    ]);
    $base = getenv('TARIQI_PUBLIC_URL') ?: '';
    if ($base === '') {
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if (preg_match('/^[A-Za-z0-9.:-]+$/', $host)) {
            $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
            $base = ($https ? 'https' : 'http') . '://' . $host;
        }
    }
    $path = 'customer/login.html?' . $query;
    return $base !== '' ? rtrim($base, '/') . '/' . $path : $path;
}

function api_rate_limit(string $action, string $identity, int $maxAttempts = 5, int $windowSeconds = 900): void
{
    // A small DB-backed bucket also works when the client removes its cookies.
    // The table is created by database/modular/04-security_migration.sql.
    if ($maxAttempts < 1) {
        api_error(429, 'محاولات كثيرة. انتظر قليلاً ثم أعد المحاولة.');
    }
    try {
        $db = api_db();
        $bucket = hash('sha256', $action . '|' . api_email($identity));
        // One atomic statement avoids a transaction round trip. The WHERE
        // clause makes an over-limit attempt a no-op, so no rollback is needed.
        $q = api_prepare($db,
            "INSERT INTO api_rate_limits(bucket,attempts,window_start) VALUES(?,1,CURRENT_TIMESTAMP) " .
            "ON CONFLICT (bucket) DO UPDATE SET " .
            "attempts=CASE WHEN api_rate_limits.window_start<=CURRENT_TIMESTAMP-(CAST(? AS integer)*INTERVAL '1 second') THEN 1 ELSE api_rate_limits.attempts+1 END, " .
            "window_start=CASE WHEN api_rate_limits.window_start<=CURRENT_TIMESTAMP-(CAST(? AS integer)*INTERVAL '1 second') THEN CURRENT_TIMESTAMP ELSE api_rate_limits.window_start END " .
            "WHERE api_rate_limits.window_start<=CURRENT_TIMESTAMP-(CAST(? AS integer)*INTERVAL '1 second') " .
            "OR api_rate_limits.attempts<? RETURNING attempts"
        );
        $q->execute([$bucket, $windowSeconds, $windowSeconds, $windowSeconds, $maxAttempts]);
        $attempts = $q->fetchColumn();
        if ($attempts === false || (int)$attempts > $maxAttempts) {
            api_error(429, 'محاولات كثيرة. انتظر قليلاً ثم أعد المحاولة.');
        }
    } catch (PDOException $e) {
        // Keep login available during a migration; the security migration adds
        // the table and enables the bucket on a normal installation.
        error_log('Tariqi rate-limit unavailable: ' . $e->getMessage());
    }
}

function api_management_payload(PDO $db, string $key, mixed $default = null): mixed
{
    $q = api_prepare($db, 'SELECT payload FROM management_records WHERE record_key=?');
    $q->execute([$key]);
    $raw = $q->fetchColumn();
    if ($raw === false) {
        return $default;
    }
    $value = json_decode((string)$raw, true);
    return $value === null ? $default : $value;
}

function api_save_management_payload(PDO $db, string $key, mixed $value): void
{
    $q = api_prepare($db,
        'INSERT INTO management_records(record_key,payload) VALUES(?,?) ' .
        'ON CONFLICT (record_key) DO UPDATE SET payload=EXCLUDED.payload,updated_at=CURRENT_TIMESTAMP'
    );
    $q->execute([$key, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
}
