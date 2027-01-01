/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
const { mountApp, h, badge, toast, formatDate, formatMoney, put, lrPageHeader, lrFigures, field, formActions, emptyState, checkField, personPicker, lrLocale, listView, persistForm, menuButton, combobox, BADGE_LABELS, itemCard } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const APP = 'leiterrunde_veranstaltungen';

const NAV = [
	{ route: '#/liste', label: _t('Events'), cap: 'events.read', icon: 'calendar' },
	{ route: '#/termine', label: _t('Termine'), cap: 'events.read', icon: 'clock' },
	{ route: '#/anmeldungen', label: _t('Registrations'), cap: 'registrations.read', icon: 'clipboard' },
	{ route: '#/familien', label: _t('Families'), cap: ['families.read', 'presale.verify'], icon: 'people' },
	{ route: '#/einstellungen', label: _t('Settings'), cap: ['events.write', 'messages.send'], icon: 'list' },
];

const localDate = (d = new Date()) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
const tsDate = (ts) => localDate(new Date(ts * 1000));
const presaleIsActive = (e) => !!(e.presale_enabled && e.presale_until && e.presale_until >= localDate());
const presaleBadge = (e) => {
	if (!e.presale_enabled) return null;
	const active = presaleIsActive(e);
	return h('span', { class: 'lr-badge ' + (active ? 'info' : 'warn') },
		active ? _t('Pre-sale until {date}', { date: formatDate(e.presale_until) }) : _t('Pre-sale ended'));
};
/** What is unusual about the event on the website, for the list of events. */
const websiteBadges = (e) => [
	{ off: _t('Not on the website'), tag: _t('Only with tag: {tags}', { tags: e.web_tags || '' }) }[e.web_visibility],
	e.reg_off_at && e.web_visibility !== 'off' ? _t('Without registration') : null,
].map(text => (text ? h('span', { class: 'lr-badge missing' }, text) : null));
/** Turned down by the team before it was ever confirmed. */
const isDeclined = (r) => r.status === 'cancelled' && +r.declined === 1;
const registrationBadge = (r) => r.status === 'pending' || r.status === 'waitlisted'
	? h('span', { class: 'lr-badge pending' }, r.status === 'pending' ? _t('Not confirmed yet') : _t('Waiting list'))
	: (isDeclined(r) ? h('span', { class: 'lr-badge cancelled' }, _t('Rejected')) : badge(r.status === 'active' ? 'aktiv' : 'cancelled'));

/* ---- Registration state and ticket types ---- */

const toLocalInput = (ts) => { if (!ts) return ''; const d = new Date(ts * 1000); return localDate(d) + 'T' + d.toTimeString().slice(0, 5); };
const fromLocalInput = (v) => (v ? Math.floor(new Date(v).getTime() / 1000) : null);
const formatDateTime = (ts) => formatDate(tsDate(ts)) + ', ' + new Date(ts * 1000).toTimeString().slice(0, 5);
const TICKET_LABELS = { regular: _t('Regular'), sibling: _t('Additional sibling'), member: _t('Member') };
const ticketName = (r) => r.ticket_label || r.label || TICKET_LABELS[r.ticket_id || r.id] || TICKET_LABELS.regular;
const eventTickets = (e) => { try { return JSON.parse(e.tickets || '[]') || []; } catch { return []; } };
const GROUP_OWN = '@own';
const groupName = (g) => (g === GROUP_OWN ? _t('Own association') : g);
const actorName = (u) => (u === '@member-list' ? _t('member list') : u);

/* ---- What is known about a registered person ---- */

const ageRangeText = (e) => {
	const [min, max] = [e.age_min ?? null, e.age_max ?? null];
	if (min === null && max === null) return '';
	if (max === null) return _t('from {min} years', { min });
	if (min === null) return _t('up to {max} years', { max });
	return min === max ? _t('{min} years', { min }) : _t('{min} to {max} years', { min, max });
};
const ageText = (r) => (r.age === null || r.age === undefined ? null : _n('%n year old', '%n years old', r.age));
const ageBadge = (r, e) => (r.age_warning ? h('span', { class: 'lr-badge warn', title: e ? _t('Intended for: {range}. The age on the first day counts.', { range: ageRangeText(e) }) : null },
	r.age_warning === 'young' ? _t('Too young') : _t('Too old')) : null);

/** Answers to the event's questions, labelled like in the form. */
function registrationAnswers(r, e) {
	let data = {}, fields = [];
	try { data = JSON.parse(r.data || '{}') || {}; } catch { /* unreadable answers are left out */ }
	try { fields = JSON.parse((e && e.reg_fields) || '[]') || []; } catch { /* the keys are shown instead */ }
	const known = new Map(fields.map(f => [f.key, f]));
	const show = (v, f) => {
		if (f && f.type === 'checkbox') return v && v !== '0' ? _t('Yes') : _t('No');
		if (f && f.type === 'date' && /^\d{4}-\d\d-\d\d$/.test(v)) return formatDate(v);
		return typeof v === 'object' ? JSON.stringify(v) : String(v);
	};
	const keys = [...known.keys()].filter(k => k in data).concat(Object.keys(data).filter(k => !known.has(k)));
	return keys.filter(k => data[k] !== null && data[k] !== '').map(k => [known.has(k) ? known.get(k).label : k, show(data[k], known.get(k))]);
}

const mailLink = (v) => (v ? h('a', { href: 'mailto:' + v }, v) : null);
const telLink = (v) => (v ? h('a', { href: 'tel:' + v.replace(/[^\d+]/g, '') }, v) : null);
const lineBreaks = (...items) => { const list = items.filter(Boolean); return list.length ? list.flatMap((x, i) => (i ? [h('br', {}), x] : [x])) : null; };
const membershipText = (m) => (m ? [MEMBER_LABELS[m.status] || m.status, groupName(m.group_name), m.member_number ? _t('Member no. {number}', { number: m.member_number }) : null].filter(Boolean).join(' · ') : null);

/** Verified members first, then those whose membership still has to be checked, then everyone else. */
const memberRank = (r) => (r.membership && r.membership.status === 'verified' ? 0 : (r.membership && r.membership.status === 'pending') || r.ticket_id === 'member' ? 1 : 2);
/** Members first, each group in the order in which the registrations came in. */
const membersFirst = (a, b) => memberRank(a) - memberRank(b) || (a.created_at || 0) - (b.created_at || 0) || a.id - b.id;
const memberRankBadge = (r) => (r.membership === undefined ? null : [
	h('span', { class: 'lr-badge ok' }, _t('Verified member')),
	h('span', { class: 'lr-badge warn', title: _t('The membership has not been verified yet.') }, _t('Unverified member')),
][memberRank(r)] || null);

/**
 * Ask for a text in a dialog. Resolves with the text, which may be empty, or with null if the user goes back.
 * Without `lines` it is a single line.
 */
function askText({ title, text = null, label, hint = null, value = '', max, lines = 0, submit, danger = false }) {
	return new Promise((resolve) => {
		const id = 'lr-ask-' + Date.now();
		const inp = h(lines ? 'textarea' : 'input', { id, maxlength: max, ...(lines ? { rows: lines } : { type: 'text' }) });
		inp.value = value;
		const box = h('dialog', { class: 'lr lr-ask', 'aria-labelledby': id + '-title' }, h('form', { method: 'dialog', onsubmit: () => { box.returnValue = 'ok'; } },
			h('h3', { id: id + '-title' }, title),
			text ? h('p', {}, text) : null,
			h('label', { class: 'lr-flabel', for: id }, label), inp,
			hint ? h('p', { class: 'lr-small lr-muted' }, hint) : null,
			formActions(h('button', { class: 'lr-btn' + (danger ? ' danger' : ''), type: 'submit', value: 'ok' }, submit),
				h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => box.close('') }, _t('Back')))));
		box.addEventListener('close', () => { box.remove(); resolve(box.returnValue === 'ok' ? inp.value.trim() : null); });
		document.body.append(box);
		box.showModal();
		inp.focus();
	});
}

const REASON_MAX = 500;
/** Both resolve with true if something was saved. */
async function rejectMembership(api, m, name) {
	const reason = await askText({
		title: _t('Reject the membership of {name}?', { name }),
		text: _t('Open registrations stay, but without the member price. The family gets an email about it.'),
		label: _t('Reason (optional)'), hint: _t('The family reads this text in the email.'), max: REASON_MAX, lines: 4, submit: _t('Reject'), danger: true,
	});
	if (reason === null) return false;
	await api('/memberships/' + m.id + '/reject', { method: 'POST', json: { reason } });
	return true;
}
async function changeMemberNumber(api, m, name) {
	const number = await askText({ title: _t('Change the member number of {name}', { name }), label: _t('Member number'), value: m.member_number || '', max: 50, submit: _t('Save') });
	if (number === null || number === (m.member_number || '')) return false;
	await api('/memberships/' + m.id, { method: 'PUT', json: { member_number: number } });
	return true;
}

/** Titled groups of label and value. Empty values and groups are left out. */
const factGroups = (groups) => h('div', { class: 'lr-reg-groups' }, ...groups
	.map(([title, rows]) => [title, rows.filter(([, v]) => v !== null && v !== undefined && v !== '')]).filter(([, rows]) => rows.length)
	.map(([title, rows]) => h('section', { class: 'lr-reg-group' }, h('h5', {}, title),
		h('dl', { class: 'lr-pcard-dl' }, ...rows.flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, ...(Array.isArray(v) ? v : [v]))])))));

/** Everything known about a registration. The server only sends what this user may see. */
function registrationDetails(r, e, siblings = [], family = false) {
	const g = r.guardian;
	const groups = [
		[_t('Person'), [
			[_t('Age on the first day'), ageText(r)],
			[_t('Birthdate'), r.birthdate ? formatDate(r.birthdate) : null],
			[_t('Membership'), membershipText(r.membership)],
			[_t('Took part before'), r.visits ? _n('%n event', '%n events', r.visits) : null],
			[_t('Registered together with'), siblings.map(s => s.name).join(', ') || null],
		]],
		[_t('Contact'), [
			[_t('Parent/guardian'), g ? g.name : null],
			[_t('Email'), mailLink(r.email || (g && g.email))],
			[_t('Phone'), g ? lineBreaks(telLink(g.mobile), g.phone !== g.mobile ? telLink(g.phone) : null) || telLink(r.phone) : telLink(r.phone)],
			[_t('Address'), g ? lineBreaks(g.street, g.city) : null],
			...(g ? g.emergency_contacts : []).map(c => [_t('Emergency contact'), lineBreaks(c.name, telLink(c.phone))]),
		]],
		[_t('Answers'), registrationAnswers(r, e)],
		[_t('Consent'), window.LeiterrundeConsents.facts(r)],
		[_t('Registration'), [
			[_t('Received on'), r.created_at ? formatDateTime(r.created_at) : null],
			[_t('Ticket'), ticketName(r)],
			[_t('Price'), r.price !== null && r.price !== undefined ? formatMoney(r.price) : null],
			[_t('Registered twice?'), (r.double_of || []).length ? _t('This child is registered more than once for this event. Cancel the registration that is not needed.') : null],
			[isDeclined(r) ? _t('Reason for the rejection') : _t('Reason for the cancellation'), r.status === 'cancelled' ? r.cancel_reason : null],
			[_t('Payment reference'), r.payment_ref],
			[_t('Obligation'), r.obligation_id ? '#' + r.obligation_id : null],
		]],
	];
	return [factGroups(groups),
		family && g && r.guardian_id ? h('a', { href: '#/familie/' + r.guardian_id }, _t('Open family')) : null];
}

/** The price, null for free events and for people without a place. */
const amountDue = (r, e) => {
	const amount = +(r.price ?? (e && e.fee) ?? 0);
	return amount > 0 && !['cancelled', 'waitlisted'].includes(r.status) ? amount : null;
};
const isUnpaid = (r, e) => r.status !== 'pending' && r.payment_state === 'open' && amountDue(r, e) !== null;

/** One line per person: click to see everything. `open` remembers the ids of the open rows. */
const doubleBadge = (r) => ((r.double_of || []).length ? h('span', { class: 'lr-badge warn', title: _t('This child is registered more than once for this event.') }, _t('Registered twice?')) : null);
function registrationRow(r, e, { info = [], badges = [], actions = [], siblings = [], open = new Set(), family = false }) {
	if (r.limited) return h('li', { class: 'lr-reg' }, h('div', { class: 'lr-reg-head' },
		h('div', { class: 'lr-reg-plain' }, h('span', { class: 'lr-reg-name' }, r.name), h('span', { class: 'lr-small lr-muted' }, info.filter(Boolean).join(' · '))),
		h('div', { class: 'lr-reg-side' }, ...badges, ...actions)));
	const id = 'lr-reg-' + r.id;
	const amount = amountDue(r, e);
	const body = h('div', { class: 'lr-reg-body', id });
	const btn = h('button', { class: 'lr-reg-toggle', type: 'button', 'aria-controls': id, onclick: () => { open.has(r.id) ? open.delete(r.id) : open.add(r.id); draw(); } },
		h('span', { class: 'lr-reg-name' }, r.name),
		h('span', { class: 'lr-small lr-muted' }, [ageText(r), ...info].filter(Boolean).join(' · ')));
	const draw = () => {
		const on = open.has(r.id);
		btn.setAttribute('aria-expanded', String(on));
		body.hidden = !on;
		if (on && !body.childNodes.length) body.append(...registrationDetails(r, e, siblings, family).filter(Boolean));
	};
	draw();
	return h('li', { class: 'lr-reg' + (r.status === 'cancelled' ? ' is-cancelled' : '') },
		h('div', { class: 'lr-reg-head' }, btn,
			h('div', { class: 'lr-reg-side' }, memberRankBadge(r), doubleBadge(r), ageBadge(r, e), window.LeiterrundeConsents.photoBadge(r), ...badges,
				amount !== null ? h('span', { class: 'lr-reg-amount' }, formatMoney(amount)) : null,
				amount !== null && (r.status !== 'pending' || r.payment_state !== 'open') ? h('span', { class: 'lr-badge ' + r.payment_state }, r.payment_state === 'open' ? _t('Unpaid') : BADGE_LABELS[r.payment_state]) : null,
				...actions)),
		body);
}
const siblingsOf = (r, rows) => (r.booking_id ? rows.filter(o => o.id !== r.id && +o.event_id === +r.event_id && o.booking_id === r.booking_id) : []);

/** Like the server: during the pre-sale, pending registrations wait behind the members and take no place yet. */
const takenPlaces = (e, regs) => regs.filter(r => r.status === 'active' || (r.status === 'pending' && !presaleIsActive(e))).length;

/** [badge class, short label, explanation] of the registration right now. */
function registrationState(e, taken, waiting = 0) {
	if (e.status !== 'published') return ['missing', _t('Not published'), _t('Publish the event so that the website can accept registrations.')];
	if (e.web_visibility === 'off') return ['missing', _t('Not on the website'), _t('The website does not show the event, so nobody can register there.')];
	if (e.reg_off_at) return ['missing', _t('Switched off'), _t('The website shows no registration for this event.')];
	if (e.reg_paused_at) return ['warn', _t('Paused'), _t('Paused since {time}. The website accepts no registrations.', { time: formatDateTime(e.reg_paused_at) })];
	if (e.reg_start_at && e.reg_start_at * 1000 > Date.now()) return ['info', _t('Not open yet'), _t('Opens on {time}.', { time: formatDateTime(e.reg_start_at) })];
	if (e.reg_deadline && e.reg_deadline < localDate()) return ['cancelled', _t('Closed'), _t('The registration deadline was {date}.', { date: formatDate(e.reg_deadline) })];
	if (e.capacity && taken >= e.capacity) return ['warn', _t('Full'), _t('All {cap} places are taken. New registrations go on the waiting list.', { cap: e.capacity })];
	if (e.capacity && waiting) return ['warn', _t('Places free'), _t('{free} places are free and {waiting} are on the waiting list. Move them up in the list below. Until then, new registrations also go on the waiting list.', { free: e.capacity - taken, waiting })];
	return ['ok', _t('Open'), e.reg_deadline ? _t('Open until {date}.', { date: formatDate(e.reg_deadline) }) : _t('Open without a deadline.')];
}

async function viewListe(v, ME, { api }) {
	const [events, open] = await Promise.all([api('/events'),
		api('/gaps').then(rows => rows.reduce((sum, row) => sum + window.LeiterrundeGaps.openCount(row), 0)).catch(() => 0)]);
	const canWrite = ME.caps['events.write'];
	const lv = listView({
		scope: 'events',
		search: { placeholder: _t('Search events …'), text: e => [e.title, e.location].filter(Boolean).join(' ') },
		filters: [
			{ key: 'status', label: _t('Status'), options: [{ value: '', label: _t('All') }, ...['draft', 'published', 'cancelled'].map(s => ({ value: s, label: BADGE_LABELS[s] || s }))],
				apply: (e, val) => e.status === val },
		],
		sorts: [
			{ key: 'date', label: _t('Date'), value: e => e.start_date || '' },
			{ key: 'title', label: _t('Title'), value: e => e.title || '' },
		],
		card: (e) => itemCard({
			title: e.title,
			href: '#/detail/' + e.id,
			trailing: badge(e.status),
			meta: [formatDate(e.start_date), e.location].filter(Boolean).join(' · '),
			sub: h('div', {}, ...[e.sync_pending ? badge('pending') : null, presaleBadge(e), ...websiteBadges(e)].filter(Boolean).flatMap((b, i) => (i ? [' ', b] : [b]))),
		}),
		empty: _t('No events.'),
	});
	lv.setRows(events);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Events'), title: _t('Events'),
			actions: [h('a', { class: 'lr-btn quiet', href: '#/offen' }, open ? _t('Open items ({n})', { n: open }) : _t('Open items')),
				h('a', { class: 'lr-btn quiet', href: '#/archiv' }, _t('Archive')),
				canWrite ? h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/neu' }, _t('New event')) : null].filter(Boolean) }),
		lv.el);
}

function eventForm(v, ME, { api }) {
	const titleI = h('input', {}), start = h('input', { type: 'date' }), end = h('input', { type: 'date' }),
		loc = h('input', {}), desc = h('textarea', { rows: 3 });
	const templateSel = h('select', {}, h('option', { value: '' }, _t('No template')));
	const templateHint = h('p', { class: 'lr-small lr-muted' }, _t('Template defaults are applied automatically. Explicitly entered values win.'));
	let templates = [];
	let endAuto = false, defaultFields = '[]';
	const addDays = (dateStr, days) => {
		const d = new Date(dateStr + 'T00:00:00');
		d.setDate(d.getDate() + days);
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
	};
	const templateSummary = (tpl) => [
		tpl.duration_days !== null ? (tpl.duration_days === 0 ? _t('one day') : _t('{days} days', { days: tpl.duration_days + 1 })) : null,
		tpl.capacity !== null ? _t('{count} places', { count: tpl.capacity }) : null,
		tpl.fee !== null ? formatMoney(tpl.fee) : null,
		(tpl.milestones || []).length ? _n('%n timeline entry', '%n timeline entries', (tpl.milestones || []).length) : null,
	].filter(Boolean).join(' · ');
	const selectedTemplate = () => templates.find(t => t.id === templateSel.value);
	const showTemplateHint = () => {
		const tpl = selectedTemplate();
		templateHint.textContent = tpl ? (templateSummary(tpl) || tpl.label) : _t('Template defaults are applied automatically. Explicitly entered values win.');
	};
	const applyTemplate = (silent = false) => {
		const tpl = selectedTemplate();
		if (!tpl) { if (!silent) toast(_t('Please select a template')); return; }
		const startDate = start.value;
		if (!titleI.value && tpl.title_suggestion) {
			const ref = startDate || new Date().getFullYear() + '-01-01';
			titleI.value = tpl.title_suggestion.replace('%Y', ref.slice(0, 4)).replace('%m', ref.slice(5, 7));
		}
		if (startDate && tpl.duration_days !== null) { end.value = addDays(startDate, tpl.duration_days); endAuto = true; }
		if (!silent) toast(_t('Template applied'), false);
	};
	api('/events/templates').then(ts => {
		templates = ts.filter(t => t.id !== 'custom');
		for (const tpl of templates) templateSel.append(h('option', { value: tpl.id }, tpl.label));
	}).catch(() => {});
	templateSel.addEventListener('change', () => { showTemplateHint(); applyTemplate(true); });
	end.addEventListener('input', () => { endAuto = false; });
	start.addEventListener('change', () => {
		const tpl = selectedTemplate();
		if (!tpl || !start.value) return;
		if ((endAuto || !end.value) && tpl.duration_days !== null) end.value = addDays(start.value, tpl.duration_days);
	});
	api('/settings').then(s => { defaultFields = s.default_reg_fields || '[]'; }).catch(() => {});
	const templateControl = h('span', {}, templateSel, ' ', h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => applyTemplate(false) }, _t('Apply')));
	const form = h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Template'), templateControl, 6), field(_t('Template defaults'), templateHint, 6),
		field(_t('Title'), titleI, 8), field(_t('Location'), loc, 4),
		field(_t('Start'), start, 3), field(_t('End'), end, 3),
		field(_t('Description'), desc, 12),
		h('p', { class: 'lr-f col-12 lr-small lr-muted' }, _t('Prices, places, deadlines and pre-sale follow in the next step, in the event under "Settings".')),
		formActions(h('button', { class: 'lr-btn', onclick: async () => {
			try {
				const json = { title: titleI.value, start_date: start.value, template: templateSel.value || null, end_date: end.value || null, location: loc.value || null, description: desc.value || null };
				if (!json.template) json.reg_fields = defaultFields;
				const e = await api('/events', { method: 'POST', json });
				draft.clear(); toast(_t('Created'), false);
				Object.assign(detailView, { event: +e.id, tab: 'settings', section: 'registration' });
				location.hash = '#/detail/' + e.id;
			} catch (e) { toast(e.message); }
		} }, _t('Create')),
		h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/liste' }, _t('Cancel'))));
	const draft = persistForm(form, APP + '.event-new');
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Events'), title: _t('New event') }), form);
}

/** How the event stands on the website: badge class, label, error text. */
function websiteState(e) {
	const status = String(e.last_sync_status || '');
	if (status.toLowerCase().startsWith('error')) return ['fail', _t('Sending failed'), status.replace(/^error:\s*/i, '')];
	if (!status) return ['missing', _t('Not published'), null];
	if (e.sync_pending) return ['warn', _t('Changes not sent yet'), null];
	return ['ok', { off: _t('Hidden on the website'), tag: _t('On the website with tag') }[e.web_visibility] || _t('On the website'), null];
}

/** "24.–31. Juli 2027": repeats only the parts that differ. */
function formatDateRange(start, end) {
	if (!start) return '';
	const day = (d) => new Date(d + 'T00:00:00');
	return new Intl.DateTimeFormat(lrLocale(), { day: 'numeric', month: 'long', year: 'numeric' }).formatRange(day(start), day(end || start));
}

