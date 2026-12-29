"""Pure batch-trigger policy seam; durable selection belongs to the adopted coordinator."""

from __future__ import annotations

from dataclasses import dataclass
from datetime import datetime
import hashlib
import json
import re
from zoneinfo import ZoneInfo


TIMEZONE = ZoneInfo("Asia/Kolkata")
INITIAL_MERGE_THRESHOLD = 3
MIN_MERGE_THRESHOLD = 3
MAX_MERGE_THRESHOLD = 5
# No backlog cap is selected here. Operational sizing belongs to the adopted
# coordinator and requires measured capacity plus owner approval.


@dataclass(frozen=True)
class TriggerDecision:
    due: bool
    reason: str | None


@dataclass(frozen=True)
class BacklogAdmission:
    """Quantity-only projection over coordinator-owned pending state."""

    admitted: int
    deferred: int
    projected_pending: int


@dataclass(frozen=True)
class RepairLaneAdmission:
    """Quantity-only admission against a separately owned evidence-repair lane."""

    admitted: int
    deferred: int
    projected_repair_pending: int


@dataclass(frozen=True)
class FailedBatchDecision:
    action: str
    unique_root_cause_keys: tuple[str, ...]
    repair_required: bool


@dataclass(frozen=True)
class HistoryCommit:
    """One ordered commit with explicit adapter-reported source classification."""

    sha: str
    pull_request_numbers: tuple[int, ...] = ()
    provenance: str = "unknown"


@dataclass(frozen=True)
class AuthoritativeHistorySnapshot:
    """Read-only adapter snapshot; validation does not establish its provenance."""

    baseline_sha: str
    head_sha: str
    commits: tuple[HistoryCommit, ...]
    known_pull_request_numbers: tuple[int, ...]
    complete: bool
    rewritten: bool = False
    ambiguous_commit_shas: tuple[str, ...] = ()


@dataclass(frozen=True)
class FailureObservation:
    """Original failure evidence supplied by a diagnostic/coordinator adapter."""

    candidate_key: str
    run_id: str
    run_attempt: int
    root_cause_key: str
    evidence_reference: str


@dataclass(frozen=True)
class FailureRoute:
    candidate_key: str
    run_id: str
    run_attempt: int
    action: str
    next_attempt: int | None
    unique_root_cause_keys: tuple[str, ...]
    original_evidence_references: tuple[str, ...]


@dataclass(frozen=True)
class AggregateSuiteResult:
    """One suite result (including success or absence) bound to one generation/attempt."""

    candidate_key: str
    run_id: str
    run_attempt: int
    generation_id: str
    owner_id: str
    policy_sha256: str
    environment_sha256: str
    suite: str
    outcome: str
    failure_class: str | None
    root_cause_key: str | None
    evidence_reference: str


@dataclass(frozen=True)
class AggregateFailureRoute:
    """Routing projection retaining every supplied suite result from every attempt."""

    candidate_key: str
    run_id: str
    run_attempt: int
    generation_id: str
    owner_id: str
    policy_sha256: str
    environment_sha256: str
    action: str
    next_attempt: int | None
    unique_root_cause_keys: tuple[str, ...]
    original_observations: tuple[AggregateSuiteResult, ...]
    missing_suite_results: tuple[tuple[int, str], ...]


@dataclass(frozen=True)
class CandidateSelection:
    """Frozen selection evidence; artifact creation and verification happen later."""

    candidate_sha: str
    previous_verified_sha: str
    ordered_commits: tuple[str, ...]
    pull_request_numbers: tuple[int, ...]
    policy_sha256: str
    workflow_sha256: str
    config_sha256: str
    dependency_sha256: str

    def __post_init__(self) -> None:
        if not _is_sha(self.candidate_sha) or not _is_sha(self.previous_verified_sha):
            raise ValueError("candidate and previous verified baseline must be full commit SHAs")
        commits = self.ordered_commits
        if (not isinstance(commits, tuple) or not commits
                or any(not _is_sha(value) for value in commits)
                or len({value.lower() for value in commits}) != len(commits)):
            raise ValueError("ordered_commits must be an immutable tuple of unique full commit SHAs")
        if commits[-1].lower() != self.candidate_sha.lower():
            raise ValueError("candidate SHA must be the final ordered commit")
        if any(value.lower() == self.previous_verified_sha.lower() for value in commits):
            raise ValueError("ordered_commits must exclude the previous verified baseline")
        prs = self.pull_request_numbers
        if (not isinstance(prs, tuple)
                or any(type(value) is not int or value <= 0 for value in prs)
                or len(set(prs)) != len(prs)):
            raise ValueError("pull_request_numbers must be an immutable ordered tuple of unique positive integers")
        for name in ("candidate_sha", "previous_verified_sha"):
            object.__setattr__(self, name, getattr(self, name).lower())
        object.__setattr__(self, "ordered_commits", tuple(value.lower() for value in commits))
        digests = (self.policy_sha256, self.workflow_sha256, self.config_sha256,
                   self.dependency_sha256)
        if any(not isinstance(value, str) or not re.fullmatch(r"[0-9a-fA-F]{64}", value)
               for value in digests):
            raise ValueError("selection evidence digests must be full SHA-256 values")
        for name in ("policy_sha256", "workflow_sha256", "config_sha256", "dependency_sha256"):
            object.__setattr__(self, name, getattr(self, name).lower())

    @property
    def key(self) -> str:
        payload = {
            "candidate_sha": self.candidate_sha,
            "previous_verified_sha": self.previous_verified_sha,
            "ordered_commits": self.ordered_commits,
            "pull_request_numbers": self.pull_request_numbers,
            "policy_sha256": self.policy_sha256,
            "workflow_sha256": self.workflow_sha256,
            "config_sha256": self.config_sha256,
            "dependency_sha256": self.dependency_sha256,
        }
        encoded = json.dumps(payload, sort_keys=True, separators=(",", ":")).encode()
        return hashlib.sha256(encoded).hexdigest()


