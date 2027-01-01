/* SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The team of an event: who has which roles, whose names the website shows, and the list of roles.
 */
const { h, put, toast, badge, field, formActions, checkField, personPicker, lrPageHeader } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

/** Names the website shows for a choice; people without a name are gone from the core app. */
export function publicNames(team, choice) {
	return choice === 'none' ? [] : team.filter(m => m.person_name && (m.leader || choice === 'all')).map(m => m.person_name);
}

/** What the server gets when the list of roles is saved; empty new rows are left out. */
export function roleList(rows) {
	return rows.map(r => ({ name: r.name.trim(), leader: r.leader, ...(r.was ? { was: r.was } : {}) })).filter(r => r.name || r.was);
}

/** How many people lose a role when this list replaces the old one. */
export function losing(old, rows) {
	const kept = new Set(rows.map(r => r.was).filter(Boolean));
	return old.filter(r => r.used && !kept.has(r.name));
}

/** One checkbox per role. */
function rolePicker(roles, chosen = []) {
	const boxes = roles.map(r => [r.name, h('input', { type: 'checkbox', ...(chosen.includes(r.name) ? { checked: true } : {}) })]);
	return {
		el: h('div', { class: 'lr-rolepick', role: 'group', 'aria-label': _t('Roles') }, ...boxes.map(([name, box]) => checkField(name, box))),
		collect: () => boxes.filter(([, box]) => box.checked).map(([name]) => name),
	};
}

/** Runs something for a button that must not be pressed twice. */
const busy = (run) => async (ev) => {
	const btn = ev.currentTarget;
	btn.disabled = true;
	try { await run(); } catch (er) { toast(er.message); } finally { btn.disabled = false; }
};

async function card(c, ctx) {
	const { e, ME, canWrite, api, coreApi } = ctx;
	const [team, persons, roles] = await Promise.all([
		api('/events/' + e.id + '/team'),
		canWrite ? coreApi('/persons/options').catch(() => []) : [],
		canWrite ? api('/events/team-roles').catch(() => []) : [],
	]);
	const url = '/events/' + e.id + '/team';
	const reload = () => card(c, ctx);
	const name = (m) => m.person_name || '#' + m.person_id;

	const row = (m) => {
		const edit = h('div', { class: 'lr-team-edit', hidden: true });
		const btn = canWrite ? h('button', { class: 'lr-btn quiet', type: 'button', 'aria-expanded': 'false', 'aria-label': _t('Roles of {name}', { name: name(m) }), onclick: () => toggle(edit.hidden) }, _t('Roles')) : null;
		const toggle = (on) => {
			edit.hidden = !on;
			btn.setAttribute('aria-expanded', String(on));
			if (!on) return;
			const pick = rolePicker(roles, m.roles);
			put(edit, pick.el, formActions(
				h('button', { class: 'lr-btn', type: 'button', onclick: busy(async () => { await api(url + '/' + m.id, { method: 'PUT', json: { roles: pick.collect() } }); await reload(); }) }, _t('Save')),
				h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => { toggle(false); btn.focus(); } }, _t('Cancel')),
				h('button', { class: 'lr-btn quiet', type: 'button', onclick: busy(async () => {
					if (!confirm(_t('Remove {name} from the team?', { name: name(m) }))) return;
					await api(url + '/' + m.id, { method: 'DELETE' });
					await reload();
				}) }, _t('Remove from the team'))));
			edit.querySelector('input')?.focus();
		};
		return h('li', {}, h('div', { class: 'lr-team-who' }, h('strong', {}, name(m)),
			...m.roles.map(r => h('span', { class: 'lr-pill' }, r)),
			window.LeiterrundeArchive.visitBadge(m.visits),
			m.check ? badge(m.check.overall, 'overall') : null,
			canWrite && m.has_account === false ? h('span', { class: 'lr-badge warn', title: _t('Without a linked Nextcloud account, this person only sees the names of the registrations. Link the account under “People” in Leiterrunde.') }, _t('No account linked')) : null),
		btn, canWrite ? edit : null);
	};

	put(c,
		team.length ? h('ul', { class: 'lr-team' }, ...team.map(row)) : h('p', { class: 'lr-muted' }, _t('No team members.')),
		canWrite ? addForm({ persons: persons.filter(p => !team.some(m => m.person_id === p.id)), roles, ME, save: async (json) => { await api(url, { method: 'POST', json }); await reload(); } }) : null,
		canWrite && e.web_visibility !== 'off' ? websiteNames(ctx, team) : null);
}

