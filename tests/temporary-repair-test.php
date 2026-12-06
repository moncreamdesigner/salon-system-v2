<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../api/service-campaign-reprice.php';
require __DIR__ . '/../api/service-campaigns.php';
require __DIR__ . '/../api/prepaid-services.php';
function check(bool $valid): void { if (!$valid) throw new RuntimeException('Temporary repair assertion failed'); }
function rejects(callable $fn): void {
    try { $fn(); } catch (DomainException) { return; }
    throw new RuntimeException('Expected protected refusal');
}
$date = '2026-11-17';
$salon = 'Чингэлтэй салбар';
$service = ['id'=>'s', 'kind'=>'single', 'service'=>'Тэжээлийн эмчилгээ', 'date'=>'2026-11-18', 'salon'=>$salon,
    'basePrice'=>71900, 'price'=>71900, 'balance'=>21570, 'payments'=>[['id'=>'p', 'date'=>'2026-11-18', 'amount'=>50330]]];
$prepaid = array_replace($service, ['id'=>'p-service', 'date'=>'', 'basePrice'=>119900, 'prepaid'=>true, 'prepaidPending'=>true,
    'price'=>83930, 'balance'=>0, 'payments'=>[['id'=>'pay', 'date'=>$date, 'createdAt'=>"$date 19:53", 'method'=>'previous_payment', 'amount'=>83930]]]);
$customers = [];
foreach (temporary_repair_phones() as $i => $phone) $customers[] = ['id'=>$i+1, 'phone'=>$phone, 'serviceHistory'=>[]];
$customers[1]['serviceHistory'] = [$service];
$customers[3]['serviceHistory'] = [$prepaid];
$sections = [
    'customers'=>array_merge($customers, [['id'=>5, 'phone'=>'00000000']]),
    '_serviceSettings'=>['data'=>['single'=>[['name'=>'Тэжээлийн эмчилгээ', 'code'=>'s', 'price'=>71900]]]],
    'discounts'=>[['id'=>'d', 'name'=>'Black Friday', 'percent'=>30, 'startDate'=>'2026-11-11', 'endDate'=>$date,
        'days'=>['2'], 'salons'=>[$salon], 'services'=>['single:s:Тэжээлийн эмчилгээ']]],
];
check(temporary_repair_backup($sections) === $customers);
[, , $changes, $preview] = temporary_repair_plan($sections, ['case'=>'2','date'=>$date], '2026-11-16');
check($preview['total'] === 50330.0 && $preview['balance'] === 0 && $changes['date'] === $date);
check(array_replace($service, $changes)['payments'] === $service['payments']);
rejects(fn()=>temporary_repair_plan($sections, ['case'=>'2'], '2026-11-16'));
rejects(fn()=>temporary_repair_plan($sections, ['case'=>'5','date'=>$date], '2026-11-16'));
$bankPayment = ['id'=>'bank', 'method'=>'transfer', 'amount'=>139900, 'paidAmount'=>139900, 'bonusAmount'=>0,
    'date'=>'2026-11-19', 'groupPaymentDate'=>'2026-11-19', 'createdAt'=>'2026-11-19 15:58'];
$otherPayment = array_replace($bankPayment, ['id'=>'other', 'amount'=>1000]);
$sections['customers'][2]['serviceHistory'] = [array_replace($service, ['service'=>'Уургийн эмчилгээ', 'date'=>$date,
    'basePrice'=>139900, 'price'=>97930, 'campaignDiscountAmount'=>41970, 'balance'=>0, 'payments'=>[$bankPayment, $otherPayment]])];
