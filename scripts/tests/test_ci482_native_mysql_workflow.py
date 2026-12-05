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
        self.assertEqual(job["env"]["STOX_DIAGNOSTIC_SOURCE_SHA"], "8bd0e92db1c1b18f65387a59472fccd574e9f1ac")
        self.assertEqual(job["env"]["DB_HOST"], "127.0.0.1")
        self.assertEqual(job["env"]["DB_DATABASE"], "lidoportfolio_ci")
        self.assertEqual(job["env"]["DB_PASSWORD"], "root")
        for step in job["steps"]:
            if step.get("uses"):
                self.assertRegex(step["uses"], r"@[0-9a-f]{40}$")
        steps = job["steps"]
        source_checkout = next(step for step in steps if step.get("name", "").startswith("Check out the exact"))
        self.assertEqual(source_checkout["with"]["ref"], "8bd0e92db1c1b18f65387a59472fccd574e9f1ac")
        self.assertEqual(source_checkout["with"].get("persist-credentials"), "false")
        self.assertFalse(any("secrets." in str(step) or "deploy" in step.get("name", "").casefold()
                             for step in steps))
        self.assertTrue(all(not step.get("uses", "").startswith("actions/upload-artifact") for step in steps))

    def test_trusted_canonical_workflow_is_not_rewritten_by_this_route(self):
        canonical = (ROOT / ".github/workflows/ci.yml").read_text()
        deploy = (ROOT / ".github/workflows/deploy-stoxla-production.yml").read_text()
        self.assertIn("PHPUnit (PHP 8.4)", canonical)
        self.assertIn("verify-ci.sh --backend", canonical)
        self.assertIn("deploy-stoxla-production.yml", canonical)
        self.assertIn("stoxla-production-deploy", deploy)


if __name__ == "__main__":
    unittest.main()
