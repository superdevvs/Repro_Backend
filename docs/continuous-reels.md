# Continuous Reel generation in Marketing Studio

## Release checks

- The catalog advertises `data.creation.continuousReel` independently of the Remotion renderer. Existing Studio access, video beta restrictions, assignment checks and Listing Studio checkout still apply. This path needs both `STUDIO_VIDEOS_ENABLED` and `STUDIO_VIDEOS_GENERATION_ENABLED`. Set `STUDIO_CONTINUOUS_REELS_ENABLED=false` to stop new continuous orders. Existing queue receipts can finish.
- PHP and the Studio queue worker need the existing fal and OpenAI moderation credentials, GD, FFmpeg and FFprobe. Check `STUDIO_FFMPEG_PATH` and `STUDIO_FFPROBE_PATH` in both processes. FFmpeg must support H.264 decoding, AAC, loudnorm, freezedetect, signalstats, scene scores and JPEG. Provide free temporary space under `storage/app/private/studio/reel-work`. Use the existing shared private `studio_videos` and `studio_receipts` disks. Refresh the config cache and the Studio workers with the coordinated release.
- The continuous Reel generator adds no migration. The combined Studio beta release includes `2026_12_27_010000_create_studio_video_interests.php`. Check its status with `php artisan migrate:status` and include that migration in the coordinated release if pending. Keep the existing beta and offer-delivery controls in place.
- Install the matching frontend's approved MP4 preview files at `storage/app/private/studio/reel-previews/{templateId}/{sha256}.mp4`. Verify each digest against the release manifest and grant the web process read access. Only Studio readers can request `GET /api/studio/videos/reel-previews/{templateId}/{sha256}`. Preview files are examples only. They never become location or actor inputs to a customer's order.

## Preview installation

Use a trusted copy of the matching frontend bundle in a private staging directory. Each entry in `manifest.json` has a positive byte count, its lowercase SHA-256 digest and a display name. A template can have several films. The corresponding asset must exist at `{templateId}/{sha256}.mp4` next to the manifest. Compare the staged manifest with the reviewed release before installing.

Run from the backend release as an operator with write access to private Studio storage and membership in the web group. Ensure the web process can traverse the private Studio parent directory. Run the final read check under the web reader account with a copy of the matching manifest it can read.

```sh
php artisan studio:reel-previews /private/stage/manifest.json
php artisan studio:reel-previews /private/stage/manifest.json --install --group=www-data
php artisan studio:reel-previews /private/stage/manifest.json --installed
```

The default validates the whole stage without writing. Installation rechecks the stage, verifies temporary copies and renames each on the same filesystem with mode 0660. Existing matching files are reused. Mismatches stop installation and earlier releases remain in place. Recheck the installed count and byte total before activating the matching frontend. To roll back, restore the previous frontend manifest and assets. Test a known preview as an authorized Studio user and check an unauthenticated request returns 401. The command does not change billing, access rules or user projects.

## Order contract

1. Robbie's existing plan endpoint accepts `context.continuousReel=true` for a 30-second photo Reel. It proposes six five-second editable beats inside one moving shot. The proposal does not submit media to fal.
2. Use the ordinary timeline validation and workspace flow. Set `timeline.continuousReel` to `{templateId, title, beats: [{seconds, caption}, …]}`. Supported IDs are 1001–1088 and 1099–1125. Choose portrait, 720p and unbranded, one variant named `Reel takes`, six or eight photo clips, 30 seconds in total. Set each clip's `duration` to its beat length and `effect.prompt` to the approved shot direction. Use the same optional `effect.presenter` throughout. The server constructs image tags. Do not bake titles, effects, music or transitions into the take.
3. Supply authorized photos of one shoot or a set of the user's own uploads. Reuse a media ID for multiple views of the same photo. The compiler sends each whole photo once, ordered by first appearance. An optional, consented portrait goes first and is referenced for identity only. A preset host uses text direction. No public customer URLs are accepted.
4. Quote and approve through the saved workspace's existing video checkout. One new master counts as one AI clip plus the configured base fee. Reusing a master after a caption change incurs zero new AI clips. Pricing for the user comes from Listing Studio. Provider cost is separate. Send the reviewed version and a stable request ID. Payment confirmation, when required, precedes dispatch.
5. Poll the workspace as usual. The Studio worker submits one `meta/muse-video-2/reference-to-video` job and requeues status checks. On completion, bind all editable scene trims to the same private 30-second source at `videoFiles.clips[firstClipId]`. A portrait poster and an unbranded master are also available through the render entry.

