# Marketing Studio project saves

## Activation

Serve Marketing Studio at `/marketing-studio`. Opening an existing project requires the authenticated owner. New AI video takes depend on the existing `STUDIO_CLIENT_ACCESS_ENABLED`, `STUDIO_VIDEOS_ENABLED` and `STUDIO_VIDEOS_GENERATION_ENABLED` configuration, provider access, a functioning worker and the existing Studio video checkout. Verify the catalog and a protected media preview before testing generation. Saved photo-only drafts cannot produce takes and should not present a checkout in the reel editor.

Active clients and staff with a primary role of admin, superadmin or editing manager can use the project API in their own accounts. The API refuses impersonation. Projects, private uploads, social accounts and editing credit remain scoped to the signed-in owner. Apply both migrations before enabling the editor. Manual edits, historical reads and free saves do not require a model key, a subscription or a payment method.

Robbie's proposal route uses the existing Repro AI text client and accounting recorder. Set `OPENAI_API_KEY` and select a supported text model with `MARKETING_STUDIO_ROBBIE_MODEL`. Verify the account's standard-tier text rates, including cached input, against the selected entry in `config/ai_usage.php`. Set `MARKETING_STUDIO_ROBBIE_RATE_VERSION` to the matching `pricing_version` only after verification. Leave it empty if verification is pending, prices differ, or the account uses custom discounts. A price table version change disables new proposals until the new rates have been confirmed.

Upload, clip generation, video rendering, social publishing, and physical print ordering are separate actions. This API never initiates any of them. The existing Studio video checkout covers motion generation. Only the text planner's accepted work contributes to a project save.

## Staff overview and listing controls

The three staff roles can read `GET /api/marketing-studio/insights?days=30`. Choose 7, 30 (default) or 90 rolling days. Counts cover all accounts and use creation time. Projects must have a saved version. A Social design can also have a Marketing project, so these totals can overlap. Photo orders count AI edits, including orders awaiting funding. Human revision tasks and video renders have separate counts. Published posts require a published status from the provider.

`previews` counts successful in-app photo generations created within the selected period. `holidayPreviews` counts Christmas weather previews. `publishedPreviews` counts previews applied to galleries and excludes undone publications.

`current` includes active subscriptions for the configured Stripe account and mode, pending requests, open revisions and orders or posts needing attention across all dates. `recent` returns the latest eight updates within the period with a category, format or service, status and UTC timestamp. The response omits private documents, contacts, source references and payment details.

Under `/marketing-studio/listing`, editing managers can view the enrollment queue and subscriptions and submit signup, change and call requests. Approval remains restricted to admins and superadmins. Existing delegated purchasing, client-only payment approval, credit and team-specific revision checks still apply.

## Christmas weather

The `holiday` preset runs from December 1, 2026 through January 6, 2027 in New York time. Override the inclusive dates with `STUDIO_HOLIDAY_STARTS_ON` and `STUDIO_HOLIDAY_ENDS_ON` in `YYYY-MM-DD` format. The catalog returns the exclusive cutoff in `availableUntil`. Admins, superadmins and editing managers can pause or resume both entry points during this window using `PUT /api/marketing-studio/holiday` with a boolean `paused`. A GET on that path returns dates, pause status and availability. The pause applies to the configured season and cannot override the dates, provider readiness or service switches.

Listing orders follow the twilight tier of $10 per AI edit and $15 per human revision before plan discounts. They require paid editing and `LISTING_STUDIO_PAID_HOLIDAY_ENABLED`. Exterior lightbox previews use existing preview limits and require both `LIGHTBOX_AI_ENABLED` and `LIGHTBOX_AI_HOLIDAY_ENABLED`. Both seasonal switches default to enabled. Free guest trials stay unchanged.

The randomizer changes the snow, decoration level and palette on the same photo. The server validates the choices and saves them with the quote or preview. An expired or paused offer blocks new requests. Existing funded edits and reserved previews can finish with the saved choices, and retrying an accepted request with the same key reuses the original job.

The three snow choices apply to outdoor surfaces. Off changes weather alone. Minimal adds one accent. Medium groups a wreath, garland and lights around one focal area. Maximum layers decorations and adds small hand-carved snow sculptures on suitable outdoor ground. Classic uses snowmen, Champagne uses a deer and fawn, Nordic uses fir trees, Woodland uses a fox and hare, and Jewel tones uses carved gifts. With No snow, the sculptures are the only snow. The instructions exclude indoor sculptures and obstructed placements. Review the generated preview for accurate property details before publication.

### Photo and video

The Image and Video preset menus both open Christmas weather in Marketing Studio → Listings. Select a delivered exterior photo. Staff can carry one eligible shoot image into the listing editor. Uploaded client photos use the same controls in Upload photo. For best results use an exterior that shows the entry or sky.

The default output is a photo. Choosing Photo + video sets `video` to true. Add Santa sets `santa` to true and includes the video automatically. Santa uses the available space to choose between a landing, a flyover or a gift drop. The motion prompt continues the action from that same still. Without Santa, motion stays subtle and keeps sculptures stationary. Randomize preserves the output and Santa choice. Turning on video can incur an additional provider charge for the business. The companion clip uses the same client quote or preview allowance as the still, with no separate client checkout. This is independent of Reel generation and its checkout.

