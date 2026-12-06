# Leiterrunde – Veranstaltungen (Events)

Module app of the [Leiterrunde](https://github.com/ollimaz/leiterrunde) suite:
events with team, costs and registrations, synchronized with the public
website.

> **Requires** the core app [`leiterrunde`](https://github.com/ollimaz/leiterrunde)
> to be enabled first.

## Features

- **Events** — full event management with dates, location, fee, capacity, registration deadline and configurable registration fields
- **Templates & timeline** — configurable event templates prefill event settings and materialize deadline/subsidy milestones on a per-event timeline; reusable registration-field sets and timeline presets can be shared by multiple templates
- **Team & costs** — team assignment with role checks (`team-check`) and cost tracking per event
- **Registrations** — inbound registration sync from the public website, verified by the core app's HMAC-signed sync endpoint
- **Outbound sync** — published events are pushed to the website (`POST <remote_url>/wp-json/leiterrunde-anmeldung/v1/event`, signed JSON payload); failed pushes are retried by `SyncRetryJob` (15 min)
- **Payment obligations** — registrations create/cancel obligations via the finances module (`IObligationProvider`) when it is active
- **Dashboard widget** — upcoming events on the Nextcloud dashboard

## Requirements

- Nextcloud 29 – 36
- Enabled [`leiterrunde`](https://github.com/ollimaz/leiterrunde) app
- For website sync: the `leiterrunde-anmeldung` WordPress plugin and a shared
  secret configured in the admin settings

## Installation

```bash
cd /path/to/nextcloud/apps
git clone https://github.com/ollimaz/leiterrunde_veranstaltungen.git
occ app:enable leiterrunde          # core, once
occ app:enable leiterrunde_veranstaltungen
```

## API

Base path `/apps/leiterrunde_veranstaltungen/api` — authentication as in the
core app (session + `requesttoken`, or HTTP Basic + `OCS-APIRequest: true`).

| Verb | Paths |
|---|---|
| GET | `/events`, `/events/team-roles`, `/events/templates`, `/template-presets`, `/events/{id}`, `/events/{id}/calculation`, `/events/{id}/team-check`, `/events/{id}/team`, `/events/{id}/costs`, `/events/{id}/milestones`, `/registrations`, `/settings` |
| POST | `/events`, `/templates`, `/template-presets/reg-fields`, `/template-presets/milestones`, `/events/{id}/publish`, `/events/{id}/team`, `/events/{id}/costs`, `/events/{id}/milestones`, `/backfill-obligations` |
| PUT | `/events/{id}`, `/templates/{id}`, `/template-presets/reg-fields/{id}`, `/template-presets/milestones/{id}`, `/events/{id}/milestones/{milestone_id}`, `/registrations/{id}`, `/settings` |
| DELETE | `/events/{id}`, `/templates/{id}`, `/template-presets/reg-fields/{id}`, `/template-presets/milestones/{id}`, `/events/{id}/costs/{cost_id}`, `/events/{id}/team/{member_id}`, `/events/{id}/milestones/{milestone_id}` |

The inbound sync endpoint itself lives in the core app:
`POST /apps/leiterrunde/api/sync` — see the
[core README](https://github.com/ollimaz/leiterrunde#sync-protocol) for the
payload and signature format.

## Localization

Source strings are English; the maintained translation is German (informal
"du"). Only `l10n/de.json` is maintained — the generated `de.js`,
`de_DE.json` and `de_DE.js` are built with
[`l10n-tools`](https://github.com/ollimaz/leiterrunde/tree/main/l10n-tools)
from the core app.

## Development

```bash
cd tests && phpunit -c phpunit.xml
```

## License

[AGPL-3.0-or-later](LICENSE)
