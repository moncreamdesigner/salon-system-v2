<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../api/service-campaigns.php';

function expect_friend(bool $ok): void { if (!$ok) throw new RuntimeException('Friend discount assertion failed'); }
function refuse_friend(callable $fn): void {
    try { $fn(); } catch (DomainException) { return; }
    throw new RuntimeException('Unsafe friend discount action accepted');
}

$today = '2026-12-01';
$salon = 'Хан-Уул салбар';
$customer = static fn(int $id, string $kind, int $price, int $group, string $title): array => [
    'id' => $id, 'name' => "Test $id", 'phone' => '0000000' . $id, 'groupId' => $group,
    'serviceHistory' => [['id' => "service-$id", 'date' => $today, 'salon' => $salon, 'kind' => $kind,
        'title' => $title, 'basePrice' => $price, 'price' => $price, 'balance' => $price, 'visits' => [], 'payments' => []]],
];
$one = 'Нэг удаа';
$course = 'Курс';
$campaignCourse = 'Аяны курс';
$sections = ['customers' => [
    $customer(1, 'single', 100000, 12, $one), $customer(2, 'course', 500000, 12, $course),
    $customer(3, 'course', 500000, 34, $campaignCourse), $customer(4, 'single', 100000, 0, $one),
], '_serviceSettings' => ['data' => [
    'single' => [['name' => $one, 'price' => 100000, 'code' => 'one']],
    'course' => [['name' => $course, 'price' => 500000, 'code' => 'course'], ['name' => $campaignCourse, 'price' => 500000, 'code' => 'campaign']],
]], 'discounts' => [['id' => 'promo', 'name' => 'Black Friday', 'percent' => 30, 'startDate' => $today, 'endDate' => $today,
    'salons' => [$salon], 'services' => ["course:campaign:$campaignCourse"], 'days' => ['2']]]];
$request = ['customerId' => 1, 'serviceId' => 'service-1', 'phones' => ['00000002', '00000003']];
$role = ['role' => 'salon', 'salon' => $salon];
$plan = friend_discount_plan($sections, $request, $role, $today);
expect_friend(array_column($plan['rows'], 'total') === [90000.0, 450000.0, 350000.0]);
expect_friend(array_column($plan['rows'], 'discount') === ['Найзын 10%', 'Найзын 10%', 'Black Friday 30%']);
expect_friend(count(friend_discount_plan($sections, array_replace($request, ['phones' => [...$request['phones'], '00000004']]), $role, $today)['rows']) === 4);
[$updated, $targets] = friend_discount_apply($sections['customers'], $plan);
expect_friend(array_column($updated, 'groupId') === [12, 12, 34, 0]);
expect_friend(count(array_unique(array_map(static fn($c) => $c['serviceHistory'][0]['friendVisitId'], array_slice($updated, 0, 3)))) === 1);
expect_friend($updated[1]['serviceHistory'][0]['basePrice'] === 500000 && $updated[1]['serviceHistory'][0]['campaignDiscountAmount'] === 50000.0);
expect_friend(array_column($updated[0]['serviceHistory'], 'payments') === [[]]);
expect_friend($updated[3] === $sections['customers'][3]);
$after = array_replace($sections, ['customers' => $updated]);
assert_service_campaign_contracts($sections, $after, $targets);
refuse_friend(fn() => assert_service_campaign_contracts($sections, $after));
refuse_friend(fn() => assert_service_campaign_contracts(['customers' => []], $after));
refuse_friend(fn() => friend_discount_plan($after, $request, $role, $today));
refuse_friend(fn() => friend_discount_plan($sections, $request, ['role' => 'salon', 'salon' => 'Өөр салбар'], $today));
foreach ([['00000002'], ['00000002', '00000002'], ['00000002', '00000001'], ['00000002', '00000009']] as $phones) {
    refuse_friend(fn() => friend_discount_plan($sections, array_replace($request, ['phones' => $phones]), $role, $today));
}
foreach ([['kind' => 'kass'], ['payments' => [['amount' => 1]]], ['prepaid' => true, 'prepaidPending' => true],
    ['date' => '2026-11-30'], ['salon' => 'Өөр салбар']] as $invalid) {
    $wrong = $sections;
    $wrong['customers'][1]['serviceHistory'][0] = array_replace($wrong['customers'][1]['serviceHistory'][0], $invalid);
    refuse_friend(fn() => friend_discount_plan($wrong, $request, $role, $today));
}
$multiple = $sections;
$multiple['customers'][1]['serviceHistory'][] = array_replace($multiple['customers'][1]['serviceHistory'][0], ['id' => 'second']);
$choice = friend_discount_plan($multiple, $request, $role, $today);
expect_friend($choice['token'] === '' && count($choice['choices'][0]['services']) === 2);
expect_friend(friend_discount_plan($multiple, $request + ['choices' => ['00000002' => 'second']], $role, $today)['token'] !== $plan['token']);
$paid = $after;
$paid['customers'][0]['serviceHistory'][0]['payments'][] = ['id' => 'paid', 'amount' => 90000, 'method' => 'card'];
assert_service_campaign_contracts($after, $paid);
$paid['customers'][0]['serviceHistory'][0]['payments'][0]['amount'] = 100000;
refuse_friend(fn() => assert_service_campaign_contracts($after, $paid));
echo "friend-discount-test: OK\n";
