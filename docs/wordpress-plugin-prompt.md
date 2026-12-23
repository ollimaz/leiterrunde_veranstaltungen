# WordPress plugin implementation prompt

Copy the text below into the coding agent or use it as the implementation specification for the WordPress plugin.

---

Build a production-ready WordPress plugin named `leiterrunde-anmeldung`. It is the public registration frontend for events managed in the Nextcloud apps `leiterrunde` and `leiterrunde_veranstaltungen`. Nextcloud is authoritative for event data, family linkage, pre-sale access, registration status, and payment references. WordPress renders forms, sends user-facing lifecycle emails, and proxies signed sync calls. Never let the browser talk directly to Nextcloud.

> Since app version 0.0.13 the protocol also covers registration start, pause,
> ticket types, member numbers and sibling bookings. `docs/sync-protocol.md` is
> authoritative where this prompt differs. The partner association list now
> comes with the event push, not from a plugin setting.

## 1. Technology and project constraints

- WordPress plugin, PHP >= 8.1, no Composer dependency unless strictly necessary.
- Use WordPress APIs: `register_rest_route`, `wp_remote_post`, `wp_mail`, transients, cron, settings API, escaping/sanitization functions.
- German UI and German email copy by default; make strings translatable.
- No JavaScript framework requirement. Progressive enhancement is acceptable; the form must remain understandable if JavaScript fails after a submitted form.
- Do not expose the shared secret, sync tokens, challenge tokens, lookup tokens, merge tokens, or Nextcloud internal IDs in JavaScript source, HTML comments, logs, or browser-visible error details.
- Support HTTPS only in production. A plain HTTP Nextcloud URL may be accepted only behind an explicit local-development setting.
- Do not disable TLS certificate verification.

## 2. Configuration

Provide an admin settings page with:

- Nextcloud sync endpoint URL, normally `https://<host>/index.php/apps/leiterrunde/api/sync` or the deployment-specific pretty URL.
- Shared secret. Prefer constants in `wp-config.php`:

  ```php
  define('LR_NC_SYNC_URL', 'https://cloud.example.org/index.php/apps/leiterrunde/api/sync');
  define('LR_SHARED_SECRET', '...');
  ```

  Constants override database settings. Never print the secret back into the admin HTML.
- Sender name/email for lifecycle mails.
- Optional trusted-proxy setting for rate-limit IP resolution.
- Optional retention days for local registration notification data.
- Membership group list (one per line): the group names offered in the
  registration form's membership select. Must exactly match the Nextcloud
  setting `membership_groups`; the server validates against its own list
  and silently discards unknown group names.

Store the secret only server-side. If it is stored in a WP option, mask it in the UI and do not include it in export/diagnostic output.

## 3. HMAC sync protocol

Both directions use the same signature scheme:

```text
X-LR-Timestamp: <unix timestamp>
X-LR-Signature: hex HMAC-SHA256("<timestamp>\n<raw request body>", shared_secret)
```

Rules:

- Sign the exact raw JSON string that is transmitted. Do not decode/re-encode before signing.
- Verify the exact raw body received. Do not verify a re-serialized array.
- Reject missing/non-numeric timestamps, clock skew over 300 seconds, and invalid signatures using `hash_equals`.
- Return generic errors for authentication failures.
- Use a timeout of 15 seconds for outbound calls and retry transient network failures with backoff.

Implement and unit-test helper functions equivalent to:

```php
function lr_sign_body(string $rawBody, string $timestamp, string $secret): string {
    return hash_hmac('sha256', $timestamp . "\n" . $rawBody, $secret);
}
```

## 4. Inbound event push from Nextcloud

Create a signed REST endpoint:

```text
POST /wp-json/leiterrunde-anmeldung/v1/event
```

It receives payloads like:

```json
{
  "id": 3,
  "title": "Zeltlager",
  "description": "...",
  "start_date": "2027-07-01",
  "end_date": "2027-07-05",
  "location": "...",
  "fee": 25.0,
  "capacity": 30,
  "reg_deadline": "2027-06-01",
  "reg_fields": [],
  "event_type": "zeltlager",
  "audience": "kids",
  "presale": {
    "enabled": true,
    "until": "2027-01-01",
    "verification_valid_days": 30
  }
}
```

Requirements:

- Verify the inbound HMAC before parsing business data.
- Store events in a custom post type or a well-structured option/table abstraction. The storage choice must be documented.
- Make the endpoint idempotent: repeated pushes for the same Nextcloud `id` update the existing event and return the same stable `remote_id`.
- Return HTTP 2xx with `{"remote_id":"<stable plugin-side event id>"}`. This `remote_id` is what the plugin must send back later as `event_id` in `family_verify`, `registration`, and `registration_status` calls.
- Sanitize all event data before storing; escape all output. Treat `reg_fields` as untrusted schema input and enforce size/type limits.
- Preserve `presale.enabled`, `presale.until`, and `presale.verification_valid_days` verbatim. `presale.until` is inclusive.
- Do not expose draft/non-published events publicly merely because the endpoint received them; only render events with the expected event metadata required by the form.

## 4a. Event flyer

An approval in Nextcloud does not trigger an event push. Fetch the flyer with the signed, read-only action `event_flyer` shortly after each event push and then every 15 minutes:

```json
{
  "action": "event_flyer",
  "flyer": {
    "event_id": "<remote event id>",
    "known_sha256": "<checksum of the stored flyer or empty>"
  }
}
```

Responses:

```json
{"ok": true, "flyer": null}
```

```json
{"ok": true, "flyer": {"sha256": "...", "size": 12345}}
```

```json
{"ok": true, "flyer": {"sha256": "...", "size": 12345, "data": "<PDF, Base64>"}}
```

- `flyer: null`: no approved flyer. Remove the stored flyer and its image.
- No `data`: the stored flyer is still current. Keep it.
- With `data`: decode strictly, then verify the SHA-256 checksum, the `%PDF` header and the 20 MB limit before storing. Discard the file if any check fails.
- Show page 1 as an image with a link to the PDF.
- On network or server errors keep the stored flyer; only an explicit `null` removes it.
- Only the newest approved flyer is sent. Pending or rejected flyers, uploader/reviewer names and storage paths are never part of the response.

## 5. Public form flow

Implement a shortcode/block, for example `[leiterrunde_anmeldung]`, that renders the current event registration form. The flow is deliberately multi-step.

### Step A: family lookup

Inputs: child first name, child last name, birthdate (`Y-m-d`). The form must explain that existing families can be recognized to avoid duplicate data.

Send the browser request to a same-origin WordPress REST endpoint. WordPress validates and rate-limits it, then sends this signed request to Nextcloud:

```json
{
  "action": "family_lookup",
  "lookup": {
    "first_name": "Emma",
    "last_name": "Mustermann",
    "birthdate": "2014-03-02"
  }
}
```

Possible responses:

```json
{"ok":true,"found":false}
{"ok":true,"found":"ambiguous"}
{"ok":true,"found":true,"masked_email":"m***@e***.org","masked_phone":"**** *****67","challenge_token":"...","expires_at":1714507200}
```

Behavior:

- `found:false` → continue to the normal registration form.
- `found:"ambiguous"` → do not guess; ask the family to contact the team.
- `found:true` → tell the user only that a code was sent to the masked address. Never ask the user where to send this code. Nextcloud has already sent it to the stored guardian address.
- Keep `challenge_token` only server-side or in a short-lived, HttpOnly, SameSite cookie/transient reference. Do not write it to localStorage. If it must round-trip through the browser, treat it as a credential and do not log it.

### Step B: email-code verification

When a challenge exists, ask for the 8-character code. Normalize whitespace, hyphens, and case in the UI but preserve no more input than necessary.

WordPress sends:

```json
{
  "action": "family_verify",
  "verify": {
    "challenge_token": "<token>",
    "code": "ABCD2345",
    "event_id": "<remote event id>"
  }
}
```

Successful response:

```json
{
  "ok": true,
  "verified": true,
  "lookup_token": "<token>",
  "expires_at": 1714507200,
  "presale_access": true,
  "presale_expires_at": 1714507200
}
```

Behavior:

- A wrong/expired code returns `403 invalid or expired verification code`; show a generic message and allow retry within rate limits.
- Do not reveal before successful verification whether the child has pre-sale access.
- If `presale_access` is true, the UI may say that this participant is verified for immediate registration. If false during active pre-sale, explain that the registration will be provisional until the pre-sale ends.
- Store `lookup_token` only server-side or in a short-lived secure session/transient reference. It is a bearer credential valid for two hours.
- If no family is found, the user continues unverified; do not pretend that a manually entered matching email proves ownership.

