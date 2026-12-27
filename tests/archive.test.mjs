/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = { LeiterrundeUI: { l10n: () => ({ t: (s) => s, n: (a, b, n) => (n === 1 ? a : b) }) } };
const { tier, csvCell } = await import('../js/archive.mjs');

test('badges grow with the number of events', () => {
	assert.equal(tier(0).key, null);
	assert.equal(tier(2).key, null);
	assert.deepEqual(tier(2).next, { name: 'Bronze', at: 3 });
	assert.equal(tier(3).key, 'bronze');
	assert.equal(tier(5).key, 'silver');
	assert.equal(tier(19).key, 'gold');
	assert.deepEqual(tier(19).next, { name: 'Platinum', at: 20 });
	assert.equal(tier(20).key, 'platinum');
	assert.equal(tier(20).next, null);
});

test('the list of participants cannot contain formulas', () => {
	assert.equal(csvCell('=1+1'), '"\'=1+1"');
	assert.equal(csvCell('Mia "Mimi" Muster'), '"Mia ""Mimi"" Muster"');
	assert.equal(csvCell(null), '""');
});
