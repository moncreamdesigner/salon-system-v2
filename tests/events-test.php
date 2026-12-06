<?php
declare(strict_types=1);
require __DIR__ . '/../api/event-storage.php';
function check_event(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function rejects_event(callable $action): void {
    try { $action(); } catch (InvalidArgumentException | DomainException $error) { return; }
    throw new RuntimeException('Invalid event operation was accepted');
}
$input = ['id' => 'event-123', 'version' => 0, 'name' => 'Event test', 'startDate' => '2026-11-01', 'endDate' => '2026-11-30', 'registrations' => [['id' => 'forged']]];
$created = event_mutate(null, $input, 'save', 'admin', 'now');
check_event($created['registrations'] === [], 'Client must not overwrite registration records');
check_event(event_mutate($created, $input, 'save', 'admin', 'later') === $created, 'Retried creation must be idempotent');
$registered = $created;
$registered['registrations'] = [['customerId' => 12, 'cancelled' => true]];
rejects_event(fn() => event_mutate($registered, ['id' => 'event-123', 'version' => 1, 'registrations' => []], 'delete', 'admin', 'now'));
$edited = event_mutate($registered, array_merge($input, ['version' => 1, 'name' => 'Changed']), 'save', 'admin', 'later');
check_event($edited['registrations'] === $registered['registrations'], 'Editing must preserve all registrations');
check_event(event_public_row($edited)['registrationCount'] === 1, 'List must display registration count');
check_event(!array_key_exists('registrations', event_public_row($edited)), 'List must not leak personal registration data');
rejects_event(fn() => event_mutate($edited, array_merge($input, ['version' => 1]), 'save', 'admin', 'later'));
$deleted = event_mutate($created, ['version' => 1], 'delete', 'admin', 'now');
check_event(!empty($deleted['deletedAt']), 'Deletion must retain a recoverable tombstone');
rejects_event(fn() => event_mutate($deleted, $input, 'save', 'admin', 'later'));
rejects_event(fn() => event_fields(array_merge($input, ['endDate' => '2026-10-01'])));
rejects_event(fn() => event_fields(array_merge($input, ['startDate' => '2026-02-30'])));
rejects_event(fn() => event_fields(array_merge($input, ['name' => '  '])));
rejects_event(fn() => event_fields(array_merge($input, ['name' => str_repeat('Н', 201)])));
rejects_event(fn() => event_mutate(array_merge($created, ['registrations' => 'corrupt']), ['version' => 1], 'delete', 'admin', 'now'));

// A blank choice never registers everyone automatically.
$today = '2026-10-31';
$events = [$created, array_merge($created, ['id' => 'other', 'registrations' => []])];
$initial = event_membership_state($events, '12', $today);
check_event($initial['eventId'] === '', 'Unregistered customers must default to a blank choice');
check_event(event_assign_customer($events, '12', '', $initial['token'], 'Salon 1', 'admin', 'now', $today) === $events, 'Blank default must be a no-op');
$joined = event_assign_customer($events, '12', 'event-123', $initial['token'], 'Salon 1', 'admin', 'now', $today);
$membership = event_membership_state($joined, '12', $today);
check_event($membership['eventId'] === 'event-123', 'Explicit save must register the selected customer');
check_event(event_assign_customer($joined, '12', 'event-123', $initial['token'], 'Salon 1', 'admin', 'now', $today) === $joined, 'Network replay must not duplicate registrations');
rejects_event(fn() => event_mutate($joined[0], ['version' => $joined[0]['version']], 'delete', 'admin', 'now'));
rejects_event(fn() => event_assign_customer($joined, '12', '', $initial['token'], 'Salon 1', 'admin', 'now', $today));
// A different customer is independent: it does not invalidate customer 12's token.
$otherToken = event_membership_state($joined, '13', $today)['token'];
$joinedOther = event_assign_customer($joined, '13', 'event-123', $otherToken, 'Salon 2', 'admin', 'now', $today);
$switched = event_assign_customer($joinedOther, '12', 'other', $membership['token'], 'Salon 1', 'admin', 'later', $today);
check_event(event_membership_state($switched, '13', $today)['eventId'] === 'event-123', 'Changing one customer must preserve other customers');
check_event(event_public_row($switched[0])['registrationCount'] === 1, 'Switching removes only the old active registration');
$currentToken = event_membership_state($switched, '12', $today)['token'];
$cleared = event_assign_customer($switched, '12', '', $currentToken, 'Salon 1', 'admin', 'later', $today);
check_event(event_membership_state($cleared, '12', $today)['eventId'] === '', 'Saving blank must remove the current selection');
check_event(event_public_row($cleared[1])['registrationCount'] === 0 && event_public_row($cleared[1])['hasRegistrations'], 'Removal preserves registration history');
$ended = array_merge($created, ['id' => 'ended', 'startDate' => '2026-10-01', 'endDate' => '2026-10-30', 'registrations' => [['customerId' => '12', 'version' => 1, 'active' => true, 'salon' => 'Salon 1']]]);
$withHistory = array_merge($events, [$ended]);
$historyToken = event_membership_state($withHistory, '12', $today)['token'];
rejects_event(fn() => event_assign_customer($withHistory, '12', 'ended', $historyToken, 'Salon 1', 'admin', 'now', $today));
$historyJoined = event_assign_customer($withHistory, '12', 'other', $historyToken, 'Salon 1', 'admin', 'now', $today);
check_event($historyJoined[2]['registrations'] === $ended['registrations'], 'New events must not erase completed-event attendance');

// Monthly filters use overlap; branch scopes and unique customer totals differ
// from registration totals when one person participates in several events.
$overlap = array_merge($created, ['id' => 'overlap', 'startDate' => '2026-10-28', 'endDate' => '2026-11-03', 'registrations' => $joinedOther[0]['registrations']]);
$reportEvents = [$overlap, $joinedOther[0], $ended];
$report = event_dashboard_summary($reportEvents, 'month', '2026-11', '', '');
check_event($report['eventCount'] === 2 && $report['registrations'] === 4 && $report['customers'] === 2, 'Monthly events must count overlap and deduplicate customers');
$branchReport = event_dashboard_summary($reportEvents, 'single', '2026-11', 'overlap', 'Salon 2');
check_event($branchReport['eventCount'] === 1 && $branchReport['registrations'] === 1 && $branchReport['customers'] === 1, 'Single-event reports must honor branch filters');
$allReport = event_dashboard_summary($reportEvents, 'all', '2026-11', '', '');
check_event($allReport['eventCount'] === 3 && $allReport['registrations'] === 5, 'All-event reports must retain expired event data');

$unlimitedInput = array_merge($input, ['id' => 'unlimited', 'startDate' => '2026-10-31', 'endDate' => '']);
$unlimited = event_mutate(null, $unlimitedInput, 'save', 'admin', 'now');
check_event($unlimited['endDate'] === '', 'Empty end date must mean unlimited');
check_event(!event_has_ended($unlimited, '2030-01-01'), 'Unlimited events do not expire automatically');
rejects_event(fn() => event_fields(array_merge($unlimitedInput, ['startDate' => ''])));
$unlimitedToken = event_membership_state([$unlimited], '12', $today)['token'];
$unlimitedJoined = event_assign_customer([$unlimited], '12', 'unlimited', $unlimitedToken, 'Salon 1', 'admin', 'now', $today);
check_event(event_membership_state($unlimitedJoined, '12', '2028-01-01')['eventId'] === 'unlimited', 'Unlimited assignments stay selected in later years');
check_event(event_dashboard_summary($unlimitedJoined, 'month', '2028-06', '', '')['registrations'] === 1, 'Unlimited events appear in later monthly reports');
check_event(event_dashboard_summary($unlimitedJoined, 'month', '2026-09', '', '')['eventCount'] === 0, 'Unlimited events must not appear before they start');
$withEndDate = event_mutate($unlimitedJoined[0], array_merge($unlimitedInput, ['version' => $unlimitedJoined[0]['version'], 'endDate' => '2026-11-30']), 'save', 'admin', 'later');
check_event($withEndDate['registrations'] === $unlimitedJoined[0]['registrations'], 'Adding an end date must preserve registrations');
check_event(event_membership_state([$withEndDate], '12', '2026-12-01')['eventId'] === '', 'A later added end date hides expired events from current selection');
check_event(event_dashboard_summary([$withEndDate], 'month', '2026-12', '', '')['eventCount'] === 0, 'Closed events disappear from later monthly filters');
check_event(event_dashboard_summary([$withEndDate], 'all', '2026-12', '', '')['registrations'] === 1, 'Closed events retain historical registration data');
$profile = ['id' => '12', 'name' => 'Customer', 'phone' => '00112233', 'serviceHistory' => [
    ['id' => 'single', 'kind' => 'single', 'title' => 'Test single', 'salon' => 'Salon 1', 'date' => '2026-10-31'],
    ['id' => 'course', 'kind' => 'course', 'title' => 'Test course', 'salon' => 'Salon 1', 'date' => '2026-10-31', 'visits' => []],
]];
check_event(event_history_rows($unlimitedJoined, ['12' => $profile], '')[0]['status'] === 'Үйлчилгээний холбоосгүй', 'Do not guess services for old memberships');
rejects_event(fn() => event_record_service($unlimitedJoined, $profile, 'unlimited', 'single', 'Salon 2', $today));
$links = event_record_service($unlimitedJoined, $profile, 'unlimited', 'single', 'Salon 1', $today);
check_event(event_record_service($links, $profile, 'unlimited', 'single', 'Salon 1', $today) === $links, 'Replay cannot duplicate attendance');
$links = event_record_service($links, $profile, 'unlimited', 'course', 'Salon 1', $today);
$links[0]['name'] = 'Renamed afterwards';
$history = event_history_rows($links, ['12' => $profile], 'Salon 1');
check_event(count($history) === 2 && $history[0]['date'] === '2026-10-31' && $history[1]['date'] === '', 'A course registration is not a completed visit');
check_event($history[0]['label'] !== 'Renamed afterwards' && event_history_rows($links, ['12' => $profile], 'Salon 2') === [], 'Historical labels and salon scopes must be preserved');
$profile['serviceHistory'][1]['visits'] = [['date' => '2026-11-04'], ['date' => '2026-11-03']];
check_event(event_history_rows($links, ['12' => $profile], 'Salon 1')[1]['date'] === '2026-11-03', 'History uses the first completed course visit');
$toggle = ['version' => $links[0]['version'], 'active' => false];
$paused = event_mutate($links[0], $toggle, 'toggle', 'admin', 'paused');
check_event(event_public_row($paused)['active'] === false && $paused['registrations'] === $links[0]['registrations'], 'Pausing does not edit attendance');
check_event(event_mutate($paused, $toggle, 'toggle', 'admin', 'replay') === $paused, 'A toggle replay does not change the version twice');
check_event(event_membership_state([$paused], '12', $today)['eventId'] === '', 'A paused event does not appear as an active assignment');
rejects_event(fn() => event_assign_customer([$paused], '12', 'unlimited', event_membership_state([$paused], '12', $today)['token'], 'Salon 1', 'admin', 'now', $today));
rejects_event(fn() => event_record_service([$paused], $profile, 'unlimited', 'single', 'Salon 1', $today));
check_event(event_history_rows([$paused], ['12' => $profile], 'Salon 1') === event_history_rows($links, ['12' => $profile], 'Salon 1'), 'Paused event history remains visible');
$resumed = event_mutate($paused, ['version' => $paused['version'], 'active' => true], 'toggle', 'admin', 'resumed');
check_event(event_membership_state([$resumed], '12', $today)['eventId'] === 'unlimited', 'Resuming restores the active membership');
$atServiceSave = event_register_service([$unlimited], $profile, 'unlimited', 'single', 'Salon 1', 'admin', 'saved', $today);
check_event(event_membership_state($atServiceSave, '12', $today)['eventId'] === 'unlimited', 'Saving the selected service creates the membership');
check_event(event_history_rows($atServiceSave, ['12' => $profile], 'Salon 1')[0]['service'] === 'Test single', 'The same save links the service');
check_event(event_register_service($atServiceSave, $profile, 'unlimited', 'single', 'Salon 1', 'admin', 'replay', $today) === $atServiceSave, 'Replaying a save does not duplicate membership or attendance');
rejects_event(fn() => event_register_service($atServiceSave, $profile, 'unlimited', 'course', 'Salon 1', 'admin', 'saved', $today));
$withoutSelection = event_register_service($atServiceSave, $profile, '', 'course', 'Salon 1', 'admin', 'saved', $today);
check_event($withoutSelection === $atServiceSave, 'A new service without a choice does not affect the previous one');
$otherForService = array_replace($unlimited, ['id' => 'other-service-event', 'name' => 'Other']);
$two = event_register_service([...$atServiceSave, $otherForService], $profile, 'other-service-event', 'course', 'Salon 1', 'admin', 'saved', $today);
check_event($two[0] === $atServiceSave[0], 'A new service event leaves other enrollments intact');
check_event(event_registered_ids($two, '12', $today) === ['unlimited', 'other-service-event'], 'The picker must mark all previous active enrollments');
$previousVersion = $two[0]['registrations'][0]['version'];
$removed = event_remove_registration($two[0], '12', $previousVersion, 'admin', 'removed');
check_event($removed['registrations'][0]['services'] === $two[0]['registrations'][0]['services'], 'Removal must not delete historical service links');
check_event(event_history_rows([$removed], ['12' => $profile], 'Salon 1')[0]['status'] === 'Бүртгэлээс хассан', 'Removal must be visible in history');
check_event(event_registered_ids([$removed, $two[1]], '12', $today) === ['other-service-event'], 'An admin removal makes the removed event selectable again');
check_event(event_remove_registration($removed, '12', $previousVersion, 'admin', 'replay') === $removed, 'Removal replay is safe');
rejects_event(fn() => event_remove_registration($two[0], '12', $previousVersion + 1, 'admin', 'stale'));
rejects_event(fn() => event_register_service([$unlimited], $profile, 'unlimited', 'missing', '', 'admin', 'saved', $today));
rejects_event(fn() => event_register_service([$unlimited], $profile, 'unlimited', 'single', 'Other Salon', 'admin', 'saved', $today));
rejects_event(fn() => event_register_service([$paused], $profile, 'unlimited', 'single', 'Salon 1', 'admin', 'saved', $today));
echo "events-test: OK\n";
