<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

class BookingException extends RuntimeException
{
    public int $status;
    public string $errorCode;

    public function __construct(int $status, string $message, string $code = 'booking_error')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->errorCode = $code;
    }
}

function booking_fail(int $status, string $message, string $code = 'booking_error'): void
{
    throw new BookingException($status, $message, $code);
}

function booking_cities(): array
{
    // Keep server-side distance calculations aligned with shared/js/data.js.
    return [
        'alger' => [36.7538, 3.0588], 'oran' => [35.6971, -0.6308],
        'constantine' => [36.3650, 6.6147], 'annaba' => [36.9000, 7.7667],
        'setif' => [36.1900, 5.4100], 'bejaia' => [36.7509, 5.0567],
        'tlemcen' => [34.8783, -1.3150], 'sba' => [35.1899, -0.6309],
        'blida' => [36.4700, 2.8300], 'tizi' => [36.7118, 4.0459],
        'biskra' => [34.8500, 5.7333], 'skikda' => [36.8762, 6.9067],
        'batna' => [35.5559, 6.1741], 'chlef' => [36.1653, 1.3345],
        'mostaganem' => [35.9312, 0.0892], 'jijel' => [36.8200, 5.7667],
        'bouira' => [36.3733, 3.9000], 'medea' => [36.2675, 2.7500],
        'tebessa' => [35.4000, 8.1200], 'djelfa' => [34.6700, 3.2500],
        'laghouat' => [33.8000, 2.8833], 'ghardaia' => [32.4900, 3.6700],
        'ouargla' => [31.9500, 5.3167],
    ];
}

function booking_road_km(array $from, array $to): int
{
    $radius = 6371;
    $dLat = deg2rad($to[0] - $from[0]);
    $dLng = deg2rad($to[1] - $from[1]);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($from[0])) * cos(deg2rad($to[0])) * sin($dLng / 2) ** 2;
    return (int)round(2 * $radius * asin(sqrt($a)) * 1.25);
}

function booking_rule_id(array $trip): string
{
    $id = (string)($trip['id'] ?? $trip['ruleId'] ?? '');
    if (str_starts_with($id, 'rule-')) {
        $id = substr($id, 5);
    }
    if (!preg_match('/^[A-Za-z0-9_-]{1,80}$/', $id)) {
        booking_fail(422, 'معرّف الرحلة غير صالح.', 'invalid_trip');
    }
    return $id;
}

function booking_rule_runs_on_date(array $rule, array $details, string $date): bool
{
    $days = json_decode((string)($rule['days_json'] ?? '[]'), true);
    if (!is_array($days)) {
        return false;
    }
    $travelDate = DateTimeImmutable::createFromFormat(
        '!Y-m-d',
        $date,
        new DateTimeZone('Africa/Algiers')
    );
    if (!$travelDate || !in_array((int)$travelDate->format('w'), array_map('intval', $days), true)) {
        return false;
    }
    $validFrom = (string)($details['validFrom'] ?? '');
    $validUntil = (string)($details['validUntil'] ?? '');
    return ($validFrom === '' || $date >= $validFrom) && ($validUntil === '' || $date <= $validUntil);
}

function booking_builtin_catalog(): array
{
    return [
        'train' => [
            'operators' => ['القطار السريع', 'خطوط الشمال الكبرى', 'قطار الهضاب'],
            'slots' => [330, 480, 690, 870, 1065], 'speed' => 90, 'rate' => 3.2, 'capacity' => 48,
            'rail' => ['alger', 'oran', 'constantine', 'annaba', 'setif', 'bejaia', 'tlemcen', 'sba', 'blida', 'tizi', 'biskra', 'skikda', 'batna', 'chlef'],
        ],
        'bus' => [
            'operators' => ['حافلات الأطلس', 'شركة النجمة للنقل', 'رحلات الهضاب', 'نقل الساحل'],
            'slots' => [270, 360, 450, 540, 660, 780, 930, 1080, 1260], 'speed' => 65, 'rate' => 2.6, 'capacity' => 40,
        ],
        'taxi' => [
            'operators' => ['وفاق الأجرة الجماعية', 'تاكسي الشمال', 'رفقة للنقل الجماعي'],
            'slots' => [300, 420, 570, 720, 840, 990], 'speed' => 75, 'rate' => 3.6, 'capacity' => 8,
        ],
    ];
}

