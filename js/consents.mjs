/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * What families agree to with every registration, and their answers.
 */
const { h, put, toast, field, formActions, formatDate, lrPageHeader } = window.LeiterrundeUI;
const { t: _t } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

/** The ids come from PhotoConsent. Families choose between the first two, the team can also note a "no". */
const PHOTO_ANSWERS = [
	{ id: 'public', label: _t('Yes, also public') },
	{ id: 'internal', label: _t('Only internal') },
	{ id: 'no', label: _t('No') },
];

/** Without an answer nobody has agreed, so that counts like a "no". */
export const noPhotos = (r) => !r.photo_consent || r.photo_consent === 'no';

/** [badge class, text] for the list of registrations; null if photos are fine everywhere. */
export function photoState(r) {
	if (r.photo_consent === 'public' || r.status === 'cancelled') return null;
	if (r.photo_consent === 'internal') return ['info', _t('Photos only internal')];
	return r.photo_consent === 'no' ? ['warn', _t('No photos')] : ['missing', _t('Photos: no answer')];
}

function photoBadge(r) {
	const state = photoState(r);
	return state ? h('span', { class: 'lr-badge ' + state[0] }, state[1]) : null;
}

const day = (ts) => { const d = new Date(ts * 1000); return formatDate(d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')); };

/** Only https and http addresses become links. */
const link = (url) => (/^https?:\/\//i.test(url || '') ? h('a', { href: url, target: '_blank', rel: 'noopener noreferrer' }, url) : null);

/** Without a privacy page, the website left out the sentence that links it. */
const withoutLink = (s) => String(s || '').replace(/[^.!?]*\[[^[\]]+\][^.!?]*[.!?]?/g, '').trim();

/** The wording a family saw, in a dialog. */
async function showText(version, consents) {
	const base = window.OC.generateUrl('/apps/leiterrunde_veranstaltungen/api/consents/texts/');
	const res = await fetch(base + encodeURIComponent(version), { headers: { requesttoken: window.OC.requestToken } });
	const data = await res.json();
	if (!res.ok) throw new Error(data.error || _t('The wording could not be loaded'));
	const c = data.content || {};
	const plain = (s) => String(s || '').replace(/[[\]]/g, '');
	const part = (title, ...rows) => h('section', {}, h('h4', {}, title), ...rows.filter(Boolean));
	const box = h('dialog', { class: 'lr lr-ask lr-consent-text' }, h('form', { method: 'dialog' },
		h('h3', {}, _t('Wording from {date}', { date: day(data.created_at) })),
		consents.terms && c.terms ? part(_t('Conditions of participation'), h('p', {}, plain(c.terms.label)), link(c.terms.url), c.terms.text ? h('p', { class: 'lr-consent-long' }, String(c.terms.text).replace(/^#{1,6}\s+/gm, '')) : null) : null,
		// A plugin before 3.20.0 shows its own page instead of the text, and says so with an address.
		consents.privacy && c.privacy ? part(_t('Privacy notice'), h('p', {}, plain(consents.privacy_url || c.privacy.url || c.privacy_text ? c.privacy.label : withoutLink(c.privacy.label))), link(consents.privacy_url || c.privacy.url),
			c.privacy_text && !consents.privacy_url ? h('p', { class: 'lr-consent-long' }, String(c.privacy_text).replace(/^#{1,6}\s+/gm, '')) : null) : null,
		consents.health && c.health ? part(_t('Health data'), h('p', {}, plain(c.health.label))) : null,
		consents.photos && c.photos ? part(_t('Photos'), h('p', {}, plain(c.photos.label).replace('%s', '…')), h('p', {}, c.photos.hint)) : null,
		formActions(h('button', { class: 'lr-btn', type: 'submit' }, _t('Close')))));
	box.addEventListener('close', () => box.remove());
	document.body.append(box);
	box.showModal();
}

/** Rows for the details of a registration. */
export function consentRows(r) {
	let c = {};
	try { c = JSON.parse(r.consents || '{}') || {}; } catch { /* only the answer about photos is shown */ }
	const answer = PHOTO_ANSWERS.find(a => a.id === r.photo_consent);
	const agreed = (on) => (on ? _t('Agreed on {date}', { date: day(c.at) }) : null);
	return { c, rows: [
		[_t('Photos'), [answer ? answer.label : _t('No answer'),
			c.photo_changed ? _t('changed on {date} by {user}', { date: day(c.photo_changed.at), user: c.photo_changed.by }) : null,
			c.photo_text ? _t('answer in the old form: {text}', { text: c.photo_text }) : null].filter(Boolean).join(' · ')],
		[_t('Conditions of participation'), agreed(c.terms)],
		[_t('Privacy notice'), c.privacy ? _t('Confirmed on {date}', { date: day(c.at) }) : null],
		[_t('Health data'), agreed(c.health)],
	] };
}

function facts(r) {
	const { c, rows } = consentRows(r);
	return [...rows, [_t('Wording'), c.version ? h('button', { class: 'lr-btn quiet lr-btn-sm', type: 'button', onclick: () => showText(c.version, c).catch(er => toast(er.message)) }, _t('Show')) : null]];
}

/** Part of the registration settings of an event. */
function eventFields({ e }) {
	const url = h('input', { type: 'url', maxlength: 500, value: e.terms_url || '', placeholder: 'https://…' });
	return {
		els: [h('p', { class: 'lr-small lr-muted' }, _t('Every registration asks for the photos of each child, the privacy notice and the conditions of participation. If someone answers a question about health, the form also asks for consent to that. You write the texts once for all events under "Settings", "Consent".')),
			h('div', { class: 'lr-formgrid' }, field(_t('Own conditions of participation for this event (link)'), url, 12, _t('Leave empty to use those for all events.')))],
		value: () => url.value.trim(),
	};
}

/** Where a text is on the website, or how it gets there. */
export function websiteInfo(text, url, page, shortcode) {
	if (url || !text) return null;
	return page
		? h('p', { class: 'lr-small' }, _t('On the website:'), ' ', link(page))
		: h('p', { class: 'lr-small lr-muted' }, _t('To show the text on a page of the website, put this shortcode there and then save here again:'), ' ', h('code', {}, '[' + shortcode + ']'));
}

/**
 * Names from the task list for a text: which there are, and which are missing.
 * @param {Record<string, {title: string, names: string[]}>} all
 * @return {{available: {key: string, title: string, names: string[]}[], problems: string[]}}
 */
export function namesInText(text, all) {
	const used = [...new Set([...String(text).matchAll(/\{([a-z][a-z0-9_-]{1,39})\}/gi)].map(m => m[1].toLowerCase()))];
	return {
		available: Object.entries(all || {}).map(([key, v]) => ({ key, ...v })),
		problems: used.filter(key => !all?.[key]?.names.length),
	};
}

/** Below the privacy notice: insert names from the task list. */
function namesBox(textarea, all) {
	const box = h('div');
	const draw = () => {
		const { available, problems } = namesInText(textarea.value, all);
		put(box,
			h('p', { class: 'lr-small lr-muted' }, available.length
				? _t('Names from the current task list. Click to put them into the text. They are then public on the website and change there by themselves when the task list changes. Families get no email about that.')
				: _t('The text can show names from the task list, for example the board. For this, open a task in the app Leiterrunde under "Tasks" and give it a placeholder.')),
			available.length ? h('div', { class: 'lr-chips' }, ...available.map(a => h('button', { type: 'button', class: 'lr-chip', onclick: () => {
				textarea.setRangeText('{' + a.key + '}', textarea.selectionStart, textarea.selectionEnd, 'end');
				textarea.focus();
				draw();
			} }, h('code', {}, '{' + a.key + '}'), ' ' + a.title + ': ' + (a.names.join(', ') || _t('nobody yet'))))) : null,
			...problems.map(key => h('p', { class: 'lr-small' }, h('span', { class: 'lr-badge warn' }, _t('Please check')), ' ', h('code', {}, '{' + key + '}'), ' ',
				_t('has no names in the current task list. The website shows "zurzeit nicht besetzt" there.'))));
	};
	textarea.addEventListener('input', draw);
	draw();
	return box;
}

/** After a change: write to the families, or decide that it is not needed. */
export function noticeBox(n, post, kind = 'terms') {
	const privacy = kind === 'privacy';
	if (!n.open) return n.last ? h('p', { class: 'lr-small lr-muted' }, _t('Families last informed on {date}: {n}', { date: day(n.last.at), n: n.last.families })) : null;
	const run = (fn) => async (ev) => {
		const btn = ev.currentTarget;
		btn.disabled = true;
		try { await fn(); } catch (er) { toast(er.message); }
		btn.disabled = false;
	};
	const skip = h('button', { class: 'lr-btn quiet', type: 'button', onclick: run(() => post('/consents/dismiss', { kind })) }, _t('Not needed'));
	const head = h('h4', {}, privacy ? _t('The privacy notice has changed') : _t('The conditions of participation have changed'));
	if (!n.families) {
		return h('section', { class: 'lr-consent-notice' }, head,
			h('p', {}, privacy ? _t('No family has to hear about it.') : _t('No family with a coming event has to hear about it.')),
			n.no_email ? h('p', { class: 'lr-small' }, _t('Registrations without an email address: {n}', { n: n.no_email })) : null, formActions(skip));
	}
	const summary = h('textarea', { rows: 4, maxlength: 2000 });
	const text = h('p', { class: 'lr-consent-long' });
	const draw = () => { text.textContent = n.body.replace('{neu}', () => summary.value.trim() || '…'); };
	summary.addEventListener('input', draw);
	draw();
	const send = h('button', { class: 'lr-btn', type: 'button', onclick: run(async () => {
		if (!summary.value.trim()) { summary.focus(); throw new Error(_t('Please describe in a few words what has changed')); }
		if (!window.confirm(_t('Send the email to {n} families now?', { n: n.families }))) return;
		const next = await post('/consents/inform', { summary: summary.value, expected: n.families, changed_at: n.changed_at, kind });
		toast(_t('The email goes to {n} families', { n: next.sent_to }), false);
	}) }, _t('Inform {n} families', { n: n.families }));
	return h('section', { class: 'lr-consent-notice' }, head,
		h('p', {}, privacy ? _t('Should the families get an email? It goes to everybody whose registration is still stored, also for past events. Each family gets one. For a typo, choose "Not needed".') : _t('Should the families with a registration for a coming event get an email? Each family gets one. For a typo, choose "Not needed".')),
		h('ul', { class: 'lr-small' }, ...n.events.map(e => h('li', {}, e.title + ': ' + e.families))),
		n.no_email ? h('p', { class: 'lr-small' }, _t('Registrations without an email address: {n}', { n: n.no_email })) : null,
		n.url ? null : h('p', {}, h('span', { class: 'lr-badge warn' }, _t('Missing')), ' ', _t('First put the text on a page of the website, so that the email can link to it.')),
		h('div', { class: 'lr-formgrid' }, field(_t('What has changed?'), summary, 12)),
		h('details', {}, h('summary', {}, _t('Preview of the email')), h('p', {}, h('strong', {}, n.subject)), text),
		formActions(n.url ? send : null, skip));
}

/** Texts for all events. */
async function view(v, ME, { api }) {
	const s = await api('/consents');
	const termsUrl = h('input', { type: 'url', maxlength: 500, value: s.terms_url, placeholder: 'https://…' });
	const termsText = h('textarea', { rows: 18, maxlength: 30000 });
	termsText.value = s.terms_text;
	const privacyUrl = h('input', { type: 'url', maxlength: 500, value: s.privacy_url, placeholder: 'https://…' });
	const privacyText = h('textarea', { rows: 18, maxlength: 30000 });
	privacyText.value = s.privacy_text;
	const hint = h('textarea', { rows: 4, maxlength: 1000, placeholder: s.photo_hint_default });
	hint.value = s.photo_hint;
	const website = h('div');
	const privacyWebsite = h('div');
	const privacyNames = namesBox(privacyText, s.privacy_names);
	const notice = h('div');
	const privacyNotice = h('div');
	const show = (state) => {
		put(website, websiteInfo(state.terms_text, state.terms_url, state.terms_page, 'leiterrunde_teilnahmebedingungen'));
		put(privacyWebsite, websiteInfo(state.privacy_text, state.privacy_url, state.privacy_page, 'leiterrunde_datenschutz'));
		const post = async (path, json) => { const next = await api(path, { method: 'POST', json }); show(next); return next; };
		put(notice, state.notice ? noticeBox(state.notice, post) : null);
		put(privacyNotice, state.privacy_notice ? noticeBox(state.privacy_notice, post, 'privacy') : null);
	};
	show(s);
	const none = h('p', { class: 'lr-consent-missing' }, h('span', { class: 'lr-badge warn' }, _t('Missing')), ' ', _t('Without a link or text, the form does not ask for the conditions of participation.'));
	const noPrivacy = h('p', { class: 'lr-consent-missing' }, h('span', { class: 'lr-badge warn' }, _t('Please check')), ' ', _t('Without a text or link here, the form links the privacy page from WordPress. If none is set there either, families agree without being able to read the privacy notice.'));
	const draw = () => {
		noPrivacy.hidden = privacyUrl.value.trim() !== '' || privacyText.value.trim() !== '';
		privacyText.disabled = privacyUrl.value.trim() !== '';
		termsText.disabled = termsUrl.value.trim() !== '';
		none.hidden = termsUrl.value.trim() !== '' || termsText.value.trim() !== '';
	};
	termsUrl.addEventListener('input', draw);
	termsText.addEventListener('input', draw);
	privacyUrl.addEventListener('input', draw);
	privacyText.addEventListener('input', draw);
	draw();
	const group = (title, ...els) => h('section', { class: 'lr-settings-group' }, h('h4', {}, title), ...els);
	const save = async (ev) => {
		const btn = ev.currentTarget;
		btn.disabled = true;
		try {
			const next = await api('/consents', { method: 'PUT', json: { terms_url: termsUrl.value, terms_text: termsText.value, privacy_url: privacyUrl.value, privacy_text: privacyText.value, photo_hint: hint.value } });
			show(next);
			if (next.website === 'old') toast(_t('Saved. The page on the website needs plugin 3.18.0.'));
			else if (next.website === 'old_privacy') toast(_t('Saved. The privacy notice on the website needs plugin 3.20.0.'));
			else if (next.website === 'error') toast(_t('Saved. The website could not be reached, the app tries again by itself.'));
			else toast(_t('Saved'), false);
		} catch (er) { toast(er.message); }
		btn.disabled = false;
	};
	put(v, lrPageHeader({ kicker: h('a', { class: 'lr-eventback', href: '#/einstellungen' }, '‹ ' + _t('Settings')), title: _t('Consent'),
		lede: _t('Every registration on the website asks for this, for all events. The website gets changes within 15 minutes.') }),
	h('div', { class: 'lr-form lr-settings' },
		group(_t('Conditions of participation'), none, notice, h('div', { class: 'lr-formgrid' },
			field(_t('Text'), termsText, 12, _t('For the form and the page on the website. "## " at the start of a line makes a heading, "- " a list.')),
			field(_t('Or a link instead'), termsUrl, 12, _t('Page or PDF. If there is a link, only the link counts, and the text above is not shown anywhere.'))), website),
		group(_t('Privacy notice'), noPrivacy, privacyNotice, h('div', { class: 'lr-formgrid' },
			field(_t('Text'), privacyText, 12, _t('For the form and the page on the website. "## " at the start of a line makes a heading, "- " a list.')),
			field(_t('Or a link instead'), privacyUrl, 12, _t('If there is a link, only the link counts, and the text above is not shown anywhere. Without text and link, the form uses the privacy page that is set in WordPress.'))), privacyNames, privacyWebsite),
		group(_t('Photos'), h('div', { class: 'lr-formgrid' },
			field(_t('Explanation below the question'), hint, 12, _t('Families choose for each child between "Yes, also public" and "Only internal". If a family wants no photos at all, note that in the menu of the registration. Leave empty to use the suggested text.')))),
		formActions(h('button', { class: 'lr-btn', type: 'button', onclick: save }, _t('Save')))));
}

window.LeiterrundeConsents = { PHOTO_ANSWERS, noPhotos, photoState, photoBadge, facts, eventFields, view };
