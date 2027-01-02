/* SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Saved locations: list with search and map, one location with notes and past events,
 * and the field in the event form that looks for a saved one before it adds another.
 */
const { h, put, toast, field, formActions, checkField, lrPageHeader, listView, itemCard, formatDate, menuButton } = window.LeiterrundeUI;
const { t: _t, n: _n } = window.LeiterrundeUI.l10n('leiterrunde_veranstaltungen');

const TILES = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };

/* ---- Matching ---- */

const plain = (s) => s.toLowerCase().replace(/[äöüß]/g, x => ({ ä: 'ae', ö: 'oe', ü: 'ue', ß: 'ss' })[x]).replace(/str(\.|(?![\p{L}\p{N}_]))/gu, 'strasse');
/** Same as LocationService::key on the server. */
export const placeKey = (s) => plain(s).replace(/[^\p{L}\p{N}]+/gu, '');
const words = (s) => plain(s).split(/[^\p{L}\p{N}]+/u).filter(Boolean);

/** Changes needed to get from one word to the other; stops counting above max. */
export function distance(a, b, max = 3) {
	if (Math.abs(a.length - b.length) > max) return max + 1;
	let row = [...Array(b.length + 1).keys()];
	for (let i = 1; i <= a.length; i++) {
		const next = [i];
		for (let j = 1; j <= b.length; j++) next[j] = Math.min(row[j] + 1, next[j - 1] + 1, row[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
		row = next;
	}
	return row[b.length];
}

const closeWords = (a, b) => a === b || (Math.min(a.length, b.length) >= 5 && distance(a, b, 2) <= (Math.min(a.length, b.length) >= 8 ? 2 : 1));

/** How well a saved location fits the text: 0 not at all, 1 the same name. */
export function similarity(text, place) {
	const a = placeKey(text), b = placeKey(place.name);
	if (!a || !b) return 0;
	if (a === b) return 1;
	const [short, long] = a.length < b.length ? [a, b] : [b, a];
	if (short.length >= 4 && long.includes(short)) return 0.9;
	if (short.length >= 6 && distance(a, b, 2) <= 2) return 0.85;
	const wa = words(text).filter(w => w.length > 2), wb = words(place.name + ' ' + (place.address || '')).filter(w => w.length > 2);
	if (!wa.length || !wb.length) return 0;
	const hits = wa.filter(w => wb.some(x => closeWords(w, x)));
	// One short common word such as "Haus" says nothing.
	return hits.some(w => w.length >= 5) ? 0.8 * hits.length / wa.length : 0;
}

/** Saved locations that may be meant, best first. */
export function similarPlaces(text, places, max = 4) {
	return places.map(p => [similarity(text, p), p]).filter(([s]) => s >= 0.4)
		.sort((x, y) => y[0] - x[0] || y[1].events.length - x[1].events.length).slice(0, max).map(([, p]) => p);
}

/** What the list under the field offers while typing; without text the ones used last. */
export function suggestions(text, places, max = 6) {
	const last = (p) => (p.events[0] ? p.events[0].start_date : '');
	if (!text.trim()) return places.filter(p => p.events.length).sort((a, b) => last(b).localeCompare(last(a))).slice(0, max);
	const parts = words(text);
	const hit = places.filter(p => { const all = plain(p.name + ' ' + (p.address || '')); return parts.every(w => all.includes(w)); });
	return [...new Set([...hit, ...similarPlaces(text, places, max)])].slice(0, max);
}

/** "3 events, last on 24.07.2026" */
export function usage(place, day = today()) {
	if (!place.events.length) return _t('No events yet');
	const past = place.events.find(e => e.start_date <= day), next = [...place.events].reverse().find(e => e.start_date > day);
	return [_n('%n event', '%n events', place.events.length), past ? _t('last on {date}', { date: formatDate(past.start_date) }) : null,
		next ? _t('next on {date}', { date: formatDate(next.start_date) }) : null].filter(Boolean).join(', ');
}

/* ---- Map ---- */

const osmLink = (p) => 'https://www.openstreetmap.org/?mlat=' + p.lat + '&mlon=' + p.lon + '#map=16/' + p.lat + '/' + p.lon;
const pin = () => window.L.divIcon({ className: 'lr-pin', html: '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12,2A7,7 0 0,0 5,9C5,14.25 12,22 12,22C12,22 19,14.25 19,9A7,7 0 0,0 12,2Z"/><circle cx="12" cy="9" r="2.6"/></svg>', iconSize: [34, 34], iconAnchor: [17, 32], popupAnchor: [0, -28] });

/**
 * A map in a box. Call draw() once the box is on the page, because Leaflet needs its size.
 * Nextcloud forbids the browser to name the page a picture is loaded for; the map server asks for it.
 */
function mapBox(label, { small = false } = {}) {
	const el = h('div', { class: 'lr-map' + (small ? ' small' : ''), role: 'region', 'aria-label': label });
	let map = null;
	return {
		el,
		draw() {
			if (map || !el.isConnected) return map;
			map = window.L.map(el, { scrollWheelZoom: false });
			map.attributionControl.setPrefix('<a href="https://leafletjs.com" target="_blank" rel="noopener">Leaflet</a>');
			window.L.tileLayer(TILES, { maxZoom: 19, referrerPolicy: 'strict-origin-when-cross-origin',
				attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>' }).addTo(map);
			map.on('focus', () => map.scrollWheelZoom.enable());
			map.on('blur', () => map.scrollWheelZoom.disable());
			map.setView([51.2, 10.4], 5); // Germany, until there is something better
			new ResizeObserver(() => { if (el.isConnected) map.invalidateSize(); else map.remove(); }).observe(el);
			return map;
		},
	};
}

function showPlaces(map, places) {
	const shown = places.filter(p => p.lat !== null);
	for (const p of shown) {
		window.L.marker([p.lat, p.lon], { icon: pin(), title: p.name, alt: p.name }).addTo(map)
			.bindPopup(h('div', { class: 'lr-mappopup' }, h('a', { href: '#/ort/' + p.id }, p.name), p.address ? h('div', {}, p.address) : null, h('div', { class: 'lr-muted' }, usage(p))));
	}
	if (shown.length) map.fitBounds(shown.map(p => [p.lat, p.lon]), { padding: [45, 45], maxZoom: 14 });
}

/* ---- List ---- */

async function view(v, ME, { api }) {
	const places = await api('/locations');
	const canWrite = ME.caps['events.write'];
	const lv = listView({
		scope: 'locations',
		search: { placeholder: _t('Search by name, address, notes or event …'), text: p => [p.name, p.address, p.notes, ...p.events.map(e => e.title)].filter(Boolean).join(' ') },
		filters: [{ key: 'map', label: _t('Map'), options: [{ value: '', label: _t('All') }, { value: 'no', label: _t('Not on the map yet') }], apply: (p) => p.lat === null }],
		sorts: [
			{ key: 'name', label: _t('Name'), value: p => p.name.toLowerCase() },
			{ key: 'used', label: _t('Most events'), value: p => String(99999 - p.events.length) },
		],
		card: (p) => itemCard({
			title: p.name, href: '#/ort/' + p.id,
			meta: [p.address, usage(p)].filter(Boolean).join(' · '),
			sub: h('div', {}, p.notes ? h('div', { class: 'lr-place-note' }, p.notes) : null, p.lat === null ? h('span', { class: 'lr-badge' }, _t('Not on the map yet')) : null),
		}),
		empty: _t('No locations yet. They are added when you enter one in an event.'),
	});
	lv.setRows(places);
	const box = places.some(p => p.lat !== null) ? mapBox(_t('Map of the locations')) : null;
	put(v, lrPageHeader({ kicker: _t('Leiterrunde · Events'), title: _t('Locations'), lede: _t('Where you have been and what you should know about it. Only the team sees the notes.'),
		actions: canWrite ? [h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => { location.hash = '#/ort-neu'; } }, _t('New location'))] : [] }),
	box ? box.el : null, lv.el);
	if (box) showPlaces(box.draw(), places);
}

/* ---- One location ---- */

const back = () => h('a', { class: 'lr-eventback', href: '#/orte' }, '‹ ' + _t('Locations'));

async function viewOne(v, ME, ctx) {
	const { api } = ctx;
	const id = location.hash.split('/')[2];
	const p = await api('/locations/' + id);
	const canWrite = ME.caps['events.write'];
	const reload = () => viewOne(v, ME, ctx);
	const day = today();
	const box = p.lat !== null ? mapBox(_t('Map: {name}', { name: p.name })) : null;
	const list = (title, rows) => (rows.length ? h('section', { class: 'lr-eventcard' }, h('h2', {}, title), h('ul', { class: 'lr-tasks' }, ...rows.map(e => h('li', {},
		h('span', {}, h('a', { href: e.archived ? '#/archiv/' + e.id : '#/detail/' + e.id }, e.title)),
		h('span', { class: 'lr-muted lr-place-date' }, formatDate(e.start_date) + (e.end_date && e.end_date !== e.start_date ? ' – ' + formatDate(e.end_date) : '')))))) : null);
	const del = async () => {
		if (!confirm(p.events.length ? _n('Delete “{name}” with its notes? %n event keeps its text but is no longer connected.', 'Delete “{name}” with its notes? %n events keep their text but are no longer connected.', p.events.length, { name: p.name }) : _t('Delete “{name}”?', { name: p.name }))) return;
		try { await api('/locations/' + id, { method: 'DELETE' }); toast(_t('Deleted'), false); location.hash = '#/orte'; } catch (er) { toast(er.message); }
	};
	const merging = h('div', {});
	put(v,
		lrPageHeader({ kicker: back(), title: p.name, lede: [p.address, usage(p)].filter(Boolean).join(' · '), actions: canWrite ? [
			h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => edit(v, p, api, { cancel: reload, done: reload }) }, _t('Edit')),
			menuButton('', [{ label: _t('Merge with another location …'), onclick: () => mergeForm(merging, p, api) }, { label: _t('Delete'), danger: true, onclick: del }]),
		] : [] }),
		merging,
		h('div', { class: 'lr-eventcards' },
			h('section', { class: 'lr-eventcard' }, h('h2', {}, _t('Notes of the team')), p.notes ? h('p', { class: 'lr-place-notes' }, p.notes) : h('p', { class: 'lr-muted' }, _t('No notes yet. Worth writing down: contact, price, beds, kitchen, what went well and what did not.'))),
			h('section', { class: 'lr-eventcard' }, h('h2', {}, _t('Map')),
				box ? [box.el, h('p', { class: 'lr-small' }, h('a', { href: osmLink(p), target: '_blank', rel: 'noopener' }, _t('Open in OpenStreetMap')))]
					: h('p', { class: 'lr-muted' }, canWrite ? _t('Not on the map yet. Under “Edit” you can search for the address.') : _t('Not on the map yet.')),
				h('p', { class: 'lr-small lr-muted' }, p.on_website ? _t('The website shows address and map with the events.') : _t('The website shows neither address nor map.')),
				p.on_website && p.website_place === false ? h('p', { class: 'lr-eventerror' }, _t('The plugin on the website is too old for the map. Update it to 3.23.2, then send the event again.')) : null)),
		list(_t('Coming up'), p.events.filter(e => (e.end_date || e.start_date) >= day).reverse()),
		list(_t('What took place here'), p.events.filter(e => (e.end_date || e.start_date) < day)));
	v.querySelector('.lr-menuwrap > button')?.setAttribute('aria-label', _t('Actions'));
	if (box) showPlaces(box.draw(), [p]);
}