function booking_builtin_slot(array $config, int $slotIndex): ?array
{
    if ($slotIndex < 0 || $slotIndex >= count($config['slots']) || $config['operators'] === []) {
        return null;
    }
    return [
        'operator' => $config['operators'][$slotIndex % count($config['operators'])],
        'depart' => $config['slots'][$slotIndex],
    ];
}

function booking_builtin_rule(PDO $db, array $trip, string $id): array
{
    if (!preg_match('/^builtin-(train|bus|taxi)-([a-z]+)-([a-z]+)-(\d+)-(\d+)$/', $id, $matches)) {
        booking_fail(422, 'معرّف الرحلة غير صالح.', 'invalid_trip');
    }
    $type = $matches[1];
    $from = $matches[2];
    $to = $matches[3];
    $operatorIndex = (int)$matches[4];
    $depart = (int)$matches[5];
    $catalog = booking_builtin_catalog();
    $config = $catalog[$type];
    $cities = booking_cities();
    $slot = booking_builtin_slot($config, $operatorIndex);
    if (!isset($cities[$from], $cities[$to]) || $from === $to || $slot === null) {
        booking_fail(422, 'رحلة العرض غير صالحة.', 'invalid_trip');
    }
    if ($type === 'train' && (!in_array($from, $config['rail'], true) || !in_array($to, $config['rail'], true))) {
        booking_fail(422, 'القطار غير متاح بين هاتين المدينتين.', 'invalid_trip');
    }
    if ($depart !== $slot['depart']) {
        booking_fail(422, 'وقت رحلة العرض غير صالح.', 'invalid_trip');
    }
    $operator = $slot['operator'];
    foreach (['from' => $from, 'to' => $to, 'type' => $type, 'depart' => $depart, 'operator' => $operator] as $field => $expected) {
        if (array_key_exists($field, $trip) && (string)$trip[$field] !== (string)$expected) {
            booking_fail(422, 'بيانات رحلة العرض لا تطابق الجدول الثابت.', 'invalid_trip');
        }
    }
    $date = (string)($trip['date'] ?? '');
    $timezone = new DateTimeZone('Africa/Algiers');
    $travelDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
    $errors = DateTimeImmutable::getLastErrors();
    if (!$travelDate || ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) || $travelDate->format('Y-m-d') !== $date) {
        booking_fail(422, 'تاريخ الرحلة غير صالح.', 'invalid_date');
    }
    $now = new DateTimeImmutable('now', $timezone);
    if ($date < $now->format('Y-m-d') || $date > $now->modify('+90 days')->format('Y-m-d')) {
        booking_fail(422, 'تاريخ الحجز خارج النافذة المسموحة.', 'invalid_date');
    }
    if ($date === $now->format('Y-m-d') && $depart <= ((int)$now->format('H') * 60 + (int)$now->format('i')) + 20) {
        booking_fail(422, 'انطلق وقت هذه الرحلة.', 'trip_unavailable');
    }

    $q = api_prepare($db, "SELECT * FROM agencies WHERE name=? AND transport_type=? AND status='approved' LIMIT 1");
    $q->execute([$operator, $type]);
    $agency = $q->fetch();
    if (!$agency) {
        booking_fail(404, 'مشغّل الرحلة غير متاح.', 'trip_unavailable');
    }
    // Match the exact route, transport type and departure time. An unrelated
    // agency rule must not make every built-in trip for this operator invalid.
    $q = api_prepare($db,
        'SELECT r.details_json,r.days_json FROM agency_trip_rules r ' .
        'JOIN agencies a ON a.agency_id=r.agency_id ' .
        'WHERE r.agency_id=? AND r.active=TRUE AND r.from_city=? AND r.to_city=? ' .
        'AND r.departure_min=? AND a.transport_type=?'
    );
    $q->execute([(string)$agency['agency_id'], $from, $to, $depart, $type]);
    foreach ($q->fetchAll() as $rule) {
        $details = json_decode((string)$rule['details_json'], true);
        if (!is_array($details)) {
            $details = [];
        }
        if (booking_rule_runs_on_date($rule, $details, $date)) {
            booking_fail(409, 'تم استبدال رحلة العرض بجدول الوكالة.', 'trip_unavailable');
        }
    }
    $block = api_prepare($db,
        'SELECT block_id FROM agency_trip_blocks WHERE agency_id=? AND trip_date=? AND from_city=? AND to_city=? AND trip_key=? LIMIT 1'
    );
    $block->execute([(string)$agency['agency_id'], $date, $from, $to, $id]);
    if ($block->fetchColumn()) {
        booking_fail(409, 'تم إلغاء هذه الرحلة.', 'trip_blocked');
    }
    $km = booking_road_km($cities[$from], $cities[$to]);
    $price = max(150, (int)round($km * $config['rate'] * 0.92 / 10) * 10);
    $rule = [
        'rule_id' => $id, 'agency_id' => (string)$agency['agency_id'],
        'from_city' => $from, 'to_city' => $to, 'departure_min' => $depart,
        'price' => $price, 'seats' => $config['capacity'], 'active' => 1,
        'agency_transport_type' => $type, 'operator_name' => $operator,
    ];
    return [
        'rule' => $rule,
        'details' => ['className' => $type === 'train' ? 'درجة ثانية' : 'عادية'],
        'ruleId' => $id,
        'date' => $date,
        'builtin' => true,
    ];
}

