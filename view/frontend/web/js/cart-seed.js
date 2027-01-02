/**
 * Turns the Magento cart, as the browser already holds it, into quote-list rows.
 *
 * Input: the `cart` customer-data section's `items` (Magento_Checkout/js/... reads the same
 * section for the minicart). Each item is built server-side by
 * Magento\Checkout\CustomerData\AbstractItem::getItemData(): `product_type` merged with
 * DefaultItem::doGetItemData() (`item_id`, `product_sku`, `product_name`, `qty`, `options`, ...).
 * Field names read from Magento 2.4-develop source, 2026-10-11.
 *
 * Output: `{lines: [{sku, name, qty, superAttribute}], skipped: [name, ...]}`. Only a SKU and a
 * quantity matter: the submit controller re-resolves name and price server-side, exactly as for
 * a row added on a product page. Nothing here touches the Magento cart; the list and the cart
 * stay separate.
 *
 * `cartSeed.into()` puts those lines into the quote list. Each row remembers how many of it came
 * from the cart (`cartQty`), so pressing the button again adds only what the cart has more, or
 * takes off what it has less. A product that left the cart stays on the list.
 *
 * WHAT IS SKIPPED, and named back to the shopper rather than dropped quietly:
 *   - bundle and gift-card items: their cart SKU is assembled from the chosen options
 *     ("SKU-opt1-opt2", Magento\Catalog\Model\Product\Type\AbstractType::getSku()), which no
 *     product carries, so it cannot be re-resolved;
 *   - a simple, virtual or downloadable item WITH custom options: same reason (the options are
 *     appended to its SKU), and the quote could not say which options were chosen.
 * A configurable item is kept: its cart SKU is the chosen child's SKU, which the server resolves
 * directly. Its name gets what was chosen behind it, as in the size and color grid: "Tee (XS /
 * Black)". Those entries of `options` have an `option_value` (Configurable::
 * getSelectedAttributesInfo()); custom options do not. UNVERIFIED on a store with a configurable
 * that ALSO has custom options; the server then fails to resolve the SKU and leaves that line out.
 *
 * No dependencies, and written so it runs under RequireJS on the storefront and under plain
 * Node for its unit test (Test/Js/cart-seed.test.js).
 *
 * @package TackQuote_Quotes
 */
(function (factory) {
    'use strict';

    if (typeof define === 'function' && define.amd) {
        define([], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    }
}(function () {
    'use strict';

    var KEEP_TYPES = ['simple', 'virtual', 'downloadable', 'configurable'],
        MAX_QTY = 1000000;

    /**
     * @param {*} value
     * @return {Boolean}
     */
    function hasOptions(value) {
        return Array.isArray(value) && value.length > 0;
    }

    /**
     * The name as text: Magento escapes it for HTML (Escaper::escapeHtml()), and the list does not
     * write HTML.
     *
     * @param {String} name
     * @return {String}
     */
    function plain(name) {
        var signs = {'&lt;': '<', '&gt;': '>', '&quot;': '"', '&#039;': '\'', '&amp;': '&'};

        return name.replace(/&(?:lt|gt|quot|amp|#039);/g, function (sign) {
            return signs[sign];
        });
    }

    /**
     * What was chosen on a configurable item, as the size and color grid writes it.
     *
     * @param {*} options
     * @return {String} " (XS / Black)" or ''.
     */
    function chosen(options) {
        var values = (Array.isArray(options) ? options : []).filter(function (option) {
            return option && option.option_value !== undefined && typeof option.value === 'string' &&
                option.value !== '';
        }).map(function (option) {
            return option.value;
        });

        return values.length ? ' (' + values.join(' / ') + ')' : '';
    }

    /**
     * @param {Array} items The `cart` section's `items`.
     * @param {Number} maxLines Rows the quote list can still take.
     * @return {{lines: Array, skipped: Array}}
     */
    function cartSeed(items, maxLines) {
        var lines = [],
            skipped = [],
            limit = typeof maxLines === 'number' && maxLines >= 0 ? maxLines : 50;

        (Array.isArray(items) ? items : []).forEach(function (item) {
            var type, sku, name, qty;

            if (!item || typeof item !== 'object') {
                return;
            }

            type = String(item.product_type || '');
            sku = typeof item.product_sku === 'string' ? item.product_sku : '';
            name = typeof item.product_name === 'string' && item.product_name !== '' ?
                plain(item.product_name) : sku;
            qty = Math.floor(Number(item.qty));

            if (sku === '' || KEEP_TYPES.indexOf(type) === -1 ||
                (type !== 'configurable' && hasOptions(item.options))) {
                skipped.push(name || type);

                return;
            }

            if (!isFinite(qty) || qty < 1) {
                qty = 1;
            }

            if (lines.length >= limit) {
                skipped.push(name);

                return;
            }

            lines.push({
                sku: sku,
                name: name + (type === 'configurable' ? chosen(item.options) : ''),
                qty: Math.min(qty, MAX_QTY),
                superAttribute: {}
            });
        });

        return {lines: lines, skipped: skipped};
    }

    /**
     * Bring the quote list up to date with the cart.
     *
     * @param {Array} list The quote list; its rows are changed in place.
     * @param {Array} lines From cartSeed().
     * @param {Number} maxRows Rows the list can have.
     * @return {Array} Names of products left out because the list is full.
     */
    cartSeed.into = function (list, lines, maxRows) {
        var left = [],
            bySku = {};

        // The cart can have one SKU on several lines; the list has one row for it.
        lines.forEach(function (line) {
            var key = 'sku ' + line.sku;

            bySku[key] = bySku[key] || {line: line, qty: 0};
            bySku[key].qty += line.qty;
        });

        Object.keys(bySku).forEach(function (key) {
            var line = bySku[key].line,
                qty = bySku[key].qty,
                row = list.filter(function (one) {
                    return one.sku === line.sku && !Object.keys(one.superAttribute || {}).length;
                })[0];

            if (!row) {
                if (list.length >= maxRows) {
                    left.push(line.name);

                    return;
                }
                list.push({
                    sku: line.sku,
                    name: line.name,
                    qty: Math.min(qty, MAX_QTY),
                    superAttribute: {},
                    cartQty: qty
                });

                return;
            }
            if (row.cartQty !== qty) {
                // What the shopper put on the list besides the cart stays.
                row.qty = Math.min(Math.max(0, row.qty - (row.cartQty || 0)) + qty, MAX_QTY);
                row.cartQty = qty;
            }
        });

        return left;
    };

    return cartSeed;
}));
