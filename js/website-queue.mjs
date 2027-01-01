/* SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Diagnostic page: what waits for the website and what it confirmed.
 */
const { h, put, toast, field, formActions, lrPageHeader, lrLocale } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const DAY = 86400;
const time = (ts) => ts ? new Date(ts * 1000).toLocaleString(lrLocale(), { dateStyle: 'short', timeStyle: 'short' }) : '–';

/** What an answer of the website means, in words that say what to do. */
export function answerText({ ok, code }) {
	if (ok) return _t('Confirmed');
	if (code === 0) return _t('No answer. The website is not reachable or the address is wrong.');
	if (code === 401) return _t('The website rejected the signature. Compare the secret and the clocks of both servers.');
	if (code === 403) return _t('Blocked, by the address list of the plugin, a firewall or a security plugin of the website.');
	if (code === 404) return _t('The plugin does not answer at this address. Is it active?');
	if (code === 200) return _t('Something else answered instead of the plugin, for example a cache or a maintenance page.');
	return _t('The website reported an error (HTTP {code}).', { code });
}

/** Overall state: [badge class, title, explanation]. */
export function overall(s, now) {
	const last = s.notices.log[0];
	if (!s.website || !s.secret) return ['missing', _t('Not set up'), _t('There is no address or no secret for the website yet.')];
	if (!last) return ['missing', _t('Not tried yet'), _t('"Send now" tries the connection.')];
	if (!last.ok) return ['fail', _t('The website does not confirm'), answerText(last)];
	if (s.notices.confirmed_at < now - 2 * DAY) return ['fail', _t('No confirmation for a while'), _t('The website should hear from Nextcloud at least once a day. Check whether the background jobs run.')];
	return ['ok', _t('The website confirms the messages'), _t('From plugin 3.21.0 on, it then only asks once an hour for safety.')];
}

/** Everything that still waits, as rows: [what, since, note]. */
export function waiting(s) {
	const gone = _t('Event deleted');
	return [
		...s.notices.open.map(n => [n.deleted ? _t('Registration deleted') : _t('Registrations, places or flyer changed'), n.event_id === null ? '–' : n.title ?? gone, n.created_at, _t('Is tried until {time}', { time: time(n.until) })]),
		...s.events.map(e => [_t('Details of the event'), e.title, e.since, e.failed ? _t('The last attempt failed') : _t('Goes out with the next run')]),
		...s.deletions.map(d => [gone, '–', d.since, _t('Is tried for a week')]),
		...(s.texts ? [[_t('Conditions of participation, privacy notice, note in the emails'), '–', 0, _t('Goes out with the next run')]] : []),
	];
}

const table = (head, rows, cls = '') => h('div', { class: 'lr-tablewrap' }, h('table', { class: 'lr-table ' + cls },
	h('thead', {}, h('tr', {}, ...head.map(x => h('th', { scope: 'col' }, x)))),
	h('tbody', {}, ...rows.map(r => h('tr', {}, ...r.map(x => h('td', {}, x)))))));

