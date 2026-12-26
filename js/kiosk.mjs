/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Kiosk of an event inside Nextcloud: tab with balances and bookings, settings
 * with the products. Selling happens on a page of its own, see kasse.mjs.
 */
const { h, put, toast, field, checkField, formActions, emptyState, formatMoney, formatDate, lrFigures, lrLocale } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const money = (cents) => formatMoney(cents / 100);
const tillUrl = (e) => OC.generateUrl('/apps/leiterrunde_veranstaltungen/kasse/') + '?event=' + e.id;
const KINDS = { purchase: _t('Purchase'), deposit: _t('Paid in'), payout: _t('Paid out') };

/** What the till stored in this browser: number of unsent bookings. Data of past events is removed. */
async function unsentHere() {
	if (!window.indexedDB?.databases || !(await indexedDB.databases()).some(d => d.name === 'leiterrunde-kasse')) return 0;
	const wait = (req) => new Promise((resolve, reject) => { req.onsuccess = () => resolve(req.result); req.onerror = () => reject(req.error); });
	const db = await wait(indexedDB.open('leiterrunde-kasse'));
	try {
		const tx = db.transaction(['state', 'ops'], 'readwrite');
		const [states, ops] = await Promise.all([wait(tx.objectStore('state').getAll()), wait(tx.objectStore('ops').getAll())]);
		const d = new Date(), today = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
		const open = ops.filter(o => !o.done);
		for (const s of states) if (s.keep_until < today && !open.some(o => o.event_id === s.event_id)) tx.objectStore('state').delete(s.event_id);
		return open.length;
	} finally {
		db.close();
	}
}
unsentHere().then((count) => {
	if (count) toast(_n('%n kiosk booking on this laptop is not in Nextcloud yet. Open the kiosk before you log out.', '%n kiosk bookings on this laptop are not in Nextcloud yet. Open the kiosk before you log out.', count));
}).catch(() => {});

async function tab(c, { e, api }) {
	const [state, bookings] = await Promise.all([api('/events/' + e.id + '/kiosk'), api('/events/' + e.id + '/kiosk/bookings')]);
	const names = new Map(state.children.map(x => [x.id, x.name]));
	const table = h('div', {}), log = h('div', {});
	const children = [...state.children].sort((a, b) => a.name.localeCompare(b.name, lrLocale()));
	put(table, children.length ? h('table', { class: 'lr-table' },
		h('thead', {}, h('tr', {}, h('th', {}, _t('Child')), h('th', { class: 'num' }, _t('Money left')), h('th', { class: 'num' }, _t('Spent today')))),
		h('tbody', {}, ...children.map(x => h('tr', {},
			h('td', {}, h('button', { class: 'lr-link', type: 'button', onclick: () => showLog(x) }, x.name), x.active ? null : [' ', h('span', { class: 'lr-badge cancelled' }, _t('Not registered any more'))]),
			h('td', { class: 'num' }, money(x.balance)), h('td', { class: 'num' }, money(x.spent))))))
		: emptyState(_t('No confirmed registrations yet.')));
	const drawLog = (rows, child) => put(log,
		child ? h('p', {}, h('strong', {}, child.name), ' ', h('button', { class: 'lr-link', type: 'button', onclick: () => drawLog(bookings) }, _t('Show all'))) : null,
		rows.length ? h('table', { class: 'lr-table' },
			h('thead', {}, h('tr', {}, h('th', {}, _t('Time')), h('th', {}, _t('Child')), h('th', {}, _t('Booking')), h('th', { class: 'num' }, _t('Amount')), h('th', {}, _t('By')))),
			h('tbody', {}, ...rows.map(b => { const at = new Date((b.offline_at ?? b.created_at) * 1000); return h('tr', {},
				h('td', {}, formatDate(b.day) + ', ' + at.toLocaleTimeString(lrLocale(), { hour: '2-digit', minute: '2-digit' }), b.offline_at ? h('div', { class: 'lr-small lr-muted' }, _t('without internet')) : null),
				h('td', {}, names.get(b.registration_id) || _t('Registration {id}', { id: b.registration_id })),
				h('td', {}, (b.reverses_id ? _t('Taken back') + ': ' : '') + (b.items.length ? b.items.map(i => i.quantity + ' × ' + i.name).join(', ') : KINDS[b.kind]),
					b.reversed ? h('div', { class: 'lr-small lr-muted' }, _t('Taken back later')) : null),
				h('td', { class: 'num' }, money(b.amount)), h('td', {}, b.created_by)); }))) : emptyState(_t('No bookings yet.')),
		rows.length >= 200 ? h('p', { class: 'lr-small lr-muted' }, _t('Only the last 200 bookings are shown. Click a child to see theirs.')) : null);
	const showLog = async (child) => {
		try { drawLog(await api('/events/' + e.id + '/kiosk/bookings?registration_id=' + child.id), child); log.scrollIntoView({ block: 'nearest' }); } catch (er) { toast(er.message); }
	};
	drawLog(bookings);
	const card = (title, ...children) => h('section', { class: 'lr-eventcard' }, h('h2', {}, title), ...children);
	const unsent = await unsentHere().catch(() => 0);
	put(c,
		unsent ? h('p', { class: 'lr-eventerror' }, _n('%n booking is only on this laptop. Open the kiosk to send it.', '%n bookings are only on this laptop. Open the kiosk to send them.', unsent)) : null,
		h('p', {}, h('a', { class: 'lr-btn', href: tillUrl(e) }, _t('Open kiosk'))),
		state.today < state.start || state.today > state.end ? h('p', { class: 'lr-muted lr-kiosk-closed' }, _t('Today is not a day of the event. In the kiosk you choose the day the sales count for.')) : null,
		lrFigures([
			{ label: _t('Paid in'), value: money(state.totals.deposit) }, { label: _t('Sold'), value: money(state.totals.purchase) },
			{ label: _t('Paid out'), value: money(state.totals.payout) }, { label: _t('Still belongs to the children'), value: money(state.totals.balance) },
		]),
		card(_t('Balances'), table), card(_t('Bookings'), log));
}

