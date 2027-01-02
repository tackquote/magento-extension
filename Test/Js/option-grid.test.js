/**
 * Unit test for view/frontend/web/js/option-grid.js. Plain Node, no dependencies:
 *
 *   node Test/Js/option-grid.test.js
 *
 * Exits non-zero on the first failed assertion.
 */
'use strict';

var assert = require('assert'),
    crypto = require('crypto'),
    fs = require('fs'),
    path = require('path'),
    JS = path.join(__dirname, '..', '..', 'view', 'frontend', 'web', 'js'),
    // The file every TackQuote storefront ships. Change it in tack's packages/widget, copy it
    // here, and change this line with it.
    SHARED = 'f48e556fd5da493c888830579825a0fd0bdd10774066ccad7d07488d03093517',
    factory = require(path.join(JS, 'option-grid.js')),
    tests = [];

function test(name, fn) {
    tests.push([name, fn]);
}

/** A page: `answer` is what fetch gives, `list` whether a quote list is on it. */
function page(options) {
    var p = Object.assign({
            answer: {status: 200, body: {}},
            list: true,
            fetches: [],
            offered: [],
            removed: 0,
            mounted: null,
            near: null,
            pageColor: 'rgb(255, 255, 255)',
            set: {}
        }, options),
        jquery = function () {
            return {
                trigger: function (name, args) {
                    if (name === 'tackquote:list-add') {
                        p.offered.push(args[0]);
                        args[0].taken = p.list;
                    }
                }
            };
        };

    global.document = {cookie: 'x=1; form_key=k%20y', querySelector: function () { return null; }};
    global.window = {
        URLSearchParams: URLSearchParams,
        setTimeout: function (fn) { setImmediate(fn); },
        getComputedStyle: function () { return {backgroundColor: p.pageColor, color: 'rgb(0, 0, 0)', getPropertyValue: function () { return ''; }}; },
        fetch: function (url, init) {
            p.fetches.push([url, init]);
            if (p.answer === null) {
                return Promise.reject(new Error('offline'));
            }

            return Promise.resolve({
                ok: p.answer.status < 400,
                redirected: !!p.answer.redirected,
                json: function () {
                    return p.answer.body === undefined ?
                        Promise.reject(new Error('not JSON')) : Promise.resolve(p.answer.body);
                }
            });
        },
        TackQuoteOptionGrid: {mount: function (host, given) { p.mounted = given; }},
        IntersectionObserver: function (seen) {
            p.near = seen;
            this.observe = function () {};
            this.disconnect = function () {};
        }
    };
    p.element = {
        parentElement: null,
        style: {setProperty: function (name, value) { p.set[name] = value; }},
        remove: function () { p.removed += 1; }
    };
    p.start = factory(jquery, function () {}, {invalidate: function () {}, reload: function () {}}, {
        formatPrice: function (value, format) { return format + value; }
    });

    return p;
}

function settle() {
    return new Promise(function (resolve) { setTimeout(resolve, 20); });
}

test('the shared grid file is the one every storefront ships', function () {
    var bytes = fs.readFileSync(path.join(JS, 'shared', 'option-grid.js'));

    assert.strictEqual(crypto.createHash('sha256').update(bytes).digest('hex'), SHARED);
});

test('a request carries the form key of the cookie and stays on the store', async function () {
    var p = page(), init;

    await p.start.parts.post('/check', {lines: '[]'});
    init = p.fetches[0][1];
    assert.strictEqual(init.method, 'POST');
    assert.strictEqual(init.credentials, 'same-origin');
    assert.strictEqual(init.body.get('form_key'), 'k y');
    assert.strictEqual(init.body.get('lines'), '[]');
});

test('a redirect is a refused form key, a page of HTML is not an answer', async function () {
    var refused = page({answer: {status: 200, redirected: true, body: {}}}),
        html;

    assert.deepStrictEqual(await refused.start.parts.post('/x', {}).catch(function (e) { return e; }),
        {code: 'form_key'});
    html = page({answer: {status: 200, body: undefined}});
    assert.strictEqual(await html.start.parts.post('/x', {}).catch(function (e) { return e; }), null);
});

async function add(answer) {
    var p = page({answer: answer}),
        out = {changed: 0},
        cart = p.start.parts.cartOf({productId: '9', addUrl: '/add', checkUrl: '/check'}, p.start.parts.post,
            function () { out.changed += 1; });

    out.got = await cart.add([{id: '11', quantity: 2}]);

    return out;
}

test('an add reloads the cart only when something went in', async function () {
    var out = await add({status: 200, body: {added: ['11'], refused: [], reasons: {}}});

    assert.strictEqual(out.changed, 1);
    assert.strictEqual(out.got.unsure, false);
    assert.strictEqual((await add({status: 200, body: {added: [], refused: ['11'], reasons: {}}})).changed, 0);
});