/** The open tab and settings section survive a reload of the event page. */
const detailView = { event: null, tab: 'overview', section: null };

async function viewDetail(v, ME, { api, coreApi }) {
	const id = location.hash.split('/')[2];
	const e = await api('/events/' + id);
	const canWrite = ME.caps['events.write'];
	if (detailView.event !== +e.id) Object.assign(detailView, { event: +e.id, tab: 'overview', section: null });
	const tabs = h('div', { class: 'lr-tabs' });
	const content = h('div', {});
	const ctx = { e, ME, api, coreApi, canWrite, canVerifyPresale: !!ME.caps['presale.verify'], mayLeave: () => true };
	const readsRegs = !!ME.caps['registrations.read'];
	const inTeam = !!e.registration_details; // everyone else only sees the names
	const defs = [
		['overview', _t('Overview'), overviewTab],
		['schedule', _t('Day plan'), window.LeiterrundeSchedule.tab],
		readsRegs ? ['registrations', _t('Registrations'), inTeam ? regsTab : namesTab] : null,
		inTeam && ME.caps['messages.send'] ? ['messages', _t('Messages'), mailsTab] : null,
		['money', _t('Money'), moneyTab],
		e.kiosk_enabled && ME.caps['kiosk.sell'] ? ['kiosk', _t('Kiosk'), window.LeiterrundeKiosk.tab] : null,
		['settings', _t('Settings'), settingsTab],
	].filter(Boolean);
	const show = (id) => {
		const [key, , draw] = defs.find(d => d[0] === id) || defs[0];
		detailView.tab = key;
		ctx.mayLeave = () => true;
		renderHead();
		const box = h('div', {}); // its own box, so that a slow answer never lands in another tab
		put(content, box);
		for (const b of tabs.children) {
			b.className = b.dataset.tab === key ? 'active' : '';
			b.setAttribute('aria-current', b.dataset.tab === key ? 'page' : 'false');
		}
		draw(box, ctx).catch(er => toast(er.message));
	};
	/** Opens a tab, and in the settings one of the sections. Asks first if there is something unsaved. */
	ctx.go = (tab, section = null) => {
		if (!ctx.mayLeave()) return;
		if (section) detailView.section = section;
		show(tab);
	};
	ctx.onSaved = () => renderHead();
	for (const [key, label] of defs) tabs.append(h('button', { type: 'button', 'data-tab': key, onclick: () => ctx.go(key) }, label));
	const del = async () => {
		if (!confirm(_t('Delete event "{title}"? This cannot be undone.', { title: e.title }))) return;
		try { await api('/events/' + id, { method: 'DELETE' }); toast(_t('Deleted'), false); location.hash = '#/liste'; }
		catch (er) { toast(er.message); }
	};
	const publish = async () => {
		try {
			const r = await api('/events/' + id + '/publish', { method: 'POST', json: {} });
			toast(r.ok ? _t('Published') : (_t('Sync error: ') + r.error), !r.ok);
			viewDetail(v, ME, { api, coreApi });
		} catch (er) { toast(er.message); }
	};
	ctx.publish = publish;
	const head = h('div', { class: 'lr-eventhead' });
	const renderHead = () => {
		const [cls, label, error] = websiteState(e);
		const online = cls === 'ok';
		put(head, lrPageHeader({
			kicker: h('a', { class: 'lr-eventback', href: '#/liste' }, '‹ ' + _t('Events')),
			title: e.title,
			lede: [formatDateRange(e.start_date, e.end_date), e.location].filter(Boolean).join(' · '),
			actions: [
				h('span', {
					class: 'lr-badge ' + cls,
					title: e.last_pushed_at ? _t('Last sent on {time}', { time: formatDateTime(e.last_pushed_at) }) : null,
				}, label),
				canWrite && !online ? h('button', { class: 'lr-btn', onclick: publish }, e.last_sync_status ? _t('Retry') : _t('Publish to website')) : null,
				canWrite ? menuButton('', [
					online ? { label: _t('Send again'), onclick: publish } : null,
					(e.end_date || e.start_date) < localDate() ? { label: _t('Archive …'), onclick: () => ctx.go('settings', 'archive') } : null,
					{ label: _t('Delete'), danger: true, onclick: del },
				]) : null,
			].filter(Boolean),
		}), error ? h('p', { class: 'lr-eventerror' }, error) : null);
		head.querySelector('.lr-menuwrap > button')?.setAttribute('aria-label', _t('Actions'));
	};
	put(v, head, tabs, content);
	show(detailView.tab);
}

const finances = (path) => window.LeiterrundeUI.api('leiterrunde_finanzen', path);
const seesReceipts = (ME) => window.LeiterrundeReceipts && (ME.caps['expenses.submitOwn'] || ME.caps['expenses.readAll']);
const card = (title, ...children) => h('section', { class: 'lr-eventcard' }, h('h2', {}, title), ...children);

/** What is waiting for somebody: [text, what to do, where]. Only what this user may see and do. */
async function openTasks({ e, ME, api, canWrite, canVerifyPresale, go }) {
	const caps = ME.caps;
	const quiet = (promise) => promise.catch(() => []);
	const over = (e.end_date || e.start_date) < localDate();
	const [regs, milestones, flyers, receipts, pocketMoney] = await Promise.all([
		e.registration_details ? quiet(api('/registrations?event_id=' + e.id)) : [],
		quiet(api('/events/' + e.id + '/milestones')),
		caps['flyer.approve'] ? quiet(api('/events/' + e.id + '/flyers')) : [],
		seesReceipts(ME) && caps['expenses.readAll'] ? quiet(finances('/expenses?event_id=' + e.id)) : [],
		over && e.kiosk_enabled && caps['kiosk.sell'] ? window.LeiterrundeKiosk.unpaidCount(e, api).catch(() => 0) : 0,
	]);
	const list = (filter) => () => { Object.assign(regsView, { event: e.id, filter, q: '', open: new Set() }); go('registrations'); };
	const look = _t('View');
	const pending = regs.filter(r => r.status === 'pending').length;
	const unpaid = regs.filter(r => isUnpaid(r, e)).length;
	const doubles = regs.filter(r => (r.double_of || []).length).length;
	const waiting = regs.filter(r => r.status === 'waitlisted').length;
	const free = e.capacity ? e.capacity - takenPlaces(e, regs) : 0;
	const late = milestones.filter(m => m.status === 'open' && m.kind !== 'archive' && m.due_date < localDate());
	const archive = canWrite && over ? window.LeiterrundeArchive.task(milestones) : null;
	const newFlyers = flyers.filter(f => f.status === 'pending').length;
	const newReceipts = receipts.filter(x => x.status === 'pending').length;
	return [
		...late.map(m => [_t('Overdue since {date}: {label}', { date: formatDate(m.due_date), label: m.label })]),
		pending && canWrite && canVerifyPresale ? [_n('%n registration waits for confirmation', '%n registrations wait for confirmation', pending), look, list('pending')] : null,
		waiting && free > 0 && canWrite && canVerifyPresale ? [_n('%n registration on the waiting list could move up', '%n registrations on the waiting list could move up', Math.min(waiting, free)), look, list('waitlisted')] : null,
		doubles ? [_n('%n registration may be a double', '%n registrations may be doubles', doubles), look, list('double')] : null,
		unpaid ? [_n('%n registration is not paid yet', '%n registrations are not paid yet', unpaid), look, list('unpaid')] : null,
		newFlyers ? [_n('%n flyer waits for approval', '%n flyers wait for approval', newFlyers), look, () => go('settings', 'website')] : null,
		newReceipts ? [_n('%n receipt has to be checked', '%n receipts have to be checked', newReceipts), look, () => go('money')] : null,
		archive ? [archive, look, () => go('settings', 'archive')] : null,
		pocketMoney ? [_n('%n child still has pocket money', '%n children still have pocket money', pocketMoney), look, () => go('kiosk')] : null,
	].filter(Boolean);
}

/** First tab: what has to be done, by when, and who takes part. */
async function overviewTab(c, ctx) {
	const tasks = h('div', {}), gaps = h('div', {}), timeline = h('div', {}), team = h('div', {}), folders = h('div', {});
	put(c, card(_t('To do'), tasks), gaps, h('div', { class: 'lr-eventcards' }, card(_t('Timeline'), timeline), card(_t('Team'), team)), folders);
	await Promise.all([
		openTasks(ctx).then(list => put(tasks, list.length ? h('ul', { class: 'lr-tasks' }, ...list.map(([text, label, act]) => h('li', {}, h('span', {}, text),
			act ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: act }, label) : null)))
			: h('p', { class: 'lr-muted' }, _t('Nothing to do right now.')))),
		window.LeiterrundeGaps.card(ctx).then(el => el && put(gaps, el)).catch(() => {}),
		timelineTab(timeline, ctx),
		teamTab(team, ctx),
		window.LeiterrundeFolders.links(ctx.e, ctx.api).then(list => list && put(folders, card(_t('Folders'), list))).catch(() => {}),
	]);
}

/** Fees, budget and receipts of the event. */
async function moneyTab(c, ctx) {
	const { e, ME, api } = ctx;
	const budget = h('div', {}), receipts = h('div', {}), fees = h('div', {});
	const readsRegs = e.registration_details;
	put(c, readsRegs ? card(_t('Fees'), fees) : null, card(_t('Budget'), budget), seesReceipts(ME) ? card(_t('Receipts'), receipts) : null);
	const sum = (rows) => formatMoney(rows.reduce((n, r) => n + amountDue(r, e), 0));
	await Promise.all([
		readsRegs ? api('/registrations?event_id=' + e.id).then(rows => {
			const due = rows.filter(r => amountDue(r, e) !== null);
			put(fees, h('p', {}, _t('{paid} paid, {open} still open.', { paid: sum(due.filter(r => r.payment_state === 'paid')), open: sum(due.filter(r => isUnpaid(r, e))) })));
		}) : null,
		calcTab(budget, ctx),
		seesReceipts(ME) ? window.LeiterrundeReceipts.eventTab(receipts, e, ME) : null,
	]);
}

/** Registration settings with the state on top. Whoever may only decide about the pre-sale sees the exceptions. */
async function registrationSection(c, ctx) {
	const { e, ME, api, canWrite, canVerifyPresale } = ctx;
	const rows = ME.caps['registrations.read'] ? await api('/registrations?event_id=' + e.id).catch(() => []) : null;
	let exceptions = null;
	if (canVerifyPresale && presaleIsActive(e)) {
		const box = h('div', {});
		const registered = new Set((rows || []).filter(r => r.child_id && r.status !== 'cancelled').map(r => r.child_id));
		exceptions = h('details', { class: canWrite ? 'lr-exceptions-panel' : 'lr-panel' }, h('summary', {}, _t('Exceptions for single children')), box);
		exceptions.addEventListener('toggle', () => { if (exceptions.open && !box.childNodes.length) presaleExceptions(box, e, api, registered).catch(er => toast(er.message)); });
		box.addEventListener('input', (ev) => ev.stopPropagation()); // saved on its own, not with the form
	}
	put(c, rows && canWrite ? registrationStatus(e, rows, { pause: { api, done: ctx.saved } }) : null,
		canWrite ? registrationForm(ctx, exceptions) : exceptions);
}

const WEB_SHORTCODE = 'leiterrunde_veranstaltungen'; // the list of the WordPress plugin
const splitTags = (text) => [...new Set(text.split(',').map(t => t.trim().replace(/\s+/g, ' ').toLowerCase()).filter(Boolean))];

/** Choice where the website shows an event, and with which tags; start is an event or a template. */
function visibilityFields(start) {
	const current = start.web_visibility || 'list';
	const choice = (value, title, hint) => h('label', { class: 'lr-choice' },
		h('input', { type: 'radio', name: 'lr-visibility-' + (start.id ?? 'new'), value, ...(value === current ? { checked: true } : {}) }),
		h('span', {}, title, h('span', { class: 'lr-small lr-muted' }, hint)));
	const choices = h('div', { class: 'lr-choices', role: 'radiogroup', 'aria-label': _t('Visibility') },
		choice('list', _t('Show everywhere'), _t('In the overview and in all lists of events.')),
		choice('tag', _t('Only in lists with a tag'), _t('Not in the overview and not in the search of the website. Whoever has the link can open the page.')),
		choice('off', _t('Do not show'), _t('No page and no registration. Families who are already registered still get their emails.')));
	const tags = input('text', start.web_tags, { maxlength: 500, placeholder: _t('e.g. altar servers, camp') });
	const code = h('p', { class: 'lr-small lr-muted' });
	const tagField = h('div', { class: 'lr-formgrid lr-webtags' }, field(_t('Tags'), tags, 12, _t('Separate several with commas.')), h('div', { class: 'lr-f col-12' }, code));
	const value = () => choices.querySelector('input:checked').value;
	const apply = () => {
		tagField.style.display = value() === 'off' ? 'none' : '';
		const list = splitTags(tags.value);
		put(code, ...(list.length ? [_t('This list on the website shows the event:'), ' ', h('code', {}, '[' + WEB_SHORTCODE + ' schlagwort="' + list[0] + '"]')]
			: [_t('A list on the website can show only the events with a certain tag.')]));
	};
	choices.addEventListener('change', apply);
	tags.addEventListener('input', apply);
	apply();
	return { els: [choices, tagField], collect: () => {
		if (value() === 'tag' && !splitTags(tags.value).length) throw new Error(_t('Please enter at least one tag'));
		if (splitTags(tags.value).some(t => !/^[\p{L}\p{N}][\p{L}\p{M}\p{N} _-]{0,39}$/u.test(t))) throw new Error(_t('A tag has at most 40 letters, digits, spaces and hyphens'));
		return { web_visibility: value(), web_tags: tags.value };
	} };
}

function visibilityForm(ctx) {
	const { e } = ctx;
	const visibility = visibilityFields(e);
	return h('div', { class: 'lr-settings' }, settingsGroup(_t('Visibility'), ...visibility.els,
		e.website_visibility === false ? h('p', { class: 'lr-eventerror' }, _t('The plugin on the website is too old for this. Until you update it to 3.13.0, it hides events that are not shown everywhere. After the update, please save here again.')) : null,
		saveButton(ctx, visibility.collect)));
}

/** Where the event stands on the website, and its flyers. */
async function websiteSection(c, ctx) {
	const { e, canWrite, publish } = ctx;
	const [cls, label, error] = websiteState(e);
	const flyers = h('div', {});
	flyers.addEventListener('input', (ev) => ev.stopPropagation()); // saved on their own, not with the form
	put(c,
		h('div', { class: 'lr-regstate' },
			h('div', { class: 'lr-regstate-text' }, h('div', {}, h('strong', {}, _t('Website')), ' ', h('span', { class: 'lr-badge ' + cls }, label)),
				e.last_pushed_at ? h('div', { class: 'lr-small lr-muted' }, _t('Last sent on {time}', { time: formatDateTime(e.last_pushed_at) })) : null,
				error ? h('p', { class: 'lr-eventerror' }, error) : null),
			canWrite ? h('div', { class: 'lr-regstate-actions' }, h('button', { class: 'lr-btn secondary', type: 'button', onclick: publish },
				cls === 'ok' ? _t('Send again') : (e.last_sync_status ? _t('Retry') : _t('Publish to website')))) : null),
		canWrite ? visibilityForm(ctx) : null,
		flyers);
	await flyerTab(flyers, ctx);
}

/** All settings of the event, one section at a time. */
async function settingsTab(c, ctx) {
	const { e, ME, canWrite, canVerifyPresale } = ctx;
	const sections = [
		['details', _t('Title, date and place'), dataTab],
		canWrite || (canVerifyPresale && presaleIsActive(e)) ? ['registration', _t('Registration'), registrationSection] : null,
		canWrite ? ['prices', _t('Prices and bank account'), async (box, x) => put(box, priceForm(x))] : null,
		ME.caps['messages.send'] && ME.caps['registrations.read'] ? ['confirmation', _t('Confirmation email'), confirmationSection] : null,
		['website', _t('Website and flyer'), websiteSection],
		canWrite ? ['template', _t('Take over from template'), window.LeiterrundeTemplateChanges.section] : null,
		canWrite ? ['folders', _t('Folders and photos'), window.LeiterrundeFolders.section] : null,
		canWrite ? ['kiosk', _t('Kiosk'), window.LeiterrundeKiosk.settings] : null,
		canWrite ? ['archive', _t('Archive event'), window.LeiterrundeArchive.settings] : null,
	].filter(Boolean);
	const box = h('div', { class: 'lr-eventsettings-body' });
	let dirty = false;
	ctx.mayLeave = () => !dirty || confirm(_t('Discard the changes you have not saved?'));
	const menu = h('nav', { class: 'lr-eventsettings-nav', 'aria-label': _t('Settings') });
	const open = (id) => {
		const [key, label, draw] = sections.find(x => x[0] === id) || sections[0];
		detailView.section = key;
		dirty = false;
		for (const b of menu.children) b.setAttribute('aria-current', b.dataset.section === key ? 'page' : 'false');
		const body = h('div', {});
		body.addEventListener('input', () => { dirty = true; });
		put(box, h('h2', {}, label), body);
		draw(body, { ...ctx, saved: () => { if (detailView.section === key && body.isConnected) open(key); } }).catch(er => toast(er.message));
	};
	menu.append(...sections.map(([key, label]) => h('button', { type: 'button', 'data-section': key, onclick: () => { if (ctx.mayLeave()) open(key); } }, label)));
	put(c, h('div', { class: 'lr-eventsettings' }, menu, box));
	open(detailView.section);
}

async function dataTab(c, { e, canWrite, api, onSaved, saved }) {
	if (!canWrite) {
		put(c, h('dl', { class: 'lr-facts' }, ...[
			[_t('Title'), e.title], [_t('Location'), e.location], [_t('Email address'), e.contact_email],
			[_t('Start'), formatDate(e.start_date)], [_t('End'), formatDate(e.end_date)],
			[_t('Description'), e.description],
		].filter(r => r && r[1] !== null && r[1] !== undefined && r[1] !== '').flatMap(([k, v]) => [h('dt', {}, k), h('dd', {}, String(v))])));
		return;
	}
	const inputs = {};
	const form = h('div', { class: 'lr-form lr-formgrid' });
	const wrap = (k, l, span, type) => {
		inputs[k] = h('input', { value: e[k] ?? '', type: type || 'text' });
		return h('div', { class: 'lr-f col-' + span }, h('label', { class: 'lr-flabel' }, l), inputs[k]);
	};
	form.append(wrap('title', _t('Title'), 8), wrap('location', _t('Location'), 4),
		wrap('start_date', _t('Start'), 3, 'date'), wrap('end_date', _t('End'), 3, 'date'));
	inputs.contact_email = h('input', { type: 'email', maxlength: 254, value: e.contact_email || '' });
	form.append(field(_t('Email address'), inputs.contact_email, 6, _t('For {name} in the emails to families.', { name: '{leitung mail}' })));
	const desc = h('textarea', { rows: 3 }, e.description || '');
	form.append(h('div', { class: 'lr-f col-12' }, h('label', { class: 'lr-flabel' }, _t('Description')), desc));
	{
		form.append(formActions(h('button', { class: 'lr-btn', onclick: async () => {
			try {
				const r = await api('/events/' + e.id, { method: 'PUT', json: {
					title: inputs.title.value, start_date: inputs.start_date.value,
					end_date: inputs.end_date.value || null, location: inputs.location.value || null,
					description: desc.value || null, contact_email: inputs.contact_email.value || null,
				}});
				if (r.sync_result && !r.sync_result.ok) toast(_t('Saved, sync error: ') + r.sync_result.error);
				else toast(_t('Saved'), false);
				Object.assign(e, r); onSaved(); saved();
			} catch (err) { toast(err.message); }
		} }, _t('Save'))));
	}
	put(c, form);
}

/** A button that shows a form in its place. */
function opener(label, form) {
	const btn = h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => open(true) }, label);
	const open = (on) => { btn.hidden = on; form.hidden = !on; if (on) form.querySelector('input')?.focus(); };
	form.hidden = true;
	return { el: h('div', { class: 'lr-opener' }, btn, form), open };
}

async function teamTab(c, { e, canWrite, api, coreApi }) {
	const [team, persons, roles] = await Promise.all([
		api('/events/' + e.id + '/team'),
		coreApi('/persons/options').catch(() => []),
		api('/events/team-roles').catch(() => []),
	]);
	const name = (t) => t.person_name || (() => { const p = persons.find(x => x.id === t.person_id); return p ? p.last_name + ', ' + p.first_name : '#' + t.person_id; })();
	const reload = () => teamTab(c, { e, canWrite, api, coreApi }).catch(er => toast(er.message));
	let pSel = null;
	const roleI = h('input', { list: 'lr-roles' });
	const add = h('button', { class: 'lr-btn', onclick: async () => {
		if (!pSel) { toast(_t('Please select a person')); return; }
		try { await api('/events/' + e.id + '/team', { method: 'POST', json: { person_id: +pSel, role: roleI.value || null } }); reload(); }
		catch (er) { toast(er.message); }
	} }, _t('Add'));
	const remove = async (t) => {
		if (!confirm(_t('Remove {name} from the team?', { name: name(t) }))) return;
		try { await api('/events/' + e.id + '/team/' + t.id, { method: 'DELETE' }); reload(); }
		catch (er) { toast(er.message); }
	};
	put(c, h('datalist', { id: 'lr-roles' }, ...roles.map(r => h('option', { value: r }))),
		team.length ? h('div', { class: 'lr-chips' }, ...team.map(t => h('span', { class: 'lr-chip' },
			h('span', {}, name(t) + (t.role ? ' · ' + t.role : '')),
			window.LeiterrundeArchive.visitBadge(t.visits),
			t.check ? badge(t.check.overall, 'overall') : null,
			canWrite && t.has_account === false ? h('span', { class: 'lr-badge warn', title: _t('Without a linked Nextcloud account, this person only sees the names of the registrations. Link the account under “People” in Leiterrunde.') }, _t('No account linked')) : null,
			canWrite ? h('button', { class: 'lr-chip-x', type: 'button', 'aria-label': _t('Remove'), onclick: () => remove(t) }, '×') : null)))
			: h('p', { class: 'lr-muted' }, _t('No team members.')),
		canWrite ? opener(_t('Add person'), h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Person'), window.LeiterrundeUI.personPicker({ persons, onChange: (id) => { pSel = id; } }), 12),
			field(_t('Role'), roleI, 12, _t('Families get the name of whoever has the role "Leitung", if the emails of this event name them. They never get their phone number or email address.')),
			formActions(add))).el : null);
}

