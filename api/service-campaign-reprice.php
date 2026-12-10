<?php
declare(strict_types=1);
require_once __DIR__ . '/course-closure-repair.php';
require_once __DIR__ . '/promotion-rules.php';

// Temporary, explicitly bounded repair queue. Never accept a client-supplied
// customer, financial amount, payment method, or discount percentage.
function temporary_repair_phones(): array
{
    return ['91111399', '96480248', '86906077', '99098082'];
}

function temporary_repair_backup(array $sections, string $case = ''): array
{
    $profiles = [];
    foreach (match ($case) { '6' => ['89085351'], '7', '8' => ['99040277'], '9' => ['94001169'], '10' => ['80089583'], '11' => ['99118361'], '12' => ['89626541'], default => temporary_repair_phones() } as $phone) {
        $matched = array_values(array_filter((array)($sections['customers'] ?? []), static fn($row) =>
            is_array($row) && empty($row['deleted']) && empty($row['deletedAt']) && (string)($row['phone'] ?? '') === $phone));
        if (count($matched) !== 1) throw new DomainException('Хэрэглэгчийн бүртгэлийг нэг утгаар таньж чадсангүй. Хуулбар үүсгээгүй.');
        $profiles[] = $matched[0];
    }
    return $profiles;
}

function temporary_repair_plan(array $sections, array $request, string $cutoff): array
{
    $case = (string)($request['case'] ?? '');
    if ($case === '6') return temporary_split_bank_payment_plan($sections, $request, $cutoff);
    if ($case === '7' || $case === '8') return temporary_loan_payment_correction_plan($sections, $request, $case);
    if ($case === '9') return temporary_course_closure_repair($sections, $request, $cutoff);
    if ($case === '10') return temporary_card_black_friday_price_plan($sections, $request);
    if ($case === '11') return temporary_unpaid_course_promotion_plan($sections, $request);
    if ($case === '12') return temporary_black_friday_course_transfer_plan($sections, $request);
    $cases = [
        '1' => ['Хуурай үсний курс эмчилгээ', 'course', 449900, '2026-11-17'],
        '2' => ['Тэжээлийн эмчилгээ', 'single', 71900, '2026-11-18'],
        '3' => ['Уургийн эмчилгээ', 'single', 139900, '2026-11-19'],
        '4' => ['Тэжээлийн эмчилгээ', 'single', 119900, ''],
        '5' => ['Уургийн эмчилгээ', 'single', 139900, '2026-11-17'],
    ];
    if (!isset($cases[$case])) throw new DomainException('Энэ бүртгэл түр засварын жагсаалтад байхгүй.');
    [$name, $kind, $base, $date] = $cases[$case];
    $phone = temporary_repair_phones()[$case === '5' ? 2 : (int)$case - 1];
    $customers = array_filter((array)($sections['customers'] ?? []), static fn($row) =>
        is_array($row) && empty($row['deleted']) && empty($row['deletedAt']) && (string)($row['phone'] ?? '') === $phone);
    if (count($customers) !== 1) throw new DomainException('Утасны дугаараар нэг бүртгэл олдсонгүй.');
    $ci = array_key_first($customers);
    $customer = $customers[$ci];
    $services = array_filter((array)($customer['serviceHistory'] ?? []), static fn($row) =>
        is_array($row) && empty($row['deleted']) && empty($row['deletedAt']) && empty($row['transferClosed'])
        && ($row['kind'] ?? '') === $kind && ($row['service'] ?? $row['title'] ?? '') === $name
        && ($row['salon'] ?? '') === 'Чингэлтэй салбар' && (float)($row['basePrice'] ?? 0) === (float)$base
        && (string)($row['date'] ?? '') === $date && !empty($row['id']));
    if (count($services) !== 1) throw new DomainException('Тохирох нэг үйлчилгээ олдсонгүй. Бүртгэл өөрчлөгдсөн байж болно.');
    $si = array_key_first($services);
    $service = $services[$si];
    if ($case === '5') {
        if (($request['date'] ?? '') !== $date || $date < $cutoff
            || (float)($service['price'] ?? 0) !== 97930.0 || (float)($service['campaignDiscountAmount'] ?? 0) !== 41970.0) {
            throw new DomainException('Төлбөрийн огноо, хямдрал эсвэл засварлах хугацааг шалгана уу.');
        }
        $payments = (array)($service['payments'] ?? []);
        $matched = array_filter($payments, static fn($p) => is_array($p) && !empty($p['id'])
            && empty($p['deleted']) && empty($p['deletedAt']) && empty($p['reversedAt']) && empty($p['bonusAmount'])
            && ($p['method'] ?? '') === 'transfer' && (float)($p['amount'] ?? 0) === 139900.0
            && (float)($p['paidAmount'] ?? 0) === 139900.0 && ($p['createdAt'] ?? '') === '2026-11-19 15:58'
            && ($p['date'] ?? '') === '2026-11-19' && ($p['groupPaymentDate'] ?? '') === '2026-11-19');
        if (count($matched) !== 1) throw new DomainException('Засах нэг төлбөр олдсонгүй. Өмнө нь зассан байж болно.');
        $pi = array_key_first($matched);
        $payments[$pi]['date'] = $date;
        $payments[$pi]['groupPaymentDate'] = $date;
        $payments[$pi]['dateCorrected'] = true;
        $changes = ['payments' => $payments];
        $preview = ['summary' => '139,900₮ · Данс · Төлбөрийн огноо 2026-11-19 → 2026-11-17. Дүн, анх бүртгэсэн цаг, хямдрал хэвээр.', 'date' => $date, 'auditTitle' => 'payment_date_corrected'];
    } elseif ($case === '4') {
        if (($service['prepaidPending'] ?? false) !== true) throw new DomainException('Урьдчилсан үйлчилгээний төлөв өөрчлөгдсөн байна.');
        $payments = (array)($service['payments'] ?? []);
        $matched = array_filter($payments, static fn($p) => is_array($p) && ($p['method'] ?? '') === 'previous_payment'
            && (float)($p['paidAmount'] ?? $p['amount'] ?? 0) === 83930.0 && ($p['createdAt'] ?? '') === '2026-11-17 19:53'
            && ($p['date'] ?? '') === '2026-11-17' && empty($p['bonusAmount']) && !empty($p['id']));
        if (count($matched) !== 1 || '2026-11-17' < $cutoff) throw new DomainException('Тохирох төлбөр олдсонгүй эсвэл засварлах хугацаа дууссан.');
        $pi = array_key_first($matched);
        $payments[$pi]['method'] = 'transfer';
        $payments[$pi]['methodLabel'] = 'Данс';
        $changes = ['payments' => $payments];
        $preview = ['summary' => '83,930₮ · 2026-11-17 19:53 · Өмнө нь төлсөн → Данс. 17-ны кассын орлогод тооцно. Дүн, огноо, урьдчилсан төлөв хэвээр.', 'date' => '2026-11-17'];
    } else {
        if (($request['date'] ?? '') !== '2026-11-17') throw new DomainException('Үйлчилгээ авсан 11-р сарын 17-ны огноог баталгаажуулна уу.');
        if ($date < $cutoff) throw new DomainException('Эх бүртгэлийн засварлах хугацаа дууссан байна.');
        [, , $changes, $preview] = service_campaign_reprice_plan($sections, [
            'customerId' => $customer['id'], 'serviceId' => $service['id'], 'date' => '2026-11-17',
        ], $cutoff, true);
        if ((float)$preview['percent'] !== 30.0 || strtolower((string)preg_replace('/[\s_-]+/', '', $preview['campaign'])) !== 'blackfriday') {
            throw new DomainException('Black Friday 30%-ийн тохиргоотой таарсангүй.');
        }
        $changes['date'] = '2026-11-17';
        $preview['oldDate'] = $date;
    }
    $preview['token'] = hash('sha256', json_encode([$case, $customer['id'], $service, $changes], JSON_THROW_ON_ERROR));
    return [$ci, $si, $changes, $preview];
}

