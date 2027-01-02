/* SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';

const fill = (s, v = {}) => s.replace(/\{(\w+)\}/g, (_, k) => v[k]);
globalThis.window = { LeiterrundeUI: { formatDate: (d) => d, l10n: () => ({ t: fill, n: (one, many, n) => (n === 1 ? one : many).replace('%n', n) }) } };
const { placeKey, similarity, similarPlaces, suggestions, usage, distance } = await import('../js/locations.mjs');

const ev = (start_date) => ({ start_date });
const places = [
	{ id: 1, name: 'Jugendhof Pallotti', address: 'Musterweg 1, 57368 Lennestadt', events: [ev('2026-07-20'), ev('2024-07-20')] },
	{ id: 2, name: 'Pfarrheim Christkönig', address: null, events: [ev('2026-12-01')] },
	{ id: 3, name: 'Haus Sonnenberg', address: null, events: [] },
];
const names = (list) => list.map(p => p.id);

test('spelling does not matter for the same place', () => {
	assert.equal(placeKey(' Köln,  Musterstr. 3 '), placeKey('koeln Musterstraße 3'));
	assert.equal(placeKey('Strand'), 'strand');
	assert.equal(similarity('jugendhof-pallotti', places[0]), 1);
});

test('typing errors, parts and towns lead to the saved place', () => {
	assert.equal(distance('pallotti', 'palotti'), 1);
	assert.deepEqual(names(similarPlaces('Jugendhof Palotti', places)), [1]);
	assert.deepEqual(names(similarPlaces('Pfarrheim Christkoenig, Saal', places)), [2]);
	assert.deepEqual(names(similarPlaces('Lennestadt', places)), [1]);
	assert.deepEqual(names(similarPlaces('Haus Eifelblick', places)), [], 'one common short word is not enough');
	assert.deepEqual(names(similarPlaces('Zeltplatz Biggesee', places)), []);
});

test('the list offers what fits, and without text the places used last', () => {
	assert.deepEqual(names(suggestions('', places)), [2, 1]);
	assert.deepEqual(names(suggestions('pal', places)), [1]);
	assert.deepEqual(names(suggestions('haus so', places)), [3]);
});

test('usage names the last and the next event', () => {
	assert.equal(usage(places[2], '2026-08-01'), 'No events yet');
	assert.equal(usage(places[0], '2026-08-01'), '2 events, last on 2026-07-20');
	assert.equal(usage(places[0], '2025-08-01'), '2 events, last on 2024-07-20, next on 2026-07-20');
});
