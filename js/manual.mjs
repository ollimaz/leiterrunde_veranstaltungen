/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Forms the team fills in for a family: register children for an event, store
 * a new family, add a child. The server decides about price and place; the
 * second step shows its answer before anything is stored.
 */
const { h, put, toast, checkField, formActions, combobox, formatDate, formatMoney } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

let ids = 0;
/** Label and control that belong together, also for screen readers. */
const labelled = (label, control, cols = 6, help = null) => {
	control.id ||= 'lr-manual-' + (++ids);
	return h('div', { class: 'lr-f col-' + cols }, h('label', { class: 'lr-flabel', for: control.id }, label), control,
		help ? h('p', { class: 'lr-small lr-muted' }, help) : null);
};
const text = (attrs = {}) => h('input', { type: 'text', maxlength: 255, autocomplete: 'off', ...attrs });
const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
const button = (label, onclick, cls = 'secondary') => h('button', { class: ('lr-btn ' + cls).trim(), type: 'button', onclick }, label);
const requestId = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');

/** Name and birthdate of a child that is not stored yet. */
function childFields(lastName = '') {
	const first = text({ required: true });
	const last = text({ required: true, value: lastName });
	const birth = h('input', { type: 'date', required: true, max: today() });
	return {
		els: [labelled(_t('First name'), first, 4), labelled(_t('Last name'), last, 4), labelled(_t('Birthdate'), birth, 4)],
		value: () => ({ first_name: first.value, last_name: last.value, birthdate: birth.value }),
		name: () => first.value.trim(),
		lastName: () => last.value.trim(),
		focus: () => first.focus(),
	};
}

/** Contact data of a new family. Only the name is required: the team may not know everything yet. */
function guardianFields() {
	const inputs = {
		name: text({ required: true }), email: h('input', { type: 'email', maxlength: 320, autocomplete: 'off' }),
		mobile: h('input', { type: 'tel', maxlength: 100, autocomplete: 'off' }), phone: h('input', { type: 'tel', maxlength: 100, autocomplete: 'off' }),
		street: text(), house_number: text({ maxlength: 30 }), zip: text({ maxlength: 20, inputmode: 'numeric' }), city: text(),
	};
	const consent = h('input', { type: 'checkbox' });
	const contacts = [];
	const contactBox = h('div', { class: 'lr-f col-12' });
	const addContact = () => {
		const c = { name: text(), phone: h('input', { type: 'tel', maxlength: 100, autocomplete: 'off' }) };
		contacts.push(c);
		contactBox.append(h('div', { class: 'lr-formgrid lr-manual-contact' }, labelled(_t('Emergency contact'), c.name, 6), labelled(_t('Emergency phone'), c.phone, 6)));
	};
	addContact();
	return {
		el: h('div', { class: 'lr-formgrid' },
			labelled(_t('Parent/guardian'), inputs.name, 6), labelled(_t('Email'), inputs.email, 6),
			labelled(_t('Mobile'), inputs.mobile, 6), labelled(_t('Phone'), inputs.phone, 6),
			labelled(_t('Street'), inputs.street, 4), labelled(_t('No.'), inputs.house_number, 2), labelled(_t('ZIP'), inputs.zip, 2), labelled(_t('City'), inputs.city, 4),
			contactBox,
			h('div', { class: 'lr-f col-12' }, h('div', {}, button(_t('Add emergency contact'), addContact, 'quiet'))),
			h('div', { class: 'lr-f col-12' }, checkField(_t('The family agreed that we store its data for later registrations'), consent),
				h('p', { class: 'lr-small lr-muted' }, _t('Only tick this if you asked. Without consent the data is deleted some time after the event.')))),
		value: () => ({ ...Object.fromEntries(Object.entries(inputs).map(([k, el]) => [k, el.value.trim()])), emergency_contacts: contacts.map(c => ({ name: c.name.value.trim(), phone: c.phone.value.trim() })) }),
		consent: () => consent.checked,
		email: () => inputs.email.value.trim(),
		focus: () => inputs.name.focus(),
	};
}

