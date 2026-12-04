# Listing Studio videos: billing and checks

Create video in AI Editing > Videos is a Listing Studio service. Clients pay with editing credit or by card. Staff and admin renders are not charged, as with AI photo edits.

## Price

The price is set in `config/listing-studio.php` under `video_pricing`. The current numbers are placeholders until the owner sets real prices.

| Item | Default | Env |
|---|---|---|
| First version of the video | $19 | `LISTING_STUDIO_VIDEO_BASE_CENTS` |
| Each extra version (Video 2, Video 3) | $9 | `LISTING_STUDIO_VIDEO_EXTRA_VERSION_CENTS` |
| Each AI clip still to be generated | $3 | `LISTING_STUDIO_VIDEO_AI_CLIP_CENTS` |

Branded and unbranded copies of one version count once. AI clips already generated for the project are reused and not charged again, so a re-render after a text or music change costs only the base. The client sees the itemised price before confirming, and the server refuses the start if the price changed meanwhile (`quote_stale`).

## Money flow

- Each Create video (one workspace operation) is one `listing_studio_orders` row with kind `video`, plus its quote and item. They live in the same tables, financial lock and credit ledger as photo orders.
- **Credit:** the amount is reserved when the job starts. It is captured in the same database transaction that marks the videos delivered. A failure or cancel releases it. Retry opens a new charge, which leaves out the clips that already finished.
- **Card:** the workspace waits in the `payment` phase and no provider work runs. Stripe checkout returns to `/ai-editing?workspace=…`. The verified payment event funds the order, and the Listing Studio outbox (`process_item`) starts the job. A cancel before payment leaves nothing to refund. If a payment arrives after a cancel, the existing settlement refunds it.
- Orders show in the client's Listing Studio order history alongside photo orders.

## Switches

Paid video needs `LISTING_STUDIO_PAID_ENABLED`, `LISTING_STUDIO_PAID_VIDEO_ENABLED`, `STUDIO_VIDEOS_GENERATION_ENABLED` and a configured renderer. Card payment also needs the existing Listing Studio checkout and Stripe switches. All of these are off by default.

## Checks before anything is charged

- **Effects suit the photo.** Exterior-only effects are refused on interior photos, and the reverse. Photos are classified with the walkthrough photo classifier and cached per photo for 60 days. Unclassified or low-confidence photos are allowed.
- **AI Motion text is moderated** with OpenAI's moderation endpoint, which is free and cached per prompt. If the check can't run, custom prompts are refused rather than sent unchecked.
- **Pick for me** uses the same photo scenes: tour order, front exterior first and last, and links only rooms a home usually has one of.

Tests: `StudioVideoBillingTest`, `StudioVideoGenerationTest`.
