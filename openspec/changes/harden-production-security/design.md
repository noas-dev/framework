# Design

## Context

See the proposal for motivation. `Application` currently passes only raw JSON and the container to `McpServer`; bearer middleware attaches claims to a request, while MCP has no identity or policy input. `Request::fromGlobals()` reads the entire input before middleware runs. The rate limiter uses the first forwarded address without checking the immediate peer. The framework CI selects unsupported PHP CodeQL analysis and attempts a container build without a framework Dockerfile.

## Goals / Non-Goals

**Goals:**
- Keep identity and authorization decisions invocation-local across reused workers.
- Enforce resource and proxy trust boundaries without external runtime packages.
- Make security and release claims depend on observable evidence, not the existence of a CI configuration.

**Non-Goals:**
- Implement an identity provider, mandate JWT, or assign application roles.
- Implement a proxy, distributed rate-limit store, or production skeleton.
- Modify or initialize another repository as part of this framework-local change.
- Claim that static checks replace manual security review or establish production readiness.

## Decisions

### MCP security boundary

By default, pass the explicitly authenticated identity from the HTTP request into MCP processing; missing identity is denied. An application MAY explicitly configure a separate anonymous policy, enabling requests without an identity to use a distinct anonymous marker that cannot be mistaken for an authenticated identity. Authenticated requests use only the authenticated policy; anonymous requests use only the anonymous policy. A missing or malformed policy, a malformed supplied identity, denial, invalid policy responses, and policy failures fail closed without leaking secrets or internal exceptions.

Both policies use the application-owned contract with separate discovery and invocation decisions; invocation receives the validated tool name and relevant arguments, and the selected policy runs before the tool executes. Direct MCP callers must explicitly supply the identity or anonymous marker and its policy; a missing identity or policy cannot bypass authorization. Authentication remains pluggable and may reuse the existing bearer middleware; it is not hardwired to bearer tokens.

Anonymous mode does not authenticate callers, detect all presented credential formats, provide automatic rate limiting, or make tools safe to expose publicly. Authentication middleware must reject invalid credentials rather than silently dropping them, while the application or its infrastructure must configure appropriate rate limits and exposure controls. An invalid identity attribute must not be downgraded to anonymous.

Filter `tools/list` by discovery permission and check both discovery and invocation permission on every `tools/call`, including direct calls to hidden tools. Discovery cannot decide argument-specific access because no call arguments exist yet; invocation evaluates the actual arguments. Denials are explicit protocol or HTTP errors appropriate to the boundary, with no tool execution. Existing REST route middleware remains REST-only. Passing identity or the anonymous marker as explicit call data rather than storing request state on a shared server avoids worker leakage; policy code must also avoid retaining it.

Alternative: protect only `/mcp` globally. That cannot express per-identity, per-tool or argument-sensitive permissions and would not secure direct MCP entrypoints. Alternative: automatic role or JWT handling would impose application policy and violate the selected authentication flexibility.

### Bounded request capture

Make the application supply a positive maximum body size to globals capture, defaulting to 1,048,576 bytes. Read incrementally and stop when one byte beyond the limit is observed; do not rely on `Content-Length` or buffer an unbounded body. Capture failure propagates through the existing outer `run()` boundary: a size failure maps to HTTP 413 Problem Details and cleanup still runs. As with other capture failures, request-based middleware is not invoked on fabricated input. The existing middleware remains useful for manually constructed requests or lower route limits.

Alternative: only middleware or ingress limits. Middleware sees an already buffered body, while ingress configuration cannot be assumed across all hosts. Both remain defense in depth.

### Forwarded addresses

Use the captured immediate peer as the authority for deciding whether forwarded headers may be considered. Configure explicit trusted proxy IPs or CIDR ranges, with an empty trust set by default. For a trusted peer, parse the chain from the nearest hop toward the client, skipping only explicitly trusted hops and choosing the first untrusted valid address. Invalid configuration is rejected; malformed or ambiguous forwarded chains are ignored in favor of the immediate peer, never treated as authority. Support IPv4 and IPv6 and never trust all forwarded addresses merely because one trusted hop exists.

Alternative: always use the first forwarded value, which permits client spoofing. Alternative: trust the deployment alone, which fails when an instance is accidentally exposed directly.

### Security checks and release coordination

Restrict CodeQL to supported Actions analysis and keep PHPStan. Evaluate a PHP-capable SAST such as Semgrep in the runner using reviewed, pinned local rules, no cloud integration, no telemetry or upload of source or findings, and verify those properties before adoption. Initially report findings without failing the build; qualify rules and existing findings, then fail on new findings from selected reliable rules. Document exclusions and ownership. If offline operation or suitable rules cannot be verified, stop and select another local tool rather than exporting data or claiming coverage.

Do not build an artificial framework image. A separately managed skeleton change owns its FrankenPHP image, locks the exact framework release candidate, scans the actual deployable image including unfixed high/critical findings, and blocks releases except for documented, approved exceptions. Each of the five projects owns its own GitHub repository, OpenSpec root and appropriate workflows. Record externally owned changes and evidence as release prerequisites; do not treat them as framework-local implementation tasks.

### Compatibility and verification

The default body limit, proxy trust, and MCP fail-closed behavior are breaking. Document upgrading, application bindings, trusted proxy configuration, and policy migration; choose release versioning according to the actual published baseline rather than assuming an unpublished version. Preserve REST DTO hydration/validation and generated TypeScript and MCP schemas: security configuration and identity are not DTO fields. Test denial and allowed paths, malformed inputs, state isolation and existing contracts with native assertions. Verify PHP 8.4-8.6 CI and real FrankenPHP worker behavior; an independent manual security review remains a release prerequisite.

## Risks / Trade-offs

- [Large bodies rejected before request creation] -> Preserve explicit 413 mapping and `finally` cleanup; document that request middleware cannot decorate capture failures.
- [Default deny breaks existing MCP consumers] -> Publish migration guidance and require explicit application policy; never add a silent compatibility bypass.
- [Anonymous tools can be abused or expose data] -> Keep anonymous mode disabled by default, require a separate explicit policy, and document application-owned rate limits and exposure controls.
- [False positives or incomplete PHP SAST coverage] -> Start report-only, qualify rules and never equate a green scan with an audit.
- [Proxy misconfiguration changes rate-limit identity] -> Default to the immediate peer, validate proxy configuration and document ingress header rewriting.
- [Cross-repository work is incomplete] -> Treat missing skeleton scan, consumer migrations, and repository workflows as release blockers, not as evidence supplied by this local change.

## Migration Plan

1. Implement and validate the framework changes, publish migration guidance and prepare an identifiable candidate without claiming production readiness.
2. Independently plan and execute each external repository's setup and compatibility changes. Test the skeleton image using that exact candidate and retain scan and worker-test evidence.
3. Qualify the SAST rules and enable the agreed new-finding gate, obtain manual review, and verify the PHP matrix and release prerequisites.
4. If rollout must be reversed, revert to the prior compatible release together with its matching consumers; do not weaken the new default-deny behavior as a rollback shortcut.

## Open Questions

- The target throughput, concurrency and duration for production load testing remain to be determined before production sign-off.