function booking_rule(PDO $db, array $trip): array
{
    $ruleId = booking_rule_id($trip);
    if (str_starts_with($ruleId, 'builtin-')) {
        return booking_builtin_rule($db, $trip, $ruleId);
    }
    $q = api_prepare($db,
        'SELECT r.*, a.name AS operator_name, a.status AS agency_status, ' .
        'a.transport_type AS agency_transport_type FROM agency_trip_rules r ' .
        'JOIN agencies a ON a.agency_id=r.agency_id WHERE r.rule_id=? LIMIT 1'
    );
    $q->execute([$ruleId]);
    $rule = $q->fetch();
    if (!$rule || !(int)$rule['active'] || ($rule['agency_status'] ?? '') !== 'approved') {
        booking_fail(404, 'الرحلة غير متاحة.', 'trip_unavailable');
    }

    $details = json_decode((string)$rule['details_json'], true);
    if (!is_array($details)) {
        $details = [];
    }
    $expected = [
        'from' => (string)$rule['from_city'],
        'to' => (string)$rule['to_city'],
        'depart' => (int)$rule['departure_min'],
        'type' => (string)$rule['agency_transport_type'],
    ];
    foreach (['from', 'to', 'depart', 'type'] as $field) {
        if (array_key_exists($field, $trip) && (string)$trip[$field] !== (string)$expected[$field]) {
            booking_fail(422, 'بيانات الرحلة لا تطابق الجدول المحفوظ.', 'invalid_trip');
        }
    }

    $date = (string)($trip['date'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        booking_fail(422, 'تاريخ الرحلة غير صالح.', 'invalid_date');
    }
    $timezone = new DateTimeZone('Africa/Algiers');
    try {
        $travelDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$travelDate || ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) || $travelDate->format('Y-m-d') !== $date) {
            booking_fail(422, 'تاريخ الرحلة غير صالح.', 'invalid_date');
        }
        $now = new DateTimeImmutable('now', $timezone);
    } catch (Exception $e) {
        booking_fail(422, 'تاريخ الرحلة غير صالح.', 'invalid_date');
    }
    if ($date === $now->format('Y-m-d') && (int)$rule['departure_min'] <= ((int)$now->format('H') * 60 + (int)$now->format('i')) + 20) {
        booking_fail(409, 'انطلق وقت هذه الرحلة.', 'trip_unavailable');
    }
    if ($date < $now->format('Y-m-d') || $date > $now->modify('+90 days')->format('Y-m-d')) {
        booking_fail(422, 'تاريخ الحجز خارج النافذة المسموحة.', 'invalid_date');
    }
    if (array_key_exists('date', $trip) && (string)$trip['date'] !== $date) {
        booking_fail(422, 'تاريخ الرحلة غير صالح.', 'invalid_date');
    }
    $days = json_decode((string)$rule['days_json'], true);
    if (!is_array($days) || !in_array((int)$travelDate->format('w'), array_map('intval', $days), true)) {
        booking_fail(422, 'الرحلة غير مجدولة في هذا اليوم.', 'trip_unavailable');
    }
    $validFrom = (string)($details['validFrom'] ?? '');
    $validUntil = (string)($details['validUntil'] ?? '');
    if (($validFrom !== '' && $date < $validFrom) || ($validUntil !== '' && $date > $validUntil)) {
        booking_fail(422, 'الرحلة خارج فترة تشغيل الجدول.', 'trip_unavailable');
    }

    $block = api_prepare($db,
        'SELECT block_id FROM agency_trip_blocks ' .
        'WHERE agency_id=? AND trip_date=? AND from_city=? AND to_city=? AND trip_key=? LIMIT 1'
    );
    $block->execute([(string)$rule['agency_id'], $date, (string)$rule['from_city'], (string)$rule['to_city'], 'rule-' . $ruleId]);
    if ($block->fetchColumn()) {
        booking_fail(409, 'تم إلغاء هذه الرحلة.', 'trip_blocked');
    }

    return ['rule' => $rule, 'details' => $details, 'ruleId' => $ruleId, 'date' => $date];
}

