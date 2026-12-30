<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/customer-entity-store.php';
require_once __DIR__ . '/customer-service-filters.php';

verify_same_origin();
$user = require_auth();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') json_response(['ok' => false], 405);
$branch = ($user['role'] ?? '') === 'salon';
$salon = trim((string)($user['salon'] ?? ''));
if ($branch && $salon === '') json_response(['ok' => false, 'message' => 'Салбарын эрх тодорхойгүй байна.'], 403);
$pdo = db();
if (!entity_projection_ready($pdo)) {
    json_response(['ok' => false, 'message' => 'Үйлчилгээний жагсаалт хараахан бэлэн биш байна.'], 503);
}

$filters = customer_service_filters($_GET);
if ($filters === null) json_response(['ok' => false, 'message' => 'Хайлтын огноо эсвэл утгыг шалгана уу.'], 422);
$today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d');
[$customerFilter, $customerParams] = customer_service_customer_conditions($filters, $today, $branch ? $salon : '');
$customerId = $_GET['customerId'] ?? '';
if (!is_string($customerId) || ($customerId !== '' && !preg_match('/^[1-9][0-9]{0,15}$/D', $customerId))) {
    json_response(['ok' => false, 'message' => 'Хэрэглэгчийн дугаар буруу байна.'], 422);
}
if ($customerId !== '') {
    $customerFilter .= ' AND c.customer_id = ?';
    $customerParams[] = $customerId;
}
$serviceIds = $_GET['serviceId'] ?? [];
if (!is_array($serviceIds) || count($serviceIds) > 30 || ($serviceIds && $customerId === '')) {
    json_response(['ok' => false, 'message' => 'Үйлчилгээний мэдээлэл буруу байна.'], 422);
}
foreach ($serviceIds as $id) {
    if (!is_string($id) || $id === '' || strlen($id) > 760 || str_contains($id, "\0")) {
        json_response(['ok' => false, 'message' => 'Үйлчилгээний мэдээлэл буруу байна.'], 422);
    }
}
if ($serviceIds) {
    $customerFilter .= ' AND s.service_id IN (' . implode(',', array_fill(0, count($serviceIds), '?')) . ')';
    array_push($customerParams, ...array_values($serviceIds));
}
[$dateFilter, $dateParams] = customer_service_date_conditions($filters, 'x.opened');
$pageSize = 30;
$page = max(1, min(100000, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;
$limit = $pageSize;
// Only the selected page and its total page count cross the wire. The service
// projection has the founding branch and a keyed lookup for visits/payments.
$scope = $branch ? ' AND s.salon = ?' : '';
$falseValues = "('','null','0','false')";
$courseKind = "(s.kind = 'course' OR (s.kind = '' AND LOWER(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.title'))) LIKE '%курс%'))";
$sql = "SELECT x.customer_id, x.service_id, x.display_name, x.phone, x.salon, x.opened, x.title, x.pending, x.target, x.done,
       COUNT(*) OVER () AS matched_count
FROM (
    SELECT s.customer_id, s.service_id, c.display_name, c.phone, s.salon,
        COALESCE(
            NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.registeredAt')), '^[0-9]{4}-[0-9]{2}-[0-9]{2}'), ''),
            NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.createdAt')), '^[0-9]{4}-[0-9]{2}-[0-9]{2}'), ''),
            DATE_FORMAT(s.service_date, '%Y-%m-%d')
        ) AS opened,
        COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.service')), 'null'),
                 NULLIF(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.title')), 'null'), '') AS title,
        CASE WHEN s.kind = 'single' THEN 1 ELSE 0 END AS pending,
        CASE WHEN $courseKind THEN COALESCE(
            NULLIF(CAST(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.visitsTotal')), '^[0-9]+$') AS UNSIGNED), 0),
            NULLIF(CAST(TRIM(SUBSTRING_INDEX(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.title')), '[0-9]+[[:space:]]*/[[:space:]]*[0-9]+'), '/', -1)) AS UNSIGNED), 0),
            NULLIF(CAST(REGEXP_SUBSTR(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.title')), '[0-9]+[[:space:]]*удаа'), '^[0-9]+') AS UNSIGNED), 0), 0
        ) ELSE 1 END AS target,
        CASE WHEN $courseKind THEN
            CASE WHEN JSON_TYPE(JSON_EXTRACT(s.payload, '$.visits')) = 'ARRAY' THEN (
                SELECT COUNT(DISTINCT CASE WHEN v.visit_number > 0 THEN CONCAT('n:', v.visit_number) ELSE v.visit_id END)
                FROM app_visit_entities v WHERE v.customer_id = s.customer_id AND v.service_id = s.service_id
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(v.payload, '$.deleted')), '') IN $falseValues
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(v.payload, '$.deletedAt')), '') IN $falseValues
            ) ELSE COALESCE(
                NULLIF(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.doneVisits')), '^[0-9]+$'), ''),
                CAST(REGEXP_SUBSTR(REGEXP_SUBSTR(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.title')), '[0-9]+[[:space:]]*/[[:space:]]*[0-9]+'), '^[0-9]+') AS UNSIGNED), 0
            ) END
        ELSE 0 END AS done
    FROM app_service_entities s
    JOIN app_customer_entities c ON c.customer_id = s.customer_id AND c.archived = 0
    WHERE COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.deleted')), '') IN $falseValues
      AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.deletedAt')), '') IN $falseValues
      AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.transferClosed')), '') IN $falseValues
      AND ($courseKind OR (
           s.kind = 'single'
           AND JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.prepaid')) = 'true'
           AND JSON_UNQUOTE(JSON_EXTRACT(s.payload, '$.prepaidPending')) = 'true'
           AND EXISTS (SELECT 1 FROM app_payment_entities p WHERE p.customer_id = s.customer_id
                       AND p.service_id = s.service_id AND p.amount > 0
                       AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(p.payload, '$.deleted')), '') IN $falseValues
                       AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(p.payload, '$.deletedAt')), '') IN $falseValues)
      ))$scope$customerFilter
) x
WHERE CAST(x.done AS UNSIGNED) < x.target$dateFilter
ORDER BY x.opened IS NULL, x.opened, x.customer_id, x.service_id
LIMIT $limit OFFSET $offset";

$query = $pdo->prepare($sql);
$query->execute([...($branch ? [$salon] : []), ...$customerParams, ...$dateParams]);
$items = $query->fetchAll(PDO::FETCH_ASSOC);
$totalPages = intdiv((int)($items[0]['matched_count'] ?? 0) + $pageSize - 1, $pageSize);
foreach ($items as $index => $item) unset($items[$index]['matched_count']);
json_response(['ok' => true, 'page' => $page, 'items' => $items, 'totalPages' => $totalPages, 'hasMore' => $page < $totalPages]);
