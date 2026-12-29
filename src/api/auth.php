<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/recovery.php';

$db = api_db();
$body = api_input();
$action = (string)($body['action'] ?? '');

function auth_customer_by_email(PDO $db, string $email): array|false
{
    $q = api_prepare($db, 'SELECT * FROM customers WHERE email=? LIMIT 1');
    $q->execute([$email]);
    return $q->fetch();
}

// Discover all roles in one round trip. The JSON payload keeps each role's
// existing server-side fields intact without trusting browser-supplied data.
function auth_accounts_by_email(PDO $db, string $email): array
{
    $q = api_prepare($db,
        "SELECT 1 AS priority, 'customer' AS account_type, " .
        "jsonb_build_object('customer_id',c.customer_id,'email',c.email,'password_hash',c.password_hash," .
        "'first_name',c.first_name,'last_name',c.last_name,'phone',c.phone,'status',c.status," .
        "'last_login_at',c.last_login_at,'wilaya',(SELECT city FROM customer_addresses " .
        "WHERE customer_id=c.customer_id AND is_default=TRUE LIMIT 1)) AS account " .
        "FROM customers c WHERE c.email=? " .
        "UNION ALL SELECT 2, 'staff', jsonb_build_object(" .
        "'staff_id',s.staff_id,'email',s.email,'password_hash',s.password_hash," .
        "'name',s.name,'role',s.role,'city',s.city,'active',s.active) " .
        "FROM staff_accounts s WHERE s.email=? AND s.active=TRUE " .
        "UNION ALL SELECT 3, 'agency', jsonb_build_object(" .
        "'agency_id',a.agency_id,'email',a.email,'password_hash',x.password_hash," .
        "'name',a.name,'transport_type',a.transport_type,'status',a.status) " .
        "FROM agencies a JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.email=? " .
        "ORDER BY priority"
    );
    $q->execute([$email, $email, $email]);
    $accounts = [];
    foreach ($q->fetchAll() as $row) {
        $raw = $row['account'];
        $account = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($account)) {
            continue;
        }
        $account['account_type'] = (string)$row['account_type'];
        $accounts[] = $account;
    }
    return $accounts;
}

function auth_valid_phone(?string $phone): bool
{
    if ($phone === null || $phone === '') {
        return true;
    }
    return (bool)preg_match('/^(0|\+213|00213)[567]\d{8}$/', $phone);
}

if ($action === 'register') {
    api_rate_limit('customer_register', (string)($body['email'] ?? '') . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''), 5, 3600);
    $name = trim((string)($body['name'] ?? ''));
    $email = api_email($body['email'] ?? '');
    $phone = preg_replace('/[\s.\-]/', '', (string)($body['phone'] ?? '')) ?? '';
    $password = (string)($body['password'] ?? '');
    $city = trim((string)($body['city'] ?? ''));
    if (mb_strlen($name) < 3 || mb_strlen($name) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190 || !api_valid_password($password) || !auth_valid_phone($phone) || mb_strlen($city) > 100) {
        api_error(422, 'تحقق من الاسم والبريد وكلمة المرور وبيانات الاتصال.');
    }
    if (auth_customer_by_email($db, $email)) {
        api_error(409, 'هذا البريد مسجل مسبقاً. سجّل الدخول أو استخدم بريداً آخر.');
    }
    $reserved = api_prepare($db, 'SELECT email FROM agencies WHERE email=? UNION SELECT email FROM staff_accounts WHERE email=? LIMIT 1');
    $reserved->execute([$email, $email]);
    if ($reserved->fetchColumn()) {
        api_error(409, 'هذا البريد مخصص لحساب داخلي.');
    }
    $parts = preg_split('/\s+/', $name, 2) ?: [$name, '-'];
    if (mb_strlen($parts[0]) > 80 || mb_strlen($parts[1] ?? '-') > 80) {
        api_error(422, 'الاسم الأول أو اسم العائلة طويل جداً.');
    }
    try {
        $db->beginTransaction();
        $cat = api_prepare($db, 'SELECT category_id FROM customer_categories WHERE name=? LIMIT 1');
        $cat->execute(['Adult']);
        $categoryId = $cat->fetchColumn();
        if (!$categoryId) {
            api_prepare($db, 'INSERT INTO customer_categories(name,discount_percent,requires_proof) VALUES(?,0,FALSE) ON CONFLICT DO NOTHING')
                ->execute(['Adult']);
            $cat->execute(['Adult']);
            $categoryId = $cat->fetchColumn();
        }
        if (!$categoryId) {
            $db->rollBack();
            api_error(500, 'تعذر تجهيز فئة الحساب. حاول مرة أخرى.');
        }
        $q = api_prepare($db,
            'INSERT INTO customers(category_id,email,password_hash,first_name,last_name,phone,status,preferred_language) ' .
            'VALUES(?,?,?,?,?,?,\'active\',\'ar\') RETURNING customer_id'
        );
        $q->execute([$categoryId, $email, api_password_hash($password), $parts[0], $parts[1] ?? '-', $phone !== '' ? $phone : null]);
        $customerId = (int)$q->fetchColumn();
        if ($city !== '') {
            $q = api_prepare($db,
                'INSERT INTO customer_addresses(customer_id,label,street,city,country,is_default) VALUES(?,?,?,?,?,TRUE)'
            );
            $q->execute([$customerId, 'المنزل', 'غير محدد', $city, 'الجزائر']);
        }
        $db->commit();
        $q = api_prepare($db, 'SELECT * FROM customers WHERE customer_id=?');
        $q->execute([$customerId]);
        $customer = $q->fetch();
        api_set_customer_session($customer);
        // Account creation does not depend on email delivery.
        $emailSent = false;
        api_out(201, ['ok' => true, 'emailSent' => $emailSent, 'user' => api_public_user($db, $customer)]);
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if (auth_customer_by_email($db, $email)) {
            api_error(409, 'هذا البريد مسجل مسبقاً. سجّل الدخول أو استخدم بريداً آخر.');
        }
        error_log('Tariqi registration failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ الحساب. حاول مرة أخرى.');
    }
}

