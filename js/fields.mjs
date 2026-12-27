/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Editor for the registration fields of events, templates, field sets and the
 * default. They are still stored as JSON, but nobody has to write it.
 */
const { h, put, toast, checkField, menuButton, icon } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

// The website and the templates accept no more than this.
const MAX_FIELDS = 50, MAX_OPTIONS = 50, MAX_TEXT = 200, MAX_KEY = 50;
const TYPES = { text: _t('Text'), select: _t('Selection'), date: _t('Date'), number: _t('Number'), email: _t('Email') };

/** Stored fields, as JSON or already decoded, as a list. */
export function parseFields(value) {
	try {
		const list = typeof value === 'string' ? JSON.parse(value || '[]') : value;
		return Object.values(list || {}).filter(f => f && typeof f === 'object');
	} catch { return []; }
}

/** Name under which the answers are stored, made from the label and different from all `used` ones. */
export function fieldKey(label, used) {
	const plain = label.toLowerCase().replace(/[äöüß]/g, c => ({ ä: 'ae', ö: 'oe', ü: 'ue', ß: 'ss' }[c])).normalize('NFD').replace(/[\u0300-\u036f]/g, '');
	let base = plain.replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
	if (!/^[a-z]/.test(base)) base = ('field_' + base).replace(/_$/, '');
	base = base.slice(0, MAX_KEY - 4).replace(/_$/, '');
	let key = base;
	for (let i = 2; used.has(key); i++) key = base + '_' + i;
	return key;
}

/**
 * Checks the fields and brings them into the form that is stored. A stored key
 * never changes, because the answers of earlier registrations hang on it.
 * @param fields fields with `options` as a list; new ones have no key yet
 * @param reserved keys of the shared fields that new fields must not replace
 * @throws Error with the `index` of the field that is not complete
 */
export function cleanFields(fields, reserved = []) {
	const fail = (index, message) => { throw Object.assign(new Error(message), { index }); };
	const used = new Set([...reserved, ...fields.map(f => f.key).filter(Boolean)]);
	const seen = new Set();
	return fields.map((f, i) => {
		const label = String(f.label ?? '').trim();
		if (!label) fail(i, _t('Please enter a name for every field'));
		const out = { ...f, label, required: !!f.required };
		if (f.type === 'select') {
			out.options = [...new Set((f.options || []).map(o => String(o).trim()).filter(Boolean))];
			if (!out.options.length) fail(i, _t('Please enter the choices for "{field}"', { field: label }));
			if (out.options.length > MAX_OPTIONS) fail(i, _t('"{field}" has too many choices. At most {max} are possible.', { field: label, max: MAX_OPTIONS }));
			if (out.options.some(o => o.length > MAX_TEXT)) fail(i, _t('A choice for "{field}" is too long', { field: label }));
		} else delete out.options;
		if (!f.key || seen.has(f.key)) {
			out.key = fieldKey(label, used);
			used.add(out.key);
		}
		seen.add(out.key);
		return out;
	});
}

const typeName = (f) => TYPES[f.type] || f.type;
const summary = (f) => [
	typeName(f) + (f.type === 'select' && f.options?.length ? ': ' + f.options.map(o => o.trim()).filter(Boolean).join(', ') : ''),
	f.required ? _t('Required') : _t('Optional'),
].join(' · ');
const fieldText = (f, ...extra) => h('div', { class: 'lr-regfield-text' }, h('strong', {}, f.label || _t('New field')), h('span', { class: 'lr-small lr-muted' }, summary(f)), ...extra);
const iconButton = (content, label, onclick, extra = {}) => h('button', { class: 'lr-btn quiet lr-regfield-icon', type: 'button', 'aria-label': label, title: label, onclick, ...extra }, content);

/**
 * @param initial fields as JSON or as a list
 * @param sets field sets whose fields can be added with one click
 * @returns {{ el: HTMLElement, collect: () => object[], setShared: (fields: object[]) => void, addSets: (sets: object[]) => void }}
 */
