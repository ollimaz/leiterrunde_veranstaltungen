/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Day plan of an event: what happens when, and who takes care of it.
 */
const { h, put, toast, checkField, formActions, menuButton, lrLocale } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const MAX_DAYS = 60; // like ScheduleService::MAX_DAYS
const iso = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
const dayName = (day, weekday, month) => new Intl.DateTimeFormat(lrLocale(), { weekday, day: 'numeric', month }).format(new Date(day + 'T00:00:00'));
const timeText = (x) => (x.start_time ? x.start_time + (x.end_time ? '–' + x.end_time : '') : _t('All day'));

let ids = 0;
/** Label and control that belong together, also for screen readers. */
const labelled = (label, control, cols, help = null) => {
	control.id = 'lr-schedule-' + (++ids);
	return h('div', { class: 'lr-f col-' + cols }, h('label', { class: 'lr-flabel', for: control.id }, label), control,
		help ? h('p', { class: 'lr-small lr-muted' }, help) : null);
};
/** Several checkboxes under one heading. */
const choices = (label, boxes) => h('fieldset', { class: 'lr-f col-12 lr-schedule-choices' }, h('legend', { class: 'lr-flabel' }, label), h('div', {}, ...boxes));

function eventDays(e) {
	const days = [];
	const d = new Date(e.start_date + 'T00:00:00');
	for (const end = e.end_date || e.start_date; iso(d) <= end && days.length < MAX_DAYS; d.setDate(d.getDate() + 1)) days.push(iso(d));
	return days;
}

/* ---- Duties of the day ---- */

/** Like ScheduleService::DUTIES: whoever has one of them has the next one on the following day. */
const DUTIES = { leader: _t('Day leader'), kitchen: _t('Kitchen duty'), cleaning: _t('Cleaning duty'), kiosk: _t('Kiosk') };
const dutyKeys = (e) => Object.keys(DUTIES).filter(k => k !== 'kiosk' || e.kiosk_enabled);

/**
 * Fills the empty fields. The day leaders of the first days are the order, which
 * starts again at the end. On the first days, the last ones of the order have
 * the duties they would have if the event had begun earlier.
 * @param rows one array per day with a person or null for each duty, the day leader first
 */
export function fillDuties(rows) {
	const gap = rows.findIndex(r => r[0] === null);
	const order = (gap < 0 ? rows : rows.slice(0, gap)).map(r => r[0]);
	if (!order.length) return rows;
	const leader = (day) => (day >= 0 && rows[day][0]) || order[((day % order.length) + order.length) % order.length];
	return rows.map((r, day) => r.map((person, i) => person ?? leader(day - i)));
}

/** Form with one line per day and one column per duty. */
function dutyForm(e, inEvent, team, roster, { save, cancel, changed }) {
	const keys = dutyKeys(e);
	const now = new Map(roster.map(x => [x.date + x.duty, x.person_id]));
	const selects = inEvent.map(day => keys.map(k => {
		const s = h('select', {}, h('option', { value: '' }, '–'), ...[...team].map(([id, name]) => h('option', { value: id }, name)));
		s.value = String(now.get(day + k) ?? '');
		return s;
	}));
	// The new day leader also gets the duties of the following days.
	selects.forEach((row, day) => row[0].addEventListener('change', () => {
		for (let i = 1; i < keys.length && day + i < selects.length; i++) selects[day + i][i].value = row[0].value;
	}));
	const fill = () => {
		const rows = selects.map(row => row.map(s => (s.value ? +s.value : null)));
		if (rows[0][0] === null) { toast(_t('Choose the day leader of the first day first')); selects[0][0].focus(); return; }
		fillDuties(rows).forEach((row, day) => row.forEach((person, i) => { selects[day][i].value = String(person); }));
		changed();
	};
	const submit = h('button', { class: 'lr-btn', type: 'submit' }, _t('Save'));
	return h('form', { class: 'lr-form lr-schedule-duties', oninput: changed, onsubmit: async (ev) => {
		ev.preventDefault();
		submit.disabled = true;
		const duties = selects.flatMap((row, day) => row.map((s, i) => (s.value ? { date: inEvent[day], duty: keys[i], person_id: +s.value } : null))).filter(Boolean);
		try { await save(duties); } catch (er) { toast(er.message); submit.disabled = false; }
	} },
	h('p', {}, _t('Choose the day leaders in their order. On the following days, each of them moves on to the next duty. "Fill in the rest" repeats the order until the last day.')),
	...selects.map((row, day) => h('fieldset', { class: 'lr-schedule-dutyrow' }, h('legend', {}, dayName(inEvent[day], 'short', 'numeric')),
		h('div', {}, ...row.map((s, i) => h('label', {}, h('span', {}, DUTIES[keys[i]]), s))))),
	formActions(submit, h('button', { class: 'lr-btn secondary', type: 'button', onclick: fill }, _t('Fill in the rest')),
		h('button', { class: 'lr-btn quiet', type: 'button', onclick: cancel }, _t('Cancel'))));
}

