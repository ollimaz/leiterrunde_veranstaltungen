/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

globalThis.window = { LeiterrundeUI: { formatDate: (d) => d, l10n: () => ({ t: (s, p = {}) => s.replace(/\{(\w+)\}/g, (m, k) => p[k] ?? m), n: (s) => s }) } };
const { noPhotos, photoState, consentRows, namesInText } = await import('../js/consents.mjs');

test('the answers are those of the server', () => {
	const php = readFileSync(new URL('../lib/Service/PhotoConsent.php', import.meta.url), 'utf8');
	assert.deepEqual([...php.matchAll(/const (?:PUBLIC|INTERNAL|NO) = '(\w+)'/g)].map(m => m[1]), window.LeiterrundeConsents.PHOTO_ANSWERS.map(a => a.id));
});

test('without an answer there are no photos', () => {
	assert.deepEqual([null, 'no', 'internal', 'public'].map(photo_consent => noPhotos({ photo_consent })), [true, true, false, false]);
	assert.equal(photoState({ photo_consent: 'public' }), null);
	assert.equal(photoState({ photo_consent: null })[0], 'missing');
	assert.equal(photoState({ photo_consent: 'no', status: 'cancelled' }), null);
});

test('details name old answers and survive unreadable data', () => {
	const photos = (r) => consentRows(r).rows[0][1];
	assert.match(photos({ photo_consent: 'internal', consents: '{"at":1,"photo_text":"ja"}' }), /Only internal.*ja/);
	assert.equal(photos({ photo_consent: null, consents: 'x' }), 'No answer');
	assert.equal(consentRows({ consents: '{"at":1}' }).rows[1][1], null);
});

test('placeholders without names are reported', () => {
	const all = { vorstand: { title: 'Vorstand', names: ['Anna A'] }, kasse: { title: 'Kasse', names: [] } };
	assert.deepEqual(namesInText('{Vorstand} {kasse} {xy} { nein }', all).problems, ['kasse', 'xy']);
	assert.deepEqual(namesInText('', all).available.map(a => a.key), ['vorstand', 'kasse']);
	assert.deepEqual(namesInText('{vorstand}', undefined), { available: [], problems: ['vorstand'] });
});