function temporary_split_bank_payment_plan(array $sections, array $request, string $cutoff): array
{
    $date = '2026-11-17';
    $amount = 97930;
    $oldAmount = 139900;
    $salon = 'Чингэлтэй салбар';
    if (($request['date'] ?? '') !== $date || $date < $cutoff) throw new DomainException('Төлбөрийн огноо эсвэл засварлах хугацааг шалгана уу.');
    [$customer] = temporary_repair_backup($sections, '6');
    $ci = array_search($customer, $sections['customers'], true);
    $slots = [];
    $original = null;
    foreach ($customer['serviceHistory'] ?? [] as $i => $service) {
        if (!is_array($service) || empty($service['id']) || !empty($service['deleted']) || !empty($service['deletedAt']) || !empty($service['transferClosed'])
            || ($service['kind'] ?? '') !== 'single' || ($service['service'] ?? $service['title'] ?? '') !== 'Уургийн эмчилгээ'
            || ($service['salon'] ?? '') !== $salon) continue;
        $payments = (array)($service['payments'] ?? []);
        $pending = ($service['prepaidPending'] ?? false) === true;
        $slot = $pending ? 'pending' : (string)($service['staff'] ?? '');
        if ($pending) {
            if (($service['prepaid'] ?? false) !== true || !empty($service['date']) || !empty($service['staff']) || count($payments) !== 1) continue;
            $p = reset($payments);
            if (!is_array($p) || empty($p['id']) || !empty($p['deleted']) || !empty($p['deletedAt']) || !empty($p['reversedAt'])
                || ($p['method'] ?? '') !== 'transfer' || ($p['date'] ?? '') !== $date || ($p['createdAt'] ?? '') !== "$date 10:51"
                || (float)($p['amount'] ?? 0) !== (float)$oldAmount || (float)($p['paidAmount'] ?? 0) !== (float)$oldAmount
                || !empty($p['bonusAmount']) || !empty($p['groupBonusUsed']) || !empty($p['internalCredit'])) continue;
        } elseif (!in_array($slot, ['Молор-Эрдэнэ', 'Номинзул'], true) || ($service['date'] ?? '') !== '2026-11-20'
            || !empty($service['prepaid']) || $payments || (float)($service['balance'] ?? 0) !== (float)$oldAmount) continue;
        if (isset($slots[$slot]) || (float)($service['basePrice'] ?? 0) !== (float)$oldAmount
            || (float)($service['price'] ?? 0) !== (float)$oldAmount || !empty($service['campaignDiscountAmount'])) {
            throw new DomainException('Үйлчилгээний үнэ эсвэл тоо өөрчлөгдсөн байна.');
        }
        $slots[$slot] = $i;
        if ($pending) $original = $p;
    }
    if (count($slots) !== 3 || !$original || count(array_unique(array_map(static fn($i) => (string)$customer['serviceHistory'][$i]['id'], $slots))) !== 3) {
        throw new DomainException('Хүлээж буй нэг, үзүүлсэн хоёр үйлчилгээ яг таарсангүй. Төлбөр нэмээгүй.');
    }
    $targetIds = array_map(static fn($i) => (string)$customer['serviceHistory'][$i]['id'], $slots);
    foreach ($customer['creditLedger'] ?? [] as $entry) {
        if (in_array((string)($entry['sourceServiceId'] ?? ''), $targetIds, true) || in_array((string)($entry['targetServiceId'] ?? ''), $targetIds, true)) {
            throw new DomainException('Холбоотой кредит байна. Автоматаар өөрчлөхгүй.');
        }
    }
    $groups = array_filter($sections['customerGroups'] ?? [], static fn($g) => is_array($g) && !empty($original['groupId'])
        && (string)($g['id'] ?? '') === (string)$original['groupId']);
    $gi = array_key_first($groups);
    $group = $groups[$gi] ?? null;
    $spent = (float)($original['groupSpentAmount'] ?? -1);
    $eligible = (float)($original['groupBonusEligibleAmount'] ?? -1);
    $percent = (float)($original['groupBonusPercent'] ?? -1);
    $earned = (float)($original['groupBonusEarned'] ?? -1);
    if (count($groups) !== 1 || !in_array($spent, [0.0, (float)$oldAmount], true) || !in_array($eligible, [0.0, $spent], true)
        || !in_array($percent, [0.0, 2.0], true) || $earned !== round($eligible * $percent / 100)
        || ($original['groupPaymentDate'] ?? '') !== $date || !is_numeric($group['spent2y'] ?? null)
        || !is_numeric($group['bonusPool'] ?? null) || (float)$group['spent2y'] < $spent
        || (float)$group['bonusPool'] < $earned || (float)$group['spent2y'] + 153890 >= 2000000) {
        throw new DomainException('Групп бонусын бүртгэлийг автоматаар тулгаж чадсангүй. Төлбөр өөрчлөөгүй.');
    }
    $paymentSpent = $spent > 0 ? $amount : 0;
    $paymentEligible = $eligible > 0 ? $amount : 0;
    $paymentEarned = (int)round($paymentEligible * $percent / 100);
    $updates = [];
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d H:i:s');
    foreach ($slots as $slot => $i) {
        $service = $customer['serviceHistory'][$i];
        [, , $changes, $p] = service_campaign_reprice_plan($sections, [
            'customerId' => $customer['id'], 'serviceId' => $service['id'], 'date' => $date,
        ], $cutoff, true, $slot === 'pending');
        if ((float)$p['percent'] !== 30.0 || (float)$p['total'] !== (float)$amount
            || strtolower((string)preg_replace('/[\s_-]+/', '', $p['campaign'])) !== 'blackfriday') {
            throw new DomainException('Black Friday 30%-ийн тохиргоо таарсангүй.');
        }
        $payment = array_replace($slot === 'pending' ? $original : [
            'id' => 'repair-bank-split-' . hash('sha256', $original['id'] . '/' . $service['id']),
            'date' => $date, 'createdAt' => $now, 'dateCorrected' => true, 'method' => 'transfer',
            'methodLabel' => 'Данс', 'bonusAmount' => 0, 'groupId' => $original['groupId'],
            'groupBonusUsed' => 0, 'groupPaymentDate' => $date,
        ], ['amount' => $amount, 'paidAmount' => $amount, 'groupSpentAmount' => $paymentSpent,
            'groupBonusEligibleAmount' => $paymentEligible, 'groupBonusEarned' => $paymentEarned, 'groupBonusPercent' => $percent]);
        $updates[$i] = array_replace($changes, ['balance' => 0, 'payments' => [$payment]]);
    }
    $groupChanges = ['spent2y' => (float)$group['spent2y'] + 3 * $paymentSpent - $spent,
        'bonusPool' => (float)$group['bonusPool'] + 3 * $paymentEarned - $earned];
    // The preview token must match after reload; creation time is added only on commit.
    $preview = ['summary' => '89085351 · 3 × 97,930₮ = 293,790₮ · 2026-11-17 Данс. Өмнөх 139,900₮-ийг давхардуулахгүй. 3 үлдэгдэл хаагдана. Үйлчилгээний огноо, ажилтан, урьдчилсан төлөв хэвээр.',
        'date' => $date, 'auditTitle' => 'bank_payment_split_corrected',
        'token' => hash('sha256', json_encode([$customer, $group, array_map(static fn($row) => $row['campaignDiscount'], $updates), $groupChanges], JSON_THROW_ON_ERROR))];
    return [$ci, $slots['pending'], $updates[$slots['pending']], $preview, ['services' => $updates, 'groupIndex' => $gi, 'groupChanges' => $groupChanges]];
}

