/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Which information is still missing, for one event and for all coming ones.
 */
const { h, put, toast, badge, formatDate, lrPageHeader, emptyState } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

/** key: [text, tab, section of the settings]. The keys come from EventGapsService. */
const GAPS = {
	location: [_t('Location'), 'settings', 'details'],
	description: [_t('Description'), 'settings', 'details'],
	leader: [_t('Someone in the team with the role "Leitung"'), 'overview', null],
	day_plan: [_t('Day plan'), 'schedule', null],
	fee: [_t('Price (enter 0 if it is free)'), 'settings', 'prices'],
	bank_account: [_t('Bank account for the fee. Until you choose one, no registration can be confirmed.'), 'settings', 'prices'],
	capacity: [_t('Number of places'), 'settings', 'registration'],
	reg_deadline: [_t('Registration deadline'), 'settings', 'registration'],
	age: [_t('Age range'), 'settings', 'registration'],
	flyer: [_t('Flyer'), 'settings', 'website'],
	confirmation: [_t('Confirmation email'), 'settings', 'confirmation'],
};

/** What the lists show for one key; a key from a newer server is left out. */
export function describe(key, placeholders = []) {
	const gap = GAPS[key];
	if (!gap) return null;
	const [name, tab, section] = gap;
	return { key, tab, section, optional: !['confirmation', 'bank_account'].includes(key),
		text: key === 'confirmation' ? _t('Confirmation email: nothing entered for {names}. Until then, families get the usual text.', { names: placeholders.map(p => '{' + p + '}').join(', ') }) : name };
}

/** "today", "tomorrow", "in 12 days"; dates as YYYY-MM-DD. */
export function daysUntil(day, today) {
	return Math.round((Date.parse(day + 'T00:00:00Z') - Date.parse(today + 'T00:00:00Z')) / 86400000);
}
const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const startsText = (day) => {
	const days = daysUntil(day, today());
	if (days < 0) return _t('running');
	return days === 0 ? _t('starts today') : _n('in %n day', 'in %n days', days);
};

const openCount = (row) => row.missing.length + (row.overdue || []).length;

/** The rows of one event. open(tab, section) leads to the place where the information is entered. */
function gapList(row, { eventId, api, canWrite, open, here = null, changed }) {
	const set = (key, needed) => async (ev) => {
		ev.target.disabled = true;
		try { changed(await api('/events/' + eventId + '/gaps', { method: 'PUT', json: { key, needed } })); }
		catch (er) { toast(er.message); ev.target.disabled = false; }
	};
	const items = row.missing.map(key => describe(key, row.placeholders)).filter(Boolean);
	const ignored = row.ignored.map(key => describe(key)).filter(Boolean);
	return [
		(row.overdue || []).length || items.length ? h('ul', { class: 'lr-tasks' },
			...(row.overdue || []).map(m => h('li', {}, h('span', {}, _t('Overdue since {date}: {label}', { date: formatDate(m.due_date), label: m.label })),
				h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => open('overview', null) }, _t('View')))),
			...items.map(g => h('li', {}, h('span', {}, g.text),
				canWrite && g.optional ? h('button', { class: 'lr-btn quiet', type: 'button', 'aria-label': _t('Not needed: {name}', { name: g.text }), onclick: set(g.key, false) }, _t('Not needed')) : null,
				canWrite && g.tab !== here ? h('button', { class: 'lr-btn secondary', type: 'button', 'aria-label': _t('Fill in: {name}', { name: g.text }), onclick: () => open(g.tab, g.section) }, _t('Fill in')) : null))) : null,
		ignored.length ? h('p', { class: 'lr-small lr-muted lr-gaps-ignored' }, _t('Not needed:'), ' ', ...ignored.flatMap((g, i) => [i ? ', ' : null, g.text,
			canWrite ? [' ', h('button', { class: 'lr-gaps-undo', type: 'button', 'aria-label': _t('Needed after all: {name}', { name: g.text }), onclick: set(g.key, true) }, _t('undo'))] : null].flat().filter(Boolean))) : null,
	].filter(Boolean);
}

/** For the overview of an event; null if nothing is missing. */
async function card({ e, api, canWrite, go }) {
	const box = h('div', {});
	const draw = (row) => put(box, ...(row.missing.length ? [] : [h('p', { class: 'lr-muted' }, _t('Everything is filled in.'))]),
		...gapList(row, { eventId: e.id, api, canWrite, open: go, here: 'overview', changed: draw }));
	const row = await api('/events/' + e.id + '/gaps');
	if (!row.missing.length && !row.ignored.length) return null;
	draw(row);
	return h('section', { class: 'lr-eventcard' }, h('h2', {}, _t('Missing information')), box);
}

/** All coming events. openEvent(id, tab, section) opens one of them. */
async function view(v, ME, { api, openEvent }) {
	const canWrite = !!ME.caps['events.write'];
	const [rows, behind] = await Promise.all([api('/gaps'),
		canWrite ? api('/template-changes').then(all => new Set(all.filter(r => r.template !== 'custom' && r.changes.some(c => c.missing)).map(r => +r.event.id))).catch(() => new Set()) : new Set()]);
	const list = h('div', {});
	const eventCard = (row) => {
		const el = h('section', { class: 'lr-eventcard' });
		const draw = () => {
			const count = openCount(row);
			put(el, h('div', { class: 'lr-gaps-head' },
				h('h2', {}, h('a', { href: '#/detail/' + row.id, onclick: (ev) => { ev.preventDefault(); openEvent(row.id, 'overview', null); } }, row.title)),
				badge(row.status),
				h('span', { class: 'lr-badge ' + (count ? 'warn' : 'ok') }, count ? _t('{n} open', { n: count }) : _t('Complete'))),
				h('p', { class: 'lr-small lr-muted' }, formatDate(row.start_date) + ' · ' + startsText(row.start_date)),
				behind.has(+row.id) ? h('p', { class: 'lr-small' }, _t('The template has information that is missing in this event.'), ' ',
					h('button', { class: 'lr-gaps-undo', type: 'button', onclick: () => openEvent(row.id, 'settings', 'template') }, _t('Take over from template'))) : null,
				...gapList(row, { eventId: row.id, api, canWrite, open: (tab, section) => openEvent(row.id, tab, section), changed: (next) => { Object.assign(row, next); draw(); } }));
		};
		draw();
		return el;
	};
	const open = rows.filter(openCount), complete = rows.filter(r => !openCount(r));
	put(list,
		...open.map(eventCard),
		rows.length ? null : emptyState(_t('No coming events.')),
		rows.length && !open.length ? h('p', { class: 'lr-muted' }, _t('Everything is filled in.')) : null,
		complete.length ? h('details', { class: 'lr-gaps-complete' }, h('summary', {}, _n('%n complete event', '%n complete events', complete.length)), ...complete.map(eventCard)) : null);
	put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/liste' }, '‹ ' + _t('Events')), title: _t('Open items'),
		lede: _t('What is still missing for the coming events, the next one first.') }), list);
}

window.LeiterrundeGaps = { card, view, openCount };
