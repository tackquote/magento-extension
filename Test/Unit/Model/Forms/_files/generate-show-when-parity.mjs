#!/usr/bin/env node
/**
 * Writes the showWhen parity fixture from TackQuote's AUTHORITATIVE evaluator,
 * apps/api/src/common/forms/form-conditions.ts (`visibilityFor`), so this plugin's PHP and
 * JS evaluators are tested against what the TackQuote server decides, not against a copy
 * of our own expectations.
 *
 * Run (Node 23.6+, which strips TypeScript types natively):
 *   node <this file> <tack checkout> <git ref> <out.json>
 * e.g. node tests/fixtures/generate-show-when-parity.mjs ../tack origin/main tests/fixtures/show-when-parity.json
 *
 * The case list is the matrix of tack's storefront-show-when.spec.ts (every operator,
 * type and a spread of answers, alone; all / any / one nested group) plus the edges a
 * PHP or browser port can get wrong: hidden and lower controllers, stale answers on a
 * hidden controller, JavaScript truthiness of a stored `showWhen`, JavaScript `trim()`
 * whitespace, the number pattern, letter case and malformed stored rules.
 *
 * Left out on purpose: shapes a PHP plugin cannot tell apart once the API answer is
 * json_decode()d to arrays (`rules: {"0": ...}`, an object, decodes to the same PHP array
 * as a list). The TackQuote server never stores them: checkShowWhen() rebuilds every group.
 */
import { execFileSync } from 'node:child_process';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const [tack, ref, out] = process.argv.slice(2);
if (!tack || !ref || !out) {
  console.error('usage: generate-show-when-parity.mjs <tack checkout> <git ref> <out.json>');
  process.exit(2);
}
const SOURCE = 'apps/api/src/common/forms/form-conditions.ts';
const commit = execFileSync('git', ['-C', tack, 'rev-parse', ref], { encoding: 'utf8' }).trim();
const text = execFileSync('git', ['-C', tack, 'show', `${commit}:${SOURCE}`], { encoding: 'utf8' });
const dir = mkdtempSync(join(tmpdir(), 'show-when-'));
const file = join(dir, 'form-conditions.mts');
writeFileSync(file, text);
const { visibilityFor } = await import(pathToFileURL(file).href);

const cases = [];
function add(name, fields, values) {
  const shown = visibilityFor(fields, values);
  const expect = {};
  for (const f of fields) expect[f.key] = shown(f);
  // JSON has no `undefined`: an unanswered field is a missing key, which is what the
  // evaluator reads as undefined.
  cases.push({ name, fields, values, expect });
}

// 1. tack storefront-show-when.spec.ts: every operator, type and answer, alone.
const CONTROLLERS = [
  { key: 't', label: 'T', type: 'text' },
  { key: 'n', label: 'N', type: 'number' },
  { key: 's', label: 'S', type: 'select', options: ['US', 'CA'] },
  { key: 'm', label: 'M', type: 'multiselect', options: ['S', 'L'] },
  { key: 'c', label: 'C', type: 'checkbox' },
];
const RULES = {
  t: [
    { field: 't', op: 'equals', value: 'Eagles' },
    { field: 't', op: 'not_equals', value: 'Eagles' },
    { field: 't', op: 'contains', value: 'eag' },
    { field: 't', op: 'contains', value: '' },
    { field: 't', op: 'any_of', value: ['Eagles', 'Hawks'] },
    { field: 't', op: 'equals', value: 5 },
    { field: 't', op: 'empty' },
    { field: 't', op: 'not_empty' },
  ],
  n: [
    { field: 'n', op: 'equals', value: 10 },
    { field: 'n', op: 'equals', value: '10' },
    { field: 'n', op: 'not_equals', value: 10 },
    { field: 'n', op: 'gt', value: 9 },
    { field: 'n', op: 'lt', value: 9 },
    { field: 'n', op: 'gt', value: 'x' },
    { field: 'n', op: 'contains', value: '1' },
    { field: 'n', op: 'empty' },
    { field: 'n', op: 'not_empty' },
  ],
  s: [
    { field: 's', op: 'equals', value: 'US' },
    { field: 's', op: 'not_equals', value: 'US' },
    { field: 's', op: 'any_of', value: ['US', 'CA'] },
    { field: 's', op: 'any_of', value: 'US' },
    { field: 's', op: 'not_empty' },
    { field: 's', op: 'empty' },
  ],
  m: [
    { field: 'm', op: 'contains', value: 'S' },
    { field: 'm', op: 'any_of', value: ['L'] },
    { field: 'm', op: 'any_of', value: 'L' },
    { field: 'm', op: 'equals', value: 'S' },
    { field: 'm', op: 'empty' },
    { field: 'm', op: 'not_empty' },
  ],
  c: [
    { field: 'c', op: 'equals', value: true },
    { field: 'c', op: 'equals', value: false },
    { field: 'c', op: 'equals', value: 'true' },
    { field: 'c', op: 'not_equals', value: true },
    { field: 'c', op: 'empty' },
  ],
};
const NBSP = '\u00a0';
const ANSWERS = {
  t: [undefined, '', '  ', 'Eagles', ' eagles ', 'The EAGLES', `${NBSP}Eagles\u2003`, 'Eagles\n', '\ufeffEagles', 'ÉAGLES', 5],
  n: [undefined, '', '10', '10.0', ' 10 ', `${NBSP}10`, '10\n', '9', '8', '-5', '+5', '.5', '5.', 'x', '1e3', '0x10', 10, 9.5],
  s: [undefined, '', 'US', 'CA', ' US '],
  m: [undefined, [], ['S'], ['L', 'S'], ['M'], [1, 'S'], 'S'],
  c: [undefined, true, false, 'true', 1],
};
for (const [key, rules] of Object.entries(RULES)) {
  for (const rule of rules) {
    for (const answer of ANSWERS[key]) {
      const values = answer === undefined ? {} : { [key]: answer };
      add(`alone ${JSON.stringify(rule)} answer=${JSON.stringify(answer)}`, [
        ...CONTROLLERS,
        { key: 'z', label: 'Z', type: 'text', showWhen: { match: 'all', rules: [rule] } },
      ], values);
    }
  }
}

