# Device-bound sessions

Every web session at the hub is tied to the computer it came from. Signing
in with the computer, pairing it, or pressing **Open** in UPLB Signature (the
desktop agent) starts a hub session that knows which computer started it.
Ending things on that computer ends the sessions:

| What happens | Sessions ended | Reason |
|---|---|---|
| The person signs out in that browser | that one | `signed_out` |
| Idle longer than `hub.sessions.idle`, or older than `hub.sessions.absolute` | that one | `expired` |
| **Sign out everywhere** (or one browser) in the agent | that computer's | `sign_out_everywhere` |
| **Unpair** in the agent, or a revoke from *My signing devices* | that computer's | `device_unpaired` |
| An admin releases the computer | that computer's | `released` |
| HR reports the person separated | the person's | `separated` |
| The identity moves to a new computer | the person's | `transferred` |

Each start and end is also an event for the other apps (performance, amp,
sims…), over Kafka and, for apps without broker access, the signed
webhooks. An app that signed someone in through the hub signs them out when
the hub session behind it ends.

Sessions from before this release, and from the break-glass password login,
have no hub session and are left alone.

## At the hub

`Hub\Sessions\HubSessions` keeps one `digital_signature_hub_sessions` row
per session: `sid` (`hs_` + ULID), user, personnel key, device, how it
started (`pairing`, `agent_login`, `agent_open`), the browser and IP, and
the Laravel session id (encrypted).

- `EnsureHubSessionActive` runs on every `web` request and in both hub
  panels. A session whose row has ended, or that is past its idle or absolute
  limit, is signed out: a JSON or Livewire request gets 401
  `{"error": "session_ended"}`, a page goes to the landing page. The row is
  read at most once a minute (cached).
- Ending a session deletes it from the session store at once, so no request
  is needed for it to take effect, and announces `hub-sessions.changed` on
  the user's private channel (`hub.sessions.user_channel`) and on the
  agent's (`signature-agent.{device uuid}`). Open hub tabs reload when their
  own session ends (`resources/views/hub/partials/session-watch.blade.php`,
  when `window.Echo` is there).
- Revocations are audited as `hub.sessions_revoked` ("Signed out of
  browsers"), with the reason, count, sids and browsers.

Known limitation: every device revocation goes through `DeviceRevoked`, so
the rare re-pair that revokes the old device row (a certificate swap, or
duplicate cleanup) also signs that computer's browsers out.

### Open in browser

The agent's **Open** button:

1. `POST /signature/agent/web-sessions` creates a `web_session` job, already
   claimed, titled "Open UPLB Signature in your browser".
2. The agent asks for Touch ID / Windows Hello and completes the job with a
   proof by the identity key, as for any job.
3. The completion response carries `handoff_url`
   (`/signature/hub/handoff/{code}`) and `handoff_expires_at`. The code is
   single use, lives `hub.sessions.handoff_ttl` seconds (60), and is stored
   only as a hash.
4. The agent opens the URL in the default browser. The hub checks the code,
   the computer and the identity; signs the browser in (or keeps its live
   session for the same person and computer); and redirects with
   `Referrer-Policy: no-referrer` so the code never leaks.

A link opened from another network than the agent's request (/24 for IPv4,
/48 for IPv6) is refused while `SIGNATURE_HUB_HANDOFF_SAME_NETWORK` is true
(the default), and allowed but audited when false. Every use is audited as
`login.agent_open` ("Opened from computer").

## Agent endpoints

