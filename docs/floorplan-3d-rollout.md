# 3D Plan worker rollout

Generation is off by default. Provision and check the isolated runtime while `SHOOT_3D_PLANS_ENABLED=false`.

1. Provision Bubblewrap and a Python 3 virtual environment at `/opt/repro-floorplan-3d`. Install the pinned dependency with `/opt/repro-floorplan-3d/bin/python -m pip install -r scripts/floorplan_3d/requirements.txt`. Keep the runtime read-only to the queue user.
2. Set `SHOOT_3D_PLANS_PYTHON=/opt/repro-floorplan-3d/bin/python` in the app environment. Verify the real runtime as the worker identity with `sudo -u www-data /usr/bin/php artisan shoots:3d-plans --check-worker`. The check must succeed before enabling generation. The parser requires unprivileged Bubblewrap user and network namespaces in the worker environment.
3. Install `scripts/deploy/repro-floorplan-3d.service` under the system service manager, reload it, and start one worker. Confirm the user can read the canonical MediaStorage path and write `storage/app/private/shoot-3d-plans/` with access from PHP-FPM. The service covers the default SQLite location. An alternate SQLite location requires the matching systemd writable path.
4. Apply the migration through the normal release. Set `SHOOT_3D_PLAN_SHOOT_IDS` to the approved comma-separated pilot IDs, enable `SHOOT_3D_PLANS_ENABLED`, refresh the Laravel config cache, and restart the worker. An empty allowlist enables all otherwise eligible shoots.
5. Run `php artisan shoots:3d-plans --shoot-id=5980 --shoot-id=6038 --shoot-id=5934` to inspect existing candidates. Add `--apply` to queue confirmed picks. Check status, inspect the private previews, and verify the existing guest and public release gates before expanding the allowlist.

The worker handles only the `floorplan-3d` queue. Check the service journal, `failed_jobs`, and the queued and failed states in Tour Settings. The scheduler recovers processing records that have stopped moving. Public visibility is a separate setting from generation.

Roll back by setting `SHOOT_3D_PLANS_ENABLED=false`, refreshing config and stopping this worker. The normal 2D preview and import workers continue operating. Existing private artifacts are kept for the same source revision until that source changes or the shoot is removed.

## Rebuilding the viewer

The versioned browser bundle ships with the backend so deployments can serve the same reviewed code in a sandbox without fetching dependencies. After editing `resources/three-d-plan/viewer.source.js`, run `npm ci --prefix resources/three-d-plan` and `npm run build --prefix resources/three-d-plan`, then include the updated `viewer.js` in the release.
