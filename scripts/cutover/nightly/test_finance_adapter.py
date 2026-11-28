"""Check the nightly finance adapter boundary without a production account or a service."""
from contextlib import contextmanager
import hashlib
import io
import json
import os
from pathlib import Path
import signal
import subprocess
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

from scripts.cutover.nightly.finance import package, request, worker


class FinanceRequestTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.root = Path(temp.name).resolve()
        self.snapshot = self.root / "snapshot.sqlite"
        self.snapshot.write_bytes(b"synthetic capture")
        self.output = self.root / "finance-receipt-private.json"
        self.release = "a" * 40
        self.digest = hashlib.sha256(self.snapshot.read_bytes()).hexdigest()
        self.clock = "2026-11-28T12:00:00Z"
        self.receipt = {"status": "passed", "snapshot_sha256": self.digest,
                        "rehearsal": {"release": self.release, "snapshot_sha256": self.digest,
                                      "as_of_utc": self.clock}}

    @contextmanager
    def supervisor(self, receipt):
        result = subprocess.CompletedProcess([], 0, (request.PREFIX + json.dumps(receipt) + "\n").encode())
        with patch.object(request.os, "geteuid", return_value=1000, create=True), \
                patch.object(request.subprocess, "run", return_value=result) as run:
            yield run

    def run_request(self):
        request.execute(self.snapshot, self.digest, self.release, self.clock, self.output)

    def test_success_writes_private_receipt_once_and_calls_only_installed_program(self):
        with self.supervisor(self.receipt) as run:
            self.run_request()
            self.assertEqual(json.loads(self.output.read_bytes()), self.receipt)
            if os.name == "posix":
                self.assertEqual(self.output.stat().st_mode & 0o777, 0o600)
            with self.assertRaises(ValueError):
                self.run_request()
            self.assertEqual(run.call_count, 1)
            self.assertEqual(run.call_args.args[0][:8], [
                "/usr/bin/sudo", "-n", "--", "/usr/bin/python3", "-I", "-S", "-B", request.SUPERVISOR])

    def test_wrong_capture_and_malformed_service_response_leave_no_output(self):
        self.receipt["rehearsal"]["as_of_utc"] = "2026-11-27T12:00:00Z"
        for receipt in (self.receipt, {"rehearsal": "invalid"}, []):
            with self.subTest(receipt=receipt), self.supervisor(receipt), self.assertRaises(ValueError):
                self.run_request()
            self.assertFalse(self.output.exists())

    def test_packet_requires_full_release_correct_wheel_and_git_archive_identity(self):
        wheel = self.root / "driver.whl"
        wheel.write_bytes(b"synthetic wheel")
        for release in ("main", self.release):
            with self.subTest(release=release), self.assertRaises(ValueError):
                package.build(self.root, release, wheel, self.output)
        archive = io.BytesIO()
        with tarfile.open(fileobj=archive, mode="w:gz", pax_headers={"comment": "b" * 40}) as stream:
            stream.addfile(tarfile.TarInfo("artisan"), io.BytesIO(b""))
        with patch.object(package, "WHEEL_SHA256", hashlib.sha256(wheel.read_bytes()).hexdigest()), \
                patch.object(package.subprocess, "check_output", side_effect=["app\n", archive.getvalue()]), \
                self.assertRaisesRegex(ValueError, "identity"):
            package.build(self.root, self.release, wheel, self.output)
        self.assertFalse(self.output.exists())

    @unittest.skipUnless(sys.platform == "linux" and os.geteuid() == 0, "needs a root-owned temporary lock on Linux")
    def test_supervisor_lock_rejects_second_request_then_releases(self):
        from scripts.cutover.nightly.finance import supervisor
        path = self.root / "synthetic.lock"
        with supervisor.exclusive_sandbox(path), self.assertRaisesRegex(supervisor.Refused, "another-finance"):
            with supervisor.exclusive_sandbox(path):
                self.fail("second finance request entered the sandbox")
        with supervisor.exclusive_sandbox(path):
            self.assertTrue(path.is_file())

    def test_dependency_archive_cannot_overwrite_reviewed_candidate(self):
        project = self.root / "source"
        project.mkdir()
        lock = project / "composer.lock"
        lock.write_bytes(b'{"packages":[]}')
        for entry in ("composer.lock", "app/test.php", "config/test.php", "vendor/../composer.lock",
                      "vendor-link", "vendor/hardlink", "vendor/symlink"):
            with self.subTest(entry=entry):
                fixture = self.root / "bad.tar.gz"
                with tarfile.open(fixture, "w:gz") as bundle:
                    bundle.addfile(tarfile.TarInfo("vendor/good.php"), io.BytesIO())
                    record = tarfile.TarInfo(entry)
                    if entry.endswith(("symlink", "hardlink")):
                        record.type = tarfile.SYMTYPE if entry.endswith("symlink") else tarfile.LNKTYPE
                        record.linkname = "../composer.lock"
                    bundle.addfile(record, io.BytesIO())
                with self.assertRaises(worker.Refused):
                    worker.extract(fixture, project, vendor_only=True)
                self.assertEqual(lock.read_bytes(), b'{"packages":[]}')
                self.assertFalse((project / "vendor").exists())

    def test_legitimate_dependency_archive_compares_against_git_lock(self):
        project = self.root / "project"
        project.mkdir()
        locked = b'{"packages":[{"name":"example/vendor","version":"1.0.0"}]}'
        fixture = self.root / "good.tar.gz"
        with tarfile.open(fixture, "w:gz") as bundle:
            record = tarfile.TarInfo("vendor/composer/installed.json")
            record.size = len(locked)
            bundle.addfile(record, io.BytesIO(locked))
        worker.extract(fixture, project, vendor_only=True)
        worker.verify_vendor(project, locked)
        (project / "composer.lock").write_bytes(locked)
        with self.assertRaises(worker.Refused):
            worker.verify_vendor(project, locked.replace(b"1.0.0", b"2.0.0"))


