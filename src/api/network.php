<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/booking.php';

$db = api_db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function network_empty_payload(): array
{
    return [
        'ok' => true,
        'complaints' => [],
        'routes' => [],
        'agencies' => [],
        'rules' => [],
        'blocks' => [],
        'seatOccupancy' => [],
        'own' => [],
        'authenticated' => false,
        'user' => null,
        'settings' => null,
    ];
}

function network_own_bookings(PDO $db, int $customerId): array
{
    $q = api_prepare($db, 'SELECT booking_json FROM agency_bookings WHERE customer_id=? ORDER BY created_at DESC');
    $q->execute([$customerId]);
    return array_values(array_filter(array_map(
        fn(array $row) => json_decode((string)$row['booking_json'], true),
        $q->fetchAll()
    ), 'is_array'));
}

function network_filter_complaints(array $complaints, int $customerId): array
{
    return array_values(array_filter($complaints, fn($complaint) =>
        is_array($complaint) && (string)($complaint['userId'] ?? '') === (string)$customerId
    ));
}

if ($method === 'POST') {
    $body = api_input();
    $action = (string)($body['action'] ?? '');
    $customer = api_require_customer($db);
    // These POST actions only read the session; their database row locks provide
    // concurrency control without holding the session file lock.
    api_release_session_lock();

    if ($action === 'complaint') {
        $text = trim((string)($body['text'] ?? ''));
        $subject = trim((string)($body['subject'] ?? ''));
        if (mb_strlen($text) < 10 || mb_strlen($text) > 5000 || $subject === '' || mb_strlen($subject) > 160) {
            api_error(422, 'أكمل بيانات الرسالة (موضوع من 160 حرفاً ورسالة من 10 إلى 5000 حرف).');
        }
        try {
            $db->beginTransaction();
            api_prepare($db, "INSERT INTO management_records(record_key,payload) VALUES('complaints','[]') ON CONFLICT DO NOTHING")->execute();
            $q = api_prepare($db, "SELECT payload FROM management_records WHERE record_key='complaints' FOR UPDATE");
            $q->execute();
            $rows = json_decode((string)$q->fetchColumn(), true);
            if (!is_array($rows)) {
                $rows = [];
            }
            $now = date(DATE_ATOM);
            $rows[] = [
                'id' => api_random_token(10),
                'userId' => (string)$customer['customer_id'],
                'subject' => $subject,
                'status' => 'new',
                'createdAt' => $now,
                'messages' => [['from' => 'user', 'text' => $text, 'at' => $now]],
            ];
            api_save_management_payload($db, 'complaints', $rows);
            $db->commit();
            api_out(201, ['ok' => true]);
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('Tariqi complaint failed: ' . $e->getMessage());
            api_error(500, 'تعذر حفظ الشكوى. حاول مرة أخرى.');
        }
    }

    if ($action !== 'cancel') {
        api_error(400, 'عملية غير معروفة.');
    }

    $ref = (string)($body['ref'] ?? '');
    try {
        $db->beginTransaction();
        // Lock the owned row so two cancellation requests cannot both refund it.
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
            booking_fail(409, 'هذا الحجز ملغى مسبقاً.');
        }
        if (($booking['status'] ?? '') !== 'confirmed') {
            booking_fail(409, 'لا يمكن إلغاء هذا الحجز في حالته الحالية.');
        }
        $departure = booking_departure_timestamp($booking);
        if ($departure === null || $departure <= time()) {
            booking_fail(409, 'انطلق وقت الرحلة ولم يعد الإلغاء ممكناً.');
        }

        $settings = api_management_payload($db, 'settings', []);
        if (!is_array($settings)) {
            $settings = [];
        }
        $policy = (string)($settings['cancelPolicy'] ?? 'flexible');
        if (!in_array($policy, ['flexible', 'moderate', 'strict'], true)) {
            $policy = 'flexible';
        }
        $window = $settings['cancelWindowHours'] ?? 24;
        if (!is_numeric($window) || (int)$window < 0 || (int)$window > 720) {
            $window = 24;
        }
        $window = (int)$window;
        $cutoff = $departure - $window * 3600;
        if ($policy === 'strict') {
            $refundRate = 0;
            if ($departure <= time()) {
                booking_fail(409, 'انطلق وقت الرحلة ولم يعد الإلغاء ممكناً.');
            }
        } else {
            $refundRate = $policy === 'flexible' ? 100 : 50;
            if ($cutoff <= time()) {
                booking_fail(409, 'انتهت مهلة الإلغاء المجاني لهذه الرحلة. تواصل مع الوكالة.');
            }
        }
        $total = is_numeric($booking['total'] ?? null) ? max(0, (float)$booking['total']) : 0;
        $refundAmount = round($total * $refundRate / 100, 2);
        $paid = ($booking['paymentStatus'] ?? '') === 'paid';
        $booking['status'] = 'cancelled';
        $booking['cancelledAt'] = date(DATE_ATOM);
        $booking['cancelledBy'] = 'customer';
        $booking['cancelReason'] = 'إلغاء الحجز من المسافر';
        $booking['cancellation'] = [
            'policy' => $policy,
            'refundRate' => $refundRate,
            'refundAmount' => $refundAmount,
            'refundStatus' => $paid ? 'pending' : 'not_applicable',
        ];
        api_prepare($db, 'UPDATE agency_bookings SET booking_json=? WHERE booking_ref=? AND customer_id=?')
            ->execute([
                json_encode($booking, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $ref,
                (int)$customer['customer_id'],
            ]);
        $db->commit();
        api_out(200, ['ok' => true, 'booking' => $booking, 'cancellation' => $booking['cancellation']]);
    } catch (BookingException $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        api_error($e->status, $e->getMessage(), $e->errorCode);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Tariqi cancellation failed: ' . $e->getMessage());
        api_error(500, 'تعذر إلغاء الحجز. حاول مرة أخرى.');
    }
}