if ($action === 'activate_account') {
    api_rate_limit('account_activate', (string)($body['email'] ?? ''), 5, 900);
    $info = api_token_account($db, $body['token'] ?? '', 'activation');
    $password = (string)($body['password'] ?? '');
    if (!$info || !api_valid_password($password)) {
        api_error(400, 'رابط التفعيل غير صالح أو منتهي الصلاحية.', 'invalid_token');
    }
    $type = (string)$info['account_type'];
    $id = (string)$info['account_id'];
    $email = api_email($body['email'] ?? '');
    try {
        // Token consumption, password creation and revocation must succeed or
        // fail together; otherwise a consumed link can leave a pending account.
        $db->beginTransaction();
        if ($type === 'staff') {
            $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE staff_id=? AND email=? AND active=TRUE LIMIT 1 FOR UPDATE');
            $q->execute([$id, $email]);
            $account = $q->fetch();
            if (!$account || !empty($account['password_hash'])) {
                $db->rollBack();
                api_error(400, 'رابط التفعيل غير صالح أو الحساب مفعّل مسبقاً.', 'invalid_token');
            }
            api_consume_token($db, 'staff', $id, 'activation', $body['token'] ?? '');
            $hash = api_password_hash($password);
            api_prepare($db, 'UPDATE staff_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE staff_id=?')->execute([$hash, $id]);
            api_revoke_tokens($db, 'staff', $id);
            $db->commit();
            api_out(200, ['ok' => true, 'kind' => $account['role'] === 'admin' ? 'admin' : 'station']);
        }
        if ($type === 'agency') {
            $q = api_prepare($db, 'SELECT a.*,x.password_hash FROM agencies a JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.agency_id=? AND a.email=? LIMIT 1 FOR UPDATE');
            $q->execute([$id, $email]);
            $account = $q->fetch();
            if (!$account || ($account['status'] ?? '') !== 'approved' || !empty($account['password_hash'])) {
                $db->rollBack();
                api_error(400, 'رابط التفعيل غير صالح أو الحساب غير معتمد.', 'invalid_token');
            }
            api_consume_token($db, 'agency', $id, 'activation', $body['token'] ?? '');
            $hash = api_password_hash($password);
            api_prepare($db, 'UPDATE agency_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE agency_id=?')->execute([$hash, $id]);
            api_revoke_tokens($db, 'agency', $id);
            $db->commit();
            api_out(200, ['ok' => true, 'kind' => 'agency']);
        }
        $db->rollBack();
        api_error(400, 'رابط التفعيل غير صالح.', 'invalid_token');
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi account activation failed: ' . $e->getMessage());
        api_error(500, 'تعذر تفعيل الحساب. حاول مرة أخرى.');
    }
}