// A non-ASCII "contains": the lower-casing must be the full Unicode one.
add('contains ignores non-ASCII letter case', [
  { key: 't', label: 'T', type: 'text' },
  { key: 'z', label: 'Z', type: 'text', showWhen: { match: 'all', rules: [{ field: 't', op: 'contains', value: 'élan' }] } },
], { t: 'Grand ÉLAN Ltd' });

// 2. all, any and one nested group.
{
  const a = { field: 's', op: 'equals', value: 'US' };
  const b = { field: 'c', op: 'equals', value: true };
  const c = { field: 'n', op: 'gt', value: 50 };
  const groups = [
    { match: 'all', rules: [a, b] },
    { match: 'any', rules: [a, b] },
    { match: 'all', rules: [a, { match: 'any', rules: [b, c] }] },
    { match: 'any', rules: [{ match: 'all', rules: [a, b] }, c] },
  ];
  for (const g of groups) {
    for (const s of ['US', 'CA']) {
      for (const cb of [true, false]) {
        for (const n of ['51', '50']) {
          add(`group ${JSON.stringify(g)} s=${s} c=${cb} n=${n}`, [
            ...CONTROLLERS,
            { key: 'z', label: 'Z', type: 'text', showWhen: g },
          ], { s, c: cb, n });
        }
      }
    }
  }
}

// 3. Which controllers may decide: only a SHOWN field ABOVE.
const shownRule = (field, op = 'empty', value) =>
  value === undefined ? { match: 'all', rules: [{ field, op }] } : { match: 'all', rules: [{ field, op, value }] };