async function mergeForm(box, p, api) {
	const others = (await api('/locations')).filter(x => x.id !== p.id);
	if (!others.length) { toast(_t('There is no other location.')); return; }
	const near = similarPlaces(p.name, others, 50);
	const select = h('select', {}, ...[...near, ...others.filter(x => !near.includes(x))].map(x => h('option', { value: x.id }, x.name + ' (' + usage(x) + ')')));
	put(box, h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Merge “{name}” into', { name: p.name }), select, 12, _t('Events and notes move there, and this entry disappears. This cannot be undone.')),
		formActions(h('button', { class: 'lr-btn', type: 'button', onclick: async (ev) => {
			ev.target.disabled = true;
			try {
				await api('/locations/' + p.id + '/merge', { method: 'POST', json: { into: +select.value } });
				toast(_t('Merged'), false); location.hash = '#/ort/' + select.value;
			} catch (er) { toast(er.message); ev.target.disabled = false; }
		} }, _t('Merge')), h('button', { class: 'lr-btn secondary', type: 'button', onclick: () => put(box) }, _t('Cancel')))));
	select.focus();
}

function viewNew(v, ME, { api }) {
	edit(v, { name: '', address: '', lat: null, lon: null, notes: '', on_website: 1, events: [] }, api,
		{ cancel: () => { location.hash = '#/orte'; }, done: (r) => { location.hash = '#/ort/' + r.id; } });
}