if ($action === 'login') {
    $email = api_email($body['email'] ?? '');
    $password = (string)($body['password'] ?? '');
    api_rate_limit('login', $email . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''), 10, 900);

    // One public login form can authenticate every role without exposing which
    // email addresses exist. Each role still gets its own server-side session.
    foreach (auth_accounts_by_email($db, $email) as $account) {
        $type = (string)($account['account_type'] ?? '');
        $hash = (string)($account['password_hash'] ?? '');
        if ($hash === '' || !password_verify($password, $hash)) {
            continue;
        }

        if ($type === 'customer') {
            if (($account['status'] ?? '') !== 'active') {
                api_error(403, 'الحساب غير نشط. تواصل مع الدعم.', 'account_inactive');
            }
            api_set_customer_session($account);
            // Keep the reporting timestamp useful without a write on every login.
            $lastLogin = $account['last_login_at'] ?? null;
            if (!$lastLogin || strtotime((string)$lastLogin) < time() - 86400) {
                api_prepare($db, 'UPDATE customers SET last_login_at=NOW() WHERE customer_id=?')->execute([(int)$account['customer_id']]);
            }
            api_out(200, ['ok' => true, 'kind' => 'user', 'user' => api_public_user($db, $account)]);
        }

        if ($type === 'staff') {
            api_set_staff_session($account);
            api_out(200, [
                'ok' => true,
                'kind' => $account['role'] === 'admin' ? 'admin' : 'station',
                'staff' => api_public_staff($account),
            ]);
        }

        if ($type === 'agency') {
            if (($account['status'] ?? '') !== 'approved') {
                api_error(403, 'حساب الوكالة غير معتمد أو موقوف.', 'agency_inactive');
            }
            api_set_agency_session($account);
            api_out(200, ['ok' => true, 'kind' => 'agency', 'agency' => api_public_agency($account)]);
        }
    }
    api_error(401, 'البريد أو كلمة المرور غير صحيحة.', 'invalid_login');
}

if ($action === 'session') {
    $customer = api_optional_customer($db);
    if ($customer) {
        api_out(200, ['ok' => true, 'authenticated' => true, 'kind' => 'user', 'user' => api_public_user($db, $customer)]);
    }
    $agency = api_optional_agency($db);
    if ($agency) {
        api_out(200, ['ok' => true, 'authenticated' => true, 'kind' => 'agency', 'agency' => api_public_agency($agency)]);
    }
    $staff = api_optional_staff($db);
    if ($staff) {
        api_out(200, [
            'ok' => true,
            'authenticated' => true,
            'kind' => $staff['role'] === 'admin' ? 'admin' : 'station',
            'staff' => api_public_staff($staff),
        ]);
    }
    api_out(200, ['ok' => true, 'authenticated' => false]);
}

if ($action === 'logout') {
    api_clear_customer_session();
    api_clear_agency_session();
    api_clear_staff_session();
    session_regenerate_id(true);
    api_out(200, ['ok' => true]);
}

if ($action === 'me') {
    $customer = api_require_customer($db);
    api_out(200, ['ok' => true, 'user' => api_public_user($db, $customer)]);
}

