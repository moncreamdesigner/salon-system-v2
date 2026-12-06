<?php
declare(strict_types=1);
require_once __DIR__ . '/../api/sms-service.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$token = 'unit-test-token';
check(sms_is_skytel_websms(SMS_SKYTEL_SEND_URL . '?token={token}&phone={recipient}&text={message}'), 'Skytel GET-style settings must route to the POST adapter');
check(!sms_is_skytel_websms('https://websms.skytel.mn.example.com/api/v1/sms/send'), 'Only the exact official host may receive this request');
check(!sms_is_skytel_websms('http://websms.skytel.mn/api/v1/sms/send'), 'HTTPS is required');
$text = sms_latinize('Халгай SMS холболтын туршилт.');
$request = sms_skytel_request($token, '00000000', $text);
check($request['url'] === SMS_SKYTEL_SEND_URL && $request['method'] === 'POST', 'Expected a POST to the plain endpoint');
check(in_array('Authorization: Bearer ' . $token, $request['headers'], true), 'Bearer authorization is required');
check(json_decode($request['body'], true) === ['phone' => '00000000', 'text' => $text], 'Expected only phone and text in JSON');
check(!str_contains($request['url'] . $request['body'], $token), 'Token must exist only in the Authorization header');
try {
    sms_skytel_request($token, '00000000', str_repeat('a', 161));
    throw new RuntimeException('Over-limit messages must not be sent');
} catch (InvalidArgumentException $expected) {}

$pending = sms_skytel_response(200, '{"success":true,"result":{"message_id":123,"status":"pending"}}', $token);
check($pending['ok'] && $pending['providerStatus'] === 'pending' && !$pending['retryable'], 'Accepted is not delivered and must not be requeued');
$failed = sms_skytel_response(200, '{"success":true,"result":{"status":"failed"}}', $token);
check(!$failed['ok'], 'A failed provider status is not a success even with HTTP 200');
$balance = sms_skytel_response(200, '{"success":false,"error_code":"insufficient_balance"}', $token);
check(!$balance['ok'] && str_contains($balance['error'], 'үлдэгдэл'), 'Insufficient balance should be explained');
$error = sms_skytel_response(500, '{"success":false,"message":"Invalid unit-test-token"}', $token);
check(!$error['ok'] && !$error['retryable'], 'An ambiguous POST failure must not retry automatically');
check(!str_contains($error['error'] . $error['response'], $token), 'Do not store provider echoes of the token');

echo "sms-skytel-test: OK\n";