/* ---- Normal day in an event template ---- */

const TEMPLATE_DAYS = { all: _t('Every day'), not_first: _t('Not on the first day'), not_last: _t('Not on the last day'), middle: _t('Not on the first and last day') };
const EXAMPLE = [
	{ title: _t('Wake up'), start_time: '08:00', days: 'not_first' },
	{ title: _t('Breakfast'), start_time: '08:30', duty: 'kitchen', days: 'not_first' },
	{ title: _t('Lunch'), start_time: '12:30', duty: 'kitchen', days: 'all' },
	{ title: _t('Dinner'), start_time: '18:30', duty: 'kitchen', days: 'not_last' },
];
const options = (list, value) => { const s = h('select', {}, ...list.map(([k, label]) => h('option', { value: k }, label))); s.value = value || list[0][0]; return s; };

function planEditor(initial = []) {
	const rows = h('div', { class: 'lr-template-ms-rows' });
	const add = (x = {}) => {
		const title = h('input', { type: 'text', maxlength: 200 }), location = h('input', { type: 'text', maxlength: 200 });
		title.value = x.title || ''; location.value = x.location || '';
		const from = h('input', { type: 'time', value: x.start_time }), to = h('input', { type: 'time', value: x.end_time });
		const duty = options([['', _t('Nobody')], ...Object.entries(DUTIES)], x.duty), when = options(Object.entries(TEMPLATE_DAYS), x.days);
		const cell = (label, control) => h('label', {}, h('span', {}, label), control);
		const row = h('div', { class: 'lr-template-ms lr-template-plan' }, cell(_t('Title'), title), cell(_t('From'), from), cell(_t('To'), to), cell(_t('Location'), location),
			cell(_t('Who takes care of it'), duty), cell(_t('Days'), when), h('button', { class: 'lr-btn quiet lr-template-ms-remove', type: 'button', onclick: () => row.remove() }, _t('Remove')));
		row._collect = () => (!title.value.trim() && !from.value ? null : { ...x, title: title.value, start_time: from.value || null, end_time: to.value || null, location: location.value || null, duty: duty.value || null, days: when.value });
		rows.append(row);
	};
	initial.forEach(add);
	const example = initial.length ? null : h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => { EXAMPLE.forEach(add); example.remove(); } }, _t('Insert example'));
	return {
		el: h('div', { class: 'lr-f col-12' }, h('h3', { class: 'lr-subhead' }, _t('Normal day')),
			h('p', { class: 'lr-small lr-muted' }, _t('New events from this template get these entries in the day plan on every day. You can change single days there.')),
			rows, h('div', { class: 'lr-form-actions' }, h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => add() }, _t('Add entry')), example)),
		collect: () => [...rows.children].map(r => r._collect()).filter(Boolean),
	};
}

/** The chosen day survives a visit to another tab. */
const view = { event: null, day: null };

