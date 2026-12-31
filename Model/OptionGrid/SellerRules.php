<?php
/**
 * The seller's quantity rules on typed boxes, read from a grid layout.
 *
 * For a visitor: the layout already holds each option's smallest quantity, step and largest, and
 * the product's totals, so nothing is asked of TackQuote for each key press. The codes are the
 * ones TackQuote answers for a signed-in buyer; the grid has a sentence for each.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

class SellerRules
{
    /** A step may be a fraction (0.1), so whole multiples are compared with this much room. */
    private const ROOM = 0.0001;

    /**
     * What is wrong with the typed boxes. The seller's rules stop a quote request too.
     *
     * @param array $grid The `grid` of a layout.
     * @param array<int,int> $lines Child id => units.
     * @return array
     */
    public function problems(array $grid, array $lines): array
    {
        $problems = [];
        $units = 0;
        foreach ($grid['cells'] as $cell) {
            $id = (int) ($cell['id'] ?? 0);
            if (!isset($lines[$id])) {
                continue;
            }
            $units += $lines[$id];
            $problem = $this->box($cell, $lines[$id]);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }
        $min = (float) ($grid['minTotal'] ?? 0);
        $max = (float) ($grid['maxTotal'] ?? 0);
        if ($units > 0 && $units < $min) {
            $problems[] = $this->say(null, 'MIN_PARENT_QTY', ['limit' => $min, 'actual' => $units]);
        }
        if ($max > 0 && $units > $max) {
            $problems[] = $this->say(null, 'MAX_PARENT_QTY', ['limit' => $max, 'actual' => $units]);
        }

        return $problems;
    }

    /**
     * What is wrong with one box, or null.
     *
     * @param array $cell
     * @param int $quantity
     * @return array|null
     */
    private function box(array $cell, int $quantity): ?array
    {
        $min = (float) ($cell['min'] ?? 1);
        $step = (float) ($cell['step'] ?? 1) > 0 ? (float) ($cell['step'] ?? 1) : 1.0;
        $max = isset($cell['max']) ? (float) $cell['max'] : null;
        $times = $quantity / $step;
        if ($quantity < $min) {
            [$code, $limit] = ['MIN_ORDER_QTY', $min];
        } elseif ($max !== null && $quantity > $max) {
            [$code, $limit] = ['MAX_ORDER_QTY', $max];
        } elseif (abs($times - round($times)) > self::ROOM) {
            [$code, $limit] = ['ORDER_MULTIPLE', $step];
        } else {
            return null;
        }

        // The nearest quantity the rule takes, when there is a whole one.
        $use = max($min, ceil($times - self::ROOM) * $step);
        if ($max !== null) {
            $use = min($use, floor($max / $step + self::ROOM) * $step);
        }
        $fits = $use >= $min && abs($use - round($use)) < self::ROOM;

        return $this->say(
            (string) $cell['id'],
            $code,
            ['limit' => $limit] + ($fits ? ['use' => (int) round($use)] : [])
        );
    }

    /**
     * One problem in the shape the grid reads. The sentence is the grid's own.
     *
     * @param string|null $id Null for the product as a whole.
     * @param string $code
     * @param array $more
     * @return array
     */
    private function say(?string $id, string $code, array $more): array
    {
        return [
            'id' => $id,
            'code' => $code,
            'message' => (string) __('The store did not accept this quantity.'),
            'blocks' => 'all',
        ] + $more;
    }
}