/** The event's questions, like in the form on the website. Required ones are marked but may stay open. */
function questionFields(fields) {
	const inputs = fields.map(f => {
		const el = f.type === 'select' ? h('select', {}, h('option', { value: '' }, _t('Please choose')), ...(f.options || []).map(o => h('option', { value: o }, o)))
			: f.type === 'textarea' ? h('textarea', { rows: 2, maxlength: 4000 })
				: f.type === 'checkbox' ? h('input', { type: 'checkbox' })
					: h('input', { type: { date: 'date', number: 'number', email: 'email', tel: 'tel' }[f.type] || 'text', step: f.type === 'number' ? 'any' : null, maxlength: 1000, autocomplete: 'off' });
		return { f, el };
	});
	const label = (f) => f.label + (f.required ? ' *' : '');
	return {
		els: inputs.map(({ f, el }) => (f.type === 'checkbox' ? h('div', { class: 'lr-f col-12' }, checkField(label(f), el)) : labelled(label(f), el, f.type === 'textarea' ? 12 : 6))),
		value: () => Object.fromEntries(inputs.map(({ f, el }) => [f.key, f.type === 'checkbox' ? (el.checked ? '1' : '') : el.value.trim()])),
	};
}

/* ---- Register for an event ---- */

const CLOSED = {
	over: _t('The event is already over.'),
	deadline: _t('The registration deadline has passed.'),
	not_started: _t('Registration on the website has not started yet.'),
	paused: _t('Registration is paused.'),
	off: _t('Nobody can register on the website.'),
};
const MAIL = {
	no_email: _t('No email address is stored. Please inform the family yourself.'),
	no_website: _t('No website is connected, so nobody writes to the family. Please inform it yourself.'),
	old_website: _t('The plugin on the website is too old to write to this family. Please update it, or inform the family yourself.'),
};

/**
 * @param c element to draw into
 * @param options { e, api, rows: registrations of the event, ticketName, canOverride, done(result), cancel }
 * @returns {{ dirty: () => boolean }}
 */