function temporary_loan_payment_correction_plan(array $sections, array $request, string $case): array
{
    $date = '2026-11-17';
    $time = match ($case) { '7' => '10:56', '8' => '14:44' };
    $oldAmount = 59900;
    $amount = 41930;
    if (($request['date'] ?? '') !== $date) throw new DomainException('Төлбөрийн огноо, дүнг баталгаажуулна уу.');
    [$customer] = temporary_repair_backup($sections, $case);
    $ci = array_search($customer, $sections['customers'], true);
    $matches = [];
    foreach ($customer['serviceHistory'] ?? [] as $i => $service) {
        if (!is_array($service) || empty($service['id']) || !empty($service['deleted']) || !empty($service['deletedAt']) || !empty($service['transferClosed'])
            || ($service['kind'] ?? '') !== 'single' || ($service['prepaid'] ?? false) !== true || ($service['prepaidPending'] ?? false) !== true
            || !empty($service['date']) || !empty($service['staff']) || ($service['salon'] ?? '') !== 'Хан-Уул салбар'
            || !preg_match('~^Гүн цэвэрлэгээ\s*/\s*гэмтэлтэй үсний\s*/$~u', trim((string)($service['service'] ?? $service['title'] ?? '')))
            || (float)($service['basePrice'] ?? 0) !== (float)$oldAmount || (float)($service['price'] ?? 0) !== (float)$oldAmount
            || (float)($service['balance'] ?? 0) !== 0.0 || !empty($service['campaignDiscountAmount'])) continue;
        $payments = (array)($service['payments'] ?? []);
        if (count($payments) !== 1) continue;
        $p = reset($payments);
        if (!is_array($p) || empty($p['id']) || !empty($p['deleted']) || !empty($p['deletedAt']) || !empty($p['reversedAt'])
            || ($p['method'] ?? '') !== 'loan_app' || ($p['date'] ?? '') !== $date || ($p['createdAt'] ?? '') !== "$date $time"
            || (float)($p['amount'] ?? 0) !== (float)$oldAmount || (float)($p['paidAmount'] ?? 0) !== (float)$oldAmount
            || !empty($p['bonusAmount']) || !empty($p['groupBonusUsed']) || !empty($p['internalCredit'])) continue;
        $matches[$i] = $p;
    }
    if (count($matches) !== 1) throw new DomainException("17-ны $time цагийн тохирох нэг төлбөр олдсонгүй. Өөрчлөлт хийгээгүй.");
    $si = array_key_first($matches);
    $payment = $original = $matches[$si];
    $service = $customer['serviceHistory'][$si];
    foreach ($customer['creditLedger'] ?? [] as $entry) {
        if ((string)($entry['sourceServiceId'] ?? '') === (string)$service['id'] || (string)($entry['targetServiceId'] ?? '') === (string)$service['id']) {
            throw new DomainException('Холбоотой кредит байна. Автоматаар өөрчлөхгүй.');
        }
    }
    [, , $changes, $campaign] = service_campaign_reprice_plan($sections, [
        'customerId' => $customer['id'], 'serviceId' => $service['id'], 'date' => $date,
    ], $date, true, true);
    if ((float)$campaign['percent'] !== 30.0 || (float)$campaign['total'] !== (float)$amount
        || strtolower((string)preg_replace('/[\s_-]+/', '', $campaign['campaign'])) !== 'blackfriday') {
        throw new DomainException('Хан-Уулын Black Friday 30%-ийн тохиргоо таарсангүй.');
    }
    $meta = ['historicCorrection' => true];
    $group = null;
    if (!empty($original['groupId'])) {
        $groups = array_filter($sections['customerGroups'] ?? [], static fn($g) => is_array($g) && (string)($g['id'] ?? '') === (string)$original['groupId']);
        $gi = array_key_first($groups);
        $group = $groups[$gi] ?? null;
        $spent = (float)($original['groupSpentAmount'] ?? -1);
        $eligible = (float)($original['groupBonusEligibleAmount'] ?? -1);
        $percent = (float)($original['groupBonusPercent'] ?? -1);
        $earned = (float)($original['groupBonusEarned'] ?? -1);
        if (count($groups) !== 1 || !in_array($spent, [0.0, (float)$oldAmount], true) || !in_array($eligible, [0.0, $spent], true)
            || $percent < 0 || $percent > 100 || $earned !== round($eligible * $percent / 100)
            || ($original['groupPaymentDate'] ?? '') !== $date || !is_numeric($group['spent2y'] ?? null)
            || !is_numeric($group['bonusPool'] ?? null) || (float)$group['spent2y'] < $spent || (float)$group['bonusPool'] < $earned) {
            throw new DomainException('Групп бонусын бүртгэлийг тулгаж чадсангүй. Төлбөр өөрчлөөгүй.');
        }
        $payment['groupSpentAmount'] = $spent > 0 ? $amount : 0;
        $payment['groupBonusEligibleAmount'] = $eligible > 0 ? $amount : 0;
        $payment['groupBonusEarned'] = (int)round($payment['groupBonusEligibleAmount'] * $percent / 100);
        $meta['groupIndex'] = $gi;
        $meta['groupChanges'] = ['spent2y' => (float)$group['spent2y'] + $payment['groupSpentAmount'] - $spent,
            'bonusPool' => (float)$group['bonusPool'] + $payment['groupBonusEarned'] - $earned];
    } elseif (!empty($original['groupSpentAmount']) || !empty($original['groupBonusEarned'])) {
        throw new DomainException('Групп бонусын бүртгэл тодорхойгүй байна.');
    }
    $payment['amount'] = $payment['paidAmount'] = $amount;
    $payments = $service['payments'];
    $payments[array_key_first($payments)] = $payment;
    $changes = array_replace($changes, ['balance' => 0, 'payments' => $payments]);
    $preview = ['summary' => "99040277 · Гүн цэвэрлэгээ · Black Friday 30% · Үнэ ба $date $time зээлийн аппын төлбөр 59,900₮ → 41,930₮. Үлдэгдэл 0₮. Үйлчилгээ хүлээж буй төлөв хэвээр.",
        'date' => $date, 'auditTitle' => 'loan_payment_amount_corrected',
        'token' => hash('sha256', json_encode([$customer, $group, $changes, $meta], JSON_THROW_ON_ERROR))];
    return [$ci, $si, $changes, $preview, $meta];
}