if ($method !== 'GET') {
    api_error(405, 'الطريقة غير مدعومة.');
}

// A missing/invalid customer session must not prevent public schedule search.
$hadCustomerSession = !empty($_SESSION['customer_id']);
$customer = api_optional_customer($db);
// Keep the lock when an invalid session was cleared so that cleanup persists.
if ($customer || !$hadCustomerSession) {
    api_release_session_lock();
}

// Scoped responses keep the same shape for App.refreshNetwork while avoiding
// unrelated schedule, booking, and management data on account-focused pages.
$scope = $_GET['scope'] ?? '';
if (!is_string($scope)) {
    api_error(400, 'نطاق البيانات غير صالح.');
}
$hasTicketRef = array_key_exists('ref', $_GET);
if ($hasTicketRef) {
    $scope = 'ticket';
}
$validScopes = ['session', 'checkout', 'bookings', 'help', 'ticket'];
if ($scope !== '' && !in_array($scope, $validScopes, true)) {
    api_error(400, 'نطاق البيانات غير صالح.');
}
if ($scope !== '') {
    $payload = network_empty_payload();
    if ($customer) {
        $customerId = (int)$customer['customer_id'];
        $payload['authenticated'] = true;
        $payload['user'] = api_public_user($db, $customer);
        if ($scope === 'checkout') {
            $settings = api_management_payload($db, 'settings', []);
            $payload['settings'] = is_array($settings) ? $settings : null;
        } elseif ($scope === 'bookings') {
            $payload['own'] = network_own_bookings($db, $customerId);
        } elseif ($scope === 'help') {
            $allComplaints = api_management_payload($db, 'complaints', []);
            $payload['complaints'] = network_filter_complaints(is_array($allComplaints) ? $allComplaints : [], $customerId);
        } elseif ($scope === 'ticket') {
            $ref = isset($_GET['ref']) && is_string($_GET['ref']) ? trim($_GET['ref']) : '';
            if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $ref)) {
                $q = api_prepare($db,
                    'SELECT booking_json FROM agency_bookings ' .
                    'WHERE booking_ref=? AND customer_id=? LIMIT 1'
                );
                $q->execute([$ref, $customerId]);
                $raw = $q->fetchColumn();
                $booking = $raw ? json_decode((string)$raw, true) : null;
                if (is_array($booking)) {
                    $payload['own'] = [$booking];
                }
            }
        }
    }
    api_out(200, $payload);
}

