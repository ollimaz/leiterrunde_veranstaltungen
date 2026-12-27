/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

(function(){
const t = (s, v) => window.t('leiterrunde_veranstaltungen', s, v, undefined, { escape: false, sanitize: false });
(async () => {
	const root = document.getElementById('lr-veranstaltungen-settings');
	if (!root) return;
	const base = OC.generateUrl('/apps/leiterrunde_veranstaltungen/api');
	const req = async (p, o = {}) => (await fetch(base + p, { headers: { requesttoken: OC.requestToken }, ...o })).json();
	const s = await req('/settings');
	const form = document.getElementById('lr-sync-form');
	const url = Object.assign(document.createElement('input'), { value: s.remote_url || '', placeholder: 'https://…' });
	const urlHint = Object.assign(document.createElement('p'), { className: 'settings-hint', textContent: s.remote_url && !s.remote_url.startsWith('https://') ? t('Note: http allowed in debug mode only.') : '' });
	// The editor comes with modules, which may run after this script.
	if (!window.LeiterrundeFields) await new Promise(done => window.addEventListener('load', done, { once: true }));
	const fields = window.LeiterrundeFields.editor(s.default_reg_fields);
	const fieldsTitle = Object.assign(document.createElement('h3'), { textContent: t('Registration fields') });
	const fieldsHint = Object.assign(document.createElement('p'), { className: 'settings-hint', textContent: t('New events without a template start with these fields. Templates have their own.') });
	form.append(
		Object.assign(document.createElement('label'), { textContent: t('Website URL (https)') }), url, urlHint);
	// Shared Secret masked
	const secWrap = document.createElement('p');
	const sec = Object.assign(document.createElement('code'), { textContent: '••••••••' });
	const showBtn = Object.assign(document.createElement('button'), { className: 'lr-btn secondary lr-btn-sm', textContent: t('Show') });
	const copyBtn = Object.assign(document.createElement('button'), { className: 'lr-btn secondary lr-btn-sm', textContent: t('Copy') });
	showBtn.addEventListener('click', (e) => { e.preventDefault(); sec.textContent = s.shared_secret || t('(empty)'); });
	copyBtn.addEventListener('click', async (e) => { e.preventDefault(); await navigator.clipboard.writeText(s.shared_secret || ''); });
	const regen = Object.assign(document.createElement('button'), { className: 'lr-btn secondary lr-btn-sm', textContent: t('Regenerate') });
	regen.addEventListener('click', async (e) => {
		e.preventDefault();
		if (!confirm(t('Really regenerate? The secret must then also be updated in WordPress.'))) return;
		const r = await req('/settings/secret/regenerate', { method: 'POST', headers: { requesttoken: OC.requestToken } });
		if (r.shared_secret) { s.shared_secret = r.shared_secret; sec.textContent = r.shared_secret; }
	});
	secWrap.append(document.createTextNode(t('Shared secret: ')), sec, ' ', showBtn, ' ', copyBtn, ' ', regen);
	form.append(secWrap);
	form.append(fieldsTitle, fieldsHint, fields.el);
	const msg = document.createElement('span'); msg.style.marginLeft = '8px';
	document.getElementById('lr-sync-msg').replaceWith(msg);
	document.getElementById('lr-sync-save').addEventListener('click', async () => {
		let regFields;
		try { regFields = JSON.stringify(fields.collect()); } catch (e) { msg.textContent = e.message; return; }
		const r = await req('/settings', { method: 'PUT', headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' },
			body: JSON.stringify({ remote_url: url.value, default_reg_fields: regFields }) });
		msg.textContent = r.error ? ('Error: ' + r.error) : t('Saved');
	});
	document.getElementById('lr-backfill').addEventListener('click', async () => {
		const d = await req('/backfill-obligations', { method: 'POST', headers: { requesttoken: OC.requestToken } });
		msg.textContent = d.ok ? (d.created + ' ' + t('payments created')) : ('Error: ' + (d.error || ''));
	});

	// --- Auffällige Aktivität ---------------------------------------------
	const sec2 = document.createElement('div');
	sec2.style.marginTop = '24px';
	sec2.append(Object.assign(document.createElement('h3'), { textContent: t('Auffällige Aktivität') }));
	sec2.append(Object.assign(document.createElement('p'), { className: 'settings-hint',
		textContent: t('Nextcloud merkt sich, wenn eine Quelle in kurzer Zeit ungewöhnlich viele verschiedene Familien öffnet. Anmeldungen zählen nicht, ein Anmeldeansturm löst das also nicht aus. Die Website wird nur beobachtet (nie verlangsamt oder gesperrt); ein einzelnes Nextcloud-Konto kann verlangsamt und gesperrt und hier wieder freigegeben werden.') }));

	const onOff = Object.assign(document.createElement('input'), { type: 'checkbox', checked: s.activity_guard !== '0' });
	const onLbl = document.createElement('label'); onLbl.append(onOff, document.createTextNode(' ' + t('Erkennung aktiv')));
	sec2.append(onLbl);

	const numRow = (key, label) => {
		const wrap = document.createElement('p'); wrap.style.margin = '4px 0';
		const inp = Object.assign(document.createElement('input'), { type: 'number', min: '0', value: s[key] || '', style: 'width:6em;margin-left:8px' });
		inp.dataset.key = key;
		wrap.append(Object.assign(document.createElement('span'), { textContent: label }), inp);
		sec2.append(wrap); return inp;
	};
	const inputs = [
		numRow('activity_window_min', t('Zeitfenster (Minuten)')),
		numRow('activity_web_watch', t('Website: nur beobachten ab (Familien)')),
		numRow('activity_user_watch', t('Konto: beobachten ab (Familien)')),
		numRow('activity_user_slow', t('Konto: verlangsamen ab (Familien)')),
		numRow('activity_user_lock', t('Konto: sperren ab (Familien)')),
		numRow('activity_delay_ms', t('Verzögerung (Millisekunden)')),
	];
	const actMsg = document.createElement('span'); actMsg.style.marginLeft = '8px';
	const actSave = Object.assign(document.createElement('button'), { className: 'lr-btn secondary lr-btn-sm', textContent: t('Save') });
	actSave.addEventListener('click', async (e) => {
		e.preventDefault();
		const body = { activity_guard: onOff.checked ? '1' : '0' };
		for (const i of inputs) { body[i.dataset.key] = i.value; }
		const r = await req('/settings', { method: 'PUT', headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
		actMsg.textContent = r.error ? ('Error: ' + r.error) : t('Saved');
	});
	const saveRow = document.createElement('p'); saveRow.append(actSave, actMsg); sec2.append(saveRow);

	const flagsBox = document.createElement('div'); sec2.append(flagsBox);
	const stageName = (st) => st >= 3 ? t('gesperrt') : (st === 2 ? t('verlangsamt') : t('beobachtet'));
	const channelName = (ch) => ch === 'web' ? t('Website') : t('Konto');
	const loadFlags = async () => {
		flagsBox.textContent = '';
		const d = await req('/activity');
		const flags = (d && d.flags) || [];
		if (flags.length === 0) {
			flagsBox.append(Object.assign(document.createElement('p'), { className: 'settings-hint', textContent: t('Zurzeit nichts Auffälliges.') }));
			return;
		}
		for (const f of flags) {
			const row = document.createElement('p'); row.style.margin = '4px 0';
			row.append(document.createTextNode(`${channelName(f.channel)} ${f.channel === 'user' ? f.actor : ''} – ${stageName(f.stage)} (${f.current} ${t('Familien im Zeitfenster')})`));
			if (f.locked) {
				const btn = Object.assign(document.createElement('button'), { className: 'lr-btn secondary lr-btn-sm', textContent: t('Freigeben'), style: 'margin-left:8px' });
				btn.addEventListener('click', async (e) => {
					e.preventDefault();
					await req('/activity/clear', { method: 'POST', headers: { requesttoken: OC.requestToken, 'Content-Type': 'application/json' }, body: JSON.stringify({ channel: f.channel, actor: f.actor }) });
					loadFlags();
				});
				row.append(btn);
			}
			flagsBox.append(row);
		}
	};
	form.append(sec2);
	loadFlags();
})();

})();