function edit(v, p, api, { cancel, done }) {
	const name = h('input', { type: 'text', maxlength: 255, value: p.name });
	const address = h('input', { type: 'text', maxlength: 255, value: p.address || '', autocomplete: 'off' });
	const notes = h('textarea', { rows: 8 });
	notes.value = p.notes || '';
	const web = h('input', { type: 'checkbox', ...(p.on_website ? { checked: true } : {}) });
	const results = h('div', { 'aria-live': 'polite' });
	const box = mapBox(_t('Click on the map to set the point'));
	const clear = h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => set(null) }, _t('Remove from the map'));
	let point = p.lat === null ? null : { lat: p.lat, lon: p.lon }, marker = null, map = null;
	const set = (to, zoom = null) => {
		point = to && { lat: +to.lat.toFixed(6), lon: +to.lon.toFixed(6) };
		clear.hidden = !point;
		if (!point) { marker?.remove(); marker = null; return; }
		if (!marker) {
			marker = window.L.marker([point.lat, point.lon], { icon: pin(), draggable: true, title: _t('Drag to move'), alt: _t('Point of the location') }).addTo(map);
			marker.on('dragend', () => { const at = marker.getLatLng().wrap(); set({ lat: at.lat, lon: at.lng }); });
		}
		marker.setLatLng([point.lat, point.lon]);
		if (zoom) map.setView([point.lat, point.lon], zoom);
	};
	const find = async () => {
		const q = address.value.trim() || name.value.trim();
		searchBtn.disabled = true;
		put(results, h('p', { class: 'lr-small lr-muted' }, _t('Searching …')));
		try {
			const rows = await api('/location-search', { method: 'POST', json: { q } });
			put(results, rows.length ? h('ul', { class: 'lr-place-results' }, ...rows.map(r => h('li', {}, h('button', { type: 'button', onclick: () => {
				if (r.address) address.value = r.address;
				set(r, 16);
				put(results);
				name.value ? box.el.focus() : name.focus();
			} }, r.label)))) : h('p', { class: 'lr-small lr-muted' }, _t('Nothing found. Try street and town, or click on the map.')));
		} catch (er) { put(results, h('p', { class: 'lr-small lr-eventerror' }, er.message)); }
		searchBtn.disabled = false;
	};
	const searchBtn = h('button', { class: 'lr-btn secondary', type: 'button', onclick: find }, _t('Search on the map'));
	address.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') { ev.preventDefault(); find(); } });
	const save = h('button', { class: 'lr-btn', type: 'button', onclick: async () => {
		save.disabled = true;
		try {
			const r = await api('/locations' + (p.id ? '/' + p.id : ''), { method: p.id ? 'PUT' : 'POST', json: {
				name: name.value, address: address.value, notes: notes.value, on_website: web.checked, lat: point && point.lat, lon: point && point.lon } });
			toast(_t('Saved'), false); done(r);
		} catch (er) { toast(er.message); save.disabled = false; }
	} }, _t('Save'));
	put(v, lrPageHeader({ kicker: back(), title: p.id ? p.name : _t('New location') }), h('div', { class: 'lr-form lr-formgrid' },
		field(_t('Name'), name, 12, p.events.length ? _t('Events keep the text they have now, so that families do not get an email about a new location.') : null),
		field(_t('Address'), h('span', { class: 'lr-place-search' }, address, searchBtn), 12),
		h('div', { class: 'lr-f col-12' }, results, box.el,
			h('p', { class: 'lr-small lr-muted' }, _t('Click on the map to set the point, drag the pin to move it. Map and search come from OpenStreetMap.'), ' ', clear)),
		field(_t('Notes of the team'), notes, 12, _t('Contact, price, beds, kitchen, what went well. Never appears on the website.')),
		h('div', { class: 'lr-f col-12' }, checkField(_t('Show address and map on the website'), web)),
		formActions(save, h('button', { class: 'lr-btn secondary', type: 'button', onclick: cancel }, _t('Cancel')))));
	address.setAttribute('aria-label', _t('Address'));
	map = box.draw();
	map.on('click', (ev) => { const at = ev.latlng.wrap(); set({ lat: at.lat, lon: at.lng }); });
	set(point, 15);
	if (!p.id) name.focus();
}

