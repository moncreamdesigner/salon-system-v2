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
