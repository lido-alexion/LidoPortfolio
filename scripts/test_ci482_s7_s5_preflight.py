"""Independent adversarial regressions for the inert S4/S5 acceptance seams."""

from dataclasses import replace
import unittest
from unittest.mock import patch

import ci482_s4_workflow_contract as s4
from ci_batch_policy import (
    AggregateSuiteResult,
    ArtifactBinding,
    ProviderVerificationAttempt,
    candidate_identity,
    route_aggregate_failure,
    route_verification_attempt,
)


class S4ProposalAdversarialTests(unittest.TestCase):
    def setUp(self):
        self.selection = candidate_identity(
            candidate_sha="1" * 40, previous_verified_sha="0" * 40,
            ordered_commits=("1" * 40,), pull_request_numbers=(482,),
            policy_sha256="a" * 64, workflow_sha256="b" * 64,
            config_sha256="c" * 64, dependency_sha256="d" * 64,
        )

    def test_validator_rejects_proposal_with_required_gate_removed(self):
        weakened = replace(s4.FULL_BATCH, required_jobs=(
            "candidate-compatibility", "canonical-backend", "release-contracts", "artifact-integrity"))
        with patch.object(s4, "PROPOSED_LANES", (s4.FAST_PR, weakened)):
            with self.assertRaisesRegex(ValueError, "missing or has changed a required gate"):
                s4.validate_proposal()

    def test_candidate_compatibility_rejects_each_frozen_digest_drift(self):
        baseline = dict(checkout_sha="1" * 40, base_sha="0" * 40,
                        policy_sha256="a" * 64, workflow_sha256="b" * 64,
                        config_sha256="c" * 64, dependency_sha256="d" * 64)
        for field, changed in (("policy_sha256", "9" * 64),
                               ("workflow_sha256", "9" * 64),
                               ("config_sha256", "9" * 64),
                               ("dependency_sha256", "9" * 64)):
            values = dict(baseline)
            values[field] = changed
            with self.subTest(field=field), self.assertRaisesRegex(ValueError, "digest drift"):
                s4.validate_candidate_compatibility(self.selection, **values)

    def test_provider_success_rejects_environment_and_attempt_mismatch(self):
        artifact = ArtifactBinding(self.selection.key, "e" * 64)
        common = dict(candidate_key=self.selection.key, run_id="8123",
                      generation_id="generation-1", owner_id="owner-1",
                      policy_sha256="a" * 64, environment_sha256="f" * 64)
        suites = tuple(AggregateSuiteResult(
            **common, run_attempt=1, suite=name, outcome="passed", failure_class=None,
            root_cause_key=None, evidence_reference=f"fixture://{name}")
            for name in ("backend", "frontend"))
        provider = ProviderVerificationAttempt(
            selection_key=self.selection.key, run_id="8123", run_attempt=1,
            commit_sha=self.selection.candidate_sha, artifact_sha256=artifact.artifact_sha256,
            conclusion="success", failure_class=None, evidence_reference="fixture://provider",
            generation_id="generation-1", owner_id="owner-1", policy_sha256="a" * 64,
            environment_sha256="f" * 64)
        args = dict(selection=self.selection, artifact=artifact, run_id="8123", run_attempt=1,
                    observation=provider, generation_id="generation-1", owner_id="owner-1",
                    policy_sha256="a" * 64, environment_sha256="f" * 64,
                    expected_suites=("backend", "frontend"), aggregate_observations=suites,
                    max_attempts=2)
        self.assertTrue(route_verification_attempt(**args).may_advance_verified_checkpoint)

        with self.assertRaisesRegex(ValueError, "environment"):
            route_verification_attempt(**{**args, "environment_sha256": "9" * 64})
        with self.assertRaisesRegex(ValueError, "attempt"):
            route_verification_attempt(**{**args, "run_attempt": 2})

    def test_aggregate_rejects_environment_drift_even_when_candidate_and_attempt_match(self):
        selection = self.selection
        result = AggregateSuiteResult(
            candidate_key=selection.key, run_id="8123", run_attempt=1,
            generation_id="generation-1", owner_id="owner-1", policy_sha256="a" * 64,
            environment_sha256="9" * 64, suite="backend", outcome="failed",
            failure_class="test", root_cause_key="fixture:assertion",
            evidence_reference="fixture://backend")
        with self.assertRaisesRegex(ValueError, "environment mismatch"):
            route_aggregate_failure(
                candidate_key=selection.key, run_id="8123", run_attempt=1,
                expected_suites=("backend",), observations=(result,), max_attempts=2,
                generation_id="generation-1", owner_id="owner-1",
                policy_sha256="a" * 64, environment_sha256="f" * 64)


if __name__ == "__main__":
    unittest.main()
