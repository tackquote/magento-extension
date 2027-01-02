/**
 * Unit test for view/frontend/web/js/cart-seed.js. Plain Node, no dependencies:
 *
 *   node Test/Js/cart-seed.test.js
 *
 * Exits non-zero on the first failed assertion.
 *
 * Mutations, each fails here:
 *   C1 cart-seed.js into(): drop `if (row.cartQty !== qty)` and its `- (row.cartQty || 0)`.
 *   C2 into(): drop `row.cartQty = qty`, or the sum per SKU.
 *   C3 quote-app.js readList(): drop `cartQty`, or call mergeRows() for the cart again.
 */
'use strict';

var assert = require('assert'),
    path = require('path'),
    cartSeed = require(path.join(__dirname, '..', '..', 'view', 'frontend', 'web', 'js', 'cart-seed.js')),
    tests = [];

function test(name, fn) {
    tests.push([name, fn]);
}

function item(extra) {
    return Object.assign({
        product_type: 'simple',
        product_sku: 'S-1',
        product_name: 'Bolt',
        qty: 2,
        options: []
    }, extra);
}

test('a simple item becomes a row with its sku and quantity', function () {
    var out = cartSeed([item()], 50);

    assert.deepStrictEqual(out.lines, [{sku: 'S-1', name: 'Bolt', qty: 2, superAttribute: {}}]);
    assert.deepStrictEqual(out.skipped, []);
});

test('a configurable item keeps its (child) sku even with options listed', function () {
    var out = cartSeed([item({product_type: 'configurable', product_sku: 'TEE-S-BLUE',
        options: [{label: 'Size', value: 'S'}]})], 50);

    assert.strictEqual(out.lines.length, 1);
    assert.strictEqual(out.lines[0].sku, 'TEE-S-BLUE');
});

test('a configurable item is named with what was chosen, as the grid names it', function () {
    var out = cartSeed([item({product_type: 'configurable', product_name: 'Pant 3/4&quot; &amp; more', options: [
        {label: 'Size', value: 'XS', option_id: 144, option_value: '166'},
        {label: 'Color', value: 'Black', option_id: 93, option_value: '49'},
        {label: 'Engraving', value: 'AB', option_id: 7}
    ]}), item({product_name: 'A &amp;lt; B'})], 50);

    assert.deepStrictEqual(out.lines.map(function (line) {
        return line.name;
    }), ['Pant 3/4" & more (XS / Black)', 'A &lt; B']);
});

test('bundle and gift card items are skipped and named', function () {
    var out = cartSeed([
        item({product_type: 'bundle', product_sku: 'KIT-a-b', product_name: 'Kit'}),
        item({product_type: 'giftcard', product_sku: 'GC', product_name: 'Card'})
    ], 50);

    assert.deepStrictEqual(out.lines, []);
    assert.deepStrictEqual(out.skipped, ['Kit', 'Card']);
});

test('a simple item with custom options is skipped and named', function () {
    var out = cartSeed([item({options: [{label: 'Engraving', value: 'AB'}], product_name: 'Ring'})], 50);

    assert.deepStrictEqual(out.lines, []);
    assert.deepStrictEqual(out.skipped, ['Ring']);
});

test('a quantity below one or unreadable becomes 1; fractions are floored', function () {
    var out = cartSeed([
        item({qty: 0}),
        item({product_sku: 'S-2', qty: 'x'}),
        item({product_sku: 'S-3', qty: 3.7})
    ], 50);

    assert.deepStrictEqual(out.lines.map(function (l) { return l.qty; }), [1, 1, 3]);
});

test('rows beyond the free space are skipped and named, not silently cut', function () {
    var out = cartSeed([item(), item({product_sku: 'S-2', product_name: 'Nut'})], 1);

    assert.strictEqual(out.lines.length, 1);
    assert.deepStrictEqual(out.skipped, ['Nut']);
});

/** One press of the cart page's button, with the list stored and read again as quote-app.js does. */
function press(list, items) {
    var left = cartSeed.into(list, cartSeed(items, 50).lines, 3);

    return {left: left, list: JSON.parse(JSON.stringify(list)), qty: list.map(function (row) {
        return row.sku + ' ' + row.qty;
    })};
}

test('pressing the button again gives the same list', function () {
    var cart = [item(), item({product_sku: 'S-2', qty: 1})],
        once = press([], cart),
        twice = press(once.list, cart);

    assert.deepStrictEqual(once.qty, ['S-1 2', 'S-2 1']);
    assert.deepStrictEqual(twice.qty, once.qty);
    assert.deepStrictEqual(press(twice.list, cart).list, once.list);
});

test('a changed cart gives the new quantities, and what the shopper added himself stays', function () {
    var list = press([{sku: 'S-1', name: 'Bolt', qty: 3, superAttribute: {}}], [item()]).list;

    assert.strictEqual(list[0].qty, 5);
    list = press(list, [item({qty: 6})]).list;
    assert.strictEqual(list[0].qty, 9);
    list = press(list, [item({qty: 1})]).list;
    assert.strictEqual(list[0].qty, 4);

    // Changed on the list: kept while the cart is the same, and never below the cart's new number.
    list = press([], [item({qty: 4})]).list;
    list[0].qty = 1;
    assert.deepStrictEqual(press(list, [item({qty: 4})]).qty, ['S-1 1']);
    assert.deepStrictEqual(press(list, [item({qty: 2})]).qty, ['S-1 2']);
});

test('one product on two cart lines is one row, also the second time', function () {
    var cart = [item(), item({qty: 5})],
        once = press([], cart);

    assert.deepStrictEqual(once.qty, ['S-1 7']);
    assert.deepStrictEqual(press(once.list, cart).qty, ['S-1 7']);
});

test('a product removed from the list comes back, one that left the cart stays', function () {
    var list = press([], [item(), item({product_sku: 'S-2'})]).list;

    assert.deepStrictEqual(press(list.slice(1), [item()]).qty, ['S-2 2', 'S-1 2']);
});

test('a full list names what has no room, and a parent with chosen options is another row', function () {
    var list = [
        {sku: 'S-1', qty: 1, superAttribute: {144: '166'}},
        {sku: 'S-8', qty: 1, superAttribute: {}}
    ], out = press(list, [item(), item({product_sku: 'S-9', product_name: 'Nut'})]);

    assert.deepStrictEqual(out.qty, ['S-1 1', 'S-8 1', 'S-1 2']);
    assert.deepStrictEqual(out.left, ['Nut']);
});

test('the quote list keeps the number and the button uses it', function () {
    var app = require('fs').readFileSync(path.join(__dirname,
            '../../view/frontend/web/js/quote-app.js'), 'utf8'),
        handler = app.slice(app.indexOf("'[data-role=\"tackquote-cart-seed\"]'")).split('openDrawer();')[0];

    assert.ok(/\n\s+cartQty: Math\.max\(0, parseInt\(row\.cartQty, 10\) \|\| 0\)/.test(app));
    assert.ok(/left = cartSeed\.into\(list, seeded\.lines, MAX_ITEMS\)/.test(handler));
    assert.ok(/writeList\(list\);\s+renderList\(\);/.test(handler));
    assert.ok(handler.indexOf('mergeRows') === -1);
});

test('garbage input yields nothing', function () {
    assert.deepStrictEqual(cartSeed(null, 50), {lines: [], skipped: []});
    assert.deepStrictEqual(cartSeed([null, 7, item({product_sku: ''})], 50).lines, []);
});

tests.forEach(function (t) {
    t[1]();
    process.stdout.write('ok - ' + t[0] + '\n');
});
process.stdout.write(tests.length + ' passed\n');