function booking_occupied_seats(PDO $db, array $rule, string $date): array
{
    $expectedTripId = str_starts_with((string)$rule['rule_id'], 'builtin-')
        ? (string)$rule['rule_id'] : 'rule-' . (string)$rule['rule_id'];
    // Restrict both the trip and the projected columns in PostgreSQL. Only seat
    // arrays cross into PHP; passenger manifests are not needed for validation.
    $q = api_prepare($db,
        "SELECT booking_json->'seats' AS seats FROM agency_bookings " .
        "WHERE agency_id=? AND (booking_json->>'status' IS NULL OR booking_json->>'status'<>'cancelled') " .
        "AND booking_json->'trip'->>'id'=? AND booking_json->'trip'->>'date'=? " .
        "AND booking_json->'trip'->>'from'=? AND booking_json->'trip'->>'to'=?"
    );
    $q->execute([
        (string)$rule['agency_id'], $expectedTripId, $date,
        (string)$rule['from_city'], (string)$rule['to_city'],
    ]);
    $occupied = [];
    foreach ($q->fetchAll() as $row) {
        $seats = json_decode((string)$row['seats'], true);
        if (!is_array($seats)) {
            continue;
        }
        foreach ($seats as $seat) {
            if (is_int($seat) || (is_string($seat) && ctype_digit($seat))) {
                $occupied[(int)$seat] = true;
            }
        }
    }
    return array_map('intval', array_keys($occupied));
}

function booking_trip_from_rule(array $rule, array $details, string $date, array $occupied = []): array
{
    $cities = booking_cities();
    $from = (string)$rule['from_city'];
    $to = (string)$rule['to_city'];
    if (!isset($cities[$from], $cities[$to])) {
        booking_fail(422, 'مدينة الرحلة غير معروفة.', 'invalid_trip');
    }
    $type = (string)$rule['agency_transport_type'];
    $speeds = ['train' => 90, 'bus' => 65, 'taxi' => 75];
    $capacities = ['train' => 48, 'bus' => 40, 'taxi' => 8];
    if (!isset($speeds[$type], $capacities[$type])) {
        booking_fail(422, 'نوع النقل غير صالح.', 'invalid_trip');
    }
    $km = booking_road_km($cities[$from], $cities[$to]);
    $duration = max(30, (int)round($km / $speeds[$type] * 60 / 5) * 5);
    $depart = (int)$rule['departure_min'];
    $arriveRaw = $depart + $duration;
    $capacity = $capacities[$type];
    $seatCount = min($capacity, max(1, (int)$rule['seats']));
    $occupied = array_values(array_unique(array_map('intval', $occupied)));
    if ($seatCount < $capacity) {
        // Seats beyond the agency allocation are unavailable.
        $occupied = array_merge($occupied, range($seatCount + 1, $capacity));
    }
    $occupied = array_values(array_unique(array_filter($occupied, fn(int $seat) => $seat >= 1 && $seat <= $capacity)));
    sort($occupied);
    $taken = array_fill_keys($occupied, true);
    $freeSeats = 0;
    for ($seat = 1; $seat <= $seatCount; $seat++) {
        if (!isset($taken[$seat])) {
            $freeSeats++;
        }
    }
    $arriveDate = $arriveRaw >= 1440 ? (new DateTimeImmutable($date . 'T12:00:00'))->modify('+1 day')->format('Y-m-d') : $date;
    $builtin = str_starts_with((string)$rule['rule_id'], 'builtin-');
    return [
        'id' => $builtin ? (string)$rule['rule_id'] : 'rule-' . (string)$rule['rule_id'],
        'ruleId' => $builtin ? '' : (string)$rule['rule_id'],
        'agencyId' => (string)$rule['agency_id'],
        'type' => $type,
        'operator' => (string)$rule['operator_name'],
        'className' => (string)($details['className'] ?? 'عادية'),
        'from' => $from,
        'to' => $to,
        'date' => $date,
        'depart' => $depart,
        'arrive' => $arriveRaw % 1440,
        'nextDay' => $arriveRaw >= 1440,
        'arriveDate' => $arriveDate,
        'duration' => $duration,
        'km' => $km,
        'price' => (float)$rule['price'],
        'total' => $capacity,
        'allocatedSeats' => $seatCount,
        'occupied' => $occupied,
        'freeSeats' => $freeSeats,
    ];
}