@dataclass(frozen=True)
class ArtifactBinding:
    selection_key: str
    artifact_sha256: str

    def __post_init__(self) -> None:
        if not _is_digest(self.selection_key) or not _is_digest(self.artifact_sha256):
            raise ValueError("artifact binding requires selection and artifact SHA-256 values")


@dataclass(frozen=True)
class FinalProviderSuccess:
    """Final provider success tied to the exact candidate and uploaded artifact."""

    run_id: str
    run_attempt: str
    commit_sha: str
    artifact_sha256: str
    conclusion: str

    def __post_init__(self) -> None:
        if (not isinstance(self.run_id, str) or re.fullmatch(r"[1-9][0-9]*", self.run_id) is None
                or not isinstance(self.run_attempt, str)
                or re.fullmatch(r"[1-9][0-9]*", self.run_attempt) is None):
            raise ValueError("final provider success requires exact positive run and attempt identity")
        if not _is_sha(self.commit_sha) or not _is_digest(self.artifact_sha256):
            raise ValueError("final provider success requires candidate SHA and artifact digest")
        if self.conclusion != "success":
            raise ValueError("final provider conclusion must be success")
        object.__setattr__(self, "commit_sha", self.commit_sha.lower())
        object.__setattr__(self, "artifact_sha256", self.artifact_sha256.lower())


@dataclass(frozen=True)
class ProviderVerificationAttempt:
    """One coordinator/provider observation for an exact candidate artifact attempt."""

    selection_key: str
    run_id: str
    run_attempt: int
    commit_sha: str
    artifact_sha256: str
    conclusion: str
    failure_class: str | None
    evidence_reference: str
    generation_id: str
    owner_id: str
    policy_sha256: str
    environment_sha256: str


@dataclass(frozen=True)
class VerificationAttemptRoute:
    """Non-persistent disposition for provider verification evidence."""

    action: str
    next_attempt: int | None
    may_advance_verified_checkpoint: bool
    evidence_reference: str


@dataclass(frozen=True)
class VerificationEvidence:
    selection: CandidateSelection
    artifact: ArtifactBinding
    ancestry_commits: tuple[str, ...]
    ancestry_attested: bool
    final_provider_success: FinalProviderSuccess

    def __post_init__(self) -> None:
        if (not isinstance(self.selection, CandidateSelection) or not isinstance(self.artifact, ArtifactBinding)
                or not isinstance(self.final_provider_success, FinalProviderSuccess)):
            raise ValueError("verification requires frozen selection, artifact binding, and final provider success")
        if self.artifact.selection_key != self.selection.key:
            raise ValueError("artifact binding belongs to a different selection")
        if (self.final_provider_success.commit_sha != self.selection.candidate_sha
                or self.final_provider_success.artifact_sha256 != self.artifact.artifact_sha256):
            raise ValueError("final provider success does not bind the exact candidate artifact")
        if type(self.ancestry_attested) is not bool or not self.ancestry_attested:
            raise ValueError("verification requires an affirmative coordinator ancestry attestation")
        if (not isinstance(self.ancestry_commits, tuple)
                or tuple(value.lower() for value in self.ancestry_commits) != self.selection.ordered_commits):
            raise ValueError("ancestry evidence must exactly match the ordered commits after the baseline")


