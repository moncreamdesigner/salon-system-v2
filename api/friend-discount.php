<?php
declare(strict_types=1);
require_once __DIR__ . '/service-campaign-reprice.php';
require_once __DIR__ . '/promotion-rules.php';

function friend_discount_day(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d');
}

function friend_discount_service_total(array $service): float
{
    if (($service['kind'] ?? '') !== 'course') return (float)($service['price'] ?? $service['total'] ?? 0);
    $total = (float)($service['basePrice'] ?? 0) - (float)($service['employeeDiscountAmount'] ?? 0) - (float)($service['campaignDiscountAmount'] ?? 0);
    foreach ($service['visits'] ?? [] as $visit) {
        $total += (float)($visit['vipRoomFee'] ?? 0) + (float)($visit['masterStaffFee'] ?? 0);
    }
    return max(0, $total);
}

function friend_discount_eligible(array $service, string $day, string $salon): bool
{
    return in_array($service['kind'] ?? '', ['single', 'course'], true)
        && !empty($service['id']) && empty($service['deleted']) && empty($service['deletedAt'])
        && empty($service['prepaid']) && empty($service['prepaidPending']) && empty($service['transferClosed']) && empty($service['courseClosedWithoutTransfer'])
        && empty($service['friendVisitId']) && empty($service['promotionSnapshot']) && ($service['date'] ?? '') === $day
        && ($service['salon'] ?? '') === $salon && empty($service['payments'])
        && (float)($service['basePrice'] ?? 0) > 0 && (float)($service['balance'] ?? 0) > 0
        && abs((float)$service['balance'] - friend_discount_service_total($service)) < 0.01;
}

function friend_discount_campaign_candidates(array $sections, array $service, string $day): array
{
    return array_filter($sections['discounts'] ?? [], static fn($d) => is_array($d)
        && empty($d['deleted']) && ($d['active'] ?? true) !== false && (float)($d['percent'] ?? 0) > 0
        && !empty($d['startDate']) && $d['startDate'] <= $day && (empty($d['endDate']) || $d['endDate'] >= $day)
        && in_array($service['salon'] ?? '', (array)($d['salons'] ?? []), true)
        && (bool)array_filter((array)($d['services'] ?? []), static fn($key) => is_string($key) && str_starts_with($key, $service['kind'] . ':')));
}

