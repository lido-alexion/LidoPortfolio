from dataclasses import replace
import unittest

from ci482_s4_workflow_contract import (
    BATCH_DEPLOY_ENABLED, DEFAULT_INTENT, EXPLICIT_DEPLOY_INTENT, FAST_PR,
    FULL_BATCH, PROPOSED_REQUIRED_CONTEXTS, project_repair_admission,
    validate_candidate_compatibility, validate_proposal,
)
from ci_batch_policy import (
    AggregateSuiteResult, ArtifactBinding,
    ProviderVerificationAttempt, candidate_identity, route_aggregate_failure,
    route_verification_attempt,
)


class WorkflowProposalTests(unittest.TestCase):
    def test_proposed_lanes_have_stable_aggregate_contexts_and_complete_gate_dependencies(self):
        validate_proposal()
        self.assertEqual(PROPOSED_REQUIRED_CONTEXTS,
                         ("StoX Fast PR / aggregate", "StoX Full Batch / aggregate"))
        self.assertIn("candidate-compatibility", FAST_PR.required_jobs)
        self.assertIn("candidate-compatibility", FULL_BATCH.required_jobs)
        self.assertIn("canonical-backend", FULL_BATCH.required_jobs)
        self.assertIn("canonical-frontend", FULL_BATCH.required_jobs)

    def test_proposed_execution_is_test_only_and_deploy_intent_is_separate(self):
        self.assertEqual(FAST_PR.intent, DEFAULT_INTENT)
        self.assertEqual(FULL_BATCH.intent, DEFAULT_INTENT)
        self.assertEqual(EXPLICIT_DEPLOY_INTENT, "explicit-deploy")
        self.assertFalse(BATCH_DEPLOY_ENABLED)


class PinnedCandidateAndAggregateTests(unittest.TestCase):
    def setUp(self):
        self.selection = candidate_identity(
            candidate_sha="1" * 40, previous_verified_sha="0" * 40,
            ordered_commits=("1" * 40,), pull_request_numbers=(482,),
            policy_sha256="a" * 64, workflow_sha256="b" * 64,
            config_sha256="c" * 64, dependency_sha256="d" * 64,
        )
        self.artifact = ArtifactBinding(self.selection.key, "e" * 64)
        self.binding = dict(candidate_key=self.selection.key, run_id="8123",
                            generation_id="fixture-generation-1", owner_id="fixture-owner",
                            policy_sha256="a" * 64, environment_sha256="f" * 64)

    def test_compatibility_requires_exact_candidate_base_and_all_frozen_digests(self):
        validate_candidate_compatibility(
            self.selection, checkout_sha="1" * 40, base_sha="0" * 40,
            policy_sha256="a" * 64, workflow_sha256="b" * 64,
            config_sha256="c" * 64, dependency_sha256="d" * 64,
        )
        for changes in (
            {"checkout_sha": "2" * 40}, {"base_sha": "2" * 40},
            {"workflow_sha256": "9" * 64}, {"dependency_sha256": "invalid"},
        ):
            args = dict(checkout_sha="1" * 40, base_sha="0" * 40,
                        policy_sha256="a" * 64, workflow_sha256="b" * 64,
                        config_sha256="c" * 64, dependency_sha256="d" * 64)
            args.update(changes)
            with self.subTest(changes=changes), self.assertRaises(ValueError):
                validate_candidate_compatibility(self.selection, **args)

    def test_repair_admission_uses_separate_repair_capacity(self):
        full_normal_queue = 50  # intentionally not an input to the repair projection
        self.assertEqual(full_normal_queue, 50)
        admitted = project_repair_admission(authoritative_repair_pending=1,
                                            requested=3, repair_capacity=3)
        self.assertEqual((admitted.admitted, admitted.deferred,
                          admitted.projected_repair_pending), (2, 1, 3))
        saturated = project_repair_admission(authoritative_repair_pending=3,
                                             requested=1, repair_capacity=3)
        self.assertEqual((saturated.admitted, saturated.deferred), (0, 1))

    def row(self, suite, outcome="passed", *, candidate_key=None, attempt=1):
        return AggregateSuiteResult(
            candidate_key=candidate_key or self.selection.key, run_id="8123",
            run_attempt=attempt, generation_id="fixture-generation-1", owner_id="fixture-owner",
            policy_sha256="a" * 64, environment_sha256="f" * 64, suite=suite,
            outcome=outcome, failure_class=None, root_cause_key=None,
            evidence_reference=f"synthetic://{suite}/{attempt}",
        )

    def test_changed_candidate_or_artifact_cannot_satisfy_pinned_provider_success(self):
        suites = (self.row("backend"), self.row("frontend"))
        observation = ProviderVerificationAttempt(
            selection_key=self.selection.key, run_id="8123", run_attempt=1,
            commit_sha=self.selection.candidate_sha, artifact_sha256=self.artifact.artifact_sha256,
            conclusion="success", failure_class=None, evidence_reference="synthetic://provider/8123/1",
            generation_id="fixture-generation-1", owner_id="fixture-owner",
            policy_sha256="a" * 64, environment_sha256="f" * 64,
        )
        accepted = route_verification_attempt(
            selection=self.selection, artifact=self.artifact,
            run_id="8123", run_attempt=1, observation=observation,
            generation_id="fixture-generation-1", owner_id="fixture-owner",
            policy_sha256="a" * 64, environment_sha256="f" * 64,
            expected_suites=("backend", "frontend"), aggregate_observations=suites,
            max_attempts=2,
        )
        self.assertTrue(accepted.may_advance_verified_checkpoint)
        with self.assertRaises(ValueError):
            route_verification_attempt(
                selection=self.selection, artifact=self.artifact,
                run_id="8123", run_attempt=1,
                observation=replace(observation, commit_sha="2" * 40),
                generation_id="fixture-generation-1",
                owner_id="fixture-owner", policy_sha256="a" * 64,
                environment_sha256="f" * 64, expected_suites=("backend", "frontend"),
                aggregate_observations=suites, max_attempts=2,
            )
        wrong_artifact = ArtifactBinding(self.selection.key, "9" * 64)
        with self.assertRaisesRegex(ValueError, "artifact, authority"):
            route_verification_attempt(
                selection=self.selection, artifact=wrong_artifact,
                run_id="8123", run_attempt=1, observation=observation,
                generation_id="fixture-generation-1", owner_id="fixture-owner",
                policy_sha256="a" * 64, environment_sha256="f" * 64,
                expected_suites=("backend", "frontend"), aggregate_observations=suites,
                max_attempts=2,
            )

    def test_full_batch_aggregate_fails_closed_on_missing_or_mismatched_candidate(self):
        missing = route_aggregate_failure(
            **self.binding, run_attempt=1, expected_suites=("backend", "frontend"),
            observations=(self.row("backend", "passed"),), max_attempts=2,
        )
        self.assertEqual(missing.action, "repair-evidence")
        self.assertEqual(missing.missing_suite_results, ((1, "frontend"),))
        with self.assertRaisesRegex(ValueError, "candidate, owner, policy, or environment mismatch"):
            route_aggregate_failure(
                **self.binding, run_attempt=1, expected_suites=("backend", "frontend"),
                observations=(self.row("backend", candidate_key="9" * 64),
                              self.row("frontend")), max_attempts=2,
            )


if __name__ == "__main__":
    unittest.main()
