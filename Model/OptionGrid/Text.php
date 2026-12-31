<?php
/**
 * The grid's text in the shopper's language, by the shared grid script's keys.
 *
 * Sent with the grid, so no other page carries it. `{name}` is filled in by the script.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

class Text
{
    /**
     * Every sentence the grid can show.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        return array_map('strval', [
            'tackquote.widget.grid_add_all' => __('Add all to cart'),
            'tackquote.widget.grid_added' => __('Added to your cart: {options}.'),
            'tackquote.widget.grid_adding' => __('Adding'),
            'tackquote.widget.grid_ask_price' => __('Request a quote to get your price.'),
            'tackquote.widget.grid_backorder' => __('Back order'),
            'tackquote.widget.grid_box_name' => __('{option}, quantity'),
            'tackquote.widget.grid_breaks_axes' => __('Price breaks count per {row} and {column}.'),
            'tackquote.widget.grid_breaks_each' => __('Price breaks count for each option on its own.'),
            'tackquote.widget.grid_breaks_together' => __('All options count together toward a price break.'),
            'tackquote.widget.grid_cart_unsure' =>
                __('We could not confirm your cart. Check it before you add these again.'),
            'tackquote.widget.grid_clear' => __('Clear'),
            'tackquote.widget.grid_cleared' => __('All quantities cleared.'),
            'tackquote.widget.grid_empty' => __('No quantities yet'),
            'tackquote.widget.grid_estimated' => __('Estimated total'),
            'tackquote.widget.grid_find' => __('Find an option'),
            'tackquote.widget.grid_intro_between' => __('Order between {min} and {max} in total, in any mix.'),
            'tackquote.widget.grid_intro_max' => __('Order {max} at most in total, in any mix.'),
            'tackquote.widget.grid_intro_min' => __('Order at least {min} in total, in any mix.'),
            'tackquote.widget.grid_intro_quote_price' => __('Prices are quote prices for one unit.'),
            'tackquote.widget.grid_intro_store_price' => __('The price of one unit is shown.'),
            'tackquote.widget.grid_intro_your_price' => __('Your price is shown for one unit.'),
            'tackquote.widget.grid_left' => __('{count} left'),
            'tackquote.widget.grid_low_stock' => __('Low stock'),
            'tackquote.widget.grid_more' => __('Show more'),
            'tackquote.widget.grid_more_to_check' => __('{count} more to check.'),
            'tackquote.widget.grid_not_accepted' => __('The store did not accept: {refused}.'),
            'tackquote.widget.grid_not_made' => __('Not made'),
            'tackquote.widget.grid_nothing_added' => __('Nothing was added yet. {reason}'),
            'tackquote.widget.grid_options_many' => __('{count} options'),
            'tackquote.widget.grid_options_one' => __('{count} option'),
            'tackquote.widget.grid_paste_ignored' =>
                __('Left out: {count}. These were not whole numbers, or were outside the grid.'),
            'tackquote.widget.grid_pasted' => __('Quantities pasted: {count}.'),
            'tackquote.widget.grid_preorder' => __('Pre-order'),
            'tackquote.widget.grid_price_failed' => __('Prices could not be updated. Please try again.'),
            'tackquote.widget.grid_problem_gone' => __('This option is no longer available.'),
            'tackquote.widget.grid_problem_max' => __('Order {limit} at most.'),
            'tackquote.widget.grid_problem_max_total' =>
                __('Order {limit} at most in total across all options. You have {count}.'),
            'tackquote.widget.grid_problem_min' => __('Order at least {limit}.'),
            'tackquote.widget.grid_problem_min_total' =>
                __('Order at least {limit} in total across all options. You have {count}.'),
            'tackquote.widget.grid_problem_multiple' => __('Order in multiples of {limit}.'),
            'tackquote.widget.grid_problem_only_left' => __('Only {limit} left.'),
            'tackquote.widget.grid_problem_pack' => __('Sold in packs of {limit}.'),
            'tackquote.widget.grid_problem_quote_only' => __('This option can be quoted, but not added to the cart.'),
            'tackquote.widget.grid_problem_stock' => __('Not enough in stock for this quantity.'),
            'tackquote.widget.grid_problem_store_refused' => __('The store did not accept this quantity.'),
            'tackquote.widget.grid_quote' => __('Request a quote'),
            'tackquote.widget.grid_quote_total' => __('Quote total'),
            'tackquote.widget.grid_quoted' => __('Added to your quote: {options}.'),
            'tackquote.widget.grid_refused_all' => __('The store did not accept: {refused}. Nothing was added.'),
            'tackquote.widget.grid_remove' => __('Remove'),
            'tackquote.widget.grid_row_total' => __('Units and total'),
            'tackquote.widget.grid_sign_in' => __('Sign in to see your price, or request a quote.'),
            'tackquote.widget.grid_sold_out' => __('Sold out'),
            'tackquote.widget.grid_still_quote' => __('You can still request a quote.'),
            'tackquote.widget.grid_title' => __('Order by {row} and {column}'),
            'tackquote.widget.grid_title_list' => __('Order several at once'),
            'tackquote.widget.grid_total_includes' => __('including {options} to check'),
            'tackquote.widget.grid_type_first' => __('Type a quantity in at least one box first.'),
            'tackquote.widget.grid_undo' => __('Undo'),
            'tackquote.widget.grid_units' => __('Units'),
            'tackquote.widget.grid_units_many' => __('{count} units'),
            'tackquote.widget.grid_units_one' => __('{count} unit'),
            'tackquote.widget.grid_unpriced' => __('Some options have no price yet. Request a quote to get one.'),
            'tackquote.widget.grid_use' => __('Use {count}'),
            'tackquote.widget.grid_view_cart' => __('View cart'),
            'tackquote.widget.price_on_request' => __('Price on request'),
            'tackquote.widget.view_quote_cart' => __('View quote cart'),
        ]);
    }
}