/** Optional limit to fixed addresses, on top of the signature. */
function addressForm(a, api, draw) {
	const list = h('textarea', { rows: 3, maxlength: 2000, class: 'code' });
	list.value = a.allowed;
	const { accepted, rejected } = a.seen;
	const add = (ip) => h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => {
		const have = list.value.split(/[\s,;]+/).filter(Boolean);
		if (!have.includes(ip)) list.value = [...have, ip].join('\n');
	} }, _t('Add {ip}', { ip }));
	const save = async (ev) => {
		const have = list.value.split(/[\s,;]+/).filter(Boolean);
		if (have.length && accepted && !have.includes(accepted.ip) && !confirm(_t('{ip}, from where the website last called, is not in the list. Save anyway? If it does not belong to one of the networks, no registrations arrive.', { ip: accepted.ip }))) return;
		const btn = ev.currentTarget;
		btn.disabled = true;
		try { draw(await api('/website-queue/addresses', { method: 'PUT', json: { allowed: list.value } })); toast(_t('Saved'), false); } catch (er) { toast(er.message); btn.disabled = false; }
	};
	return [h('h3', {}, _t('Only from fixed addresses')),
		h('p', { class: 'lr-muted' }, _t('Extra protection on top of the signature: then Nextcloud only accepts calls of the website from these IP addresses. Families and sign-ins are not affected. If the host changes the address, registrations wait on the website for up to 3 days until you enter the new one here.')),
		h('p', {}, accepted ? _t('The website last called from {ip} ({time}).', { ip: accepted.ip, time: time(accepted.at) }) : _t('The website has not called yet.')),
		rejected ? h('p', {}, h('span', { class: 'lr-badge fail' }, _t('Rejected')), ' ', _t('Last call refused because of its address: {ip} ({time}). The signature was right.', { ip: rejected.ip, time: time(rejected.at) })) : null,
		h('div', { class: 'lr-form' }, h('div', { class: 'lr-formgrid' }, field(_t('Allowed IP addresses, one per line'), list, 12, _t('IPv4, IPv6 or networks such as 2001:db8::/64. Empty: no limit.'))),
			formActions(h('button', { class: 'lr-btn', type: 'button', onclick: save }, _t('Save')), ...[...new Set([accepted?.ip, rejected?.ip])].filter(Boolean).map(add)))];
}

async function view(v, ME, { api }) {
	const draw = (s) => {
		const now = Date.now() / 1000;
		const [cls, title, text] = overall(s, now);
		const rows = waiting(s);
		const more = s.notices.total - s.notices.open.length;
		const send = h('button', { class: 'lr-btn', type: 'button', ...(s.website && s.secret ? {} : { disabled: true }), onclick: async (ev) => {
			const btn = ev.currentTarget;
			btn.disabled = true;
			try {
				const r = await api('/website-queue/send', { method: 'POST' });
				draw(r);
				toast(r.notices.log[0]?.ok ? _t('The website confirmed it') : _t('The website did not confirm it'), !r.notices.log[0]?.ok);
			} catch (er) { toast(er.message); btn.disabled = false; }
		} }, _t('Send now'));
		const notes = [
			s.website ? _t('Website: {url}', { url: s.website }) : null,
			_t('Last confirmed: {time}', { time: time(s.notices.confirmed_at) }),
			s.cron_at ? _t('Background jobs of Nextcloud last ran: {time}', { time: time(s.cron_at) }) : null,
			s.website ? (s.encrypted ? _t('Connection encrypted (HTTPS), every message signed') : _t('Every message signed, but the connection is not encrypted. Only use this for tests.')) : null,
		].filter(Boolean);
		put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/einstellungen' }, '‹ ' + _t('Settings')), title: _t('Website diagnostics'),
			lede: _t('Nextcloud tells the website about every change and repeats the message until the website confirms it.'), actions: [send] }),
		h('div', { class: 'lr-regstate' }, h('div', { class: 'lr-regstate-text' },
			h('div', {}, h('span', { class: 'lr-badge ' + cls }, title)), h('div', {}, text),
			...notes.map(x => h('div', { class: 'lr-small lr-muted' }, x)))),
		h('h3', {}, _t('Queue')),
		rows.length ? table([_t('What'), _t('Event'), _t('Since'), _t('Note')], rows.map(([what, event, since, note]) => [what, event, time(since), note]))
			: h('p', { class: 'lr-muted' }, _t('Nothing is waiting. Everything has arrived.')),
		more > 0 ? h('p', { class: 'lr-small lr-muted' }, _n('And %n more message', 'And %n more messages', more)) : null,
		h('h3', {}, _t('Last messages')),
		s.notices.log.length ? table([_t('Time'), _t('Content'), _t('Answer of the website')], s.notices.log.map(l => [
			time(l.at),
			l.changes ? _n('%n change', '%n changes', l.changes) : _t('Sign of life'),
			answerText(l) + (l.times > 1 ? ' ' + _t('({n} times in a row)', { n: l.times }) : ''),
		]), 'lr-keep-table lr-noticelog') : h('p', { class: 'lr-muted' }, _t('Nothing sent yet.')),
		...(s.addresses ? addressForm(s.addresses, api, draw) : []));
	};
	draw(await api('/website-queue'));
}

window.LeiterrundeWebsiteQueue = { view };