$dateRequest = ['case'=>'5', 'date'=>$date];
[$ci, $si, $dateChanges, $datePreview] = temporary_repair_plan($sections, $dateRequest, '2026-11-16');
check($ci === 2 && $si === 0 && $datePreview['auditTitle'] === 'payment_date_corrected');
check($dateChanges === ['payments'=>[array_replace($bankPayment, ['date'=>$date, 'groupPaymentDate'=>$date, 'dateCorrected'=>true]), $otherPayment]]);
rejects(fn()=>temporary_repair_plan($sections, $dateRequest, '2026-11-18'));
$duplicate = $sections;
$duplicate['customers'][2]['serviceHistory'][0]['payments'][] = array_replace($bankPayment, ['id'=>'duplicate']);
rejects(fn()=>temporary_repair_plan($duplicate, $dateRequest, '2026-11-16'));
$sections['customers'][2]['serviceHistory'][0] = array_replace($sections['customers'][2]['serviceHistory'][0], $dateChanges);
rejects(fn()=>temporary_repair_plan($sections, $dateRequest, '2026-11-16'));
rejects(fn()=>temporary_repair_plan($sections, ['case'=>'2','date'=>$date], '2026-11-18'));
[, , $changes, $preview] = temporary_repair_plan($sections, ['case'=>'4'], '2026-11-16');
$expected = $prepaid['payments'];
$expected[0]['method'] = 'transfer';
$expected[0]['methodLabel'] = 'Данс';
check($changes === ['payments'=>$expected]);
$sections['customers'][3]['serviceHistory'][0] = array_replace($prepaid, $changes);
rejects(fn()=>temporary_repair_plan($sections, ['case'=>'4'], '2026-11-16'));
$sections['customers'][] = $customers[1];
rejects(fn()=>temporary_repair_backup($sections));
$splitCustomer = ['id'=>6, 'phone'=>'89085351', 'serviceHistory'=>[]];
$bank = array_replace($bankPayment, ['date'=>$date, 'createdAt'=>"$date 10:51", 'groupId'=>9, 'groupSpentAmount'=>139900,
    'groupBonusEligibleAmount'=>139900, 'groupBonusEarned'=>2798, 'groupBonusPercent'=>2, 'groupBonusUsed'=>0, 'groupPaymentDate'=>$date]);
$splitService = array_replace($service, ['service'=>'Уургийн эмчилгээ', 'basePrice'=>139900, 'price'=>139900, 'balance'=>139900, 'payments'=>[], 'date'=>'2026-11-20']);
$splitCustomer['serviceHistory'] = [
    array_replace($splitService, ['id'=>'pending', 'date'=>'', 'prepaid'=>true, 'prepaidPending'=>true, 'balance'=>0, 'payments'=>[$bank]]),
    array_replace($splitService, ['id'=>'served1', 'staff'=>'Молор-Эрдэнэ']),
    array_replace($splitService, ['id'=>'served2', 'staff'=>'Номинзул']),
];
$splitSections = ['customers'=>[$splitCustomer], 'customerGroups'=>[['id'=>9, 'spent2y'=>433300, 'bonusPool'=>8666]],
    '_serviceSettings'=>['data'=>['single'=>[['name'=>'Уургийн эмчилгээ', 'code'=>'p', 'price'=>139900]]]],
    'discounts'=>[array_replace($sections['discounts'][0], ['services'=>['single:p:Уургийн эмчилгээ']])]];
