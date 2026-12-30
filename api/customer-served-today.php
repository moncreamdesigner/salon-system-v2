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
if (!entity_projection_ready($pdo)) json_response(['ok' => false, 'message' => 'Үйлчилгээний жагсаалт хараахан бэлэн биш байна.'], 503);

$now = new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar'));
$today = $now->format('Y-m-d');
$filters = customer_service_filters($_GET);
if ($filters === null) json_response(['ok' => false, 'message' => 'Хайлтын огноо эсвэл утгыг шалгана уу.'], 422);
[$customerFilter, $customerParams] = customer_service_customer_conditions($filters, $today, $branch ? $salon : '');
$customerId = $_GET['customerId'] ?? '';
if (!is_string($customerId) || ($customerId !== '' && !preg_match('/^[1-9][0-9]{0,15}$/D', $customerId))) {
    json_response(['ok' => false, 'message' => 'Хэрэглэгчийн дугаар буруу байна.'], 422);
}
if ($customerId !== '') {
    $customerFilter .= ' AND c.customer_id = ?';
    $customerParams[] = $customerId;
}
[$singleDateFilter, $dateParams] = customer_service_date_conditions($filters, 's.service_date');
[$visitDateFilter] = customer_service_date_conditions($filters, 'v.visit_date');
$pageSize = 30;
$page = max(1, min(10000, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;
$limit = $pageSize;
$singleScope = $branch ? ' AND s.salon = ?' : '';
$visitScope = $branch ? ' AND v.salon = ?' : '';
$value = static fn(string $table, string $field): string =>
    "NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT($table.payload, '$.$field')), 'null'), '')";
$live = static fn(string $table): string =>
    "COALESCE({$value($table, 'deleted')}, '') IN ('','0','false')
      AND COALESCE({$value($table, 'deletedAt')}, '') IN ('','0','false')";
$timestamp = static function (string $table) use ($value): string {
    $fields = array_map(static fn(string $field): string =>
        "CASE WHEN {$value($table, $field)} REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}:[0-9]{2}'
              THEN {$value($table, $field)} END", ['performedAt', 'registeredAt', 'createdAt']);
    return 'COALESCE(' . implode(', ', $fields) . ')';
};
$title = "COALESCE({$value('s', 'service')}, {$value('s', 'title')}, '')";
$localTime = static fn(string $field): string => "CASE
    WHEN $field REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}:[0-9]{2}' THEN
        CASE WHEN RIGHT($field, 1) = 'Z' THEN DATE_ADD(REPLACE(LEFT($field, 19), 'T', ' '), INTERVAL 8 HOUR)
             ELSE REPLACE(LEFT($field, 19), 'T', ' ') END
    END";
// Use actual service/visit dates, not profile creation or a course opening.
// Since these records don't persist a separate completion flag, use the same
// activeUntil window as the active queue; older legacy rows may lack it.
$sql = "WITH eligible_customers AS (
    SELECT c.customer_id, c.display_name, c.phone FROM app_customer_entities c
    WHERE c.archived = 0$customerFilter
), activity AS (
    SELECT s.customer_id, s.service_id, '' AS visit_id, s.salon, $title AS title,
           s.staff_name, 'single' AS kind, 0 AS visit_number, s.service_date AS service_day,
           {$timestamp('s')} AS started, {$value('s', 'activeUntil')} AS active_until
    FROM app_service_entities s
    JOIN eligible_customers c ON c.customer_id = s.customer_id
    WHERE s.service_date <= ?$singleDateFilter AND s.kind = 'single' AND {$live('s')}
      AND COALESCE({$value('s', 'prepaidPending')}, '') IN ('','0','false')$singleScope
    UNION ALL
    SELECT v.customer_id, v.service_id, v.visit_id, v.salon, $title AS title,
           v.staff_name, 'course' AS kind, v.visit_number, v.visit_date AS service_day,
           {$timestamp('v')} AS started, {$value('v', 'activeUntil')} AS active_until
    FROM app_visit_entities v
    JOIN eligible_customers c ON c.customer_id = v.customer_id
    JOIN app_service_entities s ON s.customer_id = v.customer_id AND s.service_id = v.service_id
    WHERE v.visit_date <= ?$visitDateFilter AND s.kind = 'course' AND {$live('v')} AND {$live('s')}$visitScope
), local_time AS (
    SELECT activity.*, {$localTime('started')} AS recorded_at, {$localTime('active_until')} AS ends_at
    FROM activity
), completed AS (
    SELECT local_time.*, CASE WHEN DATE(recorded_at) = service_day THEN recorded_at END AS started_at
    FROM local_time
    WHERE ends_at <= ? OR (active_until IS NULL AND service_day < ?)
), ranked AS (
    SELECT completed.*,
           ROW_NUMBER() OVER (
               PARTITION BY customer_id
               ORDER BY service_day, started_at IS NULL, started_at, service_id, visit_id
           ) AS visit_rank
    FROM completed
)
SELECT r.customer_id, c.display_name, c.phone, r.salon, r.title, r.staff_name,
       r.kind, r.visit_number, r.service_day, r.started_at, COUNT(*) OVER () AS matched_count
FROM ranked r
JOIN eligible_customers c ON c.customer_id = r.customer_id
WHERE r.visit_rank = 1
ORDER BY r.service_day, r.started_at IS NULL, r.started_at, r.customer_id
LIMIT $limit OFFSET $offset";
$query = $pdo->prepare($sql);
$eventParams = [$today, ...$dateParams, ...($branch ? [$salon] : [])];
$query->execute([...$customerParams, ...$eventParams, ...$eventParams, $now->format('Y-m-d H:i:s'), $today]);
$items = $query->fetchAll(PDO::FETCH_ASSOC);
$totalPages = intdiv((int)($items[0]['matched_count'] ?? 0) + $pageSize - 1, $pageSize);
foreach ($items as $index => $item) unset($items[$index]['matched_count']);
json_response(['ok' => true, 'date' => $today, 'page' => $page, 'items' => $items, 'totalPages' => $totalPages, 'hasMore' => $page < $totalPages]);