@dataclass(frozen=True)
class AcceptedAncestryEvidence:
    """Adapter supplied proof that a verified candidate advances accepted history."""

    accepted_head_sha: str
    candidate_sha: str
    ordered_commits: tuple[str, ...]
    ancestry_attested: bool

    def __post_init__(self) -> None:
        if not _is_sha(self.accepted_head_sha) or not _is_sha(self.candidate_sha):
            raise ValueError("accepted ancestry requires full accepted and candidate commit SHAs")
        if type(self.ancestry_attested) is not bool or not self.ancestry_attested:
            raise ValueError("accepted ancestry requires an affirmative adapter attestation")
        commits = self.ordered_commits
        if (not isinstance(commits, tuple) or not commits
                or any(not _is_sha(value) for value in commits)
                or len({value.lower() for value in commits}) != len(commits)
                or commits[-1].lower() != self.candidate_sha.lower()
                or any(value.lower() == self.accepted_head_sha.lower() for value in commits)):
            raise ValueError("accepted ancestry must be the ordered commits after the accepted baseline")
        object.__setattr__(self, "accepted_head_sha", self.accepted_head_sha.lower())
        object.__setattr__(self, "candidate_sha", self.candidate_sha.lower())
        object.__setattr__(self, "ordered_commits", tuple(value.lower() for value in commits))


@dataclass(frozen=True)
class CheckpointProjection:
    """Fixture-only compare-and-set projection of verified and accepted evidence."""

    verified_candidate_key: str | None = None
    accepted_candidate_key: str | None = None
    verified_head_sha: str | None = None
    accepted_head_sha: str | None = None

    def __post_init__(self) -> None:
        if any(value is not None and not _is_digest(value)
               for value in (self.verified_candidate_key, self.accepted_candidate_key)):
            raise ValueError("checkpoint candidate keys must be SHA-256 values")
        if any(value is not None and not _is_sha(value)
               for value in (self.verified_head_sha, self.accepted_head_sha)):
            raise ValueError("checkpoint heads must be full commit SHAs")


def candidate_identity(*, candidate_sha: str, previous_verified_sha: str,
                       ordered_commits: tuple[str, ...],
                       pull_request_numbers: tuple[int, ...],
                       policy_sha256: str, workflow_sha256: str, config_sha256: str,
                       dependency_sha256: str) -> CandidateSelection:
    """Freeze authoritative candidate selection before artifact generation/verification."""
    return CandidateSelection(candidate_sha, previous_verified_sha, ordered_commits,
                              pull_request_numbers, policy_sha256, workflow_sha256,
                              config_sha256, dependency_sha256)


def converge_receipt(identity: CandidateSelection, trigger: str) -> str:
    """Map manual/daily/threshold due causes onto the same immutable candidate key."""
    if not isinstance(identity, CandidateSelection) or not isinstance(trigger, str) or trigger not in {
            "manual", "daily-cutoff", "merge-threshold"}:
        raise ValueError("identity or trigger is unsupported")
    return identity.key


def account_authoritative_history(snapshot: AuthoritativeHistorySnapshot, *,
                                  expected_baseline_sha: str) -> tuple[tuple[str, ...], tuple[int, ...]]:
    """Validate an adapter snapshot and return ordered commits plus first-seen real PRs.

    The caller must obtain this immutable snapshot from the adopted history owner.
    This function rejects incomplete, rewritten, unknown, duplicate, and ambiguous
    evidence; it never guesses a PR number or reconstructs missing history.
    """
    if not isinstance(snapshot, AuthoritativeHistorySnapshot):
        raise ValueError("authoritative history snapshot is required")
    if type(snapshot.complete) is not bool or not snapshot.complete:
        raise ValueError("history evidence is incomplete")
    if type(snapshot.rewritten) is not bool or snapshot.rewritten:
        raise ValueError("history was rewritten or rewrite status is invalid")
    if not _is_sha(expected_baseline_sha) or not _is_sha(snapshot.baseline_sha):
        raise ValueError("history baseline must be a full commit SHA")
    if snapshot.baseline_sha.lower() != expected_baseline_sha.lower():
        raise ValueError("history baseline does not match the expected accepted head")
    if not _is_sha(snapshot.head_sha):
        raise ValueError("history head must be a full commit SHA")
    if (not isinstance(snapshot.commits, tuple) or not snapshot.commits
            or any(not isinstance(item, HistoryCommit) for item in snapshot.commits)):
        raise ValueError("ordered history commits are missing or mutable")
    if (not isinstance(snapshot.known_pull_request_numbers, tuple)
            or any(type(number) is not int or number <= 0
                   for number in snapshot.known_pull_request_numbers)
            or len(set(snapshot.known_pull_request_numbers)) != len(snapshot.known_pull_request_numbers)):
        raise ValueError("known pull request inventory is invalid or ambiguous")
    if not isinstance(snapshot.ambiguous_commit_shas, tuple):
        raise ValueError("ambiguous commit inventory must be immutable")
    if snapshot.ambiguous_commit_shas:
        raise ValueError("history contains ambiguous commit evidence")

    commit_shas: list[str] = []
    pull_requests: list[int] = []
    known_prs = set(snapshot.known_pull_request_numbers)
    for item in snapshot.commits:
        if not _is_sha(item.sha):
            raise ValueError("history contains an unknown or malformed commit SHA")
        sha = item.sha.lower()
        if sha == snapshot.baseline_sha.lower() or sha in commit_shas:
            raise ValueError("history contains duplicate or baseline commit evidence")
        if not isinstance(item.pull_request_numbers, tuple):
            raise ValueError("commit pull request associations must be immutable")
        prs = item.pull_request_numbers
        if any(type(number) is not int or number <= 0 for number in prs):
            raise ValueError("history contains an unknown pull request identifier")
        if not isinstance(item.provenance, str) or item.provenance not in {
                "pull-request", "direct", "revert"}:
            raise ValueError("history commit provenance is unknown")
        if item.provenance == "revert":
            raise ValueError("history contains a revert commit")
        if len(set(prs)) != len(prs) or len(prs) > 1:
            raise ValueError("history contains ambiguous commit-to-PR accounting")
        if ((item.provenance == "direct" and prs)
                or (item.provenance == "pull-request" and len(prs) != 1)):
            raise ValueError("history commit provenance conflicts with PR association")
        if any(number not in known_prs for number in prs):
            raise ValueError("history references a pull request absent from authoritative inventory")
        commit_shas.append(sha)
        for number in prs:
            if number not in pull_requests:
                pull_requests.append(number)
    provenance = {item.provenance for item in snapshot.commits}
    if len(provenance) > 1:
        raise ValueError("history mixes direct and pull-request commits")
    if commit_shas[-1] != snapshot.head_sha.lower():
        raise ValueError("history head does not match the final ordered commit")
    if set(pull_requests) != known_prs:
        raise ValueError("authoritative PR inventory does not exactly match ordered commit evidence")
    return tuple(commit_shas), tuple(pull_requests)