/* ---- Field in the event form ---- */

let pickers = 0; // For ids that are unique on the page.

/**
 * Looks for a saved location first. Only if none fits, the text becomes a new one.
 * @return {{el: Element, value: function(): object}} value() throws while a similar location is not decided
 */
function picker(api, e = {}) {
	const input = h('input', { type: 'text', maxlength: 255, value: e.location || '', autocomplete: 'off', 'aria-label': _t('Location'), role: 'combobox', 'aria-expanded': 'false', 'aria-autocomplete': 'list' });
	const list = h('div', { class: 'lr-combo-list', role: 'listbox', id: 'lr-places-' + (++pickers), hidden: true });
	input.setAttribute('aria-controls', list.id);
	const info = h('div', { class: 'lr-place-info', 'aria-live': 'polite' });
	const el = h('div', { class: 'lr-place' }, h('div', { class: 'lr-place-input' }, input, list), info);
	const keep = h('input', { type: 'checkbox', checked: true, 'data-nodraft': '1' });
	let places = null, options = [], active = -1, isNew = false; // isNew: "none of these"
	const text = () => input.value.trim();
	const current = () => {
		if (!places || !text()) return null;
		// A location that got a new name after this event was saved still belongs to it.
		const own = e.location_id && text() === (e.location || '').trim() ? places.find(p => p.id === e.location_id) : null;
		return own || places.find(p => placeKey(p.name) === placeKey(text())) || null;
	};
	const choose = (p) => { input.value = p.name; close(); input.dispatchEvent(new Event('input', { bubbles: true })); close(); input.focus(); };
	const close = () => { list.hidden = true; active = -1; input.setAttribute('aria-expanded', 'false'); input.removeAttribute('aria-activedescendant'); };
	const mark = (i) => {
		active = i;
		[...list.children].forEach((o, j) => { o.classList.toggle('active', j === i); o.setAttribute('aria-selected', String(j === i)); });
		if (list.children[i]) { input.setAttribute('aria-activedescendant', list.children[i].id); list.children[i].scrollIntoView({ block: 'nearest' }); }
	};
	const open = () => {
		options = places && !current() ? suggestions(text(), places) : [];
		if (!options.length) { close(); return; }
		put(list, ...options.map((p, i) => h('div', { class: 'lr-combo-option', role: 'option', id: list.id + '-' + i, 'aria-selected': 'false', onmousedown: (ev) => { ev.preventDefault(); choose(p); }, onmousemove: () => { if (active !== i) mark(i); } },
			h('span', {}, p.name), h('span', { class: 'lr-combo-sub' }, usage(p)))));
		list.hidden = false; active = -1;
		input.setAttribute('aria-expanded', 'true');
	};
	const similar = () => (places && text() && !current() && !isNew ? similarPlaces(text(), places) : []);
	const draw = () => {
		const p = current(), near = similar();
		info.classList.remove('ask');
		if (!places || !text()) { put(info); return; }
		if (p) {
			put(info, h('p', { class: 'lr-small' }, _t('Saved location'), ' · ', usage(p), ' · ', h('a', { href: '#/ort/' + p.id, target: '_blank' }, _t('View'))),
				p.notes ? h('p', { class: 'lr-small lr-place-note' }, p.notes) : null);
		} else if (near.length) {
			put(info, h('p', { class: 'lr-small' }, _t('Do you mean one of these locations?')), h('div', { class: 'lr-place-choices' },
				...near.map(x => h('button', { class: 'lr-btn secondary', type: 'button', title: usage(x), onclick: () => choose(x) }, x.name)),
				h('button', { class: 'lr-btn quiet', type: 'button', onclick: () => { isNew = true; draw(); input.focus(); close(); } }, _t('No, another one'))));
		} else {
			put(info, checkField(_t('Save as a new location'), keep));
		}
	};
	let timer = null;
	const changed = () => { isNew = false; clearTimeout(timer); close(); draw(); };
	input.addEventListener('input', () => { changed(); open(); });
	input.addEventListener('change', draw); // a restored draft
	input.addEventListener('focus', () => { if (!text()) open(); });
	input.addEventListener('blur', close);
	input.addEventListener('keydown', (ev) => {
		if (ev.key === 'ArrowDown' && list.hidden) { open(); return; }
		if (list.hidden) return;
		if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') { ev.preventDefault(); mark((active + (ev.key === 'ArrowDown' ? 1 : options.length + (active < 0 ? 1 : 0) - 1)) % options.length); }
		else if (ev.key === 'Enter' && active >= 0) { ev.preventDefault(); choose(options[active]); }
		else if (ev.key === 'Escape') { ev.stopPropagation(); close(); }
	});
	api('/locations').then(rows => { places = rows; draw(); if (document.activeElement === input && !text()) open(); }).catch(() => {});
	return {
		el, input,
		value() {
			if (similar().length) {
				info.classList.add('ask');
				info.querySelector('button')?.focus();
				throw new Error(_t('Is it one of the saved locations? Please choose, or click “No, another one”.'));
			}
			const p = current();
			return { location: text() || null, location_id: p ? p.id : null, new_location: !p && !!places && keep.checked && !!text() };
		},
	};
}

