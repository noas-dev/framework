# Spec Delta

## Purpose

Require reviewable security and compatibility evidence before declaring a framework release ready for production.

## ADDED Requirements

### Requirement: Supported framework security analysis
Framework CI SHALL analyze supported workflow languages and run a PHP-capable security analysis locally without exporting source or findings to a third party. PHP static type analysis SHALL remain separate from security analysis. Failure to establish local-only operation SHALL prevent claiming PHP security-scan coverage.

#### Scenario: Unsupported scanner language
- **WHEN** a configured scanner does not support PHP
- **THEN** it is not presented as PHP security coverage and a PHP-capable analysis is assessed separately

#### Scenario: Offline scan cannot be verified
- **WHEN** a proposed scanner cannot be verified to avoid exporting source and findings
- **THEN** it is not enabled as local-only coverage and the limitation is reported

### Requirement: Staged finding enforcement
PHP security findings SHALL initially be reported for review. After rules and existing findings are qualified, new findings from selected reliable rules SHALL block CI. Exclusions SHALL be documented and attributable.

#### Scenario: Initial evaluation
- **WHEN** the PHP security scan first runs before its rules are qualified
- **THEN** findings are reported without failing the release gate solely because they exist

#### Scenario: Qualified rule detects a new finding
- **WHEN** a qualified blocking rule reports a new finding
- **THEN** the CI gate fails unless an approved documented exclusion applies

### Requirement: Production release evidence
Production readiness SHALL require passing supported PHP version checks, focused regression tests, an independent manual security review, and persistent-worker validation. Missing evidence SHALL be reported as a blocker rather than inferred from configuration alone.

#### Scenario: Manual review is unavailable
- **WHEN** a release has no completed independent security review
- **THEN** production readiness is not asserted

#### Scenario: Worker validation missing
- **WHEN** framework unit tests pass but real worker-mode validation has not been performed
- **THEN** production readiness remains unverified

### Requirement: Cross-repository release prerequisites
Production release evidence SHALL identify the framework candidate tested by dependent repositories. The skeleton's deployable image SHALL be built with that locked candidate and scanned for high and critical vulnerabilities, including unfixed findings. Such findings SHALL block release unless an exception is documented and approved.

#### Scenario: Candidate mismatch
- **WHEN** the skeleton image was built using a different framework version from the candidate
- **THEN** its scan does not satisfy the candidate's production release prerequisite

#### Scenario: Unfixed critical finding
- **WHEN** the candidate image contains an unfixed critical vulnerability
- **THEN** release is blocked unless a documented, approved exception applies

### Requirement: Measurable load readiness
Production readiness SHALL require explicit throughput, concurrency, duration and resource criteria for the target deployment, together with recorded results. Unknown targets SHALL remain unresolved rather than being represented as a successful load test.

#### Scenario: Targets not yet selected
- **WHEN** production traffic and load thresholds have not been defined
- **THEN** load readiness is reported as undetermined
