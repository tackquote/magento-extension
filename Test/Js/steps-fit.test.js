/**
 * The steps above the quote form fit in Magento's window on a phone.
 *
 * The window is 75% of the page with 30px inside on each side, so three steps have 232px on a
 * 390px phone. In one line they need about 290px and the last one was cut. Measured in Chrome with
 * Magento's own _modals.less at 320 to 1024px; this keeps the rules that measurement needs.
 *
 * Run: node Test/Js/steps-fit.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const less = fs.readFileSync(path.join(__dirname, '../../view/frontend/web/css/source/_module.less'), 'utf8');

function block(start, from) {
  const at = less.indexOf(start, from || 0);
  assert.notEqual(at, -1, 'not found: ' + start);
  let depth = 0;
  for (let i = less.indexOf('{', at); i < less.length; i++) {
    depth += less[i] === '{' ? 1 : less[i] === '}' ? -1 : 0;
    if (depth === 0) return less.slice(at, i + 1);
  }
  throw new Error('no end: ' + start);
}

const phone = block(".media-width(@extremum, @break) when (@extremum = 'max') and (@break = @screen__m)");
const item = phone.slice(phone.indexOf('.tackquote-steps__item {'));
const own = item.slice(0, item.indexOf('& + & {'));

for (const rule of ['flex: 1 1 0;', 'flex-direction: column;', 'min-width: 0;', 'white-space: normal;',
  'overflow-wrap: anywhere;']) {
  assert.ok(own.includes(rule), 'a step has ' + rule);
}
assert.match(item, /& \+ & \{\s*flex: 1 1 0;/, 'every step has the same width');
assert.match(item, /& \+ &:after \{\s*display: none;/, 'no line between the steps');
assert.equal(less.split('.tackquote-steps__item {').length, 3, 'no later rule changes the steps again');
console.log('ok - the steps fit in the window on a phone');
