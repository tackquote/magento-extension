/**
 * The translation catalogues (i18n/<locale>.csv), checked in CI.
 *
 * Test/Unit/I18n/CatalogueTest.php checks the same things and more, but Test/Unit only
 * runs inside a Magento installation, so CI never runs it. This plain-Node copy of its
 * catalogue half runs on every push: every locale has exactly the English phrases, no
 * empty translation, and every translation keeps the %1, %2 placeholders and the HTML
 * tags of its English phrase, by name and count. Magento substitutes placeholders by
 * position number, so a lost or invented %N prints the wrong value or a raw "%1".
 *
 * Run: node Test/Js/i18n-catalogue.test.js   (Node 18+, no dependencies; exit 1 on any failure)
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const dir = path.join(__dirname, '..', '..', 'i18n');
const LOCALES = ['de_DE', 'es_ES', 'fr_FR', 'it_IT', 'ja_JP', 'nl_NL', 'pt_BR'];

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

/**
 * RFC 4180 CSV, as Magento writes and reads these files: comma separated, every field
 * may be quoted, a quote inside a quoted field is doubled, rows end in \n or \r\n.
 * Returns the rows as arrays of fields.
 */
function parseCsv(text) {
  const rows = [];
  let row = [];
  let field = '';
  let quoted = false;
  for (let i = 0; i < text.length; i++) {
    const c = text[i];
    if (quoted) {
      if (c === '"' && text[i + 1] === '"') {
        field += '"';
        i++;
      } else if (c === '"') {
        quoted = false;
      } else {
        field += c;
      }
    } else if (c === '"') {
      quoted = true;
    } else if (c === ',') {
      row.push(field);
      field = '';
    } else if (c === '\n' || c === '\r') {
      if (c === '\r' && text[i + 1] === '\n') i++;
      row.push(field);
      rows.push(row);
      row = [];
      field = '';
    } else {
      field += c;
    }
  }
  if (quoted) throw new Error('unterminated quoted field');
  if (field !== '' || row.length) {
    row.push(field);
    rows.push(row);
  }
  return rows;
}

function read(locale) {
  const text = fs.readFileSync(path.join(dir, locale + '.csv'), 'utf8');
  assert.ok(!text.startsWith('\uFEFF'), locale + '.csv starts with a byte order mark');
  const map = new Map();
  parseCsv(text).forEach((row, i) => {
    assert.equal(row.length, 2, `${locale}.csv row ${i + 1} does not have exactly two columns`);
    assert.ok(!map.has(row[0]), `${locale}.csv has the phrase twice: ${row[0]}`);
    map.set(row[0], row[1]);
  });
  return map;
}

const sorted = (re, s) => (s.match(re) || []).sort();
const placeholders = (s) => sorted(/%\d+/g, s);
const tags = (s) => sorted(/<\/?[a-z]+>/g, s);

const en = read('en_US');

check('the reader finds the English catalogue (positive control)', () => {
  assert.ok(en.size > 300, 'en_US.csv has only ' + en.size + ' phrases: the reader is broken');
  assert.equal(en.get('Request a Quote'), 'Request a Quote');
  assert.deepEqual(placeholders('Order between %1 and %2 units of this product.'), ['%1', '%2']);
  assert.deepEqual(tags('<strong>Display only:</strong> x'), ['</strong>', '<strong>']);
});

for (const locale of LOCALES) {
  const cat = read(locale);
  check(`${locale}: exactly the English phrases`, () => {
    assert.deepEqual([...en.keys()].filter((k) => !cat.has(k)), [], 'phrases with no translation');
    assert.deepEqual([...cat.keys()].filter((k) => !en.has(k)), [], 'phrases en_US.csv does not have');
  });
  check(`${locale}: no empty translation`, () => {
    assert.deepEqual([...cat].filter(([, v]) => v.trim() === '').map(([k]) => k), []);
  });
  check(`${locale}: every translation keeps the placeholders and the HTML tags of its English phrase`, () => {
    const bad = [];
    for (const [key, value] of cat) {
      if (JSON.stringify(placeholders(key)) !== JSON.stringify(placeholders(value))) bad.push('placeholders: ' + key);
      if (JSON.stringify(tags(key)) !== JSON.stringify(tags(value))) bad.push('tags: ' + key);
    }
    assert.deepEqual(bad, []);
  });
}

if (failures) {
  console.log(`\n${failures} failure(s)`);
  process.exit(1);
}
console.log('\nall i18n catalogue checks passed');
