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
expect_friend(array_column($plan['rows'], 'discount') === ['3 найз 10%', '3 найз 10%', 'Black Friday 30%']);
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

$configured = $sections;
$rules = promotion_rules([]);
expect_friend(array_column($rules, 'percent') === [10, 10, 10]);
$rules[0]['percent'] = 15;
$rules[1]['percent'] = 20;
$configured['generalSettings'] = ['promotionRules' => $rules];
assert_promotion_settings($configured['generalSettings']);
expect_friend(friend_discount_plan($configured, $request, $role, $today)['rows'][0]['total'] === 85000.0);
expect_friend(friend_discount_plan($configured, $request, $role, $today)['rows'][2]['total'] === 350000.0);
$first = array_replace($request, ['phones' => [], 'promotionId' => 'first-service']);
$firstPlan = friend_discount_plan($configured, $first, $role, $today);
expect_friend($firstPlan['rows'][0]['total'] === 80000.0 && $firstPlan['updates'][0][2]['promotionSnapshot']['applied'] === true);
$existing = $configured;
$existing['customers'][0]['serviceHistory'][] = ['id' => 'earlier', 'kind' => 'single', 'date' => '2026-11-30'];
refuse_friend(fn() => friend_discount_plan($existing, $first, $role, $today));
$birthday = array_replace($first, ['promotionId' => 'birthday']);
refuse_friend(fn() => friend_discount_plan($configured, $birthday, $role, $today));
$configured['customers'][0]['birthMonthDay'] = '12-01';
$birthdayPlan = friend_discount_plan($configured, $birthday, $role, $today);
expect_friend($birthdayPlan['rows'][0]['total'] === 90000.0);
$configured['customers'][0]['serviceHistory'][] = ['id' => 'earlier-birthday', 'kind' => 'single', 'deleted' => true,
    'promotionSnapshot' => ['type' => 'birthday', 'date' => '2026-12-01', 'applied' => true]];
refuse_friend(fn() => friend_discount_plan($configured, $birthday, $role, $today));
expect_friend(promotion_birthday_valid('02-29') && !promotion_birthday_valid('02-30'));
$configured['generalSettings']['promotionRules'] = [];
refuse_friend(fn() => friend_discount_plan($configured, $first, $role, $today));
expect_friend($after['customers'][0]['serviceHistory'][0]['promotionSnapshot']['percent'] === 10);
$pending = $sections;
$pending['customers'][0]['serviceHistory'][0]['requestedPromotionId'] = 'first-service';
$paymentWhilePending = $pending;
$paymentWhilePending['customers'][0]['serviceHistory'][0]['payments'][] = ['id' => 'paid', 'amount' => 90000, 'method' => 'card'];
refuse_friend(fn() => assert_service_campaign_contracts($pending, $paymentWhilePending));
refuse_friend(fn() => friend_discount_plan($pending, $request, $role, $today));
$paused = $sections;
$paused['generalSettings']['promotionRules'] = promotion_rules([]);
$paused['generalSettings']['promotionRules'][0]['active'] = false;
assert_promotion_settings($paused['generalSettings']);
refuse_friend(fn() => friend_discount_plan($paused, $request, $role, $today));
$oldPromotion = array_replace($after, ['generalSettings' => $paused['generalSettings']]);
assert_service_campaign_contracts($oldPromotion, $oldPromotion);
$paused['generalSettings']['promotionRules'][0]['active'] = true;
expect_friend(friend_discount_plan($paused, $request, $role, $today)['rows'][0]['total'] === 90000.0);
$individual = ['customerId' => 1, 'serviceId' => 'service-1', 'phones' => [], 'promotionId' => 'three-friends', 'individualGroup' => true];
$onePlan = friend_discount_plan($sections, $individual, $role, $today);
expect_friend(count($onePlan['updates']) === 1 && $onePlan['rows'][0]['total'] === 90000.0);
[$oneUpdated] = friend_discount_apply($sections['customers'], $onePlan);
expect_friend(array_slice($oneUpdated, 1) === array_slice($sections['customers'], 1));
$promoted = $oneUpdated[0]['serviceHistory'][0];
expect_friend($promoted['promotionSnapshot']['source'] === 'individual' && !isset($promoted['friendVisitId']));
$newRegistration = ['customers' => [$oneUpdated[0]]];
$newContext = array_diff_key($sections, ['customers' => true]);
assert_service_campaign_contracts($newContext, $newRegistration, [], $role, $today);
$wrong = $newRegistration;
$wrong['customers'][0]['serviceHistory'][0]['balance'] = 80000;
refuse_friend(fn() => assert_service_campaign_contracts($newContext, $wrong, [], $role, $today));
refuse_friend(fn() => assert_service_campaign_contracts($newContext, $newRegistration, [], ['role' => 'salon', 'salon' => 'Өөр салбар'], $today));
$announcedRequest = array_replace($individual, ['customerId' => 3, 'serviceId' => 'service-3']);
$announcedPlan = friend_discount_plan($sections, $announcedRequest, $role, $today);
[$announcedCustomers] = friend_discount_apply($sections['customers'], $announcedPlan);
$announcedService = $announcedCustomers[2]['serviceHistory'][0];
expect_friend($announcedService['promotionSnapshot']['applied'] === false && $announcedService['balance'] === 350000.0);
assert_service_campaign_contracts($newContext, ['customers' => [$announcedCustomers[2]]], [], $role, $today);
$badCampaign = $newContext;
$badCampaign['discounts'][0]['services'][] = "single:one:$one";
refuse_friend(fn() => assert_service_campaign_contracts($badCampaign, $newRegistration, [], $role, $today));

