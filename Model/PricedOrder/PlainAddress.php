<?php
/**
 * The same value with only the characters Magento takes in an order address.
 *
 * Magento\Customer\Model\Validator\City, Telephone, Name and Street (module-customer 103.0.8-p5)
 * list them: a city has letters, spaces, - and ', so it refuses "St. Louis"; a phone number has
 * digits, spaces, + - ( ) and at most 20 characters.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\PricedOrder;

class PlainAddress
{
    /** The longest phone number there is (ITU-T E.164). More digits are two numbers. */
    private const PHONE_DIGITS = 15;

    /** Fewer digits before a slash or a word are an area code or a part of a number. */
    private const PHONE_WHOLE = 7;

    /** The parts Magento looks at, with what it does not take in each. */
    private const OTHER = [
        'city' => '/[^\p{L}\p{M}\s\-\']+/u',
        'telephone' => '',
        'firstname' => '/[^\p{L}\p{M},\-_.\'’`&\s\d]+/u',
        'lastname' => '/[^\p{L}\p{M},\-_.\'’`&\s\d]+/u',
        'street' => '/[^\p{L}\p{M}"\[\],\-.\'’`&\s\d]+/u',
    ];

    /**
     * The parts to look at, in the order they are tried.
     *
     * @return string[]
     */
    public function fields(): array
    {
        return array_keys(self::OTHER);
    }

    /**
     * The value without what Magento does not take, or the value itself when nothing is left.
     *
     * @param string $field
     * @param string $value
     * @return string
     */
    public function of(string $field, string $value): string
    {
        $plain = $field === 'telephone' ? $this->phone($value) : $this->words($field, $value);

        return $plain === '' ? $value : $plain;
    }

    /**
     * Words: a dot after a short form goes, anything else becomes a space.
     *
     * @param string $field
     * @param string $value
     * @return string
     */
    private function words(string $field, string $value): string
    {
        $value = str_replace(["\u{2018}", "\u{2019}", "\u{2013}", "\u{2014}"], ["'", "'", '-', '-'], $value);
        if ($field === 'city') {
            // "St. Louis" and "Washington D.C.", but "St.Louis" is two words.
            $value = (string) preg_replace('/(?<![\p{L}\p{M}])(\p{L})\.|\.(?=\s|$)/u', '$1', $value);
        }

        return trim((string) preg_replace([self::OTHER[$field], '/[^\S\n]+/u'], ' ', $value));
    }

    /**
     * The digits of the first number, with its +, and without an extension. '' when in doubt.
     *
     * @param string $value
     * @return string
     */
    private function phone(string $value): string
    {
        // The number, perhaps with a slash after its area code, then whatever else was written.
        if (preg_match('/(\+?)(\d[\d\s\-().]*)(?:\/([\d\s\-().]*))?(.*)$/su', $value, $parts) !== 1) {
            return '';
        }
        $digits = (string) preg_replace('/\D+/', '', $parts[2]);
        if (strlen($digits) < self::PHONE_WHOLE) {
            $digits .= preg_replace('/\D+/', '', $parts[3]);
        }
        $isPart = trim($parts[4]) !== '' && strlen($digits) < self::PHONE_WHOLE;

        return $isPart || strlen($digits) > self::PHONE_DIGITS ? '' : $parts[1] . $digits;
    }
}
