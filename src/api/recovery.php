<?php
declare(strict_types=1);

/*
 * Admin-assisted password recovery.
 *
 * This file is loaded after bootstrap.php. Requests are kept in the existing
 * management_records table so installations do not need a schema migration.
 * The row is locked while a request is created or reviewed; raw reset tokens
 * are never stored in the request payload or returned by the public status API.
 * Only a token hash binds an accepted request to its one-time reset link.
 */

class RecoveryException extends RuntimeException
{
    public int $status;
    public string $errorCode;

    public function __construct(int $status, string $message, string $code = 'recovery_error')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $code;
    }
}

function recovery_fail(int $status, string $message, string $code = 'recovery_error'): void
{
    throw new RecoveryException($status, $message, $code);
}

/*
 * Return every account matching an email, rather than guessing between roles.
 * passwordHash is server-side only and must never be included in an API response.
 */
function recovery_find_accounts(PDO $db, string $email): array
{
    $accounts = [];
    $q = api_prepare($db,
        "SELECT customer_id AS account_id,email,first_name,last_name,password_hash," .
        "'customer' AS account_type,'user' AS account_role FROM customers WHERE email=?"
    );
    $q->execute([$email]);
    foreach ($q->fetchAll() as $row) {
        $accounts[] = [
            'accountType' => 'customer',
            'accountId' => (string)$row['account_id'],
            'email' => api_email($row['email']),
            'accountName' => trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')),
            'accountRole' => 'user',
            'passwordHash' => (string)($row['password_hash'] ?? ''),
        ];
    }

    $q = api_prepare($db,
        "SELECT staff_id AS account_id,email,name,password_hash,role AS account_role," .
        "'staff' AS account_type FROM staff_accounts WHERE email=? AND active=TRUE"
    );
    $q->execute([$email]);
    foreach ($q->fetchAll() as $row) {
        $accounts[] = [
            'accountType' => 'staff',
            'accountId' => (string)$row['account_id'],
            'email' => api_email($row['email']),
            'accountName' => (string)($row['name'] ?? ''),
            'accountRole' => (string)($row['account_role'] ?? 'station'),
            'passwordHash' => (string)($row['password_hash'] ?? ''),
        ];
    }

    $q = api_prepare($db,
        "SELECT a.agency_id AS account_id,a.email,a.name,x.password_hash," .
        "'agency' AS account_type,'agency' AS account_role FROM agencies a " .
        "JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.email=?"
    );
    $q->execute([$email]);
    foreach ($q->fetchAll() as $row) {
        $accounts[] = [
            'accountType' => 'agency',
            'accountId' => (string)$row['account_id'],
            'email' => api_email($row['email']),
            'accountName' => (string)($row['name'] ?? ''),
            'accountRole' => 'agency',
            'passwordHash' => (string)($row['password_hash'] ?? ''),
        ];
    }

    foreach ($accounts as &$account) {
        if (trim($account['accountName']) === '') {
            $account['accountName'] = $account['email'];
        }
    }
    unset($account);
    return $accounts;
}

function recovery_find_account_by_identity(PDO $db, string $type, string $id, string $email): ?array
{
    foreach (recovery_find_accounts($db, $email) as $account) {
        if ($account['accountType'] === $type && $account['accountId'] === $id && $account['email'] === $email) {
            return $account;
        }
    }
    return null;
}

function recovery_requests_read(PDO $db): array
{
    $requests = api_management_payload($db, 'recovery_requests', []);
    if (!is_array($requests)) {
        return [];
    }
    return array_values(array_filter($requests, 'is_array'));
}

/* Lock the shared JSON record while creating or reviewing a request. */
function recovery_requests_lock(PDO $db): array
{
    api_prepare($db,
        "INSERT INTO management_records(record_key,payload) VALUES('recovery_requests','[]') ON CONFLICT DO NOTHING"
    )->execute();
    $q = api_prepare($db, "SELECT payload FROM management_records WHERE record_key='recovery_requests' FOR UPDATE");
    $q->execute();
    $requests = json_decode((string)$q->fetchColumn(), true);
    if (!is_array($requests)) {
        return [];
    }
    return array_values(array_filter($requests, 'is_array'));
}

function recovery_requests_save(PDO $db, array $requests): void
{
    api_save_management_payload($db, 'recovery_requests', array_values($requests));
}

function recovery_latest_request(array $requests, string $email): ?array
{
    $email = api_email($email);
    foreach ($requests as $request) {
        if (api_email($request['email'] ?? '') === $email) {
            return $request;
        }
    }
    return null;
}

function recovery_status(array $request): string
{
    $status = (string)($request['status'] ?? 'pending');
    return in_array($status, ['pending', 'accepted', 'declined'], true) ? $status : 'pending';
}

function recovery_new_reference(array $requests): string
{
    $existing = array_column($requests, 'reference');
    do {
        $reference = 'REC-' . strtoupper(bin2hex(random_bytes(4)));
    } while (in_array($reference, $existing, true));
    return $reference;
}