const EMOJIS = [...'🍦🍫🍬🍭🍪🍩🧁🍿🥨🍟🌭🍕🥪🍎🍌🍉🥤🧃💧☕🍵🥛📮🧢👕🧦🔦🔋🧴🪥🧼🩹🎈🎁🃏🎲⚽🏓📿🔑🖊📓⭐'];
const PHOTO_SIZE = 200;

/** Cut to a square and made small, so that the laptop can keep all photos for selling offline. */
async function smallPhoto(file) {
	let image;
	try { image = await createImageBitmap(file); } catch { throw new Error(_t('This picture cannot be used')); }
	const side = Math.min(image.width, image.height), canvas = h('canvas', { width: PHOTO_SIZE, height: PHOTO_SIZE }), pen = canvas.getContext('2d');
	pen.fillStyle = '#fff'; // JPEG knows no transparency
	pen.fillRect(0, 0, PHOTO_SIZE, PHOTO_SIZE);
	pen.drawImage(image, (image.width - side) / 2, (image.height - side) / 2, side, side, 0, 0, PHOTO_SIZE, PHOTO_SIZE);
	return canvas.toDataURL('image/jpeg', 0.75);
}

/** Button with the picture of a product, and what it opens. */
function picturePicker(value) {
	const changed = () => panel.dispatchEvent(new Event('input', { bubbles: true }));
	const show = () => put(button, !value ? h('span', { class: 'lr-small' }, _t('Picture')) : value.startsWith('data:') ? h('img', { src: value, alt: '' }) : value);
	const set = (v) => { value = v; show(); panel.hidden = true; button.setAttribute('aria-expanded', 'false'); button.focus(); changed(); };
	const file = h('input', { type: 'file', accept: 'image/*', hidden: true, onchange: async () => {
		try { if (file.files[0]) set(await smallPhoto(file.files[0])); } catch (er) { toast(er.message); }
		file.value = '';
	} });
	const panel = h('div', { class: 'lr-product-pictures' }, ...EMOJIS.map(x => h('button', { type: 'button', class: 'lr-product-emoji', onclick: () => set(x) }, x)),
		h('button', { type: 'button', class: 'lr-btn quiet', onclick: () => file.click() }, _t('Upload photo')), file,
		h('button', { type: 'button', class: 'lr-btn quiet', onclick: () => set(null) }, _t('No picture')));
	const button = h('button', { type: 'button', class: 'lr-product-picture', 'aria-label': _t('Choose picture'), 'aria-expanded': 'false', onclick: () => {
		panel.hidden = !panel.hidden;
		button.setAttribute('aria-expanded', String(!panel.hidden));
	} });
	panel.hidden = true;
	show();
	return { button, panel, get: () => value };
}

