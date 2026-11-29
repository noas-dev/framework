# Design

## Context

See [proposal.md](proposal.md) for motivation and the four capability deltas for observable behavior.

Baseline before implementation (historical):
- Request/Response already exist as final readonly values, but direct Request construction does not normalize headers and response merging is case-sensitive.
- Router exchanges context arrays and invokes `process()` through a route-only reducer. Application reads globals, writes CORS/response headers, and special-cases infrastructure endpoints before dispatch.
- Native middleware emits headers directly. Bearer claims live in `context['auth']`; rate limiting reads REMOTE_ADDR from globals.
- Container caches instances. Only immutable configuration/metadata may be retained on reused middleware/controllers; request data must remain in invocation-local values.
- SseStream owns both HTTP headers and event emission. OtelTracer has static request state and currently resets after export, not in an export-level finally.
- SchemaGen and McpServer discover existing DTO/Route/Body/Query/McpTool attributes. HTTP middleware is not applied to MCP tool invocation today.
- Main specs are empty and ARCHITECTURE.md is absent. `composer ci` uses Unix find/xargs and an externally provisioned PHPStan executable; native Windows execution may require a compatible shell.

## Goals / Non-Goals

**Goals:**
- Keep inspection-only handling free of HTTP emission and globals reads outside request capture.
- Compose headers and errors before emission; preserve existing DTO-returning controller signatures instead of forcing every controller to return Response.
- Maintain a single transport adaptation path, with local pipeline execution and no per-request objects cached in the container.

**Non-Goals (initial framework stage):**
- PSR packages, a full HTTP message library, cookies/uploads, new validation constraints, or a generic streaming abstraction.
- Applying controller/method HTTP middleware to MCP tool calls, redesigning MCP errors/schemas, or adding response DTO metadata attributes.
- Adding direct Request injection into controller parameters; middleware attributes and existing authenticated-user injection cover request-scoped propagation without changing shared REST/MCP controller signatures.
- Repairing unrelated malformed skeleton source or broadly cleaning existing PHPStan findings.
- Editing sibling repositories under this repo-local change.

The user subsequently approved a separate ecosystem alignment: migrate JWT/OpenAPI, repair the malformed skeleton and its PSR-4/bootstrap setup, and implement the empty typed fetch/EventSource client with Problem Details handling and tests. These changes remain in their respective repositories. Integration also exposed a framework constructor-default resolution defect, corrected below without adding runtime dependencies or compatibility aliases. Skeleton authentication remains demonstrative; MCP tool authorization is not inferred from REST middleware.

## Decisions

### 1. Deliberate namespace migration

Adopt the user-confirmed breaking API:
- Keep `src/Kernel/Router.php`: `Noas\Kernel\Router`, with `handle(Request $request, Container $container): Response`.
- `src/Middleware/MiddlewareInterface.php`: `Noas\Middleware\MiddlewareInterface`, with `handle(Request $request, callable $next): Response` and PHPDoc `callable(Request): Response`.
- `src/Attribute/UseMiddleware.php`: `Noas\Attribute\UseMiddleware`, repeatable class/method targets, retaining middleware class and named `args`.
- Move bearer/body-limit/rate-limit implementations from `src/Http/Middleware/` to `src/Middleware/`, using `Noas\Middleware` alongside the new CorsMiddleware and MiddlewareInterface.

Remove the old combined middleware declarations and old native middleware files after migrating in-repo consumers. Do not move Router or change its namespace. All existing attributes also move to individual `Noas\Attribute` PSR-4 files; their targets and validation rules remain unchanged. The token verification port moves from `Noas\Http` to `Noas\Security`. The user clarified that this is a new project: no compatibility aliases, adapters, deprecated signatures, or legacy overloads are required or permitted.

### 2. Reuse immutable values

Normalize request header names in the constructor as well as fromGlobals, using precisely typed string maps. Preserve query/body values without decoding during capture. Failed capture operations must surface explicitly rather than masquerading as successful empty input. A request-copy operation is shallow: readonly arrays prevent replacement but do not deep-freeze object-valued attributes; callers must use immutable claims/DTOs and avoid mutating shared objects.

Response header composition replaces equivalent names case-insensitively, preserving a single effective value. JSON encoding continues to use JSON_THROW_ON_ERROR. Body becomes `string|SseStream`; this narrow union was approved by the user instead of a separate streaming transport path.

Response::send owns status and final headers. SSE normalization supplies the stream content type, cache and buffering headers. Refactor SseStream to event-only emission so Response can emit the stream without SseStream overwriting composed headers; do not retain an old header-emitting API for compatibility. Producers stay lazy, with no buffering or producer execution during handle().

### 3. One explicit reducer mechanism, two scope boundaries