async function calcTab(c, { e, canWrite, api }) {
	const [calc, costs] = await Promise.all([api('/events/' + e.id + '/calculation'), api('/events/' + e.id + '/costs')]);
	const reload = () => calcTab(c, { e, canWrite, api }).catch(er => toast(er.message));
	const label = h('input', {}), amount = h('input', { type: 'number', step: '0.01', min: '0', inputmode: 'decimal' }), cat = h('input', {});
	const add = h('button', { class: 'lr-btn', onclick: async () => {
		if (!label.value.trim() || amount.value === '') { toast(_t('Please enter a label and an amount')); return; }
		try { await api('/events/' + e.id + '/costs', { method: 'POST', json: { label: label.value, amount: +amount.value, category: cat.value || null } }); reload(); }
		catch (er) { toast(er.message); }
	} }, _t('Add cost item'));
	const remove = async (k) => {
		if (!confirm(_t('Delete cost item "{label}"?', { label: k.label }))) return;
		try { await api('/events/' + e.id + '/costs/' + k.id, { method: 'DELETE' }); reload(); }
		catch (er) { toast(er.message); }
	};
	put(c,
		h('p', {}, _t('Total: {total} · Capacity: {cap} · Suggested: {suggested} · Fee: {fee}', { total: formatMoney(calc.total), cap: calc.capacity ?? '–', suggested: calc.suggested_fee !== null ? formatMoney(calc.suggested_fee) : '–', fee: calc.fee !== null ? formatMoney(calc.fee) : '–' })),
		calc.actual ? h('p', {}, _t('Booked: income {income} · outgoing {outgoing} · committed {committed}', { income: formatMoney(calc.actual.income), outgoing: formatMoney(calc.actual.outgoing), committed: formatMoney(calc.actual.committed) })) : null,
		calc.actual && calc.actual.books.length ? h('table', { class: 'lr-table' },
			h('thead', {}, h('tr', {}, h('th', {}, _t('Book')), h('th', { class: 'num' }, _t('Income')), h('th', { class: 'num' }, _t('Outgoing')), h('th', { class: 'num' }, _t('Committed')), h('th', { class: 'num' }, _t('Balance')))),
			h('tbody', {}, ...calc.actual.books.map(b => h('tr', {},
				h('td', {}, b.name), h('td', { class: 'num' }, formatMoney(b.income)), h('td', { class: 'num' }, formatMoney(b.outgoing)),
				h('td', { class: 'num' }, formatMoney(b.committed)), h('td', { class: 'num' }, formatMoney(b.balance)))))) : null,
		costs.length ? h('table', { class: 'lr-table' },
			h('thead', {}, h('tr', {}, h('th', {}, _t('Label')), h('th', { class: 'num' }, _t('Amount')), h('th', {}, _t('Category')), canWrite ? h('th', {}, '') : null)),
			h('tbody', {}, ...costs.map(k => h('tr', {},
				h('td', {}, k.label), h('td', { class: 'num' }, formatMoney(k.amount)), h('td', {}, k.category || ''),
				canWrite ? h('td', { class: 'lr-actions' }, h('button', { class: 'lr-btn quiet', onclick: () => remove(k) }, _t('Delete'))) : null)))) : null,
		canWrite ? opener(_t('Add cost item'), h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Label'), label, 6), field(_t('Amount'), amount, 3), field(_t('Category'), cat, 3),
			formActions(add))).el : null);
}


/**
 * Exceptions for the pre-sale: children without a membership who still get a
 * place at once. `registered` holds the ids of children who already registered,
 * those are approved in the list instead.
 */
async function presaleExceptions(c, e, api, registered) {
	const [data, candidates] = await Promise.all([
		api('/events/' + e.id + '/presale-access'),
		api('/events/' + e.id + '/presale-candidates'),
	]);
	const reload = () => presaleExceptions(c, e, api, registered);
	const granted = (data.access || []).filter(r => r.effective_state !== 'revoked');
	const active = new Set(granted.filter(r => r.effective_state === 'active').map(r => r.child_id));
	const selectable = candidates.filter(x => x.link_state === 'confirmed' && !x.has_active_registration && !registered.has(x.id) && !active.has(x.id))
		.sort((a, b) => (a.name || '').localeCompare(b.name || '', lrLocale()));
	const child = h('select', { 'aria-label': _t('Child') }, h('option', { value: '' }, _t('Select child')),
		...selectable.map(x => h('option', { value: x.id }, x.name + (x.birthdate ? ' (' + formatDate(x.birthdate) + ')' : ''))));
	// The exception lasts at least as long as the pre-sale, there is nothing to decide here.
	const until = new Date();
	until.setDate(until.getDate() + (e.verification_valid_days || 30));
	const expires = e.presale_until > localDate(until) ? e.presale_until : localDate(until);
	const grant = async () => {
		if (!child.value) { toast(_t('Please select a child')); return; }
		try {
			await api('/events/' + e.id + '/presale-access', { method: 'POST', json: { child_id: +child.value, expires_at: expires } });
			toast(_t('Exception added'), false);
			reload();
		} catch (er) { toast(er.message); }
	};
	const revoke = async (r) => {
		if (!confirm(_t('Remove the exception for {name}?', { name: r.child_name || '#' + r.child_id }))) return;
		try { await api('/events/' + e.id + '/presale-access/' + r.id, { method: 'DELETE' }); toast(_t('Exception removed'), false); reload(); }
		catch (er) { toast(er.message); }
	};
	put(c,
		h('p', { class: 'lr-small lr-muted' }, _t('For children who are not members but should still get a place at once during the pre-sale. Members do not need this. If the child is already registered, click “Confirm” in the list instead.')),
		granted.length ? h('ul', { class: 'lr-exceptions' }, ...granted.map(r => h('li', {},
			h('span', {}, r.child_name || _t('Child #{id}', { id: r.child_id }),
				r.effective_state === 'expired' ? h('span', { class: 'lr-small lr-muted' }, ' · ' + _t('expired')) : null),
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => revoke(r) }, _t('Remove'))))) : null,
		selectable.length ? h('div', { class: 'lr-exception-add' }, child, h('button', { class: 'lr-btn secondary', type: 'button', onclick: grant }, _t('Add exception')))
			: h('p', { class: 'lr-small' }, _t('There is no child to choose from. You can choose children from “Families” who are not registered for this event yet.')));
}

/** Confirmed and not yet confirmed registrations next to the places. With more than fit, a line marks the last place. */
function placesBar(cap, confirmed, pending) {
	const all = Math.max(cap, confirmed + pending);
	const over = confirmed + pending - cap;
	const width = (n) => 'width:' + 100 * n / all + '%';
	return h('div', { class: 'lr-places' },
		h('div', { class: 'lr-places-bar', 'aria-hidden': 'true' },
			h('i', { style: width(confirmed) }), h('i', { class: 'is-pending', style: width(pending) }),
			over > 0 ? h('b', { style: 'left:' + 100 * cap / all + '%' }) : null),
		h('span', { class: 'lr-small' }, [
			_t('{reg} of {cap} places confirmed', { reg: confirmed, cap }),
			pending ? _t('{n} not confirmed yet', { n: pending }) : null,
			over > 0 ? _t('{n} more than there are places', { n: over }) : null,
		].filter(Boolean).join(' · ')));
}

/** Status line. `settings` leads to the settings, `pause` ({ api, done }) shows the pause switch. */
function registrationStatus(e, regs, { pause = null, settings = null }) {
	const count = (status) => regs.filter(r => r.status === status).length;
	const [cls, label, text] = registrationState(e, takenPlaces(e, regs), count('waitlisted'));
	const off = !!e.reg_off_at;
	const toggle = async (ev) => {
		ev.target.disabled = true;
		try {
			const r = await pause.api('/events/' + e.id, { method: 'PUT', json: off ? { reg_enabled: true } : { reg_paused: !e.reg_paused_at } });
			Object.assign(e, r);
			if (r.sync_result && !r.sync_result.ok) toast(_t('Saved, sync error: ') + r.sync_result.error);
			else toast(off ? _t('Registration switched on') : e.reg_paused_at ? _t('Registration paused') : _t('Registration resumed'), false);
			pause.done();
		} catch (er) { toast(er.message); ev.target.disabled = false; }
	};
	return h('div', { class: 'lr-regstate' },
		h('div', { class: 'lr-regstate-text' },
			h('div', {}, h('span', { class: 'lr-badge ' + cls }, label), ' ', text),
			e.capacity ? placesBar(+e.capacity, count('active'), count('pending')) : null),
		settings || pause ? h('div', { class: 'lr-regstate-actions' },
			settings ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: settings }, _t('Set up registration')) : null,
			pause && e.web_visibility !== 'off' ? h('button', { class: 'lr-btn ' + (off || e.reg_paused_at ? '' : 'secondary'), type: 'button', onclick: toggle },
				off ? _t('Switch on registration') : e.reg_paused_at ? _t('Resume registration') : _t('Pause registration')) : null) : null);
}

/** Choose a bank account of the finance app, the only place where accounts are kept. */
function bankAccountField(api, current, hint) {
	const select = h('select', {}, h('option', { value: '' }, _t('No bank account')));
	const note = h('p', { class: 'lr-small lr-muted' });
	const el = h('div', { class: 'lr-f col-12' }, field(_t('Bank account for the fee'), select, 12, hint), note);
	const add = (value, label) => select.append(h('option', { value: String(value) }, label));
	if (current) { add(current, _t('Bank account {id}', { id: current })); select.value = String(current); }
	const loaded = api('/bank-accounts').then(({ available, accounts }) => {
		const chosen = select.value;
		select.replaceChildren(select.options[0]);
		for (const a of accounts) add(a.id, a.name + ' (… ' + a.iban_end + ')');
		if (chosen && !accounts.some(a => String(a.id) === chosen)) {
			add(chosen, _t('Not available any more'));
			note.textContent = _t('This bank account was deleted or switched off in the finance app. Please choose another one.');
			note.className = 'lr-eventerror';
		} else if (!available) note.textContent = _t('Bank accounts are kept in the app "Leiterrunde Finanzen". Install it to choose one.');
		else if (!accounts.length) note.textContent = _t('There is no bank account with an IBAN yet. Add one in the finance app under "Bank accounts".');
		select.value = chosen;
	}).catch(() => {});
	return { el, loaded, value: () => (select.value ? +select.value : null) };
}

const input = (type, value, extra = {}) => h('input', { type, value: value ?? '', ...extra });
const settingsGroup = (title, ...children) => h('section', { class: 'lr-settings-group' }, h('h4', {}, title), ...children);

/** Save button of a settings section. `collect` returns only the values of that section, the others stay as they are. */
const saveButton = ({ e, api, onSaved, saved }, collect) => formActions(h('button', { class: 'lr-btn', type: 'button', onclick: async (ev) => {
	const btn = ev.currentTarget;
	btn.disabled = true;
	try {
		const r = await api('/events/' + e.id, { method: 'PUT', json: collect() });
		Object.assign(e, r);
		if (r.sync_result && !r.sync_result.ok) toast(_t('Saved, sync error: ') + r.sync_result.error);
		else toast(_t('Saved'), false);
		onSaved();
		saved();
	} catch (er) { toast(er.message); btn.disabled = false; }
} }, _t('Save')));

/** Who can register, when, and what they are asked. */
function registrationForm(ctx, exceptions) {
	const { e } = ctx;
	const enabled = h('input', { type: 'checkbox' });
	enabled.checked = !e.reg_off_at;
	const start = input('datetime-local', toLocalInput(e.reg_start_at));
	const deadline = input('date', e.reg_deadline);
	const capacity = input('number', e.capacity, { min: '1' });
	const ageMin = input('number', e.age_min, { min: '0', max: '120', step: '1', 'aria-label': _t('Minimum age') });
	const ageMax = input('number', e.age_max, { min: '0', max: '120', step: '1', 'aria-label': _t('Maximum age') });
	const manual = e.confirmation === 'manual';
	const confirmChoice = (value, title, hint) => h('label', { class: 'lr-choice' },
		h('input', { type: 'radio', name: 'lr-confirmation-' + e.id, value, ...((value === 'manual') === manual ? { checked: true } : {}) }),
		h('span', {}, title, h('span', { class: 'lr-small lr-muted' }, hint)));
	const confirmation = h('div', { class: 'lr-choices', role: 'radiogroup', 'aria-label': _t('Confirmation') },
		confirmChoice('auto', _t('Automatically'), _t('Whoever gets a place is confirmed at once. The pre-sale and pending memberships still apply.')),
		confirmChoice('manual', _t('By the team'), _t('Every registration waits until you confirm it in the list. It keeps its place until then, and the family learns that you will check it.')));

	const presaleOn = h('input', { type: 'checkbox' });
	presaleOn.checked = !!e.presale_enabled;
	const presaleUntil = input('date', e.presale_until);
	const presaleFields = h('div', { class: 'lr-formgrid lr-f col-12' },
		field(_t('Pre-sale end'), presaleUntil, 6), exceptions ? h('div', { class: 'lr-f col-12' }, exceptions) : null);
	const applyPresale = () => { presaleFields.style.display = presaleOn.checked ? '' : 'none'; };
	presaleOn.addEventListener('change', applyPresale);
	applyPresale();

	const fields = window.LeiterrundeFields.editor(e.reg_fields);
	ctx.api('/template-presets').then(p => fields.addSets(p.reg_field_sets || [])).catch(() => {});
	const consents = window.LeiterrundeConsents.eventFields(ctx);
	const group = settingsGroup;
	return h('div', { class: 'lr-settings' },
		group(_t('Registration on the website'), checkField(_t('Families can register on the website'), enabled),
			h('p', { class: 'lr-small lr-muted' }, _t('Switched off, the website still shows the event, but without a form. You can still register children by hand, and existing registrations stay. If it is only for a while, pause the registration instead.'))),
		group(_t('Period and places'), h('div', { class: 'lr-formgrid' },
			field(_t('Registration opens'), start, 5, _t('Leave empty to open immediately.')),
			field(_t('Registration deadline'), deadline, 4), field(_t('Capacity'), capacity, 3))),
		group(_t('Confirmation'), confirmation,
			manual ? h('p', { class: 'lr-small lr-muted' }, _t('If you switch to automatic, open registrations are confirmed within a few minutes, as far as there are places.')) : null),
		group(_t('Age range'), h('p', { class: 'lr-small lr-muted' }, _t('The age on the first day of the event counts. Anyone younger or older sees a note in the form but can still register. You see the note on the registration.')),
			h('div', { class: 'lr-formgrid' }, field(_t('Minimum age'), ageMin, 3), field(_t('Maximum age'), ageMax, 3))),
		group(_t('Pre-sale'), checkField(_t('Members register first'), presaleOn),
			h('p', { class: 'lr-small lr-muted' }, _t('Until the pre-sale ends, confirmed members get a place at once. Everyone else is put on hold until then.')),
			presaleFields),
		group(_t('Registration fields'), h('p', { class: 'lr-small lr-muted' }, _t('The form asks for these in addition to name, date of birth, contact details and emergency contacts. If you change or remove a field, the answers already given are kept.')),
			fields.el),
		group(_t('Consent'), ...consents.els),
		saveButton(ctx, () => ({
			reg_enabled: enabled.checked,
			reg_start_at: fromLocalInput(start.value), reg_deadline: deadline.value || null,
			capacity: capacity.value ? +capacity.value : null,
			age_min: ageMin.value === '' ? null : +ageMin.value, age_max: ageMax.value === '' ? null : +ageMax.value,
			confirmation: confirmation.querySelector('input:checked').value,
			presale_enabled: presaleOn.checked, presale_until: presaleUntil.value || null,
			reg_fields: JSON.stringify(fields.collect()), terms_url: consents.value(),
		})));
}

/** Prices and where families pay them. */
function priceForm(ctx) {
	const { e, api } = ctx;
	const money = (value) => input('number', value, { step: '0.01', min: '0', inputmode: 'decimal' });
	const fee = money(e.fee);
	const account = bankAccountField(api, e.bank_account_id, _t('Families transfer the fee to this account. Emails use it for {konto}, {iban} and the payment details. Without an account, they only see the amount and the reference.'));
	const suggested = h('span', { class: 'lr-muted lr-small' });
	api('/events/' + e.id + '/calculation').then(cal => {
		if (cal.suggested_fee !== null) suggested.textContent = _t('Suggestion from budget: ') + formatMoney(cal.suggested_fee);
	}).catch(() => {});

	const tickets = eventTickets(e);
	const reduced = (id, title, hint) => {
		const t = tickets.find(x => x.id === id);
		const on = h('input', { type: 'checkbox' });
		on.checked = !!t;
		const price = money(t ? t.price : '');
		const apply = () => { price.disabled = !on.checked; };
		on.addEventListener('change', () => { apply(); if (on.checked) price.focus(); });
		apply();
		return {
			el: h('div', { class: 'lr-ticket' }, h('div', { class: 'lr-ticket-name' }, checkField(title, on), h('span', { class: 'lr-small lr-muted' }, hint)),
				h('label', { class: 'lr-ticket-price' }, h('span', {}, _t('Price (EUR)')), price)),
			collect: () => {
				if (!on.checked) return null;
				if (price.value === '') throw new Error(_t('Please enter a price for "{ticket}"', { ticket: title }));
				return { id, label: '', price: +price.value };
			},
		};
	};
	const sibling = reduced('sibling', _t('Additional sibling'), _t('Applies from the second child of a family.'));
	const member = reduced('member', _t('Member'), _t('Only with a confirmed member number.'));
	const extraRows = h('div', {});
	const addExtra = (t = {}) => {
		const label = input('text', t.label, { maxlength: 100, placeholder: _t('e.g. day guest') });
		const price = money(t.price);
		const row = h('div', { class: 'lr-ticket' },
			h('label', { class: 'lr-ticket-name' }, h('span', { class: 'lr-small lr-muted' }, _t('Further ticket type')), label),
			h('label', { class: 'lr-ticket-price' }, h('span', {}, _t('Price (EUR)')), price),
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => row.remove() }, _t('Remove')));
		row._collect = () => {
			if (!label.value.trim() && price.value === '') return null;
			if (!label.value.trim() || price.value === '') throw new Error(_t('Every ticket type needs a name and a price'));
			return { id: t.id, label: label.value.trim(), price: +price.value };
		};
		extraRows.append(row);
		return label;
	};
	tickets.filter(t => !['sibling', 'member'].includes(t.id)).forEach(addExtra);

	return h('div', { class: 'lr-settings' },
		settingsGroup(_t('Prices'),
			h('div', { class: 'lr-ticket' }, h('div', { class: 'lr-ticket-name' }, h('strong', {}, TICKET_LABELS.regular), suggested),
				h('label', { class: 'lr-ticket-price' }, h('span', {}, _t('Price (EUR)')), fee)),
			sibling.el, member.el, extraRows,
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => addExtra().focus() }, _t('Add further ticket type'))),
		settingsGroup(_t('Payment'), account.el),
		saveButton(ctx, () => {
			const list = [sibling.collect(), member.collect(), ...[...extraRows.children].map(r => r._collect())].filter(Boolean);
			if (list.length && fee.value === '') throw new Error(_t('Please enter the regular price first'));
			return { fee: fee.value === '' ? null : +fee.value, tickets: list, bank_account_id: account.value() };
		}));
}

/** Opens the form for registering a child by hand in place of the tab. */
const registerChildButton = (c, ctx, rows, reload, done = () => {}) => {
	const { e, ME, api, canWrite } = ctx;
	if (!canWrite || !ME.caps['families.read']) return null;
	const open = () => window.LeiterrundeManual.register(c, {
		e, api, rows, ticketName,
		cancel: reload,
		done: (r) => {
			toast(r.repeated ? _t('Already registered') : _t('Registered: {names}', { names: r.children.map(k => k.name).join(', ') }), false);
			done(r);
			reload();
		},
	}).then(view => { ctx.mayLeave = () => !view.dirty() || confirm(_t('Discard the entries?')); }).catch(er => { toast(er.message); reload(); });
	return h('div', { class: 'lr-reg-add' }, h('button', { class: 'lr-btn secondary', type: 'button', onclick: open }, _t('Register a child')));
};

const REG_GROUPS = [
	['pending', _t('Not confirmed yet')], ['active', _t('Confirmed')], ['waitlisted', _t('Waiting list')], ['cancelled', _t('Cancelled or rejected')],
];

/** Who is registered, for everyone who is not in the team of the event. */
async function namesTab(c, ctx) {
	const { e, api } = ctx;
	ctx.mayLeave = () => true;
	const rows = await api('/registrations?event_id=' + e.id);
	const reload = () => namesTab(c, ctx).catch(er => toast(er.message));
	put(c, registrationStatus(e, rows, {}), registerChildButton(c, ctx, rows, reload),
		h('p', { class: 'lr-small lr-muted' }, _t('You see who is registered. Contact details, answers and payments are only visible to the team of this event.')),
		...REG_GROUPS.map(([status, title]) => {
			const part = rows.filter(r => r.status === status).sort((a, b) => a.name.localeCompare(b.name, lrLocale()));
			return part.length ? h('section', { class: 'lr-reg-section' },
				h('div', { class: 'lr-reg-sectionhead' }, h('h4', {}, title, ' ', h('span', { class: 'lr-muted' }, part.length))),
				h('ul', { class: 'lr-reglist' }, ...part.map(r => registrationRow(r, e, {})))) : null;
		}),
		rows.length ? null : emptyState(_t('No registrations.')));
}

const NEEDS_ACCOUNT = _t('Choose a bank account for this event first. Until then, no registration can be confirmed.');

/** Filter, search and open rows survive the reload after an action. */
const regsView = { event: null };

