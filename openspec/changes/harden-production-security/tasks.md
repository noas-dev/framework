# Tasks

## 1. MCP identity and authorization

- [x] 1.1 Define an explicit application-owned discovery/invocation policy and request-local identity contract; verify missing or invalid policy and identity fail closed by default through focused native tests.
- [x] 1.2 Pass authenticated identity and the policy from the HTTP boundary to MCP without retaining request state; verify both HTTP and direct MCP entrypoints reject unauthenticated or unconfigured access by default.
- [x] 1.3 Filter `tools/list` and authorize every `tools/call` for discovery, identity, tool and arguments before controller execution; verify hidden names, differing permissions, policy failures and allowed calls.
- [x] 1.4 Preserve JSON-RPC behavior, DTO validation, TypeScript generation and REST middleware semantics; verify malformed JSON, invalid types, matching DTO contracts and worker reuse after denial.
- [x] 1.5 Document the breaking default-deny migration and an explicit pluggable authentication/policy example; verify the example uses the resulting public API and does not expose credentials.
- [x] 1.6 Add explicit anonymous MCP configuration with a distinct marker and a separate application-owned policy; preserve default denial and prevent policy fallback between authenticated and anonymous modes.
- [x] 1.7 Apply discovery and invocation authorization to anonymous calls at HTTP and direct MCP entrypoints; verify permitted and hidden tools, argument-sensitive decisions, missing policies, invalid identities and authentication middleware rejection.
- [x] 1.8 Verify request-local isolation across authenticated, anonymous and denied calls on reused application instances, preserving DTO contracts and trace cleanup.
- [x] 1.9 Document the public anonymous configuration and its security limits, including explicit exposure and rate-limit controls; run focused native tests and composer ci.

## 2. Bounded HTTP capture

- [x] 2.1 Add an application-configurable positive capture limit with a 1,048,576-byte default; verify default, custom and invalid values with native assertions.
- [x] 2.2 Read incoming bodies incrementally with bounded buffering and map excess to 413 Problem Details at the outer boundary; verify exact-limit and over-limit bodies, missing or inaccurate Content-Length, and capture failures.
- [x] 2.3 Verify request middleware is not invoked on fabricated capture input and worker tracing is reset after rejection; document the capture boundary, default and migration implications.

## 3. Trusted proxy resolution

- [x] 3.1 Add validated explicit trusted IPv4/IPv6 addresses and CIDR ranges with an empty default trust set; verify invalid configuration fails explicitly.
- [x] 3.2 Resolve forwarded chains from the trusted immediate peer toward the client, falling back to the peer for malformed, missing or all-trusted chains; verify spoofed prefixes, direct clients, multiple hops and IPv6 with native tests.
- [x] 3.3 Integrate resolved addresses into rate limiting and document proxy trust and ingress header rewriting; verify default behavior and permitted trusted-proxy behavior with focused tests.

## 4. Framework security CI and release guidance

- [x] 4.1 Configure CodeQL for supported Actions analysis, preserve PHPStan and remove the framework's nonexistent-Dockerfile image job; verify workflow syntax and that no PHP or image scan is falsely claimed.
- [ ] 4.2 Evaluate a PHP-capable SAST and pinned local rules, verify offline execution without source/findings export or telemetry, and enable report-only results; if these properties cannot be verified, report the blocker instead of enabling a misleading scan.
- [ ] 4.3 Qualify baseline findings and rules, document accountable exclusions, then configure a gate for new findings from selected reliable rules; verify a representative new finding fails and an approved exclusion is traceable.
- [x] 4.4 Document the framework release checklist, PHP 8.4-8.6 matrix, independent manual review, actual worker validation, unresolved load targets and breaking-version migration; verify each missing evidence item is explicitly identified as a production blocker.
- [x] 4.5 Document separately owned follow-ups for all five GitHub repositories and their OpenSpec/workflows; specify that skeleton CI scans its actual image with the exact locked framework candidate and blocks high/critical findings, including unfixed ones, absent an approved exception. Verify no external repository edit is included in this change.

## 5. Integration verification

- [x] 5.1 Add focused native PHP `assert()` integration tests for combined authenticated MCP, capture rejection and subsequent worker reuse; run the affected tests and verify no cross-request identity or tracing leaks.
- [x] 5.2 Run `composer ci` and report lint, PHPStan and native test results; verify the PHP 8.4-8.6 CI matrix and optimized PSR-4 autoload checks when their environments are available.

## Workflow follow-up

- Independently plan and execute the skeleton, client, JWT and OpenAPI repository work; record image scan, candidate compatibility, manual review, real worker and agreed load-test evidence before declaring production readiness.
