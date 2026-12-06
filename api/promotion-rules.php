<?php
declare(strict_types=1);

function promotion_rules(array $settings): array
{
    return $settings['promotionRules'] ?? [
        ['id' => 'three-friends', 'name' => '3 найз', 'type' => 'group', 'percent' => 10, 'minimumPeople' => 3],
        ['id' => 'first-service', 'name' => 'Анхны үйлчилгээ', 'type' => 'first', 'percent' => 10, 'minimumPeople' => 1],
        ['id' => 'birthday', 'name' => 'Төрсөн өдөр', 'type' => 'birthday', 'percent' => 10, 'minimumPeople' => 1],
    ];
}

function assert_promotion_settings(array $settings): void
{
    $rows = array_key_exists('promotionRules', $settings) ? $settings['promotionRules'] : [];
    if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) throw new DomainException('Урамшууллын жагсаалт буруу байна.');
    $ids = [];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new DomainException('Урамшууллын тохиргоо буруу байна.');
        $id = $row['id'] ?? '';
        $type = $row['type'] ?? '';
        $minimum = $row['minimumPeople'] ?? 0;
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $id) || isset($ids[$id])
            || !is_string($row['name'] ?? null) || !preg_match('/^.{1,100}$/us', trim($row['name']))
            || !in_array($type, ['group', 'first', 'birthday'], true)
            || !is_int($row['percent'] ?? null) || $row['percent'] < 1 || $row['percent'] > 100
            || (array_key_exists('active', $row) && !is_bool($row['active']))
            || !is_int($minimum) || ($type === 'group' ? ($minimum < 2 || $minimum > 20) : $minimum !== 1)) {
            throw new DomainException('Урамшууллын нэр, хувь эсвэл хүний тоо буруу байна.');
        }
        $ids[$id] = true;
    }
}

function active_promotion_rules(array $settings): array
{
    return array_values(array_filter(promotion_rules($settings), static fn($rule) => ($rule['active'] ?? true) !== false));
}

function promotion_birthday_valid(string $value): bool
{
    return preg_match('/^(\d{2})-(\d{2})$/D', $value, $parts) === 1 && checkdate((int)$parts[1], (int)$parts[2], 2000);
}

function promotion_person_eligible(array $customer, string $type, string $day, string $serviceId): bool
{
    if ($type === 'birthday' && (($customer['birthMonthDay'] ?? '') !== substr($day, 5) || !promotion_birthday_valid((string)$customer['birthMonthDay']))) return false;
    foreach ($customer['serviceHistory'] ?? [] as $service) {
        if (!is_array($service) || (string)($service['id'] ?? '') === $serviceId) continue;
        $snapshot = $service['promotionSnapshot'] ?? [];
        if (($snapshot['type'] ?? '') === $type && ($snapshot['applied'] ?? false) === true
            && ($type === 'first' || ($type === 'birthday' && substr((string)($snapshot['date'] ?? ''), 0, 4) === substr($day, 0, 4)))) return false;
        if ($type !== 'first' || !empty($service['deleted']) || !empty($service['deletedAt'])) continue;
        if ((($service['kind'] ?? '') === 'single' && !empty($service['date']) && empty($service['prepaidPending']))
            || (($service['kind'] ?? '') === 'course' && !empty($service['visits']))) return false;
    }
    return true;
}