$splitRequest = ['case'=>'6', 'date'=>$date];
[, , , $splitPreview, $splitPlan] = temporary_repair_plan($splitSections, $splitRequest, $date);
$after = $splitSections;
foreach ($splitPlan['services'] as $i => $updates) $after['customers'][0]['serviceHistory'][$i] = array_replace($splitCustomer['serviceHistory'][$i], $updates);
$rows = $after['customers'][0]['serviceHistory'];
check(array_column($rows, 'price') === [97930.0, 97930.0, 97930.0] && array_column($rows, 'balance') === [0, 0, 0]);
check(array_sum(array_map(static fn($row) => $row['payments'][0]['paidAmount'], $rows)) === 293790);
check(count(array_unique(array_map(static fn($row) => $row['payments'][0]['id'], $rows))) === 3 && $rows[0]['payments'][0]['id'] === $bank['id']);
check($rows[0]['prepaidPending'] === true && $rows[0]['date'] === '' && $rows[1]['date'] === '2026-11-20' && $rows[2]['staff'] === 'Номинзул');
check($splitPlan['groupChanges']['spent2y'] === 587190.0 && $splitPlan['groupChanges']['bonusPool'] === 11745.0);
$targets = [['6','pending'], ['6','served1'], ['6','served2']];
assert_prepaid_services_preserved($splitSections, $after, [], $targets);
assert_service_campaign_contracts($splitSections, $after, $targets);
rejects(fn()=>assert_prepaid_services_preserved($splitSections, $after));
rejects(fn()=>assert_service_campaign_contracts($splitSections, $after, [['6','pending']]));
rejects(fn()=>temporary_repair_plan($after, $splitRequest, $date));
rejects(fn()=>temporary_repair_plan($splitSections, $splitRequest, '2026-11-18'));
check(temporary_repair_plan($splitSections, $splitRequest, $date)[3]['token'] === $splitPreview['token']);
$loanName = 'Гүн цэвэрлэгээ /гэмтэлтэй үсний/';
$loan = array_replace($bank, ['id'=>'loan1', 'method'=>'loan_app', 'createdAt'=>"$date 10:56", 'amount'=>59900, 'paidAmount'=>59900,
    'groupSpentAmount'=>59900, 'groupBonusEligibleAmount'=>59900, 'groupBonusEarned'=>1198]);
$loanService = array_replace($splitCustomer['serviceHistory'][0], ['id'=>'loan-service', 'service'=>$loanName, 'salon'=>'Хан-Уул салбар',
    'basePrice'=>59900, 'price'=>59900, 'createdAt'=>$date, 'payments'=>[$loan]]);
$loanSections = ['customers'=>[['id'=>7, 'phone'=>'99040277', 'serviceHistory'=>[$loanService]]],
    'customerGroups'=>[['id'=>9, 'spent2y'=>60000, 'bonusPool'=>1200]],
    '_serviceSettings'=>['data'=>['single'=>[['name'=>$loanName, 'code'=>'deep', 'price'=>59900]]]],
    'discounts'=>[array_replace($sections['discounts'][0], ['salons'=>['Хан-Уул салбар'], 'services'=>["single:deep:$loanName"]])]];