add('a rule on a field the form does not have is false', [
  { key: 'z', label: 'Z', type: 'text', showWhen: shownRule('ghost') },
], {});
add('a rule on a field BELOW is false, whatever it holds', [
  { key: 'z', label: 'Z', type: 'text', showWhen: shownRule('t', 'equals', 'yes') },
  { key: 't', label: 'T', type: 'text' },
], { t: 'yes' });
add('a rule on the field itself is false', [
  { key: 'z', label: 'Z', type: 'text', showWhen: shownRule('z', 'empty') },
], {});
for (const op of ['empty', 'not_empty', 'equals', 'not_equals']) {
  add(`a rule on a HIDDEN controller is false (${op}), even with a stale answer`, [
    { key: 'c', label: 'C', type: 'checkbox' },
    { key: 't', label: 'T', type: 'text', showWhen: shownRule('c', 'equals', true) },
    { key: 'z', label: 'Z', type: 'text', showWhen: op === 'empty' || op === 'not_empty' ? shownRule('t', op) : shownRule('t', op, 'old') },
  ], { c: false, t: 'old' });
  add(`...and the same chain with the controller shown (${op})`, [
    { key: 'c', label: 'C', type: 'checkbox' },
    { key: 't', label: 'T', type: 'text', showWhen: shownRule('c', 'equals', true) },
    { key: 'z', label: 'Z', type: 'text', showWhen: op === 'empty' || op === 'not_empty' ? shownRule('t', op) : shownRule('t', op, 'old') },
  ], { c: true, t: 'old' });
}
add('a long chain collapses when its head is hidden', [
  { key: 'a', label: 'A', type: 'checkbox' },
  { key: 'b', label: 'B', type: 'checkbox', showWhen: shownRule('a', 'equals', true) },
  { key: 'c', label: 'C', type: 'checkbox', showWhen: shownRule('b', 'equals', true) },
  { key: 'd', label: 'D', type: 'checkbox', showWhen: shownRule('c', 'equals', true) },
  { key: 'e', label: 'E', type: 'text', showWhen: { match: 'any', rules: [{ field: 'd', op: 'equals', value: true }, { field: 'a', op: 'equals', value: false }] } },
], { a: true, b: true, c: false, d: true });
{
  // 30 fields, each depending on every one of the (up to) 10 fields above it: a walk
  // without memoisation would take ~10^29 steps.
  const fields = [{ key: 'f0', label: 'F0', type: 'checkbox' }];
  for (let i = 1; i < 30; i++) {
    const rules = [];
    for (let j = Math.max(0, i - 10); j < i; j++) rules.push({ field: `f${j}`, op: 'not_empty' });
    fields.push({ key: `f${i}`, label: `F${i}`, type: 'text', showWhen: { match: i % 2 ? 'any' : 'all', rules } });
  }
  add('a wide, deep form is decided in time', fields, { f0: true, f1: 'x', f2: 'x' });
}

// 4. What a stored showWhen IS (JavaScript truthiness) and malformed stored rules.
const target = (showWhen) => [
  { key: 't', label: 'T', type: 'text' },
  { key: 'z', label: 'Z', type: 'text', showWhen },
];
const stored = {
  'null': null,
  'false': false,
  'zero': 0,
  'empty string': '',
  'string "0"': '0',
  'true': true,
  'empty array': [],
  'empty object': {},
  'group without rules': { match: 'all' },
  'empty all': { match: 'all', rules: [] },
  'empty any': { match: 'any', rules: [] },
  'unknown match reads as all': { match: 'most', rules: [{ field: 't', op: 'empty' }, { field: 't', op: 'not_empty' }] },
  'missing match reads as all': { rules: [{ field: 't', op: 'empty' }] },
  'null rule': { match: 'any', rules: [null] },
  'scalar rule': { match: 'any', rules: ['t'] },
  'list rule': { match: 'any', rules: [['t', 'empty']] },
  'non-string field': { match: 'any', rules: [{ field: 1, op: 'empty' }] },
  'unknown operator': { match: 'any', rules: [{ field: 't', op: 'starts_with', value: 'a' }] },
  'missing operator': { match: 'any', rules: [{ field: 't', value: 'a' }] },
  'two levels of nesting (hand-edited)': { match: 'all', rules: [{ match: 'any', rules: [{ match: 'all', rules: [{ field: 't', op: 'not_empty' }] }] }] },
  'null mixed with a true rule under any': { match: 'any', rules: [null, { field: 't', op: 'not_empty' }] },
};
for (const [label, showWhen] of Object.entries(stored)) {
  for (const t of [undefined, 'a']) {
    add(`stored showWhen: ${label}, t=${JSON.stringify(t)}`, target(showWhen), t === undefined ? {} : { t });
  }
}
add('showWhen wins over showIf when both are stored', [
  { key: 't', label: 'T', type: 'text' },
  { key: 'z', label: 'Z', type: 'text', showIf: { field: 't', equals: 'a' }, showWhen: shownRule('t', 'equals', 'b') },
], { t: 'a' });

const head = JSON.stringify({
  about: 'Expected visibility from TackQuote apps/api/src/common/forms/form-conditions.ts visibilityFor(). Generated; do not edit by hand. Regenerate with generate-show-when-parity.mjs.',
  source: SOURCE,
  commit,
});
// One case per line, so a regenerated fixture diffs case by case.
writeFileSync(out, `${head.slice(0, -1)},"cases":[\n${cases.map((c) => JSON.stringify(c)).join(',\n')}\n]}\n`);
console.log(`${cases.length} cases from ${SOURCE}@${commit.slice(0, 9)} -> ${out}`);
