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

/** The chosen day survives a visit to another tab. */
const view = { event: null, day: null };

async function tab(c, ctx) {
	const { e, api, canWrite } = ctx;
	const url = '/events/' + e.id + '/schedule';
	const [rows, team] = await Promise.all([api(url), canWrite ? api('/events/' + e.id + '/team') : []]);
	const inEvent = eventDays(e);
	const days = [...new Set([...inEvent, ...rows.map(x => x.date)])].sort();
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
	const entry = (item) => h('li', {},
		h('div', { class: 'lr-schedule-time' }, timeText(item)),
		h('div', { class: 'lr-schedule-body' },
			h('strong', {}, item.title),
			item.location ? h('div', { class: 'lr-small lr-muted' }, item.location) : null,
			item.description ? h('p', {}, item.description) : null,
			item.group_name || item.responsible.length ? h('div', { class: 'lr-small' }, h('span', { class: 'lr-muted' }, _t('Responsible:') + ' '),
				[item.group_name, ...item.responsible.map(p => p.person_name)].filter(Boolean).join(', ')) : null),
		canWrite ? menuButton('', [
			{ label: _t('Edit'), onclick: () => edit(item) },
			{ label: _t('Delete'), danger: true, onclick: () => remove(item) },
		]) : null);

	const draw = () => {
		put(picker, ...days.map(day => h('button', {
			class: 'lr-chip' + (day === view.day ? ' active' : ''), type: 'button', 'aria-pressed': String(day === view.day),
			onclick: () => { if (closeForm()) { view.day = day; draw(); } },
		}, dayName(day, 'short', 'numeric'))));
		const items = rows.filter(x => x.date === view.day);
		put(list,
			h('h3', {}, dayName(view.day, 'long', 'long')),
			inEvent.includes(view.day) ? null : h('p', { class: 'lr-schedule-outside' }, _t('This day is no longer part of the event. Move or delete its entries.')),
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
		put(form, canWrite ? h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => edit(null) }, _t('Add entry')) : null);
		return true;
	};
	function edit(item) {
		if (!mayDiscard()) return;
		dirty = false;
		const x = item || { title: '', responsible: [] };
		const text = (value, max = 200) => { const i = h('input', { type: 'text', maxlength: max, autocomplete: 'off' }); i.value = value || ''; return i; };
		const time = (value) => h('input', { type: 'time', value });
		const box = (label, value, checked) => { const input = h('input', { type: 'checkbox', value, checked }); return { input, el: checkField(label, input) }; };
		const title = text(x.title), from = time(x.start_time), to = time(x.end_time), location = text(x.location), group = text(x.group_name);
		const description = h('textarea', { rows: 2, maxlength: 2000 }, x.description || '');
		title.required = true;
		// A new entry can be for several days at once, like a duty that comes back every day.
		const dayBoxes = item ? [] : inEvent.map(day => box(dayName(day, 'short', 'numeric'), day, day === view.day));
		const daySelect = item ? h('select', {}, ...days.filter(day => inEvent.includes(day) || day === item.date).map(day => h('option', { value: day, selected: day === item.date }, dayName(day, 'long', 'long')))) : null;
		const members = new Map(team.filter(m => m.person_name).map(m => [m.person_id, m.person_name]));
		const chosen = new Set(x.responsible.map(p => p.person_id));
		const people = [...members].map(([id, name]) => box(name, id, chosen.has(id)));
		const picked = (boxes) => boxes.filter(b => b.input.checked).map(b => b.input.value);
		const all = h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => { dayBoxes.forEach(b => { b.input.checked = true; }); dirty = true; } }, _t('Every day'));
		const save = h('button', { class: 'lr-btn', type: 'submit' }, _t('Save'));
		put(form, h('form', { class: 'lr-form lr-formgrid lr-schedule-form', oninput: () => { dirty = true; }, onsubmit: async (ev) => {
			ev.preventDefault();
			const json = {
				title: title.value, start_time: from.value || null, end_time: to.value || null, location: location.value || null,
				description: description.value || null, group_name: group.value || null, person_ids: picked(people).map(Number),
			};
			const dates = item ? [daySelect.value] : picked(dayBoxes);
			if (!dates.length) { toast(_t('Choose at least one day')); return; }
			save.disabled = true;
			try {
				if (item) await api(url + '/' + item.id, { method: 'PUT', json: { ...json, date: dates[0] } });
				else await api(url, { method: 'POST', json: { ...json, dates } });
				toast(item || dates.length === 1 ? _t('Saved') : _n('Saved for %n day', 'Saved for %n days', dates.length), false);
				if (!dates.includes(view.day)) view.day = dates[0];
				reload();
			} catch (er) { toast(er.message); save.disabled = false; }
		} },
		labelled(_t('Title'), title, 6), labelled(_t('From'), from, 3), labelled(_t('To'), to, 3),
		item ? labelled(_t('Day'), daySelect, 6) : (inEvent.length > 1 ? choices(_t('Days'), [...dayBoxes.map(b => b.el), all]) : null),
		labelled(_t('Location'), location, 6), labelled(_t('Responsible group'), group, 6, _t('For example "Tent 3" for kitchen duty.')),
		people.length ? choices(_t('Responsible from the team'), people.map(b => b.el))
			: h('p', { class: 'lr-f col-12 lr-small lr-muted' }, _t('Add people to the team in the overview to make them responsible here.')),
		labelled(_t('Notes'), description, 12),
		formActions(save, h('button', { class: 'lr-btn secondary', type: 'button', onclick: closeForm }, _t('Cancel')))));
		title.focus();
		form.scrollIntoView({ block: 'nearest' });
	}

	closeForm();
	draw();
	put(c, days.length > 1 ? picker : null, form, list);
}

window.LeiterrundeSchedule = { tab };