$loanReq = ['case'=>'7', 'date'=>$date];
[, , $loanChanges, , $loanMeta] = temporary_repair_plan($loanSections, $loanReq, '2026-11-21');
check($loanChanges['price'] === 41930.0 && $loanChanges['balance'] === 0);
$newLoan = $loanChanges['payments'][0];
check($newLoan === array_replace($loan, ['amount'=>41930, 'paidAmount'=>41930, 'groupSpentAmount'=>41930, 'groupBonusEligibleAmount'=>41930, 'groupBonusEarned'=>839]));
check($loanMeta['historicCorrection'] === true && $loanMeta['groupChanges'] === ['spent2y'=>42030.0, 'bonusPool'=>841.0]);
$afterLoan = $loanSections;
$afterLoan['customers'][0]['serviceHistory'][0] = array_replace($loanService, $loanChanges);
assert_prepaid_services_preserved($loanSections, $afterLoan, ['role'=>'admin'], [['7','loan-service']]);
assert_service_campaign_contracts($loanSections, $afterLoan, [['7','loan-service']]);
rejects(fn()=>temporary_repair_plan($afterLoan, $loanReq, '2026-11-21'));
rejects(fn()=>temporary_repair_plan($loanSections, ['case'=>'7','date'=>'2026-11-18'], '2026-11-21'));
$loanTwo = array_replace($loanService, ['id'=>'loan-service-2', 'payments'=>[array_replace($loan, ['id'=>'loan2', 'createdAt'=>"$date 14:44"])]]);
$bothLoans = $loanSections;
$bothLoans['customers'][0]['serviceHistory'][] = $loanTwo;
[, $chosenIndex, $secondChanges, $secondPreview] = temporary_repair_plan($bothLoans, ['case'=>'8','date'=>$date], '2026-12-01');
check($chosenIndex === 1 && $secondChanges['price'] === 41930.0 && str_contains($secondPreview['summary'], '14:44'));
check($secondChanges['payments'][0]['id'] === 'loan2' && $secondChanges['payments'][0]['createdAt'] === "$date 14:44");
check(temporary_repair_plan($bothLoans, $loanReq, '2026-12-01')[1] === 0);
rejects(fn()=>temporary_repair_plan($loanSections, ['case'=>'8','date'=>$date], '2026-12-01'));
$closeDay = '2026-12-03';
$courseCredit = ['id'=>'credit1', 'type'=>'course_transfer', 'sourceServiceId'=>'course1', 'date'=>$closeDay, 'amount'=>210100];
$visits = [['id'=>'v1','date'=>'2026-11-03'], ['id'=>'v2','date'=>'2026-11-08']];
$closed = ['id'=>'course1','kind'=>'course','service'=>'Хуурай үсний курс эмчилгээ','date'=>'2026-11-03','salon'=>'Хан-Уул салбар',
    'transferClosed'=>true,'basePrice'=>449900,'balance'=>0,'visitsTotal'=>4,'visits'=>$visits,
    'payments'=>[['id'=>'p1','method'=>'transfer','amount'=>449900,'paidAmount'=>449900]],
    'creditTransfers'=>[$courseCredit+['ledgerEntryId'=>'credit1']],
    'courseClosurePricing'=>['id'=>'credit1','date'=>$closeDay,'usedVisits'=>2,'singleVisitPrice'=>119900,'usedValue'=>239800,'transferredAmount'=>210100],
    'closurePerformanceAdjustments'=>array_map(static fn($visit) => ['sourceId'=>$visit['id'],'originalVisitDate'=>$visit['date'],'date'=>$closeDay,
        'staff'=>'Мөнхзул','salon'=>'Хан-Уул салбар','sourceType'=>'course_closure','revenue'=>7425,'rate'=>10,'commission'=>743], $visits)];
$basket = ['id'=>'sale1','kind'=>'kass','date'=>'2026-11-08','salon'=>'Хан-Уул салбар','price'=>190100,'balance'=>190100,'payments'=>[],
    'products'=>array_map(static fn($n) => ['lineTotal'=>$n,'qty'=>1], [31500,20600,34100,26900,17900,16100,16100,26900])];
$repair = ['customers'=>[['id'=>940,'phone'=>'94001169','creditLedger'=>[$courseCredit],'serviceHistory'=>[$closed,$basket]]]];
$closeReq = ['case'=>'9','date'=>$closeDay];
[, , $repriced, $closePreview, $closePlan] = temporary_repair_plan($repair, $closeReq, '2026-11-30');
check($repriced['courseClosurePricing']['usedValue'] === 259800 && $repriced['courseClosurePricing']['transferredAmount'] === 190100);
check($repriced['creditTransfers'][0]['amount'] === 190100);
check(array_column($repriced['closurePerformanceAdjustments'],'revenue') === [27425,7425]);
check(array_column($repriced['closurePerformanceAdjustments'],'commission') === [2743,743]);
check(str_contains($closePreview['summary'], '2000₮') && !isset($closePlan['groupChanges']));
check($closePlan['services'][1]['balance'] === 0 && $closePlan['services'][1]['payments'][0]['method'] === 'customer_credit');
check(array_sum(array_column($closePlan['creditLedger'],'amount')) === 0);
check($closePlan['creditLedger'][0]['paymentId'] === $closePlan['services'][1]['payments'][0]['id']);
$wrongRepair = $repair;
$wrongRepair['customers'][0]['serviceHistory'][0]['closurePerformanceAdjustments'] = [];
rejects(fn()=>temporary_repair_plan($wrongRepair, $closeReq, '2026-11-30'));
$wrongRepair = $repair;
$wrongRepair['customers'][0]['serviceHistory'][1]['payments'] = [['amount'=>1]];
rejects(fn()=>temporary_repair_plan($wrongRepair, $closeReq, '2026-11-30'));
$unpaid = $splitSections;
$cardPayment = ['id'=>'card1','date'=>'2026-11-25','createdAt'=>'2026-11-25 19:36','method'=>'card','amount'=>139900,'paidAmount'=>139900,'bonusAmount'=>0,
    'groupId'=>'card-group','groupPaymentDate'=>'2026-11-25','groupSpentAmount'=>139900,'groupBonusEligibleAmount'=>139900,
    'groupBonusPercent'=>2,'groupBonusEarned'=>2798,'groupBonusUsed'=>0];