function booking_normalize_input(array $input, array $customer): array
{
    if (!isset($input['trip']) || !is_array($input['trip'])) {
        booking_fail(422, 'بيانات الرحلة غير مكتملة.', 'invalid_booking');
    }
    $seats = $input['seats'] ?? [];
    if (!is_array($seats) || count($seats) < 1 || count($seats) > 6) {
        booking_fail(422, 'اختر بين مقعد واحد وستة مقاعد.', 'invalid_seats');
    }
    $normalizedSeats = [];
    foreach ($seats as $seat) {
        if (!is_int($seat) && !(is_string($seat) && ctype_digit($seat))) {
            booking_fail(422, 'رقم المقعد غير صالح.', 'invalid_seats');
        }
        $seat = (int)$seat;
        if ($seat < 1 || isset($normalizedSeats[$seat])) {
            booking_fail(422, 'المقاعد مكررة أو غير صالحة.', 'invalid_seats');
        }
        $normalizedSeats[$seat] = $seat;
    }
    $normalizedSeats = array_values($normalizedSeats);
    sort($normalizedSeats);

    $passengers = $input['passengers'] ?? [];
    if (!is_array($passengers) || count($passengers) !== count($normalizedSeats)) {
        booking_fail(422, 'بيانات الركاب غير مكتملة.', 'invalid_passengers');
    }
    $bySeat = [];
    foreach ($passengers as $passenger) {
        if (!is_array($passenger)) {
            booking_fail(422, 'بيانات الركاب غير صالحة.', 'invalid_passengers');
        }
        $seat = $passenger['seat'] ?? null;
        if (!is_int($seat) && !(is_string($seat) && ctype_digit($seat))) {
            booking_fail(422, 'مقعد الراكب غير صالح.', 'invalid_passengers');
        }
        $name = trim((string)($passenger['name'] ?? ''));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120 || isset($bySeat[(int)$seat])) {
            booking_fail(422, 'اسم الراكب أو مقعده غير صالح.', 'invalid_passengers');
        }
        $bySeat[(int)$seat] = ['name' => $name, 'seat' => (int)$seat];
    }
    $normalizedPassengers = [];
    foreach ($normalizedSeats as $seat) {
        if (!isset($bySeat[$seat])) {
            booking_fail(422, 'يجب أن يطابق كل راكب مقعداً.', 'invalid_passengers');
        }
        $normalizedPassengers[] = $bySeat[$seat];
    }

    $contact = $input['contact'] ?? [];
    if (!is_array($contact)) {
        $contact = [];
    }
    $phone = preg_replace('/[\s.\-]/', '', (string)($contact['phone'] ?? '')) ?? '';
    if ($phone === '') {
        $phone = preg_replace('/[\s.\-]/', '', (string)($customer['phone'] ?? '')) ?? '';
    }
    if (!preg_match('/^(0|\+213|00213)[567]\d{8}$/', $phone)) {
        booking_fail(422, 'أدخل رقم هاتف جزائرياً صحيحاً.', 'invalid_contact');
    }
    $email = api_email($contact['email'] ?? '');
    if ($email === '') {
        $email = api_email($customer['email'] ?? '');
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        booking_fail(422, 'بريد الاتصال غير صالح.', 'invalid_contact');
    }
    $payment = (string)($input['payment'] ?? 'cash');
    if (!in_array($payment, ['cash', 'cib', 'edahabia'], true)) {
        booking_fail(422, 'طريقة الدفع غير صالحة.', 'invalid_payment');
    }

    return [
        'trip' => $input['trip'],
        'seats' => $normalizedSeats,
        'passengers' => $normalizedPassengers,
        'contact' => ['phone' => $phone, 'email' => $email],
        'payment' => $payment,
    ];
}