async function regsTab(c, ctx) {
	const { e, ME, api, canWrite, canVerifyPresale, go } = ctx;
	ctx.mayLeave = () => true;
	if (regsView.event !== e.id) Object.assign(regsView, { event: e.id, filter: '', q: '', open: new Set() });
	const rows = await api('/registrations?event_id=' + e.id);
	const reload = () => regsTab(c, ctx).catch(er => toast(er.message));
	const canApprove = canWrite && canVerifyPresale;
	const patch = async (r, body) => {
		try { await api('/registrations/' + r.id, { method: 'PUT', json: body }); toast(_t('Saved'), false); reload(); }
		catch (er) { toast(er.message); reload(); }
	};
	const giveAnyway = (r, taken) => {
		if (e.needs_account) return toast(NEEDS_ACCOUNT);
		const doubts = [
			r.presale_held ? _t('The pre-sale runs until {date}, and until then only verified members get a place.', { date: formatDate(e.presale_until) }) + ' '
				+ (memberRank(r) === 1 ? _t('The membership of {name} has not been verified yet.', { name: r.name }) : _t('{name} is not a member.', { name: r.name })) : null,
			e.capacity && taken >= e.capacity ? _t('All {cap} places are taken.', { cap: e.capacity }) : null,
		].filter(Boolean);
		if (doubts.length && !confirm([...doubts, _t('Give {name} a place anyway?', { name: r.name })].join('\n\n'))) return;
		patch(r, { status: 'active', presale_override: !!r.presale_held });
	};
	const moveUp = (r) => giveAnyway(r, takenPlaces(e, rows));
	const confirmOne = (r) => giveAnyway(r, rows.filter(o => o.status === 'active').length);
	const cancelOne = async (r) => {
		const reason = await askText({
			title: _t('Cancel the registration of {name}?', { name: r.name }), label: _t('Reason (optional)'),
			hint: _t('The family reads this text in the email.'), max: REASON_MAX, lines: 4, submit: _t('Cancel registration'), danger: true,
		});
		if (reason !== null) patch(r, { status: 'cancelled', reason });
	};
	const declineOne = async (r) => {
		const reason = await askText({
			title: _t('Reject the registration of {name}?', { name: r.name }), label: _t('Reason (optional)'),
			hint: _t('The family gets an email that you cannot offer a place, with this text.'), max: REASON_MAX, lines: 4, submit: _t('Reject'), danger: true,
		});
		if (reason !== null) patch(r, { status: 'cancelled', declined: true, reason });
	};
	const decide = async (fn) => {
		try { if (await fn()) { toast(_t('Saved'), false); reload(); } }
		catch (er) { toast(er.message); }
	};
	// Whoever still waits for the membership decision is confirmed one by one: the price depends on it.
	// During the pre-sale, whoever is not a verified member too.
	const open = canApprove && !e.needs_account ? rows.filter(r => r.status === 'pending') : [];
	const confirmable = open.filter(r => !r.presale_held && !(r.ticket_id === 'member' && !(r.membership && r.membership.status === 'verified')));
	const held = open.filter(r => r.presale_held).length;
	const confirmAll = async (ev) => {
		const active = rows.filter(r => r.status === 'active').length;
		const text = e.capacity && active + confirmable.length > e.capacity
			? _t('That is more than the {cap} places. Confirm {n} registrations anyway?', { cap: e.capacity, n: confirmable.length })
			: _t('Confirm {n} registrations? The families get an email.', { n: confirmable.length });
		const rest = held ? _n('%n registration without a verified membership is left out because of the pre-sale.', '%n registrations without a verified membership are left out because of the pre-sale.', held) : null;
		if (!confirm([text, rest].filter(Boolean).join('\n\n'))) return;
		ev.target.disabled = true;
		try { for (const r of confirmable) await api('/registrations/' + r.id, { method: 'PUT', json: { status: 'active' } }); toast(_t('Saved'), false); }
		catch (er) { toast(er.message); }
		reload();
	};
	const waiting = rows.filter(r => r.status === 'waitlisted').sort((a, b) => a.id - b.id);
	const top = [registrationStatus(e, rows, { settings: canWrite ? () => go('settings', 'registration') : null }),
		e.needs_account ? h('div', { class: 'lr-regstate' }, h('div', { class: 'lr-regstate-text' }, h('span', { class: 'lr-badge warn' }, _t('Bank account missing')), ' ', NEEDS_ACCOUNT, ' ',
			_t('Families can still register. Once you choose one, confirming works again, including the automatic one.')),
			canWrite ? h('div', { class: 'lr-regstate-actions' }, h('button', { class: 'lr-btn', type: 'button', onclick: () => go('settings', 'prices') }, _t('Choose bank account'))) : null) : null,
		registerChildButton(c, ctx, rows, reload, (r) => {
			for (const k of r.children || []) regsView.open.add(k.id);
			Object.assign(regsView, { filter: '', q: '' });
		})];
	const offered = [{ id: 'regular' }, ...eventTickets(e)];
	const actionsOf = (r) => {
		const menu = canWrite ? [
			amountDue(r, e) !== null && r.payment_state !== 'waived' ? { label: _t('Mark waived'), onclick: () => patch(r, { payment_state: 'waived' }) } : null,
			amountDue(r, e) !== null && r.payment_state !== 'open' ? { label: _t('Mark open'), onclick: () => patch(r, { payment_state: 'open' }) } : null,
			...(r.status === 'cancelled' ? [] : offered.filter(t => t.id !== (r.ticket_id || 'regular')).map(t => ({
				label: _t('Change ticket to {ticket}', { ticket: ticketName(t) }), onclick: () => patch(r, { ticket_id: t.id }),
			}))),
			r.status !== 'cancelled' || canApprove ? { label: r.status === 'cancelled' ? _t('Reactivate registration') : _t('Cancel registration'),
				onclick: () => (r.status === 'cancelled' ? giveAnyway(r, 0) : cancelOne(r)) } : null,
			canVerifyPresale && r.membership && r.membership.status === 'pending' ? { label: _t('Verify membership'), onclick: () => decide(async () => { await api('/memberships/' + r.membership.id + '/verify', { method: 'POST', json: {} }); return true; }) } : null,
			canVerifyPresale && r.membership && r.membership.status === 'pending' ? { label: _t('Reject membership'), onclick: () => decide(() => rejectMembership(api, r.membership, r.name)) } : null,
			...(r.status === 'cancelled' ? [] : window.LeiterrundeConsents.PHOTO_ANSWERS.filter(a => a.id !== r.photo_consent).map(a => ({
				label: _t('Photo consent: {answer}', { answer: a.label }), onclick: () => patch(r, { photo_consent: a.id }),
			}))),
			ME.caps['families.write'] && r.membership ? { label: _t('Change member number'), onclick: () => decide(() => changeMemberNumber(api, r.membership, r.name)) } : null,
			{ label: _t('Delete'), danger: true, onclick: async () => {
				if (!confirm(_t('Delete registration for {name}?', { name: r.name }))) return;
				try { await api('/registrations/' + r.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); }
				catch (er) { toast(er.message); }
			} },
		].filter(Boolean) : [];
		const more = menu.length ? menuButton('', menu) : null;
		if (more) more.querySelector('button').setAttribute('aria-label', _t('Actions for {name}', { name: r.name }));
		return [
			canApprove && r.status === 'pending' ? h('button', { class: 'lr-btn' + (r.presale_held ? ' secondary' : ''), type: 'button', disabled: e.needs_account || undefined, onclick: () => confirmOne(r) }, _t('Confirm')) : null,
			canApprove && r.status === 'waitlisted' ? h('button', { class: 'lr-btn secondary', type: 'button', disabled: e.needs_account || undefined, onclick: () => moveUp(r) }, _t('Move up')) : null,
			canApprove && ['pending', 'waitlisted'].includes(r.status) ? h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => declineOne(r) }, _t('Reject')) : null,
			canWrite && r.status === 'active' && isUnpaid(r, e) ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => patch(r, { payment_state: 'paid' }) }, _t('Mark paid')) : null,
			more,
		];
	};

	const filters = [
		{ key: '', label: _t('All'), test: () => true },
		{ key: 'pending', label: _t('Not confirmed yet'), test: r => r.status === 'pending' },
		{ key: 'unpaid', label: _t('Unpaid'), test: r => isUnpaid(r, e) },
		{ key: 'waitlisted', label: _t('Waiting list'), test: r => r.status === 'waitlisted' },
		{ key: 'age', label: _t('Outside the age range'), test: r => !!r.age_warning && r.status !== 'cancelled' },
		{ key: 'photos_no', label: _t('No photos'), test: r => r.status !== 'cancelled' && window.LeiterrundeConsents.noPhotos(r) },
		{ key: 'photos_internal', label: _t('Photos only internal'), test: r => r.status !== 'cancelled' && r.photo_consent === 'internal' },
		{ key: 'double', label: _t('Registered twice?'), test: r => (r.double_of || []).length > 0 },
	].map(f => ({ ...f, count: rows.filter(f.test).length })).filter(f => !f.key || f.count);
	if (!filters.some(f => f.key === regsView.filter)) regsView.filter = '';
	const list = h('div', {});
	const draw = () => {
		const q = regsView.q.trim().toLowerCase();
		const test = filters.find(f => f.key === regsView.filter).test;
		const hits = rows.filter(r => test(r) && (!q || [r.name, r.email, r.phone, r.payment_ref, r.guardian && r.guardian.name].filter(Boolean).join(' ').toLowerCase().includes(q)));
		for (const b of chips.children) {
			const on = b.dataset.key === regsView.filter;
			b.classList.toggle('active', on);
			b.setAttribute('aria-pressed', String(on));
		}
		put(list, ...REG_GROUPS.map(([status, title]) => {
			const part = hits.filter(r => r.status === status).sort(membersFirst);
			return part.length ? h('section', { class: 'lr-reg-section' },
				h('div', { class: 'lr-reg-sectionhead' }, h('h4', {}, title, ' ', h('span', { class: 'lr-muted' }, part.length)),
					status === 'pending' && confirmable.length > 1 && !regsView.q ? h('button', { class: 'lr-btn quiet', type: 'button', onclick: confirmAll }, _t('Confirm all {n}', { n: confirmable.length })) : null),
				h('ul', { class: 'lr-reglist' }, ...part.map(r => registrationRow(r, e, {
					info: [status === 'waitlisted' ? _t('No. {n} on the waiting list', { n: waiting.indexOf(r) + 1 }) : null,
						r.ticket_id && r.ticket_id !== 'regular' ? ticketName(r) : null],
					badges: isDeclined(r) ? [registrationBadge(r)] : [],
					actions: actionsOf(r), siblings: siblingsOf(r, rows), open: regsView.open, family: !!ME.caps['families.read'],
				})))) : null;
		}), hits.length ? null : emptyState(_t('Nothing found.')));
	};
	const chips = h('div', { class: 'lr-filterchips', role: 'group', 'aria-label': _t('Filter') }, ...filters.map(f => h('button', {
		class: 'lr-chip', type: 'button', 'data-key': f.key, onclick: () => { regsView.filter = f.key; draw(); },
	}, h('span', {}, f.label), h('span', { class: 'lr-chip-count' }, f.count))));
	const search = h('input', { type: 'search', value: regsView.q, placeholder: _t('Search registrations …'), 'aria-label': _t('Search registrations …'), oninput: () => { regsView.q = search.value; draw(); } });
	if (rows.length) draw();
	put(c, ...top, rows.length ? h('div', {}, h('div', { class: 'lr-search lr-reg-tools' }, search, filters.length > 1 ? chips : null), list)
		: emptyState(_t('No registrations.')));
}

/* ---- Flyers ---- */

const flyerBadge = (f) => h('span', { class: 'lr-badge ' + (f.status === 'approved' ? 'ok' : (f.status === 'rejected' ? 'cancelled' : 'warn')) },
	f.status === 'approved' ? _t('Approved') : (f.status === 'rejected' ? _t('Rejected') : _t('Pending approval')));

async function flyerTab(c, { e, api, canWrite, ME }) {
	const canApprove = !!ME.caps['flyer.approve'];
	let rows = [];
	try { rows = await api('/events/' + e.id + '/flyers'); }
	catch { put(c, h('p', {}, _t('No access to flyers.'))); return; }
	const reload = () => flyerTab(c, { e, api, canWrite, ME }).catch(er => toast(er.message));
	const fileIn = h('input', { type: 'file', accept: '.pdf,application/pdf', style: 'display:none', onchange: async () => {
		if (!fileIn.files[0]) return;
		const fd = new FormData();
		fd.append('file', fileIn.files[0]);
		try { await api('/events/' + e.id + '/flyers', { method: 'POST', body: fd }); toast(_t('Flyer uploaded — awaiting approval'), false); reload(); }
		catch (er) { toast(er.message); }
	} });
	const upBtn = h('button', { class: 'lr-btn', onclick: () => fileIn.click() }, _t('Upload PDF flyer'));
	put(c,
		h('div', { class: 'lr-callout' }, h('strong', {}, _t('Event flyers')), ' ',
			_t('PDF flyers are visible after a reviewer approves them.')),
		canWrite ? h('div', { class: 'lr-formactions' }, upBtn, fileIn) : null,
		rows.length ? h('div', { class: 'lr-cardsgrid' }, ...rows.map(f => {
			const acts = [
				h('a', { class: 'lr-btn secondary', href: OC.generateUrl('/apps/' + APP + '/api/flyers/' + f.id + '/file'), target: '_blank' }, _t('Open')),
				canApprove && (f.status !== 'approved' || !f.approved_sha256) ? h('button', { class: 'lr-btn secondary', onclick: async () => {
					try { await api('/flyers/' + f.id + '/approve', { method: 'POST', json: {} }); toast(_t('Flyer approved'), false); reload(); }
					catch (er) { toast(er.message); }
				} }, _t('Approve')) : null,
				canApprove && f.status !== 'rejected' ? h('button', { class: 'lr-btn secondary', onclick: async () => {
					const note = prompt(_t('Reason for rejection (optional):')) ;
					if (note === null) return;
					try { await api('/flyers/' + f.id + '/reject', { method: 'POST', json: { note } }); toast(_t('Flyer rejected'), false); reload(); }
					catch (er) { toast(er.message); }
				} }, _t('Reject')) : null,
				canWrite ? h('button', { class: 'lr-btn secondary', onclick: async () => {
					if (!confirm(_t('Delete flyer "{name}"?', { name: f.orig_name || f.file_name }))) return;
					try { await api('/flyers/' + f.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); }
					catch (er) { toast(er.message); }
				} }, _t('Delete')) : null,
			].filter(Boolean);
			return itemCard({
				title: f.orig_name || f.file_name,
				trailing: flyerBadge(f),
				meta: [
					_t('uploaded by {user}', { user: f.uploaded_by }) + ' · ' + formatDate(tsDate(f.uploaded_at)),
					f.reviewed_by ? (f.status === 'approved' ? _t('approved by {user}', { user: f.reviewed_by }) : _t('rejected by {user}', { user: f.reviewed_by })) + ' · ' + formatDate(tsDate(f.reviewed_at)) : null,
					f.status === 'approved' && !f.approved_sha256 ? _t('Must be approved again before it appears on the website') : null,
					f.review_note || null,
				].filter(Boolean),
				actions: acts,
			});
		})) : emptyState(_t('No flyers yet.')));
}

/* ---- Memberships ---- */

const MEMBER_LABELS = {
	pending: _t('Pending verification'),
	verified: _t('Verified'),
	rejected: _t('Rejected'),
	revoked: _t('Revoked'),
};
const memberBadge = (m) => h('span', { class: 'lr-badge ' + (m.status === 'verified' ? 'ok' : (m.status === 'pending' ? 'warn' : 'cancelled')) }, MEMBER_LABELS[m.status] || m.status);

/** Own member list: paste or upload, then numbers from the form are confirmed automatically. */
function memberListPanel(members, api, reload) {
	const text = h('textarea', { rows: 6, class: 'lr-mono', placeholder: '1024;Mia;Muster;2014-03-02' });
	const replace = h('input', { type: 'checkbox' });
	replace.checked = true;
	const file = h('input', { type: 'file', accept: '.csv,.txt,text/csv,text/plain', style: 'display:none', onchange: async () => {
		if (!file.files[0]) return;
		const buf = await file.files[0].arrayBuffer();
		try { text.value = new TextDecoder('utf-8', { fatal: true }).decode(buf); }
		catch { text.value = new TextDecoder('windows-1252').decode(buf); } // Excel on Windows
		file.value = '';
	} });
	const submit = async () => {
		if (replace.checked && members.length && !confirm(_t('Replace the whole member list? Members that are no longer on it lose their member status.'))) return;
		try {
			const r = await api('/members/import', { method: 'POST', json: { text: text.value, replace: replace.checked } });
			toast(_n('%n member imported', '%n members imported', r.imported), false);
			reload();
		} catch (er) { toast(er.message); }
	};
	const search = h('input', { type: 'search', placeholder: _t('Search members …') });
	const list = h('div', {});
	const LIMIT = 50;
	const draw = () => {
		const q = search.value.trim().toLowerCase();
		const hits = members.filter(m => !q || [m.member_number, m.first_name, m.last_name].join(' ').toLowerCase().includes(q));
		put(list, h('table', { class: 'lr-table' },
			h('thead', {}, h('tr', {}, h('th', {}, _t('Number')), h('th', {}, _t('Name')), h('th', {}, _t('Birthdate')), h('th', {}, ''))),
			h('tbody', {}, ...hits.slice(0, LIMIT).map(m => h('tr', {},
				h('td', {}, m.member_number), h('td', {}, m.first_name + ' ' + m.last_name), h('td', {}, m.birthdate ? formatDate(m.birthdate) : ''),
				h('td', { class: 'lr-actions' }, h('button', { class: 'lr-btn quiet', type: 'button', onclick: async () => {
					if (!confirm(_t('Remove {name} from the member list?', { name: m.first_name + ' ' + m.last_name }))) return;
					try { await api('/members/' + m.id, { method: 'DELETE' }); reload(); } catch (er) { toast(er.message); }
				} }, _t('Remove'))))))),
			hits.length > LIMIT ? h('p', { class: 'lr-small lr-muted' }, _t('{shown} of {total} members shown. Search to find the others.', { shown: LIMIT, total: hits.length })) : null);
	};
	search.addEventListener('input', draw);
	draw();
	return h('details', { class: 'lr-panel', ...(members.length ? {} : { open: true }) },
		h('summary', {}, _t('Own member list'), ' ', h('span', { class: 'lr-muted' }, '(' + members.length + ')')),
		h('p', { class: 'lr-small lr-muted' }, _t('If number and name in the form match this list, the membership is confirmed at once. Members of partner associations appear below as pending claims.')),
		members.length ? h('div', {}, search, list) : null,
		h('div', { class: 'lr-form lr-formgrid' },
			field(_t('Import members'), text, 12, _t('One member per line: number; first name; last name; birthdate (optional). You can also paste rows from a spreadsheet.')),
			h('div', { class: 'lr-f col-12' }, checkField(_t('Replace the existing list'), replace)),
			formActions(h('button', { class: 'lr-btn', type: 'button', onclick: submit }, _t('Import')),
				h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => file.click() }, _t('Choose CSV file')), file)));
}

async function viewMitgliedschaften(v, ME, { api }) {
	const [data, members] = await Promise.all([api('/memberships'), api('/members')]);
	const reload = () => viewMitgliedschaften(v, ME, { api });
	const act = async (m, action, confirmText) => {
		if (confirmText && !confirm(confirmText)) return;
		try { await api('/memberships/' + m.id + '/' + action, { method: 'POST', json: {} }); toast(_t('Saved'), false); reload(); }
		catch (er) { toast(er.message); }
	};
	const decide = async (fn) => {
		try { if (await fn()) { toast(_t('Saved'), false); reload(); } }
		catch (er) { toast(er.message); }
	};
	const nameOf = (m) => m.child_name || _t('Child #{id}', { id: m.child_id });
	const card = (m) => {
		const acts = [
			m.status === 'pending' ? h('button', { class: 'lr-btn secondary', onclick: () => act(m, 'verify') }, _t('Verify membership')) : null,
			m.status === 'pending' ? h('button', { class: 'lr-btn secondary', onclick: () => decide(() => rejectMembership(api, m, nameOf(m))) }, _t('Reject')) : null,
			m.status === 'verified' && m.recheck_due ? h('button', { class: 'lr-btn secondary', onclick: () => act(m, 'confirm') }, _t('Confirm still member')) : null,
			m.status === 'verified' ? h('button', { class: 'lr-btn secondary', onclick: () => act(m, 'revoke', _t('Revoke membership for {name}? Use this when the person left the group.', { name: m.child_name || '#' + m.child_id })) }, _t('Revoke')) : null,
			['rejected', 'revoked'].includes(m.status) ? h('button', { class: 'lr-btn secondary', onclick: () => act(m, 'verify') }, _t('Verify anyway')) : null,
			ME.caps['families.write'] ? h('button', { class: 'lr-btn quiet', onclick: () => decide(() => changeMemberNumber(api, m, nameOf(m))) }, _t('Change number')) : null,
		].filter(Boolean);
		return itemCard({
			title: nameOf(m) + ' · ' + groupName(m.group_name),
			trailing: h('span', {}, memberBadge(m), m.recheck_due ? ' ' : null, m.recheck_due ? h('span', { class: 'lr-badge warn' }, _t('Re-check due')) : null),
			meta: [
				m.member_number ? _t('Member no. {number}', { number: m.member_number }) : null,
				m.birthdate ? formatDate(m.birthdate) : null,
				m.possible_double ? _t('Another entry has the same name and birthdate. Once both are verified, they become one.') : null,
				_t('claimed') + ' ' + formatDate(tsDate(m.claimed_at)) + (['sync', 'list'].includes(m.claim_source) ? ' · ' + _t('via registration form') : ''),
				m.verified_at ? _t('verified by {user}', { user: actorName(m.verified_by) }) + ' · ' + formatDate(tsDate(m.verified_at)) : null,
				m.confirmed_at && m.status === 'verified' ? _t('last confirmed') + ' ' + formatDate(tsDate(m.confirmed_at)) : null,
				m.rejected_at ? _t('rejected by {user}', { user: m.rejected_by }) + ' · ' + formatDate(tsDate(m.rejected_at)) : null,
				m.reject_reason ? _t('Reason: {reason}', { reason: m.reject_reason }) : null,
				m.revoked_at ? _t('revoked by {user}', { user: actorName(m.revoked_by) }) + ' · ' + formatDate(tsDate(m.revoked_at)) : null,
			].filter(Boolean),
			actions: acts.length ? acts : null,
		});
	};
	const all = data.memberships || [];
	const pending = all.filter(m => m.status === 'pending');
	const verified = all.filter(m => m.status === 'verified');
	const closed = all.filter(m => ['rejected', 'revoked'].includes(m.status));
	const sections = [];
	sections.push(
		lrFigures([
			{ label: _t('Pending claims'), value: pending.length, state: pending.length ? 'warn' : 'ok' },
			{ label: _t('Verified members'), value: verified.length, state: 'ok' },
			{ label: _t('Re-checks due'), value: verified.filter(m => m.recheck_due).length, state: verified.some(m => m.recheck_due) ? 'warn' : 'ok' },
		]),
		h('h3', { class: 'lr-subhead' }, _t('Pending claims')),
		pending.length ? h('div', { class: 'lr-cardsgrid' }, ...pending.map(card)) : emptyState(_t('No pending claims.')),
		h('h3', { class: 'lr-subhead' }, _t('Verified members')),
		verified.length ? h('div', { class: 'lr-cardsgrid' }, ...verified.map(card)) : emptyState(_t('No verified members yet.')),
	);
	sections.push(memberListPanel(members, api, reload));
	if (closed.length) {
		sections.push(h('details', {}, h('summary', {}, _t('Rejected and revoked')), h('div', { class: 'lr-cardsgrid' }, ...closed.map(card))));
	}
	put(v, lrPageHeader({
		kicker: _t('Leiterrunde · Families'),
		title: _t('Families'),
	}), familyTabs(ME, 'memberships'), h('p', { class: 'lr-muted' }, _t('Confirmed members get the member price and register first during a pre-sale.')), ...sections);
}

/* ---- Timeline / deadlines / subsidies ---- */

const MS_KIND_LABELS = {
	archive: _t('Data protection'),
	deadline: _t('Deadline'),
	subsidy: _t('Subsidy'),
	milestone: _t('Milestone'),
	event: _t('Event'),
};
const MS_STATUS_LABELS = {
	open: _t('Open'),
	in_progress: _t('In progress'),
	done: _t('Done'),
	cancelled: _t('Cancelled'),
};