test('an add the store refused outright names every line and is certain', async function () {
    var out = await add({status: 429, body: {code: 'rate_limited'}});

    assert.deepStrictEqual(out.got.refused, ['11']);
    assert.strictEqual(out.got.unsure, false);
    assert.strictEqual(out.changed, 0);
});

test('an add without an answer is unsure, never reported as added', async function () {
    var out = await add(null);

    assert.deepStrictEqual(out.got.added, []);
    assert.strictEqual(out.got.unsure, true);
    assert.strictEqual(out.changed, 1, 'only the cart can tell');
});

test('the quote list gets every option by its own SKU', function () {
    var p = page();

    p.start.parts.quote([{cell: {sku: 'S-RED', name: 'Hoodie (S / Red)'}, quantity: 3}]);
    assert.deepStrictEqual(p.offered[0].rows,
        [{sku: 'S-RED', name: 'Hoodie (S / Red)', qty: 3, superAttribute: {}}]);
});

test('without a quote list the grid is told, so it keeps what was typed', function () {
    var p = page({list: false});

    assert.throws(function () {
        p.start.parts.quote([{cell: {sku: 'A', name: 'A'}, quantity: 1}]);
    });
});

test('text fills its places and leaves unknown ones', function () {
    var t = page().start.parts.translator({a: 'Up to {max} of {name}'});

    assert.strictEqual(t('a', {max: 0, name: null}), 'Up to 0 of {name}');
    assert.strictEqual(t('missing'), '');
});

test('colors are readable whatever the theme gives', function () {
    var palette = page().start.parts.palette,
        white = [255, 255, 255, 1],
        black = [0, 0, 0, 1],
        pale = [230, 230, 230, 1],
        blue = [0, 60, 160, 1],
        messages = {good: [27, 110, 60, 1], bad: [179, 38, 30, 1], warn: [138, 75, 0, 1], line: null};

    assert.deepStrictEqual(palette({page: white, text: black, fill: blue, words: white}),
        Object.assign({page: white, text: black, accent: blue, onAccent: white, dark: false}, messages));
    assert.deepStrictEqual(palette({page: white, text: pale, fill: pale, words: white}),
        Object.assign({page: white, text: black, accent: black, onAccent: white, dark: false}, messages));
    assert.strictEqual(palette({page: black, text: null, fill: null, words: null}).dark, true);
});

test('green, red and amber are used only where they can be read', function () {
    var palette = page().start.parts.palette;

    // WCAG 2 contrast, worked out here on its own.
    const light = (c) => {
        const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
        return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
    };
    const on = (gray) => {
        const p = palette({ page: [gray, gray, gray, 1], text: null, fill: null, words: null });
        return [p.good, p.bad, p.warn].map((c) => c.slice(0, 3));
    };
    for (let gray = 0; gray <= 255; gray++) {
        for (const c of on(gray)) {
            const pair = [light(c), light([gray, gray, gray])];
            const ratio = Math.max(...pair) / Math.min(...pair);
            assert.ok(ratio >= 4.5, `${c} on gray ${gray} is ${ratio.toFixed(2)}:1`);
        }
    }

    // On a white and on a black page they are the shared grid's own.
    const sheet = fs.readFileSync(path.join(JS, 'shared', 'option-grid.js'), 'utf8');
    ['good', 'bad', 'warn'].forEach((name, i) => {
        const own = [...sheet.matchAll(new RegExp(`var\\(--tq-${name},#(\\w{6})\\)`, 'g'))].map((m) =>
            m[1].match(/../g).map((hex) => parseInt(hex, 16))
        );
        assert.deepStrictEqual(own, [on(255)[i], on(0)[i]], name);
    });
});

