/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Existing events take over what their template got later.
 */
const { h, put, toast, field, formActions, formatDate, formatMoney, emptyState, lrPageHeader } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const NO_TEMPLATE = 'custom';
const VISIBILITY = { list: _t('Show everywhere'), tag: _t('Only in lists with a tag'), off: _t('Do not show') };
const text = (value) => String(value);
const list = (value) => value.join(', ');

/** Label of each change, and how its value reads. */
const KINDS = {
	audience: [_t('Audience'), (v) => _t(v)],
	capacity: [_t('Capacity'), text],
	fee: [_t('Fee (EUR)'), (v) => formatMoney(v)],
	bank_account_id: [_t('Bank account for the fee'), (v, names) => names[v] || _t('Bank account {id}', { id: v })],
	contact_email: [_t('Email address'), text],
	reg_deadline: [_t('Registration deadline'), (v) => formatDate(v)],
	web_tags: [_t('Tags'), list],
	web_visibility: [_t('Visibility'), (v) => VISIBILITY[v]],
	reg_fields: [_t('New registration fields'), list],
	reg_fields_changed: [_t('Changed registration fields'), list],
	mail_confirmation: [_t('Confirmation email'), text],
	milestones: [_t('Timeline'), list],
	day_plan: [_t('Day plan'), (v) => _n('%n entry', '%n entries', v)],
};
const REPLACES = { reg_fields_changed: _t('Replaces the wording, type and choices of these fields in the event.'), mail_confirmation: _t('Replaces the event\'s own text.') };

let accounts = null;
const accountNames = (api) => (accounts ??= api('/bank-accounts').then(r => Object.fromEntries(r.accounts.map(a => [a.id, a.name]))).catch(() => ({})));

/** Checkboxes for what an event can take over. Only what is missing is chosen at first. */
function changeList({ event, template, changes }, api, names, applied) {
	const row = (c) => {
		const [label, show] = KINDS[c.key];
		const box = h('input', { type: 'checkbox', value: c.key, ...(c.missing ? { checked: true } : {}) });
		const hint = c.missing ? null
			: REPLACES[c.key] || (c.key === 'day_plan' ? _t('The event already has a day plan. Its entries stay.') : _t('Now in the event: {value}', { value: show(c.current, names) }));
		return h('label', { class: 'lr-choice' }, box, h('span', {}, h('strong', {}, label + ': '), show(c.new, names), hint ? h('span', { class: 'lr-small lr-muted' }, hint) : null));
	};
	const group = (title, items) => (items.length ? h('section', { class: 'lr-settings-group' }, h('h4', {}, title), h('div', { class: 'lr-choices' }, ...items.map(row))) : null);
	const el = h('div', { class: 'lr-settings lr-changes' },
		group(_t('Missing in the event'), changes.filter(c => c.missing)),
		group(_t('Different in the event'), changes.filter(c => !c.missing)));
	const button = h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
		button.disabled = true;
		try {
			const r = await api('/events/' + event.id + '/template-changes', { method: 'POST', json: { template, keys: chosen() } });
			if (r.sync_result && !r.sync_result.ok) toast(_t('Saved, sync error: ') + r.sync_result.error);
			else toast(_t('Saved'), false);
			applied(r);
		} catch (er) { toast(er.message); button.disabled = false; }
	} }, _t('Take over selected'));
	const chosen = () => [...el.querySelectorAll('input:checked')].map(i => i.value);
	const update = () => { button.disabled = !chosen().length; };
	el.addEventListener('change', update);
	// Nothing here is saved together with a form around it.
	el.addEventListener('input', (ev) => ev.stopPropagation());
	update();
	el.append(formActions(button));
	return el;
}

/** Section in the settings of an event. */
async function section(c, ctx) {
	const { e, api, onSaved } = ctx;
	const [templates, names] = await Promise.all([api('/events/templates'), accountNames(api)]);
	const select = h('select', {}, h('option', { value: NO_TEMPLATE }, _t('No template')),
		...templates.filter(t => t.id !== NO_TEMPLATE).map(t => h('option', { value: t.id }, t.label)));
	select.value = templates.some(t => t.id === e.event_type) ? e.event_type : NO_TEMPLATE;
	const body = h('div', {});
	const draw = (row) => put(body, row.changes.length ? changeList(row, api, names, (r) => { Object.assign(e, r.event); onSaved(); draw(r); })
		: h('p', { class: 'lr-muted' }, row.template === NO_TEMPLATE ? _t('Choose the template that fits this event.') : _t('The event has everything from this template.')));
	const load = async () => {
		const template = select.value;
		const row = await api('/events/' + e.id + '/template-changes?template=' + encodeURIComponent(template));
		if (select.value === template) draw(row);
	};
	select.addEventListener('input', (ev) => ev.stopPropagation());
	select.addEventListener('change', () => load().catch(er => toast(er.message)));
	put(c, h('p', { class: 'lr-small lr-muted' }, _t('If a template gets something new, existing events do not change by themselves. Here you choose what this event takes over.')),
		h('div', { class: 'lr-formgrid' }, field(_t('Template'), select, 6)), body);
	await load();
}

/** All events that are not over and differ from their template. */
async function view(v, ME, { api }) {
	const [rows, templates, names] = await Promise.all([api('/template-changes'), api('/events/templates'), accountNames(api)]);
	const card = (row) => {
		const el = h('section', { class: 'lr-eventcard' });
		const draw = (r) => put(el, h('h2', {}, h('a', { href: '#/detail/' + r.event.id }, r.event.title)),
			h('p', { class: 'lr-small lr-muted' }, [formatDate(r.event.start_date), r.template === NO_TEMPLATE ? _t('No template') : templates.find(t => t.id === r.template)?.label].filter(Boolean).join(' · ')),
			r.changes.length ? changeList(r, api, names, draw) : h('p', { class: 'lr-muted' }, _t('The event has everything from this template.')));
		draw(row);
		return el;
	};
	put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/einstellungen/vorlagen' }, '‹ ' + _t('Templates')), title: _t('Update existing events'),
		lede: _t('These events differ from their template. What is missing is already selected, everything else stays unless you choose it.') }),
	...(rows.length ? rows.map(card) : [emptyState(_t('All events are up to date with their templates.'))]));
}

/** Hint above the templates. */
async function notice(api) {
	const n = (await api('/template-changes')).filter(r => r.changes.some(c => c.missing)).length;
	return n ? h('div', { class: 'lr-regstate' }, h('div', { class: 'lr-regstate-text' }, h('div', {}, h('strong', {}, _n('%n existing event lacks something from its template.', '%n existing events lack something from their template.', n)))),
		h('div', { class: 'lr-regstate-actions' }, h('a', { class: 'lr-btn', href: '#/einstellungen/vorlagen-abgleich' }, _t('View')))) : null;
}

window.LeiterrundeTemplateChanges = { section, view, notice };