async function register(c, { e, api, rows, ticketName, done, cancel }) {
	const [families, options] = await Promise.all([api('/families'), api('/events/' + e.id + '/registrations/options')]);
	const registered = new Set(rows.filter(r => r.child_id && r.status !== 'cancelled').map(r => +r.child_id));
	let questions = [], tickets = [];
	try { questions = JSON.parse(e.reg_fields || '[]') || []; } catch { /* no questions */ }
	try { tickets = JSON.parse(e.tickets || '[]') || []; } catch { /* only the regular ticket */ }
	let family = null, guardian = null, people = [], dirty = false, request = requestId();

	const who = h('div', {});
	const list = h('div', { class: 'lr-manual-children' });
	const more = h('div', {});
	const next = h('button', { class: 'lr-btn', type: 'submit' }, _t('Continue'));
	const form = h('form', { class: 'lr-form lr-manual', oninput: () => { dirty = true; }, onsubmit: (ev) => { ev.preventDefault(); review(); } },
		h('section', {}, h('h4', {}, _t('Family')), who), list, more,
		formActions(next, button(_t('Cancel'), () => { if (!dirty || confirm(_t('Discard the entries?'))) cancel(); }, 'quiet')));
	const step2 = h('div', { class: 'lr-manual', hidden: true });

	/** Ticket, membership and questions of one child. */
	const details = () => {
		const ticket = h('select', {}, h('option', { value: 'auto' }, _t('Automatic (best price)')),
			...[{ id: 'regular' }, ...tickets].map(t => h('option', { value: t.id }, ticketName(t) + ' · ' + formatMoney(t.id === 'regular' ? e.fee || 0 : t.price))));
		const number = text({ maxlength: 50 });
		const group = h('select', {}, options.own_list ? h('option', { value: '' }, _t('Own association')) : null, ...options.groups.map(g => h('option', { value: g }, g)));
		const answers = questionFields(questions);
		const photos = h('select', {}, h('option', { value: '' }, _t('Not asked yet')), ...window.LeiterrundeConsents.PHOTO_ANSWERS.map(a => h('option', { value: a.id }, a.label)));
		const member = options.own_list || options.groups.length ? h('details', { class: 'lr-f col-12 lr-manual-member' }, h('summary', {}, _t('Add a membership')),
			h('div', { class: 'lr-formgrid' }, labelled(_t('Association'), group, 6), labelled(_t('Member number'), number, 6,
				_t('The own association is checked at once. The team confirms memberships of other associations under Families.')))) : null;
		return {
			els: [tickets.length ? labelled(_t('Ticket'), ticket, 6) : null, member, ...answers.els, labelled(_t('Photo consent'), photos, 6)],
			value: () => ({ ticket: ticket.value, data: answers.value(), photo_consent: photos.value, ...(member && member.open ? { member_number: number.value.trim(), membership_group: group.value } : {}) }),
		};
	};
	const addNew = (lastName = '') => {
		const fields = childFields(lastName);
		const extra = details();
		const el = h('fieldset', { class: 'lr-manual-child' }, h('legend', {}, _t('New child')), h('div', { class: 'lr-formgrid' }, ...fields.els, ...extra.els));
		const person = { el, isNew: true, on: () => true, lastName: fields.lastName, focus: fields.focus, value: () => ({ ...fields.value(), ...extra.value() }) };
		// A new family needs at least one child.
		if (family || people.length) el.append(button(_t('Remove'), () => { people = people.filter(p => p !== person); el.remove(); }, 'quiet'));
		people.push(person);
		list.append(el);
		return person;
	};
	const addKnown = (child, checked) => {
		const taken = registered.has(+child.id);
		const name = child.first_name + ' ' + child.last_name;
		const box = h('input', { type: 'checkbox', disabled: taken });
		box.checked = checked && !taken;
		const extra = details();
		const body = h('div', { class: 'lr-formgrid' }, ...extra.els);
		const draw = () => { body.hidden = !box.checked; };
		box.addEventListener('change', draw);
		draw();
		const el = h('div', { class: 'lr-manual-child' + (taken ? ' is-taken' : '') },
			checkField([h('strong', {}, name), h('span', { class: 'lr-small lr-muted' }, ' ' + [child.birthdate ? formatDate(child.birthdate) : null, taken ? _t('already registered') : null].filter(Boolean).join(' · '))], box), body);
		people.push({ el, on: () => box.checked, lastName: () => child.last_name, value: () => ({ id: +child.id, ...extra.value() }) });
		list.append(el);
	};
	const reset = () => { family = guardian = null; people = []; list.replaceChildren(); more.replaceChildren(); next.disabled = true; };
	const start = () => {
		reset();
		const pick = combobox({
			placeholder: _t('Name of the child or parent …'),
			onChange: (it) => { if (it) choose(families.find(f => +f.id === +it.id), it.query); },
			search: async (q) => {
				const words = q.toLowerCase().split(/\s+/).filter(Boolean);
				return families.filter(f => { const all = [f.family_name, f.name, f.email, f.city, ...(f.children || []).map(k => k.first_name + ' ' + k.last_name)].join(' ').toLowerCase(); return words.every(w => all.includes(w)); })
					.slice(0, 20).map(f => ({ id: f.id, query: words, label: f.family_name, sublabel: [(f.children || []).map(k => k.first_name).join(', '), f.name, f.city].filter(Boolean).join(' · ') }));
			},
		});
		pick.querySelector('input')?.setAttribute('aria-label', _t('Search for a stored family'));
		put(who, h('p', { class: 'lr-small lr-muted' }, _t('Is the family already stored? Then search for it. Otherwise create it here.')),
			h('div', { class: 'lr-manual-pick' }, pick, button(_t('New family'), create)));
	};
	const childButton = () => put(more, button('+ ' + _t('Another child'), () => { addNew(people.map(p => p.lastName()).filter(Boolean).pop() || '').focus(); dirty = true; }));
	function choose(f, query = [], keep = []) {
		reset();
		family = f;
		put(who, h('div', { class: 'lr-manual-family' }, h('div', {}, h('strong', {}, f.family_name),
			h('div', { class: 'lr-small lr-muted' }, [f.name, f.email || _t('no email address'), f.city].filter(Boolean).join(' · '))),
		button(_t('Choose another family'), () => { if (!dirty || confirm(_t('Discard the entries?'))) { dirty = false; start(); } }, 'quiet')));
		const free = (f.children || []).filter(k => !registered.has(+k.id));
		for (const k of f.children || []) {
			addKnown(k, !keep.length && (free.length === 1 || query.some(w => k.first_name.toLowerCase().startsWith(w))));
		}
		for (const p of keep) { people.push(p); list.append(p.el); }
		childButton();
		next.disabled = false;
	}
	function create() {
		reset();
		guardian = guardianFields();
		put(who, h('div', { class: 'lr-manual-family' }, h('strong', {}, _t('New family')), button(_t('Search instead'), () => { if (!dirty || confirm(_t('Discard the entries?'))) { dirty = false; start(); } }, 'quiet')), guardian.el);
		addNew();
		childButton();
		next.disabled = false;
		guardian.focus();
	}

	const payload = (extra = {}) => ({
		...(family ? { family_id: +family.id } : { guardian: guardian.value(), consent: guardian.consent() }),
		children: people.filter(p => p.on()).map(p => p.value()), ...extra,
	});
	const show = (second) => { form.hidden = second; step2.hidden = !second; c.scrollIntoView({ block: 'start' }); };

	async function review(choices = {}) {
		if (!people.some(p => p.on())) { toast(_t('Please choose at least one child')); return; }
		next.disabled = true;
		try { drawReview(await api('/events/' + e.id + '/registrations/preview', { method: 'POST', json: payload(choices) }), choices); show(true); }
		catch (er) { toast(er.message); }
		next.disabled = false;
	}

	function drawReview(p, choices) {
		const stay = choices.confirmed || new Set();
		const toggle = (key, label, hint) => {
			const box = h('input', { type: 'checkbox' });
			box.checked = !!choices[key];
			// Status, places and price may depend on it: ask the server again.
			box.addEventListener('change', () => review({ ...choices, [key]: box.checked, confirmed: stay }));
			return h('div', { class: 'lr-manual-choice' }, checkField(label, box), hint ? h('p', { class: 'lr-small lr-muted' }, hint) : null);
		};
		const must = (key, label) => {
			const box = h('input', { type: 'checkbox' });
			box.checked = stay.has(key);
			box.addEventListener('change', () => { box.checked ? stay.add(key) : stay.delete(key); ready(); });
			return checkField(label, box);
		};
		const save = button(_n('Register %n child', 'Register %n children', p.children.length), store, '');
		const ready = () => { save.disabled = !p.confirm.every(k => stay.has(k)); };
		const STATUS = { active: ['ok', _t('Gets a place')], pending: ['warn', _t('Waits for confirmation')], waitlisted: ['warn', _t('Waiting list')] };
		const waits = (status) => p.may_override && p.children.some(k => k.rule_status === status && !k.awaiting_membership && !k.awaiting_account);
		const notify = h('input', { type: 'checkbox' });
		notify.checked = choices.notify !== false;
		notify.addEventListener('change', () => { choices.notify = notify.checked; });
		const sum = p.children.reduce((s, k) => s + (k.status === 'waitlisted' ? 0 : k.price), 0);

		async function store() {
			save.disabled = true;
			try {
				const r = await api('/events/' + e.id + '/registrations', { method: 'POST', json: payload({
					confirm_pending: !!choices.confirm_pending, overbook: !!choices.overbook, notify: notify.checked, request_id: request,
					confirmed: [...stay], expected: p.children.map(k => ({ status: k.status, price: k.price })),
				}) });
				dirty = false;
				done(r);
			} catch (er) { toast(er.message); await review({ ...choices, confirmed: stay }); }
		}

		put(step2, h('h4', {}, _t('Check and register')),
			h('ul', { class: 'lr-reglist' }, ...p.children.map(k => h('li', { class: 'lr-reg' }, h('div', { class: 'lr-manual-result' },
				h('div', {}, h('strong', {}, k.name), h('div', { class: 'lr-small lr-muted' }, [
					k.age === null ? null : _n('%n year old', '%n years old', k.age), ticketName(k),
				].filter(Boolean).join(' · ')),
				k.awaiting_membership ? h('div', { class: 'lr-small' }, _t('The membership still has to be confirmed under Families.')) : null,
				k.awaiting_account ? h('div', { class: 'lr-small' }, _t('Can only be confirmed once the event has a bank account.')) : null,
				k.missing.length ? h('div', { class: 'lr-small' }, _t('Not answered: {fields}', { fields: k.missing.join(', ') })) : null),
				h('div', { class: 'lr-reg-side' },
					k.age_warning ? h('span', { class: 'lr-badge warn' }, k.age_warning === 'young' ? _t('Too young') : _t('Too old')) : null,
					h('span', { class: 'lr-badge ' + STATUS[k.status][0] }, STATUS[k.status][1]),
					h('span', { class: 'lr-reg-amount' }, formatMoney(k.price))))))),
			p.children.length > 1 && sum > 0 ? h('p', { class: 'lr-manual-sum' }, _t('Together: {amount}', { amount: formatMoney(sum) })) : null,
			waits('waitlisted') ? toggle('overbook', _t('Give a place anyway, although the event is full')) : null,
			waits('pending') ? toggle('confirm_pending', _t('Confirm right away')) : null,
			p.possible_families.length ? h('div', { class: 'lr-manual-note' }, h('strong', {}, _t('Is this family already stored?')),
				h('ul', {}, ...p.possible_families.map(f => h('li', {}, h('div', {}, f.family_name, h('div', { class: 'lr-small lr-muted' }, [f.name, f.email, f.city, f.children.join(', ')].filter(Boolean).join(' · '))),
					button(_t('Use this family'), () => { const known = families.find(x => +x.id === +f.id); if (known) { choose(known, [], people.filter(x => x.isNew)); show(false); } })))),
				must('family', _t('No, this is another family'))) : null,
			p.children.some(k => k.presale_held && k.status === 'active') ? h('div', { class: 'lr-manual-note' }, h('strong', {}, _t('The pre-sale is still on, and not every child here is a verified member.')), must('presale', _t('Give a place anyway'))) : null,
			p.closed ? h('div', { class: 'lr-manual-note' }, h('strong', {}, CLOSED[p.closed]), must('closed', _t('Register anyway'))) : null,
			h('div', { class: 'lr-manual-mail' }, MAIL[p.mail] ? h('p', {}, MAIL[p.mail])
				: [checkField(_t('Send the usual emails to {email}', { email: p.email }), notify),
					h('p', { class: 'lr-small lr-muted' }, p.mail === 'unpublished' ? _t('The event is not on the website yet. The first email goes out once you publish it.')
						: _t('Confirmation, changes and cancellation, like after a registration on the website.'))]),
			p.emergency_contact ? null : h('p', { class: 'lr-small' }, _t('No emergency contact is stored for this family.')),
			formActions(save, button(_t('Back'), () => show(false))));
		ready();
	}

	start();
	put(c, h('h3', { class: 'lr-subhead' }, _t('Register a child')), form, step2);
	who.querySelector('input')?.focus();
	return { dirty: () => dirty };
}

