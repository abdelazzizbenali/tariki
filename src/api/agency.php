<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/recovery.php';

$db = api_db();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && ($_GET['action'] ?? '') === 'status') {
    api_out(200, ['ok' => true]);
}
$body = api_input();
$action = (string)($body['action'] ?? ($body['action'] ?? $_GET['action'] ?? ''));

function agency_by_email(PDO $db, string $email): array|false
{
    $q = api_prepare($db,
        'SELECT a.*,x.password_hash FROM agencies a JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.email=? LIMIT 1'
    );
    $q->execute([$email]);
    return $q->fetch();
}

function agency_activation_response(PDO $db, array $agency, string $password): void
{
    $hash = api_password_hash($password);
    api_prepare($db, 'UPDATE agency_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE agency_id=?')
        ->execute([$hash, (string)$agency['agency_id']]);
    api_revoke_tokens($db, 'agency', (string)$agency['agency_id']);
    api_out(200, ['ok' => true]);
}

if ($action === 'status') {
    api_out(200, ['ok' => true]);
}

if ($action === 'login') {
    api_rate_limit('agency_login', (string)($body['email'] ?? ''), 8, 900);
    $agency = agency_by_email($db, api_email($body['email'] ?? ''));
    if (!$agency || empty($agency['password_hash']) || !password_verify((string)($body['password'] ?? ''), (string)$agency['password_hash'])) {
        api_error(401, 'البريد أو كلمة المرور غير صحيحة أو الحساب غير مفعّل.', 'invalid_login');
    }
    if (($agency['status'] ?? '') !== 'approved') {
        api_error(403, 'حساب الوكالة غير معتمد أو موقوف.', 'agency_inactive');
    }
    api_set_agency_session($agency);
    api_out(200, ['ok' => true, 'agency' => api_public_agency($agency)]);
}

if ($action === 'activate') {
    api_rate_limit('agency_activate', (string)($body['email'] ?? ''), 5, 900);
    $agency = agency_by_email($db, api_email($body['email'] ?? ''));
    $password = (string)($body['password'] ?? '');
    if (!$agency || ($agency['status'] ?? '') !== 'approved') {
        api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
    }
    if (!api_valid_password($password)) {
        api_error(422, 'كلمة المرور يجب أن تكون بين 8 و72 حرفاً.');
    }
    if (!empty($agency['password_hash'])) {
        api_error(409, 'الحساب مفعّل مسبقاً.');
    }
    api_consume_token($db, 'agency', (string)$agency['agency_id'], 'activation', $body['token'] ?? '');
    agency_activation_response($db, $agency, $password);
}

