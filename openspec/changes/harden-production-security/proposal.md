# Proposal

## Why

The framework needs verifiable security boundaries and release checks before it can be recommended for Internet-facing production use. The current MCP endpoint has no per-tool authorization, request bodies are read before size checks, forwarded client addresses are trusted unconditionally, and the security CI does not currently establish PHP or container coverage.

## What Changes

- **BREAKING** Require authenticated, request-local identity and application-defined authorization for MCP by default. Allow an explicitly configured anonymous mode with a distinct application-owned policy; filter tool discovery and authorize every invocation in either mode.
- **BREAKING** Limit request-body capture to 1 MiB by default, configurable by the application, and return an explicit 413 when the limit is exceeded.
- **BREAKING** Ignore forwarded client addresses unless the immediate proxy is explicitly trusted, and resolve trusted proxy chains safely.
- Establish framework security review and CI evidence: analyze supported GitHub Actions with CodeQL, qualify a locally executed PHP SAST without exporting source or findings, and transition from reporting to blocking new findings from trusted rules.
- Define release readiness evidence for the PHP matrix, worker isolation and ecosystem compatibility, while leaving load thresholds explicitly undecided.
- Coordinate separate GitHub repositories, OpenSpec roots and workflows for framework, skeleton, client, JWT and OpenAPI. The skeleton owns its image scan and remains a demonstration, not a production-ready credential system.

## Capabilities

### New Capabilities

- `mcp-tool-authorization`: Authenticated or explicitly enabled anonymous MCP access, separate application-owned per-tool discovery and invocation policies, and request isolation.
- `trusted-proxy-resolution`: Explicit proxy trust and safe client-address resolution for rate limiting.
- `release-security-assurance`: Framework security review, staged CI checks and release evidence, with explicit external repository dependencies.

### Modified Capabilities

- `http-exchange`: Bounded, configurable request-body capture and explicit oversized-body rejection.
- `http-dispatch`: MCP infrastructure endpoint requires authorized access, authenticated by default or explicitly anonymous, while preserving health, TypeScript, JSON-RPC and lifecycle behavior.

## Impact

Framework HTTP capture, application orchestration, MCP, security contracts, rate limiting, tests, documentation and CI will change. Authentication mechanisms remain interchangeable; authenticated and anonymous application policies remain separate and application-owned. No third-party runtime Composer dependency is introduced.

This change is scoped to the framework repository. Separate follow-up changes in the other repositories must initialize their own OpenSpec and workflows, migrate integrations as needed, and make the skeleton build and scan the exact locked release candidate; no external repository is modified by this proposal. Production readiness also depends on those follow-ups, independent review, real worker testing and agreed load targets.
