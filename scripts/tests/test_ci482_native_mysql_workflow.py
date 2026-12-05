from pathlib import Path
import unittest
import yaml


ROOT = Path(__file__).resolve().parents[2]
WORKFLOW = yaml.load((ROOT / ".github/workflows/ci482-native-mysql-diagnostic.yml").read_text(),
                     Loader=yaml.BaseLoader)


class NativeMysqlWorkflowTests(unittest.TestCase):
    def test_pr_only_non_deploying_route_uses_exact_source_and_read_only_scope(self):
        self.assertEqual(set(WORKFLOW["on"]), {"pull_request"})
        self.assertEqual(WORKFLOW["on"]["pull_request"]["branches"], ["master"])
        self.assertEqual(WORKFLOW["permissions"], {"contents": "read"})
        self.assertEqual(set(WORKFLOW["jobs"]), {"isolated-native-mysql-diagnostic"})
        job = WORKFLOW["jobs"]["isolated-native-mysql-diagnostic"]
        self.assertEqual(job["services"]["mysql"]["image"], "mysql:8.4")
        canonical = yaml.load((ROOT / ".github/workflows/ci.yml").read_text(), Loader=yaml.BaseLoader)
        canonical_backend = canonical["jobs"]["backend"]
        diagnostic_php = next(step["with"] for step in job["steps"]
                              if step.get("name") == "Set up PHP")
        canonical_php = next(step["with"] for step in canonical_backend["steps"]
                             if step.get("name") == "Set up PHP")
        self.assertEqual(diagnostic_php["php-version"], canonical_php["php-version"])
        self.assertEqual(diagnostic_php["extensions"], canonical_php["extensions"])
        self.assertEqual(diagnostic_php["tools"], canonical_php["tools"])
        self.assertEqual(job["name"], "PR candidate: isolated PR496 source diagnostic")
        self.assertEqual(job["env"]["STOX_DIAGNOSTIC_SOURCE_SHA"], "8bd0e92db1c1b18f65387a59472fccd574e9f1ac")
        self.assertEqual(job["env"]["DB_HOST"], "127.0.0.1")
        self.assertEqual(job["env"]["DB_DATABASE"], "lidoportfolio_ci")
        self.assertEqual(job["env"]["DB_PASSWORD"], "root")
        for step in job["steps"]:
            if step.get("uses"):
                self.assertRegex(step["uses"], r"@[0-9a-f]{40}$")
        steps = job["steps"]
        source_checkout = next(step for step in steps if step.get("name", "").startswith("Check out the exact"))
        self.assertIn("PR496", source_checkout["name"])
        self.assertEqual(source_checkout["with"]["ref"], "8bd0e92db1c1b18f65387a59472fccd574e9f1ac")
        self.assertEqual(source_checkout["with"].get("persist-credentials"), "false")
        self.assertFalse(any("secrets." in str(step) or "deploy" in step.get("name", "").casefold()
                             for step in steps))
        upload = next(step for step in steps if step.get("uses", "").startswith("actions/upload-artifact"))
        self.assertEqual(upload["uses"],
                         "actions/upload-artifact@ea165f8d65b6e75b540449e92b4886f43607fa02")
        self.assertEqual(upload["if"], "always()")
        self.assertEqual(upload["with"]["if-no-files-found"], "error")
        self.assertEqual(upload["with"]["retention-days"], "14")
        source = (ROOT / "scripts/ci482_native_mysql_diagnostic.py").read_text()
        for setup_step in ("check-platform-reqs", '"composer", "install"', "key:generate",
                           "config:clear", "migrate:fresh", "--seed"):
            self.assertIn(setup_step, source)
        self.assertIn('"migrate:fresh", "--seed", "--force"', source)
        self.assertIn("SELECT VERSION(), DATABASE()", source)
        self.assertIn("_positive_control", source)
        self.assertIn("--log-events-text", source)

    def test_trusted_canonical_workflow_is_not_rewritten_by_this_route(self):
        canonical = (ROOT / ".github/workflows/ci.yml").read_text()
        deploy = (ROOT / ".github/workflows/deploy-stoxla-production.yml").read_text()
        self.assertIn("PHPUnit (PHP 8.4)", canonical)
        self.assertIn("verify-ci.sh --backend", canonical)
        self.assertIn("deploy-stoxla-production.yml", canonical)
        self.assertIn("stoxla-production-deploy", deploy)


if __name__ == "__main__":
    unittest.main()
