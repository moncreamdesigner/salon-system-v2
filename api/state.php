<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/customer-mutations.php';
require_once __DIR__ . '/customer-entity-store.php';
require_once __DIR__ . '/performance-integrity.php';
require_once __DIR__ . '/course-price-protection.php';
require_once __DIR__ . '/prepaid-services.php';
require_once __DIR__ . '/product-commission.php';
require_once __DIR__ . '/service-campaigns.php';
require_once __DIR__ . '/service-campaign-reprice.php';
require_once __DIR__ . '/friend-discount.php';
require_once __DIR__ . '/event-storage.php';

verify_same_origin();
$user = require_auth();
$pdo = db();

function load_all_sections(PDO $pdo, array $keys = []): array
{
    if ($keys) {
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $statement = $pdo->prepare("SELECT section_key, payload FROM app_sections WHERE section_key IN ($placeholders) ORDER BY section_key");
        $statement->execute($keys);
        $rows = $statement->fetchAll();
    } else {
        $rows = $pdo->query('SELECT section_key, payload FROM app_sections ORDER BY section_key')->fetchAll();
    }
    $data = [];
    foreach ($rows as $row) $data[$row['section_key']] = json_decode((string)$row['payload'], true);
    return $data;
}

function load_section_revisions(PDO $pdo, array $keys = [], bool $lock = false): array
{
    if ($keys) {
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $statement = $pdo->prepare("SELECT section_key, revision FROM app_sections WHERE section_key IN ($placeholders)" . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute($keys);
        $rows = $statement->fetchAll();
    } else {
        $rows = $pdo->query('SELECT section_key, revision FROM app_sections ORDER BY section_key')->fetchAll();
    }
    $revisions = [];
    foreach ($rows as $row) $revisions[(string)$row['section_key']] = (int)$row['revision'];
    foreach ($keys as $key) {
        if (!array_key_exists((string)$key, $revisions)) $revisions[(string)$key] = 0;
    }
    return $revisions;
}

function recovery_entity_key(array $item, int $index, string $kind = 'generic'): string
{
    // Older salon-scoped browsers generated numeric ids from only their own
    // visible rows. The same numeric id can therefore exist in two salons.
    // Treat the salon as part of kass identity so legacy rows do not become
    // false edits/deletes when scoped rows are merged in a different order.
    if ($kind === 'kass-schedule' && isset($item['id']) && trim((string)$item['id']) !== '') {
        return 'kass-schedule:' . trim((string)($item['salon'] ?? '')) . ':' . trim((string)$item['id']);
    }
    foreach (['id', 'paymentId', 'code', 'cardNumber'] as $key) {
        if (isset($item[$key]) && trim((string)$item[$key]) !== '') return (string)$item[$key];
    }
    if (isset($item['number']) && trim((string)$item['number']) !== '') {
        return 'legacy:' . $kind . ':number:' . trim((string)$item['number']);
    }
    $identity = [];
    foreach (['date', 'createdAt', 'registeredAt', 'kind', 'service', 'title', 'salon', 'amount', 'paidAmount', 'paymentMethod', 'method'] as $key) {
        if (isset($item[$key]) && trim((string)$item[$key]) !== '') $identity[$key] = $item[$key];
    }
    if ($identity) {
        return 'legacy:' . $kind . ':' . hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '');
    }
    return 'index:' . $kind . ':' . $index;
}

function recovery_index(array $rows, string $kind = 'generic'): array
{
    $indexed = [];
    $occurrences = [];
    foreach ($rows as $index => $row) {
        if (!is_array($row)) continue;
        $baseKey = recovery_entity_key($row, (int)$index, $kind);
        $occurrences[$baseKey] = ($occurrences[$baseKey] ?? 0) + 1;
        $key = $occurrences[$baseKey] > 1 ? $baseKey . ':duplicate:' . $occurrences[$baseKey] : $baseKey;
        $indexed[$key] = $row;
    }
    return $indexed;
}

function record_recovery_item(PDO $pdo, int $revision, array $user, string $type, string $entityId, string $parentId, array $item): void
{
    $encoded = json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($encoded === false) return;
    $statement = $pdo->prepare('INSERT INTO app_recovery_journal (revision, actor_user_id, actor_username, actor_role, actor_salon, entity_type, entity_id, parent_id, payload) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([
        $revision,
        (int)($user['id'] ?? 0) ?: null,
        (string)($user['username'] ?? ''),
        (string)($user['role'] ?? ''),
        (string)($user['salon'] ?? ''),
        $type,
        $entityId,
        $parentId,
        $encoded,
    ]);
}

function journal_removed_customer_data(PDO $pdo, int $revision, array $user, array $current, array $incoming): int
{
    $removedCount = 0;
    $oldCustomers = recovery_index(is_array($current['customers'] ?? null) ? $current['customers'] : []);
    $newCustomers = recovery_index(is_array($incoming['customers'] ?? null) ? $incoming['customers'] : []);
    foreach ($oldCustomers as $customerId => $oldCustomer) {
        if (!isset($newCustomers[$customerId])) {
            record_recovery_item($pdo, $revision, $user, 'customer', (string)$customerId, '', $oldCustomer);
            $removedCount += 1;
            continue;
        }
        $newCustomer = $newCustomers[$customerId];
        if ($oldCustomer === $newCustomer) continue;
        $oldHistory = recovery_index(is_array($oldCustomer['serviceHistory'] ?? null) ? $oldCustomer['serviceHistory'] : [], 'service');
        $newHistory = recovery_index(is_array($newCustomer['serviceHistory'] ?? null) ? $newCustomer['serviceHistory'] : [], 'service');
        foreach ($oldHistory as $historyId => $oldService) {
            if (!isset($newHistory[$historyId])) {
                record_recovery_item($pdo, $revision, $user, 'service', (string)$historyId, (string)$customerId, $oldService);
                $removedCount += 1;
                continue;
            }
            $oldPayments = recovery_index(is_array($oldService['payments'] ?? null) ? $oldService['payments'] : [], 'payment');
            $newPayments = recovery_index(is_array($newHistory[$historyId]['payments'] ?? null) ? $newHistory[$historyId]['payments'] : [], 'payment');
            foreach ($oldPayments as $paymentId => $oldPayment) {
                if (isset($newPayments[$paymentId])) continue;
                record_recovery_item(
                    $pdo,
                    $revision,
                    $user,
                    'payment',
                    (string)$paymentId,
                    (string)$customerId . '/' . (string)$historyId,
                    $oldPayment
                );
                $removedCount += 1;
            }
        }
    }
    $oldGroups = recovery_index(is_array($current['customerGroups'] ?? null) ? $current['customerGroups'] : []);
    $newGroups = recovery_index(is_array($incoming['customerGroups'] ?? null) ? $incoming['customerGroups'] : []);
    foreach ($oldGroups as $groupId => $oldGroup) {
        if (isset($newGroups[$groupId])) continue;
        record_recovery_item($pdo, $revision, $user, 'customerGroup', (string)$groupId, '', $oldGroup);
        $removedCount += 1;
    }
    return $removedCount;
}

