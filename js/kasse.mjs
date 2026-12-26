/* SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The till of an event: a page of its own that also works without internet.
 *
 * What the server knows (`state`) and what still has to be sent (`ops`) lie in
 * the IndexedDB of the browser. The screen shows both together, see project().
 * Every booking has a random id, and the server books each id only once. So
 * whenever an answer gets lost, the same booking can simply be sent again.
 */

/* ---- Calculating: no browser needed, tested in tests/kasse.test.mjs ---- */

export const localDay = (d = new Date()) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');

/** "2,50", "2.5" or "3" in cents, null if it is no amount. */
export function parseCents(text) {
	const m = /^(\d{1,5})(?:[.,](\d{1,2}))?$/.exec(String(text).trim());
	return m ? +m[1] * 100 + +(m[2] || '0').padEnd(2, '0') : null;
}

/** The later one: a laptop whose clock is slow must not fall back to yesterday. */
export const dayOf = (state, now = new Date()) => { const local = localDay(now); return state.today > local ? state.today : local; };

/** The days on which the kiosk is open. Empty for a state from before 0.0.32. */
export function openDays(state) {
	const days = [];
	if (!state.start) return days;
	const d = new Date(state.start + 'T00:00:00');
	while (localDay(d) <= state.end && days.length < 60) { days.push(localDay(d)); d.setDate(d.getDate() + 1); }
	return days;
}

/** The day to sell on: the chosen one, else today, else the day of the event that is closest to today. */
export function saleDay(state, today, chosen = null) {
	const days = openDays(state);
	if (!days.length || days.includes(chosen)) return days.length ? chosen : today;
	return days.includes(today) ? today : (today < days[0] ? days[0] : days.at(-1));
}

const bookingKey = (requestId, registrationId) => requestId + '/' + registrationId;

/** The state of the server plus everything that is not part of it yet. */
export function project(state, ops, day) {
	const children = new Map(state.children.map(c => [c.id, { ...c, spent: state.spent_days ? (state.spent_days[day]?.[c.id] ?? 0) : (state.today === day ? c.spent : 0), limit: state.daily_limit, special: false }]));
	const limits = new Map(state.limits.map(l => [l.day + '/' + l.registration_id, { day: l.day, registration_id: l.registration_id, amount: l.amount }]));
	const recent = state.recent.filter(b => !b.reverses_id).map(b => ({ ...b, sent: true }));
	const known = new Set(state.recent.filter(b => !b.reverses_id).map(b => bookingKey(b.request_id, b.registration_id)));
	const byKey = () => new Map(recent.map(b => [bookingKey(b.request_id, b.registration_id), b]));
	const change = (id, kind, amount, on) => {
		const c = children.get(id);
		if (!c) return;
		c.balance += amount;
		if (kind === 'purchase' && on === day) c.spent -= amount;
	};
	for (const op of ops) {
		if (op.error) continue;
		const b = op.body;
		if (op.type === 'limits') {
			for (const id of b.registration_ids) {
				const key = b.day + '/' + id;
				if (b.mode === 'usual') limits.delete(key);
				else limits.set(key, { day: b.day, registration_id: id, amount: b.mode === 'none' ? null : b.amount });
			}
			continue;
		}
		if (op.type === 'reversals') {
			const target = byKey().get(bookingKey(b.request_id, b.registration_id));
			if (target?.reversed) continue; // the server already has it
			if (target) target.reversed = true;
			change(b.registration_id, op.undo.kind, -op.undo.amount, op.undo.day);
			continue;
		}
		const entries = op.type === 'purchases' ? [{ registration_id: b.registration_id, amount: -b.total }]
			: b.entries.map(e => ({ registration_id: e.registration_id, amount: b.kind === 'payout' ? -e.amount : e.amount }));
		const kind = op.type === 'purchases' ? 'purchase' : b.kind;
		for (const e of entries) {
			// The answer got lost, but the booking had arrived.
			if (known.has(bookingKey(b.request_id, e.registration_id))) continue;
			change(e.registration_id, kind, e.amount, op.day);
			recent.unshift({ request_id: b.request_id, registration_id: e.registration_id, kind, amount: e.amount, day: op.day, items: b.items || [], at: op.at, reversed: false, sent: !!op.done });
		}
	}
	for (const l of limits.values()) {
		const c = l.day === day ? children.get(l.registration_id) : null;
		if (c) Object.assign(c, { limit: l.amount, special: true });
	}
	return {
		children,
		limits: [...limits.values()].filter(l => l.day >= day).sort((a, b) => a.day.localeCompare(b.day)),
		recent: recent.sort((a, b) => (b.at ?? b.offline_at ?? b.created_at) - (a.at ?? a.offline_at ?? a.created_at)),
	};
}

/** What the child can still spend today: money and limit together. */
export const spendable = (c) => Math.max(0, c.limit === null ? c.balance : Math.min(c.balance, c.limit - c.spent));

