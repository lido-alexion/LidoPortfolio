from pathlib import Path
import unittest

import yaml


ROOT = Path(__file__).resolve().parents[1]
WORKFLOW_PATH = ROOT / ".github/workflows/ci.yml"
DEPLOY_WORKFLOW_PATH = ROOT / ".github/workflows/deploy-stoxla-production.yml"


class UniqueKeyLoader(yaml.BaseLoader):
    def construct_mapping(self, node, deep=False):
        mapping = {}
        for key_node, value_node in node.value:
            key = self.construct_object(key_node, deep=deep)
            if key in mapping:
                raise ValueError(f"duplicate YAML key: {key}")
            mapping[key] = self.construct_object(value_node, deep=deep)
        return mapping


WORKFLOW = yaml.load(WORKFLOW_PATH.read_text(), Loader=UniqueKeyLoader)
DEPLOY_WORKFLOW = yaml.load(DEPLOY_WORKFLOW_PATH.read_text(), Loader=UniqueKeyLoader)
JOBS = WORKFLOW["jobs"]


class WorkflowGraphTests(unittest.TestCase):
    def test_yaml_parses_and_every_dependency_exists(self):
        for job_id, job in JOBS.items():
            needs = job.get("needs", [])
            if isinstance(needs, str):
                needs = [needs]
            for dependency in needs:
                self.assertIn(dependency, JOBS, f"{job_id} depends on missing job {dependency}")

    def test_canonical_check_names_remain_stable(self):
        self.assertEqual(JOBS["backend"]["name"], "PHPUnit (PHP 8.4)")
        self.assertEqual(JOBS["frontend"]["name"], "Frontend tests and production build (Node 22)")
        self.assertEqual(JOBS["vps-health"]["name"], "VPS health monitor tests (Python 3.12)")
        self.assertEqual(JOBS["ai-runtime"]["name"], "Python AI and FastMCP contracts")
        self.assertEqual(JOBS["frontend"]["timeout-minutes"], "45")

    def test_backend_evidence_upload_is_attempt_bound_and_does_not_replace_gate(self):
        backend = JOBS["backend"]
        verifier = [step for step in backend["steps"] if "verify-ci.sh --backend" in step.get("run", "")]
        uploads = [step for step in backend["steps"]
                   if step.get("uses", "").startswith("actions/upload-artifact")]
        self.assertEqual(len(verifier), 1)
        receipt_upload = [step for step in uploads if step.get("with", {}).get("name", "").startswith("phpunit-evidence-")]
        self.assertEqual(len(receipt_upload), 1)
        upload = receipt_upload[0]
        binders = [step for step in backend["steps"]
                   if "--bind-preupload-backend-status" in step.get("run", "")]
        self.assertEqual(len(binders), 1)
        binder = binders[0]
        self.assertEqual(binder["if"], "always()")
        self.assertEqual(binder["env"]["STOX_PRE_UPLOAD_BACKEND_STATUS"], "${{ job.status }}")
        # A binder error must not suppress an already-written sanitized receipt.
        # If binding/upload fails, these steps still fail the required backend job.
        self.assertEqual(upload["if"], "always()")
        self.assertEqual(upload["with"]["if-no-files-found"], "error")
        self.assertIn("${{ github.run_id }}-${{ github.run_attempt }}", upload["with"]["name"])
        self.assertIn("${{ github.run_id }}-${{ github.run_attempt }}", upload["with"]["path"])
        self.assertEqual(upload["with"]["retention-days"], "14")

    def test_ci482_python_suite_uses_existing_backend_scope_and_exact_candidate(self):
        backend = JOBS["backend"]
        baseline_fetch = [step for step in backend["steps"]
                          if "git fetch --no-tags --depth=1 origin 8be4839a9bda5e9c56ee12fa240c7c7a512e4f8c" in step.get("run", "")]
        self.assertEqual(len(baseline_fetch), 1)
        coverage_steps = [step for step in backend["steps"]
                          if "ci482_hosted_python_coverage.py" in step.get("run", "")]
        self.assertEqual(len(coverage_steps), 1)
        coverage = coverage_steps[0]
        self.assertEqual(coverage["env"]["EXPECTED_SHA"], "${{ github.sha }}")
        self.assertIn("$EXPECTED_SHA", coverage["run"])
        self.assertEqual(coverage["if"], "always()")
        step_names = [step.get("name", "") for step in backend["steps"]]
        self.assertLess(step_names.index(baseline_fetch[0]["name"]),
                        step_names.index(coverage["name"]))
        self.assertLess(step_names.index("Bind PHPUnit evidence to pre-upload backend status"),
                        step_names.index(coverage["name"]))
        self.assertLess(step_names.index(coverage["name"]),
                        step_names.index("Upload attempt-bound PHPUnit inventory and result evidence"))
        self.assertIn("github.ref == 'refs/heads/master'", backend["if"])
        self.assertIn("github.event.pull_request.draft == false", backend["if"])
        self.assertIn("backend", JOBS["package"]["needs"])
        readiness = JOBS["readiness"]
        self.assertIn("backend", readiness["needs"])
        readiness_gate = "\n".join(step.get("run", "") for step in readiness["steps"])
        self.assertIn("ci_release_contract.py readiness", readiness_gate)

    def test_ci482_hosted_runner_has_fixed_suite_and_fails_on_skips(self):
        runner = (ROOT / "scripts/ci482_hosted_python_coverage.py").read_text()
        expected = (
            "test_ci482_inert_publication", "test_ci_batch_policy",
            "test_ci482_s4_workflow_contract", "test_ci482_s7_s5_preflight",
            "test_ci482_artifact_reconcile", "test_ci482_receipt_acceptance",
            "test_ci_batch_metrics", "test_ci482_hosted_python_coverage",
        )
        for module in expected:
            self.assertIn(f'"{module}"', runner)
        self.assertIn('"git", "rev-parse", "HEAD"', runner)
        self.assertIn('if observed.stdout.strip() != expected_sha:', runner)
        self.assertIn('if not result.wasSuccessful() or skipped:', runner)
        self.assertNotIn("continue-on-error", runner)

    def test_pr_independent_inventory_is_collected_and_uploaded_for_same_attempt(self):
        backend = JOBS["backend"]
        collector = next(step for step in backend["steps"] if "ci482_independent_inventory.py" in step.get("run", ""))
        upload = next(step for step in backend["steps"]
                      if step.get("with", {}).get("name", "").startswith("phpunit-independent-inventory-"))
        binder = next(step for step in backend["steps"] if "--bind-preupload-backend-status" in step.get("run", ""))
        receipt_upload = next(step for step in backend["steps"]
                              if step.get("with", {}).get("name", "").startswith("phpunit-evidence-"))
        steps = backend["steps"]
        self.assertLess(steps.index(binder), steps.index(collector))
        self.assertLess(steps.index(collector), steps.index(receipt_upload))
        self.assertLess(steps.index(receipt_upload), steps.index(upload))
        self.assertEqual(collector["if"], "always() && github.event_name == 'pull_request'")
        self.assertIn("--bind-preupload-backend-status", "\n".join(step.get("run", "") for step in backend["steps"]))
        for identity in ("github.run_id", "github.run_attempt", "github.event.pull_request.number",
                         "github.event.pull_request.head.sha", "github.sha"):
            self.assertIn(identity, collector["run"] + str(collector.get("env", {})))
        self.assertEqual(upload["if"], "always() && github.event_name == 'pull_request'")
        self.assertEqual(upload["with"]["if-no-files-found"], "error")
        self.assertIn("stox-phpunit-evidence-${{ github.run_id }}-${{ github.run_attempt }}", collector["run"])
        self.assertIn("artifact-evidence.json", collector["run"])
        self.assertIn("independent-expanded-inventory.json", upload["with"]["path"])
        self.assertIn("github.run_id", upload["with"]["name"])
        self.assertIn("github.run_attempt", upload["with"]["name"])
        self.assertEqual(upload["with"]["retention-days"], "14")

    def test_backend_upload_failure_or_cancellation_cannot_be_reported_as_acceptance(self):
        backend = JOBS["backend"]
        uploads = [step for step in backend["steps"]
                   if step.get("uses", "").startswith("actions/upload-artifact")]
        package = JOBS["package"]
        for simulated_upload_outcome in ("failure", "cancelled"):
            with self.subTest(upload_outcome=simulated_upload_outcome):
                # Both artifacts remain mandatory after failed/cancelled collection.
                self.assertEqual(len(uploads), 2)
                for upload in uploads:
                    self.assertEqual(upload["if"], "always()" if "github.event_name" not in upload["if"]
                                     else "always() && github.event_name == 'pull_request'")
                    self.assertEqual(upload["with"]["if-no-files-found"], "error")
                    self.assertNotIn("continue-on-error", upload)
                self.assertNotIn("continue-on-error", backend)
                self.assertIn("backend", package["needs"])
                self.assertTrue(all("github.run_attempt" in upload["with"]["name"] for upload in uploads))

    def test_batch_policy_remains_an_offline_fixture_and_deploy_graph_is_unchanged(self):
        workflows = "\n".join(path.read_text() for path in (ROOT / ".github/workflows").glob("*.yml"))
        self.assertNotIn("ci_batch_policy", workflows)
        self.assertNotIn("run_scheduled_dry_run", workflows)
        self.assertEqual(JOBS["deploy"]["needs"], ["package"])
        self.assertEqual(JOBS["deploy"]["uses"], "./.github/workflows/deploy-stoxla-production.yml")
        self.assertEqual(DEPLOY_WORKFLOW["jobs"]["deploy"]["concurrency"]["group"],
                         "stoxla-production-deploy")

    def test_package_waits_for_each_applicable_canonical_check(self):
        needs = JOBS["package"]["needs"]
        self.assertEqual(set(needs), {"changes", "backend", "frontend", "vps-health", "ci-followup-watcher", "ai-runtime"})
        package = "\n".join(step.get("run", "") for step in JOBS["package"]["steps"])
        self.assertIn("ci_release_contract.py gate", package)
        self.assertIn("git rev-parse HEAD", package)
        change_detector = "\n".join(step.get("run", "") for step in JOBS["changes"]["steps"])
        self.assertIn('git diff --name-only "${{ github.event.before }}" HEAD', change_detector)

    def test_readiness_gate_is_additive_and_runs_on_explicit_pr_lifecycle_events(self):
        self.assertEqual(WORKFLOW["on"]["pull_request"]["types"],
                         ["opened", "reopened", "synchronize", "ready_for_review", "converted_to_draft"])
        self.assertEqual(JOBS["readiness"]["name"], "Candidate readiness")
        self.assertEqual(JOBS["readiness"]["if"], "always()")
        self.assertEqual(JOBS["readiness"]["steps"][0]["with"]["fetch-depth"], "2")
        self.assertEqual(JOBS["readiness"]["needs"],
                         ["changes", "backend", "frontend", "vps-health", "ci-followup-watcher", "ai-runtime", "package"])
        self.assertEqual(JOBS["readiness"]["permissions"], {"contents": "read", "pull-requests": "read"})
        command = "\n".join(step.get("run", "") for step in JOBS["readiness"]["steps"])
        self.assertIn("/pulls/$PR_NUMBER", command)
        self.assertIn("/branches/master", command)
        self.assertIn("LIVE_MASTER_SHA", command)
        self.assertIn("ci_release_contract.py readiness", command)
        self.assertIn('git rev-parse HEAD', command)
        self.assertIn('git show -s --format=%P HEAD', command)
        self.assertNotIn('pull_request.merge_commit_sha', str(JOBS["readiness"]))
        self.assertIn('needs.changes.result', str(JOBS["readiness"]))
        # Existing canonical check names and full PR conditions stay intact until owner-managed
        # required-check rollout proves compatibility of the new status gate.
        self.assertIn("github.event_name == 'pull_request'", JOBS["backend"]["if"])
        self.assertIn("github.event_name == 'pull_request'", JOBS["frontend"]["if"])

    def test_draft_deferral_skips_only_deferred_scope_jobs_and_keeps_gate_diagnostic(self):
        for job_id in ("backend", "frontend", "vps-health", "ci-followup-watcher"):
            condition = JOBS[job_id]["if"]
            self.assertIn("github.event.pull_request.draft == false", condition, job_id)
        self.assertIn("github.event_name != 'pull_request'", JOBS["vps-health"]["if"])
        self.assertIn("github.event_name != 'pull_request'", JOBS["ci-followup-watcher"]["if"])
        self.assertNotIn("if", JOBS["ai-runtime"])
        gate = (ROOT / "scripts/ci_release_contract.py").read_text()
        watcher = (ROOT / "ops/ci-followup-watcher/watcher.py").read_text()
        diagnostic = "draft pull requests cannot report readiness success"
        self.assertEqual(gate.count(diagnostic), 1)
        self.assertIn(diagnostic, watcher)
        self.assertIn("Candidate readiness", watcher)

    def test_ready_pr_and_master_still_require_applicable_canonical_checks(self):
        for job_id in ("backend", "frontend", "vps-health", "ci-followup-watcher"):
            condition = JOBS[job_id]["if"]
            self.assertIn("github.event.pull_request.draft == false", condition, job_id)
        gate = (ROOT / "scripts/ci_release_contract.py").read_text()
        self.assertIn('expected = "success" if applicable == "true" else "skipped"', gate)

    def test_watcher_tests_use_exact_path_scope_and_gate_packaging(self):
        watcher = JOBS["ci-followup-watcher"]
        self.assertIn("needs.changes.outputs.ci_watcher == 'true'", watcher["if"])
        self.assertIn("python -m unittest discover -s tests -v",
                      "\n".join(step.get("run", "") for step in watcher["steps"]))
        change_detector = "\n".join(step.get("run", "") for step in JOBS["changes"]["steps"])
        self.assertIn("ci_release_contract.py classify", change_detector)
        package_condition = JOBS["package"]["if"]
        self.assertIn("needs['ci-followup-watcher'].result == 'success'", package_condition)
        gate_env = next(step["env"] for step in JOBS["package"]["steps"]
                        if "ci_release_contract.py gate" in step.get("run", ""))
        self.assertEqual(gate_env["CI_WATCHER_APPLICABLE"], "${{ needs.changes.outputs.ci_watcher }}")
        self.assertEqual(gate_env["CI_WATCHER_RESULT"], "${{ needs['ci-followup-watcher'].result }}")

    def test_production_job_consumes_same_run_artifact(self):
        self.assertEqual(JOBS["deploy"]["needs"], ["package"])
        self.assertEqual(JOBS["deploy"]["uses"], "./.github/workflows/deploy-stoxla-production.yml")
        self.assertEqual(set(DEPLOY_WORKFLOW["on"]), {"workflow_call"})
        deploy = DEPLOY_WORKFLOW["jobs"]["deploy"]
        self.assertEqual(deploy["concurrency"]["group"], "stoxla-production-deploy")
        downloads = [step["with"]["name"] for step in deploy["steps"]
                     if step.get("uses", "").startswith("actions/download-artifact")]
        self.assertEqual(downloads, ["stoxla-release-${{ github.sha }}"])

    def test_current_master_sha_is_checked_fail_closed_before_activation(self):
        deploy = DEPLOY_WORKFLOW["jobs"]["deploy"]
        activation_step = next(step for step in deploy["steps"] if step.get("name") == "Upload and activate release")
        script = activation_step["run"]
        lookup = script.index("https://api.github.com/repos/${GITHUB_REPOSITORY}/branches/master")
        compare = script.index('if master_sha != candidate_sha:')
        activate = script.rindex("stoxla-deploy-release.sh")
        self.assertLess(lookup, compare)
        self.assertLess(compare, activate)
        self.assertIn('Authorization: Bearer ${GITHUB_TOKEN}', script)
        self.assertIn('master_sha != candidate_sha', script)
        self.assertIn("raise SystemExit(f\"Production activation blocked:", script)
        self.assertIn("curl --fail --silent --show-error", script)
        self.assertIn("set -euo pipefail", script)
        self.assertEqual(activation_step["env"]["GITHUB_TOKEN"], "${{ github.token }}")
        self.assertEqual(deploy["concurrency"]["group"], "stoxla-production-deploy")

    def test_same_run_artifact_and_exact_sha_post_deploy_contract_remain(self):
        deploy = DEPLOY_WORKFLOW["jobs"]["deploy"]
        activation = next(step for step in deploy["steps"] if step.get("name") == "Upload and activate release")
        post_deploy = next(step for step in deploy["steps"] if step.get("name") == "Post-deploy health check")
        download = next(step for step in deploy["steps"] if step.get("uses", "").startswith("actions/download-artifact"))
        upload = next(step for step in JOBS["package"]["steps"]
                      if step.get("uses", "").startswith("actions/upload-artifact"))
        self.assertEqual(upload["with"]["name"], "stoxla-release-${{ github.sha }}")
        self.assertEqual(download["with"]["name"], "stoxla-release-${{ github.sha }}")
        self.assertIn('STOXLA_EXPECTED_COMMIT=\'${RELEASE_SHA}\'', activation["run"])
        self.assertEqual(post_deploy["env"]["EXPECTED_SHA"], "${{ github.sha }}")
        self.assertIn("actual != sys.argv[2]", post_deploy["run"])

    def test_no_separate_master_deployment_workflow_or_duplicate_verifiers(self):
        self.assertNotIn("push", DEPLOY_WORKFLOW["on"])
        self.assertNotIn("workflow_dispatch", DEPLOY_WORKFLOW["on"])
        self.assertIn("github.event_name == 'push'", DEPLOY_WORKFLOW["jobs"]["deploy"]["if"])
        backend_calls = sum("verify-ci.sh --backend" in step.get("run", "")
                            for step in JOBS["backend"]["steps"])
        frontend_calls = sum("verify-ci.sh --frontend" in step.get("run", "")
                             for step in JOBS["frontend"]["steps"])
        self.assertEqual((backend_calls, frontend_calls), (1, 1))


if __name__ == "__main__":
    unittest.main()
