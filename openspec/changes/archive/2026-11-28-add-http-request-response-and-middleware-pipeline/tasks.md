# Tasks

## 1. HTTP values and SSE emission

- [x] 1.1 Complete Request constructor normalization, globals capture, header lookup, and immutable attributes; add focused native assertions in tests/run.php for mixed-case/missing headers, globals restoration, copy isolation, and rejected mutation. Verify the request cases pass with assertions enabled.
- [x] 1.2 Complete Response JSON encoding and case-insensitive immutable header composition, supporting string|SseStream bodies; add assertions for preserved body/status, duplicate-name replacement, rejected mutation, and explicit encoding failures. Verify the response cases pass.
- [x] 1.3 Make Response own final HTTP status/headers and refactor SseStream to lazy event-only emission without a legacy header-emitting compatibility path; add assertions for lazy producer execution and unchanged event framing, using an isolated emission process where flushing interferes with the test runner. Verify composed stream headers precede events and 204 emits no body.
- [x] 1.4 Document the new request/response APIs, shallow attribute immutability, and streaming body union in README.md; verify examples match the actual public signatures.

## 2. Typed routing and middleware contract

- [x] 2.1 Create Noas\Middleware\MiddlewareInterface and repeatable Noas\Attribute\UseMiddleware in the requested paths; verify PSR-4 loading and explicit constructor args with native assertions, without aliases or old process signatures.
- [x] 2.2 Refactor Noas\Kernel\Router in place at src/Kernel/Router.php with handle(Request, Container): Response, preserving local captures and DTO/path/query/auth resolution without introducing Request parameter injection; migrate in-repo call sites/tests and remove superseded combined middleware declarations. Verify existing route assertions operate on decoded Response bodies, Router keeps its namespace/path, and repository search finds no obsolete dispatch calls.
- [x] 2.3 Implement the shared typed array_reduce composition and explicit middleware guards, controller/method ordering, and shared exception-to-response mapping; add assertions for nested entry/exit order, attribute args, invalid middleware definitions, forwarded attributes, short-circuiting, and decorated route errors. Verify exact order and HTTP status mapping.
- [x] 2.4 Document the unchanged Noas\Kernel\Router import, new interface/attribute imports, and typed middleware examples in README.md, explicitly excluding retrocompatibility; verify examples use only the new API.

## 3. Native middleware migration

- [x] 3.1 Move BearerTokenMiddleware, JsonBodyLimitMiddleware, and RateLimitMiddleware from src/Http/Middleware/ to src/Middleware/ under Noas\Middleware, updating framework/test imports and removing old declarations without aliases. Migrate bearer middleware to typed requests/responses, auth attributes, and response-based WWW-Authenticate headers; update native assertions for missing/invalid/valid tokens and authenticated-user DTO injection. Verify all middleware PSR-4 paths, 401 failures never invoke the controller, and valid claims reach it.
- [x] 3.2 Migrate body-limit middleware and rate-limit response headers, retaining configured thresholds and bucket behavior while consuming captured client-address attributes rather than globals; add boundary and rejection assertions with uniquely scoped rate-limit fixtures and targeted cleanup. Verify 413/429, Retry-After, and rate-limit metadata on downstream errors without direct emission.
- [x] 3.3 Update README.md native middleware examples and document the request attribute contract for identity and remote address; verify no request state is retained by cached middleware instances.

## 4. CORS and application-wide pipeline

- [x] 4.1 Implement final readonly Noas\Middleware\CorsMiddleware with the five configuration options and documented defaults, explicit configuration validation, exact-origin matching, credentials constraints, and Vary merging; add native assertions for wildcard/explicit/disallowed/missing origins and invalid configuration. Verify explicit-origin policies vary every response by Origin, including refused/absent origins, preserve existing Vary tokens or *, and retain downstream body/status and unrelated headers.
- [x] 4.2 Implement OPTIONS short-circuiting before route lookup; add native assertions for unregistered-path preflight, exact 204 status, empty body, configured headers/max age, unsupported requested permissions, missing preflight headers, and Vary under explicit-origin policies. Verify neither later globals nor route middleware nor the downstream handler is called.
- [x] 4.3 Add Application::handle(Request): Response, default/constructor-configured CORS, and explicit addMiddleware registration around all HTTP terminals; add assertions for G1/G2/C1/C2/M1/M2 entry and reverse exit order, global short-circuiting, and CORS on route errors. Verify only boot configuration is stored in Application.
- [x] 4.4 Document global registration, default CORS replacement, configuration restrictions, and preflight semantics in README.md; verify examples do not stack duplicate CORS policies.

