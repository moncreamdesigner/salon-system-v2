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
if (!entity_projection_ready($pdo)) json_response(['ok' => false, 'message' => 'Төлбөрийн жагсаалт хараахан бэлэн биш байна.'], 503);

$pageSize = 30;
$customerId = $_GET['customerId'] ?? '';
if (!is_string($customerId) || ($customerId !== '' && !preg_match('/^[1-9][0-9]{0,15}$/D', $customerId))) {
    json_response(['ok' => false, 'message' => 'Хэрэглэгчийн дугаар буруу байна.'], 422);
}
$page = max(1, min(10000, (int)($_GET['page'] ?? 1)));
$offset = ($page - 1) * $pageSize;
$limit = $pageSize;
$today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d');
$value = static fn(string $table, string $field): string =>
    "NULLIF(NULLIF(JSON_UNQUOTE(JSON_EXTRACT($table.payload, '$.$field')), 'null'), '')";
$live = static fn(string $table): string => "COALESCE({$value($table, 'deleted')}, '') IN ('','0','false')
    AND COALESCE({$value($table, 'deletedAt')}, '') IN ('','0','false')";
$serviceScope = $branch ? ' AND s.salon = ?' : '';
$customerScope = $customerId !== '' ? ' AND c.customer_id = ?' : '';
$legacySalon = "COALESCE({$value('c', 'currentTreatment.salon')}, c.registered_salon, '')";
$legacyScope = $branch ? " AND $legacySalon = ?" : '';
$timestamp = static function (string $table) use ($value): string {
    $choices = array_map(static fn(string $field): string => "CASE WHEN {$value($table, $field)}
        REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}[T ][0-9]{2}:[0-9]{2}:[0-9]{2}' THEN {$value($table, $field)} END",
        ['performedAt', 'registeredAt', 'createdAt']);
    return 'COALESCE(' . implode(', ', $choices) . ')';
};
$balance = "CAST({$value('s', 'balance')} AS DECIMAL(16,2))";
$legacyBalance = "CAST({$value('c', 'currentTreatment.paymentBalance')} AS DECIMAL(16,2))";
// First aggregate positive balances in scope; only customers with an unpaid
// amount participate in the historical visit lookup. Return no service payloads.
$sql = "WITH debts AS (
    SELECT s.customer_id, s.salon, SUM($balance) AS balance, MIN(s.service_date) AS first_balance_day
    FROM app_service_entities s
    JOIN app_customer_entities c ON c.customer_id = s.customer_id AND c.archived = 0
    WHERE $balance > 0 AND {$live('s')}
      AND COALESCE({$value('s', 'transferClosed')}, '') IN ('','0','false')$serviceScope$customerScope
    GROUP BY s.customer_id, s.salon
    UNION ALL
    SELECT c.customer_id, $legacySalon AS salon, $legacyBalance AS balance, NULL AS first_balance_day
    FROM app_customer_entities c
    WHERE c.archived = 0 AND $legacyBalance > 0$legacyScope$customerScope
      AND NOT EXISTS (SELECT 1 FROM app_service_entities h WHERE h.customer_id = c.customer_id)
), visits AS (
    SELECT s.customer_id, d.salon, s.service_date AS visit_day, {$timestamp('s')} AS stamp
    FROM debts d JOIN app_service_entities s ON s.customer_id = d.customer_id AND s.salon = d.salon
    WHERE s.kind = 'single' AND s.service_date <= ? AND {$live('s')}
      AND COALESCE({$value('s', 'prepaidPending')}, '') IN ('','0','false')
    UNION ALL
    SELECT v.customer_id, d.salon, v.visit_date AS visit_day, {$timestamp('v')} AS stamp
    FROM debts d JOIN app_visit_entities v ON v.customer_id = d.customer_id AND v.salon = d.salon
    JOIN app_service_entities s ON s.customer_id = v.customer_id AND s.service_id = v.service_id
    WHERE s.kind = 'course' AND v.visit_date <= ? AND {$live('v')} AND {$live('s')}
), localized AS (
    SELECT customer_id, salon, visit_day, CASE WHEN RIGHT(stamp, 1) = 'Z'
        THEN DATE_ADD(REPLACE(LEFT(stamp, 19), 'T', ' '), INTERVAL 8 HOUR)
        ELSE REPLACE(LEFT(stamp, 19), 'T', ' ') END AS registered_at
    FROM visits
), first_visits AS (
    SELECT customer_id, salon, MIN(CONCAT(visit_day, ' ', CASE WHEN DATE(registered_at) = visit_day
        THEN SUBSTRING(registered_at, 12, 8) ELSE '99:99:99' END)) AS first_visit
    FROM localized GROUP BY customer_id, salon
)
SELECT d.customer_id, c.display_name, c.phone, d.salon, d.balance, f.first_visit, d.first_balance_day,
       COUNT(*) OVER () AS matched_count
FROM debts d JOIN app_customer_entities c ON c.customer_id = d.customer_id
LEFT JOIN first_visits f ON f.customer_id = d.customer_id AND f.salon = d.salon
ORDER BY f.first_visit IS NULL, f.first_visit, d.first_balance_day IS NULL, d.first_balance_day, d.customer_id, d.salon
LIMIT $limit OFFSET $offset";
$query = $pdo->prepare($sql);
$scopeParams = [...($branch ? [$salon] : []), ...($customerId !== '' ? [$customerId] : [])];
$query->execute([...$scopeParams, ...$scopeParams, $today, $today]);
$items = $query->fetchAll(PDO::FETCH_ASSOC);
$totalPages = intdiv((int)($items[0]['matched_count'] ?? 0) + $pageSize - 1, $pageSize);
foreach ($items as &$item) {
    $first = (string)($item['first_visit'] ?? '');
    $item['first_date'] = substr($first, 0, 10);
    $item['first_time'] = str_ends_with($first, '99:99:99') ? '' : substr($first, 11, 5);
    unset($item['first_visit'], $item['first_balance_day'], $item['matched_count']);
}
unset($item);
json_response(['ok' => true, 'items' => $items, 'totalPages' => $totalPages, 'hasMore' => $page < $totalPages]);