Expose `Application::handle(Request): Response` for inspection and retain `Application::run(): void` as capture/handle/send. Application stores boot-time global middleware configuration and controller metadata only.

Use a small shared reducer mechanism for global and route-local composition rather than duplicating pipeline logic. Reverse ordered definitions before array_reduce; each closure accepts Request and returns Response. Resolve configured instances or attribute class/args definitions explicitly through the container/constructors; reject invalid middleware types rather than assuming the interface through a cast.

Container resolution uses declared defaults for optional scalar or untyped parameters, so default-configured native middleware works without redundant attribute arguments. Required scalar configuration still needs an explicit binding or attribute args; do not invent values for it.

Application's global terminal handles /healthz, /api/_types.ts, /mcp, or delegates to Router. Router matches the middleware-forwarded request, retains captures locally, and combines controller attributes followed by method attributes. Argument resolution reads body/query/claims from the forwarded request and captures from the matched route. Other middleware can inspect forwarded attributes; controllers continue to use existing DTO/path/query/auth injection rather than a new Request parameter contract.

Default CORS is the first global, preserving existing application defaults. Constructor-level CORS configuration replaces that default rather than stacking another policy. Additional globals are registered explicitly through `Application::addMiddleware(MiddlewareInterface)` and run in registration order after the default CORS. OPTIONS is deliberately short-circuited by this first middleware: later globals, route matching, and controller/method middleware do not run for it. Global endpoint coverage does not override short-circuit semantics.

Alternatives rejected: a pipeline only inside Router would bypass infrastructure endpoints; shared mutable context would defeat immutability; building routes per request would waste worker boot metadata.

### 4. Errors become responses before outer response decoration

Use RFC 9457 Problem Details with `application/problem+json`, `type: about:blank`, an English HTTP reason-phrase title, matching response/body status, and detail. Preserve exception code mapping (400-599 preserved, other codes mapped to 500); unrecognized statuses receive generic Client Error/Server Error titles. Do not silently change malformed JSON or PHP type errors to a new status in this transport refactor. The optional instance member is omitted rather than inventing occurrence identifiers.

The terminal and middleware invocation boundaries convert thrown failures using `Noas\Http\ProblemDetails::fromException()` so enclosing middleware receives an error Response. Native rejecting middleware uses this same HTTP mapper without depending on `Kernel\MiddlewarePipeline`; pipeline orchestration does not own HTTP error policy. A final application boundary protects against failures in the outermost middleware. This replaces the former ErrorResponse class and proprietary envelope without an alias.

4xx details retain public exception messages. All 5xx details are generic; log the original exception using native PHP error_log, rather than suppressing diagnostics or exposing PHP class names/traces to clients. Health status representations retain their current JSON bodies.

Bearer middleware returns 401 Response with WWW-Authenticate and adds valid identities via `withAttribute('auth', ...)`. Body limits return 413. Rate limiting composes its metadata on the downstream Response, including failures, and returns 429 with Retry-After when exhausted. No native middleware emits HTTP headers.

Capture REMOTE_ADDR as a request attribute at the globals boundary and make rate limiting consume it; preserve existing forwarded-header policy and bucket semantics without retaining request identity in properties. Rate-limit shared counters are intentional external storage, not execution context.

### 5. Native CORS with conservative explicit policy

Record these minor policy assumptions:
- Default allowed origins `['*']`, existing method/header lists, credentials false, and maxAge 0. Explicit origins use exact matching, not substring/regex matching.
- Reject wildcard origins with credentials rather than reflect arbitrary credentialed origins. Reject invalid list entries, line breaks, and negative maxAge at configuration time.
- Every OPTIONS remains a bodyless 204, including missing preflight headers and unknown paths, to preserve current short-circuit behavior.
- Disallowed origins receive no allow headers. Unsupported requested methods/headers are not reflected; configured lists control the browser's permission check.
- Every response under an explicit-origin policy merges `Vary: Origin` token-wise, including refused or missing origins and OPTIONS responses. Preserve existing tokens and `Vary: *`; otherwise shared caches could reuse a response generated for a different origin. Ordinary wildcard responses retain wildcard headers even without Origin, matching the old default behavior.

CORS decorates downstream successes and mapped failures. No policy decision is stored between invocations.

### 6. Preserve three DTO outputs and built-ins

Ordinary route returns are normalized only after invocation: preserve Response, wrap SseStream, otherwise Response::json. DTO-returning controller signatures remain unchanged so SchemaGen sees the original payload type, not a transport envelope. Do not introduce Request parameter injection: MCP currently invokes tools with DTO arguments only, so adding an HTTP-only parameter to a shared controller method would break tools/call.

Application wraps generated TypeScript in a text Response and wraps McpServer's already encoded JSON-RPC string directly in a JSON-content-type Response. Keep successful handleJsonRpc serialization and DTO schema generation contracts unchanged; malformed MCP input is caught by the HTTP error boundary. Health checks return their existing body/status pairs without direct emission.