function temporary_card_black_friday_price_plan(array $sections, array $request): array
{
    $campaignDate = '2026-11-17';
    if (($request['date'] ?? '') !== $campaignDate) throw new DomainException('Black Friday-ийн огноог баталгаажуулна уу.');
    [$customer] = temporary_repair_backup($sections, '10');
    $matches = array_filter((array)($customer['serviceHistory'] ?? []), static fn($s) =>
        is_array($s) && !empty($s['id']) && empty($s['deleted']) && empty($s['deletedAt']) && empty($s['prepaid'])
        && empty($s['transferClosed']) && empty($s['friendVisitId']) && ($s['kind'] ?? '') === 'single'
        && ($s['service'] ?? $s['title'] ?? '') === 'Уургийн эмчилгээ'
        && ($s['date'] ?? '') === '2026-11-25' && ($s['salon'] ?? '') === 'Чингэлтэй салбар' && ($s['staff'] ?? '') === 'Номинзул'
        && (float)($s['basePrice'] ?? 0) === 139900.0 && in_array((float)($s['price'] ?? 0), [139900.0, 97930.0], true)
        && (float)($s['balance'] ?? -1) === 0.0);
    if (count($matches) !== 1) throw new DomainException('11-р сарын 25-ны тохирох нэг үйлчилгээ таарсангүй.');
    $service = reset($matches);
    $payments = (array)($service['payments'] ?? []);
    $payment = reset($payments);
    if (count($payments) !== 1 || !is_array($payment) || empty($payment['id']) || ($payment['method'] ?? '') !== 'card'
        || ($payment['date'] ?? '') !== '2026-11-25' || ($payment['createdAt'] ?? '') !== '2026-11-25 19:36'
        || (float)($payment['amount'] ?? 0) !== 139900.0 || (float)($payment['paidAmount'] ?? 0) !== 139900.0
        || !empty($payment['bonusAmount']) || !empty($payment['groupBonusUsed']) || !empty($payment['internalCredit'])
        || !empty($payment['deleted']) || !empty($payment['deletedAt']) || !empty($payment['reversedAt'])) {
        throw new DomainException('25-ны 19:36 цагийн 139,900₮ картын төлбөр таарсангүй. Өөрчлөлт хийгээгүй.');
    }
    foreach ((array)($customer['creditLedger'] ?? []) as $entry) {
        if ((string)($entry['sourceServiceId'] ?? '') === (string)$service['id']
            || (string)($entry['targetServiceId'] ?? '') === (string)$service['id']) {
            throw new DomainException('Энэ үйлчилгээнд холбоотой үлдэгдлийн шилжүүлэг байна. Өөрчлөлт хийгээгүй.');
        }
    }
    $discounted = (float)$service['price'] === 97930.0;
    if (!$discounted && (!empty($service['campaignDiscount']) || !empty($service['campaignDiscountAmount']))) {
        throw new DomainException('Үйлчилгээний одоогийн хямдралын мэдээлэл таарахгүй байна.');
    }
    // Revalidate the campaign even when the earlier price-only correction was applied.
    $pricingSections = $sections;
    if ($discounted) {
        foreach ($pricingSections['customers'] as &$pricingCustomer) {
            if ((string)($pricingCustomer['id'] ?? '') !== (string)$customer['id']) continue;
            $candidate = &$pricingCustomer['serviceHistory'][array_key_first($matches)];
            $candidate['price'] = 139900;
            unset($candidate['campaignDiscount'], $candidate['campaignDiscountAmount'], $candidate['serviceCommissionBasisVersion']);
            unset($candidate);
        }
        unset($pricingCustomer);
    }
    [$ci, $si, $changes, $preview] = service_campaign_reprice_plan($pricingSections, [
        'customerId' => $customer['id'], 'serviceId' => $service['id'], 'date' => $campaignDate,
    ], $campaignDate, true);
    if ((float)$preview['percent'] !== 30.0 || (float)$preview['total'] !== 97930.0
        || (float)$preview['balance'] !== 0.0 || (float)$preview['paid'] !== 139900.0 || (float)$preview['overpaid'] !== 41970.0
        || strtolower((string)preg_replace('/[\s_-]+/', '', $preview['campaign'])) !== 'blackfriday') {
        throw new DomainException('Black Friday 30%, 97,930₮-ийн тооцоо таарсангүй.');
    }
    if ($discounted && (($service['campaignDiscount'] ?? null) != $changes['campaignDiscount']
        || (float)($service['campaignDiscountAmount'] ?? 0) !== 41970.0 || (int)($service['serviceCommissionBasisVersion'] ?? 0) !== 1)) {
        throw new DomainException('Өмнө хадгалсан Black Friday хямдралын мэдээлэл таарсангүй.');
    }
    $groupId = (string)($payment['groupId'] ?? '');
    $groups = array_filter($sections['customerGroups'] ?? [], static fn($g) =>
        is_array($g) && $groupId !== '' && (string)($g['id'] ?? '') === $groupId);
    $gi = array_key_first($groups);
    $group = $groups[$gi] ?? null;
    if (count($groups) !== 1 || ($payment['groupPaymentDate'] ?? '') !== $payment['date']
        || (float)($payment['groupSpentAmount'] ?? -1) !== 139900.0 || (float)($payment['groupBonusEligibleAmount'] ?? -1) !== 139900.0
        || (float)($payment['groupBonusPercent'] ?? -1) !== 2.0 || (float)($payment['groupBonusEarned'] ?? -1) !== 2798.0
        || !is_numeric($group['spent2y'] ?? null) || !is_numeric($group['bonusPool'] ?? null)
        || (float)$group['spent2y'] < 139900 || (float)$group['bonusPool'] < 2798) {
        throw new DomainException('Картын төлбөртэй холбоотой групп бонусын бүртгэл таарсангүй. Өөрчлөлт хийгээгүй.');
    }
    $earned = (int)round(97930 * (float)$payment['groupBonusPercent'] / 100);
    $payments[array_key_first($payments)] = array_replace($payment, ['amount' => 97930, 'paidAmount' => 97930,
        'groupSpentAmount' => 97930, 'groupBonusEligibleAmount' => 97930, 'groupBonusEarned' => $earned]);
    $changes['payments'] = $payments;
    $meta = ['historicCorrection' => true, 'groupIndex' => $gi, 'groupChanges' => [
        'spent2y' => (float)$group['spent2y'] + 97930 - 139900, 'bonusPool' => (float)$group['bonusPool'] + $earned - 2798,
    ]];
    $preview = array_replace($preview, ['date' => $service['date'], 'oldTotal' => (float)$service['price'],
        'paid' => 97930.0, 'overpaid' => 0.0, 'basisDelta' => 0.0,
        'summary' => '80089583 · 2026-11-25 · Уургийн эмчилгээ · Black Friday 30% · Үнэ 97,930₮. 19:36-ын картын дүн 139,900₮ → 97,930₮. Үлдэгдэл, илүү төлөлт 0₮. Энэ төлбөрийн групп бонус 2,798₮ → 1,959₮. Шинэ төлбөр, буцаалт хийхгүй.',
        'auditTitle' => 'card_amount_and_service_price_corrected',
        'token' => hash('sha256', json_encode(['10', $customer, $group, $changes, $meta], JSON_THROW_ON_ERROR))]);
    return [$ci, $si, $changes, $preview, $meta];
}

