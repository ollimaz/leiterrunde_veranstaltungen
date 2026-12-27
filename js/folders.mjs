/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Folders of an event in Files, and photos from and for the parents.
 */
const { h, put, toast, field, formActions, formatDate, lrPageHeader } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const openLink = (f) => h('a', { class: 'lr-btn secondary', href: f.url, target: '_blank', rel: 'noopener' }, _t('Open folder'));

const box = (title, [cls, label], texts, actions) => h('div', { class: 'lr-regstate' },
	h('div', { class: 'lr-regstate-text' }, h('div', {}, h('strong', {}, title), ' ', h('span', { class: 'lr-badge ' + cls }, label)), ...texts.filter(Boolean)),
	h('div', { class: 'lr-regstate-actions' }, ...actions.filter(Boolean)));
const small = (...text) => h('div', { class: 'lr-small lr-muted' }, ...text);

/** Section in the settings of an event. */
async function section(c, ctx) {
	const { e, api } = ctx;
	const act = (method, path, json, done, question = null) => async (ev) => {
		if (question && !confirm(question)) return;
		const btn = ev.currentTarget;
		btn.disabled = true;
		try {
			draw(await api('/events/' + e.id + path, { method, json }));
			toast(done, false);
		} catch (er) { toast(er.message); btn.disabled = false; }
	};
	const folderBox = (kind, title, f) => {
		if (!f.enabled && !f.created) return null;
		const create = h('button', { class: 'lr-btn' + (f.created ? ' secondary' : ''), type: 'button', onclick: act('POST', '/folders', { kind }, _t('The folder is ready')) }, f.created ? _t('Create again') : _t('Create folder'));
		return box(title, f.path ? ['ok', _t('Created')] : ['missing', f.created ? _t('Not found') : _t('Not created yet')], [
			small(f.path || f.planned),
			f.created && !f.path ? small(_t('It was deleted, or you have no access to it.')) : null,
			!f.created ? small(_t('If this folder is already there, it is used.')) : null,
		], [f.path ? openLink(f) : null, !f.path && f.enabled ? create : null]);
	};
	const LINKS = {
		upload: { title: _t('Photos from parents'), name: '{fotolink}', allow: _t('Allow upload'), stop: _t('Stop upload'), opened: _t('Parents can upload photos now'), closed: _t('Parents can no longer upload photos'),
			on: _t('Whoever has the link can upload photos without an account, but sees no photos.'), off: _t('Parents get a link to upload photos, without an account. They do not see any photos.') },
		view: { title: _t('Photos for parents'), name: '{fotogalerie}', allow: _t('Allow viewing'), stop: _t('Stop viewing'), opened: _t('Parents can view the chosen photos now'), closed: _t('Parents can no longer view photos'),
			on: _t('Whoever has the link sees and downloads the photos in this folder, without an account. Only put photos there that all parents may see.'), off: _t('Parents get a link that shows only the photos you put into a folder of their own.') },
	};
	const linkBox = (kind, l, s) => {
		if (!s.photos.enabled && !l.open) return null;
		const x = LINKS[kind];
		const url = l.open && h('input', { type: 'text', readonly: true, value: l.url, 'aria-label': _t('Link for the parents'), onfocus: (ev) => ev.target.select() });
		const copy = async () => {
			try { await navigator.clipboard.writeText(l.url); toast(_t('Copied'), false); }
			catch { url.focus(); } // without https, the browser only lets people copy it themselves
		};
		return box(x.title, l.open ? ['ok', _t('On')] : ['missing', _t('Off')], [
			small(l.open ? x.on : x.off),
			l.open ? small(_t('Folder "{name}"', { name: l.folder }) + ': ' + (l.files ? _n('%n entry', '%n entries', l.files) : _t('still empty'))) : null,
			l.lost ? h('p', { class: 'lr-eventerror' }, _t('The old link no longer works. Switch it on again to get a new one.')) : null,
			l.changed ? h('p', { class: 'lr-eventerror' }, _t('This link was changed in Files and now allows more than it should. Switch it off and on again to undo that.')) : null,
			l.until ? small(_t('The link works until {date}.', { date: formatDate(l.until) })) : null,
			l.open ? h('div', { class: 'lr-folderlink' }, url, h('button', { class: 'lr-btn secondary', type: 'button', onclick: copy }, _t('Copy'))) : null,
			l.open ? small(_t('In emails, {name} stands for this link. Registered families also find it on their family page.', { name: x.name })) : null,
			l.open && s.website_ready === false ? small(_t('The family page shows it with version 3.15.0 of the plugin or newer.')) : null,
		], [l.open ? openLink({ url: l.folder_url }) : null, l.open
			? h('button', { class: 'lr-btn secondary', type: 'button', onclick: act('PUT', '/photo-link', { kind, open: false }, x.closed, _t('Switch off this link? It stops working for good, also in emails that were already sent. The photos stay.')) }, x.stop)
			: h('button', { class: 'lr-btn', type: 'button', onclick: act('PUT', '/photo-link', { kind, open: true }, x.opened) }, x.allow)]);
	};
	const draw = (s) => {
		const boxes = [folderBox('action', _t('Event folder'), s.action), folderBox('photos', _t('Photo folder'), s.photos), linkBox('upload', s.upload, s), linkBox('view', s.view, s)].filter(Boolean);
		put(c, ...(boxes.length ? boxes : [h('p', { class: 'lr-muted' }, _t('Folders are switched off. Whoever manages the app can switch them on under "Settings", "Folders and photos".'))]),
			boxes.length ? h('p', { class: 'lr-small lr-muted' }, _t('When the event is archived, the links for the parents stop working. Folders and photos stay in Files.')) : null);
	};
	draw(await api('/events/' + e.id + '/folders'));
}

