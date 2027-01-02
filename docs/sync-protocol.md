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
Nextcloud. Der Brute-Force-Schutz von Nextcloud zählt nur ungültige Signaturen:
Alle Familien kommen über die eine Adresse der Website, sonst würden wenige
Anmeldungen alle anderen aussperren. Gegen Namen-/Geburtsdatum-Enumeration
begrenzt deshalb das Plugin die Versuche je Anschluss, je Kind und je Code.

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
 "challenge_token": "<exp>.<child_id>.<guardian_id>.<code_hmac>.<hmac>", "expires_at": 1714507200}

{"ok": true, "found": false}
{"ok": true, "found": "ambiguous"}
```

- `found: true` → Nextcloud sendet einen 8-stelligen Bestätigungscode an die
  **gespeicherte** Guardian-E-Mail-Adresse. Das Formular zeigt nur die maskierte
  Adresse („Wir haben einen Code an m***@g***.de gesendet") und fragt den Code ab.
  Der `challenge_token` ist 30 min gültig, stateless signiert und enthält nur den
  HMAC des Codes, nicht den Code selbst.
- Das reine Wissen von Name+Geburtsdatum reicht nicht mehr für eine Verknüpfung:
  Erst die Code-Bestätigung erzeugt ein `lookup_token` (siehe `family_verify`).
- `found: "ambiguous"` → gleicher Name+Geburtstag in mehreren Familien;
  Formular bittet um Kontaktaufnahme statt zu raten.
- Treffer werden audit-protokolliert. Das
  Plugin muss den öffentlichen Lookup-Schritt zusätzlich pro Endnutzer-IP
  rate-limiten, damit die Funktion nicht als Spam-Orakel missbraucht wird.

## Aktion `family_verify`

```json
{
	"action": "family_verify",
	"verify": {
		"challenge_token": "<aus family_lookup>",
		"code": "ABCD2345",
		"event_id": "<remote event id; optional>"
	}
}
```

Antwort:

```json
{"ok": true, "verified": true,
 "lookup_token": "<exp>.<child_id>.<guardian_id>.<hmac>", "expires_at": 1714507200,
 "presale_access": true, "presale_expires_at": 1714507200,
 "emergency_contacts": [{"ref": "<hmac>", "name": "Oma Inge", "masked_phone": "**99"}]}
```

- `emergency_contacts`: die gespeicherten Notfallkontakte, nur nach bestätigtem Code
  und nur mit den letzten beiden Ziffern. Die ganze Nummer verlässt Nextcloud nicht.
  `ref` gehört auf den Server der Website, nicht in den Browser.
- Bei falschem/abgelaufenem Code: `403 invalid or expired verification code`.
- Das `lookup_token` ist 2 h gültig, an Kind+Guardian gebunden und wird bei der
  Registrierung mitgesendet.
- `presale_access`/`presale_expires_at` erscheinen nur, wenn `event_id`
  mitgesendet wurde. Vor erfolgreicher Code-Bestätigung gibt das Protokoll
  bewusst nicht preis, ob das Kind Pre-Access hat.

- `member: true` = die Mitgliedschaft dieser Person ist schon bestätigt.
  `sibling_registered: true` = ein Geschwisterkind ist für diese Veranstaltung
  schon angemeldet (nur mit `event_id`).

## Aktion `member_check`

Prüft eine Mitgliedsnummer gegen die eigene Mitgliederliste.

```json
{"action": "member_check",
 "member": {"number": "4711", "first_name": "Emma", "last_name": "Mustermann", "birthdate": "2014-03-02"}}
→ {"ok": true, "valid": true}
```

- Nummer und Name müssen passen, das Geburtsdatum nur, wenn es in der Liste
  steht. Die Antwort sagt nicht, was falsch war.
- Das Plugin muss Versuche je IP und je Nummer begrenzen.
- Die Prüfung ist nur eine Auskunft. Bei `registration` wird erneut geprüft.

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
			"emergency_name": "Marta Mustermann", "emergency_phone": "…",
			"emergency_contacts": [{"name": "Marta Mustermann", "phone": "…"}, {"name": "Opa Jörg", "phone": "…"}]
		},
		"consent": true,
		"lookup_token": "<aus family_lookup; optional>"
	}
}
```

- `consents` (ab App 0.0.48, `features` enthält `consents`): Antworten auf den Abschnitt
  „Einverständnis“, den der Event-Push im gleichnamigen Feld beschreibt (`version`, `terms`,
  `privacy`, `health` mit den Schlüsseln der Gesundheitsfragen, `photos`). Beispiel:
  `{"version": "<aus dem Push>", "at": 1798740000, "terms": true, "privacy": true, "privacy_url": "https://…", "health": true, "photos": "public|internal|no"}`.
  Nicht gefragte Punkte fehlen. Unvollständige Angaben führen nie zur Ablehnung, sie gelten als
  nicht erteilt. Für ältere Plugins steht die Fotoerlaubnis zusätzlich als Feld `photo_consent`
  in `reg_fields`; wer `consents` kennt, lässt dieses Feld weg.
