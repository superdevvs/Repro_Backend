# 3D Plan worker rollout

Generation defaults to off. Deploy and migrate through the standard release before enabling the worker.

## R/E Pro production runtime

1. Download the Linux x86-64 wheel pinned in `scripts/floorplan_3d/requirements.txt` from the official Python package index. As the deployment user, run `python3 -I -B -S scripts/floorplan_3d/install_runtime.py /path/to/pypdfium2-5.15.2-py3-none-manylinux_2_17_x86_64.manylinux2014_x86_64.whl`. The installer checks the release digest and installs a copy readable by the `www-data` group. It can verify the same installed version again without changing its contents.
2. With `SHOOT_3D_PLANS_ENABLED=false`, set `SHOOT_3D_PLANS_SANDBOX_MODE=landlock`, `SHOOT_3D_PLANS_PYTHON=/usr/bin/python3`, and `SHOOT_3D_PLANS_PYTHON_PATH=/home/maverick/repro-floorplan-runtime/5.15.2`. Refresh Laravel's config cache. Run `php artisan shoots:3d-plans --check-worker` in the queue environment and confirm that isolation works.
3. Set `SHOOT_3D_PLAN_SHOOT_IDS=5980,6038,5934,6044`, `SHOOT_3D_PLANS_SCHEDULER_WORKER=true`, and enable `SHOOT_3D_PLANS_ENABLED`. Refresh the config cache. The existing non-root Laravel scheduler drains at most two jobs from the dedicated queue per run and blocks overlapping drains. An empty allowlist enables eligible imports for all shoots.
4. Run `php artisan shoots:3d-plans --shoot-id=5980 --shoot-id=6038 --shoot-id=5934` to inspect the pilot sources. Add `--apply` to queue them. Shoot #6044 uses its reviewed scan. Check the worker results, private previews, and delivery gates before expanding the allowlist.

Landlock requires Linux x86-64 or AArch64, ABI 3 or newer, a non-root worker, and libseccomp. The worker reads its runtime and converter, writes to a private stage, and blocks network and child process creation. It fails closed if these rules cannot be applied.

## Dedicated system service

Deployments using Bubblewrap can install the pinned Python environment at `/opt/repro-floorplan-3d`, point `SHOOT_3D_PLANS_PYTHON` to that environment's Python executable, and use `scripts/deploy/repro-floorplan-3d.service`. Run the same application preflight. Enable one drain method at a time. The service requires writable access to the app's SQLite and storage paths.

## Source and rollout checks

An authenticated iGUIDE import can pair its private SVG archive and room summary with an eligible same-view PDF. A scan-clean, verified archive with a usable view token enriches the model. The vector PDF path serves imports whose provider data lacks a valid pair.

Check Tour Settings and `failed_jobs` for generation outcomes. Public visibility remains available through separate Branded and MLS switches. To suspend new and generated plans, set `SHOOT_3D_PLANS_ENABLED=false` and refresh config. Stop the dedicated worker if the deployment uses a system service.

## Rebuilding the viewer

After editing `resources/three-d-plan/viewer.source.js`, run `npm ci --prefix resources/three-d-plan` and `npm run build --prefix resources/three-d-plan`. Include the updated `viewer.js` in the release.