/** Links for the overview of an event; null without a folder that this person can open. */
async function links(e, api) {
	const s = await api('/events/' + e.id + '/folders');
	const list = [[_t('Event folder'), s.action], [_t('Photo folder'), s.photos]].filter(([, f]) => f.path);
	return list.length ? h('ul', { class: 'lr-folderlinks' }, ...list.map(([title, f]) => h('li', {}, h('a', { href: f.url, target: '_blank', rel: 'noopener', title: f.path }, title)))) : null;
}

/** Settings for all events. */
async function view(v, ME, { api }) {
	const s = await api('/folder-settings');
	const form = {};
	const group = (kind, title, label, hint) => {
		const on = h('input', { type: 'checkbox', ...(s[kind].enabled ? { checked: true } : {}) });
		const path = h('input', { type: 'text', maxlength: 400, value: s[kind].path });
		form[kind] = { on, path };
		return h('section', { class: 'lr-settings-group' }, h('h4', {}, title),
			h('label', { class: 'lr-choice' }, on, h('span', {}, label, h('span', { class: 'lr-small lr-muted' }, hint))),
			h('div', { class: 'lr-formgrid lr-webtags' }, field(_t('Path'), path, 12)));
	};
	const save = async (ev) => {
		if (s.photos.enabled && !form.photos.on.checked && !confirm(_t('Switch off photo folders? The links for parents of all events stop working for good. The photos stay.'))) return;
		const btn = ev.currentTarget;
		btn.disabled = true;
		try {
			await api('/folder-settings', { method: 'PUT', json: {
				action_enabled: form.action.on.checked, action_path: form.action.path.value,
				photos_enabled: form.photos.on.checked, photos_path: form.photos.path.value,
			} });
			toast(_t('Saved'), false);
			view(v, ME, { api });
		} catch (er) { toast(er.message); btn.disabled = false; }
	};
	put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/einstellungen' }, '‹ ' + _t('Settings')), title: _t('Folders and photos'),
		lede: _t('You create the folders in each event under "Settings", "Folders and photos".') }),
	h('div', { class: 'lr-form lr-settings' },
		group('action', _t('Event folder'), _t('Use event folders'), _t('A folder in Files for the documents of the team.')),
		group('photos', _t('Photo folder'), _t('Use photo folders'), _t('A folder in Files for photos. In each event you decide whether parents can upload photos and which ones they see.')),
		h('p', { class: 'lr-small lr-muted' }, _t('{year} stands for the year and {event} for the title of the event. The path has to begin with a team folder that everyone who creates folders can open.', { year: '{jahr}', event: '{veranstaltung}' })),
		formActions(h('button', { class: 'lr-btn', type: 'button', onclick: save }, _t('Save')))));
}

window.LeiterrundeFolders = { section, links, view };
