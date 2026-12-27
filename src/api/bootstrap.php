<?php
declare(strict_types=1);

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

    $host = getenv('TARIQI_DB_HOST') ?: 'localhost';
    $port = getenv('TARIQI_DB_PORT') ?: '3306';
    $name = getenv('TARIQI_DB_NAME') ?: 'transit_db';
    $user = getenv('TARIQI_DB_USER') ?: 'root';
    $pass = getenv('TARIQI_DB_PASS');
    if ($pass === false) {
        $pass = '';
    }

    try {
        $db = new PDO(
            'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $name . ';charset=utf8mb4',
            $user,
            $pass,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    } catch (PDOException $e) {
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
    $wilaya = '';
    $q = $db->prepare('SELECT city FROM customer_addresses WHERE customer_id=? AND is_default=TRUE LIMIT 1');
    $q->execute([(int)$customer['customer_id']]);
    $wilaya = (string)($q->fetchColumn() ?: '');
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
    $q = $db->prepare('SELECT * FROM customers WHERE customer_id=? LIMIT 1');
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
    $q = $db->prepare('SELECT * FROM customers WHERE customer_id=? LIMIT 1');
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
    $q = $db->prepare(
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
    $q = $db->prepare(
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
    $q = $db->prepare('SELECT * FROM staff_accounts WHERE staff_id=? AND active=TRUE LIMIT 1');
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
    $q = $db->prepare('SELECT * FROM staff_accounts WHERE staff_id=? AND active=TRUE LIMIT 1');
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
    $db->prepare(
        'UPDATE account_activation_tokens SET used_at=NOW() ' .
        'WHERE account_type=? AND account_id=? AND purpose=? AND used_at IS NULL'
    )->execute([$accountType, $accountId, $purpose]);
    $raw = api_random_token($purpose === 'activation' ? 32 : 16);
    $expires = date('Y-m-d H:i:s', time() + $ttlSeconds);
    $q = $db->prepare(
        'INSERT INTO account_activation_tokens(token_hash,account_type,account_id,purpose,expires_at) VALUES(?,?,?,?,?)'
    );
    $q->execute([hash('sha256', $raw), $accountType, $accountId, $purpose, $expires]);
    return ['token' => $raw, 'display' => api_display_token($raw), 'expiresAt' => $expires];
}

function api_revoke_tokens(PDO $db, string $accountType, string $accountId, ?string $purpose = null): void
{
    if ($purpose === null) {
        $q = $db->prepare('UPDATE account_activation_tokens SET used_at=NOW() WHERE account_type=? AND account_id=? AND used_at IS NULL');
        $q->execute([$accountType, $accountId]);
    } else {
        $q = $db->prepare('UPDATE account_activation_tokens SET used_at=NOW() WHERE account_type=? AND account_id=? AND purpose=? AND used_at IS NULL');
        $q->execute([$accountType, $accountId, $purpose]);
    }
}

function api_token_account(PDO $db, mixed $token, string $purpose): ?array
{
    $q = $db->prepare(
        'SELECT account_type,account_id,purpose,expires_at,used_at FROM account_activation_tokens ' .
        'WHERE token_hash=? AND purpose=? LIMIT 1'
    );
    $q->execute([api_token_hash($token), $purpose]);
    $row = $q->fetch();
    if (!$row || $row['used_at'] !== null || strtotime((string)$row['expires_at']) <= time()) {
        return null;
    }
    return $row;
}

function api_consume_token(PDO $db, string $accountType, string $accountId, string $purpose, mixed $token): void
{
    $hash = api_token_hash($token);
    $db->beginTransaction();
    try {
        $q = $db->prepare(
            'SELECT * FROM account_activation_tokens ' .
            'WHERE token_hash=? AND account_type=? AND account_id=? AND purpose=? FOR UPDATE'
        );
        $q->execute([$hash, $accountType, $accountId, $purpose]);
        $row = $q->fetch();
        $valid = $row && $row['used_at'] === null && strtotime((string)$row['expires_at']) > time();
        if (!$valid) {
            $db->rollBack();
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        $update = $db->prepare('UPDATE account_activation_tokens SET used_at=NOW() WHERE token_hash=? AND used_at IS NULL');
        $update->execute([$hash]);
        if ($update->rowCount() !== 1) {
            $db->rollBack();
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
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
    $path = 'customer/pages/login/?' . $query;
    return $base !== '' ? rtrim($base, '/') . '/' . $path : $path;
}

function api_send_account_message(string $email, string $name, string $accountType, string $token, string $mode): bool
{
    require_once __DIR__ . '/mailer.php';
    $link = api_account_link($accountType, $email, $token, $mode);
    $safeLink = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
    $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $subject = $mode === 'activate' ? 'تفعيل حساب طريقي' : 'استعادة كلمة مرور طريقي';
    $html = '<h2>' . ($mode === 'activate' ? 'تفعيل حسابك' : 'استعادة كلمة المرور') . '</h2>' .
        '<p>مرحباً ' . $safeName . ',</p><p>استخدم الرابط التالي لمرة واحدة. الرابط صالح لمدة 24 ساعة:</p>' .
        '<p><a href="' . $safeLink . '">' . $safeLink . '</a></p>';
    return send_tariqi_email($email, $name, $subject, $html);
}

function api_rate_limit(string $action, string $identity, int $maxAttempts = 5, int $windowSeconds = 900): void
{
    // A small DB-backed bucket also works when the client removes its cookies.
    // The table is created by database/modular/04-security_migration.sql.
    try {
        $db = api_db();
        $bucket = hash('sha256', $action . '|' . api_email($identity));
        $db->beginTransaction();
        $q = $db->prepare('SELECT attempts,window_start FROM api_rate_limits WHERE bucket=? FOR UPDATE');
        $q->execute([$bucket]);
        $row = $q->fetch();
        $now = time();
        if (!$row) {
            $insert = $db->prepare('INSERT INTO api_rate_limits(bucket,attempts,window_start) VALUES(?,1,?)');
            $insert->execute([$bucket, date('Y-m-d H:i:s', $now)]);
        } else {
            $started = strtotime((string)$row['window_start']);
            if ($started === false || $now - $started >= $windowSeconds) {
                $update = $db->prepare('UPDATE api_rate_limits SET attempts=1,window_start=? WHERE bucket=?');
                $update->execute([date('Y-m-d H:i:s', $now), $bucket]);
            } else {
                if ((int)$row['attempts'] >= $maxAttempts) {
                    $db->rollBack();
                    api_error(429, 'محاولات كثيرة. انتظر قليلاً ثم أعد المحاولة.');
                }
                $update = $db->prepare('UPDATE api_rate_limits SET attempts=attempts+1 WHERE bucket=?');
                $update->execute([$bucket]);
            }
        }
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        // Keep login available during a migration; the security migration adds
        // the table and enables the bucket on a normal installation.
        error_log('Tariqi rate-limit unavailable: ' . $e->getMessage());
    }
}

function api_management_payload(PDO $db, string $key, mixed $default = null): mixed
{
    $q = $db->prepare('SELECT payload FROM management_records WHERE record_key=?');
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
    $q = $db->prepare(
        'INSERT INTO management_records(record_key,payload) VALUES(?,?) ' .
        'ON DUPLICATE KEY UPDATE payload=VALUES(payload)'
    );
    $q->execute([$key, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
}
