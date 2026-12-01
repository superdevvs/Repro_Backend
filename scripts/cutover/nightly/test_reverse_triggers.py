"""Check the pinned nightly trigger helper against changed and incomplete definitions."""
import hashlib
import importlib.util
import json
from pathlib import Path
import sqlite3
import tempfile
import unittest

HERE = Path(__file__).resolve().parent
SPEC = importlib.util.spec_from_file_location("nightly_triggers", HERE / "apply-reviewed-reverse-triggers.py")
helper = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(helper)


def row(name, definition):
    return dict(zip(("TRIGGER_NAME", "DEFINER", "ACTION_TIMING", "EVENT_MANIPULATION", "EVENT_OBJECT_TABLE", "ACTION_STATEMENT"),
                    (name, "repro_transfer@localhost", *definition[:4])))


class NightlyTriggerTests(unittest.TestCase):
    def test_config_pins_release_helper_and_dependencies(self):
        config = json.loads((HERE / "nightly-config.json").read_bytes())
        stored = config["reverse_triggers"]
        relative = Path(stored["path"]).relative_to(config["candidate_root"])
        self.assertEqual(helper.REPO / relative, Path(helper.__file__).resolve())
        self.assertEqual(helper.digest(helper.REPO / relative), stored["sha256"])
        for relative, sha in helper.PINNED.items():
            self.assertEqual(helper.digest(helper.REPO / relative), sha)

    def test_reviewed_inputs_from_a_fresh_standalone_snapshot(self):
        from contextlib import closing

        with tempfile.TemporaryDirectory() as temporary:
            snapshot = Path(temporary) / "snapshot.sqlite"
            manifest = json.loads((helper.REPO / helper.CASCADE).read_bytes())
            tables = {item["table"] for item in manifest} | {
                "shoots", "aryeo_changes", "shoot_files", "payments", "iguide_lab_projects",
                "iguide_lab_compositions", "iguide_lab_pipelines", "iguide_lab_masks", "iguide_lab_sections",
                "iguide_lab_workflow_items", "iguide_lab_tour_run_targets", "iguide_lab_tour_captures",
                "iguide_lab_tour_surveys",
            }
            with closing(sqlite3.connect(snapshot)) as db:
                for table in tables:
                    db.execute(f'create table "{table}" (id integer primary key)')
                db.execute("CREATE TRIGGER local_change AFTER DELETE ON shoots BEGIN SELECT 1; END")
            sha = hashlib.sha256(snapshot.read_bytes()).hexdigest()
            _, _, direct, extra, expected = helper.prepare(helper.REPO, snapshot, sha)
            self.assertIn("local_change", direct)
            self.assertEqual(11, len(extra))
            self.assertEqual(expected, direct.keys() | extra.keys())
            with self.assertRaisesRegex(helper.Refused, "snapshot_hash_changed"):
                helper.prepare(helper.REPO, snapshot, "0" * 64)
            Path(str(snapshot) + "-wal").touch()
            with self.assertRaisesRegex(helper.Refused, "sidecar"):
                helper.prepare(helper.REPO, snapshot, sha)

    def test_partial_installation_allows_only_missing_reviewed_additions(self):
        direct = {"base": ("AFTER", "DELETE", "shoots", "BEGIN SELECT 'a b'; END")}
        extra = {"reviewed": ("BEFORE", "UPDATE", "shoots", "BEGIN SELECT 2; END", "ddl")}
        expected = {"base", "reviewed"}
        found = {"base": row("base", direct["base"])}
        helper.check_triggers(found, direct, extra, expected, complete=False)
        with self.assertRaisesRegex(helper.Refused, "missing_trigger"):
            helper.check_triggers(found, direct, extra, expected, complete=True)
        found["reviewed"] = row("reviewed", extra["reviewed"])
        helper.check_triggers(found, direct, extra, expected, complete=True)
        for name in ("base", "reviewed"):
            with self.subTest(definer=name), self.assertRaisesRegex(helper.Refused, "definer_differs"):
                helper.check_triggers({**found, name: {**found[name], "DEFINER": "other@localhost"}},
                                      direct, extra, expected, complete=False)
            with self.subTest(name=name), self.assertRaisesRegex(helper.Refused, "definition_differs"):
                helper.check_triggers({**found, name: {**found[name], "EVENT_OBJECT_TABLE": "other"}},
                                      direct, extra, expected, complete=False)
        with self.assertRaisesRegex(helper.Refused, "definition_differs"):
            helper.check_triggers({**found, "base": {**found["base"], "ACTION_STATEMENT": "BEGIN SELECT 'a  b'; END"}},
                                  direct, extra, expected, complete=False)
        for replacement in ({}, {**found, "unreviewed": found["base"]}):
            with self.assertRaisesRegex(helper.Refused, "unknown_or_missing"):
                helper.check_triggers(replacement, direct, extra, expected, complete=False)