- `consent: true` = Einwilligung „Daten für künftige Anmeldungen speichern"
  → Familie wird für `family_lookup` auffindbar und rollierend aufbewahrt
  (`family_retention_months`, Standard 24, ab letzter Nutzung).
  Ohne Consent: Aufbewahrung bis Veranstaltungsende + `family_grace_days`
  (Standard 90), dann Anonymisierung.
- Mit gültigem, per E-Mail-Code erzeugtem `lookup_token` wird die Registrierung an das bestehende
  Kind/den Guardian gehängt; übermittelte Guardian-Felder aktualisieren den
  Bestand (audit-protokolliert). Ungültiges/abgelaufenes Token → `422`.
- `emergency_contacts` ist optional (höchstens 10). Der erste Eintrag steht zusätzlich
  in `emergency_name`/`emergency_phone`. Bei bekannten Familien stehen die neuen
  Kontakte vorn, bisherige bleiben dahinter erhalten. Statt Name und Nummer darf ein
  Eintrag `{"ref": "…"}` aus `family_verify` enthalten, dann bleibt der gespeicherte
  Kontakt. `emergency_contacts_removed: ["<ref>"]` löscht gespeicherte Kontakte, aber
  nur, wenn mindestens einer übrig bleibt. Die Website sendet die Liste
  nur, wenn Nextcloud `"features": ["emergency_contacts"]` meldet: im Event-Push
  und in der Antwort auf `event_flyer`.
- Familienzuordnung nur beim Anlegen der Registrierung; Re-Syncs ändern sie
  nicht.
- Serverseitige Eingabegrenzen: Remote-IDs maximal 100 Zeichen,
  `name`/Guardian-Name/Straße/Ort/Notfallname maximal 255, E-Mail maximal 320,
  Telefonnummern maximal 100, `house_number` maximal 30, `zip` maximal 20,
  `payment_ref` maximal 200 Zeichen. `data` muss ein JSON-Objekt sein und
  darf serialisiert höchstens 16 KiB umfassen. Bei neuen Registrierungen ist
  ein nicht-leeres `name`-Feld Pflicht. Verletzungen liefern `422` statt
  Datenbankfehlern oder still abgeschnittener Stammdaten.