## 5. Built-ins, contracts, and worker lifecycle

- [x] 5.1 Adapt health, TypeScript, and MCP HTTP handling to Response without changing DTO schema discovery or double-encoding JSON-RPC; add native assertions for healthy/unhealthy/throwing checks, TypeScript text, initialize/tools/list/tools/call, malformed MCP input, and global headers on all built-ins. Verify existing REST/TypeScript/MCP payload contracts remain intact.
- [x] 5.2 Make Application::run capture once, trace, handle, and send within an emission-aware protected lifecycle that includes capture and trace initialization; guarantee tracing reset even when capture, SSE emission, or trace export fails. Add native assertions or isolated process cases for cleanup, explicit capture-error responses, committed HTTP status, trace headers, and lazy stream child spans. Verify direct handle remains emission-free, and a post-commit stream failure surfaces without a second response, changed HTTP status, or appended JSON.
- [x] 5.3 Document the run/handle lifecycle, capture/post-commit error boundaries, and downstream namespace migration in README.md, naming skeleton controller imports and OpenApiGenerator middleware/attribute imports and reflection as separate-repository follow-ups. Verify no sibling repository code was edited during this initial framework-only stage and no compatibility path was introduced.

## 6. Integration acceptance

- [x] 6.1 Add final cross-request native PHP assert() integration cases in tests/run.php using one reused application for success, auth failure, malformed JSON, wrong DTO types, CORS-origin changes, and infrastructure requests; verify no identity, captures, headers, or trace state leaks and that original input requests remain unchanged.
- [x] 6.2 Run composer ci (lint + PHPStan max + native assert tests) with PHP 8.4+ and compatible existing tool provisioning; verify zero PHPStan errors and all tests passing, preserve zero external runtime packages, and measure src LOC before/after against the approximately 800-line goal. Record actual runtimes/results and any pre-existing blockers explicitly; do not weaken checks or claim unrun PHP versions.

## 7. User-approved architecture follow-up

- [x] 7.1 Document component ownership, dependency boundaries, worker lifecycle, and support for hexagonal user applications in ARCHITECTURE.md; link directly related documentation and reconcile obsolete attribute-placement statements.
- [x] 7.2 Extract existing property-attribute validation into Noas\Validation\DtoValidator and invoke it for REST body/query DTOs and MCP tool DTOs before controller invocation, retaining transport-specific error envelopes.
- [x] 7.3 Move HTTP error mapping from MiddlewarePipeline to a dedicated Http mapper (now Noas\Http\ProblemDetails) and the token verification port to Noas\Security; update in-repo consumers without aliases or sibling-repository edits during this architecture stage.
- [x] 7.4 Add native assertions for Email/Length validation parity, aggregated field errors, valid input after rejected calls, and error-status boundary decoration; run composer ci, strict PSR-4 autoload validation, Composer validation, and strict OpenSpec validation.

## 8. User-approved Problem Details follow-up

- [x] 8.1 Rename ErrorResponse to Noas\Http\ProblemDetails without an alias and use RFC 9457 bodies/media type, matching HTTP/body status, public 4xx details, masked/logged 5xx diagnostics, and unchanged middleware headers.
- [x] 8.2 Introduce Noas\Validation\ValidationException with readonly field errors; expose them through HTTP errors and JSON-RPC error.data.errors without embedding JSON in exception messages.
- [x] 8.3 Document the breaking HTTP error contract, JSON-RPC distinction, optional instance omission, and native logging; reconcile affected architecture/design/specification references.
- [x] 8.4 Add native assertions for RFC fields/media type, server-error redaction/logging, structured REST/MCP validation, real HTTP emission, preserved response headers and worker reuse; run composer ci, strict PSR-4 autoloading, Composer validation, and strict OpenSpec validation.