### Step C: registration

Render fields from the event's `reg_fields`, plus child and guardian master-data fields. Include a clear consent checkbox for storing family data for future registrations.

WordPress creates a unique registration id (for example `wp-<uuid4>`) and sends:

```json
{
  "action": "registration",
  "registration": {
    "id": "wp-12345",
    "event_id": "<remote event id>",
    "name": "Emma Mustermann",
    "email": "max@example.org",
    "phone": "+49 ...",
    "data": {"swim":"Bronze","dietary":"vegetarisch"},
    "child": {"first_name":"Emma","last_name":"Mustermann","birthdate":"2014-03-02"},
    "guardian": {
      "name":"Max Mustermann",
      "email":"max@example.org",
      "phone":"...",
      "mobile":"...",
      "street":"Musterstr.",
      "house_number":"12",
      "zip":"12345",
      "city":"Musterstadt",
      "emergency_name":"Marta Mustermann",
      "emergency_phone":"..."
    },
    "consent": true,
    "lookup_token": "<only after successful family_verify>",
    "membership_group": "<only when the attendee declares membership; exact group name>"
  }
}
```

Important behavior:

- Never send a browser-supplied `status` as authoritative. The plugin may omit `status` for new registrations. Nextcloud decides `active` versus `pending`.
- Build the sync payload server-side from an explicit allowlist. Never forward the raw browser JSON object; in particular browsers must not control `status`, `payment_state`, `payment_ref`, internal ids, or extra keys.
- `child` and `guardian` must either both be present or both absent; this plugin should normally send both.
- Membership declaration: during pre-sale the form may show a checkbox like
  “Die angemeldete Person ist Mitglied in einer dieser Gruppen” plus a select
  built from the configured group list. Only include `membership_group` when the
  attendee actually selects a group; never invent or default it. This is a
  self-declaration only — it creates a verification request that a team member
  must approve in Nextcloud. It never confirms the registration by itself.
  Send it as a plain string (max 200 chars) chosen from the configured list.
- Do not send a `lookup_token` that was not returned by `family_verify` in the current flow.
- Handle validation errors without exposing internal details.

Nextcloud response includes at least:

```json
{
  "ok": true,
  "registration_id": 88,
  "status": "pending",
  "presale_access": false,
  "payment_ref": null,
  "child_id": 5,
  "guardian_id": 2,
  "email_match": false,
  "merge_token": null
}
```

Interpretation:

- `status:"active"` → registration is confirmed immediately. If `payment_ref` is present and payment is due, payment instructions may be shown/emailed.
- `status:"pending"` → registration is received but not confirmed. Do not show payment instructions or a guaranteed place. Explain that approval happens automatically after `presale.until` or earlier if the team verifies the participant.
- `presale_access` is informational only; `status` remains authoritative.
- `membership_claim` (when a declaration was sent) is one of `pending`
  (verification request recorded — a team member will check it), `verified`
  (membership already verified, registration may be active immediately),
  `invalid_group` (group unknown/discarded — configuration drift between
  plugin and Nextcloud; log it), or `null` (no declaration processed).
  When `pending`, the confirmation copy may say that the membership claim
  is being checked and approval may happen earlier than the pre-sale end.
- Store only the operational data needed for status polling and email notification: plugin registration id, remote event id, Nextcloud registration id, child display name, guardian email, status, payment state/reference, timestamps, and notification flags. Do not keep the full form payload in WordPress unless there is a documented operational need.

## 6. Pre-sale UX rules

Use the event's pushed `presale` object for explanatory copy only:

- If `presale.enabled && presale.until >= today`, show: “Vorverkauf bis {date}. Verifizierte Teilnehmende werden sofort bestätigt; andere Anmeldungen werden zunächst vorgemerkt.”
- If pre-sale has ended, do not show a warning that would imply registrations remain pending.
- Never calculate final approval in the browser. Display the `status` returned by Nextcloud.
- Do not treat capacity as a guarantee; Nextcloud does not delegate final registration approval to WordPress.

## 7. Email strategy

Use this exact responsibility split.