## Tour-specific inputs and offline contract test

Use `continuousReel.direction` for up to 500 characters of plain visual guidance. The planner includes this text and the approved shot lines in the moderated request. Customer photos and any verified plan take precedence over sample materials, colors and amenities.

Templates 1105, 1109, 1110, 1111, 1112, 1114, 1115, 1116 and 1117 require a real shoot. Fetch the current reader's eligible image plans from `GET /api/studio/videos/reel-floorplans/{shootId}`. Pass the chosen `file:{fileId}` as `continuousReel.floorplanMediaId`, outside `media` and `mediaIds`. The server requires a cleared, verified, visible image on that same released shoot. It adds the plan after the photos as spatial guidance.

For 1111 and 1114, `GET /api/studio/videos/reel-floorplans/{shootId}/{fileId}` returns an authenticated PNG with no original pixels or metadata. Long intersecting wall lines are redrawn at the original aspect ratio. Curves, angled walls and small details may be omitted. An unclear plan returns 422 and the clean video can still be used.

After reviewing the diagram, the user can mark one position per beat. Save `recipe.floorplan` with `shootId`, `fileId`, `reviewed: true` and a `points` list of normalized `{x, y}` values between 0 and 1. The editor overlays these markers on playback and export. The server checks the plan against the same master on every shot and rechecks current file access. The private source stays clean, with no new fal call for position edits.

For the cross-repository check, use the same absolute output filename in both checkouts or mount the export into the offline backend QA container. The test creates a local released plan fixture and submits no paid work. It expects 116 orders covering 115 unique IDs, including both Pool Rules stories.

```sh
# Frontend
STUDIO_TEST_CONTINUOUS_ORDERS=/tmp/orders.json npx vitest run src/features/marketing-studio/reels/continuous.test.tsx

# Backend test environment
STUDIO_TEST_CONTINUOUS_ORDERS=/tmp/orders.json php vendor/bin/phpunit tests/Integration/ContinuousReelContractTest.php tests/Feature/ContinuousReelTest.php
```

## Recovery and quality

The worker records a submission marker, then writes a separate receipt before updating SQLite. Retry with the original request ID to resume an accepted job. If the acceptance response is lost, reconcile the provider request before resubmitting. A pending marker without a receipt stops automatic submission. There is no automatic paid repair, model fallback or training job.

The worker checks the vertical H.264 stream, duration and audio, decodes frames, checks abrupt scene changes and extended freezes, normalizes ambient audio and publishes the file only on success. Failed takes follow the existing release or refund flow. The checks detect technical defects and some cuts. Review for identity, anatomy, property fidelity and subtle artifacts before sharing. An intentionally dramatic flash can also trigger review.

## Maintaining the worker checks

The worker scales decoded frames to 162 × 288. `ContinuousReelMotion` checks the FFmpeg scene score and signalstats luma difference and mean on each frame. A score of 0.60 or more, a freeze of at least 2.5 seconds, incomplete telemetry or a decode failure holds the take. For smaller changes it compares each isolated peak to its two neighbors and the local median across five frames on either side. Changes explained almost entirely by a brightness shift are left alone. This preserves the lamp switch in 1071 and the porch light in 1119.

The calibration run used 50 raw and 50 accepted films from the same batch. The check marked 24 suspect frames in 17 raw takes and held none of the 50 accepted films. These are measurements on that batch. Gradual changes, cuts during fast motion, geometry drift or objects appearing can still pass. Sudden flashes or hard pans can be held. Inspect both sides of a flagged frame before deciding on a repair.

Before changing a model or threshold, repeat the cross-repository test and the following offline checks on the combined release. Include both Pool Rules scripts, newly reviewed raw and accepted samples, ordinary room turns, lighting changes and high-motion examples. Compare the held frames with actual playback. Add regression cases for newly identified failure modes.

```sh
php vendor/bin/phpunit tests/Unit/ContinuousReelMotionTest.php tests/Feature/ContinuousReelTest.php tests/Feature/RepStudioAccessTest.php tests/Feature/StudioVideoBillingTest.php tests/Feature/StudioVideoBetaTest.php tests/Feature/StudioVideoInterestTest.php
```

When the frontend adds stories, update the allowed IDs, plan-specific IDs, presenter directions and contract counts together. Recheck every manifest digest before switching the frontend. Keep the reader check separate from staging. Neither preview installation nor offline QA should submit a provider order.
