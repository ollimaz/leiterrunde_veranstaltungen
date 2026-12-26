/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = { LeiterrundeUI: { l10n: () => ({ t: (s) => s, n: (s) => s }) } };
const { fillDuties } = await import('../js/schedule.mjs');
const empty = (leaders, days, duties = 4) => Array.from({ length: days }, (_, d) => [leaders[d] ?? null, ...Array(duties - 1).fill(null)]);

test('everybody moves on to the next duty each day', () => {
	assert.deepEqual(fillDuties(empty([1, 2, 3, 4, 5], 6)), [
		[1, 5, 4, 3], [2, 1, 5, 4], [3, 2, 1, 5], [4, 3, 2, 1], [5, 4, 3, 2], [1, 5, 4, 3],
	]);
});

test('without a kiosk there are three duties', () => {
	assert.deepEqual(fillDuties(empty([1, 2, 3], 4, 3)), [[1, 3, 2], [2, 1, 3], [3, 2, 1], [1, 3, 2]]);
});

test('what was chosen by hand stays', () => {
	const rows = empty([1, 2], 4, 2);
	rows[1][1] = 9;
	assert.deepEqual(fillDuties(rows), [[1, 2], [2, 9], [1, 2], [2, 1]]);
	assert.deepEqual(fillDuties(empty([], 2, 2)), [[null, null], [null, null]]);
});