All attribute namespace changes affect imports and downstream reflection, not TypeScript/MCP DTO fields. HTTP global middleware wraps /mcp, but route middleware attributes still do not execute inside tools/call.

Extract the existing REST property-attribute validation into `Noas\Validation\DtoValidator` and call it after body/query hydration and after MCP tool DTO construction, before controller invocation. Preserve validator behavior and raise a typed `Noas\Validation\ValidationException` with code 422, message `Validation failed.`, and readonly structured field errors. REST renders HTTP 422 Problem Details with an `errors` extension; MCP retains its JSON-RPC error envelope and code 422 with structured `error.data.errors`, not JSON embedded in the message. This intentionally rejects invalid tool inputs that previously bypassed validation. Query string casting stays REST-specific; generated TypeScript and MCP schema fields/formats remain unchanged and do not claim to encode all runtime constraints.

### 7. Trace lifecycle belongs to emission-aware run

Application::run places capture, trace initialization, handle, and send inside its protected lifecycle. Capture Request once, start tracing from normalized headers, and add traceparent to the Response. Initialize lifecycle bookkeeping before capture so a capture or tracing-initialization failure cannot bypass cleanup. If capture fails before a Request exists, return the explicit mapped error response at the outer transport boundary; the request-based middleware pipeline cannot run without a valid Request.

Keep tracing active until the SSE producer finishes or fails; ending it in handle would lose stream-time child spans. Before headers are committed, a failure can use the mapped error response. After commitment, do not attempt to change the HTTP status, resend headers, or append JSON to an SSE stream. Preserve the actual committed response status in HTTP telemetry and surface the emission failure separately while always cleaning up.

Application::handle alone performs no trace initialization or HTTP emission. Do not cache its request/response in application properties. Make OtelTracer::endSpan cleanup unconditional with finally, and protect the run-level finally so exporter failures cannot retain static state. Preserve explicit error surfacing; do not suppress exporter or stream failures after headers have been emitted.

### 8. Document framework boundaries without inventing a business domain

The root `ARCHITECTURE.md` is the reference for current component ownership and dependency direction. README and project guidance link to it instead of maintaining competing directory maps. Noas is a technical framework that supports hexagonal applications, not a business-domain hexagon itself. Native middleware must not depend on Kernel; shared validation must not construct transport responses; the Security port must not depend on HTTP. Concrete MCP Container resolution and static telemetry remain explicit technical couplings with documented lifecycle constraints, rather than prompting unrelated interface or directory proliferation.

## Risks / Trade-offs

- [Namespace/API rupture] -> Document precise replacement imports and require coordinated downstream upgrades before release; no adapters are promised.
- [SSE consumes a mutable generator] -> Keep producer invocation lazy and request-local; readonly Response is a value envelope, not a promise that a stream can be replayed.
- [Attributes can reference mutable objects] -> Use immutable claims/DTOs and test cross-request isolation; do not introduce costly deep cloning.
- [Double middleware decoration or header emission] -> Share composition/error mapping, keep send as the transport boundary, and test both entry/exit order and no output during handling.
- [Default CORS change] -> Preserve existing default methods/headers and OPTIONS behavior; reject invalid credential combinations explicitly.
- [Core footprint growth] -> Reuse existing values/reducer and remove replaced paths. Measure source LOC before/after; aim toward approximately 800 lines without obfuscation or unrelated rewrites if the baseline is already above the goal.
- [Validation tooling is not portable/provisioned] -> Use available PHP 8.4+ and existing compatible shell/tool provisioning; install tools only after an actual missing-tool failure, without adding runtime dependencies. Report any blocker rather than declaring CI success.
- [Pre-existing PHPStan or sibling syntax failures] -> Record separate baseline failures; fix only issues caused by or tightly coupled to this migration and do not weaken max-level checks.

## Migration Plan

1. Implement values and new API files, migrate framework middleware/Router/Application/tests, then remove superseded declarations.
2. Update README with global/CORS setup, direct handling, immutable attribute examples, SSE union, and import/signature replacements.
3. Coordinate separate skeleton middleware/attribute imports and OpenApiGenerator middleware/UseMiddleware imports and reflection changes, plus skeleton/JWT token-verifier imports to `Noas\Security`. Router imports remain `Noas\Kernel\Router`. Keep existing skeleton `$app->run()` worker-loop shape; unrelated syntax corruption is a separate repair.
4. Complete native assertions and composer ci before considering the new API ready; verify available configured PHP runtimes without claiming unrun versions.
5. If this migration must be reverted, revert the coherent project changes together with downstream imports; do not add compatibility code or mix old process middleware with the new contract.