| Email | Sender | Recipient | Trigger | Required content/behavior |
| --- | --- | --- | --- | --- |
| Family verification code | Nextcloud | Stored guardian email address | Successful `family_lookup` hit | 8-character code, 30-minute validity, no links, child first name, ignore instructions. WordPress never sees the unmasked stored address. |
| Registration received, pending | WordPress | Email submitted in the form | Successful registration response with `status:"pending"` | Confirm receipt only. Say the place is not confirmed yet, mention expected approval after `presale.until`, no payment instructions. |
| Registration confirmed | WordPress | Email submitted in the form | Initial response already `status:"active"`, or status poll observes `pending` → `active` | Confirm registration, include event details, include `payment_ref`/payment instructions only once active. |
| Family merge verification | WordPress | Email submitted in the form when `email_match:true` | Registration response contains `merge_token` | Link valid up to 14 days that starts the merge verification flow. Warn recipient to ignore it if they did not register. |
| Failure/support notification | WordPress | Site admin or configured operations address | Repeated sync/mail failure | Operational metadata only, never secrets, tokens, full payload PII, or verification codes. |

Additional mail rules:

- Implement templates as filterable plain-text templates; simple HTML is optional but all interpolated values must be escaped.
- The lookup verification-code mail is intentionally not a WordPress responsibility. Do not duplicate it in WordPress.
- Do not send payment instructions while a registration is `pending`.
- Avoid duplicate approval mails. Store a notification flag/version after successful `wp_mail` queueing/sending.
- Include an unsubscribe-independent service-message notice; these are transactional mails, not marketing mails.

## 8. Approval polling

Register a WordPress cron job every 15 minutes.

For each locally stored registration with status `pending`, send:

```json
{
  "action": "registration_status",
  "registration": {
    "id": "wp-12345",
    "event_id": "<remote event id>"
  }
}
```

Response:

```json
{
  "ok": true,
  "registration_id": 88,
  "status": "active",
  "payment_state": "open",
  "payment_ref": "EVT3-REGwp-12345",
  "presale_access": false
}
```

Rules:

- The action is read-only and returns no names, emails, or form answers.
- On `pending` → `active`, update local state, queue/send the confirmation email, and store the payment reference.
- On cancellation, stop polling and optionally notify according to a clearly documented policy.
- Continue polling reasonable pending records even after errors, with exponential backoff. Stop after event end plus the configured retention/grace period.
- Manual approval in Nextcloud is observed through the same polling path; no separate webhook is required.

## 9. Family merge verification flow

If registration returns `email_match:true` and `merge_token`, WordPress sends the merge email to the submitted email address. The link points to a same-origin WordPress page/endpoint containing the token.

When opened:

1. Validate that the token shape is plausible and not expired client-side only as a UX optimization; Nextcloud remains authoritative.
2. Ask the user to confirm the merge.
3. Server-side send:

   ```json
   {"action":"guardian_verify","verify":{"merge_token":"<token>"}}
   ```

4. Show only success/failure, not family data.

Never list what data will be merged before verification. Do not log the token. The token may appear in this email link because email possession is the authentication factor; use HTTPS and do not copy it into analytics or referer-bearing external links.

## 10. Browser-facing endpoints and rate limiting

Use separate public REST endpoints, for example:

```text
POST /wp-json/leiterrunde-anmeldung/v1/public/lookup
POST /wp-json/leiterrunde-anmeldung/v1/public/family-verify
POST /wp-json/leiterrunde-anmeldung/v1/public/register
POST /wp-json/leiterrunde-anmeldung/v1/public/merge-confirm
```

They are unauthenticated because families are not WordPress users, so they need explicit abuse controls:

- Lookup: maximum 5 requests per end-user IP per 10 minutes and a conservative daily cap.
- Code verification: maximum 10 attempts per IP per 10 minutes, and maximum 5 attempts per challenge token hash.
- Registration: maximum 10 submissions per IP per hour plus duplicate submission protection.
- Add a honeypot field and a short minimum fill-time check. Optional Turnstile/reCAPTCHA support may be configurable but must not be required for core operation.
- Use `REMOTE_ADDR` by default. Honor `X-Forwarded-For` only when the trusted-proxy setting is explicitly configured.
- Rate-limit transients must store hashes, not raw IP addresses, where practical.
- Return generic errors; do not distinguish “code wrong” from “token invalid” beyond what Nextcloud already exposes.
- Enforce request size limits and strict scalar types/lengths before proxying. Match Nextcloud's contract: remote ids ≤100 chars; person/street/city/emergency names ≤255; email ≤320; phone/mobile/emergency phone ≤100; house number ≤30; zip ≤20; `payment_ref` ≤200; registration `data` must be a JSON object of at most 16 KiB serialized. New registrations require a non-empty `name`.