/* ---- Families without a registration ---- */

function newFamily(c, { api, done, cancel }) {
	const guardian = guardianFields();
	let children = [];
	const list = h('div', {});
	const add = () => {
		const fields = childFields(children.length ? children.at(-1).lastName() : '');
		const el = h('fieldset', { class: 'lr-manual-child' }, h('legend', {}, _t('Child')), h('div', { class: 'lr-formgrid' }, ...fields.els));
		if (children.length) el.append(button(_t('Remove'), () => { children = children.filter(k => k !== fields); el.remove(); }, 'quiet'));
		children.push(fields);
		list.append(el);
		return fields;
	};
	add();
	const save = h('button', { class: 'lr-btn', type: 'submit' }, _t('Create family'));
	put(c, h('form', { class: 'lr-form lr-manual', onsubmit: async (ev) => {
		ev.preventDefault();
		save.disabled = true;
		try { done(await api('/families', { method: 'POST', json: { guardian: guardian.value(), consent: guardian.consent(), children: children.map(k => k.value()) } })); }
		catch (er) { toast(er.message); save.disabled = false; }
	} }, h('h3', { class: 'lr-subhead' }, _t('New family')), guardian.el, list, button('+ ' + _t('Another child'), () => add().focus()),
	formActions(save, button(_t('Cancel'), cancel, 'quiet'))));
	guardian.focus();
}

function newChild(c, { api, family, done, cancel }) {
	const kids = family.children || [];
	const fields = childFields(kids.length ? kids[0].last_name : '');
	const save = h('button', { class: 'lr-btn', type: 'submit' }, _t('Add child'));
	put(c, h('form', { class: 'lr-form lr-formgrid lr-family-childform', onsubmit: async (ev) => {
		ev.preventDefault();
		save.disabled = true;
		try { await api('/families/' + family.id + '/children', { method: 'POST', json: fields.value() }); done(); }
		catch (er) { toast(er.message); save.disabled = false; }
	} }, ...fields.els, formActions(save, button(_t('Cancel'), cancel, 'quiet'))));
	fields.focus();
}

window.LeiterrundeManual = { register, newFamily, newChild };