function editor(initial, { sets = [] } = {}) {
	let items = parseFields(initial).map(f => ({ ...f }));
	let shared = [];
	let open = null; // the one field that is being edited
	const list = h('ul', { class: 'lr-regfields' });
	const sharedBox = h('div', {});
	const actions = h('div', { class: 'lr-form-actions' });
	const el = h('div', { class: 'lr-regfield-editor' }, sharedBox, list, actions);
	const changed = () => el.dispatchEvent(new Event('input', { bubbles: true }));
	const row = (item) => list.children[items.indexOf(item)];

	const room = (count = 1) => {
		if (items.length + count <= MAX_FIELDS) return true;
		toast(_t('At most {max} fields are possible', { max: MAX_FIELDS }));
		return false;
	};
	const edit = (item) => { open = item; draw(); row(item).querySelector('input').focus(); };
	const add = (item) => { if (!room()) return; items.push(item); edit(item); changed(); };
	const addAll = (set) => {
		const known = new Set([...items, ...shared].map(f => f.key));
		const missing = (set.fields || []).filter(f => !known.has(f.key));
		if (!missing.length) { toast(_t('All fields of "{label}" are already there', { label: set.label }), false); return; }
		if (!room(missing.length)) return;
		items.push(...missing.map(f => ({ ...f })));
		draw();
		changed();
	};
	const move = (item, by) => {
		const i = items.indexOf(item);
		items.splice(i, 1);
		items.splice(i + by, 0, item);
		draw();
		const [up, down] = row(item).querySelectorAll('.lr-regfield-icon');
		const wanted = by < 0 ? up : down;
		(wanted.disabled ? (by < 0 ? down : up) : wanted).focus();
		changed();
	};
	const remove = (item) => {
		const i = items.indexOf(item);
		items.splice(i, 1);
		if (open === item) open = null;
		draw();
		(list.children[Math.min(i, items.length - 1)]?.querySelector('.lr-regfield-edit') || actions.querySelector('button')).focus();
		changed();
	};

	const form = (item) => {
		const label = h('input', { type: 'text', maxlength: MAX_TEXT, placeholder: _t('e.g. T-shirt size'), oninput: () => { item.label = label.value; } });
		label.value = item.label || '';
		const type = h('select', {}, ...Object.entries({ ...(TYPES[item.type] ? {} : { [item.type]: item.type }), ...TYPES }).map(([k, name]) => h('option', { value: k }, name)));
		type.value = item.type;
		const choices = h('textarea', { rows: 5, oninput: () => { item.options = choices.value.split('\n'); } });
		choices.value = (item.options || []).join('\n');
		const cell = (text, control, cols, help = null) => h('label', { class: 'lr-f col-' + cols }, h('span', { class: 'lr-flabel' }, text), control, help ? h('span', { class: 'lr-small lr-muted' }, help) : null);
		const choicesCell = cell(_t('Choices'), choices, 12, _t('One choice per line'));
		const applyType = () => { choicesCell.hidden = type.value !== 'select'; };
		type.addEventListener('change', () => { item.type = type.value; applyType(); });
		applyType();
		const required = h('input', { type: 'checkbox', onchange: () => { item.required = required.checked; } });
		required.checked = !!item.required;
		const done = () => { open = null; draw(); row(item).querySelector('.lr-regfield-edit').focus(); };
		label.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') { ev.preventDefault(); done(); } });
		return h('div', { class: 'lr-regfield-form' },
			h('div', { class: 'lr-formgrid' }, cell(_t('Question or name'), label, 8), cell(_t('Kind of answer'), type, 4), choicesCell,
				h('div', { class: 'lr-f col-12' }, checkField(_t('Must be answered'), required))),
			h('div', { class: 'lr-form-actions' }, h('button', { class: 'lr-btn secondary', type: 'button', onclick: done }, _t('Close field')),
				h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => remove(item) }, _t('Remove'))));
	};
	const entry = (item, i) => h('li', { class: 'lr-regfield' + (open === item ? ' is-open' : '') },
		open === item ? form(item) : h('div', { class: 'lr-regfield-row' },
			fieldText(item, shared.some(s => s.key === item.key) ? h('span', { class: 'lr-small lr-muted' }, _t('Replaces the field from the field set')) : null),
			h('div', { class: 'lr-regfield-actions' },
				iconButton('↑', _t('Move field up'), () => move(item, -1), { disabled: i === 0 }),
				iconButton('↓', _t('Move field down'), () => move(item, 1), { disabled: i === items.length - 1 }),
				h('button', { class: 'lr-btn quiet lr-regfield-edit', type: 'button', onclick: () => edit(item) }, _t('Edit')),
				iconButton(icon('trash'), _t('Remove field'), () => remove(item)))));

	const draw = () => {
		const own = new Set(items.map(f => f.key));
		const inherited = shared.filter(f => !own.has(f.key));
		put(sharedBox, inherited.length ? h('p', { class: 'lr-small lr-muted' }, _t('From the field set:')) : null,
			inherited.length ? h('ul', { class: 'lr-regfields is-shared' }, ...inherited.map(f => h('li', { class: 'lr-regfield' }, h('div', { class: 'lr-regfield-row' }, fieldText(f),
				h('div', { class: 'lr-regfield-actions' }, h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => add({ ...f }) }, _t('Change only here'))))))) : null,
			inherited.length ? h('p', { class: 'lr-small lr-muted' }, _t('Only in this template:')) : null);
		put(list, ...(items.length ? items.map(entry) : [h('li', { class: 'lr-regfield-none lr-muted' }, shared.length ? _t('No further fields.') : _t('No fields yet.'))]));
	};
	const drawActions = () => {
		const filled = sets.filter(s => (s.fields || []).length);
		put(actions, h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => add({ label: '', type: 'text', required: false }) }, _t('Add field')),
			filled.length ? menuButton(_t('Add from field set'), filled.map(s => ({ label: s.label + ' (' + _n('%n field', '%n fields', s.fields.length) + ')', onclick: () => addAll(s) }))) : null);
	};

	draw();
	drawActions();
	return {
		el,
		collect: () => {
			items = items.filter(f => f.key || String(f.label).trim() || (f.options || []).some(o => o.trim())); // added, but never filled in
			try { return cleanFields(items, shared.map(f => f.key)); }
			catch (er) {
				if (er.index !== undefined) edit(items[er.index]);
				throw er;
			}
		},
		setShared: (fields) => { shared = parseFields(fields); draw(); },
		addSets: (more) => { sets = more; drawActions(); },
	};
}

window.LeiterrundeFields = { editor };