async function settings(c, { e, api }) {
	const data = await api('/events/' + e.id + '/kiosk/settings');
	const on = h('input', { type: 'checkbox' });
	on.checked = data.enabled;
	const euros = (cents) => (cents === null || cents === undefined ? '' : (cents / 100).toFixed(2));
	const price = (value, attrs = {}) => h('input', { type: 'number', step: '0.01', min: '0', inputmode: 'decimal', value, ...attrs });
	const limit = price(euros(data.daily_limit));
	const rows = h('div', {});
	const add = (p = {}) => {
		const name = h('input', { value: p.name || '', maxlength: 100, placeholder: _t('e.g. ice cream') }), cost = price(euros(p.price)), active = h('input', { type: 'checkbox' });
		active.checked = p.active === undefined || !!p.active;
		const picture = picturePicker(p.picture || null);
		const row = h('div', { class: 'lr-ticket lr-product' }, picture.button, h('label', { class: 'lr-ticket-name' }, h('span', { class: 'lr-small lr-muted' }, _t('Product')), name),
			h('label', {}, h('span', { class: 'lr-small lr-muted' }, _t('Price (EUR)')), cost), checkField(_t('For sale'), active),
			h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => { row.remove(); rows.dispatchEvent(new Event('input', { bubbles: true })); } }, _t('Remove')), picture.panel);
		row._collect = () => {
			if (!name.value.trim() && cost.value === '') return null;
			if (!name.value.trim() || !(+cost.value > 0)) throw new Error(_t('Every product needs a name and a price'));
			return { id: p.id || 0, name: name.value.trim(), price: Math.round(+cost.value * 100), active: active.checked, picture: picture.get() };
		};
		rows.append(row);
		return name;
	};
	(data.products.length ? data.products : [{}]).forEach(add);
	const group = (title, ...children) => h('section', { class: 'lr-settings-group' }, title ? h('h4', {}, title) : null, ...children);
	const save = async (ev) => {
		const btn = ev.currentTarget;
		btn.disabled = true;
		try {
			const products = [...rows.children].map(r => r._collect()).filter(Boolean);
			await api('/events/' + e.id + '/kiosk', { method: 'PUT', json: { enabled: on.checked, daily_limit: limit.value === '' ? null : Math.round(+limit.value * 100), products } });
			toast(_t('Saved'), false);
			window.dispatchEvent(new HashChangeEvent('hashchange')); // draws the page again, with or without the tab
		} catch (er) { toast(er.message); btn.disabled = false; }
	};
	put(c, h('div', { class: 'lr-settings' },
		group(null, checkField(_t('This event has a kiosk'), on)),
		group(_t('Daily limit'), h('div', { class: 'lr-formgrid' }, field(_t('Per child and day (EUR)'), limit, 4, _t('Leave empty for no limit.')))),
		group(_t('Products'), rows, h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => add().focus() }, _t('Add product'))),
		formActions(h('button', { class: 'lr-btn', type: 'button', onclick: save }, _t('Save')))));
}

/** For the to-do list: money that still has to go back to the families after the event. */
async function unpaidCount(e, api) {
	return (await api('/events/' + e.id + '/kiosk')).children.filter(x => x.balance !== 0).length;
}

window.LeiterrundeKiosk = { tab, settings, unpaidCount };