Apply `2026_12_23_200000_create_studio_holiday_videos.php` before enabling these routes. The existing Studio queue worker needs the FAL integration, the configured ffprobe binary and write access to the same private photo storage as PHP. Each opted-in photo gets one render record. Keep the original still available if rendering fails. After an uncertain provider submission, check the provider receipt before any manual recovery. Repeating checkout or generation can create additional cost.

The order item and listing edit expose `videoStatus` as queued, processing, completed or failed. The completed five-second MP4 is available from the authenticated order or edit path with `/video` appended. Staff delegation keeps its existing download restrictions. Review and publication of the still are separate from video download. Staff Insights counts holiday video attempts and failures in the selected period.

## Save protocol

All paths below sit under `/api/marketing-studio/robbie`. The editor creates a project UUID and starts at version zero. Social editing uses an existing Social design UUID and tracks its independent Social revision.

1. Submit `POST /plan` with a unique request UUID, format, project UUID, base version, brief and approved textual context. Include only asset labels. Reuse the request UUID and identical body after a lost response. Proposals are private. Preview, rejection and undo never change credit.
2. Track the proposal IDs in the editor's undo history. At explicit Save or Save draft, call `POST /quote` with the base version and all currently accepted edit IDs. Manual saves supply an empty list. A fresh review invalidates the previous one. Display the final amount and credit balance. Obtain explicit confirmation of any charge.
3. Send the confirmed quote UUID, same version and same edit ID set, a unique idempotency key, mode, title, format and editable document to `POST /save`. Keep the exact body and key until the outcome is certain. Save documents are limited to 2 MiB. Upload media separately and use private references. Social documents include the result of packDesign in `changes` and the prior Social version in `socialVersion`.
4. After success, replace the base version with the returned version and clear accepted IDs. Social also advances to `social_version`. Retrieve the latest editable document at `GET /projects/{uuid}` or an immutable older version with `?version=n`. List 30 projects at a time with `GET /projects?page=1` and optionally filter by format.

Recent projects may include `preview_asset_id` and `preview_mime`. The API checks the owner's current media access and provides only a private source ID. Retrieve it through the authenticated Social asset route. Use a fallback when absent, revoked or unavailable. Projects saved before the preview migration acquire a preview on their next save.

## Internal accounting and recovery

- Plans use metered response token counts, the actual returned model, service tier and approved rate snapshot. An incomplete response, unsupported model, duplicate response ID or absent usage is never billable.
- The server aggregates unconsumed accepted planner events in integer nano-USD, multiplies the combined direct amount by ten, and rounds once to whole cents, half up. The minimum applies once to the entire nonempty save. The client receives only the final amount, available balance and remaining credit.
- A review expires after 15 minutes. A changed version, changed balance, edited selection or expired quote requires review again. Insufficient credit preserves the proposals. The API cannot charge a card.
- One transaction saves the revision, updates Social where applicable, records the receipt, marks the accepted events consumed and debits editing credit. The shared invoice allocator excludes held credit. A replay with the exact request returns the original receipt. A mismatched retry is rejected.
- For an uncertain planner response, retry the same request ID to read the stored outcome. Inspect `marketing_design_edits` by project and request ID if the attempt remains pending. Reconcile provider usage before starting another operation. Never resubmit a pending attempt in a worker. For a lost save response, retry the same payload and key. Trace the receipt in `marketing_project_versions` and the corresponding `design:` usage entries in `listing_studio_credit_entries`.
- Run `tests/Feature/MarketingStudioTest.php`, `tests/Feature/SocialStudioTest.php`, and `tests/Feature/StudioVideoBillingTest.php` against an isolated test database. All model responses in the project tests are mocked. Verify a controlled authorized generation separately before rollout.

## Release checks

1. On an isolated database, apply `2026_12_21_180000_create_marketing_studio.php` followed by `2026_12_21_180100_add_marketing_project_previews.php`. Check the three new tables, the nullable preview column and the existing credit ledger. Deploy the API before the editor, refreshing the route and configuration caches in the normal release process. Keep the rate confirmation empty for the first smoke test. Verify that a manual save and historical restore work without AI. Clear the rate confirmation to stop new proposals if the provider contract changes. Preserve project and receipt tables on rollback.
2. Use two separate active client accounts. Check cross-account project reads and writes, impersonation, inaccessible listing uploads and revoked media. Confirm previews and failed responses omit raw prompts, provider errors, internal prices, rate tables and private media URLs. Inspect diagnostics for accidental prompt, credential or media logging. Private notes and source references belong only in the authorized editor. Never distribute its document as a public view.
3. After rate confirmation and authorization to use a controlled test account, inspect an actual provider receipt against the response ID, model, usage counters and standard-tier rate snapshot. Test missing usage or an unsupported tier with a fake. Check the credit balance after preview, rejected work, one grouped Save draft, repeated confirmation after a simulated lost response, another manual save and a stale Social update. Verify that insufficient credit preserves the document without opening checkout.
4. Reopen each editor and compare media, motion, order, text, notes and linked listing details to the approved version. Test reel playback and export separately. Require independent explicit approval for a paid motion generation smoke test or any external publication.
