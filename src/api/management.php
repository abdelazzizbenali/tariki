<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/recovery.php';

$db = api_db();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['action'] ?? '') === 'status') {
    // Deprecated compatibility endpoint: do not disclose account existence or state.
    api_out(200, ['ok' => true]);
}
$body = api_input();
$action = (string)($body['action'] ?? '');

function management_staff_by_email(PDO $db, string $email): array|false
{
    $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE email=? AND active=TRUE LIMIT 1');
    $q->execute([$email]);
    return $q->fetch();
}

function management_activation_response(PDO $db, array $staff, string $password): void
{
    $hash = api_password_hash($password);
    $q = api_prepare($db, 'UPDATE staff_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE staff_id=?');
    $q->execute([$hash, (string)$staff['staff_id']]);
    api_revoke_tokens($db, 'staff', (string)$staff['staff_id']);
    api_out(200, ['ok' => true]);
}

function management_log(PDO $db, array $staff, string $text): array
{
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        api_prepare($db, "INSERT INTO management_records(record_key,payload) VALUES('log','[]') ON CONFLICT DO NOTHING")->execute();
        $q = api_prepare($db, "SELECT payload FROM management_records WHERE record_key='log' FOR UPDATE");
        $q->execute();
        $rows = json_decode((string)$q->fetchColumn(), true);
        if (!is_array($rows)) {
            $rows = [];
        }
        $entry = [
            'at' => date(DATE_ATOM),
            'admin' => (string)$staff['name'],
            'text' => mb_substr(trim($text), 0, 500),
        ];
        array_unshift($rows, $entry);
        api_save_management_payload($db, 'log', array_slice($rows, 0, 100));
        if ($ownsTransaction) {
            $db->commit();
        }
        return $entry;
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

if ($action === 'status') {
    api_out(200, ['ok' => true]);
}

if ($action === 'login') {
    api_rate_limit('staff_login', (string)($body['email'] ?? ''), 8, 900);
    $staff = management_staff_by_email($db, api_email($body['email'] ?? ''));
    if (!$staff || empty($staff['password_hash']) || !password_verify((string)($body['password'] ?? ''), (string)$staff['password_hash'])) {
        api_error(401, 'البريد أو كلمة المرور غير صحيحة أو الحساب غير مفعّل.', 'invalid_login');
    }
    api_set_staff_session($staff);
    api_out(200, ['ok' => true, 'staff' => api_public_staff($staff)]);
}

if ($action === 'activate') {
    api_rate_limit('staff_activate', (string)($body['email'] ?? ''), 5, 900);
    $staff = management_staff_by_email($db, api_email($body['email'] ?? ''));
    $password = (string)($body['password'] ?? '');
    if (!$staff) {
        api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
    }
    if (!api_valid_password($password)) {
        api_error(422, 'كلمة المرور يجب أن تكون بين 8 و72 حرفاً.');
    }
    if (!empty($staff['password_hash'])) {
        api_error(409, 'الحساب مفعّل مسبقاً.');
    }
    api_consume_token($db, 'staff', (string)$staff['staff_id'], 'activation', $body['token'] ?? '');
    management_activation_response($db, $staff, $password);
}

if ($action === 'reset') {
    $email = api_email($body['email'] ?? '');
    $password = (string)($body['password'] ?? '');
    $token = $body['token'] ?? $body['code'] ?? '';
    api_rate_limit('staff_reset', $email, 5, 900);
    if (!api_valid_password($password)) {
        api_error(422, 'كلمة المرور الجديدة يجب أن تكون بين 8 و72 حرفاً.');
    }
    $staff = management_staff_by_email($db, $email);
    $info = api_token_account($db, $token, 'recovery');
    if (!$staff || empty($staff['password_hash']) || !$info ||
        (string)$info['account_type'] !== 'staff' || (string)$info['account_id'] !== (string)$staff['staff_id']) {
        api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
    }
    try {
        if (!recovery_token_is_approved($db, $info, $token, $email)) {
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        $hash = api_password_hash($password);
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE staff_id=? AND email=? AND active=TRUE LIMIT 1 FOR UPDATE');
        $q->execute([(string)$staff['staff_id'], $email]);
        $account = $q->fetch();
        if (!$account || empty($account['password_hash'])) {
            $db->rollBack();
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        api_consume_token($db, 'staff', (string)$account['staff_id'], 'recovery', $token);
        api_prepare($db, 'UPDATE staff_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE staff_id=?')
            ->execute([$hash, (string)$account['staff_id']]);
        api_revoke_tokens($db, 'staff', (string)$account['staff_id']);
        $db->commit();
        api_out(200, ['ok' => true]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi staff password reset failed: ' . $e->getMessage());
        api_error(500, 'تعذر تغيير كلمة المرور. حاول مرة أخرى.');
    }
}

if ($action === 'recovery_request' || $action === 'recovery_status') {
    recovery_handle_public($db, $body, $action, 'staff_recovery');
}

$staff = api_require_staff($db);

if ($action === 'logout') {
    api_clear_staff_session();
    session_regenerate_id(true);
    api_out(200, ['ok' => true]);
}

if ($action === 'change_password') {
    if (!password_verify((string)($body['current'] ?? ''), (string)$staff['password_hash'])) {
        api_error(401, 'كلمة المرور الحالية غير صحيحة.');
    }
    $next = (string)($body['next'] ?? '');
    if (!api_valid_password($next)) {
        api_error(422, 'كلمة المرور الجديدة يجب أن تكون بين 8 و72 حرفاً.');
    }
    $hash = api_password_hash($next);
    api_prepare($db, 'UPDATE staff_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE staff_id=?')
        ->execute([$hash, (string)$staff['staff_id']]);
    api_revoke_tokens($db, 'staff', (string)$staff['staff_id']);
    $_SESSION['staff_password_fingerprint'] = api_fingerprint($hash);
    api_out(200, ['ok' => true]);
}

if ($action === 'load') {
    $q = $db->query('SELECT b.booking_json,b.customer_id,a.name AS agency_name FROM agency_bookings b JOIN agencies a ON a.agency_id=b.agency_id');
    $bookings = [];
    foreach ($q->fetchAll() as $row) {
        $booking = json_decode((string)$row['booking_json'], true);
        if (!is_array($booking)) {
            continue;
        }
        $booking['customerId'] = $row['customer_id'] === null ? null : (int)$row['customer_id'];
        if ($staff['role'] === 'admin') {
            $bookings[] = $booking;
        } elseif ($staff['role'] === 'station' &&
            ($booking['trip']['from'] ?? '') === $staff['city'] &&
            ($booking['trip']['date'] ?? '') === date('Y-m-d')) {
            $bookings[] = $booking;
        }
    }
    if ($staff['role'] === 'station') {
        api_out(200, ['ok' => true, 'bookings' => $bookings, 'staff' => api_public_staff($staff)]);
    }
    if ($staff['role'] !== 'admin') {
        api_error(403, 'الدور غير مدعوم.');
    }
    $users = $db->query(
        'SELECT c.customer_id,c.email,c.first_name,c.last_name,c.phone,c.status,c.created_at,' .
        '(SELECT city FROM customer_addresses WHERE customer_id=c.customer_id AND is_default=TRUE LIMIT 1) AS wilaya ' .
        'FROM customers c'
    )->fetchAll();
    $staffAccounts = $db->query(
        'SELECT staff_id,email,name,role,city,active,' .
        'CASE WHEN password_hash IS NULL THEN 0 ELSE 1 END AS account_active FROM staff_accounts ORDER BY staff_id'
    )->fetchAll();
    $agencies = $db->query(
        'SELECT a.agency_id,a.name,a.email,a.transport_type,a.status,a.phone,a.created_at,' .
        'CASE WHEN x.agency_id IS NULL THEN 0 ELSE 1 END AS account_exists,' .
        'CASE WHEN x.password_hash IS NULL THEN 0 ELSE 1 END AS account_active ' .
        'FROM agencies a LEFT JOIN agency_accounts x ON x.agency_id=a.agency_id'
    )->fetchAll();
    $meta = api_management_payload($db, 'agency_meta', []);
    if (!is_array($meta)) {
        $meta = [];
    }
    foreach ($agencies as &$agency) {
        $agency['rejectReason'] = (string)($meta[(string)$agency['agency_id']]['rejectReason'] ?? '');
    }
    unset($agency);
    $rules = array_map(
        fn(array $row) => json_decode((string)$row['details_json'], true),
        $db->query('SELECT details_json FROM agency_trip_rules')->fetchAll()
    );
    $blocks = $db->query('SELECT agency_id,trip_date,from_city,to_city,trip_key,reason FROM agency_trip_blocks')->fetchAll();
    $records = [];
    $recoveryRequests = [];
    foreach ($db->query('SELECT record_key,payload FROM management_records')->fetchAll() as $row) {
        $payload = json_decode((string)$row['payload'], true);
        if ($row['record_key'] === 'recovery_requests') {
            // Keep requester details out of the generic records payload.
            $recoveryRequests = is_array($payload) ? array_values(array_filter($payload, 'is_array')) : [];
            continue;
        }
        $records[$row['record_key']] = $payload;
    }
    api_out(200, [
        'ok' => true,
        'users' => $users,
        'agencies' => $agencies,
        'rules' => $rules,
        'blocks' => $blocks,
        'bookings' => $bookings,
        'records' => $records,
        'recoveryRequests' => array_map('recovery_admin_request', $recoveryRequests),
        'staffAccounts' => $staffAccounts,
        'staff' => api_public_staff($staff),
    ]);
}

if ($action === 'update_booking') {
    $ref = (string)($body['ref'] ?? '');
    $patch = $body['patch'] ?? [];
    if (!is_array($patch) || $patch === []) {
        api_error(422, 'لا توجد تعديلات صالحة.');
    }
    try {
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT booking_json FROM agency_bookings WHERE booking_ref=? FOR UPDATE');
        $q->execute([$ref]);
        $raw = $q->fetchColumn();
        if (!$raw) {
            booking_fail(404, 'الحجز غير موجود.');
        }
        $booking = json_decode((string)$raw, true);
        if (!is_array($booking)) {
            booking_fail(404, 'الحجز غير موجود.');
        }

        if ($staff['role'] === 'station') {
            if (
                ($booking['trip']['from'] ?? '') !== $staff['city'] ||
                ($booking['trip']['date'] ?? '') !== date('Y-m-d') ||
                ($booking['status'] ?? '') !== 'confirmed'
            ) {
                booking_fail(403, 'الحجز لا يخص انطلاقات هذه المحطة اليوم أو حالته غير قابلة للتعديل.');
            }
            if (array_diff(array_keys($patch), ['paymentStatus', 'boardedAt'])) {
                booking_fail(422, 'تعديل غير مسموح لموظف المحطة.');
            }
            if (array_key_exists('paymentStatus', $patch)) {
                if ($patch['paymentStatus'] !== 'paid' || ($booking['payment'] ?? '') !== 'cash' || ($booking['paymentStatus'] ?? 'unpaid') !== 'unpaid') {
                    booking_fail(422, 'لا يمكن تسجيل هذا الدفع من المحطة.');
                }
                $booking['paymentStatus'] = 'paid';
                $booking['paidAt'] = date(DATE_ATOM);
                $booking['paidAtStation'] = (string)$staff['name'];
            }
            if (array_key_exists('boardedAt', $patch)) {
                if (empty($patch['boardedAt']) || ($booking['paymentStatus'] ?? '') !== 'paid' || !empty($booking['boardedAt'])) {
                    booking_fail(409, 'لا يمكن تأكيد الصعود قبل استلام المبلغ أو بعد تأكيده مسبقاً.');
                }
                $booking['boardedAt'] = date(DATE_ATOM);
                $booking['boardedBy'] = (string)$staff['name'];
            }
        } elseif ($staff['role'] === 'admin') {
            if (array_diff(array_keys($patch), ['status', 'cancelReason', 'cancelledAt', 'cancelledBy'])) {
                booking_fail(422, 'تعديل غير مسموح.');
            }
            if (($patch['status'] ?? '') !== 'cancelled' || trim((string)($patch['cancelReason'] ?? '')) === '') {
                booking_fail(422, 'الإلغاء الإداري يتطلب حالة ملغى وسبباً.');
            }
            if (($booking['status'] ?? '') === 'cancelled') {
                booking_fail(409, 'هذا الحجز ملغى مسبقاً.');
            }
            if (($booking['status'] ?? '') !== 'confirmed') {
                booking_fail(409, 'لا يمكن إلغاء الحجز في حالته الحالية.');
            }
            $booking['status'] = 'cancelled';
            $booking['cancelReason'] = trim((string)$patch['cancelReason']);
            $booking['cancelledAt'] = date(DATE_ATOM);
            $booking['cancelledBy'] = 'admin';
        } else {
            booking_fail(403, 'الدور غير مدعوم.');
        }
        api_prepare($db, 'UPDATE agency_bookings SET booking_json=? WHERE booking_ref=?')
            ->execute([json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $ref]);
        management_log($db, $staff, 'تحديث حجز ' . $ref . ' من لوحة ' . ($staff['role'] === 'admin' ? 'الإدارة' : 'المحطة'));
        $db->commit();
        api_out(200, ['ok' => true, 'booking' => $booking]);
    } catch (BookingException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi staff booking update failed: ' . $e->getMessage());
        api_error(500, 'تعذر تحديث الحجز.');
    }
}

if ($staff['role'] !== 'admin') {
    api_error(403, 'العملية غير متاحة.');
}

if ($action === 'recovery_request_review') {
    $requestId = trim((string)($body['requestId'] ?? ''));
    $decision = (string)($body['decision'] ?? '');
    $note = trim((string)($body['note'] ?? ''));
    if (!preg_match('/^[a-f0-9]{32}$/', $requestId) || !in_array($decision, ['accept', 'decline'], true) || mb_strlen($note) > 500) {
        api_error(422, 'بيانات مراجعة طلب الاستعادة غير صالحة.');
    }
    $ownsTransaction = !$db->inTransaction();
    if ($ownsTransaction) {
        $db->beginTransaction();
    }
    try {
        $requests = recovery_requests_lock($db);
        $index = null;
        foreach ($requests as $i => $request) {
            if ((string)($request['id'] ?? '') === $requestId) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            recovery_fail(404, 'طلب الاستعادة غير موجود.', 'recovery_request_not_found');
        }
        $request = $requests[$index];
        $previousStatus = recovery_status($request);
        if ($decision === 'decline' && $previousStatus !== 'pending') {
            recovery_fail(409, 'لا يمكن رفض طلب سبق مراجعته.', 'recovery_request_reviewed');
        }
        if ($decision === 'accept' && !in_array($previousStatus, ['pending', 'accepted'], true)) {
            recovery_fail(409, 'لا يمكن قبول هذا الطلب.', 'recovery_request_reviewed');
        }

        $recovery = null;
        $now = date(DATE_ATOM);
        if ($decision === 'accept') {
            $account = recovery_find_account_by_identity(
                $db,
                (string)$request['accountType'],
                (string)$request['accountId'],
                api_email($request['email'] ?? '')
            );
            if ($account === null || $account['passwordHash'] === '') {
                recovery_fail(409, 'الحساب غير مؤهل لاستعادة كلمة المرور.', 'recovery_account_unavailable');
            }
            $token = api_issue_token($db, $account['accountType'], $account['accountId'], 'recovery');
            // Store only a hash for reset-time approval; never expose it in lists.
            $request['recoveryTokenHash'] = api_token_hash($token['token']);
            // Only the authenticated admin response contains the reset link.
            $recovery = [
                'link' => api_account_link($account['accountType'], $account['email'], $token['token'], 'reset'),
                'expiresAt' => $token['expiresAt'],
            ];
            $request['status'] = 'accepted';
            $request['linkIssuedAt'] = $now;
        } else {
            $request['status'] = 'declined';
        }
        if ($previousStatus === 'pending') {
            $request['reviewedAt'] = $now;
        }
        $request['reviewedBy'] = (string)$staff['staff_id'];
        $request['reviewedByName'] = (string)$staff['name'];
        $request['reviewNote'] = $note;
        $requests[$index] = $request;
        recovery_requests_save($db, $requests);
        $logAction = $decision === 'decline' ? 'رفض' : ($previousStatus === 'accepted' ? 'إعادة إصدار رابط' : 'قبول');
        management_log($db, $staff, $logAction . ' طلب استعادة كلمة المرور ' . (string)$request['reference']);
        if ($ownsTransaction) {
            $db->commit();
        }
        api_out(200, [
            'ok' => true,
            'request' => recovery_admin_request($request),
            'recovery' => $recovery,
        ]);
    } catch (RecoveryException $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi recovery review failed: ' . $e->getMessage());
        api_error(500, 'تعذر مراجعة طلب الاستعادة. حاول مرة أخرى.');
    }
}

if ($action === 'log_event') {
    $text = trim((string)($body['text'] ?? ''));
    if ($text === '' || mb_strlen($text) > 500) {
        api_error(422, 'نص سجل النشاط غير صالح.');
    }
    try {
        $entry = management_log($db, $staff, $text);
        api_out(200, ['ok' => true, 'entry' => $entry]);
    } catch (Throwable $e) {
        error_log('Tariqi admin log failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ سجل النشاط.');
    }
}

if ($action === 'staff_account') {
    $id = trim((string)($body['id'] ?? ''));
    $email = api_email($body['email'] ?? '');
    $name = trim((string)($body['name'] ?? ''));
    $role = (string)($body['role'] ?? 'station');
    $city = $role === 'station' ? (string)($body['city'] ?? '') : null;
    $active = !array_key_exists('active', $body) || filter_var($body['active'], FILTER_VALIDATE_BOOLEAN);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190 || mb_strlen($name) < 3 || mb_strlen($name) > 160 ||
        !in_array($role, ['admin', 'station'], true) || ($role === 'station' && !isset(booking_cities()[$city]))) {
        api_error(422, 'بيانات حساب الموظف غير صالحة.');
    }
    $existing = null;
    if ($id !== '') {
        $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE staff_id=?');
        $q->execute([$id]);
        $existing = $q->fetch();
        if (!$existing) {
            api_error(404, 'حساب الموظف غير موجود.');
        }
    }
    if ($existing && (string)$existing['staff_id'] === (string)$staff['staff_id'] && ($role !== 'admin' || !$active)) {
        api_error(422, 'لا يمكن إيقاف حسابك الإداري أو خفض صلاحيته أثناء تسجيل الدخول.');
    }
    if ($existing && $existing['role'] === 'admin' && ($role !== 'admin' || !$active)) {
        $q = api_prepare($db, "SELECT COUNT(*) FROM staff_accounts WHERE role='admin' AND active=TRUE AND staff_id<>?");
        $q->execute([(string)$existing['staff_id']]);
        if ((int)$q->fetchColumn() === 0) {
            api_error(422, 'يجب أن يبقى مدير نشط واحد على الأقل.');
        }
    }
    $duplicate = api_prepare($db,
        'SELECT email FROM customers WHERE email=? UNION SELECT email FROM agencies WHERE email=? ' .
        'UNION SELECT email FROM staff_accounts WHERE email=? AND staff_id<>? LIMIT 1'
    );
    $duplicate->execute([$email, $email, $email, $existing ? (string)$existing['staff_id'] : '']);
    if ($duplicate->fetchColumn()) {
        api_error(409, 'هذا البريد مستعمل بالفعل.');
    }
    $emailChanged = $existing && api_email($existing['email']) !== $email;
    $activation = null;
    try {
        $db->beginTransaction();
        if ($existing) {
            $passwordSql = $emailChanged ? ',password_hash=NULL,recovery_hash=NULL,recovery_salt=NULL' : '';
            $q = api_prepare($db,
                'UPDATE staff_accounts SET email=?,name=?,role=?,city=?,active=?' . $passwordSql . ' WHERE staff_id=?'
            );
            $q->execute([$email, $name, $role, $city, $active ? 1 : 0, (string)$existing['staff_id']]);
            $accountId = (string)$existing['staff_id'];
        } else {
            $accountId = 'staff-' . bin2hex(random_bytes(8));
            api_prepare($db, 'INSERT INTO staff_accounts(staff_id,email,name,role,city,password_hash,active) VALUES(?,?,?,?,NULL,?)')
                ->execute([$accountId, $email, $name, $role, $city, $active ? 1 : 0]);
        }
        if ($emailChanged || !$active) {
            api_revoke_tokens($db, 'staff', $accountId);
        }
        if ($active && ($emailChanged || !$existing || empty($existing['password_hash']))) {
            $activation = api_issue_token($db, 'staff', $accountId, 'activation');
        }
        management_log($db, $staff, ($existing ? 'تعديل' : 'إنشاء') . ' حساب موظف: ' . $name . ' (' . $email . ')');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi staff account save failed: ' . $e->getMessage());
        api_error(409, 'تعذر حفظ حساب الموظف. تحقق من البيانات.');
    }
    api_out(200, [
        'ok' => true,
        'staffAccount' => ['staff_id' => $accountId, 'email' => $email, 'name' => $name, 'role' => $role, 'city' => $city, 'active' => $active ? 1 : 0, 'account_active' => $activation || !$existing || $emailChanged || empty($existing['password_hash']) ? 0 : 1],
        'activation' => $activation ? $activation + ['link' => api_account_link('staff', $email, $activation['token'], 'activate')] : null,
    ]);
}

if ($action === 'confirm_payment') {
    $ref = (string)($body['ref'] ?? '');
    $reference = trim((string)($body['reference'] ?? ''));
    if ($ref === '' || $reference === '' || mb_strlen($reference) > 120) {
        api_error(422, 'مرجع عملية الدفع مطلوب.');
    }
    try {
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT booking_json FROM agency_bookings WHERE booking_ref=? FOR UPDATE');
        $q->execute([$ref]);
        $raw = $q->fetchColumn();
        $booking = $raw ? json_decode((string)$raw, true) : null;
        if (!is_array($booking)) {
            booking_fail(404, 'الحجز غير موجود.');
        }
        if (($booking['status'] ?? '') !== 'confirmed') {
            booking_fail(409, 'لا يمكن تأكيد دفع حجز ملغى أو مكتمل.');
        }
        if (!in_array($booking['payment'] ?? '', ['cib', 'edahabia'], true)) {
            booking_fail(422, 'تؤكد الإدارة دفع الوسائل الإلكترونية فقط.');
        }
        if (($booking['paymentStatus'] ?? 'unpaid') === 'paid') {
            booking_fail(409, 'تم تأكيد هذا الدفع مسبقاً.');
        }
        $booking['paymentStatus'] = 'paid';
        $booking['paidAt'] = date(DATE_ATOM);
        $booking['paidBy'] = (string)$staff['name'];
        $booking['paymentReference'] = $reference;
        api_prepare($db, 'UPDATE agency_bookings SET booking_json=? WHERE booking_ref=?')
            ->execute([json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $ref]);
        management_log($db, $staff, 'تأكيد دفع إلكتروني للحجز ' . $ref . ' - المرجع: ' . $reference);
        $db->commit();
        api_out(200, ['ok' => true, 'booking' => $booking]);
    } catch (BookingException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi payment confirmation failed: ' . $e->getMessage());
        api_error(500, 'تعذر تأكيد الدفع.');
    }
}

if ($action === 'save_record') {
    $key = (string)($body['key'] ?? '');
    if (!in_array($key, ['routes', 'settings', 'complaints', 'log', 'agency_meta', 'cities'], true)) {
        api_error(422, 'بيانات غير صالحة.');
    }
    $value = $body['value'] ?? [];
    if (!is_array($value)) {
        api_error(422, 'بيانات السجل غير صالحة.');
    }
    if ($key === 'settings') {
        if (!is_array($value)) {
            api_error(422, 'إعدادات غير صالحة.');
        }
        $fee = $value['serviceFee'] ?? 3;
        $policy = (string)($value['cancelPolicy'] ?? 'flexible');
        $window = $value['cancelWindowHours'] ?? 24;
        $payments = $value['payments'] ?? [];
        if (!is_numeric($fee) || (float)$fee < 0 || (float)$fee > 20 ||
            !in_array($policy, ['flexible', 'moderate', 'strict'], true) ||
            !is_numeric($window) || (int)$window != $window || (int)$window < 0 || (int)$window > 720 || !is_array($payments)) {
            api_error(422, 'قيم الرسوم أو الإلغاء أو الدفع غير صالحة.');
        }
        $normalizedPayments = [];
        foreach (['cash', 'cib', 'edahabia'] as $method) {
            $normalizedPayments[$method] = !empty($payments[$method]);
        }
        if (!in_array(true, $normalizedPayments, true)) {
            $normalizedPayments['cash'] = true;
        }
        $value = [
            'serviceFee' => (float)$fee,
            'cancelPolicy' => $policy,
            'cancelWindowHours' => (int)$window,
            'payments' => $normalizedPayments,
        ];
    }
    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false || strlen($encoded) > 1000000) {
        api_error(422, 'حجم البيانات كبير جداً.');
    }
    try {
        $db->beginTransaction();
        api_save_management_payload($db, $key, $value);
        management_log($db, $staff, 'تحديث سجل ' . $key . ' من لوحة الإدارة');
        $db->commit();
        api_out(200, ['ok' => true]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi management record save failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ السجل.');
    }
}

if ($action === 'user_status') {
    $id = (int)($body['id'] ?? 0);
    $status = (string)($body['status'] ?? '');
    if ($id < 1 || !in_array($status, ['banned', 'active'], true)) {
        api_error(422, 'حالة المستخدم غير صالحة.');
    }
    try {
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT first_name,last_name FROM customers WHERE customer_id=? FOR UPDATE');
        $q->execute([$id]);
        $customer = $q->fetch();
        if (!$customer) {
            booking_fail(404, 'المستخدم غير موجود.');
        }
        api_prepare($db, 'UPDATE customers SET status=? WHERE customer_id=?')->execute([$status === 'banned' ? 'suspended' : 'active', $id]);
        if ($status === 'banned') {
            api_revoke_tokens($db, 'customer', (string)$id);
        }
        management_log($db, $staff, ($status === 'banned' ? 'حظر' : 'رفع حظر') . ' المستخدم ' . trim((string)$customer['first_name'] . ' ' . (string)$customer['last_name']));
        $db->commit();
        api_out(200, ['ok' => true]);
    } catch (BookingException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi user status failed: ' . $e->getMessage());
        api_error(500, 'تعذر تحديث حالة المستخدم.');
    }
}

if ($action === 'agency_status') {
    $id = (string)($body['id'] ?? '');
    $status = (string)($body['status'] ?? '');
    $reason = trim((string)($body['reason'] ?? ''));
    if (!in_array($status, ['approved', 'pending', 'suspended', 'rejected'], true) || mb_strlen($reason) > 255) {
        api_error(422, 'حالة الوكالة أو السبب غير صالح.');
    }
    if (in_array($status, ['suspended', 'rejected'], true) && $reason === '') {
        api_error(422, 'سبب الإيقاف أو الرفض مطلوب.');
    }
    try {
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT agency_id,name FROM agencies WHERE agency_id=? FOR UPDATE');
        $q->execute([$id]);
        $agency = $q->fetch();
        if (!$agency) {
            booking_fail(404, 'الوكالة غير موجودة.');
        }
        api_prepare($db, 'UPDATE agencies SET status=? WHERE agency_id=?')->execute([$status, $id]);
        if ($status !== 'approved') {
            api_revoke_tokens($db, 'agency', $id);
        }
        $meta = api_management_payload($db, 'agency_meta', []);
        if (!is_array($meta)) {
            $meta = [];
        }
        $meta[$id] = array_merge(is_array($meta[$id] ?? null) ? $meta[$id] : [], ['rejectReason' => $reason]);
        api_save_management_payload($db, 'agency_meta', $meta);
        management_log($db, $staff, 'تحديث حالة الوكالة ' . $agency['name'] . ' إلى ' . $status . ($reason !== '' ? ' - ' . $reason : ''));
        $db->commit();
        api_out(200, ['ok' => true]);
    } catch (BookingException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi agency status failed: ' . $e->getMessage());
        api_error(500, 'تعذر تحديث حالة الوكالة.');
    }
}

if ($action === 'block_trip') {
    $block = $body['block'] ?? [];
    if (!is_array($block)) {
        api_error(422, 'بيانات الحجب غير صالحة.');
    }
    $agencyId = (string)($block['agencyId'] ?? '');
    $date = (string)($block['date'] ?? '');
    $from = (string)($block['from'] ?? '');
    $to = (string)($block['to'] ?? '');
    $tripKey = (string)($block['id'] ?? '');
    $reason = trim((string)($block['reason'] ?? ''));
    if (
        $agencyId === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ||
        !isset(booking_cities()[$from], booking_cities()[$to]) || $from === $to ||
        !preg_match('/^[A-Za-z0-9_-]{1,100}$/', $tripKey) || mb_strlen($reason) > 255
    ) {
        api_error(422, 'بيانات الرحلة المحجوبة غير صالحة.');
    }
    try {
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT agency_id,name,transport_type FROM agencies WHERE agency_id=? FOR UPDATE');
        $q->execute([$agencyId]);
        $agency = $q->fetch();
        if (!$agency) {
            booking_fail(404, 'الوكالة غير موجودة.');
        }
        if (str_starts_with($tripKey, 'builtin-')) {
            if (!preg_match('/^builtin-(train|bus|taxi)-([a-z]+)-([a-z]+)-(\d+)-(\d+)$/', $tripKey, $matches)) {
                booking_fail(422, 'معرّف الرحلة الثابتة غير صالح.');
            }
            $catalog = booking_builtin_catalog();
            $type = $matches[1];
            $operatorIndex = (int)$matches[4];
            $slot = booking_builtin_slot($catalog[$type], $operatorIndex);
            $operator = $slot['operator'] ?? null;
            $expectedDepart = $slot['depart'] ?? null;
            $railValid = $type !== 'train' || (in_array($matches[2], $catalog[$type]['rail'], true) && in_array($matches[3], $catalog[$type]['rail'], true));
            if ($operator === null || $expectedDepart === null || (int)$matches[5] !== $expectedDepart || !$railValid ||
                $agency['name'] !== $operator || $agency['transport_type'] !== $type || $matches[2] !== $from || $matches[3] !== $to) {
                booking_fail(403, 'الرحلة لا تنتمي إلى هذه الوكالة.');
            }
        } else {
            if (!str_starts_with($tripKey, 'rule-')) {
                booking_fail(422, 'معرّف الرحلة غير صالح.');
            }
            $ruleId = substr($tripKey, 5);
            $q = api_prepare($db, 'SELECT rule_id,from_city,to_city FROM agency_trip_rules WHERE rule_id=? AND agency_id=?');
            $q->execute([$ruleId, $agencyId]);
            $rule = $q->fetch();
            if (!$rule || $rule['from_city'] !== $from || $rule['to_city'] !== $to) {
                booking_fail(404, 'الرحلة لا تنتمي إلى هذه الوكالة.');
            }
        }
        api_prepare($db, 'INSERT INTO agency_trip_blocks(agency_id,trip_date,from_city,to_city,trip_key,reason) VALUES(?,?,?,?,?,?) ON CONFLICT DO NOTHING')
            ->execute([$agencyId, $date, $from, $to, $tripKey, $reason !== '' ? $reason : null]);
        $q = api_prepare($db, 'SELECT booking_ref,booking_json FROM agency_bookings WHERE agency_id=? FOR UPDATE');
        $q->execute([$agencyId]);
        $cancelled = 0;
        $update = api_prepare($db, 'UPDATE agency_bookings SET booking_json=? WHERE booking_ref=?');
        foreach ($q->fetchAll() as $row) {
            $booking = json_decode((string)$row['booking_json'], true);
            if (!is_array($booking) || ($booking['status'] ?? '') !== 'confirmed') {
                continue;
            }
            $trip = $booking['trip'] ?? [];
            if ((string)($trip['id'] ?? '') === $tripKey && (string)($trip['date'] ?? '') === $date &&
                (string)($trip['from'] ?? '') === $from && (string)($trip['to'] ?? '') === $to) {
                $booking['status'] = 'cancelled';
                $booking['cancelledAt'] = date(DATE_ATOM);
                $booking['cancelledBy'] = 'admin';
                $booking['cancelReason'] = $reason !== '' ? $reason : 'إلغاء الرحلة من إدارة المنصة';
                $update->execute([json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string)$row['booking_ref']]);
                $cancelled++;
            }
        }
        management_log($db, $staff, 'إلغاء رحلة ' . $from . ' ← ' . $to . ' بتاريخ ' . $date . ' - ' . ($reason !== '' ? $reason : 'من الإدارة'));
        $db->commit();
        api_out(200, ['ok' => true, 'cancelled' => $cancelled]);
    } catch (BookingException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi admin trip block failed: ' . $e->getMessage());
        api_error(500, 'تعذر إلغاء الرحلة.');
    }
}

if ($action === 'remove_agency_account') {
    $id = (string)($body['id'] ?? '');
    try {
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT agency_id,name FROM agencies WHERE agency_id=? FOR UPDATE');
        $q->execute([$id]);
        $agency = $q->fetch();
        if (!$agency) {
            booking_fail(404, 'الوكالة غير موجودة.');
        }
        api_prepare($db, 'DELETE FROM agency_accounts WHERE agency_id=?')->execute([$id]);
        api_prepare($db, 'UPDATE agencies SET email=? WHERE agency_id=?')->execute(['unassigned-' . $id . '@example.invalid', $id]);
        api_revoke_tokens($db, 'agency', $id);
        management_log($db, $staff, 'إلغاء حساب دخول الوكالة ' . $agency['name']);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error(500, 'تعذر إلغاء حساب الوكالة.');
    }
    api_out(200, ['ok' => true]);
}

if ($action === 'agency_account') {
    $id = (string)($body['id'] ?? '');
    $email = api_email($body['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        api_error(422, 'البريد غير صالح.');
    }
    $q = api_prepare($db, 'SELECT agency_id,name,email,status,transport_type,phone,created_at FROM agencies WHERE agency_id=?');
    $q->execute([$id]);
    $agency = $q->fetch();
    if (!$agency) {
        api_error(404, 'الوكالة غير موجودة.');
    }
    if ($agency['status'] !== 'approved') {
        api_error(422, 'يجب اعتماد الوكالة قبل إنشاء حساب.');
    }
    $duplicate = api_prepare($db,
        'SELECT email FROM agencies WHERE email=? AND agency_id<>? UNION SELECT email FROM staff_accounts WHERE email=? ' .
        'UNION SELECT email FROM customers WHERE email=? LIMIT 1'
    );
    $duplicate->execute([$email, $id, $email, $email]);
    if ($duplicate->fetchColumn()) {
        api_error(409, 'هذا البريد مستعمل بالفعل.');
    }
    try {
        $db->beginTransaction();
        api_prepare($db, 'UPDATE agencies SET email=? WHERE agency_id=?')->execute([$email, $id]);
        api_prepare($db,
            'INSERT INTO agency_accounts(agency_id,password_hash,recovery_hash,recovery_salt) VALUES(?,NULL,NULL,NULL) ' .
            'ON CONFLICT (agency_id) DO UPDATE SET password_hash=NULL,recovery_hash=NULL,recovery_salt=NULL'
        )->execute([$id]);
        $token = api_issue_token($db, 'agency', $id, 'activation');
        management_log($db, $staff, 'إنشاء حساب دخول الوكالة ' . $agency['name'] . ' (' . $email . ')');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error(409, 'تعذر حفظ بريد الوكالة.');
    }
    $agency['email'] = $email;
    api_out(200, [
        'ok' => true,
        'agency' => api_public_agency($agency + ['transport_type' => 'bus']),
        'activation' => $token + ['link' => api_account_link('agency', $email, $token['token'], 'activate')],
    ]);
}

if ($action === 'issue_activation') {
    $type = (string)($body['accountType'] ?? '');
    $id = trim((string)($body['id'] ?? ''));
    $email = api_email($body['email'] ?? '');
    if (!in_array($type, ['agency', 'staff'], true) || $email === '') {
        api_error(422, 'نوع الحساب أو بريده غير صالح.');
    }
    try {
        $db->beginTransaction();
        if ($type === 'agency') {
            if ($id === '') {
                $q = api_prepare($db, 'SELECT a.*,x.password_hash FROM agencies a JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.email=? LIMIT 2 FOR UPDATE');
                $q->execute([$email]);
                $accounts = $q->fetchAll();
            } else {
                $q = api_prepare($db, 'SELECT a.*,x.password_hash FROM agencies a JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.agency_id=? AND a.email=? LIMIT 1 FOR UPDATE');
                $q->execute([$id, $email]);
                $accounts = $q->fetchAll();
            }
            if (count($accounts) !== 1 || $accounts[0]['status'] !== 'approved') {
                $db->rollBack();
                api_error(404, 'حساب الوكالة غير موجود أو غير معتمد.');
            }
            $account = $accounts[0];
            $accountId = (string)$account['agency_id'];
            $accountEmail = (string)$account['email'];
            $accountName = (string)$account['name'];
        } else {
            if ($id === '') {
                $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE email=? AND active=TRUE LIMIT 2 FOR UPDATE');
                $q->execute([$email]);
                $accounts = $q->fetchAll();
            } else {
                $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE staff_id=? AND email=? AND active=TRUE LIMIT 1 FOR UPDATE');
                $q->execute([$id, $email]);
                $accounts = $q->fetchAll();
            }
            if (count($accounts) !== 1) {
                $db->rollBack();
                api_error(404, 'حساب الموظف غير موجود.');
            }
            $account = $accounts[0];
            $accountId = (string)$account['staff_id'];
            $accountEmail = (string)$account['email'];
            $accountName = (string)$account['name'];
        }
        // Lock and recheck the account so a concurrent activation cannot be
        // bypassed between the lookup and token insertion.
        if (!empty($account['password_hash'])) {
            $db->rollBack();
            api_error(409, 'الحساب مفعّل مسبقاً؛ لا حاجة إلى رابط تفعيل جديد.', 'account_activated');
        }
        $token = api_issue_token($db, $type, $accountId, 'activation');
        management_log($db, $staff, 'إعادة إصدار رابط تفعيل حساب ' . $accountName);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi activation link failed: ' . $e->getMessage());
        api_error(500, 'تعذر إنشاء رابط التفعيل. حاول مرة أخرى.');
    }
    api_out(200, [
        'ok' => true,
        'activation' => $token + ['link' => api_account_link($type, $accountEmail, $token['token'], 'activate')],
    ]);
}

api_error(400, 'عملية غير معروفة.');