function customer_mutation_change_events(array $current, array $incoming, array $mutations): array
{
    $events = [];
    foreach ([
        ['mutationKey' => 'profiles', 'section' => 'customers', 'type' => 'customer'],
        ['mutationKey' => 'groups', 'section' => 'customerGroups', 'type' => 'customerGroup'],
    ] as $definition) {
        $requested = is_array($mutations[$definition['mutationKey']] ?? null) ? $mutations[$definition['mutationKey']] : [];
        if (!$requested) continue;
        $beforeIndex = customer_mutation_index(is_array($current[$definition['section']] ?? null) ? $current[$definition['section']] : []);
        $afterIndex = customer_mutation_index(is_array($incoming[$definition['section']] ?? null) ? $incoming[$definition['section']] : []);
        foreach ($requested as $mutation) {
            if (!is_array($mutation)) continue;
            $entityId = trim((string)($mutation['id'] ?? ''));
            if ($entityId === '') continue;
            $before = $beforeIndex[$entityId]['value'] ?? null;
            $after = $afterIndex[$entityId]['value'] ?? null;
            if ($before === $after) continue;
            $action = $before === null ? 'create' : ($after === null ? 'delete' : 'update');
            if (
                is_array($before)
                && is_array($after)
                && empty($before['deleted'])
                && empty($before['deletedAt'])
                && (!empty($after['deleted']) || !empty($after['deletedAt']))
            ) {
                $action = 'archive';
            }
            $events[] = [
                'entityType' => $definition['type'],
                'entityId' => $entityId,
                'parentId' => '',
                'action' => $action,
                'before' => $before,
                'after' => $after,
            ];
            if ($definition['type'] === 'customer') {
                $beforeServices = recovery_index(is_array($before['serviceHistory'] ?? null) ? $before['serviceHistory'] : [], 'service');
                $afterServices = recovery_index(is_array($after['serviceHistory'] ?? null) ? $after['serviceHistory'] : [], 'service');
                foreach (array_values(array_unique(array_merge(array_keys($beforeServices), array_keys($afterServices)))) as $serviceId) {
                    $beforeService = $beforeServices[$serviceId] ?? null;
                    $afterService = $afterServices[$serviceId] ?? null;
                    if ($beforeService === $afterService) continue;
                    $events[] = [
                        'entityType' => 'service',
                        'entityId' => (string)$serviceId,
                        'parentId' => $entityId,
                        'action' => $beforeService === null ? 'create' : ($afterService === null ? 'delete' : 'update'),
                        'before' => $beforeService,
                        'after' => $afterService,
                    ];
                    foreach ([
                        ['key' => 'payments', 'type' => 'payment'],
                        ['key' => 'visits', 'type' => 'visit'],
                        ['key' => 'diagnosisHistory', 'type' => 'diagnosis'],
                        ['key' => 'creditTransfers', 'type' => 'creditTransfer'],
                    ] as $nestedDefinition) {
                        $beforeNested = recovery_index(is_array($beforeService[$nestedDefinition['key']] ?? null) ? $beforeService[$nestedDefinition['key']] : [], $nestedDefinition['type']);
                        $afterNested = recovery_index(is_array($afterService[$nestedDefinition['key']] ?? null) ? $afterService[$nestedDefinition['key']] : [], $nestedDefinition['type']);
                        foreach (array_values(array_unique(array_merge(array_keys($beforeNested), array_keys($afterNested)))) as $nestedId) {
                            $beforeItem = $beforeNested[$nestedId] ?? null;
                            $afterItem = $afterNested[$nestedId] ?? null;
                            if ($beforeItem === $afterItem) continue;
                            $events[] = [
                                'entityType' => $nestedDefinition['type'],
                                'entityId' => (string)$nestedId,
                                'parentId' => $entityId . '/' . (string)$serviceId,
                                'action' => $beforeItem === null ? 'create' : ($afterItem === null ? 'delete' : 'update'),
                                'before' => $beforeItem,
                                'after' => $afterItem,
                            ];
                        }
                    }
                }
                $beforeCredit = recovery_index(is_array($before['creditLedger'] ?? null) ? $before['creditLedger'] : [], 'credit');
                $afterCredit = recovery_index(is_array($after['creditLedger'] ?? null) ? $after['creditLedger'] : [], 'credit');
                foreach (array_values(array_unique(array_merge(array_keys($beforeCredit), array_keys($afterCredit)))) as $creditId) {
                    $beforeItem = $beforeCredit[$creditId] ?? null;
                    $afterItem = $afterCredit[$creditId] ?? null;
                    if ($beforeItem === $afterItem) continue;
                    $events[] = [
                        'entityType' => 'customerCredit',
                        'entityId' => (string)$creditId,
                        'parentId' => $entityId,
                        'action' => $beforeItem === null ? 'create' : ($afterItem === null ? 'delete' : 'update'),
                        'before' => $beforeItem,
                        'after' => $afterItem,
                    ];
                }
            }
        }
    }
    return $events;
}

