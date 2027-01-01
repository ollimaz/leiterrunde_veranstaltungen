/* SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = { LeiterrundeUI: { l10n: () => ({ t: (s) => s, n: (s) => s }) } };
const { publicNames, roleList, losing } = await import('../js/team.mjs');

test('only the people in charge are public unless the team was chosen', () => {
	const team = [{ person_name: 'Anna Muster', leader: true }, { person_name: 'Ben Beispiel', leader: false }, { leader: true }];
	assert.deepEqual(publicNames(team, 'leaders'), ['Anna Muster']);
	assert.deepEqual(publicNames(team, 'all'), ['Anna Muster', 'Ben Beispiel']);
	assert.deepEqual(publicNames(team, 'none'), []);
});

test('a renamed role keeps its people, a removed one is named before saving', () => {
	const rows = [{ name: ' Lagerleitung ', leader: true, was: 'Leitung' }, { name: '', leader: false, was: undefined }, { name: 'Kiosk', leader: false }];
	assert.deepEqual(roleList(rows), [{ name: 'Lagerleitung', leader: true, was: 'Leitung' }, { name: 'Kiosk', leader: false }]);
	const old = [{ name: 'Leitung', used: 2 }, { name: 'Küche', used: 3 }, { name: 'Fahrdienst', used: 0 }];
	assert.deepEqual(losing(old, rows).map(r => r.name), ['Küche']);
});
