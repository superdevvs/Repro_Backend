"""Exercise the real Linux isolation boundary when a pinned runtime is available."""
import os
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


RUNTIME = os.environ.get('SHOOT_3D_PLANS_TEST_RUNTIME')


@unittest.skipUnless(sys.platform == 'linux' and hasattr(os, 'geteuid') and os.geteuid() != 0 and RUNTIME,
                     'requires non-root Linux and SHOOT_3D_PLANS_TEST_RUNTIME')
class LinuxSandboxTest(unittest.TestCase):
    def test_rootless_policy_checks_actual_denials_and_a_writable_stage(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            scripts = root / 'converter'
            # Run on the native Linux filesystem even from a host bind mount.
            shutil.copytree(Path(__file__).resolve().parent, scripts, ignore=shutil.ignore_patterns('__pycache__'))
            stage = root / 'work'
            stage.mkdir(mode=0o700)
            outside = root / 'outside.probe'
            outside.write_text('unchanged', encoding='utf-8')

            command = [sys.executable, '-I', '-B', '-S', str(scripts / 'linux_sandbox.py'),
                       '--stage', str(stage), '--dependencies', RUNTIME, '--probe']
            result = subprocess.run(command, stdin=subprocess.DEVNULL, capture_output=True, timeout=15, check=False)
            self.assertEqual(result.returncode, 0, result.stderr.decode())
            self.assertEqual((stage / 'sandbox-probe').read_text(encoding='utf-8'), 'private stage writable')
            self.assertEqual(outside.read_text(encoding='utf-8'), 'unchanged')

            stage.chmod(0o755)
            result = subprocess.run(command, stdin=subprocess.DEVNULL, capture_output=True, timeout=15, check=False)
            self.assertEqual(result.returncode, 4, result.stderr.decode())