/* Public responses deliberately contain no account ID, token, hash, note, or reset link. */
function recovery_public_response(?array $request): array
{
    if ($request === null) {
        return [
            'ok' => true,
            'status' => 'none',
            'canRequestNew' => false,
            // This response is identical for registered and unregistered addresses.
            'message' => 'أرسل طلباً ثم عد إلى هذه الصفحة للتحقق من حالته. لا يتم إرسال بريد إلكتروني.',
        ];
    }
    $status = recovery_status($request);
    $messages = [
        'pending' => 'طلبك بانتظار مراجعة مدير المنصة. لا يتم إرسال بريد إلكتروني.',
        'accepted' => 'تم قبول طلبك. تواصل مع مدير المنصة للحصول على رابط الاستعادة لمرة واحدة.',
        'declined' => 'تم رفض الطلب. يمكنك إرسال طلب جديد أو التواصل مع مدير المنصة.',
    ];
    $response = [
        'ok' => true,
        'status' => $status,
        'reference' => (string)($request['reference'] ?? ''),
        'createdAt' => (string)($request['createdAt'] ?? ''),
        'canRequestNew' => $status === 'declined',
        'message' => $messages[$status],
    ];
    if (!empty($request['reviewedAt'])) {
        $response['reviewedAt'] = (string)$request['reviewedAt'];
    }
    return $response;
}

/* Authenticated admin serialization; never expose passwordHash or recoveryTokenHash. */
function recovery_admin_request(array $request): array
{
    return [
        'id' => (string)($request['id'] ?? ''),
        'reference' => (string)($request['reference'] ?? ''),
        'accountType' => (string)($request['accountType'] ?? ''),
        'accountId' => (string)($request['accountId'] ?? ''),
        'email' => api_email($request['email'] ?? ''),
        'accountName' => (string)($request['accountName'] ?? ''),
        'accountRole' => (string)($request['accountRole'] ?? ''),
        'status' => recovery_status($request),
        'createdAt' => (string)($request['createdAt'] ?? ''),
        'reviewedAt' => (string)($request['reviewedAt'] ?? ''),
        'reviewedBy' => (string)($request['reviewedBy'] ?? ''),
        'reviewedByName' => (string)($request['reviewedByName'] ?? ''),
        'reviewNote' => mb_substr((string)($request['reviewNote'] ?? ''), 0, 500),
        'linkIssuedAt' => (string)($request['linkIssuedAt'] ?? ''),
    ];
}

function recovery_status_request(PDO $db, string $email): array
{
    return recovery_public_response(recovery_latest_request(recovery_requests_read($db), $email));
}

/* A recovery token is usable only for the latest accepted request and account. */
function recovery_token_is_approved(PDO $db, array $info, mixed $token, string $email): bool
{
    $request = recovery_latest_request(recovery_requests_read($db), $email);
    if ($request === null || recovery_status($request) !== 'accepted') {
        return false;
    }
    if ((string)($request['accountType'] ?? '') !== (string)($info['account_type'] ?? '') ||
        (string)($request['accountId'] ?? '') !== (string)($info['account_id'] ?? '')) {
        return false;
    }
    $expected = (string)($request['recoveryTokenHash'] ?? '');
    return $expected !== '' && hash_equals($expected, api_token_hash($token));
}

function recovery_submit_request(PDO $db, string $email, bool $newRequest = false): array
{
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $requests = recovery_requests_lock($db);
        // The newest request is authoritative. Reuse pending/accepted requests
        // instead of creating duplicates; only a declined request can be retried.
        $latest = recovery_latest_request($requests, $email);
        if ($latest !== null && (recovery_status($latest) === 'pending' || !$newRequest || recovery_status($latest) === 'accepted')) {
            $response = recovery_public_response($latest);
            if ($ownsTransaction) {
                $db->commit();
            }
            return $response;
        }

        $accounts = recovery_find_accounts($db, $email);
        // Queue every valid email. Only a unique account is matched internally;
        // ambiguous or unknown addresses must never be guessed or auto-approved.
        $account = count($accounts) === 1 ? $accounts[0] : null;
        $entry = [
            'id' => bin2hex(random_bytes(16)),
            'reference' => recovery_new_reference($requests),
            'accountType' => $account['accountType'] ?? '',
            'accountId' => $account['accountId'] ?? '',
            'email' => $email,
            'accountName' => $account['accountName'] ?? '',
            'accountRole' => $account['accountRole'] ?? '',
            'status' => 'pending',
            'createdAt' => date(DATE_ATOM),
            'reviewedAt' => '',
            'reviewedBy' => '',
            'reviewedByName' => '',
            'reviewNote' => '',
            'linkIssuedAt' => '',
        ];
        array_unshift($requests, $entry);
        // Keep every request so an older accepted/declined status remains available.
        recovery_requests_save($db, $requests);
        $response = recovery_public_response($entry);
        if ($ownsTransaction) {
            $db->commit();
        }
        return $response;
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

/* Shared by auth.php, management.php and agency.php public entry points. */
function recovery_handle_public(PDO $db, array $body, string $action, string $rateAction): void
{
    $email = api_email($body['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        api_error(422, 'يرجى إدخال بريد إلكتروني صحيح.');
    }
    $statusOnly = $action === 'recovery_status';
    $newRequest = $action === 'recovery_request' && !empty($body['newRequest']);
    api_rate_limit(
        $statusOnly ? $rateAction . '_status' : $rateAction,
        $email . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''),
        $statusOnly ? 10 : 3,
        $statusOnly ? 900 : 3600
    );
    try {
        $result = $statusOnly
            ? recovery_status_request($db, $email)
            : recovery_submit_request($db, $email, $newRequest);
        api_out(200, $result);
    } catch (Throwable $e) {
        error_log('Tariqi recovery request failed: ' . $e->getMessage());
        api_error(500, 'تعذر معالجة طلب الاستعادة. حاول مرة أخرى.');
    }
}
