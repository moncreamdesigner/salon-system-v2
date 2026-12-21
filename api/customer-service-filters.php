<?php
declare(strict_types=1);

function customer_service_filters(array $input): ?array
{
    $filters = [];
    foreach (['q', 'from', 'to', 'type', 'work'] as $key) {
        if (isset($input[$key]) && !is_string($input[$key])) return null;
        $filters[$key] = trim($input[$key] ?? '');
    }
    if (!preg_match('/^.{0,100}$/usD', $filters['q']) || !preg_match('/^.{0,100}$/usD', $filters['type'])) return null;
    foreach (['from', 'to'] as $key) {
        if ($filters[$key] === '') continue;
        if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $filters[$key])) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $filters[$key]);
        if (!$date || $date->format('Y-m-d') !== $filters[$key]) return null;
    }
    if ($filters['from'] !== '' && $filters['to'] !== '' && $filters['from'] > $filters['to']) return null;
    if (!in_array($filters['work'], ['', 'all', 'active', 'unpaid', 'group', 'no-group'], true)) return null;
    return $filters;
}

// Both queries use c for the already-authorized customer row. All user
// values are bound, and LIKE punctuation is treated as literal text.
function customer_service_customer_conditions(array $filters, string $today, string $salon): array
{
    $conditions = '';
    $params = [];
    if ($filters['q'] !== '') {
        $pattern = '%' . strtr($filters['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $conditions .= " AND (c.display_name LIKE ? ESCAPE '!' OR c.phone LIKE ? ESCAPE '!')";
        array_push($params, $pattern, $pattern);
    }
    if ($filters['type'] !== '' && $filters['type'] !== 'all') {
        $conditions .= " AND COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(c.payload, '$.type')), ''), 'Хэрэглэгч') = ?";
        $params[] = $filters['type'];
    }
    $group = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(c.payload, '$.groupId')), '')";
    $absent = "('', '0', 'null', 'false')";
    switch ($filters['work']) {
        case 'group':
            $conditions .= " AND $group NOT IN $absent";
            break;
        case 'no-group':
            $conditions .= " AND $group IN $absent";
            break;
        case 'unpaid':
            $conditions .= " AND EXISTS (SELECT 1 FROM app_service_entities u WHERE u.customer_id = c.customer_id
                AND CAST(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(u.payload, '$.balance')), 'null') AS DECIMAL(16,2)) > 0
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(u.payload, '$.deleted')), '') IN $absent
                AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(u.payload, '$.deletedAt')), '') IN $absent";
            if ($salon !== '') {
                $conditions .= ' AND u.salon = ?';
                $params[] = $salon;
            }
            $conditions .= ')';
            break;
        case 'active':
            $conditions .= " AND JSON_UNQUOTE(JSON_EXTRACT(c.payload, '$.dailyQueueDate')) = ?
                AND CAST(COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(c.payload, '$.dailyQueueSequence')), 'null'), '0') AS UNSIGNED) > 0";
            $params[] = $today;
            if ($salon !== '') {
                $conditions .= " AND JSON_UNQUOTE(JSON_EXTRACT(c.payload, '$.dailyQueueSalon')) = ?";
                $params[] = $salon;
            }
            break;
    }
    return [$conditions, $params];
}

// Column is selected by the endpoint, never by the request.
function customer_service_date_conditions(array $filters, string $column): array
{
    $conditions = '';
    $params = [];
    foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
        if ($filters[$key] !== '') {
            $conditions .= " AND $column $operator ?";
            $params[] = $filters[$key];
        }
    }
    return [$conditions, $params];
}
