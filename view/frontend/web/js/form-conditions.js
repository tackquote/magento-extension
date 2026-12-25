/**
 * Conditional fields on the TackQuote application form (1.8.0).
 *
 * Model\Forms\FieldRenderer writes every field row with data-tq-field (its key) and
 * data-tq-field-type, a `showIf` field with data-tq-show-if-field / data-tq-show-if-equals
 * and a `showWhen` field with its rules as JSON in data-tq-show-when. This script hides a
 * row while its condition fails and shows it again as the shopper answers, deciding exactly
 * as the TackQuote server does (TackQuote form-conditions.ts `visibilityFor()`): a showWhen
 * rule may only name a field ABOVE, and a rule on a hidden field is false. A showIf row is
 * decided as Model\Forms\FormDefinition::isShown() decides it.
 *
 * FieldRenderer already drops `required` from every conditional field (a browser refuses
 * to submit a hidden required input), and FormDefinition::collectAnswers() enforces the
 * requirement on submit, so this script never touches `required`. Without it every field
 * shows and the server drops the answers of a hidden one.
 *
 * Test/Js/form-conditions.test.js runs this file against a fixture computed by TackQuote's
 * own evaluator (Test/Unit/Model/Forms/_files/show-when-parity.json).
 *
 * Initialised by data-mage-init on the form: the initializer calls the returned function
 * with (config, element). https://developer.adobe.com/commerce/frontend-core/javascript/init
 */