function friend_discount_plan(array $sections, array $request, array $user, string $today): array
{
    $role = (string)($user['role'] ?? '');
    $customerId = (string)($request['customerId'] ?? '');
    $serviceId = (string)($request['serviceId'] ?? '');
    $phones = $request['phones'] ?? null;
    $choices = $request['choices'] ?? [];
    $ruleId = $request['promotionId'] ?? 'three-friends';
    $rule = null;
    foreach (active_promotion_rules($sections['generalSettings'] ?? []) as $entry) {
        if ($entry['id'] === $ruleId) { $rule = $entry; break; }
    }
    if (!$rule) throw new DomainException('Урамшуулал идэвхгүй эсвэл устсан байна.');
    $groupPromotion = $rule['type'] === 'group';
    $individualGroup = $groupPromotion && ($request['individualGroup'] ?? false) === true;
    $minimum = $individualGroup ? 0 : (int)$rule['minimumPeople'] - 1;
    if (!in_array($role, ['admin', 'salon'], true) || !preg_match('/^[1-9]\d*$/D', $customerId) || $serviceId === ''
        || !is_array($phones) || !array_is_list($phones) || count($phones) < $minimum || count($phones) >= 500
        || ((!$groupPromotion || $individualGroup) && $phones) || !is_array($choices)) {
        throw new DomainException('Урамшууллын нөхцөлд таарах хамт ирсэн хүний дугаарыг оруулна уу.');
    }
    foreach ($phones as $phone) {
        if (!is_string($phone) || !preg_match('/^\d{8}$/D', $phone)) throw new DomainException('Утасны дугаар 8 оронтой байна.');
    }
    if (count(array_unique($phones)) !== count($phones)) throw new DomainException('Нэг утасны дугаарыг давхар оруулахгүй.');

    $customers = $sections['customers'] ?? [];
    $byId = [];
    $byPhone = [];
    foreach ($customers as $i => $customer) {
        if (!is_array($customer) || !empty($customer['archived']) || !empty($customer['deleted']) || !empty($customer['deletedAt'])) continue;
        $id = (string)($customer['id'] ?? '');
        $phone = (string)($customer['phone'] ?? '');
        if ($id === $customerId) $byId[] = $i;
        if (in_array($phone, $phones, true)) $byPhone[$phone][] = $i;
    }
    if (count($byId) !== 1) throw new DomainException('Эхний үйлчлүүлэгчийн бүртгэл олдсонгүй.');
    $first = $customers[$byId[0]];
    $firstServices = array_filter($first['serviceHistory'] ?? [], static fn($s) => is_array($s) && (string)($s['id'] ?? '') === $serviceId);
    $firstService = count($firstServices) === 1 ? reset($firstServices) : [];
    $salon = (string)($firstService['salon'] ?? '');
    $day = $groupPromotion && !$individualGroup ? $today : (string)($firstService['date'] ?? '');
    if ($salon === '' || ($role === 'salon' && $salon !== ($user['salon'] ?? ''))
        || (!empty($firstService['requestedPromotionId']) && $firstService['requestedPromotionId'] !== $ruleId)
        || !friend_discount_eligible($firstService, $day, $salon)) {
        throw new DomainException('Өөрийн салбарын, төлбөр бүртгэгдээгүй үйлчилгээнд хэрэглэнэ.');
    }
    if (!promotion_service_date_editable($sections['generalSettings'] ?? [], $day, $today)) {
        throw new DomainException('Үйлчилгээний огноо нөхөж бүртгэх зөвшөөрөгдсөн хугацаанаас хэтэрсэн байна.');
    }
    if (!promotion_rule_available_on($rule, $day, $today)) {
        throw new DomainException('Сонгосон үйлчилгээний огноонд урамшуулал үйлчлэхгүй.');
    }

    $indexes = [$byId[0]];
    $seenCustomers = [$customerId => true];
    foreach ($phones as $phone) {
        $hits = $byPhone[$phone] ?? [];
        if (count($hits) !== 1) throw new DomainException($phone . ' · Тохирох нэг хэрэглэгч олдсонгүй.');
        $id = (string)($customers[$hits[0]]['id'] ?? '');
        if (!preg_match('/^[1-9]\d*$/D', $id) || isset($seenCustomers[$id])) throw new DomainException('Гурваас доошгүй өөр хэрэглэгч сонгоно уу.');
        $seenCustomers[$id] = true;
        $indexes[] = $hits[0];
    }

    $visitId = 'friend-' . hash('sha256', json_encode([$day, $salon, $customerId, $serviceId], JSON_THROW_ON_ERROR));
    $plans = $rows = $needsChoice = $proof = [];
    foreach ($indexes as $position => $ci) {
        $customer = $customers[$ci];
        $id = (string)$customer['id'];
        $phone = (string)($customer['phone'] ?? '');
        $name = (string)($customer['name'] ?? 'Хэрэглэгч');
        if (!$groupPromotion && !promotion_person_eligible($customer, $rule['type'], $day, $serviceId)) {
            throw new DomainException('Хэрэглэгч сонгосон урамшууллын нөхцөлийг хангахгүй байна.');
        }
        $options = [];
        foreach ($customer['serviceHistory'] ?? [] as $si => $service) {
            if (is_array($service) && (empty($service['requestedPromotionId']) || $service['requestedPromotionId'] === $ruleId)
                && friend_discount_eligible($service, $day, $salon)) $options[$si] = $service;
        }
        $desired = $position === 0 ? $serviceId : ($choices[$phone] ?? '');
        if (!$options) throw new DomainException($phone . ' · Энэ салбарт өнөөдрийн төлбөр бүртгэгдээгүй үйлчилгээ олдсонгүй.');
        if ($desired === '' && count($options) > 1) {
            $needsChoice[] = ['phone' => $phone, 'name' => $name, 'services' => array_values(array_map(static fn($s) => [
                'id' => (string)$s['id'], 'title' => (string)($s['title'] ?? $s['service'] ?? ''), 'total' => friend_discount_service_total($s),
            ], $options))];
            continue;
        }
        if ($desired !== '') $options = array_filter($options, static fn($s) => $s['id'] !== null && (string)$s['id'] === $desired);
        if (count($options) !== 1) throw new DomainException($phone . ' · Сонгосон үйлчилгээ өөрчлөгдсөн байна.');
        $si = array_key_first($options);
        $service = $options[$si];
        $oldTotal = friend_discount_service_total($service);
        $changes = [];
        $label = '';
        $applied = false;
        $discount = 0;
        if ((float)($service['campaignDiscountAmount'] ?? 0) > 0) {
            // Preserve the price already agreed when this service was registered.
            $label = (string)($service['campaignDiscount']['name'] ?? 'Зарласан хямдрал') . ' ' . (float)($service['campaignDiscount']['percent'] ?? 0) . '%';
        } else {
            $activeCampaigns = friend_discount_campaign_candidates($sections, $service, $day);
            if ($activeCampaigns) {
                [, , $changes, $campaign] = service_campaign_reprice_plan($sections, [
                    'customerId' => $id, 'serviceId' => $service['id'], 'date' => $day,
                ], $day, false, false, true);
                if ($campaign) $label = $campaign['campaign'] . ' ' . $campaign['percent'] . '%';
            }
            if (!$changes) {
                $percent = (int)$rule['percent'];
                $discount = round((float)$service['basePrice'] * $percent / 100);
                $changes = [
                    'campaignDiscount' => ['id' => $groupPromotion && !$individualGroup ? 'friend-visit' : 'promotion:' . $rule['id'], 'name' => $rule['name'], 'percent' => $percent],
                    'campaignDiscountAmount' => $discount, 'serviceCommissionBasisVersion' => 1,
                    'balance' => max(0, $oldTotal - $discount),
                ];
                if ($service['kind'] === 'single') $changes['price'] = $changes['balance'];
                $label = $rule['name'] . ' ' . $percent . '%';
                $applied = true;
            }
        }
        if ($groupPromotion && !$individualGroup) $changes['friendVisitId'] = $visitId;
        $changes['requestedPromotionId'] = null;
        $changes['promotionSnapshot'] = [
            'id' => $rule['id'], 'type' => $rule['type'], 'name' => $rule['name'], 'percent' => $rule['percent'],
            'date' => $day, 'applied' => $applied, 'amount' => $discount,
        ];
        if ($individualGroup) $changes['promotionSnapshot']['source'] = 'individual';
        $plans[] = [$ci, $si, $changes];
        $proof[] = [$id, $service, $changes];
        $rows[] = ['name' => $name, 'title' => (string)($service['title'] ?? $service['service'] ?? ''), 'discount' => $label,
            'total' => $changes['balance'] ?? $oldTotal];
    }
    return [
        'rows' => $rows, 'choices' => $needsChoice, 'updates' => $plans, 'salon' => $salon, 'visitId' => $visitId,
        'token' => $needsChoice ? '' : hash('sha256', json_encode([$day, $proof], JSON_THROW_ON_ERROR)),
    ];
}

function friend_discount_apply(array $customers, array $plan): array
{
    $targets = [];
    foreach ($plan['updates'] as [$ci, $si, $changes]) {
        $customer =& $customers[$ci];
        $service =& $customer['serviceHistory'][$si];
        $service = array_replace($service, $changes);
        $targets[] = [(string)$customer['id'], (string)$service['id']];
        if ((string)($customer['currentTreatment']['historyId'] ?? '') === (string)$service['id']) {
            $customer['currentTreatment']['paymentBalance'] = (float)$service['balance'];
        }
        $customer['unpaid'] = (bool)array_filter($customer['serviceHistory'], static fn($entry) => is_array($entry)
            && empty($entry['deleted']) && empty($entry['deletedAt']) && (float)($entry['balance'] ?? 0) > 0);
        unset($service, $customer);
    }
    return [$customers, $targets];
}
