/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Archiving finished events, and badges for how often someone took part.
 */
const { h, put, toast, field, formActions, formatDate, lrPageHeader, listView, itemCard } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const addDays = (day, n) => { const d = new Date(day + 'T12:00:00'); d.setDate(d.getDate() + n); return d.toISOString().slice(0, 10); };
const lastDay = (e) => (e.end_date && e.end_date > e.start_date ? e.end_date : e.start_date);

/* ---- Badges ---- */

const TIERS = [[20, 'platinum', _t('Platinum')], [10, 'gold', _t('Gold')], [5, 'silver', _t('Silver')], [3, 'bronze', _t('Bronze')]];

/** Which badge that many events are worth, and how many the next one needs. */
export function tier(count) {
	const i = TIERS.findIndex(([min]) => count >= min);
	const next = i === 0 ? null : TIERS[i < 0 ? TIERS.length - 1 : i - 1];
	return { key: i < 0 ? null : TIERS[i][1], name: i < 0 ? null : TIERS[i][2], next: next && { name: next[2], at: next[0] } };
}

function visitBadge(count) {
	if (!count) return null;
	const { key, name, next } = tier(count);
	return h('span', {
		class: 'lr-badge lr-visits' + (key ? ' ' + key : ''),
		title: [name, next ? _t('{badge} from {count} events', { badge: next.name, count: next.at }) : null].filter(Boolean).join(' · '),
	}, (key ? '★ ' : '') + _t('{count}× there', { count }));
}

const visitName = (x) => x.title + (x.title.includes(x.start_date.slice(0, 4)) ? '' : ' ' + x.start_date.slice(0, 4)) + (x.role ? ' (' + x.role + ')' : '');
const visitText = (visits) => ((visits || []).length
	? h('p', { class: 'lr-small lr-muted' }, _t('Was there: {events}', { events: visits.map(visitName).join(', ') })) : null);

/* ---- One event ---- */

/** For the list of open tasks of an event that is over. */
function task(milestones) {
	const m = milestones.find(x => x.kind === 'archive');
	if (!m) return _t('The event is over and can be archived.');
	if (m.due_date < today()) return _t('Could not be archived on {date}. Please check what is still open.', { date: formatDate(m.due_date) });
	return m.due_date <= addDays(today(), 30) ? _t('Will be archived on {date}. Its personal data is erased then.', { date: formatDate(m.due_date) }) : null;
}