function milestoneState(item) {
	if (item.fixed) return ['info', MS_KIND_LABELS[item.kind] || item.kind];
	if (item.status === 'cancelled') return ['cancelled', MS_STATUS_LABELS.cancelled];
	if (item.status === 'done') return ['ok', MS_STATUS_LABELS.done];
	const today = new Date();
	const iso = today.getFullYear() + '-' + String(today.getMonth() + 1).padStart(2, '0') + '-' + String(today.getDate()).padStart(2, '0');
	if (item.due_date && item.due_date < iso) return ['overdue', _t('Overdue')];
	if (item.status === 'in_progress') return ['pending', MS_STATUS_LABELS.in_progress];
	return ['open', MS_STATUS_LABELS.open];
}

function milestoneBadge(item) {
	const [cls, label] = milestoneState(item);
	return h('span', { class: 'lr-badge ' + cls }, label);
}

async function timelineTab(c, { e, canWrite, api, go }) {
	const rows = await api('/events/' + e.id + '/milestones');
	const reload = () => timelineTab(c, { e, canWrite, api, go }).catch(er => toast(er.message));
	let editing = null;
	const labelI = h('input', {});
	const dueI = h('input', { type: 'date' });
	const kindS = h('select', {}, ...['deadline', 'subsidy', 'milestone'].map(k => h('option', { value: k }, MS_KIND_LABELS[k])));
	const amountI = h('input', { type: 'number', step: '0.01', min: '0', inputmode: 'decimal' });
	const statusS = h('select', {}, ...Object.entries(MS_STATUS_LABELS).map(([v, l]) => h('option', { value: v }, l)));
	const notesI = h('textarea', { rows: 2 });
	const amountField = field(_t('Amount (EUR)'), amountI, 6);
	const applyKind = () => { amountField.style.display = kindS.value === 'subsidy' ? '' : 'none'; };
	kindS.addEventListener('change', applyKind);
	const cancelEdit = h('button', { class: 'lr-btn secondary', type: 'button', style: 'display:none', onclick: () => resetForm() }, _t('Cancel edit'));
	const submit = h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
		try {
			const body = {
				label: labelI.value,
				kind: kindS.value,
				due_date: dueI.value,
				amount: kindS.value === 'subsidy' && amountI.value !== '' ? +amountI.value : null,
				status: statusS.value || 'open',
				notes: notesI.value || null,
			};
			if (editing) await api('/events/' + e.id + '/milestones/' + editing.id, { method: 'PUT', json: body });
			else await api('/events/' + e.id + '/milestones', { method: 'POST', json: body });
			toast(_t('Saved'), false);
			reload();
		} catch (er) { toast(er.message); }
	} }, _t('Add milestone'));
	function resetForm() {
		editing = null;
		labelI.value = ''; dueI.value = ''; amountI.value = ''; notesI.value = '';
		kindS.value = 'deadline'; statusS.value = 'open'; applyKind();
		submit.textContent = _t('Add milestone');
		cancelEdit.style.display = 'none';
		add.open(false);
	}
	function edit(item) {
		editing = item;
		labelI.value = item.label || '';
		dueI.value = item.due_date || '';
		kindS.value = item.kind || 'deadline';
		amountI.value = item.amount ?? '';
		statusS.value = item.status || 'open';
		notesI.value = item.notes || '';
		applyKind();
		submit.textContent = _t('Save milestone');
		cancelEdit.style.display = '';
		add.open(true);
		form.scrollIntoView({ block: 'nearest' });
	}
	const remove = async (item) => {
		if (!confirm(_t('Delete timeline entry "{label}"?', { label: item.label }))) return;
		try { await api('/events/' + e.id + '/milestones/' + item.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); }
		catch (er) { toast(er.message); }
	};
	const fixed = [
		e.reg_deadline ? { label: _t('Registration deadline'), kind: 'deadline', due_date: e.reg_deadline, fixed: true } : null,
		{ label: _t('Event start'), kind: 'event', due_date: e.start_date, fixed: true },
		e.end_date && e.end_date !== e.start_date ? { label: _t('Event end'), kind: 'event', due_date: e.end_date, fixed: true } : null,
	].filter(Boolean);
	const entries = fixed.concat(rows).sort((a, b) => String(a.due_date).localeCompare(String(b.due_date)) || String(a.label).localeCompare(String(b.label)));
	const form = canWrite ? h('div', { class: 'lr-form lr-formgrid lr-timeline-form' },
		field(_t('Label'), labelI, 12), field(_t('Due date'), dueI, 6), field(_t('Type'), kindS, 6), amountField,
		field(_t('Status'), statusS, 6), field(_t('Notes'), notesI, 12),
		formActions(submit, cancelEdit)) : null;
	const add = form ? opener(_t('Add timeline entry'), form) : null;
	put(c,
		entries.length ? h('div', { class: 'lr-timeline' }, ...entries.map(item => h('div', { class: 'lr-tl-item lr-tl-' + (item.kind || 'deadline') },
			h('div', { class: 'lr-tl-rail' }, h('span', { class: 'lr-tl-dot' })),
			h('div', { class: 'lr-tl-date' }, formatDate(item.due_date)),
			h('div', { class: 'lr-tl-body' },
				h('div', { class: 'lr-tl-title' }, h('strong', {}, item.kind === 'archive' ? _t('Archiving') : item.label), milestoneBadge(item)),
				h('div', { class: 'lr-small lr-muted' }, [
					MS_KIND_LABELS[item.kind] || item.kind,
					item.amount !== null && item.amount !== undefined && item.amount !== '' ? formatMoney(item.amount) : null,
					item.kind === 'archive' ? _t('Erases personal data and removes the event from the app') : item.notes || null,
				].filter(Boolean).join(' · ')),
				canWrite && item.id ? h('div', { class: 'lr-pcard-actions' },
					h('button', { class: 'lr-btn quiet', onclick: () => (item.kind === 'archive' ? go('settings', 'archive') : edit(item)) }, _t('Edit')),
					h('button', { class: 'lr-btn quiet', onclick: () => remove(item) }, _t('Delete'))) : null)))
		) : h('p', { class: 'lr-muted' }, _t('No timeline entries.')),
		add && add.el);
}

/* ---- Configurable event templates ---- */

function templateDurationLabel(tpl) {
	if (tpl.duration_days === null || tpl.duration_days === undefined) return null;
	return tpl.duration_days === 0 ? _t('one day') : _t('{days} days', { days: tpl.duration_days + 1 });
}

function templateMeta(tpl) {
	return [
		templateDurationLabel(tpl),
		tpl.audience ? _t(tpl.audience) : null,
		tpl.capacity !== null && tpl.capacity !== undefined ? _t('{count} places', { count: tpl.capacity }) : null,
		tpl.fee !== null && tpl.fee !== undefined ? formatMoney(tpl.fee) : null,
		tpl.reg_deadline_offset !== null && tpl.reg_deadline_offset !== undefined ? _t('registration deadline {days} days relative to start', { days: tpl.reg_deadline_offset }) : null,
		(tpl.milestones || []).length ? _n('%n timeline entry', '%n timeline entries', (tpl.milestones || []).length) : null,
		tpl.web_visibility === 'off' ? _t('Not on the website') : null,
		tpl.web_tags && tpl.web_visibility !== 'off' ? _t('Tags: {tags}', { tags: tpl.web_tags }) : null,
	].filter(Boolean).join(' · ');
}

async function viewTemplates(v, ME, { api }) {
	const [templates, presets] = await Promise.all([
		api('/events/templates'),
		api('/template-presets').catch(() => ({ reg_field_sets: [], milestone_sets: [] })),
	]);
	const reload = () => viewTemplates(v, ME, { api });
	const existing = h('div', {});
	window.LeiterrundeTemplateChanges.notice(api).then(el => put(existing, el)).catch(() => {});
	const remove = async (tpl) => {
		const reset = tpl.builtin && tpl.customized;
		const msg = reset
			? _t('Reset template "{label}" to the built-in defaults?', { label: tpl.label })
			: _t('Delete template "{label}"? Existing events keep their stored values.', { label: tpl.label });
		if (!confirm(msg)) return;
		try { await api('/templates/' + encodeURIComponent(tpl.id), { method: 'DELETE' }); toast(_t('Saved'), false); reload(); }
		catch (er) { toast(er.message); }
	};
	const usage = (kind, id) => templates.filter(t => (kind === 'reg_fields' ? t.reg_fields_set : t.milestone_set) === id).length;
	const presetCards = (kind, sets, newHash, editHash) => h('div', { class: 'lr-cardsgrid' }, ...sets.map(set => {
		const count = usage(kind, set.id);
		const reset = set.builtin && set.customized;
		const removeSet = async () => {
			const msg = reset
				? _t('Reset preset "{label}" to the built-in defaults?', { label: set.label })
				: _t('Delete preset "{label}"? It cannot be deleted while templates use it.', { label: set.label });
			if (!confirm(msg)) return;
			try {
				await api('/template-presets/' + (kind === 'reg_fields' ? 'reg-fields/' : 'milestones/') + encodeURIComponent(set.id), { method: 'DELETE' });
				toast(_t('Saved'), false); reload();
			} catch (er) { toast(er.message); }
		};
		return itemCard({
			title: set.label,
			href: editHash + '/' + set.id,
			trailing: set.customized ? h('span', { class: 'lr-badge info' }, set.builtin ? _t('Customized') : _t('Custom')) : h('span', { class: 'lr-badge missing' }, _t('Built-in')),
			meta: [
				kind === 'reg_fields' ? _n('%n field', '%n fields', (set.fields || []).length) : _n('%n timeline entry', '%n timeline entries', (set.milestones || []).length),
				count ? _n('used by %n template', 'used by %n templates', count) : _t('unused'),
			].filter(Boolean).join(' · '),
			actions: [menuButton(_t('Actions'), [
				{ label: _t('Edit'), onclick: () => location.hash = editHash + '/' + set.id },
				(!set.builtin || set.customized) ? { label: set.builtin ? _t('Reset') : _t('Delete'), danger: true, onclick: removeSet } : null,
			])],
		});
	}));
	put(v,
		lrPageHeader({ kicker: settingsBack(), title: _t('Templates'),
			lede: _t('Templates prefill event settings and create timeline entries for deadlines and subsidies.'),
			actions: [menuButton(_t('Create'), [
				{ label: _t('New template'), onclick: () => location.hash = '#/template-new' },
				{ label: _t('New field set'), onclick: () => location.hash = '#/fieldset-new' },
				{ label: _t('New timeline preset'), onclick: () => location.hash = '#/milestoneset-new' },
			])] }),
		existing,
		h('div', { class: 'lr-cardsgrid' }, ...templates.map(tpl => itemCard({
			title: tpl.label,
			href: '#/template/' + tpl.id,
			trailing: tpl.customized ? h('span', { class: 'lr-badge info' }, tpl.builtin ? _t('Customized') : _t('Custom')) : h('span', { class: 'lr-badge missing' }, _t('Built-in')),
			meta: templateMeta(tpl),
			sub: (tpl.milestones || []).length ? h('div', { class: 'lr-small' }, ...(tpl.milestones || []).slice(0, 4).map(m => h('div', {},
				(MS_KIND_LABELS[m.kind] || m.kind) + ': ' + m.label + ' (' + (m.offset_days > 0 ? '+' : '') + m.offset_days + ' ' + _t('days') + ')'))) : null,
			actions: [menuButton(_t('Actions'), [
				{ label: _t('Edit'), onclick: () => location.hash = '#/template/' + tpl.id },
				(!tpl.builtin || tpl.customized) ? { label: tpl.builtin ? _t('Reset') : _t('Delete'), danger: true, onclick: () => remove(tpl) } : null,
			])],
		}))),
		h('h3', { class: 'lr-subhead' }, _t('Shared registration field sets')),
		h('p', { class: 'lr-small lr-muted' }, _t('Field sets can be shared by multiple templates. A template can add its own fields or change a shared one just for itself.')),
		presetCards('reg_fields', presets.reg_field_sets || [], '#/fieldset-new', '#/fieldset'),
		h('h3', { class: 'lr-subhead' }, _t('Shared timeline presets')),
		h('p', { class: 'lr-small lr-muted' }, _t('Timeline presets can be shared by multiple templates. Template-specific entries are added after the preset entries.')),
		presetCards('milestones', presets.milestone_sets || [], '#/milestoneset-new', '#/milestoneset'));
}

function milestoneRowsEditor(initial = []) {
	const msRows = h('div', { class: 'lr-template-ms-rows' });
	const addMilestoneRow = (m = {}) => {
		const label = h('input', { value: m.label || '' });
		const kind = h('select', {}, ...['deadline', 'subsidy', 'milestone'].map(k => h('option', { value: k }, MS_KIND_LABELS[k])));
		kind.value = m.kind || 'deadline';
		const offset = h('input', { type: 'number', min: -365, max: 365, value: m.offset_days ?? '' });
		const amount = h('input', { type: 'number', step: '0.01', min: '0', value: m.amount ?? '' });
		const amountWrap = h('label', {}, h('span', {}, _t('Amount (EUR)')), amount);
		const applyKind = () => { amountWrap.style.display = kind.value === 'subsidy' ? '' : 'none'; };
		kind.addEventListener('change', applyKind);
		const row = h('div', { class: 'lr-template-ms' },
			h('label', {}, h('span', {}, _t('Label')), label),
			h('label', {}, h('span', {}, _t('Type')), kind),
			h('label', {}, h('span', {}, _t('Offset days')), offset),
			amountWrap,
			h('button', { class: 'lr-btn quiet lr-template-ms-remove', type: 'button', onclick: () => row.remove() }, _t('Remove')));
		row._collect = () => {
			const empty = !label.value.trim() && offset.value === '' && amount.value === '';
			if (empty) return null;
			if (!label.value.trim()) throw new Error(_t('Milestone label missing'));
			return {
				label: label.value,
				kind: kind.value,
				offset_days: offset.value === '' ? 0 : +offset.value,
				amount: kind.value === 'subsidy' && amount.value !== '' ? +amount.value : null,
				notes: null,
			};
		};
		applyKind();
		msRows.append(row);
	};
	initial.forEach(addMilestoneRow);
	return {
		rowsEl: msRows,
		addMilestoneRow,
		collect: () => [...msRows.children].map(r => r._collect()).filter(Boolean),
	};
}

function templateForm(tpl = {}, presets = { reg_field_sets: [], milestone_sets: [] }, api, ME) {
	const account = bankAccountField(api, tpl.bank_account_id, _t('New events from this template start with it. You can still change it per event.'));
	const mailS = h('select', {}, h('option', { value: '' }, _t('Usual text')));
	const mailBox = field(_t('Confirmation email'), mailS, 12, _t('New events from this template start with this text. Families get it once all its placeholders are filled in.'));
	mailBox.hidden = true;
	if (tpl.mail_template_id) { mailS.append(h('option', { value: tpl.mail_template_id }, '…')); mailS.value = String(tpl.mail_template_id); }
	if (ME.caps['messages.send']) api('/mail-templates').then(({ own }) => {
		const chosen = mailS.value;
		mailS.replaceChildren(mailS.options[0], ...own.map(t => h('option', { value: t.id }, t.name)));
		mailS.value = own.some(t => String(t.id) === chosen) ? chosen : '';
		mailBox.hidden = !own.length;
	}).catch(() => {});
	const visibility = visibilityFields(tpl);
	const isEdit = !!tpl.id;
	const idI = h('input', { value: tpl.id || '', placeholder: 'zeltlager', disabled: isEdit });
	const labelI = h('input', { value: tpl.label || '' });
	const titleI = h('input', { value: tpl.title_suggestion || '', placeholder: 'Zeltlager %Y' });
	const durationI = h('input', { type: 'number', min: 0, max: 60, value: tpl.duration_days ?? '' });
	const capacityI = h('input', { type: 'number', min: 1, max: 10000, value: tpl.capacity ?? '' });
	const feeI = h('input', { type: 'number', step: '0.01', min: '0', value: tpl.fee ?? '' });
	const emailI = h('input', { type: 'email', maxlength: 254, value: tpl.contact_email || '' });
	const regOffsetI = h('input', { type: 'number', min: -365, max: 365, value: tpl.reg_deadline_offset ?? '' });
	const audienceS = h('select', {},
		h('option', { value: '' }, '–'),
		h('option', { value: 'kids' }, _t('kids')),
		h('option', { value: 'youth' }, _t('youth')),
		h('option', { value: 'both' }, _t('both')));
	audienceS.value = tpl.audience || '';
	const regSetS = h('select', {}, h('option', { value: '' }, '–'),
		...(presets.reg_field_sets || []).map(set => h('option', { value: set.id }, set.label)));
	regSetS.value = tpl.reg_fields_set || '';
	const msSetS = h('select', {}, h('option', { value: '' }, '–'),
		...(presets.milestone_sets || []).map(set => h('option', { value: set.id }, set.label)));
	msSetS.value = tpl.milestone_set || '';
	const regFields = window.LeiterrundeFields.editor(tpl.own_reg_fields ?? tpl.reg_fields);
	const showShared = () => regFields.setShared((presets.reg_field_sets || []).find(set => set.id === regSetS.value)?.fields || []);
	regSetS.addEventListener('change', showShared);
	showShared();
	const msEditor = milestoneRowsEditor(tpl.own_milestones ?? tpl.milestones ?? []);
	const plan = window.LeiterrundeSchedule.planEditor(tpl.day_plan || []);
	const addMs = h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => msEditor.addMilestoneRow() }, _t('Add timeline entry'));
	const el = h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Template ID'), idI, 4, isEdit ? null : _t('Lowercase letters, numbers and underscores. Leave empty to generate one.')),
		field(_t('Label'), labelI, 8),
		field(_t('Title suggestion'), titleI, 8, _t('%Y and %m are replaced by the event start date.')),
		field(_t('Audience'), audienceS, 4),
		field(_t('Duration in days'), durationI, 3, _t('0 means the event ends on its start day.')),
		field(_t('Capacity'), capacityI, 3),
		field(_t('Fee (EUR)'), feeI, 3),
		field(_t('Registration deadline offset'), regOffsetI, 3, _t('Negative values are days before the start.')),
		account.el, field(_t('Email address'), emailI, 6, _t('New events from this template start with it. You can still change it per event.')), mailBox,
		h('div', { class: 'lr-f col-12' }, h('h3', { class: 'lr-subhead' }, _t('Website')),
			h('p', { class: 'lr-small lr-muted' }, _t('New events from this template start with this visibility and these tags. You can change them per event.')),
			...visibility.els),
		h('div', { class: 'lr-f col-12' }, h('h3', { class: 'lr-subhead' }, _t('Registration fields')),
			h('p', { class: 'lr-small lr-muted' }, _t('New events from this template start with these fields. You can change them per event.'))),
		field(_t('Shared registration field set'), regSetS, 6),
		h('div', { class: 'lr-f col-12' }, regFields.el),
		h('div', { class: 'lr-f col-12' }, h('h3', { class: 'lr-subhead' }, _t('Timeline'))),
		field(_t('Shared timeline preset'), msSetS, 6),
		h('div', { class: 'lr-f col-12' }, h('label', { class: 'lr-flabel' }, _t('Additional timeline entries')),
			h('p', { class: 'lr-small lr-muted' }, _t('These entries are added to the selected shared preset. Offsets are relative to the event start: negative before, positive after.')),
			msEditor.rowsEl, h('div', { class: 'lr-form-actions' }, addMs)),
		plan.el);
	const collect = () => {
		return {
			id: idI.value.trim(),
			label: labelI.value,
			audience: audienceS.value || null,
			duration_days: durationI.value === '' ? null : +durationI.value,
			title_suggestion: titleI.value || null,
			capacity: capacityI.value === '' ? null : +capacityI.value,
			fee: feeI.value === '' ? null : +feeI.value,
			bank_account_id: account.value(),
			contact_email: emailI.value || null,
			mail_template_id: mailS.value ? +mailS.value : null,
			...visibility.collect(),
			reg_deadline_offset: regOffsetI.value === '' ? null : +regOffsetI.value,
			reg_fields_set: regSetS.value || null,
			reg_fields: regFields.collect(),
			milestone_set: msSetS.value || null,
			milestones: msEditor.collect(),
			day_plan: plan.collect(),
		};
	};
	return { el, collect };
}

