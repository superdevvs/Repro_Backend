# Continuous Reel generation in Marketing Studio

## Release checks

- The catalog advertises `data.creation.continuousReel` independently of the Remotion renderer. Existing Studio access, video beta restrictions, assignment checks and Listing Studio checkout still apply. This path needs both `STUDIO_VIDEOS_ENABLED` and `STUDIO_VIDEOS_GENERATION_ENABLED`. Set `STUDIO_CONTINUOUS_REELS_ENABLED=false` to stop new continuous orders. Existing queue receipts can finish.
- PHP-FPM and the Studio queue worker need the existing fal and OpenAI moderation credentials, GD, FFmpeg and FFprobe. Both `STUDIO_FFMPEG_PATH` and `STUDIO_FFPROBE_PATH` can use executable absolute paths or bare commands on the service's PATH. Check both accounts. FFmpeg needs H.264 and AAC decoding, AAC and MJPEG encoding, and these filters — highpass, loudnorm, aresample, apad, atrim, afade, scale, freezedetect, select, signalstats and metadata. Refresh the config cache and restart the Studio workers with the coordinated release.
- Confirm `storage/app/private/studio` has the shared web group and mode `2770`. The worker creates the dedicated `studio_reels` disk at `reel-masters` under that parent and uses `reel-work` for temporary space. Existing provider receipts use `studio_receipts` at `provider-receipts`. Check the worker can write and PHP-FPM can read shared files. Master directories use mode `2770` and files use `0660`. Keep the existing `studio_videos` disk and its access settings intact for ordinary video deliveries.
- Only primary superadmins and editing managers working directly can start before January 1, 2027 at midnight Eastern. Other authorized accounts can edit drafts. After that instant the normal purchase and assignment rules apply. Active clients and sales reps use their own Listing Studio video credit or card checkout. Rep photo allowances do not pay for video. Staff continue through the existing staff route. New video orders require the service to be enabled. Recheck eligibility after refreshing the configuration.
- The continuous Reel generator adds no migration. The combined Studio beta release includes `2026_12_27_010000_create_studio_video_interests.php`. Check its status with `php artisan migrate:status` and include that migration in the coordinated release if pending. Keep the existing beta and offer-delivery controls in place.
- Install the matching frontend's approved MP4 preview files at `storage/app/private/studio/reel-previews/{templateId}/{sha256}.mp4`. Verify each digest against the release manifest and grant the web process read access. Only Studio readers can request `GET /api/studio/videos/reel-previews/{templateId}/{sha256}`. Preview files are examples only. They never become location or actor inputs to a customer's order.

## Preview installation

Use the approved release manifest for the exact number of files, bytes and distinct template IDs. Compare Story, Clean and alternate film selections with the matching frontend catalog. A template can have multiple reviewed films, so the count of editable orders is independent of the number of MP4s. Never substitute another home's example or generate a video to fill an empty preview slot.

Use a trusted copy of the matching frontend bundle in a private staging directory. Each entry in `manifest.json` has a positive byte count, its lowercase SHA-256 digest and a display name. A template can have several films. The corresponding asset must exist at `{templateId}/{sha256}.mp4` next to the manifest. Compare the staged manifest with the reviewed release before installing.

Run from the backend release as an operator with write access to private Studio storage and membership in the web group. Ensure the web process can traverse the private Studio parent directory. Run the final read check under the web reader account with a copy of the matching manifest it can read.

```sh
php artisan studio:reel-previews /private/stage/manifest.json
php artisan studio:reel-previews /private/stage/manifest.json --install --group=www-data
php artisan studio:reel-previews /private/stage/manifest.json --installed
```

The default validates the whole stage without writing. Installation rechecks the stage, verifies temporary copies and renames each on the same filesystem with mode 0660. Existing matching files are reused. Mismatches stop installation and earlier releases remain in place. Recheck the installed count and byte total before activating the matching frontend. To roll back, restore the previous frontend manifest and assets. Test a known preview as an authorized Studio user and check an unauthenticated request returns 401. The command does not change billing, access rules or user projects.