/** Why a purchase is not possible: null, 'inactive', 'balance' or 'limit'. The server checks the same. */
export function refusal(c, total) {
	if (!c.active) return 'inactive';
	if (total > c.balance) return 'balance';
	return c.limit !== null && total > c.limit - c.spent ? 'limit' : null;
}

/** Why one more of this product does not fit any more. Without a child nothing is known yet. */
export const refusesMore = (c, total, price) => (c ? refusal(c, total + price) : null);

/* ---- Storing ---- */

const DB = 'leiterrunde-kasse';

function openDb() {
	return new Promise((resolve, reject) => {
		const req = indexedDB.open(DB, 1);
		req.onupgradeneeded = () => {
			req.result.createObjectStore('state', { keyPath: 'event_id' });
			req.result.createObjectStore('ops', { keyPath: 'key', autoIncrement: true });
		};
		req.onsuccess = () => resolve(req.result);
		req.onerror = () => reject(req.error);
		req.onblocked = () => reject(new Error('blocked'));
	});
}

/** Resolves when the data is on the disk, not only in the memory: the battery may be empty the next second. */
function write(db, fn) {
	return new Promise((resolve, reject) => {
		const tx = db.transaction(['state', 'ops'], 'readwrite', { durability: 'strict' });
		fn(tx.objectStore('state'), tx.objectStore('ops'));
		tx.oncomplete = () => resolve();
		tx.onerror = tx.onabort = () => reject(tx.error);
	});
}

const readAll = (db, store) => new Promise((resolve, reject) => {
	const req = db.transaction(store).objectStore(store).getAll();
	req.onsuccess = () => resolve(req.result);
	req.onerror = () => reject(req.error);
});

/* ---- The page ---- */