if ($action === 'update_profile') {
    $customer = api_require_customer($db);
    $name = trim((string)($body['name'] ?? ''));
    $email = api_email($body['email'] ?? '');
    $phone = preg_replace('/[\s.\-]/', '', (string)($body['phone'] ?? '')) ?? '';
    $city = trim((string)($body['city'] ?? ''));
    if (mb_strlen($name) < 3 || mb_strlen($name) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190 || !auth_valid_phone($phone) || mb_strlen($city) > 100) {
        api_error(422, 'بيانات الملف الشخصي غير صالحة.');
    }
    $other = auth_customer_by_email($db, $email);
    if ($other && (int)$other['customer_id'] !== (int)$customer['customer_id']) {
        api_error(409, 'هذا البريد مستعمل في حساب آخر.');
    }
    $reserved = api_prepare($db, 'SELECT email FROM agencies WHERE email=? UNION SELECT email FROM staff_accounts WHERE email=? LIMIT 1');
    $reserved->execute([$email, $email]);
    if ($reserved->fetchColumn()) {
        api_error(409, 'هذا البريد مخصص لحساب داخلي.');
    }
    $parts = preg_split('/\s+/', $name, 2) ?: [$name, '-'];
    if (mb_strlen($parts[0]) > 80 || mb_strlen($parts[1] ?? '-') > 80) {
        api_error(422, 'الاسم الأول أو اسم العائلة طويل جداً.');
    }
    try {
        $db->beginTransaction();
        $q = api_prepare($db, 'UPDATE customers SET first_name=?,last_name=?,email=?,phone=? WHERE customer_id=?');
        $q->execute([$parts[0], $parts[1] ?? '-', $email, $phone !== '' ? $phone : null, (int)$customer['customer_id']]);
        if ($city !== '') {
            $address = api_prepare($db, 'SELECT address_id FROM customer_addresses WHERE customer_id=? AND is_default=TRUE LIMIT 1');
            $address->execute([(int)$customer['customer_id']]);
            $addressId = $address->fetchColumn();
            if ($addressId) {
                api_prepare($db, 'UPDATE customer_addresses SET city=? WHERE address_id=?')->execute([$city, (int)$addressId]);
            } else {
                api_prepare($db, 'INSERT INTO customer_addresses(customer_id,label,street,city,country,is_default) VALUES(?,?,?,?,?,TRUE)')
                    ->execute([(int)$customer['customer_id'], 'المنزل', 'غير محدد', $city, 'الجزائر']);
            }
        }
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi profile update failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ بيانات الملف الشخصي.');
    }
    $q = api_prepare($db, 'SELECT * FROM customers WHERE customer_id=?');
    $q->execute([(int)$customer['customer_id']]);
    api_out(200, ['ok' => true, 'user' => api_public_user($db, $q->fetch())]);
}

if ($action === 'change_password') {
    $current = (string)($body['current'] ?? '');
    $next = (string)($body['next'] ?? '');
    if (!api_valid_password($next)) {
        api_error(422, 'كلمة المرور الجديدة يجب أن تكون بين 8 و72 حرفاً.');
    }
    if (!empty($_SESSION['customer_id'])) {
        $account = api_require_customer($db);
        if (!password_verify($current, (string)$account['password_hash'])) {
            api_error(401, 'كلمة المرور الحالية غير صحيحة.');
        }
        $hash = api_password_hash($next);
        api_prepare($db, 'UPDATE customers SET password_hash=? WHERE customer_id=?')->execute([$hash, (int)$account['customer_id']]);
        api_revoke_tokens($db, 'customer', (string)$account['customer_id']);
        $_SESSION['customer_password_fingerprint'] = api_fingerprint($hash);
        api_out(200, ['ok' => true]);
    }
    if (!empty($_SESSION['agency_id'])) {
        $account = api_require_agency($db);
        if (!password_verify($current, (string)$account['password_hash'])) {
            api_error(401, 'كلمة المرور الحالية غير صحيحة.');
        }
        $hash = api_password_hash($next);
        api_prepare($db, 'UPDATE agency_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE agency_id=?')->execute([$hash, (string)$account['agency_id']]);
        api_revoke_tokens($db, 'agency', (string)$account['agency_id']);
        $_SESSION['agency_password_fingerprint'] = api_fingerprint($hash);
        api_out(200, ['ok' => true]);
    }
    if (!empty($_SESSION['staff_id'])) {
        $account = api_require_staff($db);
        if (!password_verify($current, (string)$account['password_hash'])) {
            api_error(401, 'كلمة المرور الحالية غير صحيحة.');
        }
        $hash = api_password_hash($next);
        api_prepare($db, 'UPDATE staff_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE staff_id=?')->execute([$hash, (string)$account['staff_id']]);
        api_revoke_tokens($db, 'staff', (string)$account['staff_id']);
        $_SESSION['staff_password_fingerprint'] = api_fingerprint($hash);
        api_out(200, ['ok' => true]);
    }
    api_error(401, 'سجّل الدخول أولاً.');
}

if ($action === 'recovery_request' || $action === 'recovery_status') {
    recovery_handle_public($db, $body, $action, 'account_recovery');
}