## Order contract

1. Robbie's plan endpoint accepts `context.continuousReel=true` and `context.seconds=30` for a photo Reel. It normally proposes six five-second beats inside one moving shot. For a loop, set `context.loopTemplateId` to 1003, 1004, 1005 or 1009. The loop plan opens for four seconds, travels for six beats of 3.5 seconds and returns over five seconds. Planning sends no media to fal.
2. Use the ordinary timeline validation and workspace flow. Set `timeline.continuousReel` to `{templateId, title, beats: [{seconds, caption}, …]}`. Supported API IDs are 1001–1200. In the editor, map classic recipe IDs 0–9 to 1089–1098 and 10–11 to 1199–1200. The server rejects raw recipe IDs. Choose portrait, 720p and unbranded, one variant named `Reel takes`, six or eight photo clips, 30 seconds in total. Set each clip's `duration` to its beat length and `effect.prompt` to the approved shot direction. Use the same optional `effect.presenter` throughout. The server constructs image tags. Do not bake titles, effects, music or transitions into the take.
3. Supply authorized photos of one shoot or a set of the user's own uploads. Reuse a media ID for multiple views of the same photo. The compiler sends each whole photo once, ordered by first appearance. An optional, consented portrait goes first and is referenced for identity only. A preset host uses text direction. No public customer URLs are accepted.
4. Quote and approve through the saved workspace's existing video checkout. One new master counts as one AI clip plus the configured base fee. Reusing a master after a caption change incurs zero new AI clips. Pricing for the user comes from Listing Studio. Provider cost is separate. Send the reviewed version and a stable request ID. Payment confirmation, when required, precedes dispatch.
5. Poll the workspace as usual. A standard take uses one 30-second `meta/muse-video-2/reference-to-video` job. A loop requires `continuousReel.loop=true`, eight scenes and the same photo for the first and last beats. The first seven beats occupy 25 seconds. After checking that take the worker sends its endpoint images to `fal-ai/kling-video/o1/standard/image-to-video` for the five-second return. Both prompts pass moderation before the first submission. Each stage has a separate receipt. The worker joins and checks the complete loop and bills one master.
6. Bind all editable scene trims to the same private 30-second source at `videoFiles.clips[firstClipId]`. A portrait poster and an unbranded master are also available through the render entry. Longer examples can play at their original duration. Customer generation still requires exactly 30 seconds. Save the selected film digest in the optional `recipe.film` field of the Marketing Studio project. Older recipes retain their original shot descriptions when this field is absent. A preview digest never authorizes access to a shoot or becomes a provider media input.

## Tour-specific inputs and offline contract test

Use `continuousReel.direction` for up to 500 characters of plain visual guidance. The planner includes this text and the approved shot lines in the moderated request. Customer photos and any verified plan take precedence over sample materials, colors and amenities.

Templates 1105, 1109, 1110, 1111, 1112, 1114, 1115, 1116, 1117, 1130, 1131, 1133, 1135, 1136, 1139, 1140, 1142, 1145 and 1147 require a real shoot. Fetch the current reader's eligible image plans from `GET /api/studio/videos/reel-floorplans/{shootId}`. Pass the chosen `file:{fileId}` as `continuousReel.floorplanMediaId`, outside `media` and `mediaIds`. The server requires a cleared, verified, visible image on that same released shoot. It sends the selected plan image to fal after the photos for spatial guidance. Floorplans and iGuide assets are excluded from the photo track. The worker rechecks eligibility before uploading or accepting results. Signed Reel clips, posters and downloads also recheck the owner's current access.

For 1111 and 1114, `GET /api/studio/videos/reel-floorplans/{shootId}/{fileId}` returns an authenticated PNG with no original pixels or metadata. Long intersecting wall lines are redrawn at the original aspect ratio. Curves, angled walls and small details may be omitted. An unclear plan returns 422 and the clean video can still be used.

After reviewing the diagram, the user can mark one position per beat. Save `recipe.floorplan` with `shootId`, `fileId`, `reviewed: true` and a `points` list of normalized `{x, y}` values between 0 and 1. The editor overlays these markers on playback and export. The server checks the plan against the same master on every shot and rechecks current file access. The private source stays clean, with no new fal call for position edits.

