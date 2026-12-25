/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { parseCents, project, refusal, refusesMore, spendable, dayOf } from '../js/kasse.mjs';

const TODAY = '2027-07-15';
const state = (more = {}) => ({
	today: TODAY, daily_limit: 500, limits: [], recent: [],
	children: [{ id: 1, name: 'Mia Muster', active: true, balance: 2000, spent: 100 }, { id: 2, name: 'Ben Beispiel', active: true, balance: 300, spent: 0 }], ...more,
});
const sale = (request_id, id, total, more = {}) => ({ type: 'purchases', day: TODAY, at: 100, done: false, error: null, body: { request_id, registration_id: id, total, items: [] }, ...more });

test('amounts are read exactly', () => {
	assert.deepEqual(['5', '2,5', '2.50', ' 19,99 ', '0,07'].map(parseCents), [500, 250, 250, 1999, 7]);
	assert.deepEqual(['', '-5', '1,234', 'abc', '1.000,00', '5€'].map(parseCents), [null, null, null, null, null, null]);
});

test('unsent sales count for balance and limit', () => {
	const mia = project(state(), [sale('a', 1, 250)], TODAY).children.get(1);
	assert.deepEqual([mia.balance, mia.spent, spendable(mia)], [1750, 350, 150]);
	assert.equal(refusal(mia, 200), 'limit');
	assert.equal(refusal(mia, 150), null);
	assert.equal(refusal(mia, 1800), 'balance');
});

test('a refused booking does not count', () => {
	assert.equal(project(state(), [sale('a', 1, 250, { error: 'no' })], TODAY).children.get(1).balance, 2000);
});

test('a booking that arrived although the answer got lost counts once', () => {
	const s = state({ recent: [{ id: 9, request_id: 'a', registration_id: 1, kind: 'purchase', amount: -250, day: TODAY, items: [], created_at: 100, reverses_id: null, reversed: false }] });
	const p = project(s, [sale('a', 1, 250)], TODAY);
	assert.equal(p.children.get(1).balance, 2000);
	assert.equal(p.recent.length, 1);
});

test('subtracting money ignores the daily limit, taking it back restores it', () => {
	const out = { type: 'money', day: TODAY, at: 1, body: { request_id: 'm', kind: 'payout', entries: [{ registration_id: 1, amount: 800 }, { registration_id: 2, amount: 300 }] } };
	let p = project(state(), [out], TODAY);
	assert.deepEqual([p.children.get(1).balance, p.children.get(1).spent, p.children.get(2).balance], [1200, 100, 0]);
	const back = { type: 'reversals', day: TODAY, at: 2, body: { request_id: 'm', registration_id: 2 }, undo: { kind: 'payout', amount: -300, day: TODAY } };
	p = project(state(), [out, back], TODAY);
	assert.deepEqual([p.children.get(1).balance, p.children.get(2).balance], [1200, 300]);
	assert.equal(p.recent.find(b => b.registration_id === 2).reversed, true);
});

test('taking back a sale frees the limit again, also twice sent', () => {
	const back = { type: 'reversals', day: TODAY, at: 2, body: { request_id: 'a', registration_id: 1 }, undo: { kind: 'purchase', amount: -250, day: TODAY } };
	const mia = project(state(), [sale('a', 1, 250), back, back], TODAY).children.get(1);
	assert.deepEqual([mia.balance, mia.spent], [2000, 100]);
});

test('limits for one day replace the usual one', () => {
	const limits = (mode, amount, day = TODAY) => ({ type: 'limits', body: { registration_ids: [1], day, mode, amount } });
	const mia = (...ops) => project(state(), ops, TODAY).children.get(1);
	assert.equal(mia(limits('amount', 1500)).limit, 1500);
	assert.equal(mia(limits('none', null)).limit, null);
	assert.equal(mia(limits('amount', 1500), limits('usual', null)).limit, 500);
	assert.equal(mia(limits('amount', 1500, '2027-07-16')).limit, 500);
});

test('without internet a new day starts at midnight', () => {
	const mia = project(state(), [sale('a', 1, 250)], '2027-07-16').children.get(1);
	assert.deepEqual([mia.balance, mia.spent], [1750, 0]);
	assert.equal(dayOf(state(), new Date(2027, 6, 14)), TODAY, 'a slow clock does not go back');
	assert.equal(dayOf(state(), new Date(2027, 6, 16, 0, 5)), '2027-07-16');
});

test('a product is grayed out as soon as one more of it does not fit', () => {
	const limited = { active: true, balance: 2000, spent: 100, limit: 500 }, poor = { active: true, balance: 300, spent: 0, limit: null };
	assert.equal(refusesMore(limited, 250, 150), null);
	assert.equal(refusesMore(limited, 250, 151), 'limit');
	assert.equal(refusesMore(poor, 200, 100), null);
	assert.equal(refusesMore(poor, 200, 101), 'balance');
	assert.equal(refusesMore(null, 9999, 100), null);
});
