<?php

namespace App\Support;

use InvalidArgumentException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberType;
use libphonenumber\PhoneNumberUtil;

/**
 * Validates a phone number typed by staff and normalizes it to E.164
 * (+491511234567) — the only form SMS providers accept. A number written
 * without a country code ("0151 1234567") is read in the given country.
 */
final class PhoneNumber
{
    /**
     * @throws InvalidArgumentException with a message safe to show staff
     */
    public static function toE164(string $input, ?string $country = null): string
    {
        $input = trim($input);
        // "0049..." is the international dialling prefix most of Europe uses.
        if (str_starts_with($input, '00')) {
            $input = '+'.substr($input, 2);
        }
        $country = $country ? strtoupper($country) : null;
        $util = PhoneNumberUtil::getInstance();

        if ($input === '') {
            throw new InvalidArgumentException('Enter a phone number.');
        }

        if (! str_starts_with($input, '+') && ! $country) {
            throw new InvalidArgumentException('Choose the country, or write the number with its country code (e.g. +49...).');
        }

        try {
            $number = $util->parse($input, $country ?? 'ZZ');
        } catch (NumberParseException) {
            throw new InvalidArgumentException('This is not a valid phone number.');
        }

        if (! $util->isValidNumber($number)) {
            throw new InvalidArgumentException('This is not a valid phone number.');
        }

        if ($util->getNumberType($number) === PhoneNumberType::FIXED_LINE) {
            throw new InvalidArgumentException('This is a landline number and cannot receive text messages.');
        }

        return $util->format($number, PhoneNumberFormat::E164);
    }

    /** Like toE164(), but returns null instead of throwing. */
    public static function tryE164(string $input, ?string $country = null): ?string
    {
        try {
            return self::toE164($input, $country);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