function record_change_events(PDO $pdo, string $operationId, int $revision, array $events): void
{
    if ($operationId === '' || !$events) return;
    $statement = $pdo->prepare('INSERT INTO app_change_events (operation_id, revision, entity_type, entity_id, parent_id, action, before_payload, after_payload) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    foreach ($events as $event) {
        $before = array_key_exists('before', $event) && $event['before'] !== null
            ? json_encode($event['before'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $after = array_key_exists('after', $event) && $event['after'] !== null
            ? json_encode($event['after'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        if ($before === false || $after === false) throw new RuntimeException('Өөрчлөлтийн түүхийг JSON болгоход алдаа гарлаа.');
        $statement->execute([
            $operationId,
            $revision,
            (string)($event['entityType'] ?? ''),
            (string)($event['entityId'] ?? ''),
            (string)($event['parentId'] ?? ''),
            (string)($event['action'] ?? 'update'),
            $before,
            $after,
        ]);
    }
}

function merge_legacy_customer_data(array $current, array $incoming): array
{
    if (is_array($incoming['customers'] ?? null)) {
        $oldCustomers = recovery_index(is_array($current['customers'] ?? null) ? $current['customers'] : []);
        $newCustomers = recovery_index($incoming['customers']);
        foreach ($oldCustomers as $customerId => $oldCustomer) {
            if (!isset($newCustomers[$customerId])) {
                $newCustomers[$customerId] = $oldCustomer;
                continue;
            }
            $newCustomer = $newCustomers[$customerId];
            $oldHistory = recovery_index(is_array($oldCustomer['serviceHistory'] ?? null) ? $oldCustomer['serviceHistory'] : [], 'service');
            $newHistory = recovery_index(is_array($newCustomer['serviceHistory'] ?? null) ? $newCustomer['serviceHistory'] : [], 'service');
            foreach ($newHistory as $historyId => $newService) {
                if (!isset($oldHistory[$historyId])) {
                    $oldHistory[$historyId] = $newService;
                    continue;
                }
                $oldService = $oldHistory[$historyId];
                $oldPayments = recovery_index(is_array($oldService['payments'] ?? null) ? $oldService['payments'] : [], 'payment');
                $newPayments = recovery_index(is_array($newService['payments'] ?? null) ? $newService['payments'] : [], 'payment');
                foreach ($newPayments as $paymentId => $newPayment) {
                    if (!isset($oldPayments[$paymentId])) $oldPayments[$paymentId] = $newPayment;
                }
                $oldHistory[$historyId]['payments'] = array_values($oldPayments);
            }
            $oldCustomer['serviceHistory'] = array_values($oldHistory);
            $newCustomers[$customerId] = $oldCustomer;
        }
        $incoming['customers'] = array_values($newCustomers);
    }
    if (is_array($incoming['customerGroups'] ?? null)) {
        $oldGroups = recovery_index(is_array($current['customerGroups'] ?? null) ? $current['customerGroups'] : []);
        $newGroups = recovery_index($incoming['customerGroups']);
        foreach ($oldGroups as $groupId => $oldGroup) {
            $newGroups[$groupId] = $oldGroup;
        }
        $incoming['customerGroups'] = array_values($newGroups);
    }
    return $incoming;
}

function item_belongs_to_salon(array $item, string $salon, string $section): bool
{
    if ($section === 'assignments') return ($item['from'] ?? '') === $salon || ($item['to'] ?? '') === $salon;
    if ($section === 'holidays') {
        $scopes = is_array($item['salons'] ?? null) ? $item['salons'] : [];
        return ($item['salon'] ?? '') === $salon || in_array($salon, $scopes, true);
    }
    return ($item['salon'] ?? '') === $salon;
}

function item_can_be_managed_by_salon(array $item, string $salon, string $section): bool
{
    // A destination salon needs to see a temporary assignment so it can plan
    // its staffing, but only the employee's home salon can change or remove it.
    if ($section === 'assignments') return ($item['from'] ?? '') === $salon;
    return item_belongs_to_salon($item, $salon, $section);
}

function scope_sections_for_user(array $data, array $user): array
{
    if (($user['role'] ?? '') !== 'salon') return $data;
    $salon = (string)($user['salon'] ?? '');
    // Keep incoming staff records so the destination can select them on the
    // assignment date. Historical assignments remain available for corrections;
    // the client checks the selected date and active status before selection.
    if (is_array($data['staff'] ?? null)) {
        $incomingStaffIds = [];
        $incomingStaffNames = [];
        foreach ((array)($data['assignments'] ?? []) as $assignment) {
            if (!is_array($assignment) || ($assignment['to'] ?? '') !== $salon) continue;
            if (trim((string)($assignment['staffId'] ?? '')) !== '') {
                $incomingStaffIds[(string)$assignment['staffId']] = true;
            } elseif (trim((string)($assignment['staff'] ?? '')) !== '') {
                $incomingStaffNames[(string)$assignment['staff']] = true;
            }
        }
        $data['staff'] = array_values(array_filter($data['staff'], static function ($staff) use ($salon, $incomingStaffIds, $incomingStaffNames): bool {
            if (!is_array($staff)) return false;
            return ($staff['salon'] ?? '') === $salon
                || isset($incomingStaffIds[(string)($staff['id'] ?? '')])
                || isset($incomingStaffNames[(string)($staff['name'] ?? '')]);
        }));
    }
    foreach (['bookings', 'kassSchedules', 'services', 'holidays', 'assignments', 'voucherLogs', 'performanceStatements', 'performanceStatementHistory', 'performanceAdjustments'] as $section) {
        if (!is_array($data[$section] ?? null)) continue;
        $data[$section] = array_values(array_filter($data[$section], static fn($item): bool =>
            is_array($item) && item_belongs_to_salon($item, $salon, $section)
        ));
    }
    if (is_array($data['customers'] ?? null)) {
        $scopedCustomers = [];
        foreach ($data['customers'] as $customer) {
            if (!is_array($customer)) continue;
            $history = is_array($customer['serviceHistory'] ?? null) ? $customer['serviceHistory'] : [];
            $scopedHistory = array_values(array_filter($history, static function ($item) use ($salon): bool {
                if (!is_array($item)) return false;
                return trim((string)($item['salon'] ?? $item['branch'] ?? '')) === $salon || trim((string)($item['performedSalon'] ?? '')) === $salon;
            }));
            $registeredSalon = trim((string)($customer['registeredSalon'] ?? $customer['salon'] ?? ''));
            $queueSalon = trim((string)($customer['dailyQueueSalon'] ?? ''));
            if ($registeredSalon !== $salon && $queueSalon !== $salon && $scopedHistory === []) continue;
            $copy = $customer;
            $copy['serviceHistory'] = $scopedHistory;
            // Credit entries can refer to services from another branch. Keep
            // them out of a branch-wide report payload; the selected profile
            // endpoint remains the authoritative place for customer actions.
            $copy['creditLedger'] = [];
            $scopedCustomers[] = $copy;
        }
        $data['customers'] = $scopedCustomers;
    }
    return $data;
}

function merge_salon_sections(array $current, array $incoming, array $user, bool $partial = false): array
{
    if (($user['role'] ?? '') !== 'salon') return $incoming;
    $salon = (string)($user['salon'] ?? '');
    $restricted = ['salons', 'staff', 'generalSettings', 'homepageSettings', 'pricePolicy', 'discounts', 'voucherRoles', 'catalog', '_serviceSettings', 'diagnosisTypes', 'customerTypes', 'customerTypeRules'];
    foreach ($restricted as $section) {
        if ($partial) unset($incoming[$section]);
        elseif (array_key_exists($section, $current)) $incoming[$section] = $current[$section];
        else unset($incoming[$section]);
    }
    foreach (['bookings', 'kassSchedules', 'services', 'holidays', 'assignments', 'voucherLogs', 'performanceStatements', 'performanceStatementHistory', 'performanceAdjustments'] as $section) {
        if ($partial && !array_key_exists($section, $incoming)) continue;
        $oldRows = is_array($current[$section] ?? null) ? $current[$section] : [];
        $newRows = is_array($incoming[$section] ?? null) ? $incoming[$section] : [];
        $preserved = array_filter($oldRows, static fn($item): bool => !is_array($item) || !item_can_be_managed_by_salon($item, $salon, $section));
        $owned = array_filter($newRows, static fn($item): bool => is_array($item) && item_can_be_managed_by_salon($item, $salon, $section));
        $incoming[$section] = array_values(array_merge($owned, $preserved));
    }
    return $incoming;
}

function merge_append_only_audit(array $current, array $incoming): array
{
    if (!array_key_exists('audit', $incoming) || !is_array($incoming['audit'])) return $incoming;
    $merged = [];
    $seen = [];
    foreach (array_merge($incoming['audit'], is_array($current['audit'] ?? null) ? $current['audit'] : []) as $entry) {
        if (!is_array($entry)) continue;
        $key = (string)($entry['id'] ?? $entry['paymentId'] ?? '') . '|' . (string)($entry['createdAt'] ?? '') . '|' . (string)($entry['title'] ?? '') . '|' . (string)($entry['meta'] ?? '');
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $merged[] = $entry;
    }
    $incoming['audit'] = $merged;
    return $incoming;
}

function operational_date(array $item, array $keys): string
{
    foreach ($keys as $key) {
        $value = substr(trim((string)($item[$key] ?? '')), 0, 10);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) return $value;
    }
    return '';
}

function operational_item_index(array $rows, string $kind = 'generic'): array
{
    return recovery_index($rows, $kind);
}

function operational_edit_days(array $current, array $incoming): int
{
    $settings = is_array($incoming['generalSettings'] ?? null)
        ? $incoming['generalSettings']
        : (is_array($current['generalSettings'] ?? null) ? $current['generalSettings'] : []);
    return max(1, (int)($settings['dataEditDays'] ?? $settings['serviceEditDays'] ?? $settings['kassEditDays'] ?? 3));
}

function operational_cutoff(array $current, array $incoming): string
{
    $days = operational_edit_days($current, $incoming);
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Ulaanbaatar'));
    return $today->modify('-' . $days . ' days')->format('Y-m-d');
}

function operational_date_is_locked(string $date, string $cutoff): bool
{
    return $date !== '' && $date < $cutoff;
}

function assert_dated_section_unlocked(array $current, array $incoming, string $section, array $dateKeys, string $cutoff, string $kind = 'generic'): void
{
    if (!array_key_exists($section, $incoming)) return;
    $oldRows = operational_item_index(is_array($current[$section] ?? null) ? $current[$section] : [], $kind);
    $newRows = operational_item_index(is_array($incoming[$section] ?? null) ? $incoming[$section] : [], $kind);
    foreach ($newRows as $id => $newItem) {
        $date = operational_date($newItem, $dateKeys);
        if (!isset($oldRows[$id]) && operational_date_is_locked($date, $cutoff)) {
            throw new DomainException('3 хоногоос өмнөх огноогоор мэдээлэл нөхөж бүртгэх боломжгүй.');
        }
        if (isset($oldRows[$id]) && $oldRows[$id] !== $newItem) {
            $oldDate = operational_date($oldRows[$id], $dateKeys);
            if (operational_date_is_locked($oldDate, $cutoff)) {
                throw new DomainException('3 хоногоос өмнөх мэдээллийг засах боломжгүй.');
            }
        }
    }
    foreach ($oldRows as $id => $oldItem) {
        if (isset($newRows[$id])) continue;
        if (operational_date_is_locked(operational_date($oldItem, $dateKeys), $cutoff)) {
            throw new DomainException('3 хоногоос өмнөх мэдээллийг устгах боломжгүй.');
        }
    }
}

function service_core_for_lock(array $service): array
{
    $derived = ['payments', 'visits', 'diagnosisHistory', 'creditTransfers', 'balance', 'transferClosed', 'transferClosedAt', 'transferClosedBy', 'transferCloseReason', 'courseClosedWithoutTransfer', 'courseClosedCancelledBalance', 'courseClosurePricing', 'closurePerformanceAdjustments', 'singleVisitPrice', 'paymentFormOpen', 'expandedVisit', 'diagnosisOpen', 'diagnosisExpanded', 'diagnosisWorkOpen', 'diagnosisAddOpen', 'diagnosisDetailId', 'signatureOpen'];
    if (($service['kind'] ?? '') === 'course') {
        $derived = array_merge($derived, ['staff', 'price']);
    }
    foreach ($derived as $key) {
        unset($service[$key]);
    }
    return $service;
}

function assert_sections_readable_by_user(array $keys, array $user): void
{
    if (($user['role'] ?? '') !== 'salon') return;
    // A missing section list used to mean "load everything". Never allow a
    // branch account to use that legacy path; branch reads are allowlisted.
    if ($keys === []) {
        json_response(['ok' => false, 'message' => 'Салбарын эрхээр бүх мэдээллийг нэг дор татах боломжгүй.'], 403);
    }
    $allowed = [
        'customers', 'customerGroups', 'bookings', 'kassSchedules', 'services',
        'holidays', 'assignments', 'staff', 'voucherLogs',
        'performanceStatements', 'performanceStatementHistory', 'performanceAdjustments', 'salons',
        'generalSettings', 'pricePolicy', 'discounts', 'voucherRoles', 'catalog',
        '_serviceSettings', 'diagnosisTypes', 'customerTypes',
        'customerTypeRules', 'giftCards',
    ];
    $blocked = array_values(array_diff($keys, $allowed));
    if ($blocked !== []) {
        json_response(['ok' => false, 'message' => 'Энэ мэдээллийг харах эрхгүй байна.'], 403);
    }
}

function assert_branch_customer_type_permissions(array $current, array $proposed, array $user): void
{
    if (($user['role'] ?? '') === 'admin') return;
    $oldCustomers = operational_item_index(is_array($current['customers'] ?? null) ? $current['customers'] : []);
    $newCustomers = operational_item_index(is_array($proposed['customers'] ?? null) ? $proposed['customers'] : []);
    foreach ($newCustomers as $customerId => $newCustomer) {
        $newType = trim((string)($newCustomer['type'] ?? ''));
        $oldType = trim((string)($oldCustomers[$customerId]['type'] ?? ''));
        if (!isset($oldCustomers[$customerId]) && $newType === 'Салбар') {
            throw new DomainException('“Салбар” төрлийн хэрэглэгчийг зөвхөн админ бүртгэнэ.');
        }
        if (isset($oldCustomers[$customerId]) && $oldType !== $newType && ($oldType === 'Салбар' || $newType === 'Салбар')) {
            throw new DomainException('“Салбар” хэрэглэгчийн төрлийг зөвхөн админ өөрчилнө.');
        }
    }
}

function operational_nested_row_for_lock(array $row): array
{
    foreach (['signatureOpen', 'diagnosisOpen', 'diagnosisExpanded', 'paymentFormOpen', 'expandedVisit'] as $key) {
        unset($row[$key]);
    }
    return $row;
}

function assert_customer_operations_unlocked(array $current, array $incoming, string $cutoff, ?array $verifiedHistoricalCorrection = null): void
{
    if (!array_key_exists('customers', $incoming)) return;
    $oldCustomers = operational_item_index(is_array($current['customers'] ?? null) ? $current['customers'] : []);
    $newCustomers = operational_item_index(is_array($incoming['customers'] ?? null) ? $incoming['customers'] : []);
    foreach ($oldCustomers as $customerId => $oldCustomer) {
        // Хэрэглэгчийг archive хийхээс бусад бүр мөсөн устгалыг ердийн хадгалалтаар зөвшөөрөхгүй.
        if (!isset($newCustomers[$customerId])) {
            throw new DomainException('Хэрэглэгчийг бүр мөсөн устгах боломжгүй. Архивлана уу.');
        }
    }
    foreach ($newCustomers as $customerId => $newCustomer) {
        if (!isset($oldCustomers[$customerId])) {
            foreach ((is_array($newCustomer['serviceHistory'] ?? null) ? $newCustomer['serviceHistory'] : []) as $service) {
                if (!is_array($service)) continue;
                if (operational_date_is_locked(operational_date($service, ['date', 'createdAt', 'registeredAt']), $cutoff)) {
                    throw new DomainException('3 хоногоос өмнөх үйлчилгээ, оношилгоог нөхөж бүртгэх боломжгүй.');
                }
                foreach (['payments', 'visits', 'diagnosisHistory'] as $nestedKey) {
                    foreach ((is_array($service[$nestedKey] ?? null) ? $service[$nestedKey] : []) as $row) {
                        if (is_array($row) && operational_date_is_locked(operational_date($row, ['date', 'createdAt', 'registeredAt']), $cutoff)) {
                            throw new DomainException('3 хоногоос өмнөх төлбөр эсвэл курсийн оролтыг нөхөж бүртгэх боломжгүй.');
                        }
                    }
                }
            }
            continue;
        }
        $oldHistory = operational_item_index(is_array($oldCustomers[$customerId]['serviceHistory'] ?? null) ? $oldCustomers[$customerId]['serviceHistory'] : [], 'service');
        $newHistory = operational_item_index(is_array($newCustomer['serviceHistory'] ?? null) ? $newCustomer['serviceHistory'] : [], 'service');
        foreach ($newHistory as $serviceId => $newService) {
            $serviceDate = operational_date($newService, ['date', 'createdAt', 'registeredAt']);
            if (!isset($oldHistory[$serviceId])) {
                if (operational_date_is_locked($serviceDate, $cutoff)) {
                    throw new DomainException('3 хоногоос өмнөх үйлчилгээ, оношилгоог нөхөж бүртгэх боломжгүй.');
                }
                continue;
            }
            $oldService = $oldHistory[$serviceId];
            // The exact replacement is generated by the admin-only repair
            // planner, never by the incoming client payload.
            if ($verifiedHistoricalCorrection === [(string)$customerId, (string)$serviceId, $newService]) continue;
            $oldServiceDate = operational_date($oldService, ['date', 'createdAt', 'registeredAt']);
            $completingPrepaid = prepaid_service_completing($oldService, $newService);
            if ($completingPrepaid) {
                $beforeCompletion = service_core_for_lock($oldService);
                $afterCompletion = service_core_for_lock($newService);
                foreach (['date', 'staff', 'staffId', 'performedSalon', 'performedAt', 'activeUntil', 'prepaidPending'] as $field) {
                    unset($beforeCompletion[$field], $afterCompletion[$field]);
                }
                if ($beforeCompletion !== $afterCompletion) throw new DomainException('Үйлчилгээ үзүүлэхдээ анхны бүртгэлийн бусад мэдээллийг өөрчлөх боломжгүй.');
            }
            if ($completingPrepaid && operational_date_is_locked($serviceDate, $cutoff)) {
                throw new DomainException('3 хоногоос өмнөх үйлчилгээг нөхөж бүртгэх боломжгүй.');
            }
            if (!$completingPrepaid && operational_date_is_locked($oldServiceDate, $cutoff)) {
                $oldCore = service_core_for_lock($oldService);
                $newCore = service_core_for_lock($newService);
                // Declining a pending promotion does not change its service,
                // booked price or any posted payment.
                if (!empty($oldCore['requestedPromotionId']) && empty($newCore['requestedPromotionId'])) {
                    unset($oldCore['requestedPromotionId'], $newCore['requestedPromotionId']);
                }
                if ($oldCore !== $newCore) throw new DomainException('3 хоногоос өмнөх үйлчилгээ, оношилгоог засах боломжгүй.');
            }
            foreach ([
                ['key' => 'payments', 'dates' => ['date', 'createdAt']],
                ['key' => 'visits', 'dates' => ['date', 'createdAt', 'registeredAt']],
                ['key' => 'diagnosisHistory', 'dates' => ['date', 'createdAt']]
            ] as $nested) {
                $oldRows = operational_item_index(is_array($oldService[$nested['key']] ?? null) ? $oldService[$nested['key']] : [], $nested['key']);
                $newRows = operational_item_index(is_array($newService[$nested['key']] ?? null) ? $newService[$nested['key']] : [], $nested['key']);
                foreach ($newRows as $rowId => $newRow) {
                    $rowDate = operational_date($newRow, $nested['dates']);
                    if (!isset($oldRows[$rowId]) && operational_date_is_locked($rowDate, $cutoff)) {
                        throw new DomainException('3 хоногоос өмнөх төлбөр эсвэл курсийн оролтыг нөхөж бүртгэх боломжгүй.');
                    }
                    if (
                        isset($oldRows[$rowId])
                        && operational_nested_row_for_lock($oldRows[$rowId]) !== operational_nested_row_for_lock($newRow)
                        && operational_date_is_locked(operational_date($oldRows[$rowId], $nested['dates']), $cutoff)
                    ) {
                        throw new DomainException('3 хоногоос өмнөх төлбөр эсвэл курсийн оролтыг засах боломжгүй.');
                    }
                }
                foreach ($oldRows as $rowId => $oldRow) {
                    if (!isset($newRows[$rowId]) && operational_date_is_locked(operational_date($oldRow, $nested['dates']), $cutoff)) {
                        throw new DomainException('3 хоногоос өмнөх төлбөр эсвэл курсийн оролтыг устгах боломжгүй.');
                    }
                }
            }
        }
        foreach ($oldHistory as $serviceId => $oldService) {
            if (!isset($newHistory[$serviceId]) && operational_date_is_locked(operational_date($oldService, ['date', 'createdAt', 'registeredAt']), $cutoff)) {
                throw new DomainException('3 хоногоос өмнөх үйлчилгээг устгах боломжгүй.');
            }
        }
    }
}

function assert_operational_lock(array $current, array $incoming, ?array $verifiedHistoricalCorrection = null): void
{
    $days = operational_edit_days($current, $incoming);
    $cutoff = operational_cutoff($current, $incoming);
    try {
        assert_dated_section_unlocked($current, $incoming, 'kassSchedules', ['date', 'createdAt'], $cutoff, 'kass-schedule');
        assert_dated_section_unlocked($current, $incoming, 'assignments', ['startDate', 'date'], $cutoff);
        assert_customer_operations_unlocked($current, $incoming, $cutoff, $verifiedHistoricalCorrection);
    } catch (DomainException $error) {
        $message = preg_replace('/^3 хоногоос/u', $days . ' хоногоос', $error->getMessage());
        throw new DomainException(is_string($message) ? $message : $error->getMessage());
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $revision = (int)$pdo->query("SELECT meta_value FROM app_meta WHERE meta_key = 'revision'")->fetchColumn();
    $requestedSections = array_values(array_filter(array_map('trim', explode(',', (string)($_GET['sections'] ?? ''))), static fn(string $key): bool => preg_match('/^[A-Za-z0-9_:-]{1,80}$/', $key) === 1));
    assert_sections_readable_by_user($requestedSections, $user);
    $loadSections = $requestedSections;
    $assignmentDependency = ($user['role'] ?? '') === 'salon'
        && in_array('staff', $requestedSections, true)
        && !in_array('assignments', $requestedSections, true);
    if ($assignmentDependency) $loadSections[] = 'assignments';
    $data = scope_sections_for_user(load_all_sections($pdo, $loadSections), $user);
    if ($assignmentDependency) unset($data['assignments']);
    json_response([
        'ok' => true,
        'revision' => $revision,
        'scopeRevision' => scope_revision($pdo, $user),
        'sectionRevisions' => load_section_revisions($pdo, $requestedSections),
        'empty' => count($data) === 0,
        'partial' => count($requestedSections) > 0,
        'data' => $data,
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $previewRequest = request_payload();
    if (($previewRequest['action'] ?? '') === 'friendDiscountPreview') {
        try {
            $plan = friend_discount_plan(load_all_sections($pdo, ['customers', 'discounts', '_serviceSettings', 'generalSettings']), $previewRequest, $user, friend_discount_day());
            json_response(['ok' => true, 'rows' => $plan['rows'], 'choices' => $plan['choices'], 'token' => $plan['token']]);
        } catch (DomainException $error) {
            json_response(['ok' => false, 'message' => $error->getMessage()], 422);
        }
    }
    if (($user['role'] ?? '') !== 'admin') json_response(['ok' => false, 'message' => 'Зөвхөн админ дахин тооцно.'], 403);
    if (($previewRequest['action'] ?? '') === 'temporaryRepairBackup') {
        try {
            $case = (string)($previewRequest['case'] ?? '');
            $targeted = in_array($case, ['6', '7', '8', '10', '12'], true);
            $backupSections = load_all_sections($pdo, $targeted ? ['customers', 'customerGroups'] : ['customers']);
            $profiles = temporary_repair_backup($backupSections, $case);
            $backup = ['capturedAt' => gmdate(DATE_ATOM), 'customers' => $profiles];
            if ($targeted) {
                $groupIds = [];
                if ($case === '12') {
                    if (empty($profiles[0]['groupId'])) throw new DomainException('Холбоотой группийн хуулбар олдсонгүй.');
                    $groupIds[] = (string)$profiles[0]['groupId'];
                }
                foreach ($profiles[0]['serviceHistory'] ?? [] as $history) {
                    foreach ($history['payments'] ?? [] as $payment) {
                        if ($case === '10' && (($payment['method'] ?? '') !== 'card'
                            || ($payment['createdAt'] ?? '') !== '2026-11-25 19:36')) continue;
                        if (($payment['date'] ?? '') === ($case === '10' ? '2026-11-25' : '2026-11-17')
                            && !empty($payment['groupId'])) $groupIds[] = (string)$payment['groupId'];
                    }
                }
                $backup['customerGroups'] = array_values(array_filter($backupSections['customerGroups'] ?? [], static fn($g) =>
                    is_array($g) && in_array((string)($g['id'] ?? ''), $groupIds, true)));
                if ($groupIds && !$backup['customerGroups']) throw new DomainException('Төлбөртэй холбоотой группийн хуулбар олдсонгүй.');
            }
            json_response(['ok' => true, 'backup' => $backup]);
        } catch (DomainException $error) {
            json_response(['ok' => false, 'message' => $error->getMessage()], 422);
        }
    }
    if (($previewRequest['action'] ?? '') !== 'temporaryRepairPreview') json_response(['ok' => false, 'message' => 'Үйлдэл буруу байна.'], 422);
    $previewSections = load_all_sections($pdo, ['customers', 'customerGroups', 'discounts', '_serviceSettings', 'generalSettings', 'pricePolicy', 'customerTypeRules']);
    try {
        [, , , $preview] = temporary_repair_plan($previewSections, $previewRequest, operational_cutoff($previewSections, []));
        json_response(['ok' => true, 'preview' => $preview]);
    } catch (DomainException $error) {
        json_response(['ok' => false, 'message' => $error->getMessage()], 422);
    }
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'PUT') {
    json_response(['ok' => false, 'message' => 'Method зөвшөөрөгдөөгүй.'], 405);
}

$payload = request_payload();
$sections = $payload['data'] ?? null;
if (is_array($sections) && array_key_exists('_events', $sections)) {
    json_response(['ok' => false, 'message' => 'Арга хэмжээг зөвхөн арга хэмжээний цэсээр өөрчилнө үү.'], 422);
}
$customerMutations = is_array($payload['customerMutations'] ?? null)
    ? $payload['customerMutations']
    : [];
$clientRevision = filter_var($payload['revision'] ?? null, FILTER_VALIDATE_INT);
$partial = ($payload['partial'] ?? false) === true;
$clientScopeRevision = filter_var($payload['scopeRevision'] ?? null, FILTER_VALIDATE_INT);
$clientSectionRevisions = is_array($payload['sectionRevisions'] ?? null) ? $payload['sectionRevisions'] : null;
$operationId = trim((string)($payload['operationId'] ?? ''));
$repriceRequest = $payload['temporaryRepair'] ?? null;
$friendRequest = $payload['friendDiscount'] ?? null;
$hasEntityMutations = count(is_array($customerMutations['profiles'] ?? null) ? $customerMutations['profiles'] : []) > 0
    || count(is_array($customerMutations['groups'] ?? null) ? $customerMutations['groups'] : []) > 0;
if ($repriceRequest !== null) {
    if (($user['role'] ?? '') !== 'admin') json_response(['ok' => false, 'message' => 'Зөвхөн админ дахин тооцно.'], 403);
    if (!is_array($repriceRequest) || $sections !== [] || $hasEntityMutations || !$partial || $clientSectionRevisions !== []
        || $operationId === '' || !empty($payload['allowBulkRemoval']) || !empty($payload['bulkCustomerImport'])) {
        json_response(['ok' => false, 'message' => 'Дахин тооцох үйлдлийг тусад нь илгээнэ үү.'], 422);
    }
}
if ($friendRequest !== null && (!is_array($friendRequest) || $repriceRequest !== null || $sections !== [] || $hasEntityMutations
    || !$partial || $clientSectionRevisions !== [] || $operationId === '' || !empty($payload['allowBulkRemoval']) || !empty($payload['bulkCustomerImport']))) {
    json_response(['ok' => false, 'message' => 'Найзын хөнгөлөлтийг тусдаа баталгаажуулна уу.'], 422);
}
if ($operationId !== '' && preg_match('/^[A-Za-z0-9._:-]{12,190}$/', $operationId) !== 1) {
    json_response(['ok' => false, 'message' => 'Үйлдлийн дугаар буруу байна.'], 422);
}
// json_decode(..., true) represents an empty JSON object as an empty PHP list.
// That is valid when the request carries only atomic customer/group mutations.
// A non-empty list is never a valid section map, and a fully empty operation
// must still be rejected.
if (
    !is_array($sections)
    || (count($sections) > 0 && array_is_list($sections))
    || (count($sections) === 0 && !$hasEntityMutations && $repriceRequest === null && $friendRequest === null)
) {
    json_response(['ok' => false, 'message' => 'Өгөгдлийн бүтэц буруу байна.'], 422);
}
// Booking records have their own transactional entity endpoint. Accepting a
// full booking array here lets an old/stale browser restore rows that another
// workstation already edited or deleted.
if (array_key_exists('bookings', $sections)) {
    json_response([
        'ok' => false,
        'conflict' => true,
        'bookingEndpointRequired' => true,
        'message' => 'Цаг захиалгын мэдээллийг хуучин хадгалалтын замаар өөрчлөхөөс хамгааллаа. Хуудсаа шинэчилнэ үү.',
    ], 409);
}
$encoded = json_encode($sections, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($encoded === false || strlen($encoded) > 50 * 1024 * 1024) {
    json_response(['ok' => false, 'message' => 'Өгөгдлийн хэмжээ хэтэрсэн байна.'], 413);
}
$encodedCustomerMutations = json_encode($customerMutations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$customerMutationCount = count(is_array($customerMutations['profiles'] ?? null) ? $customerMutations['profiles'] : [])
    + count(is_array($customerMutations['groups'] ?? null) ? $customerMutations['groups'] : []);
if (
    $encodedCustomerMutations === false
    || strlen($encodedCustomerMutations) > 10 * 1024 * 1024
    || $customerMutationCount > 500
) {
    json_response(['ok' => false, 'message' => 'Хэрэглэгчийн өөрчлөлтийн хэмжээ хэтэрсэн байна.'], 413);
}
$profileMutationCount = count(is_array($customerMutations['profiles'] ?? null) ? $customerMutations['profiles'] : []);
$groupMutationCount = count(is_array($customerMutations['groups'] ?? null) ? $customerMutations['groups'] : []);
$bulkCustomerImport = ($user['role'] ?? '') === 'admin'
    && ($payload['bulkCustomerImport'] ?? false) === true
    && trim((string)($payload['removalReason'] ?? '')) !== '';
// Normal workstation writes must identify the exact customer/group entities.
// Only the explicit admin import/cleanup flow may replace whole arrays. This
// prevents a stale browser tab from replaying its old customer directory over
// changes committed by another salon.
if (
    (array_key_exists('customers', $sections) && $profileMutationCount === 0 && !$bulkCustomerImport)
    || (array_key_exists('customerGroups', $sections) && $groupMutationCount === 0 && !$bulkCustomerImport)
) {
    json_response([
        'ok' => false,
        'conflict' => true,
        'customerEndpointRequired' => true,
        'message' => 'Хэрэглэгчийн мэдээллийг хуучин бүхэл хадгалалтын замаар өөрчлөхөөс хамгааллаа. Хуудсаа шинэчилнэ үү.',
    ], 409);
}

try {
    $pdo->beginTransaction();
    $revisionStmt = $pdo->query("SELECT meta_value FROM app_meta WHERE meta_key = 'revision' FOR UPDATE");
    $currentRevision = (int)$revisionStmt->fetchColumn();
    if ($operationId !== '') {
        $existingOperation = $pdo->prepare('SELECT actor_user_id, result_payload FROM app_operations WHERE operation_id = ? LIMIT 1');
        $existingOperation->execute([$operationId]);
        $operationRow = $existingOperation->fetch();
        if ($operationRow) {
            if ((int)($operationRow['actor_user_id'] ?? 0) !== (int)($user['id'] ?? 0)) {
                $pdo->rollBack();
                json_response(['ok' => false, 'message' => 'Үйлдлийн дугаар өөр хэрэглэгчид хамаарч байна.'], 409);
            }
            $storedResult = json_decode((string)$operationRow['result_payload'], true);
            $pdo->rollBack();
            json_response((is_array($storedResult) ? $storedResult : ['ok' => true]) + ['idempotentReplay' => true]);
        }
    }
    $currentScopeRevision = scope_revision($pdo, $user, true);
    $incomingKeys = array_keys($sections);
    $currentSectionRevisions = load_section_revisions($pdo, $incomingKeys, true);
    $conflictingSections = [];
    $hasProfileMutations = count(is_array($customerMutations['profiles'] ?? null) ? $customerMutations['profiles'] : []) > 0;
    $hasGroupMutations = count(is_array($customerMutations['groups'] ?? null) ? $customerMutations['groups'] : []) > 0;
    if ($clientSectionRevisions !== null) {
        foreach ($incomingKeys as $key) {
            // Audit is append-only and is merged below. A write from another
            // workstation must not reject an unrelated business operation.
            if ((string)$key === 'audit') continue;
            // Customer mutations are protected by their own entity fingerprint.
            // Do not reject an unrelated customer saved by another workstation.
            if ((string)$key === 'customers' && $hasProfileMutations) continue;
            if ((string)$key === 'customerGroups' && $hasGroupMutations) continue;
            $expected = filter_var($clientSectionRevisions[$key] ?? null, FILTER_VALIDATE_INT);
            if ($expected === false || $expected === null || (int)$expected !== (int)($currentSectionRevisions[$key] ?? 0)) {
                $conflictingSections[] = (string)$key;
            }
        }
        $conflict = count($conflictingSections) > 0;
    } else {
        $conflict = $partial
            ? ($clientScopeRevision === false || $clientScopeRevision === null || (int)$clientScopeRevision !== $currentScopeRevision)
            : ($clientRevision === false || $clientRevision === null || (int)$clientRevision !== $currentRevision);
    }
    if ($conflict) {
        $pdo->rollBack();
        json_response([
            'ok' => false,
            'conflict' => true,
            'currentRevision' => $currentRevision,
            'currentScopeRevision' => $currentScopeRevision,
            'sectionRevisions' => $currentSectionRevisions,
            'conflictingSections' => $conflictingSections,
            'message' => 'Мэдээлэл өөр хэрэглэгчийн үйлдлээр шинэчлэгдсэн байна. Хуудсыг шинэчлээд дахин оролдоно уу.'
        ], 409);
    }
    $mutationKeys = [];
    if (is_array($customerMutations['profiles'] ?? null) && count($customerMutations['profiles'])) $mutationKeys[] = 'customers';
    if (is_array($customerMutations['groups'] ?? null) && count($customerMutations['groups'])) $mutationKeys[] = 'customerGroups';
    // Operational locking is controlled by generalSettings even when a partial
    // entity mutation only sends customers/audit. Always load the setting as a
    // read dependency so the server and browser enforce the same day limit.
    $loadKeys = $partial
        ? array_values(array_unique(array_merge(array_keys($sections), $mutationKeys, ['generalSettings', '_serviceSettings', 'discounts'])))
        : [];
    if ($repriceRequest !== null || $friendRequest !== null) $loadKeys = array_values(array_unique(array_merge($loadKeys, ['customers', 'audit'])));
    if (in_array($repriceRequest['case'] ?? '', ['6', '7', '8', '10', '12'], true)) $loadKeys[] = 'customerGroups';
    if (($repriceRequest['case'] ?? '') === '12') $loadKeys = array_merge($loadKeys, ['pricePolicy', 'customerTypeRules']);
    $currentSections = load_all_sections($pdo, $loadKeys);
    if (is_array($sections['generalSettings'] ?? null) && array_key_exists('promotionRules', $sections['generalSettings'])) {
        if (($sections['generalSettings']['promotionRules'] ?? null) !== ($currentSections['generalSettings']['promotionRules'] ?? null)
            && ($user['role'] ?? '') !== 'admin') throw new DomainException('Урамшууллын тохиргоог зөвхөн админ өөрчилнө.');
        assert_promotion_settings($sections['generalSettings'], $currentSections['generalSettings'] ?? []);
    } elseif (isset($sections['generalSettings']) && isset($currentSections['generalSettings']['promotionRules'])) {
        $sections['generalSettings']['promotionRules'] = $currentSections['generalSettings']['promotionRules'];
    }
    $verifiedCampaignTargets = [];
    $verifiedHistoricalCorrection = null;
    $repairBackupId = null;
    if ($friendRequest !== null) {
        $day = friend_discount_day();
        $plan = friend_discount_plan($currentSections, $friendRequest, $user, $day);
        if ($plan['token'] === '' || !hash_equals($plan['token'], (string)($friendRequest['token'] ?? ''))) {
            throw new DomainException('Үйлчилгээ эсвэл үнэ өөрчлөгдсөн байна. Тооцоог дахин шалгана уу.');
        }
        [$sections['customers'], $verifiedCampaignTargets] = friend_discount_apply($currentSections['customers'], $plan);
        $customerMutations = ['profiles' => array_map(static fn($target) => ['id' => $target[0]], $verifiedCampaignTargets)];
        $sections['audit'] = [[
            'id' => $plan['visitId'], 'title' => 'friend_discount_applied',
            'createdAt' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d H:i:s'),
            'meta' => ($user['username'] ?? '') . ' • ' . $plan['salon'] . ' • ' . $day . ' • '
                . implode(', ', array_map(static fn($target) => implode(' / ', $target), $verifiedCampaignTargets)),
        ]];
    }
    if ($repriceRequest !== null) {
        $code = (string)($repriceRequest['code'] ?? '');
        $expectedCode = (string)($currentSections['generalSettings']['deleteCode'] ?? '1989');
        if (!preg_match('/^\d{4}$/', $code) || !hash_equals($expectedCode, $code)) throw new DomainException('Засах код буруу байна.');
        $plan = temporary_repair_plan($currentSections, $repriceRequest, operational_cutoff($currentSections, []));
        [$ci, $si, $changes, $preview] = $plan;
        if (!hash_equals($preview['token'], (string)($repriceRequest['token'] ?? ''))) throw new DomainException('Үйлчилгээ эсвэл хямдрал шинэчлэгдсэн байна. Дүнг дахин шалгана уу.');
        if (($plan[4]['paymentInsert'] ?? false) === true) {
            $repairBackupId = backup_before_service_price_change($pdo, $currentRevision, 'Нөхөж бүртгэх Black Friday дансны төлбөрийн өмнөх backup');
            if ($repairBackupId < 1) throw new RuntimeException('Төлбөрийн засварын өмнөх backup үүссэнгүй.');
            $changes['payments'][0] += [
                'createdAt' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d H:i:s'),
                'createdBy' => (string)($user['username'] ?? 'admin'), 'createdById' => (int)($user['id'] ?? 0),
                'createdByRole' => 'admin',
            ];
        }
        $sections['customers'] = $currentSections['customers'];
        $customer =& $sections['customers'][$ci];
        $targets = [];
        $campaignChanged = false;
        $internalSaleIndex = $plan[4]['internalSaleIndex'] ?? null;
        if (isset($plan[4]['creditLedger'])) {
            $actor = [
                'createdAt' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d H:i:s'),
                'createdBy' => (string)($user['username'] ?? 'admin'), 'createdById' => (int)($user['id'] ?? 0),
            ];
            $customer['creditLedger'] = $plan[4]['creditLedger'];
            $customer['creditLedger'][0] += $actor;
        }
        foreach ($plan[4]['services'] ?? [$si => $changes] as $index => $serviceChanges) {
            if ($index === $internalSaleIndex) $serviceChanges['payments'][0] += $actor + ['createdByRole' => 'admin'];
            $service =& $customer['serviceHistory'][$index];
            $service = array_replace($service, $serviceChanges);
            $target = [(string)$customer['id'], (string)$service['id']];
            if (($plan[4]['historicCorrection'] ?? false) === true) $verifiedHistoricalCorrection = [...$target, $service];
            $targets[] = implode(' / ', $target);
            if (isset($serviceChanges['campaignDiscount'])) {
                $campaignChanged = true;
                $verifiedCampaignTargets[] = $target;
                if ((string)($customer['currentTreatment']['historyId'] ?? '') === (string)$service['id']) {
                    $customer['currentTreatment']['paymentBalance'] = $serviceChanges['balance'];
                    if (($plan[4]['paymentInsert'] ?? false) === true && $serviceChanges['balance'] === 0) {
                        $customer['currentTreatment']['stage'] = 'Төлбөр хаагдсан';
                    }
                }
            }
            if ($index === $internalSaleIndex && (string)($customer['currentTreatment']['historyId'] ?? '') === (string)$service['id']) {
                $customer['currentTreatment']['paymentBalance'] = 0;
            }
            unset($service);
        }
        if ($campaignChanged || $internalSaleIndex !== null) {
            $customer['unpaid'] = (bool)array_filter($customer['serviceHistory'], static fn($row) => is_array($row)
                && empty($row['deleted']) && empty($row['deletedAt']) && (float)($row['balance'] ?? 0) > 0);
        }
        $customerMutations = ['profiles' => [['id' => (string)$customer['id']]]];
        unset($customer);
        if (isset($plan[4]['groupChanges'])) {
            $groupIndex = $plan[4]['groupIndex'];
            $sections['customerGroups'] = $currentSections['customerGroups'];
            $group = array_replace($sections['customerGroups'][$groupIndex], $plan[4]['groupChanges']);
            $sections['customerGroups'][$groupIndex] = $group;
            $customerMutations['groups'] = [['id' => (string)$group['id']]];
        }
        $sections['audit'] = [[
            'id' => 'temporary-repair-' . bin2hex(random_bytes(12)), 'title' => $preview['auditTitle'] ?? (isset($changes['payments']) ? 'payment_method_corrected' : 'service_campaign_repriced'),
            'createdAt' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar')))->format('Y-m-d H:i:s'),
            'meta' => ($user['username'] ?? 'admin') . ' • ' . implode(', ', $targets) . ' • ' . ($preview['summary'] ??
                ($preview['oldDate'] . ' → ' . $preview['date'] . ' • ' . $preview['campaign'] . ' • ' . $preview['oldTotal'] . ' → ' . $preview['total'])),
        ]];
    }
    if ($mutationKeys) {
        [$mutatedCustomerSections, $customerMutationConflicts] = apply_customer_entity_mutations(
            $currentSections,
            $customerMutations
        );
        if ($customerMutationConflicts) {
            $duplicatePhoneConflict = null;
            foreach ($customerMutationConflicts as $customerMutationConflict) {
                if (($customerMutationConflict['reason'] ?? '') === 'duplicate_phone') {
                    $duplicatePhoneConflict = $customerMutationConflict;
                    break;
                }
            }
            $pdo->rollBack();
            json_response([
                'ok' => false,
                'conflict' => true,
                'customerConflict' => true,
                'duplicatePhone' => $duplicatePhoneConflict !== null,
                'currentRevision' => $currentRevision,
                'currentScopeRevision' => $currentScopeRevision,
                'sectionRevisions' => load_section_revisions($pdo, $mutationKeys),
                'conflictingEntities' => $customerMutationConflicts,
                'message' => $duplicatePhoneConflict !== null
                    ? 'Энэ утасны дугаартай хэрэглэгч аль хэдийн бүртгэгдсэн байна.'
                    : 'Тухайн хэрэглэгчийн мэдээллийг өөр төхөөрөмж дээр шинэчилсэн байна. Хамгийн сүүлийн мэдээллийг ачаалж, үйлдлээ дахин шалгана уу.'
            ], 409);
        }
        foreach ($mutationKeys as $key) {
            $sections[$key] = $mutatedCustomerSections[$key] ?? [];
        }
    }
    $sections = merge_salon_sections($currentSections, $sections, $user, $partial);
    $sections = merge_append_only_audit($currentSections, $sections);
    assert_course_prices_preserved($currentSections, $sections);
    assert_prepaid_services_preserved($currentSections, $sections, $user, $verifiedCampaignTargets);
    assert_product_commission_contracts($currentSections, $sections);
    assert_service_campaign_contracts($currentSections, $sections, $verifiedCampaignTargets, $user);
    if (!$bulkCustomerImport) assert_new_course_price_current($currentSections, $sections);
    if (is_array($sections['performanceStatements'] ?? null)) {
        $sections['performanceStatements'] = performance_normalize_statements($sections['performanceStatements']);
    }
    assert_branch_customer_type_permissions($currentSections, $sections, $user);
    if ($clientSectionRevisions === null) {
        // Old browser tabs do not know section revisions. Preserve existing
        // customer/service/payment rows until those tabs reload the new build.
        $sections = merge_legacy_customer_data($currentSections, $sections);
    }
    $allowProtectedOverride = ($user['role'] ?? '') === 'admin'
        && ($payload['allowBulkRemoval'] ?? false) === true
        && trim((string)($payload['removalReason'] ?? '')) !== '';
    if (!$allowProtectedOverride) assert_operational_lock($currentSections, $sections, $verifiedHistoricalCorrection);
    if (!$bulkCustomerImport && is_array($sections['customers'] ?? null) && $repriceRequest === null && $friendRequest === null) {
        $changedIds = array_map('strval', array_column($customerMutations['profiles'] ?? [], 'id'));
        $oldEventRefs = [];
        foreach ($currentSections['customers'] ?? [] as $profile) {
            $cid = (string)($profile['id'] ?? '');
            if (!in_array($cid, $changedIds, true)) continue;
            foreach ($profile['serviceHistory'] ?? [] as $service) $oldEventRefs[$cid][(string)$service['id']] = $service['eventParticipationId'] ?? '';
        }
        $events = null;
        foreach ($sections['customers'] as $profile) {
            $cid = (string)($profile['id'] ?? '');
            if (!in_array($cid, $changedIds, true)) continue;
            if (!empty($profile['birthMonthDay']) && !promotion_birthday_valid((string)$profile['birthMonthDay'])) throw new DomainException('Төрсөн сар, өдөр буруу байна.');
            foreach ($profile['serviceHistory'] ?? [] as $service) {
                $id = (string)$service['id'];
                $eventId = (string)($service['eventParticipationId'] ?? '');
                if (isset($oldEventRefs[$cid][$id])) {
                    if ($oldEventRefs[$cid][$id] !== $eventId) throw new DomainException('Өмнөх үйлчилгээний арга хэмжээний түүхийг солихгүй.');
                    continue;
                }
                // The default never changes a prior service's enrollment.
                if ($eventId === '') continue;
                if (!is_string($service['eventParticipationId'])) throw new DomainException('Арга хэмжээний сонголт буруу байна.');
                $role = $user['role'] ?? '';
                $salon = $role === 'salon' ? (string)($user['salon'] ?? '') : '';
                if (!in_array($role, ['admin', 'manager', 'salon'], true) || ($role === 'salon' && $salon === '')) throw new DomainException('Арга хэмжээний бүртгэл хийх эрхгүй.');
                $events ??= load_all_sections($pdo, ['_events'])['_events'] ?? [];
                $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Ulaanbaatar'));
                $events = event_register_service($events, $profile, $eventId, $id, $salon, (string)$user['username'],
                    $now->format(DATE_ATOM), $now->format('Y-m-d'));
            }
        }
        if ($events !== null) $sections['_events'] = $events;
    }
    if ($repriceRequest === null && $friendRequest === null && array_key_exists('customers', $sections) && is_array($sections['customers'])) {
        $queueNormalization = daily_queue_normalize_customers($sections['customers']);
        $sections['customers'] = $queueNormalization['customers'];
    }
    $nextRevision = $currentRevision + 1;
    $changeEvents = customer_mutation_change_events($currentSections, $sections, $customerMutations);

    $removedCount = journal_removed_customer_data($pdo, $nextRevision, $user, $currentSections, $sections);
    $allowBulkRemoval = ($user['role'] ?? '') === 'admin' && ($payload['allowBulkRemoval'] ?? false) === true;
    if ($removedCount >= 2 && !$allowBulkRemoval) {
        $pdo->rollBack();
        json_response([
            'ok' => false,
            'conflict' => true,
            'dangerousChange' => true,
            'removedCount' => $removedCount,
            'message' => 'Олон хэрэглэгч, үйлчилгээ эсвэл төлбөр нэг дор хасагдах гэж байгаа тул хадгалалтыг хамгаалж зогсоолоо.',
        ], 409);
    }
    $pricingBackupId = null;
    if (is_array($sections['_serviceSettings']['data'] ?? null)) {
        $oldPricing = $currentSections['_serviceSettings']['data'] ?? [];
        $newPricing = $sections['_serviceSettings']['data'];
        assert_service_price_versions_preserved($oldPricing, $newPricing);
        if (($oldPricing['single'] ?? []) != ($newPricing['single'] ?? []) || ($oldPricing['course'] ?? []) != ($newPricing['course'] ?? [])) {
            $pricingBackupId = backup_before_service_price_change($pdo, $currentRevision);
        }
    }
    $upsert = $pdo->prepare('INSERT INTO app_sections (section_key, payload, revision) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE payload = VALUES(payload), revision = VALUES(revision), updated_at = CURRENT_TIMESTAMP');
    foreach ($sections as $key => $value) {
        if (!preg_match('/^[A-Za-z0-9_:-]{1,80}$/', (string)$key)) throw new RuntimeException('Section key буруу.');
        $sectionJson = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($sectionJson === false) throw new RuntimeException('JSON хөрвүүлэлт амжилтгүй.');
        $upsert->execute([(string)$key, $sectionJson, $nextRevision]);
    }
    $projectedCustomerIds = [];
    foreach ((is_array($customerMutations['profiles'] ?? null) ? $customerMutations['profiles'] : []) as $profileMutation) {
        if (!is_array($profileMutation)) continue;
        $customerId = trim((string)($profileMutation['id'] ?? ''));
        if ($customerId !== '') $projectedCustomerIds[] = $customerId;
    }
    if ($projectedCustomerIds && is_array($sections['customers'] ?? null)) {
        // Keep the normalized operational projection in the same transaction
        // as the compatibility JSON write. A failed projection rolls back both.
        project_customer_entities($pdo, $sections['customers'], $projectedCustomerIds, $nextRevision);
    } elseif ($bulkCustomerImport && array_key_exists('customers', $sections) && is_array($sections['customers'])) {
        // Admin import/cleanup is the only supported whole-customer write. Its
        // projection is rebuilt atomically so compatibility and entity stores
        // can never represent different successful imports.
        foreach (['app_kass_sale_items', 'app_visit_entities', 'app_payment_entities', 'app_service_entities', 'app_customer_credit_entities', 'app_customer_entities'] as $projectionTable) {
            $pdo->exec("DELETE FROM {$projectionTable}");
        }
        $allCustomerIds = array_values(array_filter(array_map(
            static fn(mixed $customer): string => is_array($customer) ? trim((string)($customer['id'] ?? '')) : '',
            $sections['customers']
        ), static fn(string $value): bool => $value !== ''));
        foreach (array_chunk($allCustomerIds, 100) as $customerIdBatch) {
            project_customer_entities($pdo, $sections['customers'], $customerIdBatch, $nextRevision);
        }
        $pdo->exec("INSERT INTO app_meta (meta_key, meta_value) VALUES ('entity_projection_ready', '1') ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value)");
    }
    $meta = $pdo->prepare("UPDATE app_meta SET meta_value = ? WHERE meta_key = 'revision'");
    $meta->execute([(string)$nextRevision]);
    $nextScopeRevision = bump_scope_revisions($pdo, $user, array_keys($sections));
    $writeLog = $pdo->prepare('INSERT INTO app_write_log (revision, actor_user_id, actor_username, actor_role, actor_salon, client_id, sections, removed_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $writeLog->execute([
        $nextRevision,
        (int)($user['id'] ?? 0) ?: null,
        (string)($user['username'] ?? ''),
        (string)($user['role'] ?? ''),
        (string)($user['salon'] ?? ''),
        substr(trim((string)($payload['clientId'] ?? '')), 0, 80),
        json_encode(array_keys($sections), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        $removedCount,
    ]);
    record_change_events($pdo, $operationId, $nextRevision, $changeEvents);
    $successResult = [
        'ok' => true,
        'revision' => $nextRevision,
        'scopeRevision' => $nextScopeRevision,
        'sectionRevisions' => array_fill_keys(array_keys($sections), $nextRevision),
        'savedSections' => array_keys($sections),
        'savedBy' => $user['username'] ?? 'admin',
        'pricingBackupId' => $pricingBackupId,
        'repairBackupId' => $repairBackupId,
    ];
    if ($operationId !== '') {
        $operation = $pdo->prepare('INSERT INTO app_operations (operation_id, revision, actor_user_id, actor_username, actor_role, actor_salon, sections, result_payload) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $operation->execute([
            $operationId,
            $nextRevision,
            (int)($user['id'] ?? 0) ?: null,
            (string)($user['username'] ?? ''),
            (string)($user['role'] ?? ''),
            (string)($user['salon'] ?? ''),
            json_encode(array_keys($sections), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($successResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
    $pdo->commit();
    json_response($successResult);
} catch (DomainException $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    json_response(['ok' => false, 'protectedData' => true, 'message' => $error->getMessage()], 409);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $incidentId = gmdate('YmdHis') . '-' . bin2hex(random_bytes(3));
    $errorCode = 'STATE_SAVE_FAILED';
    $retryable = false;
    if ($error instanceof PDOException) {
        $driverCode = (int)($error->errorInfo[1] ?? 0);
        $errorCode = match ($driverCode) {
            1205 => 'DB_LOCK_TIMEOUT',
            1213 => 'DB_DEADLOCK',
            1153, 2006 => 'DB_PAYLOAD_OR_CONNECTION',
            default => 'DB_WRITE_FAILED',
        };
        $retryable = in_array($driverCode, [1205, 1213, 2006], true);
    } elseif ($error instanceof TypeError) {
        $errorCode = 'STATE_VALIDATION_TYPE_ERROR';
    }
    error_log(sprintf(
        'Khalgai state save [%s] %s code=%s client=%s sections=%s at %s:%d',
        $incidentId,
        get_class($error) . ': ' . $error->getMessage(),
        (string)$error->getCode(),
        substr(trim((string)($payload['clientId'] ?? '')), 0, 80),
        implode(',', array_keys(is_array($sections ?? null) ? $sections : [])),
        $error->getFile(),
        $error->getLine()
    ));
    json_response([
        'ok' => false,
        'message' => 'Server хадгалалт амжилтгүй.',
        'errorCode' => $errorCode,
        'incidentId' => $incidentId,
        'retryable' => $retryable,
    ], 500);
}
