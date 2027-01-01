/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

globalThis.window = { LeiterrundeUI: { l10n: () => ({ t: (s, p = {}) => s.replace(/\{(\w+)\}/g, (m, k) => p[k] ?? m), n: (s) => s }) } };
const { describe, daysUntil } = await import('../js/gaps.mjs');

test('every key of the server has a text and a place', () => {
	const php = readFileSync(new URL('../lib/Service/EventGapsService.php', import.meta.url), 'utf8');
	const keys = php.match(/OPTIONAL = \[(.*?)\]/)[1].match(/\w+/g);
	assert.ok(keys.length > 5);
	for (const key of [...keys, 'confirmation', 'bank_account']) assert.ok(describe(key)?.text && describe(key).tab, key);
	assert.equal(describe('unknown'), null);
});

test('the confirmation names its placeholders and cannot be left out', () => {
	const gap = describe('confirmation', ['treffpunkt', 'rückkehr']);
	assert.match(gap.text, /\{treffpunkt\}, \{rückkehr\}/);
	assert.equal(gap.optional, false);
	assert.equal(describe('bank_account').optional, false);
});

test('days until the start, also across the change to summer time', () => {
	assert.equal(daysUntil('2027-03-29', '2027-03-27'), 2);
	assert.equal(daysUntil('2027-01-01', '2027-01-01'), 0);
	assert.equal(daysUntil('2026-12-30', '2026-12-31'), -1);
});