/** Card on the overview of an event; null without a saved location. */
async function card(e, api) {
	if (!e.location_id) return null;
	const p = await api('/locations/' + e.location_id);
	const earlier = p.events.filter(x => x.id !== e.id && x.start_date < e.start_date);
	const box = p.lat !== null ? mapBox(_t('Map: {name}', { name: p.name }), { small: true }) : null;
	return {
		el: h('div', { class: 'lr-place-card' }, h('div', {},
			h('p', {}, h('a', { href: '#/ort/' + p.id }, h('strong', {}, p.name)), p.address ? [h('br'), p.address] : null),
			p.notes ? h('p', { class: 'lr-place-notes' }, p.notes) : null,
			earlier.length ? h('p', { class: 'lr-small lr-muted' }, _t('Here before: {events}', { events: earlier.slice(0, 3).map(x => x.title + ' (' + formatDate(x.start_date) + ')').join(', ') })) : null,
			p.on_website && p.lat !== null && e.website_place === false ? h('p', { class: 'lr-eventerror' }, _t('The plugin on the website is too old for the map. Update it to 3.23.2, then send the event again.')) : null),
		box ? box.el : null),
		draw: () => { if (box) showPlaces(box.draw(), [p]); },
	};
}

window.LeiterrundeLocations = { view, viewOne, viewNew, picker, card };