$unpaidService = array_replace($splitService, ['date'=>'2026-11-25', 'staff'=>'Номинзул', 'balance'=>0, 'payments'=>[$cardPayment]]);
$unpaid['customers'] = [['id'=>800,'phone'=>'80089583','serviceHistory'=>[$unpaidService]]];
$unpaid['customerGroups'] = [['id'=>'card-group','spent2y'=>140000,'bonusPool'=>2800,'usedBonus'=>1]];
$unpaidRequest = ['case'=>'10','date'=>$date];
[, , $unpaidChanges, $unpaidPreview, $unpaidMeta] = temporary_repair_plan($unpaid, $unpaidRequest, '2026-12-03');
check($unpaidMeta['historicCorrection'] && $unpaidChanges['price'] === 97930.0 && (float)$unpaidChanges['balance'] === 0.0
    && $unpaidPreview['paid'] === 97930.0 && $unpaidPreview['overpaid'] === 0.0 && $unpaidPreview['basisDelta'] === 0.0);
check($unpaidMeta['groupIndex'] === 0 && $unpaidMeta['groupChanges'] === ['spent2y'=>98030.0,'bonusPool'=>1961.0]);
$fixed = array_replace($unpaidService, $unpaidChanges);
check($fixed['date'] === $unpaidService['date'] && $fixed['staff'] === $unpaidService['staff'] && $fixed['payments'] === [
    array_replace($cardPayment, ['amount'=>97930,'paidAmount'=>97930,'groupSpentAmount'=>97930,'groupBonusEligibleAmount'=>97930,'groupBonusEarned'=>1959])]);
check($fixed['basePrice'] === 139900 && $fixed['serviceCommissionBasisVersion'] === 1);
$previousPriceFix = $unpaid;
$previousPriceFix['customers'][0]['serviceHistory'][0] = array_replace($fixed, ['payments'=>[$cardPayment]]);
[, , $reapplied, $retryPreview] = temporary_repair_plan($previousPriceFix, $unpaidRequest, '2026-12-03');
check($reapplied === $unpaidChanges && $retryPreview['oldTotal'] === 97930.0);
$previousPriceFix['customers'][0]['serviceHistory'][0]['campaignDiscount']['id'] = 'wrong-campaign';
rejects(fn()=>temporary_repair_plan($previousPriceFix, $unpaidRequest, '2026-12-03'));
$corrected = $unpaid;
$corrected['customers'][0]['serviceHistory'][0] = $fixed;
rejects(fn()=>temporary_repair_plan($corrected, $unpaidRequest, '2026-12-03'));
$missingGroup = $unpaid;
$missingGroup['customerGroups'] = [];
rejects(fn()=>temporary_repair_plan($missingGroup, $unpaidRequest, '2026-12-03'));
$unpaid['customers'][0]['serviceHistory'][0]['payments'] = [['amount'=>1000]];
rejects(fn()=>temporary_repair_plan($unpaid, $unpaidRequest, '2026-12-03'));