For the cross-repository check, use the same absolute output filename in both checkouts or mount the export into the offline backend QA container. The test creates a local released plan fixture and submits no paid work. It expects 201 orders covering all 200 IDs, including both Pool Rules stories. It checks all 19 plan requirements, preserves the approved camera directions and prices one master per order. The 85 additional templates each use six scenes. These checks verify the order flow. Only the reviewed bundle has video examples.

```sh
# Frontend
STUDIO_TEST_CONTINUOUS_ORDERS=/tmp/orders.json npx vitest run src/features/marketing-studio/reels/continuous.test.tsx

# Backend test environment
STUDIO_TEST_CONTINUOUS_ORDERS=/tmp/orders.json php vendor/bin/phpunit tests/Integration/ContinuousReelContractTest.php tests/Feature/ContinuousReelTest.php
```

## Recovery and quality

The worker records a submission marker, then writes a separate receipt before updating SQLite. If the acceptance response is lost, reconcile the provider request before retrying. A pending marker survives caption edits, title changes and cancellation. Changes to the underlying take and replacement requests return HTTP 409 while reconciliation is pending. Retry with the original request ID once the matching stage receipt is available. A cancelled attempt also requires the current workspace version. No new payment opens for an unconfirmed retry.

When an existing master is selected for reuse, FFprobe checks the streams before checkout and the worker decodes the full file before delivery. An absent or damaged JPEG is rebuilt privately from the opening frame for loops or at 1.5 seconds for ordinary tours. Poster repair does not change the video, submit a provider request or add a fee. The standard base price for a new render still applies. If the master cannot be decoded, restore the media and review the order. A missing file after checkout cannot trigger a replacement purchase.

The worker checks the vertical H.264 stream, duration and audio, decodes frames, checks abrupt scene changes and extended freezes, normalizes ambient audio and publishes the file only on success. Failed takes follow the existing release or refund flow. The checks detect technical defects and some cuts. Review for identity, anatomy, property fidelity and subtle artifacts before sharing. An intentionally dramatic flash can also trigger review.

## Maintaining the worker checks

The worker scales decoded frames to 162 × 288. `ContinuousReelMotion` checks the FFmpeg scene score and signalstats luma difference and mean on each frame. A score of 0.60 or more, a freeze of at least 2.5 seconds, incomplete telemetry or a decode failure holds the take. For smaller changes it compares each isolated peak to its two neighbors and the local median across five frames on either side. Changes explained almost entirely by a brightness shift are left alone. This preserves the lamp switch in 1071 and the porch light in 1119.

The calibration run used 50 raw and 50 accepted films from the same batch. The check marked 24 suspect frames in 17 raw takes and held none of the 50 accepted films. These are measurements on that batch. Gradual changes, cuts during fast motion, geometry drift or objects appearing can still pass. Sudden flashes or hard pans can be held. Inspect both sides of a flagged frame before deciding on a repair.

Before changing a model or threshold, repeat the cross-repository test and the following offline checks on the combined release. Include both Pool Rules scripts, newly reviewed raw and accepted samples, ordinary room turns, lighting changes and high-motion examples. Compare the held frames with actual playback. Add regression cases for newly identified failure modes.

```sh
php vendor/bin/phpunit tests/Unit/ContinuousReelMotionTest.php tests/Feature/ContinuousReel*Test.php tests/Feature/RepStudioAccessTest.php tests/Feature/StudioVideoBillingTest.php tests/Feature/StudioVideoBetaTest.php tests/Feature/StudioVideoInterestTest.php
php vendor/bin/phpunit --filter test_reel_revisions_restore_the_selected_film tests/Feature/MarketingStudioTest.php
```

When the frontend adds stories, update the allowed IDs, plan-specific IDs, presenter directions and contract counts together. Recheck every manifest digest before switching the frontend. Keep the reader check separate from staging. Neither preview installation nor offline QA should submit a provider order.