def route_failure(*, candidate_key: str, run_id: str, run_attempt: int,
                  failure_class: str, observations: tuple[FailureObservation, ...],
                  max_attempts: int) -> FailureRoute:
    """Project bounded retry/review routing while retaining every original evidence ref.

    `max_attempts` is injected from approved owner policy. This projection does not
    schedule work, mutate coordinator state, or dispatch a retry.
    """
    if not _is_digest(candidate_key):
        raise ValueError("failure route requires an exact candidate key")
    if (not isinstance(run_id, str) or re.fullmatch(r"[1-9][0-9]*", run_id) is None
            or type(run_attempt) is not int or run_attempt <= 0):
        raise ValueError("failure route requires exact positive run and attempt ownership")
    if failure_class not in {"infrastructure", "test", "incomplete", "unknown"}:
        raise ValueError("failure class is unsupported")
    if type(max_attempts) is not int or max_attempts <= 0 or run_attempt > max_attempts:
        raise ValueError("max_attempts must bound the current positive attempt")
    if not isinstance(observations, tuple) or any(
            not isinstance(item, FailureObservation) for item in observations):
        raise ValueError("failure observations must be an immutable adapter snapshot")
    if not observations:
        raise ValueError("failure observations are required for routing")
    for item in observations:
        if (item.candidate_key != candidate_key or item.run_id != run_id
                or type(item.run_attempt) is not int or item.run_attempt != run_attempt):
            raise ValueError("failure evidence belongs to a different candidate or attempt")
        if (not isinstance(item.root_cause_key, str) or not item.root_cause_key.strip()
                or not isinstance(item.evidence_reference, str) or not item.evidence_reference.strip()):
            raise ValueError("failure evidence key and reference must be non-empty")
    causes = tuple(sorted({item.root_cause_key.strip() for item in observations}))
    refs = tuple(item.evidence_reference for item in observations)
    if failure_class == "incomplete":
        action, next_attempt = "repair-evidence", None
    elif failure_class == "infrastructure" and run_attempt < max_attempts:
        action, next_attempt = "retry-infrastructure", run_attempt + 1
    else:
        action, next_attempt = "review-failure", None
    return FailureRoute(candidate_key, run_id, run_attempt, action, next_attempt, causes, refs)