@unittest.skipUnless(sys.platform == "linux" and os.geteuid() == 0, "needs Linux root-owned synthetic staging")
class InterruptedFinanceTest(unittest.TestCase):
    def setUp(self):
        from scripts.cutover.nightly.finance import supervisor
        self.supervisor = supervisor
        # The real admission check also requires each ancestor to be root-owned without group/other write access.
        temp = tempfile.TemporaryDirectory(dir="/root", prefix="repro-test-finance-")
        self.addCleanup(temp.cleanup)
        self.base = Path(temp.name)
        self.root = self.base / "state"
        self.root.mkdir(mode=0o700)
        self.absent = patch.object(supervisor, "unit_absent", return_value=True).start()
        self.addCleanup(patch.stopall)

    def test_killed_supervisor_refuses_next_night_until_safe_recovery(self):
        s = self.supervisor
        lock = self.base / "supervisor.lock"
        child = os.fork()
        if child == 0:
            try:
                with s.exclusive_sandbox(lock):
                    stage = s.reserve_stage(self.root)
                    (stage / "input").mkdir(mode=0o700)
                    (stage / "input" / "snapshot.sqlite").write_bytes(b"synthetic")
                    os.kill(os.getpid(), signal.SIGKILL)
            finally:
                os._exit(90)
        _, status = os.waitpid(child, 0)
        self.assertEqual(os.waitstatus_to_exitcode(status), -signal.SIGKILL)
        with s.exclusive_sandbox(lock):
            with self.assertRaisesRegex(s.Refused, "needs-recovery"):
                s.reserve_stage(self.root)
            self.absent.return_value = False
            with self.assertRaisesRegex(s.Refused, "still-present"):
                s.remove_stage(self.root)
            self.assertTrue((self.root / s.STAGE_NAME / "input" / "snapshot.sqlite").exists())
            self.absent.return_value = True
            s.remove_stage(self.root)
            self.assertTrue(s.reserve_stage(self.root).is_dir())
            s.remove_stage(self.root)
            s.remove_stage(self.root)

    def test_unsafe_staging_objects_mounts_and_prior_version_are_preserved(self):
        s = self.supervisor
        outside = self.base / "untouched"
        outside.mkdir()
        sentinel = outside / "sentinel"
        sentinel.write_bytes(b"keep")
        slot = self.root / s.STAGE_NAME
        slot.symlink_to(outside, target_is_directory=True)
        with self.assertRaisesRegex(s.Refused, "unrecognized"):
            s.remove_stage(self.root)
        slot.unlink()
        unknown = self.root / "unrelated"
        unknown.touch()
        with self.assertRaisesRegex(s.Refused, "unknown"):
            s.reserve_stage(self.root)
        unknown.unlink()
        slot = s.reserve_stage(self.root)
        unknown = slot / "unrelated"
        unknown.touch()
        with self.assertRaisesRegex(s.Refused, "unknown-finance-stage-content"):
            s.remove_stage(self.root)
        unknown.unlink()
        (slot / "work").mkdir(mode=0o700)
        (slot / "work" / "nested-link").symlink_to(outside, target_is_directory=True)
        mounts = self.base / "mountinfo"
        mounts.write_text(f"1 2 3:4 / {slot}/child rw - ext4 /dev/mock rw\n")
        with self.assertRaisesRegex(s.Refused, "mounted"):
            s.remove_stage(self.root, mounts)
        s.remove_stage(self.root)
        self.assertEqual(sentinel.read_bytes(), b"keep")
        legacy = self.base / "repro-private-finance-abcd1234"
        legacy.mkdir()
        with self.assertRaisesRegex(s.Refused, "legacy-private-stage"):
            s.ensure_no_legacy_stage(self.base)
        self.assertTrue(legacy.is_dir())
