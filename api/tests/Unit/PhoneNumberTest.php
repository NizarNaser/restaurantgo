<?php

use App\Models\DiscountCard;
use App\Support\PhoneNumber;

it('normalizes German and Ukrainian mobile numbers to E.164', function (string $input, ?string $country, string $expected) {
    expect(PhoneNumber::toE164($input, $country))->toBe($expected);
})->with([
    'DE national' => ['0151 1234 5678', 'DE', '+4915112345678'],
    'DE international' => ['+49 151 12345678', null, '+4915112345678'],
    'DE 00 prefix' => ['0049 151-1234-5678', null, '+4915112345678'],
    'DE lowercase country' => ['01511234-5678', 'de', '+4915112345678'],
    'UA national' => ['067 123 4567', 'UA', '+380671234567'],
    'UA international' => ['+380 (67) 123-45-67', null, '+380671234567'],
    'country ignored when + given' => ['+380671234567', 'DE', '+380671234567'],
]);

it('rejects invalid numbers with a clear error', function (string $input, ?string $country, string $message) {
    expect(fn () => PhoneNumber::toE164($input, $country))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'empty' => ['  ', 'DE', 'Enter a phone number.'],
    'too short' => ['+49151', null, 'not a valid phone number'],
    'letters' => ['call me', 'DE', 'not a valid phone number'],
    'no country, no prefix' => ['0151 1234 5678', null, 'Choose the country'],
    'German landline' => ['030 12345678', 'DE', 'landline'],
]);

it('returns null from tryE164 instead of throwing', function () {
    expect(PhoneNumber::tryE164('nope', 'DE'))->toBeNull();
    expect(PhoneNumber::tryE164('0151 1234 5678', 'DE'))->toBe('+4915112345678');
});

it('generates long, URL-safe, unguessable card tokens', function () {
    $tokens = collect(range(1, 200))->map(fn () => DiscountCard::generateToken());

    $tokens->each(function (string $token) {
        expect($token)->toMatch('/^[A-Za-z0-9_-]{43}$/'); // 32 bytes, base64url, no padding
        expect(strlen(base64_decode(strtr($token, '-_', '+/'))))->toBe(32);
    });
    expect($tokens->unique())->toHaveCount(200);
});