function addForm({ persons, roles, ME, save }) {
	let person = null;
	const pick = rolePicker(roles);
	const form = h('div', { class: 'lr-form lr-formgrid', hidden: true },
		field(_t('Person'), personPicker({ persons, onChange: (id) => { person = id; } }), 12),
		h('div', { class: 'lr-f col-12' }, h('span', { class: 'lr-flabel' }, _t('Roles')), pick.el,
			ME.caps['settings.manage'] ? h('p', { class: 'lr-small' }, h('a', { href: '#/einstellungen/team-rollen' }, _t('Change the list of roles'))) : null),
		formActions(
			h('button', { class: 'lr-btn', type: 'button', onclick: busy(async () => {
				if (!person) throw new Error(_t('Please select a person'));
				await save({ person_id: +person, roles: pick.collect() });
			}) }, _t('Add')),
			h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => open(false) }, _t('Cancel'))));
	const btn = h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => open(true) }, _t('Add person'));
	const open = (on) => { btn.hidden = on; form.hidden = !on; (on ? form.querySelector('input') : btn)?.focus(); };
	return h('div', { class: 'lr-opener' }, btn, form);
}

/** Whose names the event page shows. Saved at once, as it is a single choice. */
function websiteNames({ e, api, onSaved }, team) {
	const current = e.web_team || 'leaders';
	const select = h('select', { 'aria-label': _t('Names on the website') }, ...[
		['leaders', _t('Only the people in charge')], ['all', _t('The people in charge and the whole team')], ['none', _t('No names')],
	].map(([value, label]) => h('option', { value, ...(value === current ? { selected: true } : {}) }, label)));
	const shown = publicNames(team, current);
	select.addEventListener('change', async () => {
		const more = publicNames(team, select.value).length - publicNames(team, 'leaders').length;
		if (select.value === 'all' && more > 0 && !confirm(_n('The name of %n more person will be public on the website. Is that all right with them?', 'The names of %n more people will be public on the website. Is that all right with them?', more))) {
			select.value = current;
			return;
		}
		select.disabled = true;
		try {
			const r = await api('/events/' + e.id, { method: 'PUT', json: { web_team: select.value } });
			toast(r.sync_result && !r.sync_result.ok ? _t('Saved, sync error: ') + r.sync_result.error : _t('Saved'), !!(r.sync_result && !r.sync_result.ok));
			Object.assign(e, r);
			onSaved();
			box.replaceWith(websiteNames({ e, api, onSaved }, team));
		} catch (er) { toast(er.message); select.value = current; select.disabled = false; }
	});
	const box = h('div', { class: 'lr-team-web' }, field(_t('Names on the website'), select, 12,
		shown.length ? _t('The event page shows: {names}. Nothing else about them, and nothing once the event is over.', { names: shown.join(', ') })
			: _t('The event page shows no names.')),
	e.website_team === false ? h('p', { class: 'lr-eventerror' }, _t('The plugin on the website is too old for this. Update it to 3.22.0, then send the event again under “Website and flyer”.')) : null);
	return box;
}

/** The list of roles, for all events. */
async function settings(v, ME, { api }) {
	const old = await api('/events/team-roles');
	const list = h('div', { class: 'lr-teamroles' });
	const add = (r = null) => {
		const name = h('input', { type: 'text', maxlength: 60, value: r ? r.name : '', 'aria-label': _t('Name of the role') });
		const leader = h('input', { type: 'checkbox', ...(r && r.leader ? { checked: true } : {}) });
		const row = h('div', { class: 'lr-teamrole' }, name, checkField(_t('In charge'), leader),
			h('span', { class: 'lr-small lr-muted' }, r && r.used ? _n('%n time in use', '%n times in use', r.used) : ''),
			h('button', { class: 'lr-btn quiet', type: 'button', 'aria-label': _t('Further up'), title: _t('Further up'), onclick: () => row.previousElementSibling?.before(row) }, '↑'),
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => row.remove() }, _t('Remove')));
		row.value = () => ({ name: name.value, leader: leader.checked, was: r?.name });
		list.append(row);
		return name;
	};
	old.forEach(r => add(r));
	put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/einstellungen' }, '‹ ' + _t('Settings')), title: _t('Team roles'), lede: _t('Roles to choose from in the team of an event. One person can have several.') }),
		h('div', { class: 'lr-form lr-rolesettings' }, list,
			h('p', { class: 'lr-small lr-muted' }, _t('Whoever has a role that is “in charge” is named to the families: in emails with {name} and on the page of the event, unless you switch that off there. The role itself is never shown.', { name: '{leitung}' })),
			formActions(
				h('button', { class: 'lr-btn', type: 'button', onclick: busy(async () => {
					const rows = [...list.children].map(row => row.value());
					const gone = losing(old, rows);
					if (gone.length && !confirm(_t('People lose these roles in all events: {roles}. Continue?', { roles: gone.map(r => r.name + ' (' + r.used + ')').join(', ') }))) return;
					await api('/events/team-roles', { method: 'PUT', json: { roles: roleList(rows) } });
					toast(_t('Saved'), false);
					await settings(v, ME, { api });
				}) }, _t('Save')),
				h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => add().focus() }, _t('Add role')))));
}

window.LeiterrundeTeam = { card, settings };