if ($action === 'reset') {
    $email = api_email($body['email'] ?? '');
    $password = (string)($body['password'] ?? '');
    $token = $body['token'] ?? $body['code'] ?? '';
    api_rate_limit('agency_reset', $email, 5, 900);
    if (!api_valid_password($password)) {
        api_error(422, 'كلمة المرور الجديدة يجب أن تكون بين 8 و72 حرفاً.');
    }
    $agency = agency_by_email($db, $email);
    $info = api_token_account($db, $token, 'recovery');
    if (!$agency || empty($agency['password_hash']) || !$info ||
        (string)$info['account_type'] !== 'agency' || (string)$info['account_id'] !== (string)$agency['agency_id']) {
        api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
    }
    try {
        if (!recovery_token_is_approved($db, $info, $token, $email)) {
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        $hash = api_password_hash($password);
        $db->beginTransaction();
        $q = api_prepare($db, 'SELECT a.*,x.password_hash FROM agencies a JOIN agency_accounts x ON x.agency_id=a.agency_id WHERE a.agency_id=? AND a.email=? LIMIT 1 FOR UPDATE');
        $q->execute([(string)$agency['agency_id'], $email]);
        $account = $q->fetch();
        if (!$account || empty($account['password_hash'])) {
            $db->rollBack();
            api_error(400, 'الرابط أو الرمز غير صالح أو منتهي الصلاحية.', 'invalid_token');
        }
        api_consume_token($db, 'agency', (string)$account['agency_id'], 'recovery', $token);
        api_prepare($db, 'UPDATE agency_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE agency_id=?')
            ->execute([$hash, (string)$account['agency_id']]);
        api_revoke_tokens($db, 'agency', (string)$account['agency_id']);
        $db->commit();
        api_out(200, ['ok' => true]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi agency password reset failed: ' . $e->getMessage());
        api_error(500, 'تعذر تغيير كلمة المرور. حاول مرة أخرى.');
    }
}

if ($action === 'recovery_request' || $action === 'recovery_status') {
    recovery_handle_public($db, $body, $action, 'agency_recovery');
}

$agency = api_require_agency($db);

if ($action === 'logout') {
    api_clear_agency_session();
    session_regenerate_id(true);
    api_out(200, ['ok' => true]);
}

if ($action === 'change_password') {
    if (!password_verify((string)($body['current'] ?? ''), (string)$agency['password_hash'])) {
        api_error(401, 'كلمة المرور الحالية غير صحيحة.');
    }
    $next = (string)($body['next'] ?? '');
    if (!api_valid_password($next)) {
        api_error(422, 'كلمة المرور الجديدة يجب أن تكون بين 8 و72 حرفاً.');
    }
    $hash = api_password_hash($next);
    api_prepare($db, 'UPDATE agency_accounts SET password_hash=?,recovery_hash=NULL,recovery_salt=NULL WHERE agency_id=?')
        ->execute([$hash, (string)$agency['agency_id']]);
    api_revoke_tokens($db, 'agency', (string)$agency['agency_id']);
    $_SESSION['agency_password_fingerprint'] = api_fingerprint($hash);
    api_out(200, ['ok' => true]);
}

if ($action === 'load') {
    $id = (string)$agency['agency_id'];
    $q = api_prepare($db, 'SELECT details_json FROM agency_trip_rules WHERE agency_id=?');
    $q->execute([$id]);
    $rules = array_map(fn(array $row) => json_decode((string)$row['details_json'], true), $q->fetchAll());
    $q = api_prepare($db, 'SELECT trip_date,from_city,to_city,trip_key,reason,created_at FROM agency_trip_blocks WHERE agency_id=?');
    $q->execute([$id]);
    $blocks = array_map(fn(array $row) => [
        'date' => $row['trip_date'], 'from' => $row['from_city'], 'to' => $row['to_city'],
        'id' => $row['trip_key'], 'agencyId' => $id, 'reason' => $row['reason'], 'at' => $row['created_at'],
    ], $q->fetchAll());
    $q = api_prepare($db, 'SELECT booking_json FROM agency_bookings WHERE agency_id=? ORDER BY created_at DESC');
    $q->execute([$id]);
    $bookings = array_map(fn(array $row) => json_decode((string)$row['booking_json'], true), $q->fetchAll());
    api_out(200, [
        'ok' => true,
        'rules' => $rules,
        'blocks' => $blocks,
        'bookings' => $bookings,
        'agency' => array_merge(api_public_agency($agency), ['phone' => $agency['phone'] ?? '']),
    ]);
}

function agency_normalize_rule(array $input, array $agency): array
{
    $id = (string)($input['id'] ?? '');
    $from = (string)($input['from'] ?? '');
    $to = (string)($input['to'] ?? '');
    $depart = $input['depart'] ?? null;
    $price = $input['price'] ?? null;
    $seats = $input['seats'] ?? null;
    $days = $input['days'] ?? [];
    $validFrom = (string)($input['validFrom'] ?? '');
    $validUntil = (string)($input['validUntil'] ?? '');
    $className = trim((string)($input['className'] ?? 'عادية'));
    $cities = booking_cities();
    $capacities = ['train' => 48, 'bus' => 40, 'taxi' => 8];
    $type = (string)$agency['transport_type'];
    if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id) || str_starts_with($id, 'builtin-') ||
        !isset($cities[$from], $cities[$to]) || $from === $to) {
        throw new InvalidArgumentException('بيانات الجدول أو المسار غير صالحة.');
    }
    if (!is_int($depart) && !(is_string($depart) && ctype_digit($depart))) {
        throw new InvalidArgumentException('وقت الانطلاق غير صالح.');
    }
    $depart = (int)$depart;
    if ($depart > 1439 || !is_numeric($price) || (float)$price < 0 || (float)$price > 1000000) {
        throw new InvalidArgumentException('السعر أو وقت الانطلاق غير صالح.');
    }
    if (!is_int($seats) && !(is_string($seats) && ctype_digit($seats))) {
        throw new InvalidArgumentException('عدد المقاعد غير صالح.');
    }
    $seats = (int)$seats;
    if ($seats < 1 || $seats > $capacities[$type]) {
        throw new InvalidArgumentException('عدد المقاعد خارج سعة المركبة.');
    }
    if (!is_array($days) || $days === []) {
        throw new InvalidArgumentException('اختر يوماً واحداً على الأقل.');
    }
    $normalizedDays = [];
    foreach ($days as $day) {
        if (!is_int($day) && !(is_string($day) && ctype_digit($day))) {
            throw new InvalidArgumentException('يوم التشغيل غير صالح.');
        }
        $day = (int)$day;
        if ($day < 0 || $day > 6 || isset($normalizedDays[$day])) {
            throw new InvalidArgumentException('أيام التشغيل مكررة أو غير صالحة.');
        }
        $normalizedDays[$day] = $day;
    }
    $normalizedDays = array_values($normalizedDays);
    sort($normalizedDays);
    foreach ([$validFrom, $validUntil] as $date) {
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new InvalidArgumentException('تاريخ تشغيل الجدول غير صالح.');
        }
    }
    if ($validFrom !== '' && $validUntil !== '' && $validUntil < $validFrom) {
        throw new InvalidArgumentException('تاريخ النهاية قبل تاريخ البداية.');
    }
    if (mb_strlen($className) > 80) {
        throw new InvalidArgumentException('اسم الدرجة طويل جداً.');
    }
    return [
        'id' => $id,
        'agencyId' => (string)$agency['agency_id'],
        'operator' => (string)$agency['name'],
        'type' => $type,
        'from' => $from,
        'to' => $to,
        'depart' => $depart,
        'price' => (float)$price,
        'seats' => $seats,
        'days' => $normalizedDays,
        'active' => !empty($input['active']),
        'className' => $className,
        'validFrom' => $validFrom,
        'validUntil' => $validUntil,
    ];
}

