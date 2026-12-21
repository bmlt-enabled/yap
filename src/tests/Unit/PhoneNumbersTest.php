<?php

use App\Utilities\PhoneNumbers;

test('a configured number matches the E.164 number Twilio reports for it', function (string $configured, string $e164) {
    expect(PhoneNumbers::same($configured, $e164))->toBeTrue();
})->with([
    'US national format' => ['(555) 111-0000', '+15551110000'],
    'US with country code' => ['+1 555 111 0000', '+15551110000'],
    'US with a leading 1' => ['1-555-111-0000', '+15551110000'],
    'already E.164' => ['+15551110000', '+15551110000'],
    'UK national format with trunk 0' => ['07700 900123', '+447700900123'],
    'UK with 00 international prefix' => ['0044 7700 900123', '+447700900123'],
    'surrounding spaces' => ['  +44 7700 900123 ', '+447700900123'],
]);

test('a configured number does not match a different phone', function (?string $configured, ?string $e164) {
    expect(PhoneNumbers::same($configured, $e164))->toBeFalse();
})->with([
    'different subscriber' => ['(555) 111-0000', '+15551110001'],
    'same digits, other country code' => ['+44 555 111 0000', '+15551110000'],
    'too short to match by its last digits' => ['110000', '+15551110000'],
    'empty configured number' => ['', '+15551110000'],
    'no configured number' => [null, '+15551110000'],
    'no reported number' => ['(555) 111-0000', null],
    'a reported client identity, not a number' => ['(555) 111-0000', 'client:volunteer'],
]);

test('isAnyOf finds a configured number among the numbers on calls', function () {
    $busy = ['+12125551212', '+15551110001'];

    expect(PhoneNumbers::isAnyOf('(555) 111-0001', $busy))->toBeTrue()
        ->and(PhoneNumbers::isAnyOf('(555) 111-0002', $busy))->toBeFalse()
        ->and(PhoneNumbers::isAnyOf('(555) 111-0001', []))->toBeFalse();
});