if ($action === 'reset_password') {
    $email = api_email($body['email'] ?? '');
    $password = (string)($body['password'] ?? '');
    api_rate_limit('account_reset', $email . '|' . ($_SERVER['REMOTE_ADDR'] ?? ''), 5, 900);
    if (!api_valid_password($password)) {
        api_error(422, 'كلمة المرور الجديدة يجب أن تكون بين 8 و72 حرفاً.');
    }
    $token = $body['token'] ?? $body['code'] ?? '';
    $info = api_token_account($db, $token, 'recovery');
    if (!$info) {
        api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
    }
    $type = (string)$info['account_type'];
    $id = (string)$info['account_id'];
    try {
        // Tokens issued before admin review, or for another request, are invalid.
        if (!recovery_token_is_approved($db, $info, $token, $email)) {
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        $hash = api_password_hash($password);
        // Consume the token, change the password and revoke old links together.
        $db->beginTransaction();
        if ($type === 'customer') {
            $q = api_prepare($db, 'SELECT * FROM customers WHERE customer_id=? AND email=? LIMIT 1 FOR UPDATE');
            $q->execute([(int)$id, $email]);
            $account = $q->fetch();
            if (!$account || empty($account['password_hash'])) {
                $db->rollBack();
                api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
            }
            api_consume_token($db, 'customer', $id, 'recovery', $token);
            api_prepare($db, 'UPDATE customers SET password_hash=? WHERE customer_id=?')->execute([$hash, (int)$id]);
            api_revoke_tokens($db, 'customer', $id);
            $db->commit();
            api_out(200, ['ok' => true, 'kind' => 'user']);
        }
        if ($type === 'staff') {
            $q = api_prepare($db, 'SELECT * FROM staff_accounts WHERE staff_id=? AND email=? AND active=TRUE LIMIT 1 FOR UPDATE');
            $q->execute([$id, $email]);
            $account = $q->fetch();
            if (!$account || empty($account['password_hash'])) {
                $db->rollBack();
                api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
            }
            api_consume_token($db, 'staff', $id, 'recovery', $token);
            api_prepare($db, 'UPDATE staff_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE staff_id=?')->execute([$hash, $id]);
            api_revoke_tokens($db, 'staff', $id);
            $db->commit();
            api_out(200, ['ok' => true, 'kind' => $account['role'] === 'admin' ? 'admin' : 'station']);
        }
        if ($type === 'agency') {
            $q = api_prepare($db, 'SELECT a.*,x.password_hash FROM agencies a JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.agency_id=? AND a.email=? LIMIT 1 FOR UPDATE');
            $q->execute([$id, $email]);
            $account = $q->fetch();
            if (!$account || empty($account['password_hash'])) {
                $db->rollBack();
                api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
            }
            api_consume_token($db, 'agency', $id, 'recovery', $token);
            api_prepare($db, 'UPDATE agency_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE agency_id=?')->execute([$hash, $id]);
            api_revoke_tokens($db, 'agency', $id);
            $db->commit();
            api_out(200, ['ok' => true, 'kind' => 'agency']);
        }
        $db->rollBack();
        api_error(400, 'الرابط أو الرمز غير صالح.', 'invalid_token');
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi password reset failed: ' . $e->getMessage());
        api_error(500, 'تعذر تغيير كلمة المرور. حاول مرة أخرى.');
    }
}

if ($action === 'pay_booking') {
    $customer = api_require_customer($db);
    api_release_session_lock();
    try {
        $booking = booking_pay($db, $customer, $body);
        api_out(200, ['ok' => true, 'booking' => $booking]);
    } catch (BookingException $e) {
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        error_log('Tariqi customer payment failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ الدفع. حاول مرة أخرى.');
    }
}

if ($action === 'add_booking') {
    $customer = api_require_customer($db);
    // The booking transaction does not write session data; do not hold the
    // session file lock while waiting for the agency's booking row lock.
    api_release_session_lock();
    $bookingInput = $body['booking'] ?? [];
    if (!is_array($bookingInput)) {
        api_error(422, 'بيانات الحجز غير صالحة.', 'invalid_booking');
    }
    try {
        $booking = booking_create($db, $customer, $bookingInput);
        api_out(201, ['ok' => true, 'booking' => $booking, 'ref' => $booking['ref']]);
    } catch (BookingException $e) {
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (PDOException $e) {
        error_log('Tariqi booking insert failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ الحجز. حاول مرة أخرى.');
    } catch (Throwable $e) {
        error_log('Tariqi booking failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ الحجز. حاول مرة أخرى.');
    }
}

api_error(400, 'عملية غير معروفة.');
