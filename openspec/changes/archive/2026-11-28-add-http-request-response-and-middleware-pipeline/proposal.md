# Proposal

## Why

The existing immutable Request and Response objects are disconnected from dispatch: routing and middleware still exchange mutable context arrays and emit headers directly. A typed, request-local pipeline makes HTTP behavior testable and safe across repeated FrankenPHP worker requests.

## What Changes

- Complete and integrate `Noas\Http\Request` and `Noas\Http\Response`, including lowercase request headers, immutable attributes, JSON responses, and immutable response-header composition.
- Preserve lazy SSE by allowing `Response::$body` to contain `string|SseStream`, as confirmed by the user.
- **BREAKING**: Replace `Noas\Http\MiddlewareInterface::process()` with `Noas\Middleware\MiddlewareInterface::handle(Request, callable): Response`; move the repeatable attribute to `Noas\Attribute\UseMiddleware` and all native middleware implementations to `Noas\Middleware`. Keep Router at `src/Kernel/Router.php` in `Noas\Kernel`. This is a new project: replace obsolete APIs directly, without compatibility aliases, adapters, or legacy overloads.
- Introduce explicit global middleware registration and global/controller/method execution order using an `array_reduce` pipeline. Migrate bearer authentication, body limits, and rate limiting to response-based headers and request attributes.
- Replace hard-coded application CORS with configurable native `Noas\Middleware\CorsMiddleware`, including cache-safe origin variation and bodyless 204 OPTIONS handling that short-circuits the remaining pipeline.
- Provide typed request handling and retain `Application::run()` as the globals/send entrypoint. Preserve REST DTO hydration, TypeScript generation, MCP JSON-RPC, health checks, error responses, telemetry cleanup, and SSE streaming.
- Consolidate all attributes as individual PSR-4 classes in `Noas\Attribute`. Share existing DTO validation between REST and MCP through `Noas\Validation\DtoValidator`, separate HTTP error rendering from pipeline execution, and move the token verification port to `Noas\Security`.
- Define component ownership, dependency boundaries, and support for hexagonal user applications in the root `ARCHITECTURE.md`.
- **BREAKING**: Expose HTTP exception failures as RFC 9457 `application/problem+json` through `Noas\Http\ProblemDetails`, replacing ErrorResponse without an alias. Carry validation errors in a typed exception and structured HTTP/JSON-RPC fields; mask and log 5xx HTTP diagnostics.
- Add focused native assertion tests and require successful `composer ci` during implementation.
- Honor optional constructor defaults for default-configured middleware and verify the separately user-approved ecosystem alignment, including skeleton repairs and the typed fetch/SSE client.

## Capabilities

### New Capabilities

- `http-exchange`: Immutable HTTP request/response values and globals/emission boundaries.
- `middleware-pipeline`: Explicit stateless middleware composition, attribute scoping, and request-data propagation.
- `cors-policy`: Configurable CORS response headers and preflight behavior.
- `http-dispatch`: Typed routing and application lifecycle with preserved REST, TypeScript, MCP, health, telemetry, and SSE behavior.

### Modified Capabilities

None. The main specification inventory is empty.

## Impact

- Framework: existing HTTP value objects, `src/Kernel/Router.php`, `src/Kernel/Application.php`, `src/Http/Middleware.php`, native middleware implementations, SSE emission, telemetry lifecycle, tests, and README migration documentation. SchemaGen and McpServer retain DTO discovery semantics; HTTP adaptation happens at the application boundary.
- The new middleware/interface/attribute/security locations deliberately break old imports and custom `process()` implementations. Router keeps its existing path and namespace; only its dispatch contract changes. Bearer, body-limit, rate-limit, and CORS implementations share `src/Middleware/`.
- Downstream migration covers skeleton controller imports and OpenApiGenerator's middleware/`UseMiddleware` imports and reflection. Initially excluded from the framework-only stage, these changes were subsequently explicitly authorized in their own repositories, together with skeleton repairs and implementation of the previously empty TypeScript client.
- Skeleton bindings and JWT token-verifier imports must also use `Noas\Security\TokenVerifierInterface`. Invalid MCP DTOs now produce explicit JSON-RPC validation errors instead of invoking the tool; successful payloads and schema fields are unchanged.
- HTTP clients must replace parsing of the former `error`/exception-class `type` body with Problem Details. MCP validation details move from a JSON-encoded message into `error.data.errors`; the JSON-RPC envelope, code 422, and successful results are retained. Health representations, CORS, and authentication/rate-limit headers remain unchanged.
- No external runtime Composer package is permitted. Retain PHP 8.4 syntax compatibility and the configured 8.4/8.5/8.6 verification matrix.
- Reuse existing infrastructure and avoid duplicate dispatch paths or compatibility layers to limit core growth toward the approximately 800-line goal.
