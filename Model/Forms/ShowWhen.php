<?php
/**
 * `showWhen` conditional logic for TackQuote form fields, as the TackQuote server decides it.
 *
 * A port of `ruleHolds()` and the group walk in TackQuote's
 * apps/api/src/common/forms/form-conditions.ts, the one evaluator the server and the seller's
 * editor share. Test/Unit/Model/Forms/ShowWhenParityTest.php runs FormDefinition::isShown()
 * (which uses this class) against a fixture generated FROM that TypeScript file
 * (Test/Unit/Model/Forms/_files/show-when-parity.json), so the two cannot drift without a
 * red test.
 *
 * A stored condition is `{match: 'all'|'any', rules: [...]}`; a rule is `{field, op, value?}`
 * and a rule may instead be one nested group. Operators: equals, not_equals, contains,
 * any_of, empty, not_empty, gt, lt. The caller supplies `$lookup($key)`: the controller's
 * `['type' => ..., 'value' => ...]` when it is SHOWN and ABOVE the field being decided, else
 * null, and a rule on it is then false (for every operator, "is empty" too).
 *
 * Values follow JavaScript, because the server is JavaScript: "trim" is JavaScript's
 * String.prototype.trim (Unicode spaces, not PHP's trim() set), comparisons are strict and
 * "is set" is JavaScript truthiness.
 *
 * Pure and stateless: no I/O, no Magento runtime.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\Forms;

class ShowWhen
{
    /**
     * The characters JavaScript's String.prototype.trim() removes: WhiteSpace (TAB, VT, FF,
     * SP, NBSP, ZWNBSP and every Unicode Zs) and LineTerminator (LF, CR, LS, PS).
     * Source: ECMA-262, "WhiteSpace" and "LineTerminator" in Lexical Grammar; Zs per the
     * Unicode Character Database (U+180E left Zs in Unicode 6.3).
     */
    private const JS_SPACE = '\x{0009}\x{000A}\x{000B}\x{000C}\x{000D}\x{0020}\x{00A0}\x{1680}'
        . '\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    /**
     * The "plain number" the server accepts for a number answer (form-conditions.ts
     * NUMBER_PATTERN). `\z`, not `$`: PCRE's `$` also matches before a final newline.
     */
    private const NUMBER_PATTERN = '/^-?\d+(?:\.\d+)?\z/';

    /**
     * Whether a field's stored `showWhen` counts as set: JavaScript truthiness, which is what
     * `if (field.showWhen)` in form-conditions.ts tests. A set value that is not a group hides
     * the field (groupHolds() is false for it).
     *
     * @param mixed $showWhen The stored value, as json_decode(..., true) gave it.
     * @return bool
     */
    public function isSet($showWhen): bool
    {
        if ($showWhen === null || $showWhen === false || $showWhen === '') {
            return false;
        }
        if (is_int($showWhen)) {
            return $showWhen !== 0;
        }
        if (is_float($showWhen)) {
            return $showWhen !== 0.0 && !is_nan($showWhen);
        }

        return true;
    }

    /**
     * Whether a group holds. Anything that is not a group is false.
     *
     * @param mixed $group The stored group.
     * @param callable $lookup `function (string $key): ?array` (see the class comment).
     * @return bool
     */
    public function groupHolds($group, callable $lookup): bool
    {
        if (!$this->isGroup($group)) {
            return false;
        }
        $any = ($group['match'] ?? null) === 'any';
        foreach ($group['rules'] as $node) {
            $holds = $this->nodeHolds($node, $lookup);
            if ($any && $holds) {
                return true;
            }
            if (!$any && !$holds) {
                return false;
            }
        }

        // Array.prototype.some() of nothing is false, every() of nothing is true.
        return !$any;
    }

    /**
     * Whether one rule holds for a shown controller of `$type` answering `$answer`.
     *
     * @param array $rule `{field, op, value?}`.
     * @param string $type The controller's field type.
     * @param mixed $answer The controller's answer (null when unanswered).
     * @return bool
     */
    public function ruleHolds(array $rule, string $type, $answer): bool
    {
        $op = $rule['op'] ?? null;
        $value = array_key_exists('value', $rule) ? $rule['value'] : null;
        if ($op === 'empty') {
            return $this->isEmptyAnswer($answer);
        }
        if ($op === 'not_empty') {
            return !$this->isEmptyAnswer($answer);
        }
        if ($type === 'checkbox') {
            return $op === 'equals' && ($answer === true) === $value;
        }
        if ($type === 'multiselect') {
            return $this->multiselectHolds($op, $value, $answer);
        }
        if ($type === 'number') {
            return $this->numberHolds($op, $value, $answer);
        }
        $text = is_string($answer) ? $this->jsTrim($answer) : '';
        switch ($op) {
            case 'equals':
                return $text !== '' && is_string($value) && $text === $value;
            case 'not_equals':
                return $text === '' || !is_string($value) || $text !== $value;
            case 'contains':
                return is_string($value) && $value !== ''
                    && strpos($this->lower($text), $this->lower($value)) !== false;
            case 'any_of':
                return $this->isList($value) && $text !== '' && in_array($text, $value, true);
            default:
                return false;
        }
    }

    /**
     * JavaScript's String.prototype.trim().
     *
     * @param string $text
     * @return string
     */
    public function jsTrim(string $text): string
    {
        $trimmed = preg_replace('/^[' . self::JS_SPACE . ']+|[' . self::JS_SPACE . ']+\z/u', '', $text);

        // Not valid UTF-8: preg_replace() refuses it; PHP's own trim() is the nearest.
        return $trimmed === null ? trim($text) : $trimmed;
    }

    /**
     * A multi-select rule: `contains` one choice, or `any_of` a list.
     *
     * @param mixed $op
     * @param mixed $value
     * @param mixed $answer
     * @return bool
     */
    private function multiselectHolds($op, $value, $answer): bool
    {
        $picked = $this->isList($answer) ? array_values(array_filter($answer, 'is_string')) : [];
        if ($op === 'contains') {
            return is_string($value) && in_array($value, $picked, true);
        }
        if ($op === 'any_of' && $this->isList($value)) {
            foreach ($picked as $choice) {
                if (in_array($choice, $value, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A number rule: equals / not_equals numerically, gt / lt only for a plain number.
     *
     * @param mixed $op
     * @param mixed $value
     * @param mixed $answer
     * @return bool
     */
    private function numberHolds($op, $value, $answer): bool
    {
        $number = $this->asNumber($answer);
        $target = $this->asNumber($value);
        $same = $number !== null && $target !== null && $number === $target;
        if ($op === 'equals') {
            return $same;
        }
        if ($op === 'not_equals') {
            return !$same;
        }
        if ($number === null || $target === null) {
            return false;
        }
        if ($op === 'gt') {
            return $number > $target;
        }

        return $op === 'lt' && $number < $target;
    }

    /**
     * One node of a group: a nested group, or a rule.
     *
     * @param mixed $node
     * @param callable $lookup
     * @return bool
     */
    private function nodeHolds($node, callable $lookup): bool
    {
        if ($this->isGroup($node)) {
            return $this->groupHolds($node, $lookup);
        }
        // A null, a scalar or a rule without a usable field (a hand-edited row) decides nothing.
        if (!is_array($node) || !isset($node['field']) || !is_string($node['field'])) {
            return false;
        }
        $controller = $lookup($node['field']);
        if (!is_array($controller)) {
            return false;
        }

        return $this->ruleHolds(
            $node,
            isset($controller['type']) ? (string) $controller['type'] : '',
            array_key_exists('value', $controller) ? $controller['value'] : null
        );
    }

    /**
     * A stored group: an object whose `rules` is a list.
     *
     * @param mixed $node
     * @return bool
     */
    private function isGroup($node): bool
    {
        return is_array($node) && array_key_exists('rules', $node) && $this->isList($node['rules']);
    }

    /**
     * Array.isArray() for a json_decode()d value: a PHP array keyed 0..n-1.
     *
     * @param mixed $value
     * @return bool
     */
    private function isList($value): bool
    {
        return is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1));
    }

    /**
     * Whether an answer is empty (form-conditions.ts isEmptyAnswer()).
     *
     * @param mixed $value
     * @return bool
     */
    private function isEmptyAnswer($value): bool
    {
        return $value === null
            || (is_string($value) && $this->jsTrim($value) === '')
            || $value === [];
    }

    /**
     * A number, or null (form-conditions.ts asNumber()).
     *
     * A JSON number, or a string that is a plain number once trimmed. A boolean is not a number.
     *
     * @param mixed $value
     * @return float|null
     */
    private function asNumber($value): ?float
    {
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $text = $this->jsTrim($value);

        return preg_match(self::NUMBER_PATTERN, $text) === 1 ? (float) $text : null;
    }

    /**
     * JavaScript's toLowerCase(): the full Unicode lower case (Magento requires ext-mbstring).
     *
     * @param string $text
     * @return string
     */
    private function lower(string $text): string
    {
        return mb_strtolower($text, 'UTF-8');
    }
}
