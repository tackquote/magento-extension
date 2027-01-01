/**
 * The size and color grid on the product page.
 *
 * The grid itself is js/shared/option-grid.js, the file TackQuote's other storefronts use, byte
 * for byte, so do not edit it here. This one gives it the store's side: what to show
 * (Controller/Grid/Show.php), the Magento cart, the quote list and the theme's colors. Nothing is
 * asked before the shopper is about to see the grid; if anything is missing before it is drawn,
 * the page stays as it was.
 *
 * Native fetch() rather than jQuery.ajax, as in b2b-display.js: Magento_Customer/js/customer-data
 * reloads sections after jQuery POSTs it sees, and typing in the grid changes nothing. After an
 * add this file asks for the cart section itself.
 *
 * Runs under RequireJS on the storefront and under plain Node for Test/Js/option-grid.test.js.
 *
 * @package TackQuote_Quotes
 */
(function (factory) {
    'use strict';

    if (typeof define === 'function' && define.amd) {
        define([
            'jquery',
            'require',
            'Magento_Customer/js/customer-data',
            'Magento_Catalog/js/price-utils'
        ], factory);
    } else if (typeof module === 'object' && module.exports) {
        module.exports = factory;
    }
}(function ($, require, customerData, priceUtils) {
    'use strict';

    var SHARED = 'TackQuote_Quotes/js/shared/option-grid',
        NEAR = '400px',
        KEY_WAIT = 250,
        KEY_TRIES = 20,
        // The shared grid's message colors, on a light and on a dark page.
        MESSAGES = {
            good: [[27, 110, 60, 1], [143, 216, 168, 1]],
            bad: [[179, 38, 30, 1], [255, 180, 171, 1]],
            warn: [[138, 75, 0, 1], [255, 204, 128, 1]]
        },
        pixel = null;

    /* ------------------------------------------------------------------ asking the store */

    /**
     * The form_key cookie. The page is cached, so a key in its HTML would be another visitor's.
     *
     * @return {String}
     */
    function formKey() {
        var match = document.cookie.match(/(?:^|;\s*)form_key=([^;]*)/);

        return match ? decodeURIComponent(match[1]) : '';
    }

    /**
     * The form key; on a first visit Magento_PageCache's script may still be about to set it.
     *
     * @param {Number} [tries]
     * @return {Promise<String>}
     */
    function keyReady(tries) {
        var key = formKey(),
            left = tries === undefined ? KEY_TRIES : tries;

        if (key || left < 1) {
            return Promise.resolve(key);
        }

        return new Promise(function (resolve) {
            window.setTimeout(function () {
                resolve(keyReady(left - 1));
            }, KEY_WAIT);
        });
    }

    /**
     * POST to one of the grid's endpoints.
     *
     * Rejects with `{code}` when the store certainly did nothing, and with null when that cannot
     * be told. Magento answers a wrong form key with a redirect to a page, before the action runs
     * (Magento\Framework\App\Request\CsrfValidator).
     *
     * @param {String} url
     * @param {Object} data
     * @return {Promise<Object>}
     */
    function post(url, data) {
        return keyReady().then(function (key) {
            var body = new window.URLSearchParams();

            Object.keys(data).forEach(function (name) {
                body.append(name, String(data[name]));
            });
            body.append('form_key', key);

            return window.fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: body
            });
        }).then(function (response) {
            if (response.redirected) {
                return Promise.reject({code: 'form_key'});
            }

            return response.json().then(function (got) {
                return response.ok ? got : Promise.reject(got && got.code ? got : null);
            }, function () {
                return Promise.reject(null);
            });
        }, function () {
            return Promise.reject(null);
        });
    }

    /**
     * The Magento cart, as the grid uses it.
     *
     * @param {Object} config
     * @param {Function} ask `post`.
     * @param {Function} changed Called when the cart may have changed.
     * @return {Object} `{url, read, add}`
     */
    function cartOf(config, ask, changed) {
        return {
            url: config.cartUrl || '',

            read: function () {
                return ask(config.checkUrl, {'product_id': config.productId, lines: '[]'})
                    .then(function (got) {
                        return got && got.cart || null;
                    }, function () {
                        return null;
                    });
            },

            add: function (lines) {
                return ask(config.addUrl, {'product_id': config.productId, lines: JSON.stringify(lines)})
                    .then(function (got) {
                        if (got.added.length) {
                            changed();
                        }
                        got.unsure = false;

                        return got;
                    }, function (error) {
                        var none = {added: [], refused: [], reasons: {}, warnings: [], cart: null, unsure: true};

                        // The store said why it did not even try: nothing went in.
                        if (error && error.code) {
                            none.unsure = false;
                            none.refused = lines.map(function (line) {
                                return line.id;
                            });

                            return none;
                        }
                        // No answer: some may be in the cart. Only the cart can tell.
                        changed();

                        return none;
                    });
            }
        };
    }

    /* ------------------------------------------------------------------ text, quote list */

    /**
     * The grid's `t(key, params)` over the text the store sent.
     *
     * @param {Object} text Key to sentence with `{name}` places.
     * @return {Function}
     */
    function translator(text) {
        return function (key, params) {
            return String(text[key] || '').replace(/\{(\w+)\}/g, function (whole, name) {
                return params && params[name] !== undefined && params[name] !== null ?
                    String(params[name]) : whole;
            });
        };
    }

    /**
     * Quote-list rows for the grid's lines (quote-app.js). Each names the option by its own SKU;
     * the submit controller resolves name and price again.
     *
     * @param {Array} lines `[{cell, quantity}]`
     * @return {Array}
     */
    function quoteRows(lines) {
        return lines.map(function (line) {
            return {sku: line.cell.sku, name: line.cell.name, qty: line.quantity, superAttribute: {}};
        });
    }

    /**
     * Hand the lines to the quote list. Throws when no list took them, so the grid keeps what was
     * typed.
     *
     * @param {Array} lines
     */
    function quote(lines) {
        var offer = {rows: quoteRows(lines), taken: false};

        $(document).trigger('tackquote:list-add', [offer]);

        if (!offer.taken) {
            throw new Error('TackQuote: the quote list is not on this page.');
        }
    }

    /* ------------------------------------------------------------------ the theme's colors */

    /**
     * A CSS color as [r, g, b, alpha 0..1], or null. A canvas reads every notation the browser
     * does (hex, oklch, color-mix), which getComputedStyle may hand over as is.
     *
     * @param {String} value
     * @return {Array|null}
     */
    function color(value) {
        var m = /^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)(?:[\s,/]+([\d.]+))?\s*\)$/.exec(value || ''),
            canvas, d;

        if (m) {
            return [+m[1], +m[2], +m[3], m[4] === undefined ? 1 : +m[4]];
        }
        if (!value || !window.CSS || !window.CSS.supports('color', value)) {
            return null;
        }
        if (!pixel) {
            canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            pixel = canvas.getContext('2d', {willReadFrequently: true});
        }
        if (!pixel) {
            return null;
        }
        pixel.clearRect(0, 0, 1, 1);
        pixel.fillStyle = value;
        pixel.fillRect(0, 0, 1, 1);
        d = pixel.getImageData(0, 0, 1, 1).data;

        return [d[0], d[1], d[2], d[3] / 255];
    }

    /**
     * @param {Array} c
     * @return {Number}
     */
    function luminance(c) {
        var v = [c[0], c[1], c[2]].map(function (n) {
            var s = n / 255;

            return s <= 0.04045 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
        });

        return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2];
    }

    /**
     * WCAG contrast of two opaque colors; 0 when either cannot be told.
     *
     * @param {Array|null} a
     * @param {Array|null} b
     * @return {Number}
     */
    function contrast(a, b) {
        var x, y;

        if (!a || !b || a[3] < 1 || b[3] < 1) {
            return 0;
        }
        x = luminance(a);
        y = luminance(b);

        return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05);
    }

    /**
     * The line around the boxes. The shared grid's own, gray at 40%, is 1.6:1 on a white page and
     * vanishes on a mid-gray one. Under 1.3:1 it is the text's color, as light as 3:1 allows
     * (WCAG 1.4.11); anywhere else null, and the grid's own line stays.
     *
     * @param {Array} text
     * @param {Array} page
     * @return {Array|null}
     */
    function border(text, page) {
        var twentieths = 8;

        /**
         * @param {Array} c
         * @param {Number} strength
         * @return {Array}
         */
        function over(c, strength) {
            return [0, 1, 2].map(function (i) {
                return Math.round(c[i] * strength + page[i] * (1 - strength));
            }).concat(1);
        }

        if (contrast(over([127, 127, 127], 0.4), page) >= 1.3) {
            return null;
        }
        while (twentieths < 20 && contrast(over(text, twentieths / 20), page) < 3) {
            twentieths += 1;
        }

        return over(text, twentieths / 20);
    }

    /**
     * The grid's colors: the theme's where they can be read, black or white where not.
     *
     * @param {Object} theme `{page, text, fill, words}` as color channels or null.
     * @return {Object} `{page, good, bad, warn, line, text, accent, onAccent, dark}`
     */
    function palette(theme) {
        var page = theme.page || [255, 255, 255, 1],
            black = [0, 0, 0, 1],
            white = [255, 255, 255, 1],
            ink = contrast(white, page) > contrast(black, page) ? white : black,
            text = contrast(theme.text, page) >= 4.5 ? theme.text : ink,
            usable = contrast(theme.words, theme.fill) >= 4.5 && contrast(theme.fill, page) >= 3;

        /**
         * On a mid-gray page green, red and amber cannot be read: the message is in the text's color.
         *
         * @param {String} name
         * @return {Array}
         */
        function message(name) {
            var own = MESSAGES[name][ink === white ? 1 : 0];

            return contrast(own, page) >= 4.5 ? own : ink;
        }

        return {
            page: page,
            good: message('good'),
            bad: message('bad'),
            warn: message('warn'),
            line: border(text, page),
            text: text,
            accent: usable ? theme.fill : ink,
            onAccent: usable ? theme.words : page,
            dark: ink === white
        };
    }

    /**
     * @param {Array} c
     * @return {String}
     */
    function css(c) {
        return 'rgb(' + c[0] + ', ' + c[1] + ', ' + c[2] + ')';
    }

    /**
     * Put the theme's colors, corners and font on the grid's element.
     *
     * @param {HTMLElement} host
     * @return {Boolean} Whether the page behind it is dark.
     */
    function dress(host) {
        var page = null,
            node = host,
            button = document.querySelector('#product-addtocart-button') ||
                document.querySelector('.tackquote-add-btn, .action.primary'),
            own = window.getComputedStyle(host),
            look = button ? window.getComputedStyle(button) : null,
            found, p, vars;

        while (node && !page) {
            found = color(window.getComputedStyle(node).backgroundColor);
            page = found && found[3] === 1 ? found : null;
            node = node.parentElement;
        }
        p = palette({
            page: page,
            text: color(own.color),
            fill: look ? color(look.backgroundColor) : null,
            words: look ? color(look.color) : null
        });
        vars = {
            '--tq-bg': css(p.page),
            '--tq-color': css(p.text),
            '--tq-good': css(p.good),
            '--tq-bad': css(p.bad),
            '--tq-warn': css(p.warn),
            // A theme that sets its own keeps it.
            '--tq-input-border': p.line && !own.getPropertyValue('--tq-input-border').trim() ? css(p.line) : '',
            '--tq-accent': css(p.accent),
            '--tq-accent-text': css(p.onAccent),
            '--tq-btn-radius': look ? look.borderTopLeftRadius : '',
            '--tq-btn-font': look ? look.fontFamily : ''
        };
        Object.keys(vars).forEach(function (name) {
            if (vars[name]) {
                host.style.setProperty(name, vars[name]);
            }
        });

        return p.dark;
    }

    /* ------------------------------------------------------------------ drawing */

    /**
     * The shared grid script. It is not an AMD module: it puts itself on `window`.
     *
     * @return {Promise<Object|null>}
     */
    function loadLibrary() {
        return new Promise(function (resolve) {
            if (window.TackQuoteOptionGrid) {
                resolve(window.TackQuoteOptionGrid);

                return;
            }
            require([SHARED], function () {
                resolve(window.TackQuoteOptionGrid || null);
            }, function () {
                resolve(null);
            });
        });
    }

    /**
     * The minicart and the cart page read this section again.
     */
    function cartChanged() {
        customerData.invalidate(['cart']);
        customerData.reload(['cart'], true);
    }

    /**
     * @param {HTMLElement} host
     * @param {Object} config
     * @return {Promise}
     */
    function draw(host, config) {
        return Promise.all([post(config.gridUrl, {'product_id': config.productId}), loadLibrary()])
            .then(function (got) {
                var answer = got[0],
                    library = got[1];

                if (!library || !answer || answer.status !== 'ok') {
                    host.remove();

                    return;
                }
                library.mount(host, {
                    answer: answer,
                    productId: config.productId,
                    productName: answer.grid.name,
                    t: translator(answer.text),
                    dark: dress(host),
                    inColumn: true,
                    launcher: '[data-role="tackquote-widget"]',
                    cart: cartOf(config, post, cartChanged),
                    quote: quote,

                    money: function (value) {
                        return priceUtils.formatPrice(value, answer.priceFormat);
                    },

                    canCart: function () {
                        return answer.cart === true;
                    },

                    themeButton: function (button, second) {
                        button.classList.add('action', second ? 'secondary' : 'primary');
                    },

                    price: function (lines) {
                        return post(config.checkUrl, {
                            'product_id': config.productId,
                            lines: JSON.stringify(lines)
                        }).catch(function () {
                            return null;
                        });
                    },

                    openQuote: function () {
                        $(document).trigger('tackquote:list-open');
                    }
                });
            })
            .catch(function () {
                host.remove();
            });
    }

    /**
     * The x-magento-init component: draws the grid when the shopper is about to see it.
     *
     * @param {Object} config
     * @param {HTMLElement} element
     */
    function start(config, element) {
        var near;

        if (!element || !config || !config.gridUrl || !window.fetch || !window.URLSearchParams) {
            return;
        }
        if (typeof window.IntersectionObserver !== 'function') {
            draw(element, config);

            return;
        }
        near = new window.IntersectionObserver(function (entries) {
            if (entries.some(function (entry) {
                return entry.isIntersecting;
            })) {
                near.disconnect();
                draw(element, config);
            }
        }, {rootMargin: NEAR});
        near.observe(element);
    }

    start.parts = {
        cartOf: cartOf,
        dress: dress,
        palette: palette,
        post: post,
        quote: quote,
        quoteRows: quoteRows,
        translator: translator
    };

    return start;
}));
