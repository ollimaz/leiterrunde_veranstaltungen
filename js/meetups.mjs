/* SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Regular meetups for families: no registration, only when and where.
 *   #/treffs                list
 *   #/treff/{id}, #/treff-neu    form
 */
const { h, put, toast, field, formActions, checkField, lrPageHeader, emptyState, lrLocale } = window.LeiterrundeUI;
const { t: _t } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const dayText = (day) => new Date(day + 'T00:00:00Z').toLocaleDateString(lrLocale(), { timeZone: 'UTC', day: 'numeric', month: 'short' });

function ageText(m) {
	if (m.age_min === null && m.age_max === null) return null;
	if (m.age_max === null) return _t('from {min} years', { min: m.age_min });
	if (m.age_min === null) return _t('up to {max} years', { max: m.age_max });
	return _t('{min} to {max} years', { min: m.age_min, max: m.age_max });
}

/** What keeps the website from showing the list as it is here. */
const PROBLEMS = {
	old: _t('The plugin on the website is too old for the meetups. Update it to 3.24.0, then they appear by themselves.'),
	error: _t('The website could not be reached. Nextcloud tries again by itself.'),
	off: _t('No website is connected yet, see Settings.'),
};
const problem = (data) => (data.meetups.some(m => m.on_website) && PROBLEMS[data.website] ? h('p', { class: 'lr-eventerror', role: 'status' }, PROBLEMS[data.website]) : null);

async function view(v, ME, { api }) {
	const data = await api('/meetups');
	const canWrite = ME.caps['events.write'], day = today();
	const { repeatText, timeText } = window.LeiterrundeCalendar;
	const card = (m) => {
		const over = m.repeat_until && m.repeat_until < day;
		return h('section', { class: 'lr-eventcard' },
			h('h2', {}, canWrite ? h('a', { href: '#/treff/' + m.id }, m.title) : m.title, ' ',
				over ? h('span', { class: 'lr-badge missing' }, _t('Ended')) : h('span', { class: 'lr-badge ' + (m.on_website ? 'ok' : 'missing') }, m.on_website ? _t('On the website') : _t('Not on the website'))),
			h('p', {}, repeatText(m.freq, m.start_date) + (m.start_time ? ', ' + timeText(m) : '')),
			h('p', { class: 'lr-small lr-muted' }, [m.location, ageText(m), m.contact].filter(Boolean).join(' · ')),
			over ? null : h('p', { class: 'lr-small' }, m.next.length ? _t('Next dates: {dates}', { dates: m.next.map(dayText).join(', ') }) : _t('No more dates.')));
	};
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Events'), title: _t('Regular meetups'),
		lede: _t('What takes place again and again and needs no registration, for example a weekly group. Families see the next dates on the website.'),
		actions: canWrite ? [h('button', { class: 'lr-btn', type: 'button', onclick: () => { location.hash = '#/treff-neu'; } }, _t('New meetup'))] : [] }),
	problem(data),
	data.meetups.length ? h('div', { class: 'lr-eventcards' }, ...data.meetups.map(card)) : emptyState(_t('No meetups yet.')));
}

