<!--
  - SPDX-FileCopyrightText: 2026 Leiterrunde
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Sync-Protokoll: Anmeldung & Familien-Datenbank

Server-zu-Server-Kanal zwischen dem öffentlichen Formular (z.B. WordPress-Plugin
`leiterrunde-anmeldung`) und Nextcloud. Alle Aufrufe laufen über den bestehenden
HMAC-gesicherten Sync-Endpunkt:

```
POST {nc}/apps/leiterrunde/api/sync
Content-Type: application/json
X-LR-Timestamp: <unix ts>          # ±300 s Skew
X-LR-Signature: HMAC_SHA256("<ts>\n<raw body>", shared_secret)
```

Der Formular-Server ist der einzige Aufrufer; Eltern sprechen nie direkt mit
Nextcloud. Lookup-Antworten sind zusätzlich serverseitig gedrosselt
(Brute-Force-Schutz gegen Namen-/Geburtsdatum-Enumeration).

## Aktion `family_lookup`

Datensparsamer Abgleich vor dem eigentlichen Formular. Liefert ausschließlich
maskierte Daten — nie Stammdaten. Nur Familien mit Speicher-Einwilligung
(`consent`) werden gefunden.

```json
{
	"action": "family_lookup",
	"lookup": {"first_name": "Emma", "last_name": "Mustermann", "birthdate": "2014-03-02"}
}
```

Antworten:

```json
{"ok": true, "found": true, "masked_email": "m***@g***.de", "masked_phone": "***89",
 "lookup_token": "<exp>.<child_id>.<guardian_id>.<hmac>", "expires_at": 1714507200}

{"ok": true, "found": false}
{"ok": true, "found": "ambiguous"}
```

- `found: true` → Formular zeigt „Wir kennen diese Familie evtl. schon
  (m***@g***.de). Ist das Ihr Kind?" und sendet den `lookup_token` bei der
  Registrierung mit. Token-TTL: 2 h, an Kind+Guardian gebunden, stateless HMAC.
- `found: "ambiguous"` → gleicher Name+Geburtstag in mehreren Familien;
  Formular bittet um Kontaktaufnahme statt zu raten.
- Lookups werden serverseitig gedrosselt und Treffer audit-protokolliert.

## Aktion `registration` (erweitert)

Bestehendes Format plus optionaler Familien-Block. `child` und `guardian`
müssen gemeinsam kommen.

```json
{
	"action": "registration",
	"registration": {
		"id": "wp-12345",
		"event_id": "<remote event id>",
		"name": "Emma Mustermann",
		"email": "max@example.org",
		"phone": "+49 …",
		"data": {"swim": "Bronze", "dietary": "vegetarisch"},
		"child": {"first_name": "Emma", "last_name": "Mustermann", "birthdate": "2014-03-02"},
		"guardian": {
			"name": "Max Mustermann", "email": "max@example.org",
			"phone": "…", "mobile": "…",
			"street": "Musterstr.", "house_number": "12", "zip": "12345", "city": "Musterstadt",
			"emergency_name": "Marta Mustermann", "emergency_phone": "…"
		},
		"consent": true,
		"lookup_token": "<aus family_lookup; optional>"
	}
}
```

- `consent: true` = Einwilligung „Daten für künftige Anmeldungen speichern"
  → Familie wird für `family_lookup` auffindbar und rollierend aufbewahrt
  (`family_retention_months`, Standard 24, ab letzter Nutzung).
  Ohne Consent: Aufbewahrung bis Veranstaltungsende + `family_grace_days`
  (Standard 90), dann Anonymisierung.
- Mit gültigem `lookup_token` wird die Registrierung an das bestehende
  Kind/den Guardian gehängt; übermittelte Guardian-Felder aktualisieren den
  Bestand (audit-protokolliert). Ungültiges/abgelaufenes Token → `422`.
- Familienzuordnung nur beim Anlegen der Registrierung; Re-Syncs ändern sie
  nicht.

Antwort:

```json
{"ok": true, "registration_id": 88, "child_id": 5, "guardian_id": 2,
 "email_match": true, "merge_token": "<exp>.<child>.<prov_guardian>.<exist_guardian>.<hmac>"}
```

`email_match: true` heißt: Lookup hat verfehlt, aber die Guardian-E-Mail
existiert bereits → es wurde ein **eigenständiger** Guardian angelegt und
`merge_token` ermöglicht nachträgliche Verifikation + Zusammenführung (TTL 14 d).
Empfohlener Flow: Bestätigungs-Mail an die **bestehende** Adresse mit
Verifizierungslink → `guardian_verify`. Ohne Verifikation bleibt der neue
Guardian eigenständig bestehen (Admin-Merge später möglich).

## Aktion `guardian_verify`

```json
{"action": "guardian_verify", "verify": {"merge_token": "<token>"}}
→ {"ok": true, "verified": true, "guardian_id": 2, "child_id": 5}
```

Überführt Kind + Registrierungen vom provisorischen in den bestehenden
Guardian und löscht den provisorischen Datensatz.

## Bestehende Aktionen (unverändert)

`payment` und `cancel` wie bisher; `registration`-Pflichtfelder und Semantik
sind rückwärtskompatibel — Payloads ohne `child`/`guardian` erzeugen weiterhin
nur eine Registrierung (`child_id`/`guardian_id` = `null`).

## Event-Push (NC → Website)

Beim Publish wird zusätzlich `event_type` (Template-Id, z.B.
`ferienfreizeit_kids`, `zeltlager`, `monatsaktion`) und `audience`
(`kids` | `youth` | `both` | `null`) mitgesendet. Das Formular kann damit
Altersbereich und Feldset anpassen.

## Aufbewahrung & Löschung (Server-seitig)

- `PurgeFamilyDataJob` (täglich): fällige Kinder → Registrierungs-PII
  anonymisiert (`name` → „(gelöscht)", Kontaktfelder/`data` leeren), Kind
  gelöscht; Guardians ohne Kinder → ebenfalls gelöscht.
- Zahlungsreferenzen (`payment_ref`, Obligationen im Finanzen-Modul) bleiben
  erhalten — buchhalterische Pflichten sind separat.
- Admin-Löschung einer Familie: `DELETE /apps/leiterrunde_veranstaltungen/api/families/{id}`
  (Capability `families.write`).

## Sicherheitsnotizen für die Plugin-Seite

- Lookup-Antworten niemals cachen oder mit mehr Daten beantworten als geliefert.
- `lookup_token`/`merge_token` sind Single-Purpose-Credentials: nicht loggen,
  nicht in URLs dauerhaft einbetten (Merge-Link in E-Mail ist die Ausnahme,
  mit 14-d-TTL).
- Bei `found: true` die Bestätigungs-Mail an die **gespeicherte** Adresse
  schicken — schlägt ein Angreifer mit geratenem Name+Geburtsdatum zu, geht
  nichts an ihn.
- Zusätzliches Rate-Limit im Plugin auf den Lookup-Formular-Schritt legen
  (z.B. 5 Versuche/IP/10 min).