async function viewTemplateNew(v, ME, { api }) {
	const presets = await api('/template-presets').catch(() => ({ reg_field_sets: [], milestone_sets: [] }));
	const { el, collect } = templateForm({ reg_fields: [] }, presets, api, ME);
	put(v, lrPageHeader({ kicker: settingsBack('#/einstellungen/vorlagen', _t('Templates')), title: _t('New template') }), el,
		formActions(
			h('button', { class: 'lr-btn', onclick: async () => {
				try {
					const tpl = await api('/templates', { method: 'POST', json: collect() });
					toast(_t('Created'), false); location.hash = '#/template/' + tpl.id;
				} catch (er) { toast(er.message); }
			} }, _t('Create')),
			h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/vorlagen' }, _t('Cancel'))));
}

async function viewTemplate(v, ME, { api }) {
	const id = location.hash.split('/')[2];
	const [templates, presets] = await Promise.all([
		api('/events/templates'),
		api('/template-presets').catch(() => ({ reg_field_sets: [], milestone_sets: [] })),
	]);
	const tpl = templates.find(t => t.id === id);
	if (!tpl) { toast(_t('Unknown template')); location.hash = '#/einstellungen/vorlagen'; return; }
	const { el, collect } = templateForm(tpl, presets, api, ME);
	put(v, lrPageHeader({ kicker: settingsBack('#/einstellungen/vorlagen', _t('Templates')), title: tpl.label,
		lede: tpl.builtin ? _t('Changes are stored as a customized copy of the built-in template.') : null }), el,
		formActions(
			h('button', { class: 'lr-btn', onclick: async () => {
				try {
					await api('/templates/' + encodeURIComponent(tpl.id), { method: 'PUT', json: collect() });
					toast(_t('Saved'), false); location.hash = '#/einstellungen/vorlagen';
				} catch (er) { toast(er.message); }
			} }, _t('Save')),
			h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/vorlagen' }, _t('Cancel'))));
}

function presetForm(kind, set = {}) {
	const isEdit = !!set.id;
	const idI = h('input', { value: set.id || '', disabled: isEdit });
	const labelI = h('input', { value: set.label || '' });
	let itemsField, collectItems;
	if (kind === 'reg_fields') {
		const editor = window.LeiterrundeFields.editor(set.fields);
		itemsField = h('div', { class: 'lr-f col-12' }, h('h3', { class: 'lr-subhead' }, _t('Registration fields')), editor.el);
		collectItems = () => ({ fields: editor.collect() });
	} else {
		const editor = milestoneRowsEditor(set.milestones || []);
		itemsField = h('div', { class: 'lr-f col-12' }, h('label', { class: 'lr-flabel' }, _t('Timeline entries')), editor.rowsEl,
			h('div', { class: 'lr-form-actions' }, h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => editor.addMilestoneRow() }, _t('Add timeline entry'))));
		collectItems = () => ({ milestones: editor.collect() });
	}
	const el = h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Preset ID'), idI, 4, isEdit ? null : _t('Lowercase letters, numbers and underscores. Leave empty to generate one.')),
		field(_t('Label'), labelI, 8),
		itemsField);
	return { el, collect: () => ({ id: idI.value.trim(), label: labelI.value, ...collectItems() }) };
}

async function viewFieldSetNew(v, ME, { api }) {
	const { el, collect } = presetForm('reg_fields');
	put(v, lrPageHeader({ kicker: settingsBack('#/einstellungen/vorlagen', _t('Templates')), title: _t('New field set') }), el,
		formActions(h('button', { class: 'lr-btn', onclick: async () => {
			try {
				const set = await api('/template-presets/reg-fields', { method: 'POST', json: collect() });
				toast(_t('Created'), false); location.hash = '#/fieldset/' + set.id;
			} catch (er) { toast(er.message); }
		} }, _t('Create')), h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/vorlagen' }, _t('Cancel'))));
}

async function viewFieldSet(v, ME, { api }) {
	const id = location.hash.split('/')[2];
	const presets = await api('/template-presets');
	const set = (presets.reg_field_sets || []).find(x => x.id === id);
	if (!set) { toast(_t('Unknown preset')); location.hash = '#/einstellungen/vorlagen'; return; }
	const { el, collect } = presetForm('reg_fields', set);
	put(v, lrPageHeader({ kicker: settingsBack('#/einstellungen/vorlagen', _t('Templates')), title: set.label,
		lede: set.builtin ? _t('Changes are stored as a customized copy of the built-in preset.') : null }), el,
		formActions(h('button', { class: 'lr-btn', onclick: async () => {
			try {
				await api('/template-presets/reg-fields/' + encodeURIComponent(set.id), { method: 'PUT', json: collect() });
				toast(_t('Saved'), false); location.hash = '#/einstellungen/vorlagen';
			} catch (er) { toast(er.message); }
		} }, _t('Save')), h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/vorlagen' }, _t('Cancel'))));
}

async function viewMilestoneSetNew(v, ME, { api }) {
	const { el, collect } = presetForm('milestones');
	put(v, lrPageHeader({ kicker: settingsBack('#/einstellungen/vorlagen', _t('Templates')), title: _t('New timeline preset') }), el,
		formActions(h('button', { class: 'lr-btn', onclick: async () => {
			try {
				const set = await api('/template-presets/milestones', { method: 'POST', json: collect() });
				toast(_t('Created'), false); location.hash = '#/milestoneset/' + set.id;
			} catch (er) { toast(er.message); }
		} }, _t('Create')), h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/vorlagen' }, _t('Cancel'))));
}

async function viewMilestoneSet(v, ME, { api }) {
	const id = location.hash.split('/')[2];
	const presets = await api('/template-presets');
	const set = (presets.milestone_sets || []).find(x => x.id === id);
	if (!set) { toast(_t('Unknown preset')); location.hash = '#/einstellungen/vorlagen'; return; }
	const { el, collect } = presetForm('milestones', set);
	put(v, lrPageHeader({ kicker: settingsBack('#/einstellungen/vorlagen', _t('Templates')), title: set.label,
		lede: set.builtin ? _t('Changes are stored as a customized copy of the built-in preset.') : null }), el,
		formActions(h('button', { class: 'lr-btn', onclick: async () => {
			try {
				await api('/template-presets/milestones/' + encodeURIComponent(set.id), { method: 'PUT', json: collect() });
				toast(_t('Saved'), false); location.hash = '#/einstellungen/vorlagen';
			} catch (er) { toast(er.message); }
		} }, _t('Save')), h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/einstellungen/vorlagen' }, _t('Cancel'))));
}

/* ---- Registrations across all events ---- */

async function viewAnmeldungen(v, ME, { api }) {
	const [rows, events] = await Promise.all([api('/registrations'), api('/events').catch(() => [])]);
	const open = new Set();
	const evOf = (r) => events.find(e => +e.id === +r.event_id);
	const evTitle = (id) => (events.find(e => +e.id === +id) || {}).title || '#' + id;
	const lv = listView({
		scope: 'anmeldungen',
		search: { placeholder: _t('Search registrations …'), text: r => [r.name, r.email, evTitle(r.event_id)].filter(Boolean).join(' ') },
		filters: [
			{ key: 'event', label: _t('Event'), options: [{ value: '', label: _t('Event') + ': ' + _t('All') }, ...events.map(e => ({ value: String(e.id), label: e.title }))],
				apply: (r, val) => String(r.event_id) === val },
			{ key: 'status', label: _t('Status'), options: [{ value: '', label: _t('Status') + ': ' + _t('All') }, ...['active', 'pending', 'waitlisted', 'cancelled'].map(s => ({ value: s, label: { active: BADGE_LABELS.aktiv, pending: _t('Not confirmed yet'), waitlisted: _t('Waiting list'), cancelled: BADGE_LABELS.cancelled }[s] }))],
				apply: (r, val) => r.status === val },
			{ key: 'payment', label: _t('Payment'), options: [{ value: '', label: _t('Payment') + ': ' + _t('All') }, ...['open', 'paid', 'waived'].map(s => ({ value: s, label: BADGE_LABELS[s] || s }))],
				apply: (r, val) => r.payment_state === val },
			{ key: 'age', label: _t('Age'), options: [{ value: '', label: _t('Age') + ': ' + _t('All') }, { value: 'out', label: _t('Outside the age range') }],
				apply: (r) => !!r.age_warning },
			{ key: 'double', label: _t('Registered twice?'), options: [{ value: '', label: _t('Registered twice?') + ' ' + _t('All') }, { value: 'yes', label: _t('Only possible double registrations') }],
				apply: (r) => (r.double_of || []).length > 0 },
		],
		sorts: [
			{ key: 'date', label: _t('Date'), value: r => r.created_at || 0 },
			{ key: 'name', label: _t('Name'), value: r => r.name || '' },
			{ key: 'member', label: _t('Members first'), value: r => memberRank(r) * 1e11 + (r.created_at || 0) },
		],
		card: (r) => registrationRow(r, evOf(r), {
			info: [evTitle(r.event_id)],
			badges: r.status === 'active' ? [] : [registrationBadge(r)],
			actions: [h('a', { class: 'lr-btn quiet', href: '#/detail/' + r.event_id }, _t('Open event'))],
			siblings: siblingsOf(r, rows), open, family: !!ME.caps['families.read'],
		}),
		empty: _t('No registrations.'),
	});
	lv.setRows(rows);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Events'), title: _t('Registrations') }), h('div', { class: 'lr-reg-all' }, lv.el));
}

/* ---- Families (guardians + children) ---- */

/** Switch between the families and the memberships. Whoever may only see one of them gets no switch. */
function familyTabs(ME, current) {
	if (!ME.caps['families.read'] || !ME.caps['presale.verify']) return null;
	const tab = (id, label, hash) => h('button', { type: 'button', class: id === current ? 'active' : '', 'aria-current': id === current ? 'page' : 'false', onclick: () => { location.hash = hash; } }, label);
	return h('div', { class: 'lr-tabs' }, tab('families', _t('All families'), '#/familien'), tab('memberships', _t('Memberships'), '#/familien/mitgliedschaften'));
}

async function viewFamilien(v, ME, ctx) {
	if (!ME.caps['families.read']) return viewMitgliedschaften(v, ME, ctx);
	const { api } = ctx;
	const families = await api('/families');
	const lv = listView({
		scope: 'familien',
		search: { placeholder: _t('Search families …'), text: g => [g.family_name, g.name, g.email, g.phone, g.mobile, g.city, ...g.emergency_contacts.map(c => c.name), ...(g.children || []).map(c => c.first_name + ' ' + c.last_name)].filter(Boolean).join(' ') },
		sorts: [
			{ key: 'name', label: _t('Name'), value: g => g.family_name || '' },
			{ key: 'children', label: _t('Children'), value: g => (g.children || []).length },
		],
		filters: families.some(g => g.possible_doubles.length) ? [
			{ key: 'double', label: _t('Double families'), options: [{ value: '', label: _t('Double families') + ': ' + _t('All') }, { value: 'yes', label: _t('Only possible double families') }],
				apply: (g) => g.possible_doubles.length > 0 },
		] : [],
		card: (g) => itemCard({
			title: g.family_name,
			href: '#/familie/' + g.id,
			meta: [g.name, g.email, g.mobile || g.phone, g.city],
			sub: h('div', { class: 'lr-small' },
				...(g.children || []).map(c => h('div', {}, [c.first_name + ' ' + c.last_name, c.birthdate ? formatDate(c.birthdate) : null, ageText(c)].filter(Boolean).join(' · '))),
				g.possible_doubles.length ? h('span', { class: 'lr-badge warn' }, _t('Stored twice?')) : null,
				g.emergency_contacts.length ? h('div', { class: 'lr-muted' }, _t('In an emergency: {names}', { names: g.emergency_contacts.map(c => c.name || c.phone).join(', ') })) : null),
		}),
		empty: _t('No families.'),
	});
	lv.setRows(families);
	const body = h('div', {}, lv.el);
	const create = () => window.LeiterrundeManual.newFamily(body, { api, cancel: () => put(body, lv.el), done: (r) => { toast(_t('Saved'), false); location.hash = '#/familie/' + r.guardian_id; } });
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Families'), title: _t('Families'),
		actions: ME.caps['families.write'] ? [h('button', { class: 'lr-btn secondary', type: 'button', onclick: create }, _t('New family'))] : [] }), familyTabs(ME, 'families'), body);
}

/** Like name_norm from the server. */
const nameKey = (first, last) => (first + ' ' + last).toLowerCase().replace(/[äöüß]/g, x => ({ ä: 'ae', ö: 'oe', ü: 'ue', ß: 'ss' })[x]).normalize('NFD').replace(/[^a-z0-9]/g, '');

/** Menu of a child. The forms open in `box` below its name. */
function childActions(c, g, box, { api, evTitle }, reload) {
	const fullName = (k) => k.first_name + ' ' + k.last_name;
	const name = fullName(c);
	const show = (title, fields, submit, onSubmit, note = null) => {
		const btn = h('button', { class: 'lr-btn', type: 'submit' }, submit);
		const form = h('form', { class: 'lr-form lr-formgrid lr-family-childform', onsubmit: async (ev) => {
			ev.preventDefault();
			btn.disabled = true;
			try { await onSubmit(); } catch (er) { toast(er.message); btn.disabled = false; }
		} },
		h('div', { class: 'lr-f col-12' }, h('strong', {}, title), note ? h('p', { class: 'lr-small lr-muted' }, note) : null),
		...fields, formActions(btn, h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => box.replaceChildren() }, _t('Cancel'))));
		box.replaceChildren(form);
		(form.querySelector('input') || btn).focus();
	};
	const moved = (id) => { toast(_t('{name} was moved', { name }), false); location.hash = '#/familie/' + id; };
	const keeps = _t('Registrations, membership and pre-sale access move along. Emails about existing registrations still go to the address given there.');
	const others = g.children.filter(k => k.id !== c.id);
	const mergeForm = (chosen, intro = null) => {
		const select = h('select', {}, ...others.map(k => h('option', { value: k.id, selected: k === chosen }, [fullName(k), k.birthdate ? formatDate(k.birthdate) : null].filter(Boolean).join(' · '))));
		const facts = h('ul', { class: 'lr-small lr-merge-facts' });
		const target = () => others.find(k => +k.id === +select.value);
		const draw = () => {
			const into = target();
			const open = (k) => (k.registrations || []).filter(r => r.status !== 'cancelled');
			const both = open(c).filter(r => open(into).some(o => +o.event_id === +r.event_id));
			const sibling = both.length && [...open(c), ...open(into)].some(r => r.ticket_id === 'sibling' && both.some(b => +b.event_id === +r.event_id));
			put(facts, ...[
				_t('{target} stays with this name and birthdate. {name} is removed.', { target: fullName(into), name }),
				_t('All registrations stay, with their status, payment and pocket money.'),
				both.length ? _t('Both are registered for: {events}. Cancel the registration that is not needed afterwards.', { events: [...new Set(both.map(r => evTitle(r.event_id)))].join(', ') }) : null,
				sibling ? _t('One of them has the sibling price. Check afterwards whether it still applies.') : null,
				c.membership && into.membership ? _t('Only one membership stays: the confirmed one, otherwise the one of {target}.', { target: fullName(into) }) : null,
				_t('This cannot be undone automatically.'),
			].filter(Boolean).map(text => h('li', {}, text)));
		};
		select.addEventListener('change', draw);
		draw();
		show(_t('Merge {name}', { name }), [field(_t('Same child as'), select, 6), h('div', { class: 'lr-f col-12' }, facts)], _t('Merge'), async () => {
			await api('/children/' + target().id + '/merge', { method: 'POST', json: { from_id: +c.id } });
			toast(_t('Children merged'), false); reload();
		}, intro);
	};
	return [
		{ label: _t('Edit'), onclick: () => {
			const first = h('input', { value: c.first_name, required: true, maxlength: 255 });
			const last = h('input', { value: c.last_name, required: true, maxlength: 255 });
			const birth = h('input', { type: 'date', value: c.birthdate, required: true, max: localDate() });
			show(_t('Edit child'), [field(_t('First name'), first, 4), field(_t('Last name'), last, 4), field(_t('Birthdate'), birth, 4)], _t('Save'), async () => {
				const same = others.find(k => k.birthdate === birth.value && k.name_norm === nameKey(first.value, last.value));
				if (same) { mergeForm(same, _t('This family already has a child with this name and birthdate. Is it the same child? Then merge the two.')); return; }
				await api('/children/' + c.id, { method: 'PUT', json: { first_name: first.value, last_name: last.value, birthdate: birth.value } });
				toast(_t('Saved'), false); reload();
			});
		} },
		others.length ? { label: _t('Merge with another child'), onclick: () => mergeForm(others[0]) } : null,
		{ label: _t('Move to another family'), onclick: () => {
			let target = null, all = null;
			const pick = combobox({
				placeholder: _t('Search families …'),
				onChange: (it) => { target = it; },
				search: async (q) => {
					all ??= (await api('/families')).filter(f => +f.id !== +g.id);
					const words = q.toLowerCase().split(/\s+/);
					return all.filter(f => { const text = [f.family_name, f.name, f.email, ...(f.children || []).map(k => k.first_name + ' ' + k.last_name)].join(' ').toLowerCase(); return words.every(w => text.includes(w)); })
						.slice(0, 20).map(f => ({ id: f.id, label: f.family_name, sublabel: [f.name, ...(f.children || []).map(k => k.first_name)].filter(Boolean).join(' · ') }));
				},
			});
			show(_t('Move {name}', { name }), [field(_t('New family'), pick, 12)], _t('Move'), async () => {
				if (!target) throw new Error(_t('Please select a family'));
				moved((await api('/children/' + c.id + '/move', { method: 'POST', json: { guardian_id: +target.id } })).guardian_id);
			}, keeps);
		} },
		{ label: _t('Move to a new family'), onclick: () => {
			const parent = h('input', { required: true, maxlength: 255 });
			const email = h('input', { type: 'email', maxlength: 320 });
			const mobile = h('input', { type: 'tel', maxlength: 100 });
			const consent = h('input', { type: 'checkbox' });
			show(_t('New family for {name}', { name }), [
				field(_t('Parent/guardian'), parent, 4), field(_t('Email'), email, 4), field(_t('Mobile'), mobile, 4),
				h('div', { class: 'lr-f col-12' }, checkField(_t('This person agrees that the data is stored for the next registration'), consent)),
			], _t('Create family'), async () => {
				moved((await api('/children/' + c.id + '/move', { method: 'POST', json: { name: parent.value, email: email.value, mobile: mobile.value, consent: consent.checked } })).guardian_id);
			}, keeps + ' ' + _t('The emergency contacts are copied.'));
		} },
		{ label: _t('Delete'), danger: true, onclick: async () => {
			if (!confirm(_t('Delete {name}? Membership and pre-sale access are deleted too. Past registrations stay without a name.', { name }))) return;
			try { await api('/children/' + c.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); } catch (er) { toast(er.message); }
		} },
	].filter(Boolean);
}

/** Families that may be the same one, with a button to merge them into this one. */
function doubleFamilies(g, families, canWrite, { api }, reload) {
	const self = families.find(f => +f.id === +g.id);
	const others = families.filter(f => self && self.possible_doubles.includes(f.id));
	if (!others.length) return null;
	const merge = async (f, btn) => {
		const consent = f.consent === g.consent ? '' : ' ' + _t('Only one of them agreed to storage. Afterwards the data is only kept as long as the events need it.');
		if (!confirm(_t('Merge "{other}" ({name}) into this family? Children, registrations and emergency contacts move here. This cannot be undone automatically.', { other: f.family_name, name: f.name }) + consent)) return;
		btn.disabled = true;
		try { await api('/families/' + g.id + '/merge', { method: 'POST', json: { from_id: f.id } }); toast(_t('Families merged'), false); reload(); }
		catch (er) { toast(er.message); btn.disabled = false; }
	};
	return h('section', { class: 'lr-family-doubles' }, h('h3', { class: 'lr-subhead' }, _t('Stored twice?')),
		h('p', { class: 'lr-muted' }, _t('These families have the same email address or the same child.')),
		h('ul', { class: 'lr-reglist' }, ...others.map(f => h('li', { class: 'lr-reg' }, h('div', { class: 'lr-reg-head' },
			h('div', {}, h('a', { href: '#/familie/' + f.id }, f.family_name), h('div', { class: 'lr-small lr-muted' }, [f.name, f.email, f.city, ...(f.children || []).map(c => c.first_name + ' ' + c.last_name)].filter(Boolean).join(' · '))),
			canWrite ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: (ev) => merge(f, ev.currentTarget) }, _t('Merge into this family')) : null)))));
}

async function viewFamilie(v, ME, ctx) {
	const { api } = ctx;
	const id = location.hash.split('/')[2];
	const [g, events, families] = await Promise.all([api('/families/' + id), api('/events').catch(() => []), api('/families').catch(() => [])]);
	const evTitle = (eid) => (events.find(e => +e.id === +eid) || {}).title || '#' + eid;
	const canWrite = ME.caps['families.write'];
	const day = (ts) => formatDate(tsDate(ts));
	const reload = () => viewFamilie(v, ME, ctx);
	const del = async () => {
		if (!confirm(_t('Delete family "{name}"? All stored data will be erased (GDPR).', { name: g.family_name }))) return;
		try { await api('/families/' + id, { method: 'DELETE' }); toast(_t('Deleted'), false); location.hash = '#/familien'; }
		catch (er) { toast(er.message); }
	};
	let form = null;
	if (canWrite) {
		const inputs = {};
		form = h('div', { class: 'lr-form lr-formgrid' });
		const wrap = (k, l, span) => {
			inputs[k] = h('input', { value: g[k] ?? '' });
			return h('div', { class: 'lr-f col-' + span }, h('label', { class: 'lr-flabel' }, l), inputs[k]);
		};
		// Mehrere Notfallkontakte: je Zeile Name + Telefon, leere Zeilen verwirft der Server.
		const contacts = [];
		const contactRows = h('div', { class: 'lr-f col-12' });
		const addContact = (c = {}) => {
			const row = {
				name: h('input', { value: c.name ?? '', maxlength: 255, 'aria-label': _t('Emergency contact') }),
				phone: h('input', { value: c.phone ?? '', maxlength: 100, type: 'tel', 'aria-label': _t('Emergency phone') }),
			};
			const el = h('div', { class: 'lr-formgrid' },
				h('div', { class: 'lr-f col-6' }, h('label', { class: 'lr-flabel' }, _t('Emergency contact')), row.name),
				h('div', { class: 'lr-f col-4' }, h('label', { class: 'lr-flabel' }, _t('Emergency phone')), row.phone),
				h('div', { class: 'lr-f col-2' }, h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => {
					contacts.splice(contacts.indexOf(row), 1);
					el.remove();
				} }, _t('Remove'))));
			contacts.push(row);
			contactRows.append(el);
		};
		(g.emergency_contacts.length ? g.emergency_contacts : [{}]).forEach(addContact);
		form.append(
			wrap('family_name', _t('Family name'), 6), wrap('name', _t('Parent/guardian'), 6),
			wrap('email', _t('Email'), 6),
			wrap('phone', _t('Phone'), 3), wrap('mobile', _t('Mobile'), 3),
			wrap('street', _t('Street'), 4), wrap('house_number', _t('No.'), 2),
			wrap('zip', _t('ZIP'), 2), wrap('city', _t('City'), 4),
			contactRows,
			h('div', { class: 'lr-f col-12' }, h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => addContact() }, _t('Add emergency contact'))),
			formActions(h('button', { class: 'lr-btn', onclick: async () => {
				try {
					const json = {};
					for (const k in inputs) json[k] = inputs[k].value;
					json.emergency_contacts = contacts.map(c => ({ name: c.name.value, phone: c.phone.value }));
					await api('/families/' + id, { method: 'PUT', json });
					toast(_t('Saved'), false); viewFamilie(v, ME, ctx);
				} catch (er) { toast(er.message); }
			} }, _t('Save'))));
	}
	put(v, lrPageHeader({
			kicker: _t('Leiterrunde · Families'), title: g.family_name,
			lede: [g.name, g.email, g.city].filter(Boolean).join(' · '),
			actions: canWrite ? [menuButton(_t('Actions'), [
				{ label: _t('Delete family (GDPR)'), danger: true, onclick: del },
			])] : [],
		}),
		factGroups([
			[_t('Contact'), [
				[_t('Parent/guardian'), g.name],
				[_t('Email'), mailLink(g.email)],
				[_t('Phone'), lineBreaks(telLink(g.mobile), g.phone !== g.mobile ? telLink(g.phone) : null)],
				[_t('Address'), lineBreaks([g.street, g.house_number].filter(Boolean).join(' '), [g.zip, g.city].filter(Boolean).join(' '))],
			]],
			[_t('In an emergency'), g.emergency_contacts.map(c => [c.name || _t('Without a name'), telLink(c.phone) || '–'])],
			[_t('Stored data'), [
				[_t('Consent to storage'), g.consent ? _t('Yes') : _t('No')],
				[_t('Stored until'), g.purge_after ? day(g.purge_after) : null],
				[_t('Known since'), g.created_at ? day(g.created_at) : null],
				[_t('Last registration'), g.last_used_at ? day(g.last_used_at) : null],
			]],
		]),
		doubleFamilies(g, families, canWrite, ctx, reload),
		form ? h('details', { class: 'lr-family-edit' }, h('summary', {}, _t('Change family data')), form) : null,
		h('h3', { class: 'lr-subhead' }, _t('Children')),
		(g.children || []).length ? h('div', {}, ...g.children.map(c => { const box = h('div', {}); return h('section', { class: 'lr-family-child' },
			h('div', { class: 'lr-family-childhead' },
				h('h4', {}, c.first_name + ' ' + c.last_name, c.link_state === 'pending' ? [' ', h('span', { class: 'lr-badge pending' }, _t('link pending'))] : null, ' ', window.LeiterrundeArchive.visitBadge((c.visits || []).length)),
				canWrite ? menuButton(_t('Actions'), childActions(c, g, box, { api, evTitle }, reload)) : null),
			box,
			h('p', { class: 'lr-muted' }, [
				c.birthdate ? formatDate(c.birthdate) : null, ageText(c), membershipText(c.membership),
			].filter(Boolean).join(' · ')),
			window.LeiterrundeArchive.visitText(c.visits),
			(c.registrations || []).length
				? h('ul', { class: 'lr-reglist' }, ...c.registrations.map(r => {
					const e = events.find(x => +x.id === +r.event_id);
					return registrationRow({ ...r, name: evTitle(r.event_id) }, e, {
						info: [e && e.start_date ? formatDate(e.start_date) : null],
						badges: [registrationBadge(r)],
						actions: e ? [h('a', { class: 'lr-small', href: '#/detail/' + r.event_id }, _t('Open event'))] : [],
					});
				}))
				: h('p', { class: 'lr-muted' }, _t('No registrations.'))); }))
			: emptyState(_t('No children.')),
		canWrite ? addChildBox(g, api, reload) : null);
}