async function viewOne(v, ME, { api }) {
	const id = +location.hash.split('/')[2] || null;
	const m = id ? (await api('/meetups')).meetups.find(x => x.id === id) : { title: '', start_date: today(), freq: 'weekly', breaks: [], on_website: 1, age_min: null, age_max: null };
	if (!m || !ME.caps['events.write']) { location.hash = '#/treffs'; return; }
	const { repeats, repeatText } = window.LeiterrundeCalendar;
	const input = (type, value, attrs = {}) => h('input', { type, value: value ?? '', ...attrs });
	const title = input('text', m.title, { maxlength: 200 }), day = input('date', m.start_date), from = input('time', m.start_time), to = input('time', m.end_time);
	const until = input('date', m.repeat_until), contact = input('text', m.contact, { maxlength: 200 });
	const ageMin = input('number', m.age_min, { min: 0, max: 99 }), ageMax = input('number', m.age_max, { min: 0, max: 99 });
	const text = h('textarea', { rows: 4, maxlength: 5000 });
	text.value = m.description || '';
	const web = input('checkbox', null, m.on_website ? { checked: true } : {});
	const place = window.LeiterrundeLocations.picker(api, m);
	const freq = h('select', {});
	const drawFreq = () => {
		const now = freq.value || m.freq;
		freq.replaceChildren(...repeats(day.value || today()).filter(f => f !== 'once').map(f => h('option', { value: f, selected: f === now }, repeatText(f, day.value || today()))));
	};
	day.addEventListener('change', drawFreq);
	drawFreq();

	const rows = h('div', {});
	const addBreak = (b = {}, focus = false) => {
		const row = h('div', { class: 'lr-breakrow' }, input('date', b.from, { 'aria-label': _t('First day without') }), h('span', { 'aria-hidden': 'true' }, '–'), input('date', b.to === b.from ? '' : b.to, { 'aria-label': _t('Last day without') }),
			input('text', b.note, { maxlength: 100, placeholder: _t('For example holidays'), 'aria-label': _t('Reason') }),
			h('button', { class: 'lr-btn quiet', type: 'button', 'aria-label': _t('Remove'), onclick: () => row.remove() }, '×'));
		rows.append(row);
		if (focus) row.querySelector('input').focus();
	};
	m.breaks.forEach(b => addBreak(b));

	const done = (message) => {
		toast(message, false);
		location.hash = '#/treffs';
	};
	const save = h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
		save.disabled = true;
		try {
			const json = { title: title.value, description: text.value, start_date: day.value, repeat_until: until.value, freq: freq.value, start_time: from.value, end_time: to.value,
				age_min: ageMin.value, age_max: ageMax.value, contact: contact.value, on_website: web.checked, ...place.value(),
				breaks: [...rows.children].map(r => { const [a, b, note] = [...r.querySelectorAll('input')].map(i => i.value); return { from: a, to: b, note }; }) };
			await api('/meetups' + (id ? '/' + id : ''), { method: id ? 'PUT' : 'POST', json }); done(_t('Saved'));
		} catch (er) { toast(er.message); save.disabled = false; }
	} }, _t('Save'));
	const del = async () => {
		if (!confirm(_t('Delete “{name}”?', { name: m.title }))) return;
		try { await api('/meetups/' + id, { method: 'DELETE' }); done(_t('Deleted')); } catch (er) { toast(er.message); }
	};
	put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/treffs' }, '‹ ' + _t('Regular meetups')), title: id ? m.title : _t('New meetup'),
		actions: id ? [h('button', { class: 'lr-btn quiet', type: 'button', onclick: del }, _t('Delete'))] : [] }),
	h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Title'), title, 12),
		field(_t('First day'), day, 4), field(_t('From'), from, 4), field(_t('To'), to, 4),
		field(_t('Repetition'), freq, 6), field(_t('Last day (optional)'), until, 6),
		h('div', { class: 'lr-f col-12' }, h('label', { class: 'lr-flabel' }, _t('Does not take place')), rows,
			h('div', {}, h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => addBreak({}, true) }, _t('Add a break'))),
			h('p', { class: 'lr-small lr-muted' }, _t('For example in the holidays. For a single day, leave the second field empty. The website shows the break with its reason.'))),
		field(_t('Location'), place.el, 12),
		field(_t('Age from'), ageMin, 3), field(_t('Age to'), ageMax, 3),
		field(_t('Questions to (optional)'), contact, 6, _t('Name, phone or email address. Everybody can read it on the website.')),
		field(_t('Description'), text, 12),
		h('div', { class: 'lr-f col-12' }, checkField(_t('Show on the website'), web)),
		formActions(save, h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => { location.hash = '#/treffs'; } }, _t('Cancel')))));
	if (!id) title.focus();
}

window.LeiterrundeMeetups = { view, viewOne };
