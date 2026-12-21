<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/customer-entity-store.php';

verify_same_origin();
$user = require_auth();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') json_response(['ok' => false], 405);
$branch = ($user['role'] ?? '') === 'salon';
$salon = trim((string)($user['salon'] ?? ''));
if ($branch && $salon === '') json_response(['ok' => false, 'message' => 'Салбарын эрх тодорхойгүй байна.'], 403);
$pdo = db();
if (!entity_projection_ready($pdo)) json_response(['ok' => false, 'message' => 'Үйлчилгээний жагсаалт хараахан бэлэн биш байна.'], 503);

$today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d');
$pageSize = 30;
$page = max(1, min(10000, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;
$limit = $pageSize + 1;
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
// Use actual service/visit dates, not profile creation or a course opening.
// Rank the first visit per customer after applying branch scope.
$sql = "WITH activity AS (
    SELECT s.customer_id, s.service_id, '' AS visit_id, s.salon, $title AS title,
           s.staff_name, 'single' AS kind, 0 AS visit_number, {$timestamp('s')} AS started
    FROM app_service_entities s
    WHERE s.service_date = ? AND s.kind = 'single' AND {$live('s')}
      AND COALESCE({$value('s', 'prepaidPending')}, '') IN ('','0','false')$singleScope
    UNION ALL
    SELECT v.customer_id, v.service_id, v.visit_id, v.salon, $title AS title,
           v.staff_name, 'course' AS kind, v.visit_number, {$timestamp('v')} AS started
    FROM app_visit_entities v
    JOIN app_service_entities s ON s.customer_id = v.customer_id AND s.service_id = v.service_id
    WHERE v.visit_date = ? AND s.kind = 'course' AND {$live('v')} AND {$live('s')}$visitScope
), local_time AS (
    SELECT activity.*,
           CASE WHEN RIGHT(started, 1) = 'Z'
                THEN DATE_ADD(REPLACE(LEFT(started, 19), 'T', ' '), INTERVAL 8 HOUR)
                ELSE REPLACE(LEFT(started, 19), 'T', ' ') END AS started_at
    FROM activity
), ranked AS (
    SELECT local_time.*,
           ROW_NUMBER() OVER (
               PARTITION BY customer_id
               ORDER BY started_at IS NULL, started_at, service_id, visit_id
           ) AS visit_rank
    FROM local_time
)
SELECT r.customer_id, c.display_name, c.phone, r.salon, r.title, r.staff_name,
       r.kind, r.visit_number, r.started_at
FROM ranked r
JOIN app_customer_entities c ON c.customer_id = r.customer_id AND c.archived = 0
WHERE r.visit_rank = 1
ORDER BY r.started_at IS NULL, r.started_at, r.customer_id
LIMIT $limit OFFSET $offset";
$query = $pdo->prepare($sql);
$query->execute($branch ? [$today, $salon, $today, $salon] : [$today, $today]);
$items = $query->fetchAll(PDO::FETCH_ASSOC);
$hasMore = count($items) > $pageSize;
if ($hasMore) array_pop($items);
json_response(['ok' => true, 'date' => $today, 'page' => $page, 'items' => $items, 'hasMore' => $hasMore]);
