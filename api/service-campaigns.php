<?php
declare(strict_types=1);
require_once __DIR__ . '/friend-discount.php';

function assert_direct_service_promotion(array $current, array $customer, array $item, array $user, string $day): void
{
    $source = $item['promotionSnapshot']['source'] ?? '';
    $prepayment = $source === 'prepayment';
    if (!empty($item['payments']) || !empty($item['visits']) || !empty($item['requestedPromotionId'])
        || !empty($item['friendVisitId']) || (!$prepayment && ($item['promotionSnapshot']['type'] ?? '') !== 'group')
        || ($prepayment && (($item['kind'] ?? '') !== 'single' || ($item['prepaid'] ?? false) !== true
            || ($item['prepaidPending'] ?? false) !== true || !empty($item['date']) || !promotion_calendar_date_valid($item['prepaymentDate'] ?? null)))) {
        throw new DomainException('Урамшууллыг шинэ, төлбөр нь бүртгэгдээгүй үйлчилгээнд сонгоно уу.');
    }
    $draft = $item;
    unset($draft['promotionSnapshot'], $draft['campaignDiscount'], $draft['campaignDiscountAmount'], $draft['serviceCommissionBasisVersion']);
    $priorServices = [];
    if ($prepayment) {
        // Quote the pending contract on the actual receipt date without
        // assigning a fulfillment date or employee to the persisted service.
        $draft['date'] = $item['prepaymentDate'];
        unset($draft['prepaid'], $draft['prepaidPending']);
        foreach ($current['customers'] ?? [] as $storedCustomer) {
            if ((string)($storedCustomer['id'] ?? '') !== (string)($customer['id'] ?? '')) continue;
            $priorServices = $storedCustomer['serviceHistory'] ?? [];
            $customer['birthMonthDay'] = $storedCustomer['birthMonthDay'] ?? '';
            break;
        }
    }
    $base = (float)($draft['basePrice'] ?? 0);
    $extras = ($draft['kind'] ?? '') === 'single' ? (float)($draft['vipRoomFee'] ?? 0) + (float)($draft['masterStaffFee'] ?? 0) : 0;
    $draft['balance'] = max(0, $base + $extras - (float)($draft['employeeDiscountAmount'] ?? 0));
    $draft['price'] = ($draft['kind'] ?? '') === 'course' ? $base : $draft['balance'];
    $customer['serviceHistory'] = [...$priorServices, $draft];
    $current['customers'] = [$customer];
    $plan = friend_discount_plan($current, [
        'customerId' => $customer['id'] ?? '', 'serviceId' => $draft['id'] ?? '',
        'promotionId' => $item['promotionSnapshot']['id'] ?? '', 'individualGroup' => true, 'phones' => [],
    ], $user, $day);
    $expected = $plan['updates'][0][2];
    if ($prepayment) $expected['promotionSnapshot']['source'] = 'prepayment';
    $expectedPrice = ($draft['kind'] ?? '') === 'course' ? $base : (float)($expected['price'] ?? $draft['price']);
    if (($item['promotionSnapshot'] ?? null) != $expected['promotionSnapshot']
        || ($item['campaignDiscount'] ?? null) != ($expected['campaignDiscount'] ?? null)
        || (float)($item['campaignDiscountAmount'] ?? 0) !== (float)($expected['campaignDiscountAmount'] ?? 0)
        || (int)($item['serviceCommissionBasisVersion'] ?? 0) !== (int)($expected['serviceCommissionBasisVersion'] ?? 0)
        || (float)($item['price'] ?? -1) !== $expectedPrice || (float)($item['balance'] ?? -1) !== (float)($expected['balance'] ?? $draft['balance'])) {
        throw new DomainException('Урамшууллын нөхцөл эсвэл үнэ өөрчлөгдсөн байна. Хуудсаа шинэчлээд дахин сонгоно уу.');
    }
}