function temporary_unpaid_course_promotion_plan(array $sections, array $request): array
{
    $date = '2026-12-01';
    $salon = 'Хан-Уул салбар';
    $base = 949900.0;
    if (($request['date'] ?? '') !== $date) throw new DomainException('Курсын 12-р сарын 1-ний огноог баталгаажуулна уу.');
    [$customer] = temporary_repair_backup($sections, '11');
    $matches = array_filter($customer['serviceHistory'] ?? [], static fn($row) => is_array($row)
        && !empty($row['id']) && ($row['kind'] ?? '') === 'course' && ($row['date'] ?? '') === $date
        && ($row['salon'] ?? '') === $salon && (float)($row['basePrice'] ?? 0) === $base
        && preg_match('~^Уургийн курс эмчилгээ(?:\s*/\s*8\s*удаагийн\s*оролт\s*/)?$~u', trim((string)($row['service'] ?? $row['title'] ?? ''))) === 1
        && empty($row['deleted']) && empty($row['deletedAt']));
    if (count($matches) !== 1) throw new DomainException('12-р сарын 1-ний тохирох нэг курс олдсонгүй.');
    $si = array_key_first($matches);
    $service = $matches[$si];
    if ((float)($service['price'] ?? 0) !== $base || (float)($service['balance'] ?? -1) !== $base
        || (int)($service['visitsTotal'] ?? 0) !== 8 || !empty($service['payments']) || !empty($service['prepaid'])
        || !empty($service['transferClosed']) || !empty($service['courseClosedWithoutTransfer']) || !empty($service['creditTransfers'])
        || !empty($service['employeeDiscountAmount']) || !empty($service['campaignDiscount']) || !empty($service['campaignDiscountAmount'])
        || !empty($service['promotionSnapshot']) || !empty($service['requestedPromotionId']) || !empty($service['friendVisitId'])) {
        throw new DomainException('Курс төлбөртэй, аль хэдийн хөнгөлөлттэй эсвэл дүн нь өөрчлөгдсөн байна. Залруулга хийгээгүй.');
    }
    $visits = $service['visits'] ?? [];
    $expectedVisits = [1 => ['2026-12-01', 'Батцэцэг'], 2 => ['2026-12-04', 'Бадамханд'], 3 => ['2026-12-06', 'Батцэцэг']];
    $seen = [];
    foreach ($visits as $visit) {
        if (!is_array($visit)) throw new DomainException('Курсын оролтын мэдээлэл буруу байна.');
        $number = (int)($visit['number'] ?? 0);
        if (isset($seen[$number]) || ($expectedVisits[$number] ?? null) !== [$visit['date'] ?? '', $visit['staff'] ?? '']
            || !empty($visit['deleted']) || !empty($visit['deletedAt']) || !empty($visit['vipRoomFee']) || !empty($visit['masterStaffFee'])) {
            throw new DomainException('Курсын гурван оролт зурагтай таарсангүй. Залруулга хийгээгүй.');
        }
        $seen[$number] = true;
    }
    if (count($seen) !== 3) throw new DomainException('Курсын гурван оролт бүрэн таарсангүй.');
    foreach ($customer['creditLedger'] ?? [] as $entry) {
        if ((string)($entry['sourceServiceId'] ?? '') === (string)$service['id'] || (string)($entry['targetServiceId'] ?? '') === (string)$service['id']) {
            throw new DomainException('Курс үлдэгдэл шилжүүлсэн гүйлгээтэй байна. Залруулга хийгээгүй.');
        }
    }
    $rule = null;
    foreach (active_promotion_rules($sections['generalSettings'] ?? []) as $candidate) {
        if (($candidate['id'] ?? '') === 'three-friends') { $rule = $candidate; break; }
    }
    if (!$rule || ($rule['type'] ?? '') !== 'group' || (int)($rule['percent'] ?? 0) !== 10
        || empty($rule['startDate']) || !promotion_rule_available_on($rule, $date, $date)) {
        throw new DomainException('12-р сарын 1-нд хүчинтэй «3 найз» 10%-ийн тохиргоо таарсангүй.');
    }
    $potentialCampaigns = array_filter($sections['discounts'] ?? [], static fn($row) => is_array($row)
        && empty($row['deleted']) && ($row['active'] ?? true) !== false && (float)($row['percent'] ?? 0) > 0
        && !empty($row['startDate']) && $row['startDate'] <= $date && (empty($row['endDate']) || $row['endDate'] >= $date)
        && in_array($salon, $row['salons'] ?? [], true)
        && (bool)array_filter($row['services'] ?? [], static fn($key) => is_string($key) && str_starts_with($key, 'course:')));
    if ($potentialCampaigns) {
        [, , , $campaign] = service_campaign_reprice_plan($sections, [
            'customerId' => $customer['id'], 'serviceId' => $service['id'], 'date' => $date,
        ], $date, true, false, true);
        if ($campaign) throw new DomainException('Энэ өдөр зарласан хямдрал үйлчлэх тул давхар урамшуулал бодохгүй.');
    }
    $customers = array_filter($sections['customers'] ?? [], static fn($row) => is_array($row)
        && (string)($row['id'] ?? '') === (string)$customer['id']);
    if (count($customers) !== 1) throw new DomainException('Хэрэглэгчийн бүртгэл тодорхойгүй байна.');
    $discount = round($base * 0.10);
    $changes = [
        'campaignDiscount' => ['id' => 'promotion:three-friends', 'name' => $rule['name'], 'percent' => 10],
        'campaignDiscountAmount' => $discount, 'serviceCommissionBasisVersion' => 1, 'balance' => $base - $discount,
        'promotionSnapshot' => ['id' => 'three-friends', 'type' => 'group', 'name' => $rule['name'], 'percent' => 10,
            'date' => $date, 'applied' => true, 'amount' => $discount, 'source' => 'temporary-repair'],
    ];
    $preview = [
        'summary' => '2026-12-01 · Хан-Уул салбар · Уургийн курс · 3 найз 10% · Үнэ, үлдэгдэл 949,900₮ → 854,910₮. Гурван оролт, огноо, ажилтан хэвээр. Шинэ төлбөр бүртгэхгүй.',
        'date' => $date, 'auditTitle' => 'unpaid_course_promotion_corrected',
        'token' => hash('sha256', json_encode(['11', $customer, $rule, $changes], JSON_THROW_ON_ERROR)),
    ];
    return [array_key_first($customers), $si, $changes, $preview, ['historicCorrection' => true]];
}