Authenticated like the other agent endpoints (bearer + request proof). See
[contracts.md §4](contracts.md#4-agent-wire-changes-package--kukux-sign-agent).

| Route | Does |
|---|---|
| `POST /signature/agent/web-sessions` | Start "Open in browser": a claimed `web_session` job. 409 `web_session_unavailable` if the identity can't sign in |
| `GET /signature/agent/sessions` | This computer's live sessions, and where to listen for changes |
| `DELETE /signature/agent/sessions` | Sign out everywhere: `{"ended": n}` |
| `DELETE /signature/agent/sessions/{sid}` | Sign out one browser: `{"ended": 0 or 1}` |
| `POST /signature/agent/broadcasting/auth` | Authorise the agent's private channel (Pusher protocol), its own only |

`GET /signature/agent/status` returns `"features": {"web_sessions": true}`
on a hub, so the agent shows the Open button only where it works.

`GET /signature/agent/sessions`:

```json
{
  "sessions": [
    {"sid": "hs_01J…", "browser": "Safari on macOS", "ip": "10.1.2.3",
     "created_via": "agent_open", "created_at": "…", "last_seen_at": "…", "expires_at": "…"}
  ],
  "live_updates": {
    "protocol": "pusher", "key": "…", "host": "signature.uplb.edu.ph", "port": 443, "scheme": "https",
    "channel": "private-signature-agent.<device uuid>", "event": "hub-sessions.changed"
  }
}
```

`live_updates` is `null` unless broadcasting is `reverb` or `pusher`. Set
`SIGNATURE_HUB_REVERB_HOST` / `_PORT` / `_SCHEME` (or the `VITE_REVERB_*`
browsers use) when Reverb's own address is internal. Without live updates
the agent re-reads the list every few minutes.

## Kafka

With `SIGNATURE_HUB_EVENTS_DRIVER=kafka`, each start and end is written to
`digital_signature_hub_outbox` in the same transaction as the change.
`php artisan signature:hub-relay` publishes the outbox in order and stops a
pass at the first failure, so a later event never overtakes an earlier one
for the same person. Delivery is at least once; consumers skip an event id
they've seen.

| Topic (default) | Events | Key |
|---|---|---|
| `SIGNATURE_HUB.LIVE.session` | `session.started`, `session.ended`, `session.revoked` | the person's `sub` |
| `SIGNATURE_HUB.LIVE.device` | `device.paired`, `device.unpaired` | the person's `sub` |
| `SIGNATURE_HUB.LIVE.signature` | `signature.updated`, `signature.revoked`, `signature.flagged`, `person.separated` | the person's `sub` |

Message (headers `event-type`, `event-id`):

```jsonc
{
  "id": "01JE…",            // ULID, unique per event
  "type": "session.revoked",
  "version": 1,
  "occurred_at": "2026-12-07T01:57:50Z",
  "sub": "p-juan-dela-cruz",
  "sid": "hs_01J…",
  "device_uuid": "…",
  "reason": "device_unpaired",
  "app": "hub"
}
```

`session.started` carries `via` instead of `reason`. No IP, browser or
session id ever leaves the hub. Producer settings: `acks=all`,
`enable.idempotence=true`; SASL from `config/kafka.php` (`kafka.sasl.*`).

Run the relay as a long-lived process next to `hr:consume` (a compose
service or systemd unit). `signature:hub-relay --prune` (scheduled daily)
deletes rows published more than `hub.events.keep_days` (7) ago.
`signature:hub-relay --check` (scheduled every five minutes while the driver
is `kafka`) logs an error and fails when an event has waited longer than
`hub.events.alert_after` (120) seconds: the relay is down, or can't reach the
broker.

With `SIGNATURE_HUB_SESSION_WEBHOOKS=true` (the default), `session.ended`
and `session.revoked` also go to holder apps as webhooks
([contracts.md §3](contracts.md#3-webhooks-hub--app)), with the same `data`.

## Webhooks from Kafka (phase 4)

With Kafka on, the hub's other broadcast events go on the signature topic
too, with the same data as their webhooks plus the envelope (`id`, `type`,
`version`, `occurred_at`, `app`). Two switches then make Kafka the one
source:

- **Apps that read Kafka.** `php artisan signature:hub-app-delivery
  performance kafka` (or `signature:hub-app … --kafka`) marks an app that
  reads the topics itself; it gets no `signature.*`, `person.separated` or
  `session.*` webhook while hub events are on. In that app set
  `SIGNATURE_HUB_CONSUME_SIGNATURES=true`, so `signature:hub-consume` reads
  the signature topic as well and does what those webhooks did, once per
  event id. `sign_request.completed` is always a webhook: it answers that
  app's own request. `… webhooks` switches back.
- **Webhooks written from the topics.** With
  `SIGNATURE_HUB_WEBHOOKS_FROM=kafka` the hub writes no broadcast webhook as
  events happen. `php artisan signature:hub-webhook-feed`, a long-lived
  consumer next to the relay (group `SIGNATURE_HUB_WEBHOOK_FEED_GROUP`),
  reads the session and signature topics and writes the webhooks for the
  apps that don't read Kafka, once per event id. Delivery and retries are as
  before (the queue and `signature:hub-webhooks`). The webhook `data` is the
  same as before, so apps change nothing.

Leave `SIGNATURE_HUB_WEBHOOKS_FROM=hub` (the default) until the feed is
running: with it set to `kafka` and no feed, apps without broker access get
no broadcast webhooks. Both switches need `SIGNATURE_HUB_EVENTS_DRIVER=kafka`;
with events off every app gets webhooks, whatever its delivery says.

## In each app (client mode)

"Sign in with UPLB Signature" learns the hub session from the token
response (`sid`, `device`) and records it in
`digital_signature_hub_client_sessions`. When that hub session ends, the app
ends its sessions that came from it:

- **Kafka:** `php artisan signature:hub-consume`, a long-lived process with
  this app's own `SIGNATURE_HUB_CONSUMER_GROUP_ID` (never shared between
  apps). Offsets are committed after each message is handled.
- **Webhooks:** `session.ended` / `session.revoked` to
  `POST /signature/hub/webhook`, as with the other events.

Both may arrive for the same event; each event id is handled once. With
`SIGNATURE_HUB_CONSUME_SIGNATURES=true` the consumer also reads the
signature topic (see "Webhooks from Kafka").
`EnsureHubSessionLive` (on `web` and the client panel) signs the browser out
at its next request.

## Configuration

| Key | Default | Meaning |
|---|---|---|
| `SIGNATURE_HUB_SESSION_IDLE` | `7200` | Seconds without a request before a hub session ends |
| `SIGNATURE_HUB_SESSION_ABSOLUTE` | `43200` | Seconds at most, however active |
| `SIGNATURE_HUB_HANDOFF_SAME_NETWORK` | `true` | Refuse an Open link from another network |
| `SIGNATURE_HUB_USER_CHANNEL` | `App.Models.User.{id}` | Private channel open tabs listen on |
| `SIGNATURE_HUB_REVERB_HOST` / `_PORT` / `_SCHEME` | `VITE_REVERB_*` | Public Reverb address for the agent |
| `SIGNATURE_HUB_EVENTS_DRIVER` | `none` | `kafka` writes and relays events |
| `SIGNATURE_HUB_TOPIC_SESSION` | `SIGNATURE_HUB.LIVE.session` | Session topic (hub and apps) |
| `SIGNATURE_HUB_TOPIC_DEVICE` | `SIGNATURE_HUB.LIVE.device` | Device topic |
| `SIGNATURE_HUB_TOPIC_SIGNATURE` | `SIGNATURE_HUB.LIVE.signature` | Signature topic (hub and apps) |
| `SIGNATURE_HUB_SESSION_WEBHOOKS` | `true` | Also send session events as webhooks |
| `SIGNATURE_HUB_WEBHOOKS_FROM` | `hub` | `kafka`: webhooks are written by `signature:hub-webhook-feed` |
| `SIGNATURE_HUB_WEBHOOK_FEED_GROUP` | `signature-hub-webhooks` | The feed's consumer group (hub) |
| `SIGNATURE_HUB_CONSUMER_GROUP_ID` | none | An app's own consumer group (client mode) |
| `SIGNATURE_HUB_CONSUME_SIGNATURES` | `false` | The app's consumer also reads the signature topic (client mode) |

`hub.events.alert_after` (120 seconds) is how long an event may wait before
`signature:hub-relay --check` complains.

Kafka itself (`KAFKA_BROKERS`, `KAFKA_SECURITY_PROTOCOL`, SASL) comes from
`mateusjunges/laravel-kafka`'s `config/kafka.php`. Install it with
`composer require mateusjunges/laravel-kafka` on the hub and on each app
that consumes.

## Rollout

1. Upgrade the package and run `php artisan signature:install` (or
   `migrate`): it adds the four tables and `digital_signature_hub_codes.sid`.
   Sessions start being tied to computers at once; Kafka is still off.
   If the app has its own `config/signature.php` (published), copy the
   `hub.sessions` and `hub.events` blocks (and `hub.consumer` in client apps)
   from the package's: Laravel doesn't merge nested keys, so without them the
   `SIGNATURE_HUB_*` session and event variables are never read.
2. With ICT: create the three topics and ACLs (the hub writes all three
   and reads the session and signature topics with the feed's group; each
   app reads `SIGNATURE_HUB.LIVE.session`, and the signature topic if it
   consumes signatures, with its own group), over SASL_SSL.
3. At the hub: `SIGNATURE_HUB_EVENTS_DRIVER=kafka`, start
   `signature:hub-relay`.
4. In each app: upgrade, set `SIGNATURE_HUB_CONSUMER_GROUP_ID`, start
   `signature:hub-consume`. Until then the webhooks cover it.
5. Release the agent with the Open button and the session list. Older agents
   keep working; they just don't show them.
6. Phase 4, when every app that can reach the broker consumes: for each,
   `SIGNATURE_HUB_CONSUME_SIGNATURES=true` there and
   `signature:hub-app-delivery <app> kafka` at the hub. Then start
   `signature:hub-webhook-feed` and set `SIGNATURE_HUB_WEBHOOKS_FROM=kafka`
   (restart the queue workers and the relay so they read it).