def route_verification_attempt(*, selection: CandidateSelection, artifact: ArtifactBinding,
                               run_id: str, run_attempt: int,
                               observation: ProviderVerificationAttempt,
                               generation_id: str, owner_id: str,
                               policy_sha256: str, environment_sha256: str,
                               expected_suites: tuple[str, ...] | None = None,
                               aggregate_observations: tuple[AggregateSuiteResult, ...] | None = None,
                               max_attempts: int) -> VerificationAttemptRoute:
    """Classify exact provider verification evidence without advancing checkpoints.

    Provider evidence is checked against the coordinator's exact execution authority,
    policy, and environment binding. A success is eligible for the existing
    success-only VerificationEvidence path only when a complete matching suite
    aggregate proves every expected suite passed.
    Failed infrastructure attempts may be retried within the injected bound. Failed
    tests are reviewed; cancellation, missing, and non-terminal results require evidence
    repair. All non-success outcomes explicitly deny verified-checkpoint advancement.
    """
    if not isinstance(selection, CandidateSelection) or not isinstance(artifact, ArtifactBinding):
        raise ValueError("verification attempt requires frozen selection and artifact binding")
    if artifact.selection_key != selection.key:
        raise ValueError("verification artifact belongs to a different selection")
    if (not isinstance(run_id, str) or re.fullmatch(r"[1-9][0-9]*", run_id) is None
            or type(run_attempt) is not int or run_attempt <= 0):
        raise ValueError("verification attempt requires exact positive run and attempt identity")
    if type(max_attempts) is not int or max_attempts <= 0 or run_attempt > max_attempts:
        raise ValueError("max_attempts must bound the current positive attempt")
    if (not isinstance(generation_id, str) or not generation_id.strip()
            or not isinstance(owner_id, str) or not owner_id.strip()
            or not _is_digest(policy_sha256) or not _is_digest(environment_sha256)):
        raise ValueError("verification attempt requires exact coordinator, policy, and environment bindings")
    if not isinstance(observation, ProviderVerificationAttempt):
        raise ValueError("provider verification observation is required")
    if (observation.selection_key != selection.key or observation.run_id != run_id
            or type(observation.run_attempt) is not int or observation.run_attempt != run_attempt
            or not _is_sha(observation.commit_sha)
            or observation.commit_sha.lower() != selection.candidate_sha
            or not _is_digest(observation.artifact_sha256)
            or observation.artifact_sha256.lower() != artifact.artifact_sha256
            or observation.generation_id != generation_id or observation.owner_id != owner_id
            or not _is_digest(observation.policy_sha256)
            or observation.policy_sha256.lower() != policy_sha256.lower()
            or not _is_digest(observation.environment_sha256)
            or observation.environment_sha256.lower() != environment_sha256.lower()):
        raise ValueError("provider verification evidence has candidate, artifact, authority, policy, environment, or attempt drift")
    if not isinstance(observation.evidence_reference, str) or not observation.evidence_reference.strip():
        raise ValueError("provider verification evidence reference must be non-empty")
    if observation.conclusion == "success":
        if observation.failure_class is not None:
            raise ValueError("successful verification cannot carry a failure classification")
        if (not isinstance(expected_suites, tuple) or not expected_suites
                or any(not isinstance(suite, str) or not suite.strip() or suite != suite.strip()
                       for suite in expected_suites)
                or len(set(expected_suites)) != len(expected_suites)
                or not isinstance(aggregate_observations, tuple)
                or len(aggregate_observations) != len(expected_suites)):
            raise ValueError("provider success requires a complete expected-suite aggregate")
        by_suite: dict[str, AggregateSuiteResult] = {}
        for result in aggregate_observations:
            if (not isinstance(result, AggregateSuiteResult)
                    or not isinstance(result.suite, str) or result.suite not in expected_suites
                    or result.suite in by_suite
                    or not _is_digest(result.candidate_key)
                    or result.candidate_key.lower() != observation.selection_key.lower()
                    or result.run_id != observation.run_id
                    or type(result.run_attempt) is not int or result.run_attempt != observation.run_attempt
                    or result.generation_id != observation.generation_id
                    or result.owner_id != observation.owner_id
                    or not _is_digest(result.policy_sha256)
                    or result.policy_sha256.lower() != observation.policy_sha256.lower()
                    or not _is_digest(result.environment_sha256)
                    or result.environment_sha256.lower() != observation.environment_sha256.lower()
                    or result.outcome != "passed" or result.failure_class is not None
                    or result.root_cause_key is not None
                    or not isinstance(result.evidence_reference, str)
                    or not result.evidence_reference.strip()):
                raise ValueError("provider success conflicts with or is unbound from suite aggregate evidence")
            by_suite[result.suite] = result
        if set(by_suite) != set(expected_suites):
            raise ValueError("provider success requires every expected suite to pass")
        return VerificationAttemptRoute("verification-succeeded", None, True,
                                        observation.evidence_reference)
    if observation.conclusion == "failure":
        if observation.failure_class not in {"infrastructure", "test", "unknown"}:
            raise ValueError("failed verification requires a supported failure classification")
        if observation.failure_class == "infrastructure" and run_attempt < max_attempts:
            action, next_attempt = "retry-verification", run_attempt + 1
        else:
            action, next_attempt = "review-verification-failure", None
    elif observation.conclusion in {"cancelled", "missing", "queued", "in_progress"}:
        if observation.failure_class not in {None, "incomplete"}:
            raise ValueError("incomplete verification has a contradictory failure classification")
        action, next_attempt = "repair-verification-evidence", None
    else:
        raise ValueError("provider verification conclusion is unsupported")
    return VerificationAttemptRoute(action, next_attempt, False,
                                    observation.evidence_reference)


