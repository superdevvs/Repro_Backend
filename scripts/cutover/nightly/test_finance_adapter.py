"""Check the nightly finance adapter boundary without a production account or a service."""
from contextlib import contextmanager
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tarfile
import tempfile
import unittest
from unittest.mock import patch

from scripts.cutover.nightly.finance import package, request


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