## 11. Data protection and retention

- Nextcloud is the system of record for registrations and family data.
- Keep the minimum operational subset in WordPress for emails and polling.
- Do not store verification codes, `challenge_token`, `lookup_token`, or `merge_token` in plain logs. Store transient references by hash where possible and expire them quickly.
- Redact tokens, emails, phone numbers, child names, and addresses from debug logs.
- Document the retention period for local notification data. Delete or anonymize it after the event plus the configured grace period.
- The consent checkbox must be unchecked by default and use clear German text.
- Do not use registration/lookup traffic for analytics or advertising.

## 12. Error handling and resilience

- Network failure during registration: because Nextcloud may or may not have processed the request, do not blindly resend with a new registration id. Retry with the same plugin registration id, which Nextcloud uses for idempotent upsert semantics.
- Event push retries must be idempotent.
- Show a generic error to users and provide an operations reference id. The reference id must not be guessable or expose sequence counts.
- Admin diagnostics may show sync status and redacted error messages, but not secrets/tokens/full PII payloads.
- Failed verification-code delivery is already surfaced by Nextcloud as `503 verification email could not be sent`; tell the user to try again later or contact the team.

## 13. Required automated tests

At minimum, implement tests or a test harness for:

1. HMAC generation and verification using a fixed vector, including timestamp skew rejection.
2. Exact raw-body verification: modifying one byte invalidates the signature.
3. Inbound event push idempotency and stable `remote_id`.
4. `family_lookup` response handling for `found:false`, `found:"ambiguous"`, and challenge responses.
5. `family_verify` success/failure behavior, including no pre-sale disclosure before verification.
6. Registration payload construction: no attacker-controlled status, correct child/guardian shape, lookup token only after verification.
6a. Membership declaration: `membership_group` is only sent when explicitly selected, matches the configured list exactly, and is never defaulted or invented.
7. Pending registration does not trigger payment instructions.
8. Cron polling sends confirmation exactly once after `pending` → `active`.
9. Rate limiting by IP and challenge-token hash.
10. Logging redaction for tokens and PII.

## 14. Manual acceptance matrix

Before release, manually test against a real Nextcloud development instance:

- Event without pre-sale: registration is immediately `active`.
- Event with active pre-sale, unknown child: registration response is `pending`; no payment instruction is sent.
- Same pending registration after `presale.until`: Nextcloud auto-activates it, WP cron observes it, confirmation email arrives exactly once.
- Child granted pre-access in Nextcloud: lookup sends a code to the stored guardian address; correct code returns `presale_access:true`; registration is immediately `active`.
- Membership declaration during pre-sale: response contains `membership_claim:"pending"` and registration is `pending` (no immediate activation); after a verifier approves the membership in Nextcloud, the next status poll returns `active`.
- Membership declaration with a group not configured in Nextcloud: registration still succeeds, `membership_claim` is `invalid_group`, no verification request appears in Nextcloud.
- Child with already verified membership: registration is immediately `active` during pre-sale even without any new declaration.
- Wrong/tampered/expired code fails with generic error.
- Revoked/expired pre-access does not activate a new registration during pre-sale.
- Pre-access granted after a pending registration: polling or subsequent status check observes activation and sends confirmation once.
- Duplicate registration retry with the same plugin registration id does not create duplicate registrations.
- Ambiguous family lookup shows the contact-team path.
- Merge token flow sends mail to the submitted colliding email and merges only after confirmation.
- Browser cannot read the shared secret or unmasked stored guardian email from HTML, JS, REST responses, or logs.

## 15. Deliverables

Produce:

- The complete plugin source in a new `leiterrunde-anmeldung/` directory.
- A `README.md` with installation, configuration, cron, email, privacy, and troubleshooting instructions.
- German default copy for UI and emails.
- Tests or a documented local test harness.
- A security checklist confirming each item in sections 3, 10, and 11.
