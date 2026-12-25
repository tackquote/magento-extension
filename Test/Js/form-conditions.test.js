/**
 * Conditional fields on the application form (view/frontend/web/js/form-conditions.js).
 *
 * Every case in Test/Unit/Model/Forms/_files/show-when-parity.json was computed by
 * TackQuote's own apps/api/src/common/forms/form-conditions.ts (`visibilityFor()`); the
 * script must show exactly the fields the server shows. Then the wiring, on rows shaped like
 * Model\Forms\FieldRenderer's output.
 *
 * Run: node Test/Js/form-conditions.test.js   (Node 18+, no dependencies; exit 1 on any failure)
 *
 * MUTATIONS (each turned this red, then was restored; recorded in the 1.8.0 PR):
 *   J1 `contains` without toLowerCase()         -> "every fixture case" red
 *   J2 `not_equals` false for an empty answer   -> "every fixture case" red
 *   J3 `match: 'any'` read as all               -> "every fixture case" red
 *   J4 the "only a field ABOVE" check removed   -> "every fixture case" red
 *   J5 apply() ignores data-tq-show-when        -> "the page hides" red
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const source = fs.readFileSync(path.join(root, 'view', 'frontend', 'web', 'js', 'form-conditions.js'), 'utf8');
const fixture = JSON.parse(
  fs.readFileSync(path.join(root, 'Test', 'Unit', 'Model', 'Forms', '_files', 'show-when-parity.json'), 'utf8'),
);

let failures = 0;
function check(label, fn) {
  try {
    fn();
    console.log('  PASS  ' + label);
  } catch (e) {
    failures++;
    console.log('  FAIL  ' + label + '\n        ' + e.message);
  }
}

function load() {
  let mod = null;
  vm.runInNewContext(source, {
    define: (deps, factory) => {
      mod = factory();
    },
    JSON,
    Object,
    Array,
    String,
    Number,
  });
  return mod;
}

function El(tag, attrs, children) {
  this.tag = tag;
  this.attrs = Object.assign({}, attrs || {});
  this.children = children || [];
  this.hidden = 'hidden' in this.attrs;
  this.checked = 'checked' in this.attrs;
  this.value = this.attrs.value || '';
  this.style = {};
  this.listeners = {};
}
El.prototype.getAttribute = function (k) {
  return k in this.attrs ? this.attrs[k] : null;
};
El.prototype.addEventListener = function (type, fn) {
  this.listeners[type] = fn;
};
El.prototype.descendants = function () {
  const out = [];
  for (const c of this.children) out.push(c, ...c.descendants());
  return out;
};
El.prototype.querySelectorAll = function (sel) {
  const all = this.descendants();
  if (sel === '[data-tq-field]') return all.filter((e) => 'data-tq-field' in e.attrs);
  if (sel === 'input[type="checkbox"]') return all.filter((e) => e.tag === 'input' && e.attrs.type === 'checkbox');
  if (sel === 'input, select, textarea') return all.filter((e) => ['input', 'select', 'textarea'].includes(e.tag));
  throw new Error('selector not in the stand-in: ' + sel);
};
El.prototype.querySelector = function (sel) {
  return this.querySelectorAll(sel)[0] || null;
};

const init = load();

check('the module returns the data-mage-init function, with the evaluator for tests', () => {
  assert.equal(typeof init, 'function');
  assert.equal(typeof init.visibility, 'function');
  assert.equal(typeof init.groupHolds, 'function');
});

check('the fixture comes from TackQuote form-conditions.ts and is not trivially small', () => {
  assert.equal(fixture.source, 'apps/api/src/common/forms/form-conditions.ts');
  assert.match(fixture.commit, /^[0-9a-f]{40}$/);
  assert.ok(fixture.cases.length > 400, `${fixture.cases.length} cases`);
});

check('every fixture case: the script shows exactly the fields the TackQuote server shows', () => {
  let compared = 0;
  const wrong = [];
  for (const c of fixture.cases) {
    const fields = c.fields.map((f) => ({
      key: f.key,
      type: f.type,
      showWhen: f.showWhen,
      showIf: f.showIf ? { field: f.showIf.field, equals: String(f.showIf.equals) } : null,
    }));
    const shown = init.visibility(
      fields,
      (f) => c.values[f.key],
      (f) => (c.values[f.key] === undefined ? null : String(c.values[f.key]).trim()),
    );
    for (const f of fields) {
      compared++;
      if (shown(f) !== c.expect[f.key]) wrong.push(`${c.name} :: ${f.key} expected ${c.expect[f.key]}`);
    }
  }
  assert.deepEqual(wrong.slice(0, 5), []);
  assert.ok(compared > 2000, `${compared} comparisons`);
});

function row(tag, key, type, attrs, controls) {
  return new El(tag, Object.assign({ 'data-tq-field': key, 'data-tq-field-type': type }, attrs), controls);
}
function page() {
  const trade = new El('input', { type: 'checkbox', value: '1' });
  const red = new El('input', { type: 'checkbox', value: 'Red' });
  const blue = new El('input', { type: 'checkbox', value: 'Blue' });
  const qty = new El('input', { type: 'number', value: '' });
  const form = new El('form', {}, [
    row('div', 'trade', 'checkbox', {}, [trade]),
    row('fieldset', 'colours', 'multiselect', {}, [red, blue]),
    row('div', 'qty', 'number', {}, [qty]),
    row('div', 'licence', 'text', {
      'data-tq-show-when': JSON.stringify({
        match: 'all',
        rules: [
          { field: 'trade', op: 'equals', value: true },
          { match: 'any', rules: [{ field: 'qty', op: 'gt', value: 50 }, { field: 'colours', op: 'contains', value: 'Blue' }] },
        ],
      }),
    }, [new El('input', { type: 'text' })]),
    row('div', 'legacy', 'text', { 'data-tq-show-if-field': 'trade', 'data-tq-show-if-equals': 'true' }, [new El('input', {})]),
  ]);
  return { form, trade, blue, qty, rows: form.children };
}

check('the page hides a showWhen row (and display:none, which a theme cannot override)', () => {
  const p = page();
  init({}, p.form);
  assert.equal(p.rows[3].hidden, true);
  assert.equal(p.rows[3].style.display, 'none');
  assert.equal(p.rows[4].hidden, true, 'showIf rows hide too');
  assert.equal(p.rows[0].hidden, false, 'a row without a condition is never touched');
});

check('...and shows it as the answers satisfy the rules', () => {
  const p = page();
  init({}, p.form);
  p.trade.checked = true;
  p.form.listeners.change();
  assert.equal(p.rows[3].hidden, true, 'ticked, but neither quantity over 50 nor Blue');
  assert.equal(p.rows[4].hidden, false);
  p.blue.checked = true;
  p.form.listeners.change();
  assert.equal(p.rows[3].hidden, false);
  assert.equal(p.rows[3].style.display, '');
  p.blue.checked = false;
  p.qty.value = ' 51 ';
  p.form.listeners.input();
  assert.equal(p.rows[3].hidden, false);
});

check('unreadable rules hide the row (a set condition that is not a group)', () => {
  const form = new El('form', {}, [row('div', 'a', 'text', { 'data-tq-show-when': '{not json' }, [new El('input', {})])]);
  init({}, form);
  assert.equal(form.children[0].hidden, true);
});

console.log(failures ? `\n${failures} failure(s)` : '\nAll checks passed');
process.exit(failures ? 1 : 0);