async function start() {
	const config = JSON.parse(document.getElementById('kasse-config').textContent);
	const root = document.getElementById('kasse');
	const eventId = +new URLSearchParams(location.search).get('event');
	const fill = (text, vars) => String(text).replace(/\{(\w+)\}/g, (all, k) => (k in vars ? vars[k] : all));
	const t = (text, vars = {}) => fill(config.texts[text] ?? text, vars);
	const n = (one, many, count, vars = {}) => {
		const forms = config.texts['_' + one + '_::_' + many + '_'] || [one, many];
		return fill(forms[count === 1 ? 0 : 1].replace('%n', count), vars);
	};
	const locale = document.documentElement.lang || 'de';
	const money = (cents) => new Intl.NumberFormat(locale, { style: 'currency', currency: 'EUR' }).format(cents / 100);
	const showDay = (day) => new Date(day + 'T00:00:00').toLocaleDateString(locale, { weekday: 'short', day: '2-digit', month: '2-digit' });
	const h = (tag, attrs, ...children) => {
		const el = document.createElement(tag);
		for (const [k, v] of Object.entries(attrs || {})) {
			if (v === null || v === undefined || v === false) continue;
			if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
			else el.setAttribute(k, v === true ? '' : v);
		}
		el.append(...children.flat().filter(c => c !== null && c !== undefined && c !== false));
		return el;
	};
	const button = (label, onclick, attrs = {}) => h('button', { type: 'button', onclick, ...attrs }, label);
	const stop = (title, text, ...more) => root.replaceChildren(h('main', { class: 'stop' }, h('h1', {}, title), h('p', {}, text), ...more));
	const overview = config.app + '#/detail/' + eventId;

	let db;
	try {
		db = await openDb();
	} catch {
		stop(t('The kiosk cannot store anything on this laptop'), t('Without storage, sales could get lost. Do not use a private window, and check whether the disk is full.'));
		return;
	}
	db.onversionchange = () => { /* stays open: signing out elsewhere must not delete unsent sales under our feet */ };

	// Two tills in two tabs would not know about each other's unsent sales.
	if (navigator.locks) {
		const mine = await new Promise((resolve) => {
			navigator.locks.request('leiterrunde-kasse', { ifAvailable: true }, (lock) => {
				resolve(!!lock);
				return lock ? new Promise(() => {}) : null; // held until the page closes
			});
		});
		if (!mine) {
			stop(t('The kiosk is already open'), t('It is open in another tab or window of this laptop. Please continue there.'), button(t('Check again'), () => location.reload()));
			return;
		}
	}
	navigator.storage?.persist?.().catch(() => {});
	let offlineReady = false;
	if (navigator.serviceWorker) {
		navigator.serviceWorker.register(config.worker).then(() => navigator.serviceWorker.ready).then(() => { offlineReady = true; drawStatus(); }).catch(() => {});
	}

	/* ---- Data ---- */

	const ui = { tab: 'sell', day: null, q: '', child: null, cart: new Map(), picked: new Set(), busy: false, last: null };
	let state = null, ops = [], view = null;
	let link = 'connecting'; // connecting, online, offline, login
	let token = null;
	const unsent = () => ops.filter(o => !o.done && !o.error);

	const load = async () => {
		const states = await readAll(db, 'state');
		const all = await readAll(db, 'ops');
		// Forget events that are over, but never something that was not sent.
		const over = states.filter(s => s.event_id !== eventId && s.keep_until < localDay() && !all.some(o => o.event_id === s.event_id && !o.done));
		if (over.length) await write(db, (s, o) => { for (const x of over) { s.delete(x.event_id); for (const op of all) if (op.event_id === x.event_id) o.delete(op.key); } });
		state = states.find(s => s.event_id === eventId) || null;
		ops = all.filter(o => o.event_id === eventId);
	};
	const recalc = () => { view = state ? project(state, ops, ui.tab === 'sell' ? sellingOn() : dayOf(state)) : null; };
	const sellingOn = () => saleDay(state, dayOf(state), ui.day);

	/** Failure: `link` is 'offline' or 'login', or null if the server refused the request itself. */
	class CallError extends Error {
		constructor(message, link = null) { super(message); this.link = link; }
	}
	const NO_ANSWER = () => new CallError(t('No connection to Nextcloud'), 'offline');

	async function request(url, options = {}) {
		const ctrl = new AbortController();
		const timer = setTimeout(() => ctrl.abort(), 8000);
		try {
			const res = await fetch(url, { ...options, signal: ctrl.signal, cache: 'no-store', headers: { Accept: 'application/json', ...options.headers } });
			// Guest networks like to answer with a web page of their own.
			const isJson = (res.headers.get('content-type') || '').includes('json');
			return { status: res.status, data: isJson ? await res.json() : null };
		} catch {
			throw NO_ANSWER();
		} finally {
			clearTimeout(timer);
		}
	}

	async function call(method, path, json, retry = true) {
		if (token === null) {
			const answer = await request(config.token);
			if (!answer.data?.token) throw NO_ANSWER();
			token = answer.data.token;
		}
		const { status, data } = await request(config.api + '/events/' + eventId + path, {
			method, headers: { requesttoken: token, ...(json ? { 'Content-Type': 'application/json' } : {}) }, body: json ? JSON.stringify(json) : undefined,
		});
		if (status === 412 && retry) { token = null; return call(method, path, json, false); } // after a new login
		if (status === 401 || status === 412) { token = null; throw new CallError(t('Your login has expired'), 'login'); }
		if (data === null || status >= 500 || status === 429) throw NO_ANSWER();
		if (status >= 400) throw new CallError(data.error || data.message || t('Error {status}', { status }));
		return data;
	}

	const send = (op, offline) => {
		const when = !offline ? {} : (op.type === 'limits' ? { offline: true } : { day: op.day, sold_at: op.at });
		return call(op.type === 'limits' ? 'PUT' : 'POST', '/kiosk/' + op.type, { ...op.body, ...when });
	};

	/** One after the other, so that a state never misses a booking that was sent before it. */
	let queue = Promise.resolve();
	const inTurn = (fn) => { const run = queue.then(fn); queue = run.catch(() => {}); return run; };

	/** Photos are only fetched if one is missing. Without them the till works as well, so a failure does not matter. */
	async function photosFor(fresh) {
		const known = state?.photos || {};
		const keys = fresh.products.filter(p => p.picture?.startsWith('photo:')).map(p => p.picture.slice(6));
		if (keys.every(k => known[k])) return Object.fromEntries(keys.map(k => [k, known[k]]));
		try { return await call('GET', '/kiosk/photos'); } catch { return known; }
	}

	async function syncNow() {
		try {
			for (const op of unsent()) {
				try {
					await send(op, true);
					op.done = true;
				} catch (er) {
					if (er.link) throw er;
					op.error = er.message; // stays on the list until somebody looks at it
				}
				await write(db, (_, o) => o.put(op));
			}
			const fresh = await call('GET', '/kiosk');
			fresh.photos = await photosFor(fresh);
			const done = ops.filter(o => o.done);
			await write(db, (s, o) => { s.put(fresh); for (const op of done) o.delete(op.key); });
			state = fresh;
			ops = ops.filter(o => !o.done);
			link = 'online';
		} catch (er) {
			if (!er.link) throw er;
			link = er.link;
		}
	}
	let fatal = null;
	const sync = () => inTurn(async () => {
		try { await syncNow(); fatal = null; } catch (er) { fatal = er.message; if (link === 'connecting') link = 'online'; }
		recalc();
		draw();
	});

	const store = (op) => {
		return new Promise((resolve, reject) => {
			const tx = db.transaction('ops', 'readwrite', { durability: 'strict' });
			const req = tx.objectStore('ops').add(op);
			tx.oncomplete = () => { op.key = req.result; ops.push(op); resolve(); };
			tx.onerror = tx.onabort = () => reject(tx.error);
		});
	};

	/** Book something: at once if there is a connection, otherwise on the laptop. Resolves to true if it was sent. */
	const perform = (type, body, extra = {}) => inTurn(async () => {
		const op = { event_id: eventId, type, body, day: dayOf(state), at: Math.floor(Date.now() / 1000), done: false, error: null, ...extra };
		if (link === 'online' && !unsent().length) {
			try {
				await send(op, false);
				op.done = true;
			} catch (er) {
				if (!er.link) { await syncNow().catch(() => {}); recalc(); draw(); throw er; } // refused: show why, with fresh numbers
				link = er.link;
			}
		}
		await store(op);
		if (op.done) await syncNow().catch(() => {});
		recalc();
		return op.done;
	});

	const newId = () => [...crypto.getRandomValues(new Uint8Array(16))].map(b => b.toString(16).padStart(2, '0')).join('');

	/* ---- Screen ---- */

	const label = (c) => c.name + (([...view.children.values()].filter(o => o.name === c.name).length > 1) ? ' (' + t('No. {id}', { id: c.id }) + ')' : '');
	const sorted = () => [...view.children.values()].sort((a, b) => a.name.localeCompare(b.name, locale));
	const nameOf = (id) => { const c = view.children.get(id); return c ? label(c) : t('Registration {id}', { id }); };

	const status = h('div', { class: 'status', role: 'status' });
	const tabs = h('div', { class: 'tabs', role: 'group', 'aria-label': t('View') });
	const body = h('main', {});
	const notice = h('div', { class: 'notice', role: 'status', hidden: true });
	const say = (text, { error = false, action = null } = {}) => {
		notice.className = 'notice' + (error ? ' error' : '');
		notice.replaceChildren(h('span', {}, text), ...(action ? [action] : []), button('×', () => { notice.hidden = true; }, { class: 'close', 'aria-label': t('Close') }));
		notice.hidden = false;
		clearTimeout(noticeTimer);
		if (!error) noticeTimer = setTimeout(() => { notice.hidden = true; }, 10000);
	};
	let noticeTimer = null;

	const run = async (fn) => {
		if (ui.busy) return; // a double click
		ui.busy = true;
		document.body.classList.add('busy');
		try { await fn(); } catch (er) { say(er.message || String(er), { error: true }); }
		ui.busy = false;
		document.body.classList.remove('busy');
		draw();
	};

	function ask(title, content, actions) {
		const dialog = h('dialog', { 'aria-label': title });
		const close = () => { dialog.close(); dialog.remove(); };
		dialog.addEventListener('close', () => dialog.remove());
		dialog.append(h('h2', {}, title), ...content, h('div', { class: 'actions' }, ...actions.map(([text, fn, cls]) => button(text, () => { close(); fn?.(); }, { class: cls || '' }))));
		document.body.append(dialog);
		dialog.showModal();
	}

	function drawStatus() {
		const waiting = unsent().length, failed = ops.filter(o => o.error).length;
		const texts = {
			connecting: [t('Connecting …'), ''], online: [t('Connected'), 'ok'], offline: [t('No internet'), 'warn'], login: [t('Your login has expired'), 'warn'],
		};
		const [text, cls] = fatal ? [fatal, 'bad'] : texts[link];
		status.replaceChildren(...[
			h('span', { class: 'dot ' + cls, title: text }), h('span', { class: cls === 'ok' ? 'unseen' : '' }, text),
			link === 'login' ? h('a', { class: 'button', href: config.login, target: '_blank', rel: 'noopener' }, t('Log in')) : null,
			waiting || failed ? button(failed ? t('{n} not accepted', { n: failed }) : n('%n booking not sent yet', '%n bookings not sent yet', waiting), showUnsent, { class: failed ? 'bad' : '' }) : null,
			!offlineReady && link !== 'online' && link !== 'connecting' ? h('span', { class: 'bad' }, t('Do not reload the page')) : null,
		].filter(Boolean));
	}

	const describe = (o) => {
		const b = o.body;
		if (o.type === 'purchases') return nameOf(b.registration_id) + ': ' + b.items.map(i => i.quantity + ' × ' + i.name).join(', ') + ', ' + money(b.total);
		if (o.type === 'money') return (b.kind === 'payout' ? t('Paid out') : t('Paid in')) + ': ' + b.entries.map(e => nameOf(e.registration_id) + ' ' + money(e.amount)).join(', ');
		if (o.type === 'reversals') return t('Taken back') + ': ' + nameOf(b.registration_id) + ', ' + money(Math.abs(o.undo.amount));
		return t('Limit on {day}', { day: showDay(b.day) }) + ': ' + b.registration_ids.map(nameOf).join(', ');
	};
	function showUnsent() {
		const list = ops.filter(o => !o.done);
		ask(t('Not in Nextcloud yet'), [
			h('p', {}, t('These bookings are only on this laptop. Do not log out of Nextcloud and do not clear the browser data until they are sent.')),
			h('ul', { class: 'plain' }, ...list.map(o => h('li', {}, h('div', {}, describe(o)), o.error ? h('div', { class: 'bad' }, o.error, ' ',
				button(t('Discard'), (ev) => {
					const row = ev.target.closest('li');
					if (!ev.target.dataset.sure) { ev.target.dataset.sure = '1'; ev.target.textContent = t('Really discard? It will be gone.'); return; }
					inTurn(async () => { await write(db, (_, s) => s.delete(o.key)); ops = ops.filter(x => x !== o); recalc(); row.remove(); draw(); });
				}, { class: 'quiet' })) : null))),
		], [[t('Close')], ...(list.some(o => o.error) ? [[t('Try again'), async () => {
			for (const o of ops) o.error = null;
			await write(db, (_, s) => { for (const o of ops) s.put(o); });
			sync();
		}]] : []), [t('Send now'), sync, 'primary']]);
	}

	const matches = (c) => c.name.toLocaleLowerCase(locale).includes(ui.q.trim().toLocaleLowerCase(locale));
	const searchField = (onEnter) => h('input', { type: 'search', placeholder: t('Search child …'), 'aria-label': t('Search child …'), value: ui.q, autocomplete: 'off',
		oninput: (ev) => { ui.q = ev.target.value; drawLists(); }, onkeydown: (ev) => { if (ev.key === 'Enter') onEnter?.(); } });
	let drawLists = () => {};

	/* Selling */

	const cartLines = () => state.products.filter(p => ui.cart.has(p.id)).map(p => ({ product_id: p.id, name: p.name, price: p.price, quantity: ui.cart.get(p.id) }));
	const cartTotal = () => cartLines().reduce((sum, l) => sum + l.price * l.quantity, 0);

	/** Which day the sales count for. It must be impossible to overlook if that is not today. */
	function dayBar() {
		const days = openDays(state), today = dayOf(state), on = sellingOn();
		if (!days.length) return null;
		const set = (day) => { ui.day = day === today ? null : day; recalc(); draw(true); };
		const select = h('select', { id: 'sale-day', onchange: (ev) => set(ev.target.value) }, ...days.map(d => h('option', { value: d, selected: d === on }, showDay(d) + (d === today ? ' (' + t('today') + ')' : ''))));
		return h('div', { class: 'daybar' + (on === today ? '' : ' other') }, h('label', { for: 'sale-day' }, t('Selling for')), select,
			on === today ? null : h('strong', { role: 'alert' }, days.includes(today) ? t('This is not today.') : t('Today, {day}, is not a day of the event.', { day: showDay(today) })),
			on !== today && days.includes(today) ? button(t('Back to today'), () => set(today)) : null);
	}

	function sellView() {
		const isToday = sellingOn() === dayOf(state);
		const people = h('ul', { class: 'people' }), cart = h('section', { class: 'cart', 'aria-label': t('Purchase') }), goods = h('div', { class: 'goods' });
		const pick = (c) => { ui.child = c.id; ui.q = ''; search.value = ''; drawLists(); };
		const search = searchField(() => { const hit = sorted().find(c => c.active && matches(c)); if (hit && ui.q.trim()) pick(hit); });
		const products = state.products.filter(p => p.active);
		const add = (id, by) => { const q = Math.min(99, (ui.cart.get(id) || 0) + by); q > 0 ? ui.cart.set(id, q) : ui.cart.delete(id); drawCart(); };
		const tiles = products.map(p => ({ p, el: button([picture(p), h('span', {}, p.name), h('strong', {}, money(p.price))], () => add(p.id, 1)) }));
		goods.append(...(tiles.length ? tiles.map(x => x.el) : [h('p', {}, t('There are no products yet. Add them in the event under "Settings", "Kiosk".'))]));

		const book = () => run(async () => {
			const c = view.children.get(ui.child), total = cartTotal(), lines = cartLines();
			const day = sellingOn();
			await perform('purchases', { registration_id: c.id, items: lines, total, request_id: newId(), sale_day: day }, { day });
			ui.cart.clear();
			ui.child = null;
			const done = view.recent.find(b => b.registration_id === c.id && b.kind === 'purchase');
			say(t('{name}: {amount} booked, {left} left.', { name: label(c), amount: money(total), left: money(view.children.get(c.id)?.balance ?? 0) }),
				{ action: done ? button(t('Undo'), () => undo(done)) : null });
		});
		const drawCart = () => {
			const c = view.children.get(ui.child) || null, lines = cartLines(), total = cartTotal();
			const why = c && total ? refusal(c, total) : null;
			const reason = { inactive: () => t('Does not take part any more.'), balance: () => t('Only {amount} left.', { amount: money(c.balance) }),
				limit: () => t('Daily limit: only {amount} more today.', { amount: money(Math.max(0, c.limit - c.spent)) }) };
			if (!isToday) reason.limit = () => t('Daily limit: only {amount} more on this day.', { amount: money(Math.max(0, c.limit - c.spent)) });
			let limited = why === 'limit';
			for (const { p, el } of tiles) {
				const no = refusesMore(c, total, p.price);
				el.disabled = !!no;
				limited ||= no === 'limit';
			}
			const priceOf = new Map(state.products.map(p => [p.id, p.price]));
			cart.replaceChildren(...[
				c ? h('h2', {}, label(c)) : h('h2', { class: 'muted' }, t('Choose a child')),
				c ? h('dl', {}, h('dt', {}, t('Money left')), h('dd', { class: c.balance < 0 ? 'bad' : '' }, money(c.balance)),
					h('dt', {}, isToday ? t('Still possible today') : t('Still possible on this day')), h('dd', {}, money(spendable(c)))) : null,
				lines.length ? h('ul', { class: 'lines' }, ...lines.map(l => h('li', {}, h('span', {}, l.name),
					h('span', { class: 'count' }, button('−', () => add(l.product_id, -1), { 'aria-label': t('One less: {name}', { name: l.name }) }), h('b', {}, String(l.quantity)),
						button('+', () => add(l.product_id, 1), { disabled: !!refusesMore(c, total, priceOf.get(l.product_id)), 'aria-label': t('One more: {name}', { name: l.name }) })),
					h('span', { class: 'num' }, money(l.price * l.quantity))))) : null,
				why ? h('p', { class: 'bad', role: 'alert' }, reason[why]()) : null,
				limited && state.may_manage && sellingOn() >= dayOf(state) ? button(isToday ? t('Change limit for today') : t('Change limit for this day'), () => { ui.picked = new Set([c.id]); ui.limitDay = sellingOn(); ui.tab = 'money'; recalc(); draw(true); }, { class: 'quiet' }) : null,
				button(total ? t('Book {amount}', { amount: money(total) }) : t('Book purchase'), book, { class: 'primary big', disabled: !c || !total || !!why }),
				lines.length ? button(t('Empty'), () => { ui.cart.clear(); drawCart(); }, { class: 'quiet' }) : null,
			].filter(Boolean));
		};
		drawLists = () => {
			const hits = sorted().filter(c => c.active && matches(c));
			people.replaceChildren(...hits.map(c => h('li', {}, button([h('span', {}, label(c)), h('span', { class: 'num' + (spendable(c) && spendable(c) >= cartTotal() ? '' : ' muted') }, money(spendable(c)))],
				() => pick(c), { 'aria-pressed': String(ui.child === c.id) }))), ...(hits.length ? [] : [h('li', { class: 'muted' }, t('Nothing found.'))]));
			drawCart();
		};
		drawLists();
		const bar = dayBar();
		body.replaceChildren(...(bar ? [bar] : []), h('div', { class: 'sell' }, h('section', { class: 'pick' }, search, people), goods, cart));
		if (!ui.child) search.focus();
	}

	const picture = (p) => {
		if (!p.picture) return null;
		const photo = p.picture.startsWith('photo:') ? state.photos?.[p.picture.slice(6)] : null;
		if (photo) return h('img', { src: photo, alt: '' });
		return p.picture.startsWith('photo:') ? null : h('span', { class: 'emoji', 'aria-hidden': 'true' }, p.picture);
	};

	const KINDS = { purchase: t('Purchase'), deposit: t('Paid in'), payout: t('Paid out') };
	const undo = (b) => run(async () => {
		const c = view.children.get(b.registration_id);
		if (c && c.balance - b.amount < 0) throw new Error(t('Part of this money is already spent. Take back the purchases first.'));
		await perform('reversals', { request_id: b.request_id, registration_id: b.registration_id }, { undo: { kind: b.kind, amount: b.amount, day: b.day } });
		say(t('Taken back: {name}, {amount}.', { name: nameOf(b.registration_id), amount: money(Math.abs(b.amount)) }));
	});
	const recentList = () => {
		const rows = view.recent.slice(0, 15);
		if (!rows.length) return h('p', { class: 'muted' }, t('No bookings yet.'));
		return h('ul', { class: 'plain' }, ...rows.map(b => h('li', { class: b.reversed ? 'gone' : '' },
			h('span', { class: 'num time' }, new Date((b.at ?? b.offline_at ?? b.created_at) * 1000).toLocaleTimeString(locale, { hour: '2-digit', minute: '2-digit' })),
			h('span', { class: 'what' }, nameOf(b.registration_id), h('small', {}, b.items.length ? b.items.map(i => i.quantity + ' × ' + i.name).join(', ') : KINDS[b.kind], b.sent ? '' : ' · ' + t('not sent yet'))),
			h('span', { class: 'num' }, money(b.amount)),
			b.reversed ? h('small', {}, t('Taken back')) : (b.kind === 'purchase' || state.may_manage ? button(t('Undo'), () => undo(b), { class: 'quiet' }) : null))));
	};

	const recentView = () => { body.replaceChildren(h('div', { class: 'single' }, h('section', { class: 'recent' }, recentList()))); };

	/* Pocket money and limits */

	function moneyView() {
		const rows = h('tbody', {}), count = h('h2', {}), all = h('input', { type: 'checkbox', 'aria-label': t('Select all') });
		const amount = h('input', { inputmode: 'decimal', placeholder: '5,00', autocomplete: 'off', id: 'amount' });
		const days = openDays(state).filter(d => d >= dayOf(state));
		const day = h('input', { type: 'date', value: ui.limitDay || saleDay(state, dayOf(state)), min: days[0] || dayOf(state), max: days.at(-1), id: 'day' });
		ui.limitDay = null;
		const limit = h('input', { inputmode: 'decimal', placeholder: '5,00', autocomplete: 'off', id: 'limit' });
		const chosen = () => sorted().filter(c => ui.picked.has(c.id));
		const need = () => { const list = chosen(); if (!list.length) throw new Error(t('Please select at least one child')); return list; };
		const cents = (input, min) => { const v = parseCents(input.value); if (v === null || v < min) { input.focus(); throw new Error(t('Please enter an amount, for example 5,00')); } return v; };
		const shown = () => sorted().filter(matches);

		const confirmMove = (kind, entries) => {
			const sum = entries.reduce((s, e) => s + e.amount, 0);
			const title = kind === 'deposit' ? n('Pay in for %n child?', 'Pay in for %n children?', entries.length) : n('Subtract money from %n child?', 'Subtract money from %n children?', entries.length);
			ask(title, [
				h('ul', { class: 'plain scroll' }, ...entries.map(e => h('li', {}, h('span', { class: 'what' }, nameOf(e.registration_id)), h('span', { class: 'num' }, money(e.amount))))),
				h('p', { class: 'total' }, h('span', {}, t('Total')), h('strong', {}, money(sum))),
			], [[t('Cancel')], [kind === 'deposit' ? t('Pay in {amount}', { amount: money(sum) }) : t('Subtract {amount}', { amount: money(sum) }), () => run(async () => {
				await perform('money', { kind, entries, request_id: newId() });
				ui.picked.clear();
				say(kind === 'deposit' ? t('{amount} paid in.', { amount: money(sum) }) : t('{amount} subtracted.', { amount: money(sum) }));
			}), 'primary']]);
		};
		const guarded = (fn) => () => { try { fn(); } catch (er) { say(er.message, { error: true }); } };
		const deposit = guarded(() => {
			const list = need(), value = cents(amount, 1), out = list.filter(c => !c.active);
			if (out.length) throw new Error(t('{names} does not take part any more. Only subtracting is possible.', { names: out.map(label).join(', ') }));
			confirmMove('deposit', list.map(c => ({ registration_id: c.id, amount: value })));
		});
		const payout = guarded(() => {
			const list = need(), value = cents(amount, 1);
			const short = list.filter(c => c.balance < value), rest = list.filter(c => c.balance >= value);
			const go = () => confirmMove('payout', rest.map(c => ({ registration_id: c.id, amount: value })));
			if (!short.length) { go(); return; }
			ask(t('Not enough money'), [h('p', {}, t('These children have less than {amount}:', { amount: money(value) })),
				h('ul', { class: 'plain scroll' }, ...short.map(c => h('li', {}, h('span', { class: 'what' }, label(c)), h('span', { class: 'num' }, money(c.balance)))))],
			[[t('Cancel')], ...(rest.length ? [[n('Only the other one', 'Only the other %n', rest.length), go, 'primary']] : [])]);
		});
		const payRest = guarded(() => {
			const list = need().filter(c => c.balance > 0);
			if (!list.length) throw new Error(t('The selected children have no money left.'));
			confirmMove('payout', list.map(c => ({ registration_id: c.id, amount: c.balance })));
		});
		const setLimit = (mode, ids = null, on = null) => guarded(() => {
			const list = ids || need().map(c => c.id);
			const value = mode === 'amount' ? cents(limit, 0) : null, d = on || day.value;
			if (!d || d < dayOf(state)) throw new Error(t('Please choose today or a later day'));
			run(async () => {
				await perform('limits', { registration_ids: list, day: d, mode, amount: value });
				if (!ids) ui.picked.clear();
				say(t('Limit for {day} saved.', { day: showDay(d) }));
			});
		});

		drawLists = () => {
			const list = shown();
			rows.replaceChildren(...list.map(c => {
				const box = h('input', { type: 'checkbox', checked: ui.picked.has(c.id), 'aria-label': label(c), onchange: () => { box.checked ? ui.picked.add(c.id) : ui.picked.delete(c.id); drawCount(); } });
				return h('tr', {}, h('td', {}, h('label', {}, box, h('span', {}, label(c), c.active ? null : h('small', {}, t('Not registered any more'))))),
					h('td', { class: 'num' + (c.balance < 0 ? ' bad' : '') }, money(c.balance)), h('td', { class: 'num' }, money(c.spent)),
					h('td', { class: 'num' }, c.limit === null ? t('No limit') : money(c.limit), c.special ? h('small', {}, t('only today')) : null));
			}));
			drawCount();
		};
		const drawCount = () => {
			count.textContent = n('%n child selected', '%n children selected', chosen().length);
			const list = shown();
			all.checked = list.length > 0 && list.every(c => ui.picked.has(c.id));
		};
		all.addEventListener('change', () => { for (const c of shown()) all.checked ? ui.picked.add(c.id) : ui.picked.delete(c.id); drawLists(); });

		const groups = new Map();
		for (const l of view.limits) { const key = l.day + '/' + l.amount; groups.set(key, [...(groups.get(key) || []), l]); }
		body.replaceChildren(h('div', { class: 'money' },
			h('section', { class: 'list' }, searchField(), h('table', {}, h('thead', {}, h('tr', {}, h('th', {}, h('label', {}, all, t('Child'))), h('th', { class: 'num' }, t('Money left')), h('th', { class: 'num' }, t('Spent today')), h('th', { class: 'num' }, t('Limit today')))), rows)),
			h('section', { class: 'panel' }, count,
				h('fieldset', {}, h('legend', {}, t('Pocket money')), h('label', { for: 'amount' }, t('Amount per child (EUR)')), amount,
					h('div', { class: 'actions' }, button(t('Pay in'), deposit, { class: 'primary' }), button(t('Subtract'), payout, { class: 'primary' })),
					button(t('Pay out everything that is left'), payRest)),
				h('fieldset', {}, h('legend', {}, t('Limit for one day')),
					h('label', { for: 'day' }, t('Day')), day, h('label', { for: 'limit' }, t('Limit on this day (EUR)')), limit,
					h('div', { class: 'actions' }, button(t('Set limit'), setLimit('amount'), { class: 'primary' }), button(t('No limit'), setLimit('none')), button(t('As usual'), setLimit('usual'))),
					groups.size ? h('ul', { class: 'plain' }, ...[...groups.values()].map(g => h('li', {}, h('span', { class: 'what' }, showDay(g[0].day) + ': ' + (g[0].amount === null ? t('No limit') : money(g[0].amount)),
						h('small', {}, g.map(l => nameOf(l.registration_id)).join(', '))), button(t('Remove'), setLimit('usual', g.map(l => l.registration_id), g[0].day), { class: 'quiet' })))) : null))));
		drawLists();
	}

	let drawn = null;
	/** `force`: also if somebody is typing. Otherwise only the parts that change are drawn again. */
	function draw(force = false) {
		drawStatus();
		if (!state) {
			stop(link === 'login' ? t('Your login has expired') : t('Kiosk'), fatal || (link === 'connecting' ? t('Connecting …') : t('This laptop does not know the event yet. Open the kiosk once with internet.')),
				link === 'login' ? h('a', { class: 'button primary', href: config.login, target: '_blank', rel: 'noopener' }, t('Log in')) : null, button(t('Try again'), sync), h('a', { href: overview }, t('Back to the event')));
			drawn = null;
			return;
		}
		if (!drawn) root.replaceChildren(header, notice, body);
		title.textContent = state.title;
		document.title = t('Kiosk') + ' · ' + state.title;
		if (!state.may_manage && ui.tab === 'money') ui.tab = 'sell';
		tabs.replaceChildren(...[['sell', t('Sell')], ...(state.may_manage ? [['money', t('Pocket money')]] : []), ['recent', t('Bookings')]].map(([key, text]) => button(text, () => { ui.tab = key; ui.q = ''; recalc(); draw(true); }, { 'aria-pressed': String(ui.tab === key) })));
		const typing = body.contains(document.activeElement) && document.activeElement.matches('input:not([type=checkbox])') && document.activeElement.value !== '';
		if (typing && drawn === ui.tab && !force) { drawLists(); return; }
		const scroll = [...body.querySelectorAll('.people, .list, .cart')].map(el => el.scrollTop);
		if (ui.tab === 'recent') drawLists = () => {};
		({ sell: sellView, money: moneyView, recent: recentView })[ui.tab]();
		if (drawn === ui.tab) [...body.querySelectorAll('.people, .list, .cart')].forEach((el, i) => { el.scrollTop = scroll[i] || 0; });
		drawn = ui.tab;
	}

	const title = h('h1', {});
	const forget = () => (ops.some(o => !o.done) ? showUnsent() : ask(t('Remove the data from this laptop?'), [h('p', {}, t('Names and balances are deleted from this laptop. In Nextcloud everything stays.'))], [[t('Cancel')], [t('Remove'), () => inTurn(async () => {
		await write(db, (s, o) => { s.clear(); o.clear(); });
		header.querySelector('.back').click();
	}), 'primary']]));
	const header = h('header', {}, h('a', { href: overview, class: 'back button', title: t('Close kiosk'), 'aria-label': t('Close kiosk') }, '‹'), title, tabs, status,
		h('div', { class: 'tools' }, document.fullscreenEnabled ? button('⛶', () => (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen()).catch(() => {}), { class: 'quiet', title: t('Full screen'), 'aria-label': t('Full screen') }) : null,
			button('⋯', () => ask(t('This laptop'), [h('p', {}, offlineReady ? t('Ready for selling without internet.') : window.isSecureContext ? t('Not ready for offline use yet') : t('Without https, this page cannot be reloaded offline'))],
				[[t('Close')], [t('Remove the data from this laptop'), forget]]), { class: 'quiet', title: t('This laptop'), 'aria-label': t('This laptop') })));

	await load();
	recalc();
	draw();
	await sync();
	setInterval(() => { if (!ui.busy && !document.querySelector('dialog[open]')) sync(); }, 15000);
	window.addEventListener('online', sync);
	window.addEventListener('focus', () => { if (link !== 'online') sync(); });
}

if (globalThis.document?.getElementById('kasse')) start();