function assert_service_campaign_contracts(array $current, array $incoming, array $verifiedTargets = [], array $user = [], ?string $day = null): void
{
    $old = [];
    foreach ((array)($current['customers'] ?? []) as $customer) {
        if (!is_array($customer)) continue;
        foreach ((array)($customer['serviceHistory'] ?? []) as $item) {
            if (is_array($item)) $old[(string)($customer['id'] ?? '')][(string)($item['id'] ?? '')] = $item;
        }
    }
    $discounts = [];
    foreach ((array)($current['discounts'] ?? []) as $discount) {
        if (is_array($discount)) $discounts[(string)($discount['id'] ?? '')] = $discount;
    }
    foreach ((array)($incoming['customers'] ?? []) as $customer) {
        if (!is_array($customer)) continue;
        foreach ((array)($customer['serviceHistory'] ?? []) as $item) {
            if (!is_array($item) || !in_array($item['kind'] ?? '', ['single', 'course'], true)) continue;
            $previous = $old[(string)($customer['id'] ?? '')][(string)($item['id'] ?? '')] ?? null;
            if ($previous) {
                if (in_array([(string)($customer['id'] ?? ''), (string)($item['id'] ?? '')], $verifiedTargets, true)) continue;
                foreach (['campaignDiscountAmount', 'campaignDiscount', 'serviceCommissionBasisVersion', 'friendVisitId', 'promotionSnapshot'] as $key) {
                    if (($item[$key] ?? null) != ($previous[$key] ?? null)) throw new DomainException('Өмнө бүртгэсэн үйлчилгээний хямдралын нөхцөлийг автоматаар солих боломжгүй.');
                }
                if (!empty($previous['requestedPromotionId']) && ($item['payments'] ?? []) != ($previous['payments'] ?? [])) {
                    throw new DomainException('Эхлээд урамшууллын тооцоог баталгаажуулах эсвэл урамшуулалгүй үргэлжлүүлнэ үү.');
                }
                if (!empty($item['requestedPromotionId']) && ($item['requestedPromotionId'] !== ($previous['requestedPromotionId'] ?? null))) {
                    throw new DomainException('Урамшууллыг шинэ үйлчилгээ бүртгэхдээ сонгоно уу.');
                }
                if (!empty($previous['friendVisitId']) || !empty($previous['promotionSnapshot'])) {
                    $paid = static fn(array $row): float => array_sum(array_map(static fn($p) =>
                        is_array($p) && empty($p['deleted']) && empty($p['deletedAt']) && empty($p['reversedAt'])
                        ? (float)($p['amount'] ?? $p['paidAmount'] ?? 0) : 0.0, (array)($row['payments'] ?? [])));
                    $paidNow = $paid($item);
                    if ($paidNow > $paid($previous) && $paidNow > friend_discount_service_total($item) + 0.01) {
                        throw new DomainException('Хөнгөлөлтийн дараах төлөх дүн өөрчлөгдсөн байна. Хуудсаа сэргээгээд төлбөрийг шалгана уу.');
                    }
                }
                continue;
            }
            $snapshot = $item['campaignDiscount'] ?? null;
            if (in_array($item['promotionSnapshot']['source'] ?? '', ['individual', 'prepayment'], true)) {
                assert_direct_service_promotion($current, $customer, $item, $user, $day ?? friend_discount_day());
                continue;
            }
            if (!empty($item['requestedPromotionId'])) {
                $today = $day ?? friend_discount_day();
                $serviceDate = (string)($item['date'] ?? '');
                $settings = $current['generalSettings'] ?? [];
                $ruleIds = array_column(array_filter(active_promotion_rules($settings), static fn($rule) => promotion_rule_available_on($rule, $serviceDate, $today)), 'id');
                if (!in_array($item['requestedPromotionId'], $ruleIds, true) || !empty($item['payments'])
                    || !empty($item['prepaidPending']) || !promotion_service_date_editable($settings, $serviceDate, $today)) {
                    throw new DomainException('Урамшууллын сонголт эсвэл үйлчилгээний огноог дахин шалгана уу.');
                }
            }
            if (!empty($item['friendVisitId']) || !empty($item['promotionSnapshot']) || ($snapshot['id'] ?? '') === 'friend-visit'
                || str_starts_with((string)($snapshot['id'] ?? ''), 'promotion:')) throw new DomainException('Урамшууллыг серверээр баталгаажуулна уу.');
            if (!$snapshot) {
                if ((float)($item['campaignDiscountAmount'] ?? 0) !== 0.0 || !empty($item['serviceCommissionBasisVersion'])) throw new DomainException('Үйлчилгээний хямдралын бүртгэл буруу байна.');
                continue;
            }
            $discount = is_array($snapshot) ? ($discounts[(string)($snapshot['id'] ?? '')] ?? null) : null;
            $date = substr((string)(!empty($item['prepaidPending']) ? ($item['prepaymentDate'] ?? $item['createdAt'] ?? '') : ($item['date'] ?? '')), 0, 10);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            $key = (string)($snapshot['serviceKey'] ?? '');
            $parts = explode(':', $key, 3);
            $prefix = count($parts) === 3 && $parts[1] !== '' ? $parts[0] . ':' . $parts[1] . ':' : '';
            $selected = false;
            foreach ((array)($discount['services'] ?? []) as $selection) {
                if ($selection === $key || ($prefix !== '' && str_starts_with((string)$selection, $prefix))) $selected = true;
            }
            $valid = $discount && empty($discount['deleted']) && ($discount['active'] ?? true) !== false
                && $parsed && $parsed->format('Y-m-d') === $date && ($parts[0] ?? '') === $item['kind'] && $selected
                && ($discount['startDate'] ?? '') !== '' && $discount['startDate'] <= $date
                && (empty($discount['endDate']) || $discount['endDate'] >= $date)
                && in_array($item['salon'] ?? '', (array)($discount['salons'] ?? []), true)
                && (empty($discount['days']) || in_array($parsed->format('w'), array_map('strval', (array)$discount['days']), true));
            $percent = min(100, max(0, (float)($discount['percent'] ?? 0)));
            if (!$valid || $percent <= 0 || (float)($snapshot['percent'] ?? 0) !== $percent
                || (int)($item['serviceCommissionBasisVersion'] ?? 0) !== 1
                || (float)($item['campaignDiscountAmount'] ?? 0) !== round((float)($item['basePrice'] ?? 0) * $percent / 100)) {
                throw new DomainException('Хямдралын сонголт, огноо эсвэл хувь шинэчлэгдсэн байна. Хуудсаа шинэчлээд үйлчилгээг дахин сонгоно уу.');
            }
        }
    }
}
