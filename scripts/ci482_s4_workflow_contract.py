"""Inert S4 workflow proposal; coordinator lifecycle remains owned by #5."""

from __future__ import annotations

from dataclasses import dataclass
import re

from ci_batch_policy import CandidateSelection, RepairLaneAdmission, admit_repair_lane


@dataclass(frozen=True)
class WorkflowLane:
    name: str
    aggregate_context: str
    required_jobs: tuple[str, ...]
    intent: str = "test-only"


# Proposed stable check-run names. These are not branch-protection contexts until
# separately reviewed and adopted; no active workflow consumes this module.
FAST_PR = WorkflowLane(
    name="fast-pr",
    aggregate_context="StoX Fast PR / aggregate",
    required_jobs=("candidate-compatibility", "static-contracts", "focused-tests"),
)
FULL_BATCH = WorkflowLane(
    name="full-batch",
    aggregate_context="StoX Full Batch / aggregate",
    required_jobs=("candidate-compatibility", "canonical-backend", "canonical-frontend",
                   "release-contracts", "artifact-integrity"),
)
PROPOSED_LANES = (FAST_PR, FULL_BATCH)
PROPOSED_REQUIRED_CONTEXTS = tuple(lane.aggregate_context for lane in PROPOSED_LANES)
REQUIRED_LANE_JOBS = {
    "fast-pr": ("candidate-compatibility", "static-contracts", "focused-tests"),
    "full-batch": ("candidate-compatibility", "canonical-backend", "canonical-frontend",
                   "release-contracts", "artifact-integrity"),
}

# Full-batch verification never implies a production action. A separately invoked,
# exact-SHA deploy workflow would need independent review and existing release gates.
DEFAULT_INTENT = "test-only"
EXPLICIT_DEPLOY_INTENT = "explicit-deploy"
BATCH_DEPLOY_ENABLED = False


def validate_proposal() -> None:
    """Fail closed if this inert graph loses stable names or test-only boundaries."""
    if len(PROPOSED_LANES) != 2 or len({lane.name for lane in PROPOSED_LANES}) != 2:
        raise ValueError("proposal must define exactly two distinct workflow lanes")
    for lane in PROPOSED_LANES:
        if (not lane.aggregate_context.strip() or lane.intent != DEFAULT_INTENT
                or not lane.required_jobs or len(set(lane.required_jobs)) != len(lane.required_jobs)
                or any(not job.strip() for job in lane.required_jobs)):
            raise ValueError("workflow lane must have a stable aggregate and unique test-only dependencies")
        if REQUIRED_LANE_JOBS.get(lane.name) != lane.required_jobs:
            raise ValueError(f"workflow lane {lane.name!r} is missing or has changed a required gate dependency")
    if BATCH_DEPLOY_ENABLED:
        raise ValueError("batch verification cannot enable deployment")


def validate_candidate_compatibility(selection: CandidateSelection, *, checkout_sha: str,
                                     base_sha: str, policy_sha256: str,
                                     workflow_sha256: str, config_sha256: str,
                                     dependency_sha256: str) -> None:
    """Validate proposed adapter inputs against the already-frozen S3 identity."""
    if not isinstance(selection, CandidateSelection):
        raise ValueError("compatibility requires a frozen S3 candidate selection")
    if (not isinstance(checkout_sha, str) or not re.fullmatch(r"[0-9a-fA-F]{40}", checkout_sha)
            or checkout_sha.lower() != selection.candidate_sha
            or not isinstance(base_sha, str) or not re.fullmatch(r"[0-9a-fA-F]{40}", base_sha)
            or base_sha.lower() != selection.previous_verified_sha):
        raise ValueError("checkout or base does not match the pinned candidate selection")
    supplied = (policy_sha256, workflow_sha256, config_sha256, dependency_sha256)
    expected = (selection.policy_sha256, selection.workflow_sha256,
                selection.config_sha256, selection.dependency_sha256)
    if any(not isinstance(value, str) or not re.fullmatch(r"[0-9a-fA-F]{64}", value)
           for value in supplied) or tuple(value.lower() for value in supplied) != expected:
        raise ValueError("policy, workflow, config, or dependency compatibility digest drift")


def project_repair_admission(*, authoritative_repair_pending: int,
                             requested: int,
                             repair_capacity: int) -> RepairLaneAdmission:
    """Use the existing S6 quantity projection; this function owns no repair state."""
    return admit_repair_lane(authoritative_repair_pending=authoritative_repair_pending,
                             requested=requested, repair_capacity=repair_capacity)