$courseDate = '2026-12-01';
$courseSalon = 'Хан-Уул салбар';
$courseTitle = 'Уургийн курс эмчилгээ';
$course = ['id'=>'dec-course', 'kind'=>'course', 'service'=>"$courseTitle /8 удаагийн оролт/", 'date'=>$courseDate, 'salon'=>$courseSalon,
    'basePrice'=>949900, 'price'=>949900, 'balance'=>949900, 'visitsTotal'=>8, 'priceSnapshot'=>['basePrice'=>949900], 'payments'=>[], 'visits'=>[
        ['number'=>1, 'date'=>$courseDate, 'staff'=>'Батцэцэг'], ['number'=>2, 'date'=>'2026-12-04', 'staff'=>'Бадамханд'], ['number'=>3, 'date'=>'2026-12-06', 'staff'=>'Батцэцэг'],
    ]];
$courseScenario = ['customers'=>[['id'=>51, 'phone'=>'99118361', 'serviceHistory'=>[$course]]],
    'generalSettings'=>['promotionRules'=>[['id'=>'three-friends', 'name'=>'3 найз', 'type'=>'group', 'percent'=>10, 'minimumPeople'=>3, 'startDate'=>$courseDate, 'endDate'=>'']]],
    '_serviceSettings'=>['data'=>['course'=>[['name'=>$courseTitle,'code'=>'P8','price'=>949900]]]], 'discounts'=>[]];
$courseRequest = ['case'=>'11', 'date'=>$courseDate];
[$ci, $si, $courseChanges, $coursePreview, $courseMeta] = temporary_repair_plan($courseScenario, $courseRequest, '2026-12-04');
check(temporary_repair_backup($courseScenario, '11') === $courseScenario['customers'] && $ci === 0 && $si === 0);
check($courseChanges['balance'] === 854910.0 && $courseChanges['campaignDiscountAmount'] === 94990.0 && $courseMeta['historicCorrection'] === true);
check($courseChanges['serviceCommissionBasisVersion'] === 1 && $courseChanges['promotionSnapshot']['applied'] === true);
foreach (['price', 'basePrice', 'date', 'visits', 'staff', 'payments', 'priceSnapshot'] as $field) check(!array_key_exists($field, $courseChanges));
$adjustedCourse = $courseScenario;
$adjustedCourse['customers'][0]['serviceHistory'][0] = array_replace($course, $courseChanges);
assert_service_campaign_contracts($courseScenario, $adjustedCourse, [['51', 'dec-course']]);
rejects(fn() => temporary_repair_plan($adjustedCourse, $courseRequest, '2026-12-04'));
$alreadyPaid = $courseScenario;
$alreadyPaid['customers'][0]['serviceHistory'][0]['payments'] = [['id'=>'p', 'amount'=>1]];
rejects(fn() => temporary_repair_plan($alreadyPaid, $courseRequest, '2026-12-04'));
$changedVisits = $courseScenario;
$changedVisits['customers'][0]['serviceHistory'][0]['visits'][1]['staff'] = 'Өөр';
rejects(fn() => temporary_repair_plan($changedVisits, $courseRequest, '2026-12-04'));
$wrongRule = $courseScenario;
$wrongRule['generalSettings']['promotionRules'][0]['startDate'] = '2026-12-02';
rejects(fn() => temporary_repair_plan($wrongRule, $courseRequest, '2026-12-04'));
$announcedAhead = $courseScenario;
$announcedAhead['discounts'][] = ['id'=>'other', 'name'=>'Зарласан хямдрал', 'percent'=>30, 'startDate'=>$courseDate, 'salons'=>[$courseSalon], 'services'=>["course:P8:$courseTitle"]];
rejects(fn() => temporary_repair_plan($announcedAhead, $courseRequest, '2026-12-04'));
echo "temporary-repair-test: OK\n";