function temporary_black_friday_course_transfer_plan(array $sections, array $request): array
{
    $paidDate = '2026-11-17';
    $courseDate = '2026-12-10';
    $base = 949900;
    $paid = 664930;
    $salon = 'Чингэлтэй салбар';
    if (($request['date'] ?? '') !== $paidDate) throw new DomainException('11-р сарын 17-ны дансны шилжүүлгийг баталгаажуулна уу.');
    [$customer] = temporary_repair_backup($sections, '12');
    $matches = array_filter($customer['serviceHistory'] ?? [], static fn($s) => is_array($s)
        && !empty($s['id']) && ($s['kind'] ?? '') === 'course' && ($s['date'] ?? '') === $courseDate
        && ($s['salon'] ?? '') === $salon && empty($s['deleted']) && empty($s['deletedAt'])
        && preg_match('~^Уургийн курс эмчилгээ(?:\s*/\s*8\s*удаагийн\s*оролт\s*/)?$~u', trim((string)($s['service'] ?? $s['title'] ?? ''))) === 1);
    if (count($matches) !== 1) throw new DomainException('12-р сарын 10-ны тохирох нэг курс олдсонгүй.');
    $si = array_key_first($matches);
    $service = $matches[$si];
    if ((float)($service['basePrice'] ?? 0) !== (float)$base || (float)($service['price'] ?? 0) !== (float)$base
        || (float)($service['balance'] ?? -1) !== (float)$base || (int)($service['visitsTotal'] ?? 0) !== 8
        || !empty($service['payments']) || !empty($service['prepaid']) || !empty($service['transferClosed'])
        || !empty($service['courseClosedWithoutTransfer']) || !empty($service['creditTransfers'])
        || !empty($service['campaignDiscount']) || !empty($service['campaignDiscountAmount'])
        || !empty($service['employeeDiscountAmount']) || !empty($service['promotionSnapshot'])
        || !empty($service['requestedPromotionId']) || !empty($service['friendVisitId'])) {
        throw new DomainException('Курсын төлбөр эсвэл үнэ аль хэдийн өөрчлөгдсөн байна. Давхар төлбөр бүртгэхгүй.');
    }
    $visits = array_values((array)($service['visits'] ?? []));
    $visit = $visits[0] ?? [];
    if (count($visits) !== 1 || !is_array($visit) || (int)($visit['number'] ?? 0) !== 1
        || ($visit['date'] ?? '') !== $courseDate || ($visit['staff'] ?? '') !== 'Уранцэцэг'
        || !empty($visit['deleted']) || !empty($visit['deletedAt'])
        || !empty($visit['vipRoomFee']) || !empty($visit['masterStaffFee'])) {
        throw new DomainException('12-р сарын 10-ны оролт зурагтай таарсангүй. Бүртгэлд хүрээгүй.');
    }
    foreach ($customer['serviceHistory'] ?? [] as $other) {
        foreach ($other['payments'] ?? [] as $payment) {
            if (is_array($payment) && empty($payment['reversedAt']) && empty($payment['deleted']) && empty($payment['deletedAt'])
                && (float)($payment['paidAmount'] ?? $payment['amount'] ?? 0) === (float)$paid
                && ($payment['date'] ?? '') === $paidDate) {
                throw new DomainException('11-р сарын 17-ны ижил дүнтэй төлбөр өөр үйлчилгээнд бүртгэлтэй байна.');
            }
        }
    }
    foreach ($customer['creditLedger'] ?? [] as $entry) {
        if (in_array((string)$service['id'], [(string)($entry['sourceServiceId'] ?? ''), (string)($entry['targetServiceId'] ?? '')], true)) {
            throw new DomainException('Курстай холбоотой кредитийн гүйлгээ байгаа тул автоматаар засахгүй.');
        }
    }
    $groups = array_filter($sections['customerGroups'] ?? [], static fn($g) => is_array($g)
        && !empty($customer['groupId']) && (string)($g['id'] ?? '') === (string)$customer['groupId']);
    $gi = array_key_first($groups);
    $group = $groups[$gi] ?? null;
    $tiers = $sections['pricePolicy']['bonusTiers'] ?? [['threshold' => 0, 'percent' => 2], ['threshold' => 2000000, 'percent' => 3]];
    $spent = $group['spent2y'] ?? null;
    $pool = $group['bonusPool'] ?? null;
    $percent = 0;
    foreach ($tiers as $tier) {
        if (is_array($tier) && is_numeric($tier['threshold'] ?? null) && (float)$tier['threshold'] <= (float)$spent + $paid) $percent = (float)($tier['percent'] ?? 0);
    }
    if (count($groups) !== 1 || array_map('strval', (array)($group['members'] ?? [])) !== [(string)$customer['id']]
        || ($customer['type'] ?? 'Хэрэглэгч') !== 'Хэрэглэгч' || ($sections['customerTypeRules']['Хэрэглэгч']['dynamic'] ?? true) !== true
        || !is_numeric($spent) || (float)$spent < 0 || !is_numeric($pool) || (float)$pool < 0 || (float)$percent !== 2.0) {
        throw new DomainException('Группийн 2%-ийн бонусын нөхцөл таарсангүй. Төлбөр нэмээгүй.');
    }
    [$ci, , $changes, $pricing] = service_campaign_reprice_plan($sections, [
        'customerId' => $customer['id'], 'serviceId' => $service['id'], 'date' => $paidDate,
    ], $paidDate, true);
    if ((float)$pricing['percent'] !== 30.0 || (float)$pricing['total'] !== (float)$paid || (float)$pricing['paid'] !== 0.0
        || strtolower((string)preg_replace('/[\s_-]+/', '', $pricing['campaign'])) !== 'blackfriday') {
        throw new DomainException('11-р сарын 17-ны Black Friday 30%, 664,930₮-ийн тооцоо таарсангүй.');
    }
    $bonus = (int)round($paid * 0.02);
    $payment = ['id' => 'repair-case12-' . hash('sha256', (string)$customer['id'] . '/' . (string)$service['id']),
        'date' => $paidDate, 'dateCorrected' => true, 'amount' => $paid, 'paidAmount' => $paid, 'bonusAmount' => 0,
        'method' => 'transfer', 'methodLabel' => 'Данс', 'groupId' => $group['id'], 'groupBonusUsed' => 0,
        'groupPaymentDate' => $paidDate, 'groupSpentAmount' => $paid, 'groupBonusEligibleAmount' => $paid,
        'groupBonusEarned' => $bonus, 'groupBonusPercent' => 2];
    $changes = array_replace($changes, ['balance' => 0, 'payments' => [$payment], 'paymentFormOpen' => false]);
    $groupChanges = ['spent2y' => (float)$spent + $paid, 'bonusPool' => (float)$pool + $bonus];
    $preview = [
        'summary' => 'Мэндбаяр · Black Friday 30% · 949,900₮ → 664,930₮ · 2026-11-17 Данс 664,930₮ · Үлдэгдэл 0₮ · Групп бонус +13,299₮ · 2026-12-10-ны оролт, Уранцэцэг хэвээр.',
        'auditTitle' => 'historical_black_friday_transfer_recorded',
        'token' => hash('sha256', json_encode(['12', $customer, $group, $changes, $groupChanges], JSON_THROW_ON_ERROR)),
    ];
    return [$ci, $si, $changes, $preview, ['historicCorrection' => true, 'paymentInsert' => true, 'groupIndex' => $gi, 'groupChanges' => $groupChanges]];
}