def route_aggregate_failure(*, candidate_key: str, run_id: str, run_attempt: int,
                            generation_id: str, owner_id: str,
                            policy_sha256: str, environment_sha256: str,
                            expected_suites: tuple[str, ...],
                            observations: tuple[AggregateSuiteResult, ...],
                            max_attempts: int) -> AggregateFailureRoute:
    """Route a complete-or-incomplete suite aggregate with exact execution binding.

    Each expected suite may pass, fail, block, be skipped/cancelled, or be explicitly
    missing. An omitted suite row is retained as a missing-result diagnostic. Duplicate
    suite/attempt rows are rejected even if byte-for-byte identical. The adapter supplies
    authoritative generation and execution identity; retry scheduling, persistence, and
    dispatch remain coordinator responsibilities.
    """
    if not _is_digest(candidate_key):
        raise ValueError("aggregate route requires an exact candidate key")
    if not isinstance(run_id, str) or re.fullmatch(r"[1-9][0-9]*", run_id) is None:
        raise ValueError("aggregate route requires an exact positive run identity")
    if type(run_attempt) is not int or run_attempt <= 0:
        raise ValueError("aggregate route requires an exact positive current attempt")
    if not isinstance(generation_id, str) or not generation_id.strip():
        raise ValueError("aggregate route requires an exact generation identity")
    if not isinstance(owner_id, str) or not owner_id.strip():
        raise ValueError("aggregate route requires an exact owner identity")
    if not _is_digest(policy_sha256) or not _is_digest(environment_sha256):
        raise ValueError("aggregate route requires policy and environment digests")
    if type(max_attempts) is not int or max_attempts <= 0 or run_attempt > max_attempts:
        raise ValueError("max_attempts must bound the current positive attempt")
    if (not isinstance(expected_suites, tuple) or not expected_suites
            or any(not isinstance(suite, str) or not suite.strip() or suite != suite.strip()
                   for suite in expected_suites)
            or len(set(expected_suites)) != len(expected_suites)):
        raise ValueError("expected suite membership must be a non-empty tuple of unique suite names")
    if (not isinstance(observations, tuple) or not observations
            or any(not isinstance(item, AggregateSuiteResult) for item in observations)):
        raise ValueError("aggregate observations must be a non-empty immutable snapshot")

    expected = set(expected_suites)
    seen: set[tuple[int, str]] = set()
    evidence_references: set[str] = set()
    attempts: set[int] = set()
    results_by_attempt: dict[int, list[AggregateSuiteResult]] = {}
    missing: list[tuple[int, str]] = []
    for item in observations:
        if (not _is_digest(item.candidate_key) or item.candidate_key.lower() != candidate_key.lower()
                or item.run_id != run_id or item.generation_id != generation_id
                or item.owner_id != owner_id
                or not _is_digest(item.policy_sha256) or item.policy_sha256.lower() != policy_sha256.lower()
                or not _is_digest(item.environment_sha256)
                or item.environment_sha256.lower() != environment_sha256.lower()):
            raise ValueError("aggregate evidence has a candidate, owner, policy, or environment mismatch")
        if (type(item.run_attempt) is not int or item.run_attempt <= 0
                or item.run_attempt > run_attempt):
            raise ValueError("aggregate evidence has an invalid or future attempt")
        if item.suite not in expected:
            raise ValueError("aggregate contains a suite outside expected membership")
        if item.outcome not in {"passed", "failed", "blocked", "missing", "skipped", "cancelled"}:
            raise ValueError("aggregate suite outcome is unsupported")
        identity = (item.run_attempt, item.suite)
        if identity in seen:
            raise ValueError("duplicate or contradictory suite result for one attempt")
        seen.add(identity)
        attempts.add(item.run_attempt)
        results_by_attempt.setdefault(item.run_attempt, []).append(item)
        if item.outcome == "failed":
            if item.failure_class not in {"infrastructure", "test", "unknown"}:
                raise ValueError("failed suite requires a supported failure classification")
            if not isinstance(item.root_cause_key, str) or not item.root_cause_key.strip():
                raise ValueError("failed suite requires a non-empty root-cause key")
        elif item.outcome != "passed":
            if item.failure_class not in {None, "incomplete"}:
                raise ValueError("incomplete suite result has a contradictory failure classification")
            if item.root_cause_key is not None and (
                    not isinstance(item.root_cause_key, str) or not item.root_cause_key.strip()):
                raise ValueError("incomplete suite root-cause key must be non-empty when present")
        elif item.failure_class is not None or item.root_cause_key is not None:
            raise ValueError("passed suite cannot carry failure classification or root cause")
        if not isinstance(item.evidence_reference, str) or not item.evidence_reference.strip():
            raise ValueError("aggregate evidence reference must be non-empty")
        if item.evidence_reference in evidence_references:
            raise ValueError("duplicate aggregate evidence reference")
        evidence_references.add(item.evidence_reference)
    if attempts != set(range(1, run_attempt + 1)):
        raise ValueError("aggregate must retain suite evidence for every attempt")
    for attempt in range(1, run_attempt):
        if not any(item.outcome != "passed" for item in results_by_attempt[attempt]):
            raise ValueError("prior retry history must retain a failed or incomplete result")
    for attempt in range(1, run_attempt + 1):
        missing.extend((attempt, suite) for suite in expected
                       if (attempt, suite) not in seen)
    current = tuple(item for item in observations if item.run_attempt == run_attempt)
    if not any(item.outcome != "passed" for item in current) and not any(
            attempt == run_attempt for attempt, _ in missing):
        raise ValueError("aggregate has no failing or incomplete current suite result")
    incomplete = bool(missing) or any(item.outcome in {"blocked", "missing", "skipped", "cancelled"}
                                      for item in current)
    failed = tuple(item for item in current if item.outcome == "failed")
    if incomplete:
        action, next_attempt = "repair-evidence", None
    elif failed and all(item.failure_class == "infrastructure" for item in failed) and run_attempt < max_attempts:
        action, next_attempt = "retry-failed-aggregate", run_attempt + 1
    else:
        action, next_attempt = "review-failed-aggregate", None
    causes = tuple(sorted({item.root_cause_key.strip() for item in observations
                           if item.root_cause_key is not None}))
    return AggregateFailureRoute(candidate_key, run_id, run_attempt, generation_id, owner_id,
        policy_sha256.lower(), environment_sha256.lower(), action, next_attempt, causes,
        observations, tuple(missing))