$scheduled = $sections;
$rules = promotion_rules([]);
$rules[0] += ['startDate' => '2026-11-29', 'endDate' => '2026-11-30'];
$scheduled['generalSettings'] = ['promotionRules' => $rules];
assert_promotion_settings($scheduled['generalSettings'], []);
foreach (['2026-11-29', '2026-11-30'] as $date) {
    $scheduled['customers'][0]['serviceHistory'][0]['date'] = $date;
    $scheduledPlan = friend_discount_plan($scheduled, $individual, $role, $today);
    expect_friend($scheduledPlan['rows'][0]['total'] === 90000.0 && $scheduledPlan['updates'][0][2]['promotionSnapshot']['date'] === $date);
    [$scheduleCustomers] = friend_discount_apply($scheduled['customers'], $scheduledPlan);
    assert_service_campaign_contracts(array_diff_key($scheduled, ['customers' => true]), ['customers' => [$scheduleCustomers[0]]], [], $role, $today);
}
foreach (['2026-11-28', '2026-12-01', '2026-12-02'] as $date) {
    $scheduled['customers'][0]['serviceHistory'][0]['date'] = $date;
    refuse_friend(fn() => friend_discount_plan($scheduled, $individual, $role, $today));
}
$scheduled['generalSettings']['promotionRules'][0]['endDate'] = '';
$scheduled['customers'][0]['serviceHistory'][0]['date'] = $today;
expect_friend(friend_discount_plan($scheduled, $individual, $role, $today)['rows'][0]['total'] === 90000.0);
$scheduled['generalSettings']['promotionRules'][0]['startDate'] = '2026-11-01';
$scheduled['customers'][0]['serviceHistory'][0]['date'] = '2026-11-27';
refuse_friend(fn() => friend_discount_plan($scheduled, $individual, $role, $today));
$legacy = $sections;
$legacy['customers'][0]['serviceHistory'][0]['date'] = '2026-11-30';
refuse_friend(fn() => friend_discount_plan($legacy, $individual, $role, $today));
$invalidSettings = $scheduled['generalSettings'];
$invalidSettings['promotionRules'][0]['endDate'] = '2026-10-31';
refuse_friend(fn() => assert_promotion_settings($invalidSettings, []));
$invalidSettings['promotionRules'][0]['endDate'] = '2026-11-31';
refuse_friend(fn() => assert_promotion_settings($invalidSettings, []));
$newWithoutDates = $rules[1];
$newWithoutDates['id'] = 'new-rule';
refuse_friend(fn() => assert_promotion_settings(['promotionRules' => [$newWithoutDates]], []));

$prepayBase = $sections['customers'][0]['serviceHistory'][0];
$prepayRule = promotion_rules([])[0] + ['startDate' => '2026-12-01', 'endDate' => '2026-12-01'];
$prepayCurrent = ['generalSettings' => ['promotionRules' => [$prepayRule]], 'discounts' => []];
$prepaid = array_replace($prepayBase, ['date' => '', 'createdAt' => '2026-12-03', 'prepaid' => true,
    'prepaidPending' => true, 'prepaymentDate' => '2026-12-01', 'campaignDiscountAmount' => 10000,
    'price' => 90000, 'balance' => 90000, 'serviceCommissionBasisVersion' => 1,
    'campaignDiscount' => ['id' => 'promotion:three-friends', 'name' => '3 найз', 'percent' => 10],
    'promotionSnapshot' => ['id' => 'three-friends', 'name' => '3 найз', 'type' => 'group', 'percent' => 10,
        'applied' => true, 'amount' => 10000, 'date' => '2026-12-01', 'source' => 'prepayment']]);
$wrapNew = static fn(array $row): array => ['customers' => [['id' => 1, 'serviceHistory' => [$row]]]];
assert_service_campaign_contracts($prepayCurrent, $wrapNew($prepaid), [], $role, '2026-12-03');
refuse_friend(fn() => assert_service_campaign_contracts($prepayCurrent, $wrapNew(array_replace($prepaid, ['prepaymentDate' => '2026-12-02'])), [], $role, '2026-12-03'));
refuse_friend(fn() => assert_service_campaign_contracts($prepayCurrent, $wrapNew($prepaid), [], $role, '2026-12-05'));
$firstPrepay = $prepaid;
$firstPrepay['promotionSnapshot']['id'] = 'first-service';
$firstPrepay['promotionSnapshot']['type'] = 'first';
$firstPrepay['promotionSnapshot']['name'] = 'Анхны үйлчилгээ';
$firstPrepay['campaignDiscount'] = ['id' => 'promotion:first-service', 'name' => 'Анхны үйлчилгээ', 'percent' => 10];
$firstCurrent = ['generalSettings' => ['promotionRules' => [promotion_rules([])[1] + ['startDate' => '2026-12-01', 'endDate' => '']]], 'discounts' => []];
assert_service_campaign_contracts($firstCurrent, $wrapNew($firstPrepay), [], $role, '2026-12-03');
$firstCurrent += $wrapNew(array_replace($prepayBase, ['id' => 'old', 'date' => '2026-11-28']));
refuse_friend(fn() => assert_service_campaign_contracts($firstCurrent, $wrapNew($firstPrepay), [], $role, '2026-12-03'));
echo "friend-discount-test: OK\n";
