<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../api/customer-service-filters.php';

function check(bool $condition): void {
    if (!$condition) throw new LogicException('Service list filter test failed');
}
$filters = customer_service_filters(['q' => 'А_100%!', 'from' => '2026-11-01', 'to' => '2026-12-10', 'type' => 'Хэрэглэгч', 'work' => 'unpaid']);
check($filters !== null);
[$sql, $params] = customer_service_customer_conditions($filters, '2026-12-21', 'Салбар');
check(!str_contains($sql, 'А_100') && str_contains($sql, 'u.salon = ?'));
check($params === ['%А!_100!%!!%', '%А!_100!%!!%', 'Хэрэглэгч', 'Салбар']);
check(customer_service_date_conditions($filters, 'x.opened') === [' AND x.opened >= ? AND x.opened <= ?', ['2026-11-01', '2026-12-10']]);
check(customer_service_filters(['from' => '2026-02-30']) === null);
check(customer_service_filters(['from' => '2026-12-10', 'to' => '2026-11-01']) === null);
check(customer_service_filters(['from' => "2026-12-10\0", 'work' => 'unknown']) === null);
check(customer_service_filters(['q' => ['untrusted']]) === null);
echo "customer-service-filters-test: OK\n";