function service_campaign_reprice_plan(array $sections, array $request, string $cutoff, bool $useRequestedDate = false, bool $allowPendingPrepaid = false, bool $allowNoCampaign = false): array
{
    $customerId = (string)($request['customerId'] ?? '');
    $serviceId = (string)($request['serviceId'] ?? '');
    $customers = array_filter((array)($sections['customers'] ?? []), static fn($row) =>
        is_array($row) && $customerId !== '' && (string)($row['id'] ?? '') === $customerId);
    if (count($customers) !== 1) throw new DomainException('Хэрэглэгчийн бүртгэл тодорхойгүй байна.');
    $ci = array_key_first($customers);
    $customer = $customers[$ci];
    $services = array_filter((array)($customer['serviceHistory'] ?? []), static fn($row) =>
        is_array($row) && $serviceId !== '' && (string)($row['id'] ?? '') === $serviceId);
    if (count($services) !== 1 || !empty($customer['deleted']) || !empty($customer['deletedAt'])) throw new DomainException('Үйлчилгээ олдсонгүй.');
    $si = array_key_first($services);
    $service = $services[$si];
    $kind = $service['kind'] ?? '';
    $date = (string)($useRequestedDate ? ($request['date'] ?? '') : ($service['date'] ?? ''));
    $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    $salon = (string)($service['salon'] ?? '');
    if (!in_array($kind, ['single', 'course'], true) || !$day || $day->format('Y-m-d') !== $date
        || $salon === '' || $date !== ($request['date'] ?? '') || !empty($service['deleted']) || !empty($service['deletedAt'])
        || !empty($service['transferClosed']) || (!empty($service['prepaid']) && !($allowPendingPrepaid && ($service['prepaidPending'] ?? false) === true))) {
        throw new DomainException('Үйлчилгээний хадгалсан огноо, төлөвийг шалгана уу.');
    }
    if ($date < $cutoff) throw new DomainException('Засварлах хугацаа дууссан байна.');
    $clean = static fn(string $name): string => trim(preg_replace('/\s+/u', ' ', preg_replace(
        ['/\s*\/\s*\d+\s*удаагийн\s*оролт\s*\/\s*/iu', '/\s*\/\s*хүүхэд\s*\/\s*/iu', '/\s*[Хх]үүхэд\s*/u'], ' ', $name) ?? $name) ?? $name);
    $name = $clean((string)($service['service'] ?? $service['title'] ?? ''));
    $keys = [];
    $priceKeys = [];
    foreach ((array)($sections['_serviceSettings']['data'][$kind] ?? []) as $entry) {
        if (!is_array($entry) || $name === '') continue;
        $names = array_map($clean, array_map('strval', array_merge([$entry['name'] ?? ''], (array)($entry['previousNames'] ?? []))));
        if (!in_array($name, $names, true)) continue;
        $code = (string)($entry['code'] ?? '');
        $key = $kind . ':' . $code . ':' . ($entry['name'] ?? '');
        $keys[$key] = $code !== '' ? $kind . ':' . $code . ':' : '';
        foreach (array_merge([$entry], (array)($entry['priceVersions'] ?? [])) as $version) {
            if (is_array($version) && (float)($version['price'] ?? 0) === (float)($service['basePrice'] ?? 0)) $priceKeys[$key] = $keys[$key];
        }
    }
    if (count($keys) > 1 && count($priceKeys) === 1) $keys = $priceKeys;
    if (count($keys) !== 1) throw new DomainException('Каталогийн үйлчилгээг нэг утгаар таньж чадсангүй. Үйлчилгээний нэр, кодыг шалгана уу.');
    $key = array_key_first($keys);
    $prefix = $keys[$key];
    $eligible = [];
    foreach ((array)($sections['discounts'] ?? []) as $discount) {
        if (!is_array($discount) || empty($discount['id']) || !empty($discount['deleted']) || ($discount['active'] ?? true) === false
            || empty($discount['startDate']) || $discount['startDate'] > $date || (!empty($discount['endDate']) && $discount['endDate'] < $date)
            || !in_array($salon, (array)($discount['salons'] ?? []), true)
            || (!empty($discount['days']) && !in_array($day->format('w'), array_map('strval', (array)$discount['days']), true))
            || (float)($discount['percent'] ?? 0) <= 0) continue;
        foreach ((array)($discount['services'] ?? []) as $selection) {
            if ($selection === $key || ($prefix !== '' && str_starts_with((string)$selection, $prefix))) {
                $eligible[] = $discount;
                break;
            }
        }
    }
    usort($eligible, static fn($a, $b) => (float)$b['percent'] <=> (float)$a['percent'] ?: strcmp((string)$a['id'], (string)$b['id']));
    $campaign = $eligible[0] ?? null;
    if (!$campaign && $allowNoCampaign) return [$ci, $si, [], []];
    if (!$campaign) throw new DomainException('Энэ өдөр, салбар, үйлчилгээнд тохирох хадгалсан хямдрал алга.');
    $base = (float)($service['basePrice'] ?? 0);
    if ($base <= 0) throw new DomainException('Үйлчилгээний анхны үндсэн үнэ байхгүй байна.');
    $employee = (float)($service['employeeDiscountAmount'] ?? 0);
    $extras = 0;
    if ($kind === 'course') {
        foreach ((array)($service['visits'] ?? []) as $visit) {
            $extras += (float)($visit['vipRoomFee'] ?? 0) + (float)($visit['masterStaffFee'] ?? 0);
        }
    } else {
        $extras = (float)($service['vipRoomFee'] ?? 0) + (float)($service['masterStaffFee'] ?? 0);
    }
    $oldDiscount = (float)($service['campaignDiscountAmount'] ?? 0);
    $oldTotal = $kind === 'course' ? max(0, $base + $extras - $employee - $oldDiscount) : (float)($service['price'] ?? 0);
    $percent = min(100, (float)$campaign['percent']);
    $amount = round($base * $percent / 100);
    $total = max(0, $base + $extras - $employee - $amount);
    $payments = (array)($service['payments'] ?? []);
    $paid = $payments ? array_sum(array_map(static fn($row) => (float)(($row['amount'] ?? 0) ?: ($row['paidAmount'] ?? 0)), $payments))
        : max(0, $oldTotal - (float)($service['balance'] ?? 0));
    if (!$payments && $paid > $total) throw new DomainException('Төлбөрийн задаргаагүй хуучин бичлэгт илүү төлөлт үүсэх тул автоматаар тооцохгүй.');
    $balance = max(0, $total - $paid);
    $snapshot = ['id' => $campaign['id'], 'name' => (string)($campaign['name'] ?? ''), 'percent' => $percent, 'serviceKey' => $key];
    $changes = ['campaignDiscount' => $snapshot, 'campaignDiscountAmount' => $amount, 'serviceCommissionBasisVersion' => 1, 'balance' => $balance];
    if ($kind === 'single') $changes['price'] = $total;
    if (array_replace($service, $changes) == $service) throw new DomainException('Энэ хямдрал аль хэдийн тооцогдсон байна.');
    $basis = static fn(float $discount): float => $base - $employee - $discount > 0
        ? $base * min(1, $paid / ($base - $employee - $discount)) : 0;
    $preview = ['date' => $date, 'salon' => $salon, 'service' => $name, 'campaign' => $snapshot['name'], 'percent' => $percent,
        'oldTotal' => $oldTotal, 'total' => $total, 'paid' => $paid, 'balance' => $balance, 'overpaid' => max(0, $paid - $total),
        'basisDelta' => $basis($amount) - ((int)($service['serviceCommissionBasisVersion'] ?? 0) === 1 ? $basis($oldDiscount) : min($base, $paid)),
        'token' => hash('sha256', json_encode([$customerId, $service, $changes], JSON_THROW_ON_ERROR))];
    return [$ci, $si, $changes, $preview];
}
