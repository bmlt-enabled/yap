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
    'with an x extension' => ['555-111-0000 x12', '+15551110000'],
    'with an ext. extension' => ['(555) 111-0000 ext. 12', '+15551110000'],
    'with dial-pause digits' => ['+1 555 111 0000,,12', '+15551110000'],
]);

test('a national-format number matches in the country of the number at the other end of the call', function (string $configured, string $e164, array $homes) {
    expect(PhoneNumbers::same($configured, $e164, $homes))->toBeTrue();
})->with([
    'US number, US caller' => ['(555) 111-0000', '+15551110000', ['+12125551212']],
    'UK number, UK caller' => ['07700 900123', '+447700900123', ['+442071838750']],
    'one of several other ends' => ['07700 900123', '+447700900123', ['+12125551212', '+442071838750']],
    'no usable other end: any country' => ['(555) 111-0000', '+445551110000', ['client:volunteer', '0000000000']],
    'with its country code, whatever the other end' => ['+44 7700 900123', '+447700900123', ['+12125551212']],
]);

test('a national-format number does not match the same digits in another country', function (string $configured, string $e164, array $homes) {
    expect(PhoneNumbers::same($configured, $e164, $homes))->toBeFalse();
})->with([
    'US digits on a UK call' => ['(555) 111-0000', '+445551110000', ['+12125551212']],
    'UK digits on a US call' => ['07700 900123', '+17700900123', ['+442071838750']],
    'more digits in front than a country code' => ['111-0000', '+15551110000', []],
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

test('isAnyOf matches a claimed number however each side is written', function (string $configured, string $claimed) {
    expect(PhoneNumbers::isAnyOf($configured, [$claimed => []]))->toBeTrue();
})->with([
    ['+1 555 111 0000', '555-111-0000'],
    ['555-111-0000', '+1 555 111 0000'],
    ['+1 555 111 0000', '001 555 111 0000'],
    ['001 555 111 0000', '+1 555 111 0000'],
    ['(555) 111-0000', '555.111.0000'],
]);

test('isAnyOf does not match different claimed numbers', function () {
    expect(PhoneNumbers::isAnyOf('+1 555 111 0000', ['555-111-0001' => []]))->toBeFalse()
        ->and(PhoneNumbers::isAnyOf('+44 555 111 0000', ['+1 555 111 0000' => []]))->toBeFalse();
});

test('isAnyOf finds a configured number among the numbers on calls', function () {
    $busy = ['+12125551212' => ['+15551110001'], '+15551110001' => ['+12125551212']];

    expect(PhoneNumbers::isAnyOf('(555) 111-0001', $busy))->toBeTrue()
        ->and(PhoneNumbers::isAnyOf('(555) 111-0002', $busy))->toBeFalse()
        ->and(PhoneNumbers::isAnyOf('(555) 111-0001', []))->toBeFalse()
        // The same digits after a UK country code, on a call with a US number: another phone.
        ->and(PhoneNumbers::isAnyOf('(555) 111-0001', ['+445551110001' => ['+12125551212']]))->toBeFalse();
});

test('two configured numbers are the same phone however each is typed', function (string $a, string $b, array $homes) {
    expect(PhoneNumbers::sameConfigured($a, $b, $homes))->toBeTrue()
        ->and(PhoneNumbers::sameConfigured($b, $a, $homes))->toBeTrue();
})->with([
    'both national' => ['(555) 111-0000', '555-111-0000', ['+12125551212']],
    'national and E.164' => ['(555) 111-0000', '+15551110000', ['+12125551212']],
    'national and a leading 1' => ['(555) 111-0000', '1-555-111-0000', ['+12125551212']],
    'both national with a trunk 0' => ['07700 900123', '07700900123', ['+442071838750']],
    'trunk 0 and 00' => ['07700 900123', '0044 7700 900123', ['+442071838750']],
    '+ and 00' => ['+44 7700 900123', '0044 7700 900123', ['+12125551212']],
    'no usable home' => ['(555) 111-0000', '+15551110000', ['0000000000']],
    'country code without a +' => ['447700900123', '+44 7700 900123', ['+442071838750']],
    'country code without a +, no usable home' => ['447700900123', '+44 7700 900123', []],
    'not a phone number, but identical' => ['client:one', 'client:one', []],
]);

test('two configured numbers are different phones', function (?string $a, ?string $b, array $homes) {
    expect(PhoneNumbers::sameConfigured($a, $b, $homes))->toBeFalse()
        ->and(PhoneNumbers::sameConfigured($b, $a, $homes))->toBeFalse();
})->with([
    'another number' => ['(555) 111-0000', '(555) 111-0001', []],
    'same digits in another country' => ['(555) 111-0000', '+52 555 111 0000', ['+12125551212']],
    'national digits that spell an international number' => ['(475) 234-5678', '+47 52 34 56 78', ['+12125551212']],
    'written in two countries' => ['+1 555 111 0000', '+52 555 111 0000', []],
    'two clients' => ['client:one', 'client:two', []],
    'nothing' => ['', '', []],
    'null' => [null, '+15551110000', []],
]);
