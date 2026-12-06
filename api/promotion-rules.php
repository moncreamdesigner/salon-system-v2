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

function assert_promotion_settings(array $settings, ?array $previous = null): void
{
    $rows = array_key_exists('promotionRules', $settings) ? $settings['promotionRules'] : [];
    if (!is_array($rows) || !array_is_list($rows) || count($rows) > 100) throw new DomainException('Урамшууллын жагсаалт буруу байна.');
    $legacyIds = $previous === null ? [] : array_column(array_filter(promotion_rules($previous), static fn($rule) =>
        !array_key_exists('startDate', $rule) && !array_key_exists('endDate', $rule)), 'id');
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
        // Older records did not have a schedule. Keep their same-day behavior
        // until an administrator explicitly assigns a start date.
        if (array_key_exists('startDate', $row) || array_key_exists('endDate', $row)) {
            $start = $row['startDate'] ?? null;
            $end = $row['endDate'] ?? null;
            if (!promotion_calendar_date_valid($start) || !is_string($end)
                || ($end !== '' && (!promotion_calendar_date_valid($end) || $end < $start))) {
                throw new DomainException('Урамшууллын эхлэх, дуусах огноог зөв оруулна уу.');
            }
        } elseif ($previous !== null && !in_array($id, $legacyIds, true)) {
            throw new DomainException('Урамшууллын эхлэх огноог оруулна уу.');
        }
        $ids[$id] = true;
    }
}

function active_promotion_rules(array $settings): array
{
    return array_values(array_filter(promotion_rules($settings), static fn($rule) => ($rule['active'] ?? true) !== false));
}

function promotion_calendar_date_valid(mixed $date): bool
{
    return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts) === 1
        && checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]);
}

function promotion_rule_available_on(array $rule, string $date, string $today): bool
{
    if (($rule['active'] ?? true) === false || !promotion_calendar_date_valid($date) || $date > $today) return false;
    $start = $rule['startDate'] ?? '';
    $end = $rule['endDate'] ?? '';
    if ($start === '') return $date === $today;
    return $start <= $date && ($end === '' || $date <= $end);
}

function promotion_service_date_editable(array $settings, string $date, string $today): bool
{
    if (!promotion_calendar_date_valid($date) || !promotion_calendar_date_valid($today) || $date > $today) return false;
    $days = max(1, (int)($settings['dataEditDays'] ?? $settings['serviceEditDays'] ?? $settings['kassEditDays'] ?? 3));
    $cutoff = (new DateTimeImmutable($today, new DateTimeZone('Asia/Ulaanbaatar')))->modify('-' . $days . ' days')->format('Y-m-d');
    return $date >= $cutoff;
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
        if (($service['kind'] ?? '') === 'single' && !empty($service['date']) && $service['date'] <= $day && empty($service['prepaidPending'])) return false;
        if (($service['kind'] ?? '') === 'course') {
            foreach ($service['visits'] ?? [] as $visit) {
                if (is_array($visit) && !empty($visit['date']) && $visit['date'] <= $day && empty($visit['deleted']) && empty($visit['deletedAt'])) return false;
            }
        }
    }
    return true;
}