async function tab(c, ctx) {
	const { e, api, canWrite } = ctx;
	const url = '/events/' + e.id + '/schedule';
	const [rows, roster, team, templates] = await Promise.all([
		api(url), api('/events/' + e.id + '/duties'), canWrite ? api('/events/' + e.id + '/team') : [], canWrite ? api('/events/templates').catch(() => []) : [],
	]);
	const members = new Map(team.filter(m => m.person_name).map(m => [m.person_id, m.person_name]));
	const plans = templates.filter(x => (x.day_plan || []).length);
	const inEvent = eventDays(e);
	const days = [...new Set([...inEvent, ...rows.map(x => x.date), ...roster.map(x => x.date)])].sort();
	if (view.event !== +e.id || !days.includes(view.day)) {
		const today = iso(new Date());
		Object.assign(view, { event: +e.id, day: days.includes(today) ? today : days[0] });
	}
	const reload = () => tab(c, ctx).catch(er => toast(er.message));
	const form = h('div', {}), list = h('div', {}), picker = h('div', { class: 'lr-chips lr-schedule-days', role: 'group', 'aria-label': _t('Day') });

	const remove = async (item) => {
		if (!confirm(_t('Delete "{title}" from the day plan?', { title: item.title }))) return;
		try { await api(url + '/' + item.id, { method: 'DELETE' }); toast(_t('Deleted'), false); reload(); }
		catch (er) { toast(er.message); }
	};
	const others = (item) => { // whoever has the duty is already named with it
		const onDuty = item.duty && roster.find(x => x.date === item.date && x.duty === item.duty);
		return [item.group_name, ...item.responsible.filter(p => p.person_id !== onDuty?.person_id).map(p => p.person_name)].filter(Boolean);
	};
	const dutyLine = (item) => {
		const onDuty = roster.find(x => x.date === item.date && x.duty === item.duty);
		return h('div', { class: 'lr-small' }, h('span', { class: 'lr-muted' }, item.duty_name + ': '), onDuty ? onDuty.person_name : _t('nobody yet'));
	};
	const entry = (item) => h('li', {},
		h('div', { class: 'lr-schedule-time' }, timeText(item)),
		h('div', { class: 'lr-schedule-body' },
			h('strong', {}, item.title),
			item.location ? h('div', { class: 'lr-small lr-muted' }, item.location) : null,
			item.description ? h('p', {}, item.description) : null,
			item.duty ? dutyLine(item) : null,
			others(item).length ? h('div', { class: 'lr-small' }, h('span', { class: 'lr-muted' }, _t('Responsible:') + ' '), others(item).join(', ')) : null),
		canWrite ? menuButton('', [
			{ label: _t('Edit'), onclick: () => edit(item) },
			{ label: _t('Delete'), danger: true, onclick: () => remove(item) },
		]) : null);

	const draw = () => {
		put(picker, ...days.map(day => h('button', {
			class: 'lr-chip' + (day === view.day ? ' active' : ''), type: 'button', 'aria-pressed': String(day === view.day),
			onclick: () => { if (closeForm()) { view.day = day; draw(); } },
		}, dayName(day, 'short', 'numeric'))));
		const items = rows.filter(x => x.date === view.day), duties = roster.filter(x => x.date === view.day);
		put(list,
			h('h3', {}, dayName(view.day, 'long', 'long')),
			inEvent.includes(view.day) ? null : h('p', { class: 'lr-schedule-outside' }, _t('This day is no longer part of the event. Move or delete its entries.')),
			duties.length ? h('dl', { class: 'lr-schedule-roster' }, ...duties.map(x => h('div', {}, h('dt', {}, x.duty_name), h('dd', {}, x.person_name)))) : null,
			items.length ? h('ul', { class: 'lr-schedule' }, ...items.map(entry)) : h('p', { class: 'lr-muted' }, _t('Nothing planned for this day yet.')));
		list.querySelectorAll('.lr-menuwrap > button').forEach(b => b.setAttribute('aria-label', _t('Actions')));
	};

	/* The form takes the place of the button. */
	let dirty = false;
	const mayDiscard = () => !dirty || confirm(_t('Discard the changes you have not saved?'));
	ctx.mayLeave = mayDiscard;
	const closeForm = () => {
		if (!mayDiscard()) return false;
		dirty = false;
		const action = (label, onclick) => h('button', { class: 'lr-btn secondary', type: 'button', onclick }, label);
		put(form, canWrite ? h('div', { class: 'lr-schedule-actions' }, action(_t('Add entry'), () => edit(null)),
			members.size ? action(_t('Assign duties'), editDuties) : null, plans.length ? action(_t('Fill in the normal day'), fillDays) : null) : null);
		return true;
	};
	const editDuties = () => {
		put(form, dutyForm(e, inEvent, members, roster, { changed: () => { dirty = true; }, cancel: closeForm,
			save: async (duties) => { await api('/events/' + e.id + '/duties', { method: 'PUT', json: { duties } }); toast(_t('Saved'), false); reload(); } }));
	};
	const fillDays = () => {
		const template = options(plans.map(x => [x.id, x.label]), plans.some(x => x.id === e.event_type) ? e.event_type : plans[0].id);
		const boxes = inEvent.map(day => { const input = h('input', { type: 'checkbox', value: day, checked: !rows.some(x => x.date === day) }); return { input, el: checkField(dayName(day, 'short', 'numeric'), input) }; });
		const go = h('button', { class: 'lr-btn', type: 'submit' }, _t('Fill in'));
		put(form, h('form', { class: 'lr-form lr-formgrid lr-schedule-form', onsubmit: async (ev) => {
			ev.preventDefault();
			const dates = boxes.filter(b => b.input.checked).map(b => b.input.value);
			if (!dates.length) { toast(_t('Choose at least one day')); return; }
			go.disabled = true;
			try {
				const { created } = await api(url + '/from-template', { method: 'POST', json: { template: template.value, dates } });
				toast(_n('%n entry added', '%n entries added', created), false); reload();
			} catch (er) { toast(er.message); go.disabled = false; }
		} }, labelled(_t('Template'), template, 6, _t('Entries that are already there stay and do not come twice.')), choices(_t('Days'), boxes.map(b => b.el)),
		formActions(go, h('button', { class: 'lr-btn secondary', type: 'button', onclick: closeForm }, _t('Cancel')))));
	};
	function edit(item) {
		if (!mayDiscard()) return;
		dirty = false;
		const x = item || { title: '', person_ids: [] };
		const text = (value, max = 200) => { const i = h('input', { type: 'text', maxlength: max, autocomplete: 'off' }); i.value = value || ''; return i; };
		const time = (value) => h('input', { type: 'time', value });
		const box = (label, value, checked) => { const input = h('input', { type: 'checkbox', value, checked }); return { input, el: checkField(label, input) }; };
		const title = text(x.title), from = time(x.start_time), to = time(x.end_time), location = text(x.location), group = text(x.group_name);
		const description = h('textarea', { rows: 2, maxlength: 2000 }, x.description || '');
		title.required = true;
		// A new entry can be for several days at once, like a duty that comes back every day.
		const dayBoxes = item ? [] : inEvent.map(day => box(dayName(day, 'short', 'numeric'), day, day === view.day));
		const daySelect = item ? h('select', {}, ...days.filter(day => inEvent.includes(day) || day === item.date).map(day => h('option', { value: day, selected: day === item.date }, dayName(day, 'long', 'long')))) : null;
		const duty = options([['', _t('None')], ...Object.entries(DUTIES).filter(([k]) => k === x.duty || dutyKeys(e).includes(k))], x.duty);
		const twins = item ? rows.filter(o => o.date !== item.date && o.title === item.title && o.start_time === item.start_time && o.end_time === item.end_time).length : 0;
		const same = h('input', { type: 'checkbox' });
		const chosen = new Set(x.person_ids);
		const people = [...members].map(([id, name]) => box(name, id, chosen.has(id)));
		const picked = (boxes) => boxes.filter(b => b.input.checked).map(b => b.input.value);
		const all = h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => { dayBoxes.forEach(b => { b.input.checked = true; }); dirty = true; } }, _t('Every day'));
		const save = h('button', { class: 'lr-btn', type: 'submit' }, _t('Save'));
		put(form, h('form', { class: 'lr-form lr-formgrid lr-schedule-form', oninput: () => { dirty = true; }, onsubmit: async (ev) => {
			ev.preventDefault();
			const json = {
				title: title.value, start_time: from.value || null, end_time: to.value || null, location: location.value || null,
				description: description.value || null, group_name: group.value || null, duty: duty.value || null, person_ids: picked(people).map(Number),
			};
			const dates = item ? [daySelect.value] : picked(dayBoxes);
			if (!dates.length) { toast(_t('Choose at least one day')); return; }
			save.disabled = true;
			try {
				if (item) await api(url + '/' + item.id, { method: 'PUT', json: { ...json, date: dates[0], same_days: same.checked } });
				else await api(url, { method: 'POST', json: { ...json, dates } });
				toast(item || dates.length === 1 ? _t('Saved') : _n('Saved for %n day', 'Saved for %n days', dates.length), false);
				if (!dates.includes(view.day)) view.day = dates[0];
				reload();
			} catch (er) { toast(er.message); save.disabled = false; }
		} },
		labelled(_t('Title'), title, 6), labelled(_t('From'), from, 3), labelled(_t('To'), to, 3),
		item ? labelled(_t('Day'), daySelect, 6) : (inEvent.length > 1 ? choices(_t('Days'), [...dayBoxes.map(b => b.el), all]) : null),
		labelled(_t('Location'), location, 6), labelled(_t('Duty'), duty, 6, _t('Shows who has this duty on the day.')), labelled(_t('Responsible group'), group, 6, _t('For example "Tent 3" for kitchen duty.')),
		people.length ? choices(_t('Responsible from the team'), people.map(b => b.el))
			: h('p', { class: 'lr-f col-12 lr-small lr-muted' }, _t('Add people to the team in the overview to make them responsible here.')),
		labelled(_t('Notes'), description, 12),
		twins ? h('div', { class: 'lr-f col-12' }, checkField(_n('Also change it on %n other day where it is the same', 'Also change it on %n other days where it is the same', twins), same)) : null,
		formActions(save, h('button', { class: 'lr-btn secondary', type: 'button', onclick: closeForm }, _t('Cancel')))));
		title.focus();
		form.scrollIntoView({ block: 'nearest' });
	}

	closeForm();
	draw();
	put(c, days.length > 1 ? picker : null, form, list);
}

window.LeiterrundeSchedule = { tab, planEditor };
