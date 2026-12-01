# Nightly invoice, payout and CRM comparison

The nightly finance step takes the dated SQLite snapshot, its digest, the exact application commit and the UTC clock recorded at capture. The supervisor makes an independent derivative after the service has demonstrated its isolation. The worker imports the frozen snapshot into a new socket-only MySQL 8.4.13 instance, using a separately reviewed schema digest and exception list. Under the same frozen Laravel clock, it compares eight report weeks, past-due invoices, photographer reconciliation and the client import dry run. It then generates weekly payout invoices, up to six client invoices, editor payouts and work allocations on the writable SQLite and MySQL derivatives. Reports run read-only. Provider calls and external effects stay contained in the isolated service.

## Release preparation

Build the worker packet from the reviewed tooling checkout and a full, reachable application commit. This command uses local files and writes a new archive. Review its printed SHA-256. The packet includes the application archive, its embedded Git commit, the fixed driver wheel and the worker code. Supply a separately verified archive with `vendor/` containing the production dependencies in that commit's `composer.lock`. The worker compares every package version and source/dist reference with the lock.

```sh
python3 -B scripts/cutover/nightly/finance/package.py \
  --repo /local/backend --release "$REVIEWED_RELEASE" \
  --wheel /private/pymysql-1.1.2-py3-none-any.whl --output /private/finance-worker.tar.gz
```

## Administrator setup

The repository's nightly configuration keeps `finance` set to `null` until the administrator reviews the host installation and assumes ownership of the scheduled command. The prepared host profile is for the documented Maverick layout, UID 1000 for the nightly account and the approved native MySQL binary. Provision a dedicated, persistent `/var/lib/repro-nightly-finance` directory owned by root with mode 0700, on a filesystem sized for the derived SQLite inputs and disposable native import. Check the estimate and the first observed peak with the current database before scheduling. The isolated process checks the network namespace, denied INET socket creation, read-only inputs and absence of production paths before the supervisor delivers the copy. It runs under an unused low-privilege account. The supervisor observes both existing database services before and after the run.

1. In an approved administrator window, install the reviewed `supervisor.py` at `/opt/repro-nightly-finance/supervisor.py`. Place it in a root-owned directory, with root ownership and no group or other write permissions throughout the path. Give the nightly account access only to the installed supervisor through the fixed command `/usr/bin/python3 -I -S -B /opt/repro-nightly-finance/supervisor.py`. Review any sudo rule locally. The nightly process uses `sudo -n`.
2. Create a root-owned `/etc/repro-nightly-finance/policy.json`. Its directory and ancestors must be root-owned and protected from non-root writes. Set the exact keys in the template below. The three artifacts must be standalone UID 1000 files with mode 0600, single links and canonical paths beneath `/home/maverick`. The dated SQLite capture must have the same protection, at `/home/maverick/repro-nightly/YYYY-MM-DD/snapshot.sqlite`. Both reflinks and full copies are rehashed before delivery. Keep exception contents and database copies private.
3. In the selected nightly config set `finance.argv` to the string array below, `finance.pins` to a mapping of the absolute request script path and installed supervisor path to their independently reviewed SHA-256 values, and `finance.timeout_s` to 4200. The pinned root policy authorizes one application release. Repeat packet generation and independent review for each release change. The runner also verifies that the captured release, digest, clock, table count and row count match the returned finance receipt.
4. Exercise the installed supervisor with synthetic inputs in the administrator sandbox, including an interrupted run and cleanup. Run the approved private snapshot comparison only after that host evidence is reviewed. A qualifying night requires the runner's real finance receipt, verified private scratch and unit cleanup, and the remaining independent gates.

### Root policy template

```json
{
  "release": "<full application commit>",
  "schema_sha256": "<reviewed converted layout SHA-256>",
  "packet": "/home/maverick/repro-nightly-tools/finance-worker.tar.gz",
  "packet_sha256": "<reviewed worker packet SHA-256>",
  "approved_exceptions": "/home/maverick/repro-nightly-tools/reviewed-exceptions.json",
  "exceptions_sha256": "<reviewed exceptions SHA-256>",
  "vendor_archive": "/home/maverick/repro-nightly-tools/finance-vendor.tar.gz",
  "vendor_archive_sha256": "<reviewed vendor archive SHA-256>"
}
```

### Nightly command template

```json
["{python}", "-I", "-B", "/home/maverick/repro-nightly-candidate/scripts/cutover/nightly/finance/request.py",
 "--snapshot", "{snapshot}", "--snapshot-sha256", "{snapshot_sha256}", "--release", "{release}",
 "--as-of-utc", "{as_of_utc}", "--output", "{output}"]
```

### Recover an interrupted rehearsal

Every date shares one serialized, durable `active` directory. The supervisor fsyncs its creation before it delivers private files. After a killed supervisor or reboot, the next run refuses a retained directory. An administrator can inspect the fixed unit with `systemctl status repro-nightly-finance-private.service`. Let it finish or inspect and stop the identified rehearsal unit under the normal administrator process. Then run `sudo /usr/bin/python3 -I -S -B /opt/repro-nightly-finance/supervisor.py --recover`. The command accepts no path, requires the unit and its cgroup to be gone, checks filesystem ownership and mounts, removes the one known scratch directory, and fsyncs the removal. Its cleanup receipt contributes zero qualifying nights. Retry the dated capture through the nightly runner.

Unexpected entries, mounted scratch, and root-owned stages left by the earlier random-directory supervisor in `/var/tmp` require administrator inspection. The recovery command preserves them. Only aggregate equality, counts and evidence hashes belong in shared records.
