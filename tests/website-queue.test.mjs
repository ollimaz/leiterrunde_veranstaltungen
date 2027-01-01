/* SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = { LeiterrundeUI: { lrLocale: () => 'en', l10n: () => ({ t: (s, p = {}) => s.replace(/\{(\w+)\}/g, (m, k) => p[k] ?? m), n: (s) => s }) } };
const { answerText, overall, waiting } = await import('../js/website-queue.mjs');
const NOW = 1800000000;
const state = (o = {}, n = {}) => ({ website: 'https://example.org', secret: true, events: [], deletions: [], texts: false, ...o, notices: { confirmed_at: NOW, total: 0, open: [], log: [{ at: NOW, ok: true, code: 200 }], ...n } });

test('the state says what is wrong', () => {
	assert.equal(overall(state(), NOW)[0], 'ok');
	assert.equal(overall(state({ secret: false }), NOW)[1], 'Not set up');
	assert.equal(overall(state({}, { log: [] }), NOW)[1], 'Not tried yet');
	assert.match(overall(state({}, { log: [{ ok: false, code: 401 }] }), NOW)[2], /signature/);
	assert.equal(overall(state({}, { confirmed_at: NOW - 3 * 86400 }), NOW)[0], 'fail');
	assert.match(answerText({ ok: false, code: 200 }), /instead of the plugin/);
	assert.match(answerText({ ok: false, code: 502 }), /502/);
});

test('everything that waits is listed', () => {
	const rows = waiting(state({ events: [{ title: 'Camp', since: 1, failed: true }], deletions: [{ event_id: 4, since: 2 }], texts: true },
		{ open: [{ event_id: 7, title: null, deleted: true, created_at: 3, until: 4 }, { event_id: null, title: null, deleted: false, created_at: 3, until: 4 }] }));
	assert.deepEqual(rows.map(r => r[1]), ['Event deleted', '–', 'Camp', '–', '–']);
	assert.deepEqual(waiting(state()), []);
});
