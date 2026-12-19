# Native outbound caller IDs

After mobile voice bootstrap, fetch `GET /api/voice/mobile/sessions/{session}/caller-ids` using the same authenticated login that owns that session. The response is private and must not be cached:

```json
{
  "caller_ids": [{"number": "+12025550100", "label": "Office"}],
  "default_caller_id": "+12025550100",
  "selection_required": false
}
```

Only configured Telnyx company sources with an existing non-SMS voice policy and current caller permission appear. The endpoint performs no provider calls. A configured global default is retained only when it passes those checks. Otherwise a sole available line is selected automatically. Multiple alternatives have a null default and `selection_required: true`; display a caller-ID picker. An empty list means outgoing calling is unavailable for this session's user. The SMS default and incoming routing are never changed.

Send the selected E.164 `from` with `to` and UUID `idempotency_key` to `POST /api/voice/mobile/sessions/{session}/outbound`. Include `sdk_route` with the value `parked_e164` for number dialing. Omit `from` only when the server can resolve a valid default or sole choice. Keep the caller ID, destination and route fixed for the lifetime of the request key.

For number dialing the server verifies the mobile connection, call parking, absence of a direct outbound voice profile and expected webhook before returning a ticket. A failed check blocks the handoff. Older clients that omit `sdk_route` still receive the ticket-specific SIP URI.

The app must check the session, request key, expiry, caller ID and destination. The numeric `sdk_destination` must match the requested international number exactly. A legacy SIP target must name the returned ticket. Pass the returned proof as `X-Repro-Offer` and keep it out of logs. Never retry a failed call automatically through another route.

The provider parks the staff connection for Dashboard approval. The signed webhook must carry the proof for that session, ticket and route, and the target must match the reservation. The bridge takes both phone numbers from the reservation and dials the customer only after the staff member joins. A replay cannot start a second customer call.

Missing/invalid selection returns 422 with `message: "Choose an available voice business line."`; refresh options when a previously selected line becomes unavailable. Changed destination or explicit caller ID for an existing key returns 409. Retrying without `from` preserves the original ticket's source even if defaults changed. Session ownership/token failures remain 401/403/404 as before.

The server rechecks the exact ticket caller ID, policy, assignment, company-number source, session, permission and outbound-mode restrictions when the signed SDK call event arrives. Removing a policy or caller permission cannot turn a pending ticket into an unscoped call. Tests fake the provider; release acceptance still requires a separately authorized handset call.