## 9. User-approved ecosystem integration follow-up

- [x] 9.1 Honor declared optional scalar/untyped constructor defaults when resolving middleware, retain explicit configuration for required scalars, and add a native DI regression; verify framework CI and the user-approved sibling migrations through consumer CI, maximum-level PHPStan, typed-client tests, and live HTTP/schema interoperability.

## Verification results

- Local runtime: PHP 8.6.0 on Windows. PHP 8.4/8.5 remain in the existing CI matrix but were not executed locally.
- `composer ci`: passed after the ecosystem constructor-default correction; all 30 PHP files (29 source files and the test runner) linted, PHPStan level max reported zero errors, and all 17 native assertion groups passed. Windows execution used Git's existing Unix tools and a session-local PHPStan executable on PATH.
- `composer validate --strict`, `composer dump-autoload --optimize --strict-psr`, and strict OpenSpec validation passed.
- User-approved prerequisite repairs: temporary classmap loading for grouped HTTP attributes, removal of obsolete PHPStan options/exclusions, targeted typing/validation repairs, and the missing optimize flag in the CI autoload step. The temporary classmap was subsequently removed when attributes became individual PSR-4 classes. The initial executable PHPStan baseline reported 72 errors; none are suppressed.
- `src/` nonblank lines, including PHPDoc: 1,198 before the pipeline migration, 1,399 after its initial implementation, 1,444 after attribute consolidation and the architecture follow-up, 1,513 after Problem Details, and 1,517 after the constructor-default correction. The approximately 800-line goal was already exceeded; no unrelated rewrite or obscuring compression was attempted.
- The new parity assertion was observed failing against the previous MCP implementation, then passing with the shared validator. Email-only, Length-only, combined field failures, request ids, and success after errors are checked across reused REST/MCP handlers.
- The RFC assertion was observed failing against the former mapper, then passing with ProblemDetails. Tests cover actual problem media-type/status emission, generic 5xx responses with original diagnostic logging, structured validation errors without message parsing, preserved policy headers, and MCP validation replies retaining HTTP 200 with application/json and the JSON-RPC envelope.
- Ordinary nonoptimized PSR-4 loading was verified for ProblemDetails, ValidationException, and DtoValidator; no ErrorResponse class or compatibility alias remains.
- Native middleware has no Kernel imports; error rendering resides in Http, and the token verification port resides in Security. Current MCP input schemas and TypeScript types do not export Email/Length constraints; runtime validation is authoritative.
- No external runtime Composer packages, compatibility aliases, obsolete middleware namespaces, or old dispatch/process calls remain in the framework. Router stays in Kernel. Stages 1-8 did not edit sibling repositories; the subsequent explicitly approved ecosystem follow-up aligned skeleton, JWT, OpenAPI, and the TypeScript client in their own repositories.
- HTTP/SSE fixture processes and temporary trace/rate-limit/log files are cleaned up by the assertion runner.
- The default-configured middleware regression failed before the Container correction and passed afterward. JWT port validation also rejects signed unnamed-claim lists, with a failing-then-passing regression and no authentication policy expansion.
- All three PHP consumer `composer ci` suites passed; combined PHPStan level max analysis of their source, tests, bootstrap, and entrypoint reported zero errors. SQLite was enabled only for command processes through session-local INI configuration.
- Client `npm test` passed its build, strict route/DTO type assertions, and all five native Node tests. Empty query/fragment base-URL markers were covered by a failing-then-passing regression. `npm pack --dry-run` includes the JavaScript build and declarations without runtime dependencies.
- A loopback-only PHP server verified real client fetch calls, CRUD/auth, HTTP Problem Details, SSE framing, MCP structured errors, OpenAPI, and compilation against the actual generated NoasApiRoutes. The fixture server was stopped and its SQLite/log files removed.
- Docker Compose configuration validation passed; a Docker image build and container runtime test were not performed.