function addChildBox(g, api, reload) {
	const box = h('div', {});
	const closed = () => put(box, h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => window.LeiterrundeManual.newChild(box, {
		api, family: g, cancel: closed, done: () => { toast(_t('Saved'), false); reload(); },
	}) }, _t('Add child')));
	closed();
	return box;
}

/* ---- Termine (internal recurring appointments) ---- */

const WD = [...Array(7)].map((_, i) => new Date(2024, 0, 1 + i).toLocaleDateString(lrLocale(), { weekday: 'long' }));
const POS = { 1: _t('1st'), 2: _t('2nd'), 3: _t('3rd'), 4: _t('4th'), '-1': _t('Last') };

const ruleLabel = (t) => {
	switch (t.freq) {
		case 'weekly': return _t('Weekly · {wd}', { wd: WD[(t.weekday || 1) - 1] });
		case 'monthly_weekday': return _t('Monthly · {pos} {wd}', { pos: POS[t.month_pos] || t.month_pos, wd: WD[(t.weekday || 1) - 1] });
		case 'monthly_date': return _t('Monthly · day {d}', { d: t.month_day });
		default: return _t('Once');
	}
};
const timeLabel = (t) => t.all_day ? _t('All day') : (t.start_time || '') + (t.end_time ? '–' + t.end_time : '');
const audLabel = (t, roles) => {
	if (t.audience_roles === undefined && t.audience_persons === undefined) return '–';
	const rs = JSON.parse(t.audience_roles || '[]'), ps = JSON.parse(t.audience_persons || '[]');
	if (!rs.length && !ps.length) return _t('Editors only');
	return rs.map(r => _t(roles[r] || r)).concat(ps.length ? [_n('%n person', '%n persons', ps.length)] : []).join(', ');
};

async function viewTermine(v, ME, { api }) {
	const [termine, meta] = await Promise.all([api('/termine'), api('/termine/audience-meta').catch(() => ({ roles: {} }))]);
	const canWrite = ME.caps['events.write'];
	const lv = listView({
		scope: 'termine',
		search: { placeholder: _t('Search appointments …'), text: t => [t.title, t.location].filter(Boolean).join(' ') },
		sorts: [
			{ key: 'next', label: _t('Next date'), value: t => t.next_dates[0] || '9999' },
			{ key: 'title', label: _t('Title'), value: t => t.title || '' },
		],
		card: (t) => itemCard({
			title: t.title,
			href: '#/termin/' + t.id,
			meta: [t.next_dates[0] ? formatDate(t.next_dates[0]) : _t('past'), timeLabel(t)].filter(Boolean).join(' · '),
			sub: [ruleLabel(t), audLabel(t, meta.roles)].filter(s => s && s !== '–').join(' · '),
		}),
		empty: _t('No appointments.'),
	});
	lv.setRows(termine);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Termine'), title: _t('Termine'),
		actions: canWrite ? [h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/termin-neu' }, _t('New appointment'))] : [] }),
		lv.el);
}

function terminForm(t, meta, persons) {
	const audRoles = JSON.parse(t.audience_roles || '[]');
	const audPersons = (JSON.parse(t.audience_persons || '[]') || []).map(Number);
	const titleI = h('input', { value: t.title || '' });
	const loc = h('input', { value: t.location || '' });
	const desc = h('textarea', { rows: 3 }, t.description || '');
	const start = h('input', { type: 'date', value: t.start_date || '' });
	const until = h('input', { type: 'date', value: t.recur_until || '' });
	const allDay = h('input', { type: 'checkbox' });
	allDay.checked = t.all_day !== false && t.all_day !== 0;
	const sTime = h('input', { type: 'time', value: t.start_time || '' });
	const eTime = h('input', { type: 'time', value: t.end_time || '' });
	const freq = h('select', {}, ...[['once', _t('Once')], ['weekly', _t('Weekly')], ['monthly_weekday', _t('Monthly · by weekday')], ['monthly_date', _t('Monthly · by date')]]
		.map(([val, l]) => h('option', { value: val, selected: (t.freq || 'once') === val }, l)));
	const wdSel = h('select', {}, ...WD.map((n, i) => h('option', { value: i + 1, selected: t.weekday === i + 1 }, n)));
	const posSel = h('select', {}, ...[1, 2, 3, 4, -1].map(p => h('option', { value: p, selected: t.month_pos === p }, POS[p])));
	const mDay = h('input', { type: 'number', min: 1, max: 31, value: t.month_day || '' });
	const wdField = field(_t('Weekday'), wdSel, 3);
	const posField = field(_t('Position'), posSel, 3);
	const mdayField = field(_t('Day of month'), mDay, 3);
	const untilField = field(_t('Recurring until (optional)'), until, 3);
	const timeField = field(_t('Time'), h('span', {}, sTime, ' – ', eTime), 4);
	const applyFreq = () => {
		const f = freq.value;
		wdField.style.display = (f === 'weekly' || f === 'monthly_weekday') ? '' : 'none';
		posField.style.display = (f === 'monthly_weekday') ? '' : 'none';
		mdayField.style.display = (f === 'monthly_date') ? '' : 'none';
		untilField.style.display = (f === 'once') ? 'none' : '';
	};
	freq.addEventListener('change', applyFreq); applyFreq();
	const applyDay = () => { timeField.style.display = allDay.checked ? 'none' : ''; };
	allDay.addEventListener('change', applyDay); applyDay();

	const roleIds = Object.keys(meta.roles);
	const roleBoxes = roleIds.map(r => { const c = h('input', { type: 'checkbox' }); c.checked = audRoles.includes(r); return c; });
	const chips = h('div', { class: 'lr-chips' });
	const pname = (pid) => { const p = persons.find(x => +x.id === +pid); return p ? p.last_name + ', ' + p.first_name : '#' + pid; };
	const renderChips = () => {
		chips.textContent = '';
		for (const pid of audPersons) chips.append(h('span', { class: 'lr-chip' }, pname(pid),
			h('button', { class: 'lr-chip-x', type: 'button', onclick: () => { audPersons.splice(audPersons.indexOf(pid), 1); renderChips(); } }, '×')));
	};
	renderChips();
	const picker = personPicker({ persons, onChange: (id) => { if (id && !audPersons.includes(+id)) { audPersons.push(+id); renderChips(); } } });

	const el = h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Title'), titleI, 8), field(_t('Location'), loc, 4),
		field(_t('Date / series start'), start, 3), untilField,
		h('div', { class: 'lr-f col-2' }, h('label', { class: 'lr-flabel' }, ' '), checkField(_t('All day'), allDay)),
		timeField,
		field(_t('Repetition'), freq, 4), wdField, posField, mdayField,
		h('div', { class: 'lr-f col-12' },
			h('label', { class: 'lr-flabel' }, _t('Audience')),
			h('p', { class: 'lr-small lr-muted' }, _t('Visible to selected roles and people only. With nothing selected only editors can see this appointment.')),
			h('div', {}, ...roleIds.map((r, i) => h('label', { class: 'lr-check', style: 'display:inline-flex;margin:0 14px 6px 0' }, roleBoxes[i], ' ' + _t(meta.roles[r])))),
			h('div', { style: 'max-width:340px' }, picker), chips),
		field(_t('Description'), desc, 12));

	const collect = () => {
		const body = {
			title: titleI.value, location: loc.value || null, description: desc.value || null,
			start_date: start.value, all_day: allDay.checked, freq: freq.value,
			audience_roles: JSON.stringify(roleIds.filter((r, i) => roleBoxes[i].checked)),
			audience_persons: JSON.stringify(audPersons),
		};
		if (!allDay.checked) { body.start_time = sTime.value || null; body.end_time = eTime.value || null; }
		if (freq.value === 'weekly' || freq.value === 'monthly_weekday') body.weekday = +wdSel.value;
		if (freq.value === 'monthly_weekday') body.month_pos = +posSel.value;
		if (freq.value === 'monthly_date') body.month_day = +mDay.value;
		if (freq.value !== 'once') body.recur_until = until.value || null;
		return body;
	};
	return { el, collect };
}

async function viewTerminNeu(v, ME, { api, coreApi }) {
	const [meta, persons] = await Promise.all([
		api('/termine/audience-meta'),
		coreApi('/persons/options').catch(() => []),
	]);
	const { el, collect } = terminForm({ freq: 'once', all_day: true }, meta, persons);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Termine'), title: _t('New appointment') }), el,
		formActions(
			h('button', { class: 'lr-btn', onclick: async () => {
				try {
					const t = await api('/termine', { method: 'POST', json: collect() });
					toast(_t('Created'), false); location.hash = '#/termin/' + t.id;
				} catch (e) { toast(e.message); }
			} }, _t('Create')),
			h('button', { class: 'lr-btn secondary', onclick: () => location.hash = '#/termine' }, _t('Cancel'))));
}

async function viewTermin(v, ME, ctx) {
	const { api, coreApi } = ctx;
	const id = location.hash.split('/')[2];
	const t = await api('/termine/' + id);
	const canWrite = ME.caps['events.write'];
	const dates = h('ul', {}, ...(t.next_dates || []).map(d => h('li', {}, formatDate(d))));
	if (!canWrite) {
		put(v, lrPageHeader({ kicker: _t('Leiterrunde · Termine'), title: t.title,
			lede: [ruleLabel(t), timeLabel(t), t.location || ''].filter(Boolean).join(' · ') }),
			t.description ? h('p', {}, t.description) : null,
			h('h3', { class: 'lr-subhead' }, _t('Next dates')), dates);
		return;
	}
	const [meta, persons] = await Promise.all([
		api('/termine/audience-meta'),
		coreApi('/persons/options').catch(() => []),
	]);
	const { el, collect } = terminForm(t, meta, persons);
	const del = async () => {
		if (!confirm(_t('Delete appointment "{title}"? This cannot be undone.', { title: t.title }))) return;
		try { await api('/termine/' + id, { method: 'DELETE' }); toast(_t('Deleted'), false); location.hash = '#/termine'; }
		catch (er) { toast(er.message); }
	};
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Termine'), title: t.title,
		lede: ruleLabel(t),
		actions: [menuButton(_t('Actions'), [{ label: _t('Delete'), danger: true, onclick: del }])] }),
		h('h3', { class: 'lr-subhead' }, _t('Next dates')), dates, el,
		formActions(h('button', { class: 'lr-btn', onclick: async () => {
			try {
				await api('/termine/' + id, { method: 'PUT', json: collect() });
				toast(_t('Saved'), false); viewTermin(v, ME, ctx);
			} catch (er) { toast(er.message); }
		} }, _t('Save'))));
}

/* ---- Emails to families ---- */

const ownFieldsOf = (text, known) => [...new Set([...text.matchAll(/\{([\p{L}\p{N}][\p{L}\p{N} _-]{0,39})\}/gu)].map(m => m[1].toLowerCase()))].filter(n => !known.has(n));
/** Filled in by themselves, from the team and the settings, unless the event has its own value. */
const AUTO_NAMES = ['leitung', 'leitung mail', 'versicherung', 'fotolink', 'fotogalerie'];
const autoSources = (names) => [names.includes('leitung') ? _t('The name comes from the team: give the person the role "Leitung".') : null, names.includes('leitung mail') ? _t('The email address is the one of the event. You enter it under "Settings", "Title, date and place".') : null, names.includes('versicherung') ? _t('The insurance is the same for all events. You enter it under "Settings", "Insurance".') : null, names.includes('fotolink') || names.includes('fotogalerie') ? _t('The links for photos exist once you switch them on under "Settings", "Folders and photos".') : null].filter(Boolean).join(' ');
const BANK_NAMES = ['konto', 'kontoinhaber', 'iban', 'bic', 'bank'];
/** Sections {wenn x} ... {ende x} that the team switches on per event. */
const SECTION = /\{wenn ([\p{L}\p{N}][\p{L}\p{N} _-]{0,34})\}\n?([\s\S]*?)\{ende \1\}\n?/giu;
const sectionNames = (text) => [...new Map([...text.matchAll(SECTION)].map(m => [m[1].toLowerCase(), m[1]])).values()];
const PLACEHOLDER_HINTS = {
	kind: _t('Name of the child, or of all siblings'), eltern: _t('Name of the parent'), veranstaltung: _t('Title of the event'), zeitraum: _t('First to last day'),
	beginn: _t('First day'), ende: _t('Last day'), ort: _t('Location'), beschreibung: _t('Description'), beitrag: _t('Amount for the whole family'),
	familie: _t('Link to the family page'), absender: _t('Name of the sender'), zahlung: _t('Amount, bank account and reference'), überweisung: _t('Amount and reference, without the bank account'),
	konto: _t('Bank account of the event: holder, IBAN, BIC and bank'), kontoinhaber: _t('Holder of the bank account'), iban: _t('IBAN of the bank account'), bic: _t('BIC of the bank account'), bank: _t('Name of the bank'),
	leitung: _t('Who has the role "Leitung" in the team'), 'leitung mail': _t('Email address of the event'), versicherung: _t('Insurance from the settings'), fotolink: _t('Link for parents to upload photos'), fotogalerie: _t('Link for parents to view the photos you chose'),
	widerruf: _t('Link for the withdrawal'), kontakt: _t('Contact from the settings of the website plugin'),
};
const MAIL_ERRORS = {
	no_address: _t('No valid email address'), not_sent: _t('The email server did not accept it'),
	missing: _t('A placeholder has no value any more'), unclear: _t('Interrupted while sending. It may have arrived.'), internal: _t('Internal error'),
};
const familyCount = (list) => new Set(list.filter(r => r.email).map(r => r.email.toLowerCase())).size;
const newRequestId = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');

/** Subject and text with buttons for the placeholders. onChange runs after every edit. */
function mailTextFields({ subject = '', body = '', known, onChange = () => {} }) {
	const subjectIn = h('input', { type: 'text', maxlength: 200, value: subject, oninput: onChange });
	const bodyIn = h('textarea', { rows: 14, maxlength: 8000, oninput: onChange });
	bodyIn.value = body;
	let last = bodyIn;
	for (const el of [subjectIn, bodyIn]) el.addEventListener('focus', () => { last = el; });
	const insert = (name) => {
		last.setRangeText('{' + name + '}', last.selectionStart ?? last.value.length, last.selectionEnd ?? last.value.length, 'end');
		last.focus();
		onChange();
	};
	const chips = h('div', { class: 'lr-mail-chips', role: 'group', 'aria-label': _t('Insert placeholder') },
		...known.map(n => h('button', { class: 'lr-chip', type: 'button', title: PLACEHOLDER_HINTS[n] || null, onclick: () => insert(n) }, '{' + n + '}')));
	return {
		el: h('div', { class: 'lr-formgrid' }, field(_t('Subject'), subjectIn, 12), field(_t('Text'), bodyIn, 12),
			h('div', { class: 'lr-f col-12' }, chips, h('p', { class: 'lr-small lr-muted' },
				_t('Click to insert. You can also make up your own, for example {example}: you then fill it in per event.', { example: '{treffpunkt}' })),
				h('p', { class: 'lr-small lr-muted' }, _t('A section that only some events need goes between {start} and {end}. You switch it on per event.', { start: '{wenn vortreffen}', end: '{ende vortreffen}' })))),
		get: () => ({ subject: subjectIn.value, body: bodyIn.value }),
		set: (t) => { subjectIn.value = t.subject; bodyIn.value = t.body; onChange(); },
	};
}

const mailPreview = (box, text) => {
	put(box, h('section', { class: 'lr-mail-preview' }, h('h4', {}, text.subject), h('div', { class: 'lr-mail-body' }, text.body)));
	box.scrollIntoView({ block: 'nearest' });
};

/** Form for a message or for the event's own confirmation. */
function mailComposer(e, api, data, templates, { confirmation = false, start = {}, done, cancel }) {
	const known = new Set([...data.known.message, ...data.known.confirmation]);
	const values = new Map(Object.entries(data.fields));
	const requestId = newRequestId();
	const ownBox = h('div', {});
	const previewBox = h('div', { 'aria-live': 'polite' });
	let shown = null;
	const drawOwn = () => {
		const { subject, body } = text.get();
		const all = subject + '\n' + body;
		const sections = sectionNames(all);
		const visible = withSections(all);
		const used = ownFieldsOf(visible, known);
		const names = used.filter(n => !AUTO_NAMES.includes(n));
		const auto = used.filter(n => AUTO_NAMES.includes(n));
		const missing = ownEventValues(visible);
		const key = [sections, names, auto, missing].map(x => x.join('|')).join('#');
		if (key === shown) return;
		shown = key;
		put(ownBox, sections.length ? h('section', { class: 'lr-settings-group' }, h('h4', {}, _t('Sections for this event')),
			...sections.map(n => {
				const on = h('input', { type: 'checkbox', onchange: () => { values.set('wenn ' + n.toLowerCase(), on.checked ? 'ja' : ''); drawOwn(); } });
				on.checked = !!values.get('wenn ' + n.toLowerCase());
				return checkField(n[0].toUpperCase() + n.slice(1), on);
			})) : null,
		names.length ? h('section', { class: 'lr-settings-group' }, h('h4', {}, _t('Details for this event')),
			h('div', { class: 'lr-formgrid' }, ...names.map(n => {
				const el = h('textarea', { rows: n === 'packliste' ? 8 : 1, maxlength: 2000, oninput: () => values.set(n, el.value) });
				el.value = values.get(n) || '';
				return field('{' + n + '}', el, 12);
			}))) : null,
		auto.length ? h('section', { class: 'lr-settings-group' }, h('h4', {}, _t('Filled in automatically')),
			h('p', { class: 'lr-small lr-muted' }, autoSources(auto) + ' ' + _t('Only enter something here if it is different for this event.')),
			h('div', { class: 'lr-formgrid' }, ...auto.map(n => {
				const el = h('textarea', { rows: 1, maxlength: 2000, placeholder: data.auto[n] || _t('Not entered yet'), oninput: () => values.set(n, el.value) });
				el.value = values.get(n) || '';
				return field('{' + n + '}', el, 12);
			}))) : null,
		missingNote(missing.filter(n => !BANK_NAMES.includes(n)), (names) => _t('Not entered for this event yet: {names}. Add it under "Settings".', { names })),
		missingNote(missing.filter(n => BANK_NAMES.includes(n)), (names) => (e.bank_account_id ? _t('The bank account has no value for {names}. Add it in the finance app under "Bank accounts".', { names })
			: _t('No bank account chosen yet for {names}. Choose it under "Settings", "Prices and bank account".', { names }))));
	};
	const missingNote = (names, sentence) => (names.length ? h('p', { class: 'lr-eventerror' }, sentence(names.map(n => '{' + n + '}').join(', '))) : null);
	const withSections = (all) => all.replace(SECTION, (_, n, inner) => (values.get('wenn ' + n.toLowerCase()) ? inner : ''));
	const ownEventValues = (all) => ['ort', 'beschreibung', ...BANK_NAMES].filter(n => all.toLowerCase().includes('{' + n + '}') && !data.event_values[n]);
	const text = mailTextFields({ subject: start.subject, body: start.body, known: [...(confirmation ? data.known.confirmation : data.known.message), ...AUTO_NAMES], onChange: () => drawOwn() });
	const fields = () => {
		const { subject, body } = text.get();
		const all = subject + '\n' + body;
		return Object.fromEntries([...ownFieldsOf(withSections(all), known), ...sectionNames(all).map(n => 'wenn ' + n.toLowerCase())].map(n => [n, values.get(n) || '']));
	};

	const all = [...templates.own.map(t => ({ ...t, key: 'own-' + t.id })), ...templates.builtin.map(t => ({ ...t, key: t.id }))];
	const pick = h('select', { onchange: () => {
		const t = all.find(x => x.key === pick.value);
		const now = text.get();
		if (!t) return;
		if ((now.subject || now.body) && !confirm(_t('Replace the current text with this template?'))) { pick.value = ''; return; }
		text.set(t);
	} }, h('option', { value: '' }, _t('Choose a template …')),
	templates.own.length ? h('optgroup', { label: _t('Your templates') }, ...templates.own.map(t => h('option', { value: 'own-' + t.id }, t.name))) : null,
	h('optgroup', { label: _t('Examples') }, ...templates.builtin.map(t => h('option', { value: t.id }, t.name))));

	// Recipients
	const confirmed = data.recipients.filter(r => r.status === 'active');
	const selected = new Set();
	const later = h('input', { type: 'checkbox' });
	const sendAt = h('input', { type: 'datetime-local' });
	const radio = (value, title, hint) => h('label', { class: 'lr-choice' }, h('input', { type: 'radio', name: 'lr-mail-to', value, onchange: () => drawTo() }),
		h('span', {}, title, h('span', { class: 'lr-small lr-muted' }, hint)));
	const counter = h('p', { class: 'lr-small lr-muted', 'aria-live': 'polite' });
	const STATUS = { active: _t('Confirmed'), pending: _t('Not confirmed yet'), waitlisted: _t('Waiting list') };
	const people = [...data.recipients].sort((a, b) => a.name.localeCompare(b.name, lrLocale()));
	const boxes = new Map(people.map(r => {
		const box = h('input', { type: 'checkbox', onchange: () => { box.checked ? selected.add(r.id) : selected.delete(r.id); count(); } });
		if (!r.email) box.disabled = true;
		return [r.id, box];
	}));
	const rows = people.map(r => {
		const row = h('li', {}, h('label', { class: 'lr-check' }, boxes.get(r.id), h('span', {}, r.name, h('span', { class: 'lr-small lr-muted' }, [r.email || _t('No valid email address'), r.status === 'active' ? null : STATUS[r.status]].filter(Boolean).join(' · ')))));
		row._text = (r.name + ' ' + (r.email || '')).toLowerCase();
		return row;
	});
	const search = h('input', { type: 'search', placeholder: _t('Search registrations …'), 'aria-label': _t('Search registrations …'), oninput: () => {
		const q = search.value.trim().toLowerCase();
		for (const row of rows) row.hidden = !row._text.includes(q);
	} });
	const chooser = h('div', { class: 'lr-mail-people' }, search, h('ul', {}, ...rows));
	const to = h('div', { class: 'lr-choices', role: 'radiogroup', 'aria-label': _t('Recipients') },
		radio('confirmed', _t('All confirmed registrations'), _n('%n family', '%n families', familyCount(confirmed))),
		radio('selected', _t('Only selected ones'), _t('Also possible for registrations on the waiting list or not confirmed yet.')),
		radio('later', _t('Nobody now, only later registrations'), _t('Whoever is confirmed from now on gets the email automatically.')));
	to.querySelector('input').checked = true;
	const audience = () => to.querySelector('input:checked').value;
	const targets = () => (audience() === 'confirmed' ? confirmed : (audience() === 'selected' ? data.recipients.filter(r => selected.has(r.id)) : []));
	const count = () => { counter.textContent = audience() === 'later' ? '' : _n('%n family gets this email. Siblings share one.', '%n families get this email. Siblings share one.', familyCount(targets())); };
	const over = (e.end_date || e.start_date) < localDate();
	const laterBox = h('div', {}, checkField(_t('Later registrations get this email too'), later),
		h('p', { class: 'lr-small lr-muted' }, _t('Once each, within a few minutes after the confirmation, until the event is over. You can stop it at any time.')));
	const whenBox = field(_t('Send at'), sendAt, 6, _t('Leave empty to send now.'));
	const drawTo = () => {
		chooser.hidden = audience() !== 'selected';
		laterBox.hidden = over || audience() === 'later';
		whenBox.hidden = audience() === 'later';
		count();
	};
	if (over) to.querySelector('[value=later]').disabled = true;

	const sample = () => (confirmation ? confirmed : targets())[0]?.id ?? null;
	const busy = (fn) => async (ev) => {
		const btn = ev.currentTarget;
		btn.disabled = true;
		try { await fn(); } catch (er) { toast(er.message); }
		btn.disabled = false;
	};
	const example = () => ({ ...text.get(), fields: fields(), confirmation, registration_id: sample() });
	const send = busy(async () => {
		if (confirmation) {
			const r = await api('/events/' + e.id + '/confirmation-mail', { method: 'PUT', json: { ...text.get(), fields: fields() } });
			if (r.sync_result && !r.sync_result.ok) toast(_t('Saved, sync error: ') + r.sync_result.error);
			else toast(_t('Saved'), false);
			done();
			return;
		}
		const n = familyCount(targets());
		const at = audience() === 'later' ? null : fromLocalInput(sendAt.value);
		if (at !== null && at * 1000 <= Date.now()) throw new Error(_t('This time is in the past'));
		if (audience() !== 'later' && !n && !(at && audience() === 'confirmed')) throw new Error(_t('Please choose who gets the email'));
		const question = audience() === 'later' ? _t('Send this email to all registrations that are confirmed from now on?')
			: (at ? (audience() === 'confirmed' ? _t('Send this email on {time} to everyone who is confirmed by then?', { time: formatDateTime(at) }) : _n('Send this email on {time} to %n family?', 'Send this email on {time} to %n families?', n, { time: formatDateTime(at) }))
				: _n('Send this email to %n family now? This cannot be undone.', 'Send this email to %n families now? This cannot be undone.', n));
		if (!confirm(question)) return;
		await api('/events/' + e.id + '/mails', { method: 'POST', json: {
			...text.get(), fields: fields(), audience: audience(), registration_ids: audience() === 'selected' ? [...selected] : [],
			auto_later: audience() === 'later' || (!over && later.checked), send_at: at, request_id: requestId, expected: n,
		} });
		toast(at ? _t('Planned') : (audience() === 'later' ? _t('Saved') : _t('Sending')), false);
		done();
	});
	const saveTemplate = busy(async () => {
		const name = prompt(_t('Name of the template'), text.get().subject.replace(/[:\s]*\{veranstaltung\}/i, ''));
		if (!name) return;
		const t = await api('/mail-templates', { method: 'POST', json: { name, ...text.get() } });
		templates.own.push(t);
		toast(_t('Template saved'), false);
	});
	const group = (title, ...children) => h('section', { class: 'lr-settings-group' }, h('h4', {}, title), ...children);
	const el = h('div', { class: 'lr-panel lr-panel-open lr-mail-form' },
		h('h3', {}, confirmation ? _t('Own confirmation email') : _t('New message')),
		confirmation ? h('p', { class: 'lr-muted' }, _t('Families get this text instead of the usual confirmation, as soon as their registration is confirmed. Payment details, the link to the family page and the withdrawal are added at the end if you leave them out.')) : null,
		group(_t('Template'), pick),
		group(_t('Email'), text.el),
		ownBox,
		confirmation ? null : group(_t('Recipients'), to, chooser, counter, laterBox, h('div', { class: 'lr-formgrid' }, whenBox)),
		previewBox,
		formActions(
			h('button', { class: 'lr-btn', type: 'button', onclick: send }, confirmation ? _t('Save') : _t('Send …')),
			h('button', { class: 'lr-btn secondary', type: 'button', onclick: busy(async () => mailPreview(previewBox, await api('/events/' + e.id + '/mails/preview', { method: 'POST', json: example() }))) }, _t('Preview')),
			h('button', { class: 'lr-btn secondary', type: 'button', title: data.my_email || null, onclick: busy(async () => {
				const r = await api('/events/' + e.id + '/mails/test', { method: 'POST', json: example() });
				toast(_t('Test sent to {email}', { email: r.email }), false);
			}) }, _t('Test to me')),
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: saveTemplate }, _t('Save as template')),
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: cancel }, _t('Cancel'))));
	drawOwn();
	drawTo();
	return el;
}