if ($action === 'save_rules') {
    $inputRules = $body['rules'] ?? [];
    if (!is_array($inputRules)) {
        api_error(422, 'قائمة الجداول غير صالحة.');
    }
    try {
        $rules = [];
        $ids = [];
        foreach ($inputRules as $input) {
            if (!is_array($input)) {
                throw new InvalidArgumentException('جدول غير صالح.');
            }
            $rule = agency_normalize_rule($input, $agency);
            if (isset($ids[$rule['id']])) {
                throw new InvalidArgumentException('معرّف الجدول مكرر.');
            }
            $ids[$rule['id']] = true;
            $rules[] = $rule;
        }
        $db->beginTransaction();
        $lock = api_prepare($db, 'SELECT agency_id FROM agencies WHERE agency_id=? FOR UPDATE');
        $lock->execute([(string)$agency['agency_id']]);
        $owner = api_prepare($db, 'SELECT agency_id FROM agency_trip_rules WHERE rule_id=?');
        foreach ($rules as $rule) {
            $owner->execute([$rule['id']]);
            $ownerId = $owner->fetchColumn();
            if ($ownerId && (string)$ownerId !== (string)$agency['agency_id']) {
                throw new InvalidArgumentException('معرّف الجدول مستعمل لوكالة أخرى.');
            }
        }
        api_prepare($db, 'DELETE FROM agency_trip_rules WHERE agency_id=?')->execute([(string)$agency['agency_id']]);
        $q = api_prepare($db,
            'INSERT INTO agency_trip_rules(rule_id,agency_id,from_city,to_city,departure_min,price,seats,active,days_json,details_json) ' .
            'VALUES(?,?,?,?,?,?,?,?,?,?)'
        );
        foreach ($rules as $rule) {
            $q->execute([
                $rule['id'], $rule['agencyId'], $rule['from'], $rule['to'], $rule['depart'], $rule['price'],
                $rule['seats'], $rule['active'] ? 1 : 0, json_encode($rule['days']),
                json_encode($rule, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
        }
        $db->commit();
        api_out(200, ['ok' => true, 'rules' => $rules]);
    } catch (InvalidArgumentException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error(422, $e->getMessage());
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi save rules failed: ' . $e->getMessage());
        api_error(500, 'تعذر حفظ جداول الرحلات.');
    }
}

function agency_normalize_block(array $input, array $agency): array
{
    $date = (string)($input['date'] ?? '');
    $from = (string)($input['from'] ?? '');
    $to = (string)($input['to'] ?? '');
    $tripKey = (string)($input['id'] ?? $input['tripKey'] ?? '');
    $reason = trim((string)($input['reason'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !isset(booking_cities()[$from], booking_cities()[$to]) || $from === $to ||
        !preg_match('/^[A-Za-z0-9_-]{1,100}$/', $tripKey)) {
        throw new InvalidArgumentException('بيانات الحجب غير صالحة.');
    }
    if (mb_strlen($reason) > 255) {
        throw new InvalidArgumentException('سبب الإلغاء طويل جداً.');
    }
    return ['agencyId' => (string)$agency['agency_id'], 'date' => $date, 'from' => $from, 'to' => $to, 'id' => $tripKey, 'reason' => $reason];
}

function agency_trip_owned(PDO $db, array $agency, array $block): bool
{
    $tripKey = $block['id'];
    if (str_starts_with($tripKey, 'rule-')) {
        $ruleId = substr($tripKey, 5);
        $q = api_prepare($db, 'SELECT rule_id FROM agency_trip_rules WHERE rule_id=? AND agency_id=? AND from_city=? AND to_city=?');
        $q->execute([$ruleId, (string)$agency['agency_id'], $block['from'], $block['to']]);
        return (bool)$q->fetchColumn();
    }
    if (!str_starts_with($tripKey, 'builtin-') ||
        !preg_match('/^builtin-(train|bus|taxi)-([a-z]+)-([a-z]+)-(\d+)-(\d+)$/', $tripKey, $matches)) {
        return false;
    }
    $catalog = booking_builtin_catalog();
    $type = $matches[1];
    $operatorIndex = (int)$matches[4];
    $slot = booking_builtin_slot($catalog[$type], $operatorIndex);
    $operator = $slot['operator'] ?? null;
    $expectedDepart = $slot['depart'] ?? null;
    $railValid = $type !== 'train' || (in_array($matches[2], $catalog[$type]['rail'], true) && in_array($matches[3], $catalog[$type]['rail'], true));
    return $operator !== null && $expectedDepart !== null && (int)$matches[5] === $expectedDepart && $railValid &&
        $agency['name'] === $operator && $agency['transport_type'] === $type &&
        $matches[2] === $block['from'] && $matches[3] === $block['to'];
}

if ($action === 'save_blocks') {
    // Bulk replacement cannot safely infer which bookings were cancelled by a
    // removed block. Use the transactional single-trip operations instead.
    api_error(403, 'لا يمكن استبدال عمليات الحجب دفعة واحدة. استخدم cancel_trip وrestore_trip.');
}

if ($action === 'cancel_trip') {
    try {
        $block = agency_normalize_block($body, $agency);
        if (!agency_trip_owned($db, $agency, $block)) {
            throw new InvalidArgumentException('لا يمكن إلغاء رحلة لا تملكها الوكالة.');
        }
        $db->beginTransaction();
        $lock = api_prepare($db, 'SELECT agency_id FROM agencies WHERE agency_id=? FOR UPDATE');
        $lock->execute([(string)$agency['agency_id']]);
        api_prepare($db, 'INSERT INTO agency_trip_blocks(agency_id,trip_date,from_city,to_city,trip_key,reason) VALUES(?,?,?,?,?,?) ON CONFLICT DO NOTHING')
            ->execute([(string)$agency['agency_id'], $block['date'], $block['from'], $block['to'], $block['id'], $block['reason'] !== '' ? $block['reason'] : null]);
        $q = api_prepare($db, 'SELECT booking_ref,booking_json FROM agency_bookings WHERE agency_id=? FOR UPDATE');
        $q->execute([(string)$agency['agency_id']]);
        $count = 0;
        $update = api_prepare($db, 'UPDATE agency_bookings SET booking_json=? WHERE booking_ref=?');
        foreach ($q->fetchAll() as $row) {
            $booking = json_decode((string)$row['booking_json'], true);
            if (!is_array($booking) || ($booking['status'] ?? '') !== 'confirmed') {
                continue;
            }
            $trip = $booking['trip'] ?? [];
            if (
                (string)($trip['id'] ?? '') === $block['id'] && (string)($trip['date'] ?? '') === $block['date'] &&
                (string)($trip['from'] ?? '') === $block['from'] && (string)($trip['to'] ?? '') === $block['to']
            ) {
                $booking['status'] = 'cancelled';
                $booking['cancelledAt'] = date(DATE_ATOM);
                $booking['cancelledBy'] = 'agency';
                $booking['cancelReason'] = $block['reason'] !== '' ? $block['reason'] : 'إلغاء الرحلة من الوكالة';
                $update->execute([json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string)$row['booking_ref']]);
                $count++;
            }
        }
        $db->commit();
        api_out(200, ['ok' => true, 'cancelled' => $count]);
    } catch (InvalidArgumentException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error(422, $e->getMessage());
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error(500, 'تعذر إلغاء الرحلة.');
    }
}

if ($action === 'restore_trip') {
    try {
        $block = agency_normalize_block($body, $agency);
        if (!agency_trip_owned($db, $agency, $block)) {
            throw new InvalidArgumentException('لا يمكن استعادة رحلة لا تملكها الوكالة.');
        }
        $db->beginTransaction();
        // Use the same agency -> booking lock order as booking creation and
        // cancellation, then restore only bookings cancelled by this trip action.
        $lock = api_prepare($db, 'SELECT agency_id FROM agencies WHERE agency_id=? FOR UPDATE');
        $lock->execute([(string)$agency['agency_id']]);
        $delete = api_prepare($db, 'DELETE FROM agency_trip_blocks WHERE agency_id=? AND trip_date=? AND from_city=? AND to_city=? AND trip_key=?');
        $delete->execute([(string)$agency['agency_id'], $block['date'], $block['from'], $block['to'], $block['id']]);
        $q = api_prepare($db, 'SELECT booking_ref,booking_json FROM agency_bookings WHERE agency_id=? FOR UPDATE');
        $q->execute([(string)$agency['agency_id']]);
        $restored = 0;
        $update = api_prepare($db, 'UPDATE agency_bookings SET booking_json=? WHERE booking_ref=?');
        foreach ($q->fetchAll() as $row) {
            $booking = json_decode((string)$row['booking_json'], true);
            $trip = is_array($booking) ? ($booking['trip'] ?? []) : [];
            if (!is_array($booking) || ($booking['status'] ?? '') !== 'cancelled' ||
                ($booking['cancelledBy'] ?? '') !== 'agency' || !is_array($trip) ||
                (string)($trip['id'] ?? '') !== $block['id'] || (string)($trip['date'] ?? '') !== $block['date'] ||
                (string)($trip['from'] ?? '') !== $block['from'] || (string)($trip['to'] ?? '') !== $block['to']) {
                continue;
            }
            $booking['status'] = 'confirmed';
            unset($booking['cancelledAt'], $booking['cancelledBy'], $booking['cancelReason'], $booking['cancellation']);
            $update->execute([json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (string)$row['booking_ref']]);
            $restored++;
        }
        $db->commit();
        api_out(200, ['ok' => true, 'restored' => $restored]);
    } catch (InvalidArgumentException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error(422, $e->getMessage());
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi restore trip failed: ' . $e->getMessage());
        api_error(500, 'تعذر استعادة الرحلة.');
    }
}

if ($action === 'save_bookings') {
    api_error(403, 'لا يمكن استبدال حجوزات الوكالة عبر هذا endpoint. استخدم cancel_trip.');
}

api_error(400, 'عملية غير معروفة.');
