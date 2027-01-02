# Leiterrunde: Veranstaltungen

**Freizeiten, Zeltlager und Aktionen planen, mit Anmeldung über eure Website:** Familien melden ihre Kinder in WordPress an, und das Team hat alles in Nextcloud, von der Warteliste bis zum Kiosk im Lager.

*English: events and registrations for a youth leader team in Nextcloud, connected to a WordPress website. The interface is available in German and English.*

[Im Nextcloud App Store](https://apps.nextcloud.com/apps/leiterrunde_veranstaltungen) · [Alle Versionen](https://github.com/ollimaz/leiterrunde_veranstaltungen/releases) · [Änderungen](CHANGELOG.de.md) · [Fehler melden](https://github.com/ollimaz/leiterrunde_veranstaltungen/issues)

![Eine Veranstaltung mit Aufgaben, Zeitplan und Team](.github/screenshots/veranstaltung.png)

## Was die App kann

### Planen

- **Alles auf einer Seite:** offene Aufgaben, Zeitplan, Team, Anmeldungen und Kosten.
- **Tagesplan:** Programm, Mahlzeiten und Dienste für jeden Tag, mit Uhrzeit, Ort und Zuständigen. Ein normaler Tag kommt aus der Vorlage, und die Dienste wandern jeden Tag weiter.
- **Vorlagen:** Einstellungen, Fragen und Fristen einmal anlegen und für die nächste Freizeit wieder verwenden.
- **Team:** Mit der App Schulungen seht ihr, wer einsatzbereit ist.
- **Belege und Beiträge:** Mit der App Finanzen lädt das Team Belege direkt hoch, und offene Beiträge entstehen von selbst.

### Regelmäßige Treffs

- **Ohne Anmeldung:** zum Beispiel eine wöchentliche Gruppe, mit Rhythmus, Uhrzeit, Ort, Alter und Pausen wie Ferien.
- **Auf der Website** stehen die nächsten Termine von selbst.

### Orte

- **Gespeicherte Orte** mit Karte, Notizen für das Team und allem, was dort schon war.
- **Keine doppelten Einträge:** Beim Eintragen schlägt die App bekannte Orte vor.
- Karte und Adresssuche kommen von [OpenStreetMap](https://www.openstreetmap.org/copyright), kostenlos und ohne Konto. Eine andere Adresssuche (Nominatim) stellt ihr mit `occ config:app:set leiterrunde_veranstaltungen geocoder_url --value=…` ein, `off` schaltet sie aus.

### Anmeldungen

- **Über die Website:** mit dem WordPress-Plugin [Leiterrunde Anmeldung](https://github.com/ollimaz/leiterrunde-anmeldung). Start, Pause, Preise und Fragen stellt ihr in Nextcloud ein.
- **Von Hand:** Anmeldungen auf Papier tragt ihr direkt ein, mit Suche nach bekannten Familien.
- **Warteliste, Altersgrenzen, Vorverkauf für Mitglieder und Geschwisterpreis** sind eingebaut.
- **Familien:** Bekannte Familien müssen nicht alles neu eingeben. Eltern ändern Telefonnummern, Adresse und Notfallkontakte selbst.

![Anmeldungen mit Beitrag und Zahlungsstand](.github/screenshots/anmeldungen.png)

### Nachrichten

- **E-Mails an Familien:** an alle oder nur einzelne. Eine Packliste geht auf Wunsch auch an alle, die sich später anmelden.
- **Vorlagen mit Platzhaltern** und ein eigener Text für die Anmeldebestätigung.

### Kiosk

- **Taschengeld statt Bargeld:** einzahlen, einkaufen, am Ende das restliche Guthaben auszahlen.
- **Tageslimit** für alle, für einzelne Kinder und Tage änderbar.
- **Geht auch ohne Internet:** Die Kasse verkauft weiter und überträgt alles, sobald sie wieder online ist. Lasst die Seite dabei offen und nutzt offline nur einen Laptop.

![Verkaufen an der Kasse](.github/screenshots/kiosk.png)

![Taschengeld und Limits](.github/screenshots/taschengeld.png)

### Datenschutz

- Alle Daten liegen in eurer Nextcloud. Familien ohne Einwilligung werden nach der Veranstaltung wieder gelöscht.
- Kontaktdaten, Antworten und Zahlungen einer Veranstaltung sieht nur ihr Team, alle Familien sehen nur Admins. Beides könnt ihr über Rechte ändern.
- Öffnet ein Konto ungewöhnlich viele verschiedene Familien, wird es langsamer und am Ende gesperrt, bis ihr es freigebt.

## Die Apps der Leiterrunde

| App | Wofür |
|---|---|
| [Leiterrunde](https://github.com/ollimaz/leiterrunde) | Personen, Rollen und Rechte, Dokumente. Grundlage für alle anderen Apps |
| [Veranstaltungen](https://github.com/ollimaz/leiterrunde_veranstaltungen) | Freizeiten und Aktionen mit Anmeldungen, Familien, Nachrichten und Kiosk |
| [Finanzen](https://github.com/ollimaz/leiterrunde_finanzen) | Auslagen, Zahlungseingänge, Bankkonten |
| [Schulungen](https://github.com/ollimaz/leiterrunde_schulungen) | Nachweise, Führungszeugnisse, Erinnerungen |
| [Messdienerplan](https://github.com/ollimaz/leiterrunde_messdienerplan) | Dienstplan mit Abfrage und automatischer Einteilung |
| [Leiterrunde Anmeldung](https://github.com/ollimaz/leiterrunde-anmeldung) | WordPress-Plugin: Anmeldung auf eurer Website |

## Installation

Ihr braucht Nextcloud 29 bis 36 und zuerst die App [Leiterrunde](https://github.com/ollimaz/leiterrunde).

1. In Nextcloud als Administrator „Apps“ öffnen und nach „Leiterrunde“ suchen.
2. Zuerst „Leiterrunde“ installieren, dann „Veranstaltungen“.
3. Rechte prüfen: Verwaltungseinstellungen, „Leiterrunde“, „Rollen & Berechtigungen“.
4. Für die Anmeldung auf der Website das WordPress-Plugin [Leiterrunde Anmeldung](https://github.com/ollimaz/leiterrunde-anmeldung) installieren.
5. In den Verwaltungseinstellungen unter „Leiterrunde“ die Adresse der Website eintragen und das gemeinsame Secret erzeugen. Dasselbe Secret kommt in die Einstellungen des Plugins. Gebt es sonst niemandem.
6. Eine Veranstaltung anlegen und veröffentlichen. Sie erscheint dann auf der Website.

## For developers

This part is in English, like the source code.

### Install from source

```bash
cd /path/to/nextcloud/apps
git clone https://github.com/ollimaz/leiterrunde.git
git clone https://github.com/ollimaz/leiterrunde_veranstaltungen.git
occ app:enable leiterrunde
occ app:enable leiterrunde_veranstaltungen
```

### How it works

- Published events are pushed to the website (`POST <remote_url>/wp-json/leiterrunde-anmeldung/v1/event`, signed JSON). `SyncRetryJob` repeats failed pushes every 15 minutes.
- Changed or deleted registrations and flyers are announced to the same address, with ids only. Each notice stays in `lr_web_notices` until the website answers `{"ok": true}`, for at most 7 days. Without changes there is one call a day.
- Registrations arrive through the signed sync endpoint of the core app.
- Registrations create and cancel payment obligations through `IObligationProvider` when the Finances app is active.
- Family data is linked with consent, checked with a code by email and removed by a purge job.

### API

Base path `/apps/leiterrunde_veranstaltungen/api` — authentication as in the
core app (session + `requesttoken`, or HTTP Basic + `OCS-APIRequest: true`).

| Verb | Paths |
|---|---|
| GET | `/locations`, `/locations/{id}`, `/events`, `/events/team-roles`, `/events/templates`, `/template-presets`, `/events/{id}`, `/events/{id}/calculation`, `/events/{id}/team-check`, `/events/{id}/team`, `/events/{id}/costs`, `/events/{id}/milestones`, `/gaps`, `/events/{id}/gaps`, `/events/{id}/schedule`, `/events/{id}/duties`, `/events/{id}/archive`, `/archive`, `/archive/{id}`, `/events/{id}/presale-access`, `/events/{id}/presale-candidates`, `/registrations`, `/families`, `/families/{id}`, `/settings` |
| POST | `/locations`, `/locations/{id}/merge`, `/location-search`, `/events`, `/templates`, `/template-presets/reg-fields`, `/template-presets/milestones`, `/events/{id}/publish`, `/events/{id}/archive`, `/events/{id}/presale-access`, `/events/{id}/team`, `/events/{id}/costs`, `/events/{id}/milestones`, `/events/{id}/schedule`, `/events/{id}/schedule/from-template`, `/backfill-obligations`, `/settings/secret/regenerate` |
| PUT | `/locations/{id}`, `/events/team-roles`, `/events/{id}`, `/events/{id}/team/{member_id}`, `/events/{id}/gaps`, `/templates/{id}`, `/template-presets/reg-fields/{id}`, `/template-presets/milestones/{id}`, `/events/{id}/milestones/{milestone_id}`, `/events/{id}/schedule/{entry_id}`, `/events/{id}/duties`, `/registrations/{id}`, `/settings` |
| DELETE | `/locations/{id}`, `/events/{id}`, `/events/{id}/presale-access/{access_id}`, `/templates/{id}`, `/template-presets/reg-fields/{id}`, `/template-presets/milestones/{id}`, `/events/{id}/costs/{cost_id}`, `/events/{id}/team/{member_id}`, `/events/{id}/milestones/{milestone_id}`, `/events/{id}/schedule/{entry_id}`, `/families/{id}`, `/registrations/{id}` |

The inbound sync endpoint itself lives in the core app:
`POST /apps/leiterrunde/api/sync` — see the
[sync protocol documentation](docs/sync-protocol.md) for the payload,
pre-sale, family-verification and signature formats. The WordPress plugin
implementation specification is in
[docs/wordpress-plugin-prompt.md](docs/wordpress-plugin-prompt.md).

### Localization

Source strings are English; the maintained translation is German (informal
"du"). Only `l10n/de.json` is maintained — the generated `de.js`,
`de_DE.json` and `de_DE.js` are built with
[`l10n-tools`](https://github.com/ollimaz/leiterrunde/tree/main/l10n-tools)
from the core app.

### Development

```bash
cd tests && phpunit -c phpunit.xml
```

## Lizenz

[AGPL-3.0-or-later](LICENSE)