function booking_new_ref(PDO $db): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $ref = 'TR-';
        for ($i = 0; $i < 6; $i++) {
            $ref .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $q = api_prepare($db, 'SELECT booking_ref FROM agency_bookings WHERE booking_ref=?');
        $q->execute([$ref]);
        if (!$q->fetchColumn()) {
            return $ref;
        }
    }
    booking_fail(503, 'تعذر توليد مرجع الحجز. حاول مرة أخرى.', 'reference_error');
}

function booking_create(PDO $db, array $customer, array $input): array
{
    $normalized = booking_normalize_input($input, $customer);
    $settings = api_management_payload($db, 'settings', []);
    if (!is_array($settings)) {
        $settings = [];
    }
    $enabledPayments = $settings['payments'] ?? null;
    if (is_array($enabledPayments)) {
        $enabledPayments = array_keys(array_filter($enabledPayments, fn($enabled) => !empty($enabled)));
        if ($enabledPayments === []) {
            $enabledPayments = ['cash'];
        }
    } else {
        $enabledPayments = ['cash', 'cib', 'edahabia'];
    }
    if (!in_array($normalized['payment'], $enabledPayments, true)) {
        booking_fail(422, 'طريقة الدفع غير مفعّلة حالياً.', 'invalid_payment');
    }
    // Resolve the agency before taking the transaction lock.
    $resolved = booking_rule($db, $normalized['trip']);
    $agencyId = (string)$resolved['rule']['agency_id'];

    $db->beginTransaction();
    try {
        // All booking writers lock this row, serializing seat allocation per agency.
        $lock = api_prepare($db, 'SELECT agency_id FROM agencies WHERE agency_id=? FOR UPDATE');
        $lock->execute([$agencyId]);
        if (!$lock->fetchColumn()) {
            booking_fail(404, 'الوكالة غير موجودة.', 'agency_unavailable');
        }
        // Re-read after locking so a concurrent schedule update cannot bypass validation.
        $resolved = booking_rule($db, $normalized['trip']);
        $rule = $resolved['rule'];
        $date = $resolved['date'];
        $occupied = booking_occupied_seats($db, $rule, $date);
        $trip = booking_trip_from_rule($rule, $resolved['details'], $date, $occupied);
        $available = $trip['freeSeats'];
        if (count($normalized['seats']) > $available) {
            booking_fail(409, 'لم تعد هناك مقاعد كافية في هذه الرحلة.', 'seats_unavailable');
        }
        foreach ($normalized['seats'] as $seat) {
            if ($seat > (int)$trip['allocatedSeats'] || $seat > (int)$trip['total'] || in_array($seat, $occupied, true)) {
                booking_fail(409, 'أحد المقاعد محجوز بالفعل. اختر مقاعد أخرى.', 'seats_unavailable');
            }
        }

        $subtotal = round((float)$trip['price'] * count($normalized['seats']), 2);
        $settings = api_management_payload($db, 'settings', []);
        $serviceFee = is_array($settings) && isset($settings['serviceFee']) && is_numeric($settings['serviceFee'])
            ? (float)$settings['serviceFee'] : null;
        $fee = $serviceFee !== null && $serviceFee >= 0 && $serviceFee <= 20
            ? round($subtotal * $serviceFee / 100, 2)
            : 50 * count($normalized['seats']);
        $total = round($subtotal + $fee, 2);
        $ref = booking_new_ref($db);
        $createdAt = date(DATE_ATOM);
        // Electronic bookings start unpaid; the owner can complete payment from confirmation.
        $booking = [
            'ref' => $ref,
            'status' => 'confirmed',
            'createdAt' => $createdAt,
            'trip' => $trip,
            'seats' => $normalized['seats'],
            'passengers' => $normalized['passengers'],
            'contact' => $normalized['contact'],
            'payment' => $normalized['payment'],
            'paymentStatus' => 'unpaid',
            'fee' => $fee,
            'total' => $total,
        ];
        $q = api_prepare($db,
            'INSERT INTO agency_bookings(booking_ref,agency_id,customer_id,booking_json) VALUES(?,?,?,?)'
        );
        $q->execute([
            $ref,
            $agencyId,
            (int)$customer['customer_id'],
            json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $db->commit();
        return $booking;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function booking_pay(PDO $db, array $customer, array $input): array
{
    $ref = isset($input['ref']) && is_scalar($input['ref']) ? trim((string)$input['ref']) : '';
    $cardNumber = isset($input['cardNumber']) && is_scalar($input['cardNumber']) ? trim((string)$input['cardNumber']) : '';
    if ($ref === '' || mb_strlen($ref) > 80) {
        booking_fail(422, 'مرجع الحجز غير صالح.', 'invalid_booking');
    }
    // The payment flow accepts any non-empty card number. Only a short suffix is
    // retained for the owner's receipt; the full number and security code are not stored.
    if ($cardNumber === '' || mb_strlen($cardNumber) > 128) {
        booking_fail(422, 'أدخل رقم البطاقة.', 'invalid_card');
    }

    $db->beginTransaction();
    try {
        $q = api_prepare($db, 'SELECT booking_json FROM agency_bookings WHERE booking_ref=? AND customer_id=? FOR UPDATE');
        $q->execute([$ref, (int)$customer['customer_id']]);
        $raw = $q->fetchColumn();
        if (!$raw) {
            booking_fail(404, 'الحجز غير موجود.');
        }
        $booking = json_decode((string)$raw, true);
        if (!is_array($booking)) {
            booking_fail(404, 'الحجز غير موجود.');
        }
        if (($booking['status'] ?? '') === 'cancelled') {
            booking_fail(409, 'لا يمكن الدفع لحجز ملغى.');
        }
        if (!in_array($booking['payment'] ?? '', ['cib', 'edahabia'], true)) {
            booking_fail(422, 'طريقة الدفع المختارة لا تدعم الدفع الإلكتروني.', 'invalid_payment');
        }
        if (($booking['status'] ?? '') !== 'confirmed') {
            booking_fail(409, 'لا يمكن إتمام الدفع لحجز في حالته الحالية.');
        }
        // Repeating a submission is safe and returns the already saved payment.
        if (($booking['paymentStatus'] ?? '') === 'paid') {
            $db->commit();
            return $booking;
        }

        $digits = preg_replace('/\D+/', '', $cardNumber);
        $booking['paymentStatus'] = 'paid';
        $booking['paidAt'] = date(DATE_ATOM);
        $booking['paidBy'] = 'customer';
        $booking['paymentReference'] = 'PAY-' . strtoupper(api_random_token(8));
        if ($digits !== '') {
            $booking['paymentCardLast4'] = substr($digits, -4);
        } else {
            unset($booking['paymentCardLast4']);
        }
        api_prepare($db, 'UPDATE agency_bookings SET booking_json=? WHERE booking_ref=? AND customer_id=?')
            ->execute([
                json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $ref,
                (int)$customer['customer_id'],
            ]);
        $db->commit();
        return $booking;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function booking_departure_timestamp(array $booking): ?int
{
    $trip = $booking['trip'] ?? [];
    $date = (string)($trip['date'] ?? '');
    $depart = (int)($trip['depart'] ?? -1);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $depart < 0 || $depart > 1439) {
        return null;
    }
    try {
        $departure = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i',
            $date . ' ' . sprintf('%02d:%02d', intdiv($depart, 60), $depart % 60),
            new DateTimeZone('Africa/Algiers')
        );
        return $departure ? $departure->getTimestamp() : null;
    } catch (Exception $e) {
        return null;
    }
}
