/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = { LeiterrundeUI: { l10n: () => ({ t: (s) => s, n: (s) => s }) } };
const { cleanFields, fieldKey, parseFields } = await import('../js/fields.mjs');

test('keys are made from the label and stay unique', () => {
	assert.equal(fieldKey('T-Shirt-Größe?', new Set()), 't_shirt_groesse');
	assert.equal(fieldKey('T-Shirt-Größe?', new Set(['t_shirt_groesse', 't_shirt_groesse_2'])), 't_shirt_groesse_3');
	assert.equal(fieldKey('Café', new Set()), 'cafe');
	assert.equal(fieldKey('2027 dabei?', new Set()), 'field_2027_dabei');
	assert.equal(fieldKey('Żółć 🎉', new Set()).match(/^[a-z0-9_]{1,50}$/)?.length, 1);
	assert.equal(fieldKey('🎉', new Set()), 'field');
	assert.ok(fieldKey('sehr '.repeat(40), new Set()).length <= 50);
});

test('a stored key survives a new label', () => {
	assert.deepEqual(cleanFields([{ key: 'swim', label: ' Kann schwimmen ', type: 'text' }]),
		[{ key: 'swim', label: 'Kann schwimmen', type: 'text', required: false }]);
});

test('a new field never replaces a shared or an own one by accident', () => {
	const fields = cleanFields([{ label: 'Essen', type: 'text' }, { key: 'essen', label: 'Essen', type: 'text' }], ['essen_2']);
	assert.deepEqual(fields.map(f => f.key), ['essen_3', 'essen']);
});

test('the website refuses double keys, so the second one gets a new key', () => {
	assert.deepEqual(cleanFields([{ key: 'a', label: 'A', type: 'text' }, { key: 'a', label: 'B', type: 'text' }]).map(f => f.key), ['a', 'b']);
});

test('choices lose empty lines and doubles, other kinds have none', () => {
	assert.deepEqual(cleanFields([{ key: 's', label: 'S', type: 'select', options: ['ja ', '', 'nein', 'ja'] }])[0].options, ['ja', 'nein']);
	assert.equal('options' in cleanFields([{ key: 's', label: 'S', type: 'text', options: ['ja'] }])[0], false);
});

test('an incomplete field is named by its position', () => {
	assert.throws(() => cleanFields([{ key: 'a', label: 'A', type: 'text' }, { label: ' ', type: 'text' }]), { index: 1 });
	assert.throws(() => cleanFields([{ label: 'A', type: 'select', options: [' '] }]), { index: 0 });
});

test('stored fields are read from JSON or a list', () => {
	assert.deepEqual(parseFields('[{"key":"a"}]'), [{ key: 'a' }]);
	assert.deepEqual(parseFields([{ key: 'a' }]), [{ key: 'a' }]);
	for (const nothing of [null, undefined, '', '{broken', 'null']) assert.deepEqual(parseFields(nothing), []);
});