def project_verified_checkpoint(current: CheckpointProjection, *, expected: str | None,
                                evidence: VerificationEvidence) -> CheckpointProjection:
    """Project only a verified descendant of the exact current verified baseline."""
    if not isinstance(current, CheckpointProjection) or not isinstance(evidence, VerificationEvidence):
        raise ValueError("invalid checkpoint projection or verification evidence")
    selection = evidence.selection
    if current.verified_candidate_key != expected:
        raise ValueError("verified checkpoint compare-and-set conflict")
    if current.verified_head_sha != selection.previous_verified_sha:
        raise ValueError("candidate baseline does not match current verified head")
    return CheckpointProjection(selection.key, current.accepted_candidate_key,
                                selection.candidate_sha, current.accepted_head_sha)


def project_accepted_checkpoint(current: CheckpointProjection, *, expected: str | None,
                                evidence: VerificationEvidence,
                                verified_evidence: tuple[VerificationEvidence, ...],
                                accepted_ancestry: AcceptedAncestryEvidence) -> CheckpointProjection:
    """Accept exact recorded verification evidence only as a descendant of accepted history.

    The evidence tuple and ancestry attestation must come from the adopted coordinator's
    authoritative snapshot. This pure projection validates that snapshot; it cannot prove
    that a caller obtained it from the coordinator.
    """
    if (not isinstance(current, CheckpointProjection) or not isinstance(evidence, VerificationEvidence)
            or not isinstance(verified_evidence, tuple)
            or any(not isinstance(item, VerificationEvidence) for item in verified_evidence)
            or not isinstance(accepted_ancestry, AcceptedAncestryEvidence)):
        raise ValueError("invalid checkpoint projection, exact verified evidence, or ancestry snapshot")
    if current.accepted_candidate_key != expected:
        raise ValueError("accepted checkpoint compare-and-set conflict")
    if current.accepted_head_sha is None or accepted_ancestry.accepted_head_sha != current.accepted_head_sha.lower():
        raise ValueError("accepted ancestry baseline does not match authoritative accepted head")
    if evidence not in verified_evidence:
        raise ValueError("exact artifact-bound verification evidence is absent from authoritative verified snapshot")
    if (accepted_ancestry.candidate_sha != evidence.selection.candidate_sha
            or accepted_ancestry.ordered_commits[-1] != evidence.selection.candidate_sha):
        raise ValueError("accepted ancestry identifies a different candidate")
    return CheckpointProjection(current.verified_candidate_key, evidence.selection.key,
                                current.verified_head_sha, evidence.selection.candidate_sha)


