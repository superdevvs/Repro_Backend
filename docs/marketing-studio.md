# Marketing Studio project saves

## Activation

Serve Marketing Studio at `/marketing-studio`. Opening an existing project requires the authenticated owner. New AI video takes depend on the existing `STUDIO_CLIENT_ACCESS_ENABLED`, `STUDIO_VIDEOS_ENABLED` and `STUDIO_VIDEOS_GENERATION_ENABLED` configuration, provider access, a functioning worker and the existing Studio video checkout. Verify the catalog and a protected media preview before testing generation. Saved photo-only drafts cannot produce takes and should not present a checkout in the reel editor.

The project API requires an active client account and refuses impersonation. Apply both migrations before enabling the editor. Manual edits, historical reads and free saves do not require a model key, a subscription or a payment method.

Robbie's proposal route uses the existing Repro AI text client and accounting recorder. Set `OPENAI_API_KEY` and select a supported text model with `MARKETING_STUDIO_ROBBIE_MODEL`. Verify the account's standard-tier text rates, including cached input, against the selected entry in `config/ai_usage.php`. Set `MARKETING_STUDIO_ROBBIE_RATE_VERSION` to the matching `pricing_version` only after verification. Leave it empty if verification is pending, prices differ, or the account uses custom discounts. A price table version change disables new proposals until the new rates have been confirmed.

Upload, clip generation, video rendering, social publishing, and physical print ordering are separate actions. This API never initiates any of them. The existing Studio video checkout covers motion generation. Only the text planner's accepted work contributes to a project save.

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