test("the boxes' lines can be seen on a mid-gray page and are today's anywhere else", function () {
    const dress = page().start.parts.dress;

    // WCAG 2 contrast, worked out here on its own.
    const light = (c) => {
        const [r, g, b] = c.map((n) => (n / 255 <= 0.04045 ? n / 255 / 12.92 : ((n / 255 + 0.055) / 1.055) ** 2.4));
        return 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05;
    };
    const ratio = (a, b) => Math.max(light(a), light(b)) / Math.min(light(a), light(b));
    const rgb = (c) => `rgb(${c.join(', ')})`;
    // What the page's script puts on the grid for the boxes; `own` is a theme's.
    const line = (page, text, own = '') => {
        const set = {};
        window.getComputedStyle = () => ({ backgroundColor: rgb(page), color: rgb(text), getPropertyValue: () => own });
        dress({ parentElement: null, style: { setProperty: (name, value) => (set[name] = value) } });
        assert.ok(set['--tq-bg'], 'the page was read');
        return set['--tq-input-border'];
    };
    // The shared grid's own line on that page: gray at 40%.
    const sheet = fs.readFileSync(path.join(JS, 'shared', 'option-grid.js'), 'utf8');
    assert.ok(sheet.includes("'var(--tq-input-border,rgba(127,127,127,.4))'"), 'the line this test is about');
    const today = (page) => ratio(page.map((n) => Math.round(127 * 0.4 + n * 0.6)), page);
    const check = (page, text) => {
        const now = line(page, text);
        if (today(page) >= 1.3) assert.strictEqual(now, undefined, `${page} keeps today's line`);
        else assert.ok(now && ratio(now.match(/\d+/g).map(Number), page) >= 3, `${now} on ${page}`);
    };
    for (let gray = 0; gray <= 255; gray++) for (const text of [0, 51, 255]) check([gray, gray, gray], [text, text, text]);
    for (let n = 0; n < 216; n++) check([n % 6, Math.floor(n / 6) % 6, Math.floor(n / 36)].map((c) => c * 51), [34, 34, 34]);

    // White, light and dark pages are not touched; mid-gray ones are.
    for (const gray of [0, 17, 34, 51, 68, 204, 221, 238, 245, 255])
        assert.strictEqual(line([gray, gray, gray], [0, 0, 0]), undefined, `gray ${gray}`);
    for (const gray of [96, 112, 128, 136, 153, 170]) assert.ok(line([gray, gray, gray], [0, 0, 0]), `gray ${gray}`);
    // A theme's own line stays.
    assert.strictEqual(line([128, 128, 128], [0, 0, 0], ' #123456'), undefined);
});

test('the message colors reach the grid', async function () {
    var p = page({pageColor: 'rgb(136, 136, 136)', answer: {status: 200, body: {status: 'ok', grid: {name: 'Hoodie'}, text: {}, cart: true}}});

    p.start({productId: '9', gridUrl: '/show'}, p.element);
    p.near([{isIntersecting: true}]);
    await settle();
    ['--tq-good', '--tq-bad', '--tq-warn'].forEach(function (name) {
        assert.strictEqual(p.set[name], 'rgb(0, 0, 0)', name);
    });
});

test('nothing is asked before the grid is near, and the page is left alone without one', async function () {
    var p = page({answer: {status: 200, body: {status: 'none'}}});

    p.start({productId: '9', gridUrl: '/show'}, p.element);
    p.near([{isIntersecting: false}]);
    assert.strictEqual(p.fetches.length, 0);
    p.near([{isIntersecting: true}]);
    await settle();
    assert.strictEqual(p.fetches.length, 1);
    assert.strictEqual(p.mounted, null);
    assert.strictEqual(p.removed, 1);
});

test('a drawn grid has the money, cart switch and prices of the store', async function () {
    var p = page({answer: {status: 200, body: {
        status: 'ok', grid: {name: 'Hoodie'}, text: {}, cart: false, priceFormat: '$'
    }}});

    p.start({productId: '9', gridUrl: '/show', checkUrl: '/check'}, p.element);
    p.near([{isIntersecting: true}]);
    await settle();
    assert.strictEqual(p.removed, 0);
    assert.strictEqual(p.mounted.money(5), '$5');
    assert.strictEqual(p.mounted.canCart(), false, 'a quote-only product');
    await p.mounted.price([{id: '11', quantity: 1}]);
    assert.strictEqual(p.fetches[1][0], '/check');
    assert.strictEqual(p.fetches[1][1].body.get('lines'), '[{"id":"11","quantity":1}]');
});

test('the page gives the shared grid everything it calls', async function () {
    var shared = fs.readFileSync(path.join(JS, 'shared', 'option-grid.js'), 'utf8'),
        called = Array.from(shared.matchAll(/\bctx\.(\w+)\(/g), function (m) { return m[1]; }),
        p = page({answer: {status: 200, body: {status: 'ok', grid: {name: 'Hoodie'}, text: {}, cart: true}}});

    assert.ok(called.includes('canCart') && called.includes('themeButton'), 'the names were read');
    p.start({productId: '9', gridUrl: '/show'}, p.element);
    p.near([{isIntersecting: true}]);
    await settle();
    // `swatchOf` may be left out; the shared grid asks first.
    assert.deepStrictEqual(called.concat('openQuote').filter(function (name) {
        return typeof p.mounted[name] !== 'function';
    }), ['swatchOf']);
});

(async function () {
    var i;

    for (i = 0; i < tests.length; i += 1) {
        try {
            await tests[i][1]();
            console.log('ok - ' + tests[i][0]);
        } catch (error) {
            console.error('not ok - ' + tests[i][0]);
            console.error(error);
            process.exit(1);
        }
    }
    console.log(tests.length + ' tests passed');
}());
