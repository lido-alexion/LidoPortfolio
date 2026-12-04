from __future__ import annotations

import copy
import json
import re
import subprocess
import sys
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scripts"))

import verify_ci482_inert_publication as publication  # noqa: E402


def manifest():
    return json.loads(publication.MANIFEST.read_text(encoding="utf-8"))


class InertPublicationManifestTests(unittest.TestCase):
    def test_exact_publish_overlay_is_complete_and_present(self):
        item = manifest()
        boundary = item["publication_boundary"]
        self.assertEqual(boundary["proposed_publish_paths"], item["overlay_paths"])
        self.assertEqual(len(item["overlay_paths"]), len(set(item["overlay_paths"])))
        for path in item["overlay_paths"]:
            self.assertTrue((ROOT / path).is_file(), path)
        self.assertEqual([], item["dependency_manifest"]["external_services"])

    def test_unsupported_adapter_and_supervisor_evidence_remain_candidate_only(self):
        item = manifest()
        boundary = item["publication_boundary"]
        for path in (
            "scripts/ci482_coordinator_integration.py",
            "scripts/test_ci482_coordinator_integration.py",
            "scripts/fixtures/ci482-coordinator/history-cases.json",
            "docs/current/ci-release-train/S7-S8-PR492-LOG-BASELINE-v1.json",
            "docs/current/ci-release-train/S7-S8-BASELINE-EVIDENCE-v1.json",
        ):
            self.assertIn(path, boundary["candidate_only_paths"])
            self.assertNotIn(path, item["overlay_paths"])

    def test_rejects_overlay_drift_unsafe_paths_and_workflow_changes(self):
        item = manifest()
        item["overlay_paths"].append("scripts/not-proposed.py")
        with self.assertRaisesRegex(ValueError, "exactly"):
            publication._validate_manifest(item, check_files=False)
        item = manifest()
        item["overlay_paths"][0] = "../outside"
        item["publication_boundary"]["proposed_publish_paths"][0] = "../outside"
        with self.assertRaisesRegex(ValueError, "unsafe"):
            publication._validate_manifest(item, check_files=False)
        item = manifest()
        item["overlay_paths"].append(".github/workflows/ci.yml")
        item["publication_boundary"]["proposed_publish_paths"].append(".github/workflows/ci.yml")
        with self.assertRaisesRegex(ValueError, "workflow"):
            publication._validate_manifest(item, check_files=False)

    def test_resolves_frozen_s1_s2_reference_without_copying_local_review_manifest(self):
        item = manifest()
        s1_s2_manifest = item["unchanged_references"]["s1_s2_manifest"]
        self.assertNotIn(s1_s2_manifest, item["overlay_paths"])
        self.assertFalse((ROOT / s1_s2_manifest).exists())
        source = item["frozen_s1_s2_source"]
        self.assertEqual(source["path"], s1_s2_manifest)
        self.assertEqual(source["sha256"],
                         "236bf57a70f464c76402526f8c07edbfe38c4172f092893a6a68434dff7285f1")
        self.assertEqual(source["base_commit"], "06c29ecbd837f0d4d4ad853c319bb26ed0ecf6ad")
        self.assertEqual(source["candidate_commit"], "78f194b555000ed7f70f1afda3d157c58a24145c")
        self.assertEqual(source["classification"],
                         "frozen_local_review_manifest_source_reference_not_publication_evidence")
        self.assertEqual(source["public_candidate_context"].rsplit("/", 1)[-1],
                         "78f194b555000ed7f70f1afda3d157c58a24145c")
        self.assertIs(source["public_source_file_available"], False)
        references = item["unchanged_references"]
        self.assertEqual(references["acceptance_issue_comments"], [
            {"comment_id": "7400053289", "type": "issue_comment",
             "url": "https://github.com/lido-alexion/LidoPortfolio/issues/482#issuecomment-7400053289"},
            {"comment_id": "7402339666", "type": "issue_comment",
             "url": "https://github.com/lido-alexion/LidoPortfolio/issues/482#issuecomment-7402339666"},
        ])
        self.assertEqual(references["acceptance_reported_master_run"], {
            "run_id": "47258859853", "type": "github_actions_run",
            "url": "https://github.com/lido-alexion/LidoPortfolio/actions/runs/47258859853",
            "independently_retrieved_by_worker": False,
        })
        self.assertEqual(item["unchanged_references"]["pr492_head"].rsplit("/", 1)[-1],
                         "f90912fa671522f9ea5694651fef8b531203fc1d")
        self.assertEqual(item["unchanged_references"]["pr492_merge"].rsplit("/", 1)[-1],
                         "38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a")
        shared = item["overlay_paths"][0]
        item["publication_boundary"]["candidate_only_paths"].append(shared)
        with self.assertRaisesRegex(ValueError, "cannot also"):
            publication._validate_manifest(item, check_files=False)
        item = manifest()
        item["unchanged_references"]["s1_s2_manifest"] = "changed"
        with self.assertRaisesRegex(ValueError, "S1/S2"):
            publication._validate_manifest(item, check_files=False)

    def test_canonical_hosted_workflow_does_not_run_the_package_python_tests(self):
        base = publication.BASE
        historical = subprocess.run(
            ["git", "show", f"{base}:.github/workflows/ci.yml"], cwd=ROOT,
            text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
        )
        in_git_worktree = subprocess.run(
            ["git", "rev-parse", "--is-inside-work-tree"], cwd=ROOT,
            text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
        ).returncode == 0
        if in_git_worktree:
            self.assertEqual(
                historical.returncode, 0,
                f"pinned workflow baseline {base} is unavailable in this checkout",
            )
        workflow = (historical.stdout if historical.returncode == 0 else
                    (ROOT / ".github/workflows/ci.yml").read_text(encoding="utf-8"))
        package_tests = (
            "test_ci482_inert_publication.py", "test_ci_batch_policy.py",
            "test_ci482_s4_workflow_contract.py", "test_ci482_s7_s5_preflight.py",
            "test_ci482_artifact_reconcile.py", "test_ci482_receipt_acceptance.py",
            "test_ci_batch_metrics.py",
        )
        for test_name in package_tests:
            self.assertNotIn(test_name, workflow)
        self.assertNotIn("ci482_hosted_python_coverage.py", workflow)
        self.assertIn("verify-ci.sh --backend", workflow)
        self.assertIn("verify-ci.sh --frontend", workflow)
        self.assertIn("unittest discover -s ops/vps-health/tests", workflow)
        self.assertIn("unittest discover -s tests", workflow)
        self.assertIn("unittest discover -s ops/issue-reporting/tests", workflow)
        self.assertNotIn("unittest discover -s scripts", workflow)

    def test_manifest_test_claims_match_the_clean_archive_verifier(self):
        item = manifest()
        item["clean_archive_verification"]["tests"].pop()
        with self.assertRaisesRegex(ValueError, "test list"):
            publication._validate_manifest(item, check_files=False)

    def test_publish_paths_have_no_private_host_paths_or_fixture_api_dependency(self):
        item = manifest()
        forbidden = ("/" + "home" + "/", "CI482_QA_" + "FIXTURE_ROOT",
                     "record_" + "verification_snapshot")
        for path in item["overlay_paths"]:
            content = (ROOT / path).read_text(encoding="utf-8")
            for marker in forbidden:
                self.assertNotIn(marker, content, f"{marker} in {path}")
        dependencies = item["dependency_manifest"]
        self.assertFalse(dependencies["private_host_paths"])
        self.assertNotIn("scripts/ci482_coordinator_integration.py", item["overlay_paths"])

    def test_local_markdown_links_resolve_in_the_clean_archive(self):
        item = manifest()
        for relative in item["overlay_paths"]:
            source = ROOT / relative
            if source.suffix != ".md":
                continue
            for target in re.findall(r"\]\(([^)]+)\)", source.read_text(encoding="utf-8")):
                if target.startswith(("https://", "http://", "#")):
                    continue
                destination = (source.parent / target.split("#", 1)[0]).resolve()
                with self.subTest(source=relative, target=target):
                    self.assertTrue(destination.is_file(), f"unresolved local documentation link: {target}")


if __name__ == "__main__":
    unittest.main()
