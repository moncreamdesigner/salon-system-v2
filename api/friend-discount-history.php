<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/customer-entity-store.php';

verify_same_origin();
$user = require_auth();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') json_response(['ok' => false], 405);
$role = (string)($user['role'] ?? '');
$salon = trim((string)($user['salon'] ?? ''));
if (!in_array($role, ['admin', 'manager', 'salon'], true) || ($role === 'salon' && $salon === '')) json_response(['ok' => false], 403);
$pdo = db();
if (!entity_projection_ready($pdo)) json_response(['ok' => false, 'message' => 'Түүхийн өгөгдөл бэлэн биш байна.'], 503);

$page = max(1, min(100000, (int)($_GET['page'] ?? 1)));
$size = 20;
$limit = $size + 1;
$offset = ($page - 1) * $size;
$scope = $role === 'salon' ? ' AND s.salon = ?' : '';
$visitId = "JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.friendVisitId'))";
if (($_GET['flat'] ?? '') === '1') {
    $promotionId = "JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.promotionSnapshot.id'))";
    $historyDate = "CASE WHEN JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.promotionSnapshot.source')) = 'prepayment'
        THEN JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.promotionSnapshot.date')) ELSE s.service_date END";
    $clauses = ["s.kind IN ('single', 'course')", "($promotionId IS NOT NULL OR $visitId LIKE 'friend-%')"];
    $args = [];
    if ($role === 'salon') { $clauses[] = 's.salon = ?'; $args[] = $salon; }
    $from = (string)($_GET['from'] ?? '');
    $to = (string)($_GET['to'] ?? '');
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from)) { $clauses[] = "($historyDate) >= ?"; $args[] = $from; }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to)) { $clauses[] = "($historyDate) <= ?"; $args[] = $to; }
    $name = trim((string)($_GET['name'] ?? ''));
    $phone = trim((string)($_GET['phone'] ?? ''));
    $selection = (string)($_GET['selection'] ?? '');
    if ($name !== '') { $clauses[] = 'LOCATE(?, LOWER(c.display_name)) > 0'; $args[] = function_exists('mb_strtolower') ? mb_strtolower($name) : strtolower($name); }
    if ($phone !== '') { $clauses[] = 'LOCATE(?, c.phone) > 0'; $args[] = $phone; }
    if ($selection !== '') { $clauses[] = "COALESCE($promotionId, 'three-friends') = ?"; $args[] = $selection; }
    $where = implode(' AND ', $clauses);
    $query = $pdo->prepare("SELECT $historyDate AS history_date, s.salon, s.payload, c.display_name, c.phone
        FROM app_service_entities s LEFT JOIN app_customer_entities c ON c.customer_id = s.customer_id
        WHERE $where ORDER BY history_date DESC, s.customer_id DESC, s.service_id DESC LIMIT $limit OFFSET $offset");
    $query->execute($args);
    $rows = [];
    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $service = json_decode($row['payload'], true) ?: [];
        $snapshot = $service['promotionSnapshot'] ?? null;
        $applied = $snapshot ? ($snapshot['applied'] ?? false) : ($service['campaignDiscount']['id'] ?? '') === 'friend-visit';
        $rows[] = [
            'date' => $row['history_date'], 'branch' => $row['salon'], 'name' => $row['display_name'] ?: 'Нэргүй хэрэглэгч',
            'phone' => $row['phone'] ?? '', 'label' => $snapshot['name'] ?? '3 найз', 'service' => $service['service'] ?? $service['title'] ?? '',
            'percent' => $applied ? (int)($snapshot['percent'] ?? $service['campaignDiscount']['percent'] ?? 0) : 0,
            'amount' => $applied ? (float)($snapshot['amount'] ?? $service['campaignDiscountAmount'] ?? 0) : 0,
            'status' => !empty($service['deleted']) || !empty($service['deletedAt']) ? 'Үйлчилгээ устгасан' : ($applied ? 'Урамшуулал хэрэглэсэн' : 'Зарласан хямдрал үйлчилсэн'),
        ];
    }
    json_response(['ok' => true, 'rows' => array_slice($rows, 0, $size), 'hasMore' => count($rows) > $size]);
}
$query = $pdo->prepare("WITH history AS (
    SELECT s.service_id, s.customer_id, s.service_date, s.salon, s.payload, $visitId AS visit_id
    FROM app_service_entities s WHERE s.kind IN ('single', 'course')
    AND $visitId LIKE 'friend-%'$scope
), page_visits AS (
    SELECT visit_id, MAX(service_date) AS visit_date FROM history GROUP BY visit_id
    ORDER BY visit_date DESC, visit_id DESC LIMIT $limit OFFSET $offset
)
SELECT h.visit_id, h.salon, v.visit_date, c.display_name, h.payload FROM page_visits v
JOIN history h ON h.visit_id = v.visit_id LEFT JOIN app_customer_entities c ON c.customer_id = h.customer_id
ORDER BY v.visit_date DESC, h.visit_id DESC, c.display_name, h.service_id");
$query->execute($role === 'salon' ? [$salon] : []);
$groups = [];
foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
    $service = json_decode((string)$row['payload'], true) ?: [];
    $id = $row['visit_id'];
    if (!isset($groups[$id])) $groups[$id] = ['date' => $row['visit_date'], 'salon' => $row['salon'], 'people' => []];
    $groups[$id]['people'][] = [
        'name' => $row['display_name'] ?: 'Нэргүй хэрэглэгч',
        'title' => (string)($service['title'] ?? $service['service'] ?? ''),
        'discount' => (string)($service['campaignDiscount']['name'] ?? ''),
        'percent' => (float)($service['campaignDiscount']['percent'] ?? 0),
        'amount' => (float)($service['campaignDiscountAmount'] ?? 0),
        'removed' => !empty($service['deleted']) || !empty($service['deletedAt']),
    ];
}
json_response(['ok' => true, 'visits' => array_values(array_slice($groups, 0, $size)), 'hasMore' => count($groups) > $size]);