function mailCard(m, e, api, refresh, reuse) {
	const by = (s) => m.recipients.filter(r => r.status === s);
	const families = (list) => new Set(list.map((r, i) => r.family || 'x' + i)).size;
	const sent = families(by('sent'));
	const open = families([...by('queued'), ...by('sending')]);
	const failed = by('failed');
	const act = async (path, question) => {
		if (question && !confirm(question)) return;
		try { refresh(await api('/mails/' + m.id + path, { method: 'POST', json: {} })); } catch (er) { toast(er.message); }
	};
	const active = m.auto_later && m.status === 'started' && (e.end_date || e.start_date) >= localDate();
	const badges = [
		m.status === 'planned' ? h('span', { class: 'lr-badge info' }, _t('Planned for {time}', { time: formatDateTime(m.send_at) })) : null,
		m.status === 'stopped' ? h('span', { class: 'lr-badge missing' }, _t('Stopped')) : null,
		active ? h('span', { class: 'lr-badge info' }, _t('Also for later registrations')) : null,
		open ? h('span', { class: 'lr-badge warn' }, _n('%n still to send', '%n still to send', open)) : null,
		failed.length ? h('span', { class: 'lr-badge fail' }, _n('%n failed', '%n failed', failed.length)) : null,
		sent ? h('span', { class: 'lr-badge ok' }, _n('sent to %n family', 'sent to %n families', sent)) : null,
	];
	const label = { sent: _t('Email sent'), queued: _t('Waiting'), sending: _t('Sending'), failed: _t('Failed'), covered: _t('Family already has it') };
	const list = m.recipients.filter(r => label[r.status]).sort((a, b) => (a.name || '').localeCompare(b.name || '', lrLocale()));
	return h('details', { class: 'lr-panel lr-mail' },
		h('summary', {}, h('span', { class: 'lr-mail-title' }, m.subject), h('span', { class: 'lr-mail-badges' }, ...badges.filter(Boolean))),
		h('div', {},
			h('p', { class: 'lr-small lr-muted' }, _t('Written on {time} by {name}', { time: formatDateTime(m.created_at), name: m.created_by })),
			h('div', { class: 'lr-mail-body' }, m.body),
			list.length ? h('ul', { class: 'lr-mail-log' }, ...list.map(r => h('li', {}, h('span', {}, r.name || _t('Cancelled or deleted')),
				h('span', { class: 'lr-small lr-muted' }, label[r.status] + (r.status === 'sent' ? ' ' + formatDateTime(r.changed_at) : '') + (r.error ? ': ' + MAIL_ERRORS[r.error] : ''))))) : null,
			formActions(
				...[m.status !== 'stopped' && (m.status === 'planned' || active || open) ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => act('/stop', m.status === 'planned' ? _t('Do not send this email?') : _t('Stop this email? Whoever already has it keeps it.')) }, m.status === 'planned' ? _t('Withdraw') : _t('Stop')) : null,
					failed.length && m.status !== 'stopped' ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => act('/retry', failed.some(r => r.error === 'unclear') ? _t('For some families it is unclear whether the email arrived. They may get it twice. Try again?') : null) }, _t('Try again')) : null,
					h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => reuse(m) }, _t('Use text again'))].filter(Boolean))));
}

/** Emails written by the team. The confirmation has its place in the settings, it is set up only once. */
async function mailsTab(c, ctx, data = null) {
	const { e, api, go } = ctx;
	const templates = await api('/mail-templates');
	data = data || await api('/events/' + e.id + '/mails');
	const refresh = (d = null) => mailsTab(c, ctx, d).catch(er => toast(er.message));
	const compose = h('div', {});
	const close = () => put(compose);
	const write = (opts) => { put(compose, mailComposer(e, api, data, templates, { ...opts, done: () => refresh(), cancel: close })); compose.scrollIntoView({ block: 'start' }); };
	put(c,
		h('div', { class: 'lr-mail-new' }, h('button', { class: 'lr-btn', type: 'button', onclick: () => write({}) }, _t('New message'))),
		compose,
		data.mails.length ? h('div', {}, ...data.mails.map(m => mailCard(m, e, api, refresh, (x) => write({ start: { subject: x.subject, body: x.body } })))) : emptyState(_t('No messages yet.')),
		h('p', { class: 'lr-small lr-muted' }, _t('The email that confirms a registration is in the settings.'), ' ',
			h('button', { class: 'lr-link', type: 'button', onclick: () => go('settings', 'confirmation') }, _t('Open confirmation email'))));
}

/** The email every family gets when its registration is confirmed. */
async function confirmationSection(c, ctx) {
	const { e, api, saved } = ctx;
	const [templates, data] = await Promise.all([api('/mail-templates'), api('/events/' + e.id + '/mails')]);
	const refresh = () => saved();
	const compose = h('div', {});
	const write = (start) => {
		put(compose, mailComposer(e, api, data, templates, { confirmation: true, start, done: refresh, cancel: refresh }));
		compose.scrollIntoView({ block: 'start' });
	};
	const own = data.confirmation;
	const usual = async () => {
		if (!confirm(_t('Go back to the usual confirmation? Your text for this event is lost.'))) return;
		try {
			const r = await api('/events/' + e.id + '/confirmation-mail', { method: 'PUT', json: {} });
			if (r.sync_result && !r.sync_result.ok) toast(_t('Saved, sync error: ') + r.sync_result.error);
			refresh();
		} catch (er) { toast(er.message); }
	};
	const firstText = templates.builtin.find(t => t.id === 'confirmation');
	put(c,
		h('div', { class: 'lr-regstate' },
			h('div', { class: 'lr-regstate-text' }, h('div', {}, h('strong', {}, _t('Confirmation email')), ' ',
				h('span', { class: 'lr-badge ' + (own && !data.confirmation_missing.length ? 'ok' : 'missing') }, own ? _t('Own text') : _t('Usual text'))),
			h('div', { class: 'lr-small lr-muted' }, own ? own.subject : _t('Every family gets it when the registration is confirmed. You can write your own with location, meeting point and insurance.')),
			own && data.confirmation_missing.length ? h('p', { class: 'lr-eventerror' }, _t('Families get the usual confirmation until these are filled in: {names}', { names: data.confirmation_missing.map(n => '{' + n + '}').join(', ') }), ' ', autoSources(data.confirmation_missing)) : null,
			own && data.website_ready === false ? h('p', { class: 'lr-eventerror' }, _t('The plugin on the website is too old for this. Families get the usual confirmation until you update it to 3.10.0 or newer.')) : null),
			h('div', { class: 'lr-regstate-actions' },
				own ? h('button', { class: 'lr-btn quiet', type: 'button', onclick: usual }, _t('Usual text')) : null,
				h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => write(own || firstText) }, own ? _t('Edit') : _t('Write own text')))),
		own ? h('section', { class: 'lr-mail-preview' }, h('h4', {}, own.subject), h('div', { class: 'lr-mail-body' }, own.body)) : null,
		compose);
}

async function viewMailTemplates(v, ME, { api, notice = null }) {
	const data = await api('/mail-templates');
	const reload = (notice) => viewMailTemplates(v, ME, { api, notice });
	const known = ['kind', 'eltern', 'veranstaltung', 'zeitraum', 'beginn', 'ende', 'ort', 'beschreibung', 'beitrag', 'familie', 'absender', ...BANK_NAMES, ...AUTO_NAMES, 'zahlung', 'überweisung', 'widerruf', 'kontakt'];
	const box = h('div', {}, notice);
	const edit = (t) => {
		const name = h('input', { type: 'text', maxlength: 100, value: t.name || '' });
		const text = mailTextFields({ subject: t.subject, body: t.body, known });
		put(box, h('div', { class: 'lr-panel lr-panel-open lr-mail-form' }, h('h3', {}, t.id ? _t('Edit template') : _t('New template')),
			h('div', { class: 'lr-formgrid' }, field(_t('Name'), name, 12)), text.el,
			h('p', { class: 'lr-small lr-muted' }, _t('{zahlung}, {überweisung}, {widerruf} and {kontakt} only work in the confirmation, {eltern} and {beitrag} only in messages.')),
			t.id ? h('p', { class: 'lr-small lr-muted' }, _t('Upcoming events that use this text unchanged as their confirmation get your changes automatically. Events with their own text keep it.')) : null,
			formActions(h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
				try {
					const saved = await api('/mail-templates' + (t.id ? '/' + t.id : ''), { method: t.id ? 'PUT' : 'POST', json: { name: name.value, ...text.get() } });
					const { updated = 0, incomplete = [] } = saved.events || {};
					toast(updated ? _t('Saved. Events with the new confirmation: {n}', { n: updated }) : _t('Saved'), false);
					reload(incomplete.length ? h('p', { class: 'lr-eventerror' }, _t('The new text needs information that is missing in these events: {names}. Until you add it there, families get the usual confirmation.', { names: incomplete.join(', ') })) : null);
				} catch (er) { toast(er.message); }
			} }, _t('Save')), h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => put(box) }, _t('Cancel')))));
		box.scrollIntoView({ block: 'start' });
		name.focus();
	};
	const remove = async (t) => {
		if (!confirm(_t('Delete template "{label}"?', { label: t.name }))) return;
		try { await api('/mail-templates/' + t.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); } catch (er) { toast(er.message); }
	};
	put(v, lrPageHeader({ kicker: settingsBack(), title: _t('Email templates'),
		lede: _t('Texts for messages and confirmations. You choose them in an event under "Messages".'),
		actions: [h('button', { class: 'lr-btn', type: 'button', onclick: () => edit({}) }, _t('New template'))] }),
	box,
	h('div', { class: 'lr-cardsgrid' }, ...data.own.map(t => itemCard({ title: t.name, onclick: () => edit(t), meta: t.subject,
		actions: [menuButton(_t('Actions'), [{ label: _t('Edit'), onclick: () => edit(t) }, { label: _t('Delete'), danger: true, onclick: () => remove(t) }])] })),
	...data.builtin.map(t => itemCard({ title: t.name, onclick: () => edit({ ...t, id: null }), meta: t.subject, trailing: h('span', { class: 'lr-badge missing' }, _t('Example')),
		actions: [h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => edit({ ...t, id: null }) }, _t('Use as a starting point'))] }))));
}

/* ---- Settings of the whole app ---- */

function settingsBack(href = '#/einstellungen', label = _t('Settings')) {
	return h('a', { class: 'lr-eventback', href }, '‹ ' + label);
}

/** Everything that applies to all events. What belongs to one event is in the event itself. */
async function viewSettings(v, ME) {
	const may = (...caps) => caps.every(c => ME.caps[c]);
	const items = [
		may('events.write') ? [_t('Event templates'), _t('Defaults for new events, with questions for the form and timelines.'), '#/einstellungen/vorlagen'] : null,
		may('settings.manage', 'events.write') ? [_t('Consent'), _t('Conditions of participation, privacy notice and photos, for every registration.'), '#/einstellungen/einverstaendnis'] : null,
		may('messages.send') ? [_t('Email templates'), _t('Texts for messages and confirmations.'), '#/einstellungen/e-mail-vorlagen'] : null,
		may('messages.send', 'events.write') ? [_t('Sender'), _t('Name, reply address and closing note of the emails.'), '#/einstellungen/absender'] : null,
		may('messages.send', 'events.write') ? [_t('Insurance'), _t('Text for the emails, the same for all events.'), '#/einstellungen/versicherung'] : null,
		may('settings.manage') ? [_t('Folders and photos'), _t('Folders in Files for each event, and photos from parents.'), '#/einstellungen/ordner'] : null,
		may('settings.manage', 'presale.verify') ? [_t('Partner associations'), _t('Associations whose members count as members, and when to check again.'), '#/einstellungen/partnerverbaende'] : null,
		may('settings.manage') ? [_t('Website diagnostics'), _t('What is waiting for the website, and whether it confirmed the last messages.'), '#/einstellungen/website-diagnose'] : null,
		window.OC?.isUserAdmin?.() ? [_t('Connection to the website'), _t('Address and secret for the website. Opens the Nextcloud administration.'), OC.generateUrl('/settings/admin/leiterrunde')] : null,
	].filter(Boolean);
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Events'), title: _t('Settings'), lede: _t('Applies to all events. The settings of a single event are in the event itself.') }),
		h('div', { class: 'lr-cardsgrid' }, ...items.map(([title, meta, href]) => itemCard({ title, meta, href }))));
}

async function viewMailSender(v, ME, { api }) {
	const data = await api('/mail-templates');
	const reload = () => viewMailSender(v, ME, { api });
	const sender = h('input', { type: 'text', maxlength: 100, value: data.sender_name, placeholder: data.default_sender_name });
	const replyTo = h('input', { type: 'email', value: data.reply_to, placeholder: _t('Whoever sends the message') });
	const footer = h('textarea', { rows: 4, maxlength: 2000, placeholder: data.default_footer });
	footer.value = data.footer;
	put(v, lrPageHeader({ kicker: settingsBack(), title: _t('Sender') }), h('div', { class: 'lr-form' }, h('div', { class: 'lr-formgrid' },
		field(_t('Name of the sender'), sender, 6, _t('Also used for {name}.', { name: '{absender}' })), field(_t('Replies go to'), replyTo, 6),
		field(_t('Note at the end of every email'), footer, 12, _t('For all emails to families, also those from the website. Leave empty to use the suggested text.'))),
	formActions(h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
		try { await api('/mail-sender', { method: 'PUT', json: { sender_name: sender.value, reply_to: replyTo.value, footer: footer.value } }); toast(_t('Saved'), false); reload(); } catch (er) { toast(er.message); }
	} }, _t('Save')))));
}

async function viewInsurance(v, ME, { api }) {
	const data = await api('/mail-templates');
	const text = h('textarea', { rows: 4, maxlength: 2000 });
	text.value = data.insurance;
	put(v, lrPageHeader({ kicker: settingsBack(), title: _t('Insurance') }), h('div', { class: 'lr-form' }, h('div', { class: 'lr-formgrid' },
		field(_t('Insurance for the participants'), text, 12, _t('Stands in every email that uses {name}. An event can have its own text. The website gets changes within 15 minutes.', { name: '{versicherung}' }))),
	formActions(h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
		try { await api('/mail-insurance', { method: 'PUT', json: { insurance: text.value } }); toast(_t('Saved'), false); } catch (er) { toast(er.message); }
	} }, _t('Save')))));
}

async function viewPartners(v, ME, { api }) {
	const data = await api('/memberships');
	const groupsTa = h('textarea', { rows: 6 }, (data.groups || []).join('\n'));
	const recheckIn = h('input', { type: 'number', min: 1, max: 120, value: data.recheck_months || 12 });
	put(v, lrPageHeader({ kicker: settingsBack(), title: _t('Partner associations') }), h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Partner associations (one per line)'), groupsTa, 8), field(_t('Re-check reminder (months)'), recheckIn, 4),
		formActions(h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
			try {
				await api('/settings', { method: 'PUT', json: { membership_groups: groupsTa.value, membership_recheck_months: recheckIn.value ? +recheckIn.value : 12 } });
				toast(_t('Saved'), false);
			} catch (er) { toast(er.message); }
		} }, _t('Save')))));
}

mountApp({
	appId: APP,
	title: _t('Events'),
	nav: NAV,
	routes: {
		'#/liste': viewListe,
		'#/archiv': window.LeiterrundeArchive.view,
		'#/neu': eventForm,
		'#/detail': viewDetail,
		'#/einstellungen': viewSettings,
		'#/offen': (v, ME, x) => window.LeiterrundeGaps.view(v, ME, { ...x, openEvent: (id, tab, section) => {
			Object.assign(detailView, { event: +id, tab, section });
			location.hash = '#/detail/' + id;
		} }),
		'#/einstellungen/vorlagen': viewTemplates,
		'#/einstellungen/vorlagen-abgleich': window.LeiterrundeTemplateChanges.view,
		'#/einstellungen/e-mail-vorlagen': viewMailTemplates,
		'#/einstellungen/einverstaendnis': window.LeiterrundeConsents.view,
		'#/einstellungen/absender': viewMailSender,
		'#/einstellungen/versicherung': viewInsurance,
		'#/einstellungen/partnerverbaende': viewPartners,
		'#/einstellungen/ordner': window.LeiterrundeFolders.view,
		'#/einstellungen/website-diagnose': window.LeiterrundeWebsiteQueue.view,
		// Addresses from before 0.0.24, for bookmarks and links in other apps.
		'#/templates': viewTemplates,
		'#/mail-templates': viewMailTemplates,
		'#/template-new': viewTemplateNew,
		'#/template': viewTemplate,
		'#/fieldset-new': viewFieldSetNew,
		'#/fieldset': viewFieldSet,
		'#/milestoneset-new': viewMilestoneSetNew,
		'#/milestoneset': viewMilestoneSet,
		'#/termine': viewTermine,
		'#/termin-neu': viewTerminNeu,
		'#/termin': viewTermin,
		'#/anmeldungen': viewAnmeldungen,
		'#/familien/mitgliedschaften': viewMitgliedschaften,
		'#/mitgliedschaften': viewMitgliedschaften,
		'#/familien': viewFamilien,
		'#/familie': viewFamilie,
	},
	defaultRoute: '#/liste',
});