def _is_digest(value: str | None) -> bool:
    return isinstance(value, str) and re.fullmatch(r"[0-9a-fA-F]{64}", value) is not None


def _is_sha(value: str | None) -> bool:
    return isinstance(value, str) and re.fullmatch(r"[0-9a-fA-F]{40}", value) is not None


def admit_backlog(*, authoritative_pending: int, requested: int, capacity: int) -> BacklogAdmission:
    """Project bounded admission from an injected cap and current coordinator snapshot.

    This helper neither chooses a capacity nor stores/reserves pending work. The caller
    must obtain an authoritative snapshot and apply the decision through the shared owner.
    """
    for name, value in (("authoritative_pending", authoritative_pending),
                        ("requested", requested), ("capacity", capacity)):
        if type(value) is not int or value < 0:
            raise ValueError(f"{name} must be a non-negative integer")
    free = max(0, capacity - authoritative_pending)
    admitted = min(requested, free)
    return BacklogAdmission(admitted, requested - admitted, authoritative_pending + admitted)


def admit_repair_lane(*, authoritative_repair_pending: int, requested: int,
                      repair_capacity: int) -> RepairLaneAdmission:
    """Project repair-lane admission independently from normal release backlog.

    All quantities and the lane capacity come from an owner-approved coordinator
    snapshot/configuration. Normal pending work is deliberately not an input, so a full
    normal lane cannot silently consume repair capacity. This does not reserve work.
    """
    for name, value in (("authoritative_repair_pending", authoritative_repair_pending),
                        ("requested", requested), ("repair_capacity", repair_capacity)):
        if type(value) is not int or value < 0:
            raise ValueError(f"{name} must be a non-negative integer")
    free = max(0, repair_capacity - authoritative_repair_pending)
    admitted = min(requested, free)
    return RepairLaneAdmission(admitted, requested - admitted,
                               authoritative_repair_pending + admitted)


def failed_batch_decision(*, batch_status: str, evidence_complete: bool,
                          root_cause_keys: tuple[str, ...]) -> FailedBatchDecision:
    """Make a review/repair disposition from explicit adapter evidence only.

    Root-cause keys are supplied by the adopted coordinator/diagnostic adapter. This
    function does not infer causes from messages, schedule retries, or persist dedup state.
    """
    if batch_status not in {"passed", "failed", "cancelled", "incomplete"}:
        raise ValueError("batch_status is unsupported")
    if type(evidence_complete) is not bool:
        raise ValueError("evidence_complete must be a boolean")
    if not isinstance(root_cause_keys, tuple) or any(
            not isinstance(key, str) or not key.strip() for key in root_cause_keys):
        raise ValueError("root_cause_keys must be a tuple of non-empty adapter keys")
    unique = tuple(sorted(set(key.strip() for key in root_cause_keys)))
    repair = not evidence_complete or batch_status != "passed"
    action = "repair-evidence" if not evidence_complete else (
        "review-failed-batch" if batch_status != "passed" else "complete")
    return FailedBatchDecision(action, unique, repair)


def due_trigger(
    *,
    merged_pr_count: int,
    threshold: int = INITIAL_MERGE_THRESHOLD,
    unresolved_changes: bool,
    now: datetime,
    configured_cutoff: datetime | None = None,
    manual: bool = False,
) -> TriggerDecision:
    """Report one currently applicable trigger; durable first-due ordering is coordinator-owned.

    Callers inject a rollout-configured cutoff; absent cutoff means no active daily schedule.
    """
    if type(threshold) is not int or not MIN_MERGE_THRESHOLD <= threshold <= MAX_MERGE_THRESHOLD:
        raise ValueError(f"merge threshold must be between {MIN_MERGE_THRESHOLD} and {MAX_MERGE_THRESHOLD}")
    if type(merged_pr_count) is not int or merged_pr_count < 0:
        raise ValueError("merged_pr_count cannot be negative")
    if type(unresolved_changes) is not bool or type(manual) is not bool:
        raise ValueError("unresolved_changes and manual must be booleans")
    _require_aware("now", now)
    if configured_cutoff is not None:
        _require_aware("configured_cutoff", configured_cutoff)
    if manual:
        return TriggerDecision(True, "manual")
    if merged_pr_count >= threshold:
        return TriggerDecision(True, "merge-threshold")
    if unresolved_changes and configured_cutoff is not None:
        local_now = now.astimezone(TIMEZONE)
        local_cutoff = configured_cutoff.astimezone(TIMEZONE)
        if local_now >= local_cutoff:
            return TriggerDecision(True, "daily-cutoff")
    return TriggerDecision(False, None)


def _require_aware(name: str, value: datetime) -> None:
    if not isinstance(value, datetime) or value.tzinfo is None or value.utcoffset() is None:
        raise ValueError(f"{name} must be a timezone-aware datetime")
