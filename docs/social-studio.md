# Social Media Studio operations

This release exposes authenticated client APIs under `/api/social-studio`. Staff, impersonated requests and inactive accounts cannot access them. All 16 channels support manual reminders. Direct dispatch defaults to off.

## Release checks

1. Apply both migrations for the Studio and provider profiles. Keep the existing application encryption key stable. Private listing references and encrypted provider profiles depend on it.
2. Prepare `storage/app/private/social-studio` outside the public document root on the volume shared by PHP-FPM and queue workers. The worker must be able to read uploads written by FPM. Use group `www-data`, directories `2770`, files `0660`. Verify both service identities before enabling. Enable the existing upload scan and verify clamd is reachable.
3. Run Laravel's scheduler every minute and a worker for the database connection's default queue. Verify `php artisan schedule:list` includes `social-studio:tick`. The job timeout is 420 seconds. Keep the database queue's retry interval larger. The repository default is 2100 seconds.
4. First check a synthetic client on staging with direct dispatch disabled. Save and reopen blank and listing designs. Schedule a manual reminder, run the tick and worker, then verify authenticated media access and manual completion. Check rejection of a stale save, cross-account access, a revoked source and a cancelled post.
5. For direct dispatch, separately confirm provider plan, cost, consent, allowed account types and channel-specific approval. Configure `AYRSHARE_API_KEY` privately, then enable only verified channels via the comma-separated `SOCIAL_STUDIO_DIRECT_CHANNELS` allowlist. `SOCIAL_STUDIO_DISPATCH_ENABLED=true` opens the final submission gate. Refresh config and restart persistent workers on each change. A successful local fake does not prove provider approval. Verify an authorized test profile, a final receipt and the actual destination before enabling each public combination.

## Client contract

All JSON responses use a `data` envelope. Binary media requires authentication on every request. All timestamps are UTC instants. Include a numeric offset or Z plus a separate IANA display timezone when scheduling.

- `GET listings?q=&page=` returns ten candidates per page, eligible results and `hasMore`. Continue when a page has no released files but has more candidates. `GET listings/{listingId}` fetches the full eligible source set by opaque identifier. Listing photos require ownership, delivery, payment or a zero balance and current file authorization.
- `POST assets` takes a multipart `file` up to 150 MiB. JPEG, PNG, WebP, MP4, WebM and QuickTime source files are supported. `GET assets/{id}` retrieves the authorized original or render. Keep IDs in the document. Browser object URLs belong in local editor state.
- `POST designs` saves a design up to 1 MiB with its title, format, optional listingId, assetIds and editable document. `PUT designs/{id}` requires the current version. `GET designs/{id}?version=1` opens an immutable version. `GET designs?page=` returns up to 30 current documents.
- `GET channels` lists manual options and dispatch availability. `GET accounts` returns provider-specific connections and format availability. TikTok only sends to an inbox for the client to complete. WhatsApp, Nextdoor and Mastodon currently use manual delivery.
- `POST posts` requires a fresh UUID `Idempotency-Key` per approval. Send the exact designId and version, approved and rightsConfirmed, scheduledAt, timezone and destinations. Choose up to 16 distinct channels. Each destination has its own mode, caption, altText, optional connectionId, options and 1–20 approved assetIds. Direct destinations require rendered uploads and passing the provider’s limits. Choose now or up to 90 days ahead. Repeat the exact request with the same key after a lost response. An altered request needs a new review.
- `GET approvals/{key}` reconciles an interrupted approval. It returns only the caller’s approved posts or an empty array. `GET posts?page=` returns up to 100 calendar items. `GET posts/{id}` adds the approved design and event history. `POST posts/{id}/cancel` is available before dispatch or on an open manual reminder. It cannot retract a submission. `POST posts/{id}/complete` takes `completed: true` and an optional HTTPS receiptUrl for a ready manual action. Manual confirmation is kept separate from provider publication.
- `PUT automation` accepts enabled, expiresAt up to 365 days, format, timezone, optional listingIds and document with eyebrow and caption. Templates replace `{address}` and `{city}` only. Send `enabled: false` to pause. `GET automation` includes lastCheckedAt. The rule creates one review-only draft per client and listing from up to 30 recent eligible deliveries in the past day since opt-in. If the scheduler is unavailable longer, create older drafts from the listing picker. A rule cannot approve or publish.

## Monitoring and recovery

Each tick queues at most 100 due posts and checks up to 25 recently unchecked rules. Check overdue scheduled rows, rule last-check times and the queue's failed jobs. A direct post over ten minutes late stops for review. Manual reminders are recorded in the calendar when due. They send no email or SMS.

A worker atomically claims each direct post before contacting its destination. It submits at most once. A pending receipt allows up to 24 status checks. An exception during submission, a stale claim or missing evidence becomes `unknown`. Check the existing provider receipt and destination before approving another post. Never reset a claim to scheduled. `manual_ready` for a TikTok inbox confirms transport only. Only an explicit successful provider result with its own post identifier becomes `published`.

To pause external publishing, turn off dispatch, refresh configuration and restart workers. Read-only polls can still reconcile existing requests for connected accounts. The provider request ID remains available separately from the final post ID. Check in-flight or already accepted submissions separately. Workers recheck permissions between uploads and before posting. They cannot withdraw data already transferred. Manual reminders and approved draft creation keep working. Preserve snapshots and receipts during rollback.

Once approved, a listing render inherits the source version’s current access checks. This applies to the same account’s identical, deduplicated upload too. An expired or hidden source can therefore block access to previously scheduled media. No uploaded file is shared across client accounts.

`SOCIAL_STUDIO_CLIENT_STORAGE_BYTES` defaults to 2 GiB per client. Identical uploads deduplicate per client. Monitor disk use and growth of immutable versions. There is no automatic deletion of client artwork or orphaned uploads in this release. Review retention and approval before any cleanup.
