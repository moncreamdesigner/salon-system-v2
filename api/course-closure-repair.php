<?php
declare(strict_types=1);

// One admin-only reconciliation: do not accept prices, dates, or targets from a client.
function temporary_course_closure_repair(array $sections, array $request, string $cutoff): array
{
    $day = '2026-12-03';
    $branch = 'Хан-Уул салбар';
    $visitPrices = ['2026-11-03' => 139900, '2026-11-08' => 119900];
    $coursePaid = 449900;
    $oldCredit = 210100;
    $used = array_sum($visitPrices);
    $newCredit = $coursePaid - $used;
    if (($request['date'] ?? '') !== $day || $day < $cutoff) throw new DomainException('Хаалтын 12-р сарын 3-ны огноо эсвэл засварлах хугацааг шалгана уу.');
    [$customer] = temporary_repair_backup($sections, '9');
    $ci = array_search($customer, $sections['customers'], true);
    $courseIndexes = $saleIndexes = [];
    foreach ($customer['serviceHistory'] ?? [] as $i => $service) {
        if (!is_array($service) || empty($service['id']) || !empty($service['deleted']) || !empty($service['deletedAt'])
            || ($service['salon'] ?? '') !== $branch) continue;
        $name = (string)($service['service'] ?? $service['title'] ?? '');
        if (($service['kind'] ?? '') === 'course' && ($service['date'] ?? '') === '2026-11-03'
            && str_starts_with($name, 'Хуурай үсний курс эмчилгээ') && !empty($service['transferClosed'])
            && (float)($service['basePrice'] ?? 0) === (float)$coursePaid && (int)($service['visitsTotal'] ?? 0) === 4
            && (float)($service['balance'] ?? 0) === 0.0
            && empty($service['campaignDiscountAmount']) && empty($service['employeeDiscountAmount'])) $courseIndexes[] = $i;
        if (in_array($service['kind'] ?? '', ['kass','product'], true) && ($service['date'] ?? '') === '2026-11-08'
            && (float)($service['price'] ?? 0) === (float)$newCredit && (float)($service['balance'] ?? 0) === (float)$newCredit
            && empty($service['payments'])) {
            $lineAmounts = array_map(static fn($p) => (int)($p['lineTotal'] ?? ((float)($p['unitPrice'] ?? $p['price'] ?? 0) * (float)($p['qty'] ?? 0))), (array)($service['products'] ?? []));
            sort($lineAmounts);
            if ($lineAmounts === [16100,16100,17900,20600,26900,26900,31500,34100]) $saleIndexes[] = $i;
        }
    }
    if (count($courseIndexes) !== 1 || count($saleIndexes) !== 1) throw new DomainException('Хаасан курс эсвэл төлбөр ороогүй 190,100₮-ийн найман бараа яг таарсангүй.');
    $si = $courseIndexes[0];
    $ki = $saleIndexes[0];
    $course = $customer['serviceHistory'][$si];
    $sale = $customer['serviceHistory'][$ki];
    $eligiblePayments = 0.0;
    foreach ($course['payments'] ?? [] as $payment) {
        if (!is_array($payment) || !empty($payment['deleted']) || !empty($payment['deletedAt']) || !empty($payment['reversedAt'])
            || in_array($payment['method'] ?? '', ['bonus','voucher','customer_credit','credit_transfer'], true)) continue;
        $eligiblePayments += (float)($payment['paidAmount'] ?? $payment['amount'] ?? 0);
    }
    $closure = $course['courseClosurePricing'] ?? [];
    $transferId = (string)($closure['id'] ?? '');
    if ($eligiblePayments !== (float)$coursePaid || ($closure['date'] ?? '') !== $day || $transferId === ''
        || (int)($closure['usedVisits'] ?? 0) !== 2 || (int)($closure['singleVisitPrice'] ?? 0) !== 119900
        || (int)($closure['usedValue'] ?? 0) !== 239800 || (int)($closure['transferredAmount'] ?? 0) !== $oldCredit) {
        throw new DomainException('Курсын төлөлт эсвэл анхны хаалтын дүн өөрчлөгдсөн байна.');
    }
    $visits = array_values(array_filter($course['visits'] ?? [], static fn($v) => is_array($v) && empty($v['deleted']) && empty($v['deletedAt'])));
    $visitDates = array_column($visits, 'date');
    sort($visitDates);
    if ($visitDates !== array_keys($visitPrices)) throw new DomainException('Хаасан хоёр оролтын огноо таарсангүй.');
    foreach ($visits as $visit) {
        if (!empty($visit['vipRoomFee']) || !empty($visit['masterStaffFee'])) throw new DomainException('Оролт дээр нэмэлт үйлчилгээний төлбөр байна.');
    }

    $ledger = (array)($customer['creditLedger'] ?? []);
    $ledgerKeys = [];
    $net = 0.0;
    foreach ($ledger as $index => $entry) {
        if (!is_array($entry)) throw new DomainException('Шилжүүлсэн үлдэгдлийн бүртгэл буруу байна.');
        $net += (float)($entry['amount'] ?? 0);
        if ((string)($entry['sourceServiceId'] ?? '') === (string)$course['id']) $ledgerKeys[] = $index;
        if ((string)($entry['targetServiceId'] ?? '') === (string)$sale['id']) throw new DomainException('Бараанд үлдэгдэл ашигласан бүртгэл аль хэдийн байна.');
    }
    $transfers = (array)($course['creditTransfers'] ?? []);
    $ledgerIndex = $ledgerKeys[0] ?? null;
    $source = $ledger[$ledgerIndex] ?? [];
    $transferIndex = array_key_first($transfers);
    if (count($ledgerKeys) !== 1 || count($transfers) !== 1 || $net !== (float)$oldCredit
        || ($source['type'] ?? '') !== 'course_transfer' || ($source['id'] ?? '') !== $transferId
        || ($source['date'] ?? '') !== $day || (int)($source['amount'] ?? 0) !== $oldCredit
        || ($transfers[$transferIndex]['ledgerEntryId'] ?? '') !== $transferId || (int)($transfers[$transferIndex]['amount'] ?? 0) !== $oldCredit) {
        throw new DomainException('210,100₮-ийн шилжүүлсэн үлдэгдлийг нэг утгаар тулгаж чадсангүй.');
    }
    $adjustments = (array)($course['closurePerformanceAdjustments'] ?? []);
    $checkedDates = [];
    $delta = 0;
    foreach ($adjustments as &$adjustment) {
        $originalDate = (string)($adjustment['originalVisitDate'] ?? '');
        $rate = (float)($adjustment['rate'] ?? -1);
        if (!isset($visitPrices[$originalDate]) || isset($checkedDates[$originalDate]) || ($adjustment['date'] ?? '') !== $day
            || empty($adjustment['staff']) || ($adjustment['salon'] ?? '') !== $branch || !empty($adjustment['deleted'])
            || ($adjustment['sourceType'] ?? '') !== 'course_closure' || $rate < 0 || $rate > 100
            || (float)($adjustment['revenue'] ?? 0) !== 7425.0
            || (float)($adjustment['commission'] ?? -1) !== round(7425 * $rate / 100)) {
            throw new DomainException('Ажилтны анхны хаалтын урамшууллыг тулгаж чадсангүй.');
        }
        $checkedDates[$originalDate] = true;
        $beforeCommission = (int)$adjustment['commission'];
        $adjustment['revenue'] = $visitPrices[$originalDate] - 112475;
        $adjustment['commission'] = (int)round($adjustment['revenue'] * $rate / 100);
        $delta += $adjustment['commission'] - $beforeCommission;
    }
    unset($adjustment);
    if (count($checkedDates) !== 2) throw new DomainException('Хоёр оролтын урамшууллын мөр бүрэн олдсонгүй.');

    $closure['usedValue'] = $used;
    $closure['repricingDifference'] = $used - 224950;
    $closure['transferredAmount'] = $newCredit;
    $closure['visitPrices'] = $visitPrices;
    $transfers[$transferIndex]['amount'] = $newCredit;
    $ledger[$ledgerIndex]['amount'] = $newCredit;
    $paymentId = 'credit-repair-' . hash('sha256', $transferId . '/' . $sale['id']);
    $courseChanges = ['courseClosurePricing' => $closure, 'creditTransfers' => $transfers, 'closurePerformanceAdjustments' => $adjustments];
    $saleChanges = ['balance' => 0, 'payments' => [[
        'id' => $paymentId, 'method' => 'customer_credit', 'methodLabel' => 'Шилжүүлсэн үлдэгдлээс', 'internalCredit' => true,
        'date' => $day, 'amount' => $newCredit, 'paidAmount' => $newCredit, 'bonusAmount' => 0,
    ]]];
    array_unshift($ledger, ['id' => $paymentId . '-use', 'type' => 'credit_payment', 'amount' => -$newCredit, 'date' => $day,
        'targetServiceId' => $sale['id'], 'targetTitle' => 'Касс · 8 бараа', 'paymentId' => $paymentId]);
    $preview = ['summary' => "94001169 · Курс 139,900₮ + 119,900₮ = 259,800₮. Үлдэгдэл 210,100₮ → 190,100₮ → 8 барааны төлбөр. Барааны өр ба шилжүүлсэн үлдэгдэл 0₮. Ажилтны урамшууллын зөрүү: {$delta}₮. Групп бонус, кассын мөнгөн орлого өөрчлөгдөхгүй.",
        'date' => $day, 'auditTitle' => 'course_closure_credit_corrected',
        'token' => hash('sha256', json_encode([$customer, $courseChanges, $saleChanges, $ledger], JSON_THROW_ON_ERROR))];
    return [$ci, $si, $courseChanges, $preview, ['services' => [$si => $courseChanges, $ki => $saleChanges], 'creditLedger' => $ledger, 'internalSaleIndex' => $ki]];
}