- `membership_group` (optional, String max. 200 Zeichen): Mitgliedschafts-
  Selbstauskunft der angemeldeten Person („Ich bin Mitglied in Gruppe …").
  Der Wert muss exakt einer serverseitig konfigurierten Gruppe
  (Einstellung `membership_groups`) entsprechen. Die Selbstauskunft gewährt
  **niemals** selbstständig Zugang — sie erzeugt nur eine `pending`-
  Verifikationsanfrage, die ein berechtigter Mensch prüfen muss. Ungültige
  oder unbekannte Gruppen werden verworfen, ohne die Registrierung
  abzulehnen; die Antwort zeigt das Ergebnis in `membership_claim`
  (`pending` | `verified` | `invalid_group` | `null`).
- Tickets, Mitgliedsnummer und gemeinsame Buchung (alle optional):

  | Feld | Bedeutung |
  | --- | --- |
  | `ticket` | `regular`, `sibling`, `member` oder die Kennung eines weiteren Tickets. Fehlt es, gilt `regular`. |
  | `member_number` | Mit `membership_group`: Nummer im Partnerverein, das Team bestätigt. Ohne: Nummer aus der eigenen Liste, gilt sofort. |
  | `booking_id` | Verbindet gemeinsam angemeldete Geschwister. Sie landen in derselben Familie. |
  | `accepted_at` | Unix-Zeit der Annahme auf der Website. Eine verspätete Übertragung bleibt gültig, auch wenn inzwischen pausiert wurde. |

  Ablehnungen ohne Speicherung: `409 registration not open`,
  `422 unknown ticket`, `422 member number not confirmed`,
  `422 sibling ticket not available`.
- Geschwisterpreis (`features`: `sibling_price`, ab App 0.0.23): Ist für die
  Veranstaltung schon ein anderes Kind derselben Familie angemeldet und nicht
  storniert, gilt für `regular` und `member` das Ticket `sibling`, wenn es
  günstiger ist. Dieselbe Familie heißt: gleiche Buchung oder gleiche E-Mail,
  gleicher Nachname und gleiche Adresse der sorgeberechtigten Person. Frei
  gewählte weitere Tickets und bestehende Anmeldungen bleiben, wie sie sind.
- Die Antwort (auch bei `registration_status`) enthält `ticket`, `price` und
  `awaiting_membership`. Der Preis ist verbindlich. Lehnt das Team eine
  Mitgliedschaft ab, wechselt die Anmeldung auf den Geschwister- oder
  regulären Preis.
- Gründe des Teams (ab App 0.0.30, in `registration_status` und
  `registration_changes`): `cancel_reason` ist der Text zu einer Stornierung
  oder Ablehnung oder `null`. `declined` ist `true`, wenn das Team eine noch nicht
  bestätigte Anmeldung abgelehnt hat; ihr Status ist dann `cancelled`, damit
  ältere Plugins sie weiter verstehen. Es steht auch bei den Anmeldungen auf der
  Familienseite. `membership_rejection` ist `null` oder
  `{"at": <Unix-Zeit>, "reason": <Text oder null>}`; ein neues `at` heißt, dass
  die Familie von der Ablehnung noch nichts weiß. Verifiziert das Team danach
  doch, wird es wieder `null`. Die Texte haben höchstens 500 Zeichen, können
  Zeilenumbrüche und persönliche Angaben enthalten und gehören nur in die E-Mail.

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

## Vorverkauf / Pre-Access (Design-Entscheidungen)

Der Vorverkauf ist je Veranstaltung konfigurierbar (`presale_enabled`,
`presale_until`, `verification_valid_days`). Die zentralen
Sicherheitsentscheidungen sind:

- **Nextcloud ist authoritative für den Registrierungsstatus.** Das öffentliche
  Formular kann eine wartende Anmeldung nicht durch ein mitgesendetes
  `status: active` selbst freischalten. Nur eine gültige, nicht abgelaufene
  Pre-Access-Verifizierung oder das Ende des Vorverkaufs macht sie `active`.
- **Verifizierung je Teilnehmer/in, nicht pauschal pro Familie.** Ein
  Pre-Access-Datensatz verweist auf genau ein gespeichertes Kind
  (`event_id` + `child_id`). Geschwister oder andere Kinder desselben
  Sorgeberechtigten erhalten dadurch keinen impliziten Zugriff.
- **Keine Namensraterei als ausreichende Verifizierung.** Frühere Alternativen
  wie reiner Abgleich von eingegebenem Namen/Geburtsdatum wurden verworfen:
  Diese Daten sind oft bekannt oder erratbar. Pre-Access wirkt nur, wenn die
  Registrierung über den bestehenden `lookup_token`-Flow an denselben
  Kind-Datensatz gebunden wird (oder ein interner Berechtigter die Anmeldung
  verifiziert bzw. manuell freischaltet). Ein globaler „verifiziert“-Schalter
  an der Familie wurde ebenfalls verworfen, weil er weder je Teilnehmer/in noch
  je Veranstaltung trennbar wäre.
- **E-Mail-Besitznachweis vor Familienbindung.** `family_lookup` gibt kein
  `lookup_token` mehr direkt aus. Nextcloud erzeugt einen zufälligen
  8-Zeichen-Code (31-Zeichen-Alphabet ohne Mehrdeutigkeiten, ca. 40 Bit),
  sendet ihn an die gespeicherte Guardian-Adresse und stellt nur einen
  signierten `challenge_token` mit HMAC des Codes aus. Der Klartext-Code wird
  weder in der Antwort noch in Nextcloud persistent gespeichert. Erst
  `family_verify` tauscht Code+Challenge innerhalb von 30 Minuten gegen das
  2-stündige `lookup_token`. Abgelehnt wurde eine selbst gewählte oder im
  Formular eingegebene E-Mail-Adresse, weil sie keinen Bezug zum gespeicherten
  Datensatz nachweist.
- **Fehler- und Missbrauchsverhalten.** Lookup und Code-Verifikation benutzen
  generische Fehler. Da der Nextcloud-Endpunkt nur den WordPress-Server als
  Netzwerkpeer sieht, liegt das Rate-Limit je Anschluss, Kind und Code im Plugin. Schlägt der E-Mail-Versand fehl, wird
  kein nutzbarer Lookup-Zustand ausgegeben (`503`).
- **Ablauf und Widerruf.** Jede Verifizierung speichert `expires_at`; der
  Standard ergibt sich aus `verification_valid_days` der Veranstaltung.
  Widerruf ist als Status `revoked` auditierbar. `expires_at` bleibt bei
  späteren Konfigurationsänderungen unverändert, weil sie die Dauer zum
  Vergabezeitpunkt beschreibt.
- **Berechtigung.** Die neue Capability `presale.verify` ist in der bestehenden
  Rollenmatrix konfigurierbar (Standard: Vorstand und Leiterrunde-Admin).
  Detaillisten mit Kindernamen erfordern diese Capability; normale
  `events.read`-Nutzer sehen höchstens den konfigurierten Vorverkaufsstatus,
  keine Pre-Access-Identitäten. Das manuelle Freischalten einer wartenden
  (`pending`)-Anmeldung erfordert serverseitig ebenfalls `presale.verify`.
  Derselbe Check gilt für jede Aktivierung aus einem nicht-aktiven Status,
  damit ein Umweg über Stornieren/Reaktivieren die Verifikationsberechtigung
  nicht umgeht. UI-Hinweise sind dabei nur eine Ergonomie-Schicht, nicht die
  Zugriffskontrolle.
- **Datenminimierung und Löschung.** Pre-Access speichert keine Kopie von
  Namen, Adresse oder Kontaktdaten, sondern nur die interne Verknüpfung,
  Ablaufzeit und vergebende Nextcloud-Benutzerkennung. Nur bestätigte Kinder
  aus Familien mit Speicher-Einwilligung sind verifizierbar, weil Pre-Access
  sonst eine zukünftige Wiedererkennung ohne Einwilligung erzeugen würde. Bei
  DSGVO-Löschung oder fälliger Family-Purge werden zugehörige Pre-Access-Zeilen
  ebenfalls entfernt.
- **Zahlungen erst nach Bestätigung.** `pending` Anmeldungen erzeugen keine
  Zahlungsverpflichtung. Beim automatischen oder manuellen Übergang nach
  `active` wird die bisherige Obligation-Logik ausgeführt. Rückwirkend
  gemeldete Zahlungsstände bleiben erhalten.
- **Nachträgliche Verifizierung und Widerruf.** Vergibt ein Berechtigter
  Pre-Access für ein Kind, werden vorhandene `pending`-Anmeldungen desselben
  Kindes zur selben Veranstaltung sofort aktiviert. Ein Widerruf ist nicht
  retroaktiv: Bereits bestätigte Anmeldungen bleiben bestehen und müssen bei
  Bedarf als Anmeldung storniert werden; der Widerruf verhindert nur weitere
  Verwendung des Pre-Access. Ebenso bleibt eine während gültigem Pre-Access
  bestätigte Anmeldung aktiv, wenn die Verifizierung später zeitlich abläuft.

### Mitgliedschafts-Verifizierung (global, ohne Ablauf)

Zusätzlich zum je-Veranstaltung-Pre-Access gibt es eine **globale
Mitgliedschafts-Verifizierung** pro Kind. Design-Entscheidungen:

- **Niemals selbstschaltend.** Die Selbstauskunft im Formular
  (`membership_group`) erzeugt ausschließlich eine `pending`-Anfrage.
  Zugang entsteht erst, wenn ein Mensch mit `presale.verify` die
  Mitgliedschaft verifiziert. Damit unterscheidet sie sich vom früher
  verworfenen „globalen verifiziert-Schalter": Der Verifizierungsakt ist
  eine bewusste, auditierbare Entscheidung einer berechtigten Person,
  keine Ableitung aus Formularangaben.
- **Pro Kind, nicht pro Familie** — wie bisher kein impliziter
  Geschwister-Zugang.
- **Kein Ablauf.** Mitgliedschaften enden praktisch nie von selbst; die
  Verifizierung ist daher unbefristet. Statt automatischer Abläufe gibt es
  eine passive Nachprüfungs-Erinnerung: Nach `membership_recheck_months`
  (Standard 12, konfigurierbar) seit Verifizierung bzw. letzter Bestätigung
  erscheint die Mitgliedschaft in der Übersicht als „Nachprüfung fällig"
  und im Dashboard-Tile. Verifizierende können dann **bestätigen** (setzt
  den Intervall zurück) oder **widerrufen** (z.B. wenn jemand die Gruppe
  verlassen hat). Widerruf ist wie beim Pre-Access nicht retroaktiv für
  bereits bestätigte Anmeldungen.
- **Wirkung.** Ein verifiziertes Kind erhält bei **jeder** Veranstaltung
  mit aktivem Vorverkauf sofort `active`; die Zuordnung passiert über den
  Kind-Datensatz oder die unten beschriebenen Merkmale, nie über den Namen
  allein. Beim Verifizieren werden
  alle wartenden Anmeldungen des Kindes (veranstaltungsübergreifend)
  aktiviert.
- **Ablehnung und erneute Anfrage.** Eine abgelehnte oder widerrufene
  Mitgliedschaft kann erneut beantragt werden (z.B. bei erneutem
  Gruppenbeitritt) — sie landet erneut als `pending` beim Prüfer, niemals
  automatisch als verifiziert. Pro Person existiert genau ein Datensatz;
  erneute Selbstauskünfte aktualisieren nur die offene Anfrage.
- **Eine Person, mehrere Familien-Datensätze.** Ohne Speicher-Einwilligung
  oder über verschiedene Elternteile kann dasselbe Kind mehrfach gespeichert
  sein. Alle Datensätze teilen sich dann eine Mitgliedschaft
  (`lr_children.membership_id`), wenn Name und Geburtsdatum gleich sind und
  zusätzlich die E-Mail-Adresse der Familie oder Gruppe und Mitgliedsnummer.
  `membership_claim` ist dann sofort `verified`, falls die Person schon
  verifiziert ist. Name und Geburtsdatum allein genügen nie; solche Einträge
  werden erst eins, wenn ein Mensch beide verifiziert hat. Eine Ablehnung
  oder ein Widerruf für genau diesen Datensatz wird nicht übergangen.
- **Konfigurierbare Gruppen.** Die Gruppenliste (`membership_groups`,
  eine pro Zeile, max. 50 Einträge à 200 Zeichen) wird über die Einstellungen
  gepflegt und mit dem Event-Push an das Plugin übertragen; der
  Server validiert trotzdem gegen seine eigene Liste.
- **Datenminimierung.** Gespeichert werden nur Kind-Verknüpfung,
  Gruppenname, Status und handelnde Benutzerkennungen. Family-Purge und
  DSGVO-Löschung entfernen die Zeilen mit.

### Verifikations-Erweiterung für Pre-Access

`family_verify` kann optional die Remote-Event-ID enthalten. Erst nach der
E-Mail-Code-Bestätigung enthält die Antwort zusätzlich:

```json
{"presale_access": true, "presale_expires_at": 1714507200}
```

Damit erfährt das Formular erst nach nachgewiesener Kontrolle der gespeicherten
Guardian-E-Mail-Adresse, ob genau diese Teilnehmerin für diese Veranstaltung
early access hat. Ohne Treffer oder ohne gültige Verifizierung wird nichts über
Pre-Access-Einträge preisgegeben.

### Registrierungsantwort im Vorverkauf

Die `registration`-Antwort enthält zusätzlich `status` und `presale_access`:

```json
{"ok": true, "registration_id": 88, "status": "pending", "presale_access": false,
 "payment_ref": null, "membership_claim": "pending"}
```

- `active` = sofort bestätigt (normaler Verkauf, Vorverkauf mit gültigem
  Pre-Access oder manuell/automatisch freigegeben)
- `pending` = angenommen, aber noch nicht bestätigt; wird nach Ablauf von
  `presale_until` automatisch aktiviert

Das Formular muss für `pending` keine Zahlungsaufforderung oder
verbindliche Platzbestätigung darstellen/versenden, sondern eine
Eingangsbestätigung mit späterer Freigabe.

## Aktion `registration_status`

Read-only Statusabfrage für vom Plugin gespeicherte Registrierungen, z.B. für
ein WordPress-Cronjob, das ausstehende Anmeldungen nach dem Vorverkaufsende
beobachtet:

```json
{
	"action": "registration_status",
	"registration": {"id": "wp-12345", "event_id": "<remote event id>"}
}
```

Antwort:

```json
{"ok": true, "registration_id": 88, "status": "active", "payment_state": "open",
 "payment_ref": "EVT3-REGwp-12345", "presale_access": false}
```

Die Aktion verändert nichts. Sie liefert bewusst keine Namen, E-Mails oder
Formularantworten, sondern nur die für den Plugin-seitigen Lebenszyklus
notwendigen Statusdaten. `payment_ref` ist die von Nextcloud vergebene
Zahlungsreferenz, falls bereits eine Zahlungsverpflichtung existiert.

## Plätze und Warteliste

Hat eine Veranstaltung eine Kapazität, vergibt Nextcloud die Plätze. Sind alle
vergeben, kommt eine neue Anmeldung auf die Warteliste. Die Antworten auf
`registration` und `registration_status` enthalten dafür:

```json
{"status": "pending", "waitlisted": true, "places": {"free": 0, "waitlist": true}}
```

- `waitlisted: true` = auf der Warteliste: kein Platz, nichts zu bezahlen. Der
  `status` bleibt `pending`, damit ältere Plugins keinen Platz zusagen.
- `places` beschreibt, was die nächste Anmeldung bekäme. `free` ist `null` ohne
  Kapazität. `places` steht auch in der Antwort auf `event_flyer`.
- Einen Platz belegen bestätigte Anmeldungen und, außerhalb des Vorverkaufs,
  Anmeldungen, deren Mitgliedschaft noch geprüft wird. Vorgemerkte ohne Zugang
  bekommen nach dem Vorverkauf der Reihe nach, was übrig ist; der Rest kommt auf
  die Warteliste.
- Das Team lässt nachrücken (`status` wird `active`). Solange jemand wartet,
  kommen auch bei freien Plätzen neue Anmeldungen auf die Warteliste.
- Geschwister werden einzeln entschieden.

## Löschung einer Veranstaltung (Nextcloud an Website)

Wird eine veröffentlichte Veranstaltung gelöscht, meldet Nextcloud das sofort an
denselben Endpunkt wie den Event-Push, mit derselben Signatur:

```json
{"id": 12, "deleted": true}
```

Die Website blendet die Veranstaltung aus und antwortet `{"ok": true}`, auch wenn
sie die `id` nicht kennt. Ist sie nicht erreichbar, versucht der
`SyncRetryJob` es bis zu 7 Tage lang erneut. Antwortet sie mit 422 (älteres
Plugin ohne diese Meldung), entfällt der erneute Versuch. Unabhängig davon
bemerkt die Website Löschungen über `event_flyer` (`404 unknown event`).

## Bestätigung und Änderungen (ab App 0.0.18)

`registration.confirmation` im Event-Push sagt, wer bestätigt: `auto` (wie
bisher) oder `manual`. Bei `manual` bleibt jede neue Anmeldung `pending`, auch
von Mitgliedern und nach dem Vorverkauf, bis das Team sie in Nextcloud
bestätigt. Offene Anmeldungen behalten dabei ihren Platz. Zahlungsangaben gibt
es wie immer erst nach der Bestätigung.

Meldet Nextcloud `"registration_changes"` in `features`, holt die Website alle
Änderungen an Anmeldungen gesammelt ab:

```json
{"action": "registration_changes", "changes": {"since": 1798100000, "after_id": 0}}
```

```json
{"ok": true, "registrations": [
	{"id": "wp-12345", "event_id": "evt3", "changed_at": 1798100290, "status": "cancelled", "waitlisted": false,
	 "ticket": "regular", "price": 125.0, "awaiting_membership": false,
	 "payment_state": "open", "payment_ref": "EVT3-REGwp-12345"}
 ], "more": false, "since": 1798100300, "after_id": 0}
```

- `since` und `after_id` der Antwort gehören in den nächsten Aufruf. Bei
  `more: true` gibt es sofort weitere. Der erste Aufruf beginnt bei `0`/`0`.
- Die letzten Sekunden kommen doppelt; die Website darf eine schon bekannte
  Änderung nicht noch einmal melden.
- Keine personenbezogenen Daten, außer in den Gründen des Teams (siehe oben)
  und bei den von Hand eingetragenen Anmeldungen (siehe unten). Gelöschte Anmeldungen erscheinen nicht.
- Damit es schnell geht, schickt Nextcloud nach einer Änderung einen signierten
  Hinweis an die Event-Adresse: `{"registrations_changed": true}`. Er enthält
  nichts Vertrauliches, und die Website fragt daraufhin selbst nach. Ältere
  Plugins antworten mit `422`, das ist folgenlos.

### Seite mit den Teilnahmebedingungen (ab App 0.0.48, Plugin 3.18.0)

Ändert das Team den Text, schickt Nextcloud ihn signiert an die Event-Adresse:
`{"terms_page": {"text": "…", "changed_at": 1798740000}}`. `text` ist einfacher Text,
`## ` am Zeilenanfang macht eine Überschrift, `- ` eine Liste. Leer heißt: nichts anzeigen.
Antwort: `{"ok": true, "terms_url": "https://…"}`, die Adresse der öffentlichen Seite mit
dem Shortcode `[leiterrunde_teilnahmebedingungen]` oder `""`. Ältere Plugins antworten mit
`422`; Nextcloud versucht es dann alle 15 Minuten wieder.

### Vom Team eingetragene Anmeldungen

Trägt das Team ein Kind in Nextcloud ein, kennt die Website die Anmeldung noch
nicht, soll der Familie aber die üblichen E-Mails schicken. Kann das Plugin das,
sendet es in `changes` zusätzlich `"manual": true` und nennt
`manual_registrations` in den `features` seiner Antwort auf den Event-Push.
Diese Anmeldungen haben eine `id` mit `nc-` am Anfang und bringen mit, was für
die E-Mails nötig ist:

```json
{"id": "nc-te7qzt293tzd", "event_id": "evt3", "status": "active", "…": "…",
 "manual": {"name": "Mia Muster", "email": "familie@example.org", "booking_id": "…"}}
```

- Ohne `"manual": true` fehlt der Block `manual`; ältere Plugins überspringen
  die unbekannte `id`.
- Die Website legt die Anmeldung einmal an und behandelt sie danach wie jede
  andere. Kinder mit derselben `booking_id` stehen in einer E-Mail.
- Ohne E-Mail-Adresse, oder wenn das Team keine E-Mails möchte, erfährt die
  Website nichts von der Anmeldung.
- Einträge vor der Veröffentlichung meldet Nextcloud mit der ersten
  Veröffentlichung.

## Aktion `event_flyer`

Read-only: WordPress holt den freigegebenen Flyer einer Veranstaltung ab.

```json
{
	"action": "event_flyer",
	"flyer": {
		"event_id": "<remote event id>",
		"known_sha256": "<Prüfsumme des vorhandenen Flyers oder leer>"
	}
}
```

Antwort, wenn kein Flyer freigegeben ist (die Website entfernt ihren):

```json
{"ok": true, "flyer": null}
```

Antwort, wenn die Website den aktuellen Flyer schon hat:

```json
{"ok": true, "flyer": {"sha256": "…", "size": 12345}}
```

Antwort mit neuem oder geändertem Flyer:

```json
{"ok": true, "flyer": {"sha256": "…", "size": 12345, "data": "<PDF, Base64>"}}
```

- Nur der neueste Flyer mit Status `approved` verlässt Nextcloud. Offene und
  abgelehnte Flyer, Namen von Hochladenden oder Prüfenden und Speicherpfade
  werden nie übertragen.
- Die Freigabe gilt für genau den geprüften Inhalt (gespeicherte SHA-256). Wird
  die Datei danach geändert, wird sie nicht mehr übertragen. Flyer ohne
  gespeicherte Prüfsumme müssen erneut freigegeben werden.
- Unbekannte oder leere `event_id` → `404`.
- Die Website fragt kurz nach einem Event-Push und danach alle 15 Minuten,
  weil eine Freigabe keinen Push auslöst.

## Bestehende Aktionen (unverändert)

`payment` und `cancel` wie bisher; `registration`-Pflichtfelder und Semantik
sind rückwärtskompatibel — Payloads ohne `child`/`guardian` erzeugen weiterhin
nur eine Registrierung (`child_id`/`guardian_id` = `null`).

## Event-Push (NC → Website)

Beim Publish wird zusätzlich `event_type` (Template-Id, z.B.
`ferienfreizeit_kids`, `zeltlager`, `monatsaktion`), `audience`
(`kids` | `youth` | `both` | `null`) und ein `presale`-Block mitgesendet:

```json
{
	"event_type": "zeltlager",
	"audience": "kids",
	"presale": {
		"enabled": true,
		"until": "2027-01-01",
		"verification_valid_days": 30
	}
}
```

Dazu kommen Anmeldestart, Pause, Preise und Mitgliederprüfung:

```json
{
	"registration": {"starts_at": 1798743600, "enabled": true, "paused": false},
	"website": {"visibility": "list", "tags": ["minis"]},
	"tickets": [{"id": "sibling", "label": "Weiteres Geschwisterkind", "price": 20.0},
	            {"id": "member", "label": "Mitglied", "price": 15.0}],
	"membership": {"own_list": true, "groups": ["Partnerverein"]}
}
```

`fee` ist der reguläre Preis. `starts_at: null` heißt sofort offen.

Ab App 0.0.36: `registration.enabled: false` heißt, dass es über die Website
keine Anmeldung gibt; die Veranstaltung bleibt sichtbar. `paused` ist dann
ebenfalls `true`, damit ältere Plugins keine Anmeldung annehmen.

`website.visibility` legt fest, wo die Veranstaltung steht: `list` überall,
`tag` nur in Listen, die eines ihrer `tags` nennen (Shortcode
`schlagwort="minis"`), `off` nirgends. Bei `tag` und `off` kommt zusätzlich
`"status": "draft"` mit, damit ältere Plugins sie ausblenden; ein Plugin, das
`website` kennt, beachtet `status` nicht. Es meldet `event_visibility` in den
`features` seiner Antwort. Bestehende Anmeldungen und ihre E-Mails laufen in
jedem Fall weiter.

Ab App 0.0.56: `team` nennt Namen für die Veranstaltungsseite, zum Beispiel
`{"leaders": ["Anna Muster"], "others": []}`. `others` ist nur gefüllt, wenn das
Team es für die Veranstaltung ausgewählt hat. Rollen, Nummern und Adressen sendet
Nextcloud nicht. Nach der Veranstaltung sind beide Listen leer. Das Plugin meldet
`event_team` in den `features` (ab 3.22.0).

Ab App 0.0.57: `place` nennt Adresse und Punkt des gespeicherten Ortes, zum Beispiel
`{"address": "Musterstraße 3, 12345 Musterstadt", "lat": 51.5, "lon": 8.1}`. Ohne Punkt sind
`lat` und `lon` `null`. `place` ist `null`, wenn der Ort nicht gespeichert ist, weder Adresse
noch Punkt hat oder das Team ihn nicht auf der Website zeigen will. Notizen sendet Nextcloud
nie. Das Plugin meldet `event_place` in den `features` (ab 3.23.2).

`age` nennt den Altersbereich, zum Beispiel `{"min": 6, "max": 12}`. `null`
heißt ohne Grenze. Es zählt das Alter am `start_date`. Außerhalb des Bereichs
zeigt die Website nur einen Hinweis und nimmt die Anmeldung trotzdem an; das
Team sieht denselben Hinweis in Nextcloud, das ihn selbst berechnet.

`presale.until` ist einschließlich des genannten Tages aktiv. Das Formular kann
damit Hinweise zum Vorverkauf und zur späteren Freigabe anzeigen; die
statusrechtliche Entscheidung trifft ausschließlich Nextcloud. Das Feldset kann
aus `event_type` und `audience` abgeleitet werden.

## Aufbewahrung & Löschung (Server-seitig)

- `PurgeFamilyDataJob` (täglich): fällige Kinder → Registrierungs-PII
  anonymisiert (`name` → „(gelöscht)", Kontaktfelder/`data` leeren), Kind
  gelöscht; Guardians ohne Kinder → ebenfalls gelöscht.
- Zahlungsreferenzen (`payment_ref`, Obligationen im Finanzen-Modul) bleiben
  erhalten — buchhalterische Pflichten sind separat.
- Admin-Löschung einer Familie: `DELETE /apps/leiterrunde_veranstaltungen/api/families/{id}`
  (Capability `families.write`).

Eine vollständige Implementierungsvorgabe inklusive E-Mail-Strategie liegt in
[wordpress-plugin-prompt.md](wordpress-plugin-prompt.md).

## Sicherheitsnotizen für die Plugin-Seite

- Lookup-Antworten niemals cachen oder mit mehr Daten beantworten als geliefert.
- `challenge_token`/`lookup_token`/`merge_token` sind Single-Purpose-Credentials:
  nicht loggen, nicht in URLs dauerhaft einbetten (Merge-Link in E-Mail ist die
  Ausnahme, mit 14-d-TTL). Den Bestätigungscode ebenfalls nicht loggen.
- Den Bestätigungscode sendet ausschließlich Nextcloud an die **gespeicherte**
  Adresse. WordPress kennt diese Adresse nicht und kann sie nicht durch eine
  Angreifer-eigene Adresse ersetzen.
- Zusätzliches Rate-Limit im Plugin auf Lookup- und Code-Schritt legen
  (z.B. 5 Lookup-Versuche und 10 Code-Versuche/IP/10 min). Da alle Sync-Aufrufe
  vom WordPress-Server kommen, ist dieser Plugin-seitige Schutz wichtig.

## Familienseite

Meldet Nextcloud `"family_profile"` in `features`, können Familien ihre Daten auf
der Website ansehen und ändern. Ein Konto gibt es nicht. Alle vier Aktionen
tragen ihre Angaben in `profile`:

| `action` | `profile` | Antwort |
| --- | --- | --- |
| `profile_code` | `email` | `challenge_token`, `expires_at` (15 Minuten) |
| `profile_open` | `email`, `challenge_token`, `code` | `session_token`, `expires_at` (1 Stunde) |
| `profile_show` | `session_token` | `families` |
| `profile_update` | `session_token`, `change` | `families`, neuer Stand |

- `profile_code` antwortet immer gleich, auch bei unbekannter Adresse. Der Code
  geht nur an eine gespeicherte Adresse. Die Antwort dauert bei bekannten
  Adressen länger, weil Nextcloud die E-Mail verschickt; die Website gleicht das aus.
- Die Tokens sind mit dem `secret` aus der `config.php` von Nextcloud signiert,
  nicht mit dem gemeinsamen Secret. Auch eine übernommene Website kommt ohne den
  Code aus dem Postfach an keine Familie.
- `families` enthält Kontaktdaten, Notfallkontakte (nur die letzten beiden
  Ziffern), Kinder und Anmeldungen. Antworten aus dem Formular, zum Beispiel
  Allergien, sind nicht dabei.

`change` enthält immer `family` (`ref`) und `version` und dazu genau eins:

- `contact`: `mobile`, `phone`
- `address`: `street`, `house_number`, `zip`, `city`
- `add_emergency_contact`: `name`, `phone`
- `remove_emergency_contact`: `ref`
- `cancel_registration`: `ref` der Anmeldung. Geht, solange `can_cancel` wahr ist:
  bis zum Ende des 14. Tages nach der Anmeldung (`cancel_until`, deutsche Zeit)
  und nur vor dem ersten Tag der Veranstaltung.

Namen, Geburtsdaten und die E-Mail-Adresse ändert nur das Team.

Fehler: 403 `invalid or expired verification code` oder `invalid or expired
profile session`, 404 `unknown family` oder `unknown registration`, 409 `family
changed meanwhile` (jemand hat die Familie inzwischen geändert), 422 `last
emergency contact`, `too many emergency contacts`, `cancellation period over`
und `invalid …` bei ungültigen Angaben.

## Eigene Anmeldebestätigung und Bankkonto (ab App 0.0.23, Plugin 3.10.0)

Zwei optionale Felder im Event-Push. Fehlen sie, gilt das bisherige Verhalten.

- `confirmation_mail`: `{subject, body}` ersetzt die normale Bestätigung. Alles,
  was zur Veranstaltung gehört, ist schon eingesetzt. Das Plugin ersetzt nur noch
  `{kind}`, `{zahlung}`, `{überweisung}`, `{familie}`, `{widerruf}` und `{kontakt}`.
  Solange eine Angabe fehlt, sendet Nextcloud das Feld nicht.
- `bank_account`: `{holder, iban, bic, bank}`, Konto aus `leiterrunde_finanzen`.
  `holder`, `bic` und `bank` können leer sein. Ab Plugin 3.21.0 ist es die einzige
  Quelle: Fehlt das Feld, nennt die Website nur Betrag und Verwendungszweck. Ältere
  Plugins nehmen dann das Konto aus ihren Einstellungen. Solange es bei einer
  Veranstaltung mit Beitrag fehlt, bestätigt Nextcloud keine Anmeldung und sendet
  `registration.confirmation` als `manual` (ab App 0.0.55).

Die Antwort nennt in `features`, was das Plugin davon kennt, zum Beispiel
`["confirmation_mail", "bank_account"]`.