define([], function () {
    'use strict';

    var NUMBER = /^-?\d+(?:\.\d+)?$/,
        has = Object.prototype.hasOwnProperty;

    function isArray(value) {
        return Object.prototype.toString.call(value) === '[object Array]';
    }

    function trim(text) {
        return String(text).trim();
    }

    function asNumber(value) {
        var text;

        if (typeof value === 'number') {
            return isFinite(value) ? value : null;
        }
        if (typeof value !== 'string') {
            return null;
        }
        text = trim(value);

        return NUMBER.test(text) ? Number(text) : null;
    }

    function isEmptyAnswer(value) {
        return value === undefined || value === null ||
            (typeof value === 'string' && trim(value) === '') ||
            (isArray(value) && value.length === 0);
    }

    function inList(list, item) {
        var i;

        for (i = 0; i < list.length; i++) {
            if (list[i] === item) {
                return true;
            }
        }

        return false;
    }

    /** One rule, for a shown controller of `type` answering `answer` (form-conditions.ts ruleHolds()). */
    function ruleHolds(rule, type, answer) {
        var op = rule.op,
            value = rule.value,
            picked,
            i,
            n,
            target,
            same,
            text;

        if (op === 'empty') {
            return isEmptyAnswer(answer);
        }
        if (op === 'not_empty') {
            return !isEmptyAnswer(answer);
        }
        if (type === 'checkbox') {
            return op === 'equals' && (answer === true) === value;
        }
        if (type === 'multiselect') {
            picked = [];
            if (isArray(answer)) {
                for (i = 0; i < answer.length; i++) {
                    if (typeof answer[i] === 'string') {
                        picked.push(answer[i]);
                    }
                }
            }
            if (op === 'contains') {
                return typeof value === 'string' && inList(picked, value);
            }
            if (op === 'any_of' && isArray(value)) {
                for (i = 0; i < picked.length; i++) {
                    if (inList(value, picked[i])) {
                        return true;
                    }
                }
            }

            return false;
        }
        if (type === 'number') {
            n = asNumber(answer);
            target = asNumber(value);
            same = n !== null && target !== null && n === target;
            if (op === 'equals') {
                return same;
            }
            if (op === 'not_equals') {
                return !same;
            }
            if (n === null || target === null) {
                return false;
            }
            if (op === 'gt') {
                return n > target;
            }

            return op === 'lt' && n < target;
        }
        text = typeof answer === 'string' ? trim(answer) : '';
        if (op === 'equals') {
            return text !== '' && text === value;
        }
        if (op === 'not_equals') {
            return text === '' || text !== value;
        }
        if (op === 'contains') {
            return typeof value === 'string' && value !== '' &&
                text.toLowerCase().indexOf(value.toLowerCase()) >= 0;
        }
        if (op === 'any_of') {
            return isArray(value) && text !== '' && inList(value, text);
        }

        return false;
    }

    function isGroup(node) {
        return typeof node === 'object' && node !== null && isArray(node.rules);
    }

    /**
     * Whether a stored group holds. `lookup(key)` is `{type, value}` for a field that is shown
     * and ABOVE the one being decided, else null (a rule on it is then false).
     */
    function groupHolds(group, lookup) {
        var any, i, holds, node, controller;

        if (!isGroup(group)) {
            return false;
        }
        any = group.match === 'any';
        for (i = 0; i < group.rules.length; i++) {
            node = group.rules[i];
            if (isGroup(node)) {
                holds = groupHolds(node, lookup);
            } else if (typeof node !== 'object' || node === null || typeof node.field !== 'string') {
                // A null or scalar where a rule belongs (a hand-edited row) decides nothing.
                holds = false;
            } else {
                controller = lookup(node.field);
                holds = controller !== null && ruleHolds(node, controller.type, controller.value);
            }
            if (any && holds) {
                return true;
            }
            if (!any && !holds) {
                return false;
            }
        }

        // some() of nothing is false, every() of nothing is true.
        return !any;
    }

    /**
     * Which fields are shown. `fields` in form order: `{key, type, showWhen, showIf}`, with
     * `showWhen` the parsed rules (undefined when none) and `showIf` `{field, equals}`
     * (`equals` as the page writes it: 'true' / 'false' for a checkbox). `valueOf(field)` is
     * the answer as the server reads it, `showIfValue(field)` the text a showIf compares.
     */
    function visibility(fields, valueOf, showIfValue) {
        var position = {},
            byKey = {},
            memo = {},
            i;

        for (i = 0; i < fields.length; i++) {
            if (!has.call(position, fields[i].key)) {
                position[fields[i].key] = i;
                byKey[fields[i].key] = fields[i];
            }
        }

        function shown(field, depth) {
            var at, result, controller;

            if (field.showWhen) {
                if (has.call(memo, field.key)) {
                    return memo[field.key];
                }
                // Written first, so a hand-edited self-reference reads as hidden, never loops.
                memo[field.key] = false;
                at = has.call(position, field.key) ? position[field.key] : -1;
                result = groupHolds(field.showWhen, function (key) {
                    var c;

                    if (!has.call(position, key) || position[key] >= at) {
                        return null;
                    }
                    c = byKey[key];

                    return shown(c, depth + 1) ? {type: c.type, value: valueOf(c)} : null;
                });
                memo[field.key] = result;

                return result;
            }
            // showIf, as FormDefinition::isShown() decides it.
            if (!field.showIf || !field.showIf.field) {
                return true;
            }
            if (depth > 25) {
                return false;
            }
            controller = has.call(byKey, field.showIf.field) ? byKey[field.showIf.field] : null;
            if (!controller || !shown(controller, depth + 1)) {
                return false;
            }

            return showIfValue(controller) === field.showIf.equals;
        }

        return function (field) {
            return shown(field, 0);
        };
    }

    function controls(holder, selector) {
        return Array.prototype.slice.call(holder.querySelectorAll(selector));
    }

    /** A field's answer the way FormDefinition reads it: a boolean, the ticked choices, or the text. */
    function answerOf(holder, type) {
        var box, input;

        if (type === 'checkbox') {
            box = holder.querySelector('input[type="checkbox"]');

            return box ? box.checked === true : undefined;
        }
        if (type === 'multiselect') {
            return controls(holder, 'input[type="checkbox"]').filter(function (b) {
                return b.checked;
            }).map(function (b) {
                return String(b.value);
            });
        }
        // An address (several inputs) or a file has no single text answer, and TackQuote never
        // saves a rule naming one; only a hand-edited row could.
        if (type === 'address' || type === 'file') {
            return undefined;
        }
        input = holder.querySelector('input, select, textarea');

        return input ? String(input.value) : undefined;
    }

    /** The text a showIf compares: 'true' / 'false' for a checkbox, else the trimmed value. */
    function showIfText(holder, type) {
        var answer = answerOf(holder, type);

        if (type === 'checkbox') {
            return answer ? 'true' : 'false';
        }

        return typeof answer === 'string' ? trim(answer) : null;
    }

    /** Parsed rules; unreadable JSON is `true`, a set condition that is not a group (hidden). */
    function showWhenOf(holder) {
        var raw = holder.getAttribute('data-tq-show-when'),
            parsed;

        if (raw === null) {
            return undefined;
        }
        try {
            parsed = JSON.parse(raw);

            return parsed ? parsed : undefined;
        } catch (e) {
            return true;
        }
    }

    function fieldsOf(form) {
        return controls(form, '[data-tq-field]').map(function (holder) {
            var showIfField = holder.getAttribute('data-tq-show-if-field');

            return {
                key: holder.getAttribute('data-tq-field'),
                type: holder.getAttribute('data-tq-field-type') || '',
                holder: holder,
                showWhen: showWhenOf(holder),
                showIf: showIfField ? {
                    field: showIfField,
                    equals: holder.getAttribute('data-tq-show-if-equals')
                } : null
            };
        });
    }

    function apply(form) {
        var fields = fieldsOf(form),
            shown = visibility(fields, function (f) {
                return answerOf(f.holder, f.type);
            }, function (f) {
                return showIfText(f.holder, f.type);
            });

        fields.forEach(function (f) {
            var off;

            if (!f.showWhen && !f.showIf) {
                return;
            }
            off = !shown(f);
            f.holder.hidden = off;
            // A theme may style .field as display:block, which would beat the hidden attribute.
            f.holder.style.display = off ? 'none' : '';
        });
    }

    function init(config, element) {
        var run = function () {
            apply(element);
        };

        element.addEventListener('change', run);
        element.addEventListener('input', run);
        run();
    }

    // Exposed for Test/Js/form-conditions.test.js.
    init.groupHolds = groupHolds;
    init.visibility = visibility;
    init.apply = apply;

    return init;
});
