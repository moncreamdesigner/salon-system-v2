<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../api/service-campaign-reprice.php';

function check_repair(bool $condition): void {
    if (!$condition) throw new LogicException('Expected confirmed course settlement');
}
function refuse_repair(callable $run): void {
    try { $run(); } catch (DomainException) { return; }
    throw new LogicException('Unsafe or duplicate repair accepted');
}
$paid = '2026-11-17';
$salon = 'Чингэлтэй салбар';
$title = 'Уургийн курс эмчилгээ';
$service = ['id'=>'s','kind'=>'course','service'=>$title,'date'=>'2026-12-10','salon'=>$salon,
    'basePrice'=>949900,'price'=>949900,'balance'=>949900,'visitsTotal'=>8,'payments'=>[],
    'visits'=>[['number'=>1,'date'=>'2026-12-10','staff'=>'Уранцэцэг','staffId'=>5]]];
$sections = [
    'customers'=>[['id'=>1,'groupId'=>7,'type'=>'Хэрэглэгч','phone'=>'89626541','serviceHistory'=>[$service]]],
    'customerGroups'=>[['id'=>7,'members'=>[1],'spent2y'=>202900,'bonusPool'=>4058]],
    '_serviceSettings'=>['data'=>['course'=>[['name'=>$title,'code'=>'C1','price'=>949900]]]],
    'discounts'=>[['id'=>'bf','name'=>'Black Friday','percent'=>30,'startDate'=>'2026-11-11','endDate'=>$paid,
        'days'=>['2'],'salons'=>[$salon],'services'=>["course:C1:$title"]]],
];
$request = ['case'=>'12','date'=>$paid];
[, , $changes, $preview, $meta] = temporary_repair_plan($sections, $request, '2026-12-07');
$updated = array_replace($service, $changes);
check_repair($updated['visits'] === $service['visits'] && $updated['date'] === $service['date'] && $updated['basePrice'] === 949900);
check_repair($updated['balance'] === 0 && $changes['payments'][0]['amount'] === 664930 && $changes['payments'][0]['date'] === $paid && $changes['payments'][0]['method'] === 'transfer');
check_repair($changes['payments'][0]['groupBonusEarned'] === 13299 && $meta['groupChanges'] === ['spent2y'=>867830.0,'bonusPool'=>17357.0]);
check_repair($meta['paymentInsert'] && $meta['historicCorrection'] && $preview['token'] === temporary_repair_plan($sections, $request, '2026-12-07')[3]['token']);
$duplicate = $sections;
$duplicate['customers'][0]['serviceHistory'][0] = $updated;
refuse_repair(fn() => temporary_repair_plan($duplicate, $request, '2026-12-07'));
$duplicate['customers'][0]['serviceHistory'] = [$service, ['id'=>'other','payments'=>$updated['payments']]];
refuse_repair(fn() => temporary_repair_plan($duplicate, $request, '2026-12-07'));
$changed = $sections;
$changed['customers'][0]['serviceHistory'][0]['visits'][0]['staff'] = 'Өөр ажилтан';
refuse_repair(fn() => temporary_repair_plan($changed, $request, '2026-12-07'));
$changed = $sections;
$changed['discounts'][0]['percent'] = 20;
refuse_repair(fn() => temporary_repair_plan($changed, $request, '2026-12-07'));
echo "black-friday-course-transfer-test: OK\n";