/** Text for one CSV cell. Spreadsheets run cells that begin like a formula, and names come from the public form. */
export const csvCell = (v) => { const s = String(v ?? ''); return '"' + (/^[=+\-@\t\r]/.test(s) ? "'" + s : s).replace(/"/g, '""') + '"'; };

async function saveList(e, api) {
	const rows = (await api('/registrations?event_id=' + e.id)).filter(r => r.status === 'active').sort((a, b) => a.name.localeCompare(b.name));
	const lines = [[_t('Name'), _t('Birthdate'), _t('Street'), _t('City')], ...rows.map(r => [r.name, r.birthdate, r.guardian?.street, r.guardian?.city])];
	const url = URL.createObjectURL(new Blob(['\ufeff' + lines.map(l => l.map(csvCell).join(';')).join('\r\n')], { type: 'text/csv;charset=utf-8' }));
	h('a', { href: url, download: _t('Participants') + ' ' + e.title.replace(/[\\/:*?"<>|]/g, '-') + '.csv' }).click();
	setTimeout(() => URL.revokeObjectURL(url), 10000);
}

const points = (title, items) => h('div', {}, h('h4', {}, title), h('ul', { class: 'lr-archive-points' }, ...items.map(x => h('li', {}, x))));

async function settings(c, ctx) {
	const { e, api, saved } = ctx;
	const s = await api('/events/' + e.id + '/archive');
	const date = h('input', { type: 'date', min: addDays(lastDay(e) > today() ? lastDay(e) : today(), 1), value: s.planned || s.suggested });
	const act = (fn) => async (ev) => {
		ev.target.disabled = true;
		try { await fn(); } catch (er) { toast(er.message); } finally { ev.target.disabled = false; }
	};
	const save = act(async () => {
		await api('/events/' + e.id + '/milestones', { method: 'POST', json: { kind: 'archive', due_date: date.value } });
		toast(_t('Saved'), false);
		saved();
	});
	const stop = act(async () => {
		const m = (await api('/events/' + e.id + '/milestones')).find(x => x.kind === 'archive');
		if (m) await api('/events/' + e.id + '/milestones/' + m.id, { method: 'DELETE' });
		toast(_t('Saved'), false);
		saved();
	});
	const now = act(async () => {
		const unpaid = s.unpaid ? _n('%n registration is not paid yet. Its contact details are erased too.', '%n registrations are not paid yet. Their contact details are erased too.', s.unpaid) + '\n\n' : '';
		if (!confirm(unpaid + _t('Archive "{title}" now? The erased data cannot be brought back.', { title: e.title }))) return;
		await api('/events/' + e.id + '/archive', { method: 'POST', json: { unpaid_ok: s.unpaid > 0 } });
		toast(_t('Archived'), false);
		location.hash = '#/archiv';
	});
	const open = [
		s.pocket_money ? _n('%n child still has pocket money. Pay it out first.', '%n children still have pocket money. Pay it out first.', s.pocket_money) : null,
		s.unpaid ? _n('%n registration is not paid yet. Until then, the event is not archived automatically.', '%n registrations are not paid yet. Until then, the event is not archived automatically.', s.unpaid) : null,
	].filter(Boolean);
	put(c,
		h('p', {}, _t('An archived event disappears from the app and from the website. You find it in the archive, without the data of the families. This cannot be undone.')),
		h('div', { class: 'lr-archive-what' },
			points(_t('Erased'), [
				_t('Names, contact details and answers of all registrations, for example about allergies'),
				_t('Families that did not agree to being stored, if no other event needs them'),
				_t('Messages to families, pre-sale access and pocket money limits'),
			]),
			points(_t('Kept'), [
				_t('Title, date, place, costs, timeline and day plan without names'),
				_t('Payments and receipts in Finances, because they have to be kept by law'),
				_t('Folders and photos in Files. Photos are personal data: please delete there what you no longer need. The upload link for parents stops working.'),
				_n('"Was there" for the team and %n child whose family agreed to being stored', '"Was there" for the team and %n children whose families agreed to being stored', s.remembered),
			])),
		open.length ? h('ul', { class: 'lr-archive-open' }, ...open.map(x => h('li', {}, x))) : null,
		e.registration_details && s.participants ? h('p', {}, _t('Do you still need the list of participants, for example for subsidies? Save it before.'), ' ',
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: act(() => saveList(e, api)) }, _t('Save list (CSV)'))) : null,
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Archive automatically on'), date, 6, s.planned ? _t('Stands in the timeline.') : _t('Not planned yet.')),
			formActions(h('button', { class: 'lr-btn', type: 'button', onclick: save }, _t('Save date')),
				s.planned ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: stop }, _t('Do not archive automatically')) : null)),
		s.over ? h('p', {}, h('button', { class: 'lr-btn danger', type: 'button', disabled: s.pocket_money > 0, onclick: now }, _t('Archive now'))) : null);
}

/* ---- The archive ---- */

function archivedCard(e, api) {
	const box = h('div', {});
	const more = h('details', { class: 'lr-archive-more', ontoggle: async () => {
		if (!more.open || box.childNodes.length) return;
		try {
			const d = await api('/archive/' + e.id);
			const days = [...new Set(d.schedule.map(x => x.day))];
			put(box,
				h('p', {}, _n('%n participant', '%n participants', d.participants)),
				d.team.length ? h('p', {}, _t('Team') + ': ' + d.team.map(p => p.name + (p.role ? ' (' + p.role + ')' : '')).join(', ')) : null,
				...days.map(day => h('div', {}, h('strong', {}, formatDate(day)), h('ul', {}, ...d.schedule.filter(x => x.day === day)
					.map(x => h('li', {}, [x.start_time, x.title, x.location].filter(Boolean).join(' · ')))))));
		} catch (er) { more.open = false; toast(er.message); }
	} }, h('summary', {}, _t('Details')), box);
	return itemCard({
		title: e.title,
		meta: [formatDate(e.start_date) + (lastDay(e) !== e.start_date ? ' – ' + formatDate(e.end_date) : ''), e.location],
		sub: more,
	});
}

async function view(v, ME, { api }) {
	const { events, visits } = await api('/archive');
	const lv = listView({
		scope: 'archive',
		search: { placeholder: _t('Search events …'), text: e => [e.title, e.location, e.start_date].filter(Boolean).join(' ') },
		sorts: [
			{ key: 'date', label: _t('Date'), value: e => e.start_date || '' },
			{ key: 'title', label: _t('Title'), value: e => e.title || '' },
		],
		card: (e) => archivedCard(e, api),
		empty: _t('No archived events yet.'),
	});
	lv.setRows(events);
	const next = visits ? tier(visits.length).next : null;
	put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/liste' }, '‹ ' + _t('Events')), title: _t('Archive'), lede: _t('Finished events, without the data of the families.') }),
		visits ? h('section', { class: 'lr-eventcard lr-archive-me' }, h('h2', {}, _t('You were there')),
			visits.length ? [h('p', {}, visitBadge(visits.length)), h('ul', {}, ...visits.slice().reverse().map(x => h('li', {}, visitName(x))))]
				: h('p', { class: 'lr-muted' }, _t('Every event in whose team you were counts as soon as it is archived.')),
			next ? h('p', { class: 'lr-small lr-muted' }, _t('{badge} from {count} events', { badge: next.name, count: next.at })) : null) : null,
		lv.el);
}

window.LeiterrundeArchive = { visitBadge, visitText, task, settings, view };
