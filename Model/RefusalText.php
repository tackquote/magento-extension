<?php
/**
 * What a shopper reads when TackQuote does not take a quote request.
 *
 * TackQuote's text is never shown as it is, except a sentence about the seller's own questions
 * ("Industry is required."). What it refuses is said in the store's words: the email, or the names
 * of the fields. Anything else, a key or plan message too, is the store's one general line. The
 * original is in the log (Controller\Quote\Submit, Model\Api\Client).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model;

class RefusalText
{
    /** Longer is no sentence about a question. */
    private const MAX_LENGTH = 1000;

    /** One sentence for each question, each with the seller's own name for it. */
    private const ABOUT_A_QUESTION = '/ (?:is required|must be (?:accepted|a number|a valid date|an email address'
        . '|a phone number|255 characters or fewer|one of: [^\r\n]+))\.$/';

    /**
     * The one line for the shopper.
     *
     * @param array $answer From Api\Client::createQuoteRequest(): `status`, `message`, `fields`.
     * @return string
     */
    public function of(array $answer): string
    {
        $status = (int) ($answer['status'] ?? 0);
        if ($status !== 400 && $status !== 422) {
            return $this->general();
        }

        $fields = (array) ($answer['fields'] ?? []);
        if (in_array('buyerEmail', $fields, true)) {
            return (string) __('A valid email address is required.');
        }
        $names = $this->names($fields);
        if ($names !== []) {
            return (string) __(
                'Please check these details. They may be missing, too long or not valid: %1.',
                implode(', ', $names)
            );
        }

        $message = trim((string) ($answer['message'] ?? ''));
        if ($fields !== [] || strlen($message) > self::MAX_LENGTH) {
            return $this->general();
        }

        return $this->sentence($message);
    }

    /**
     * The shopper's words for a sentence TackQuote wrote.
     *
     * @param string $message
     * @return string
     */
    private function sentence(string $message): string
    {
        if (strpos($message, 'A company name is required to register') === 0) {
            return (string) __('This store sells to businesses only. Please enter your company name.');
        }
        if (strpos($message, 'Please register with your company email address.') === 0) {
            // phpcs:ignore Generic.Files.LineLength -- one translated sentence stays one string
            return (string) __('Please use your company email address. Personal and temporary email addresses are not accepted here.');
        }
        if (strpos($message, 'An attached file has expired') === 0) {
            return (string) __('Your attached files have expired. Please attach them again.');
        }

        return preg_match(self::ABOUT_A_QUESTION, $message) === 1 ? $message : $this->general();
    }

    /**
     * The form's own names of the refused fields, each once.
     *
     * @param array $fields Paths, such as `company.city`.
     * @return string[]
     */
    private function names(array $fields): array
    {
        $labels = [
            'firstName' => __('First name'),
            'lastName' => __('Last name'),
            'phone' => __('Phone'),
            'companyName' => __('Company name'),
            'note' => __('Notes'),
            'company.phone' => __('Company phone'),
            'company.website' => __('Company website'),
            'company.taxRegistrationNumber' => __('Tax / VAT registration number'),
            'company.addressLine1' => __('Street address'),
            'company.addressLine2' => __('Address line 2'),
            'company.city' => __('City'),
            'company.state' => __('State / region'),
            'company.postalCode' => __('Postal code'),
            'company.country' => __('Country'),
            'company.contactTitle' => __('Your job title'),
            'company' => __('Company'),
            'customFields' => __('Details the store asks for'),
        ];
        $names = [];
        foreach ($fields as $path) {
            $path = (string) $path;
            $label = $labels[$path] ?? $labels[explode('.', $path)[0]] ?? null;
            if ($label !== null) {
                $names[] = (string) $label;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * The store's one line for everything else.
     *
     * @return string
     */
    private function general(): string
    {
        // phpcs:ignore Generic.Files.LineLength -- one translated sentence stays one string
        return (string) __('We could not send your quote request right now. Please try again later or contact the store.');
    }
}