$agencies = $db->query('SELECT agency_id,name,status,transport_type FROM agencies')->fetchAll();
$agencies = array_map(fn(array $row) => [
    'id' => (string)$row['agency_id'],
    'name' => (string)$row['name'],
    'status' => (string)$row['status'],
    'type' => (string)$row['transport_type'],
], $agencies);
$rules = $db->query(
    "SELECT r.details_json FROM agency_trip_rules r JOIN agencies a ON a.agency_id=r.agency_id " .
    "WHERE r.active=TRUE AND a.status='approved'"
)->fetchAll();
$ruleFields = ['id', 'agencyId', 'operator', 'type', 'from', 'to', 'depart', 'price', 'seats', 'days', 'active', 'className', 'validFrom', 'validUntil'];
$rules = array_values(array_filter(array_map(function (array $row) use ($ruleFields) {
    $rule = json_decode((string)$row['details_json'], true);
    if (!is_array($rule)) {
        return null;
    }
    $public = [];
    foreach ($ruleFields as $field) {
        if (array_key_exists($field, $rule)) {
            $public[$field] = $rule[$field];
        }
    }
    return $public;
}, $rules)));
$blocks = $db->query('SELECT trip_date,from_city,to_city,trip_key FROM agency_trip_blocks')->fetchAll();
$blocks = array_map(fn(array $row) => [
    'date' => (string)$row['trip_date'],
    'from' => (string)$row['from_city'],
    'to' => (string)$row['to_city'],
    'id' => (string)$row['trip_key'],
], $blocks);

// Project only the trip identity and seat array. Passenger manifests, contact
// details, payment state, and booking references stay out of the application
// response while availability is assembled in PHP.
$occupiedMap = [];
$occupancyQuery = $db->query(
    "SELECT booking_json->'trip'->>'id' AS trip_id, " .
    "booking_json->'trip'->>'date' AS trip_date, " .
    "booking_json->'trip'->>'from' AS from_city, booking_json->'trip'->>'to' AS to_city, " .
    "booking_json->'seats' AS seats FROM agency_bookings " .
    "WHERE booking_json->>'status' IS NULL OR booking_json->>'status'<>'cancelled'"
);
foreach ($occupancyQuery->fetchAll() as $row) {
    $id = (string)$row['trip_id'];
    $date = (string)$row['trip_date'];
    $from = (string)$row['from_city'];
    $to = (string)$row['to_city'];
    if ($id === '' || $date === '' || $from === '' || $to === '') {
        continue;
    }
    $key = $id . '|' . $date . '|' . $from . '|' . $to;
    if (!isset($occupiedMap[$key])) {
        $occupiedMap[$key] = ['id' => $id, 'date' => $date, 'from' => $from, 'to' => $to, 'seats' => []];
    }
    $seats = json_decode((string)$row['seats'], true);
    if (!is_array($seats)) {
        continue;
    }
    foreach ($seats as $seat) {
        if ((is_int($seat) || (is_string($seat) && ctype_digit($seat))) && (int)$seat > 0) {
            $occupiedMap[$key]['seats'][(int)$seat] = true;
        }
    }
}
$seatOccupancy = array_values(array_map(function (array $entry) {
    $entry['seats'] = array_map('intval', array_keys($entry['seats']));
    sort($entry['seats']);
    return $entry;
}, $occupiedMap));

// Load the three JSON settings records together instead of making a separate
// database round trip for each one.
$management = [];
foreach ($db->query(
    "SELECT record_key,payload FROM management_records " .
    "WHERE record_key IN ('complaints','settings','routes')"
)->fetchAll() as $row) {
    $management[$row['record_key']] = json_decode((string)$row['payload'], true);
}

$own = [];
$complaints = [];
if ($customer) {
    $customerId = (int)$customer['customer_id'];
    $own = network_own_bookings($db, $customerId);
    $allComplaints = $management['complaints'] ?? [];
    $complaints = network_filter_complaints(is_array($allComplaints) ? $allComplaints : [], $customerId);
}
$settings = $management['settings'] ?? null;
$routes = $management['routes'] ?? [];
if (!is_array($routes)) {
    $routes = [];
}
$routes = array_values(array_filter(array_map(function ($route) {
    if (!is_array($route)) {
        return null;
    }
    return [
        'id' => (string)($route['id'] ?? ''),
        'from' => (string)($route['from'] ?? ''),
        'to' => (string)($route['to'] ?? ''),
        'km' => is_numeric($route['km'] ?? null) ? (float)$route['km'] : 0,
        'active' => !empty($route['active']),
        'prices' => is_array($route['prices'] ?? null) ? $route['prices'] : [],
    ];
}, $routes)));

api_out(200, [
    'ok' => true,
    'complaints' => $complaints,
    'routes' => $routes,
    'agencies' => $agencies,
    'rules' => $rules,
    'blocks' => $blocks,
    'seatOccupancy' => $seatOccupancy,
    'own' => $own,
    'authenticated' => $customer !== null,
    'user' => $customer ? api_public_user($db, $customer) : null,
    'settings' => is_array($settings) ? $settings : null,
]);
