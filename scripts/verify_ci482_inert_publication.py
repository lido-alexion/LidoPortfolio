"""Verify the portable #482 inert package over its pinned master archive."""
from __future__ import annotations

from io import BytesIO
from pathlib import Path, PurePosixPath
import json
import os
import shutil
import subprocess
import sys
import tarfile
import tempfile


ROOT = Path(__file__).resolve().parents[1]
MANIFEST = ROOT / "docs/current/ci-release-train/S3-S8-INERT-PUBLICATION-MANIFEST-v2.json"
BASE = "8be4839a9bda5e9c56ee12fa240c7c7a512e4f8c"
TESTS = (
    "test_ci482_inert_publication.py",
    "test_ci_batch_policy.py",
    "test_ci482_s4_workflow_contract.py",
    "test_ci482_s7_s5_preflight.py",
    "test_ci482_artifact_reconcile.py",
    "test_ci482_receipt_acceptance.py",
    "test_ci_batch_metrics.py",
)


def _validate_manifest(value: dict, *, check_files: bool = True) -> dict:
    if value.get("schema_version") != 2:
        raise ValueError("manifest schema version must be 2")
    base = value.get("accepted_base", {})
    if base.get("commit") != BASE or base.get("resolution") != "local_git_object_only":
        raise ValueError("manifest must pin the supplied exact master object")
    source = value.get("frozen_s1_s2_source", {})
    if (source.get("path") != "docs/current/ci-release-train/S1-S2-PUBLICATION-MANIFEST.json"
            or source.get("sha256") != "236bf57a70f464c76402526f8c07edbfe38c4172f092893a6a68434dff7285f1"
            or source.get("base_commit") != "06c29ecbd837f0d4d4ad853c319bb26ed0ecf6ad"
            or source.get("candidate_commit") != "78f194b555000ed7f70f1afda3d157c58a24145c"
            or source.get("classification") != "frozen_local_review_manifest_source_reference_not_publication_evidence"):
        raise ValueError("frozen S1/S2 source provenance must match the verified immutable reference")
    expected_context = (
        "https://github.com/lido-alexion/LidoPortfolio/commit/"
        "78f194b555000ed7f70f1afda3d157c58a24145c"
    )
    if (source.get("public_candidate_context") != expected_context
            or source.get("public_source_file_available") is not False):
        raise ValueError("frozen S1/S2 source must distinguish its digest from public commit context")
    boundary = value.get("publication_boundary", {})
    publish = boundary.get("proposed_publish_paths")
    candidate = boundary.get("candidate_only_paths")
    overlay = value.get("overlay_paths")
    if not all(isinstance(group, list) for group in (publish, candidate, overlay)):
        raise ValueError("publication, candidate-only, and overlay path lists are required")
    for group in (publish, candidate, overlay):
        if any(not isinstance(path, str) for path in group) or len(group) != len(set(group)):
            raise ValueError("manifest path lists must contain unique strings")
        for item in group:
            path = PurePosixPath(item)
            if path.is_absolute() or ".." in path.parts or "\\" in item:
                raise ValueError(f"unsafe manifest path: {item!r}")
    if set(publish) != set(overlay):
        raise ValueError("overlay must contain exactly the proposed publish paths")
    if set(publish).intersection(candidate):
        raise ValueError("candidate-only paths cannot also be proposed for publication")
    if ".github/workflows/ci.yml" in overlay or any(path.startswith(".github/") for path in overlay):
        raise ValueError("workflow paths are excluded from this inert package")
    unchanged = value.get("unchanged_references", {})
    if unchanged.get("s1_s2_manifest") != "docs/current/ci-release-train/S1-S2-PUBLICATION-MANIFEST.json":
        raise ValueError("frozen S1/S2 manifest reference must remain explicit")
    comments = unchanged.get("acceptance_issue_comments")
    expected_comments = [
        {"comment_id": "7400053289", "type": "issue_comment",
         "url": "https://github.com/lido-alexion/LidoPortfolio/issues/482#issuecomment-7400053289"},
        {"comment_id": "7402339666", "type": "issue_comment",
         "url": "https://github.com/lido-alexion/LidoPortfolio/issues/482#issuecomment-7402339666"},
    ]
    expected_run = {
        "run_id": "47258859853",
        "type": "github_actions_run",
        "url": "https://github.com/lido-alexion/LidoPortfolio/actions/runs/47258859853",
        "independently_retrieved_by_worker": False,
    }
    if (unchanged.get("pr492_head") != "https://github.com/lido-alexion/LidoPortfolio/commit/f90912fa671522f9ea5694651fef8b531203fc1d"
            or unchanged.get("pr492_merge") != "https://github.com/lido-alexion/LidoPortfolio/commit/38a3d3c0f159b19ac8b6bfc98f49e4e2fe13b32a"
            or comments != expected_comments
            or unchanged.get("acceptance_reported_master_run") != expected_run):
        raise ValueError("PR492, issue-comment, and reported Actions-run references must remain correctly typed")
    verification = value.get("clean_archive_verification", {})
    expected_tests = [f"python3 scripts/{name}" for name in TESTS]
    if verification.get("tests") != expected_tests:
        raise ValueError("manifest test list must match the tests executed by this verifier")
    if check_files:
        for item in overlay:
            if not (ROOT / item).is_file():
                raise ValueError(f"proposed publish path is missing: {item}")
    return value


def _extract_archive(archive: bytes, target: Path) -> None:
    with tarfile.open(fileobj=BytesIO(archive), mode="r:") as bundle:
        for member in bundle:
            relative = PurePosixPath(member.name)
            if relative.is_absolute() or ".." in relative.parts:
                raise ValueError(f"unsafe path in local Git archive: {member.name}")
            destination = target.joinpath(*relative.parts)
            if member.isdir():
                destination.mkdir(parents=True, exist_ok=True)
            elif member.isfile():
                source = bundle.extractfile(member)
                if source is None:
                    raise ValueError(f"could not read archived file: {member.name}")
                destination.parent.mkdir(parents=True, exist_ok=True)
                destination.write_bytes(source.read())
            else:
                raise ValueError(f"unsupported archive entry: {member.name}")


def verify() -> int:
    manifest = _validate_manifest(json.loads(MANIFEST.read_text(encoding="utf-8")))
    archive = subprocess.run(
        ["git", "archive", "--format=tar", BASE], cwd=ROOT,
        stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False,
    )
    if archive.returncode:
        sys.stderr.write(archive.stderr.decode("utf-8", errors="replace"))
        raise RuntimeError(f"exact master object {BASE} is unavailable locally")
    with tempfile.TemporaryDirectory(prefix="ci482-inert-publication-", dir=ROOT) as temporary:
        stage = Path(temporary)
        _extract_archive(archive.stdout, stage)
        for item in manifest["overlay_paths"]:
            destination = stage / item
            destination.parent.mkdir(parents=True, exist_ok=True)
            shutil.copyfile(ROOT / item, destination)
        environment = os.environ.copy()
        environment["PYTHONPATH"] = str(stage / "scripts")
        for test_name in TESTS:
            command = [sys.executable, "scripts/" + test_name]
            print("$", " ".join(command), flush=True)
            result = subprocess.run(command, cwd=stage, env=environment, check=False)
            if result.returncode:
                return result.returncode
    print(f"verified exact overlay over master {BASE}", flush=True)
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(verify())
    except (OSError, ValueError, RuntimeError, json.JSONDecodeError) as error:
        print(f"inert publication verification failed: {error}", file=sys.stderr)
        raise SystemExit(1)
