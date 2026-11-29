# Architecture

This document defines component ownership and dependency boundaries for Noas.
See [README.md](README.md) for API examples and migration instructions.

## Scope and principles

Noas is technical infrastructure, not an application's business domain. Its
internal structure is a small modular framework, not a strict business-domain
hexagon. Applications can use it as an adapter around their own use cases.

- Use native PHP 8.4+ with strict types and no third-party runtime packages.
- Keep wiring, reflection, and attribute discovery explicit.
- Store boot configuration and metadata, not request data, in reused services.
- Share DTO definitions between REST, generated TypeScript, and MCP.
- Prefer small concrete components over interfaces added only for layering.
- Keep the core concise; the approximately 800-line goal is already exceeded.
  Do not hide complexity or remove behavior merely to meet that target.

## Component ownership

```text
src/
|-- Attribute/                Native metadata, one attribute per PSR-4 file
|-- Http/
|   |-- Request.php           Immutable captured HTTP input and attributes
|   |-- Response.php          Immutable response envelope and explicit emission
|   |-- ProblemDetails.php    RFC 9457 exception-to-HTTP-response mapping
|   |-- SseStream.php         Lazy event emission through a generator
|   `-- ServiceClient.php     Outbound cURL adapter and trace propagation
|-- Kernel/
|   |-- Application.php       Composition and emission-aware request lifecycle
|   |-- Container.php         Explicit bindings and reflection-based resolution
|   |-- Router.php            REST matching, argument hydration, response adaptation
|   |-- MiddlewarePipeline.php Stateless composition and invocation guards
|   `-- SchemaGen.php         DTO and route reflection to TypeScript
|-- Mcp/
|   |-- AnonymousIdentity.php   Explicit marker for anonymous MCP authorization
|   |-- McpServer.php         JSON-RPC dispatch, DTO input schemas, tool invocation
|   `-- ToolAuthorizationInterface.php Application-owned MCP access policy
|-- Middleware/               Typed contract and native HTTP middleware
|-- Security/
|   `-- TokenVerifierInterface.php Transport-independent token verification port
|-- Telemetry/                Native OTLP export and PDO tracing adapter
`-- Validation/
    |-- DtoValidator.php      Shared DTO property-attribute validation
    `-- ValidationException.php Structured field errors, independent of transport
```

Router stays in `Noas\Kernel`. All attributes, including `UseMiddleware`, live in
`Noas\Attribute`; native middleware and their interface live in `Noas\Middleware`.
Use ordinary PSR-4 loading, without aliases, grouped declarations, or special
attribute classmaps.

## Dependency boundaries

- Kernel coordinates HTTP, middleware, MCP, validation, and telemetry. It owns
  execution order, not the implementation of validation rules or error rendering.
- Middleware depends on HTTP values and, for bearer authentication, the Security
  port. It must not depend on Kernel orchestration or call the pipeline itself.
- `ProblemDetails` owns HTTP error policy. Both orchestration and rejecting
  middleware use it; it recognizes structured ValidationException errors without
  making validation depend on HTTP or the pipeline.
- Validation uses reflection and property attributes. It does not construct HTTP
  responses or depend on Router, MCP, or Container.
- Security contracts do not depend on HTTP. Token implementations belong in
  extensions or applications and are bound explicitly.
- Attributes describe contracts. `UseMiddleware` checks the middleware interface
  but does not execute middleware.
- MCP uses the existing Container for controller resolution, an explicit
  application policy for tool access, and the shared validator before tool
  invocation. SchemaGen only generates static contracts.
- HTTP values do not depend on Kernel. ServiceClient is an outbound adapter with
  a deliberate telemetry dependency, rather than a pure value object.

The concrete Container dependency in MCP and static tracing API are existing
technical couplings, not claims of strict dependency inversion. Their presence
does not justify imposing a Domain/Application/Infrastructure tree on this
framework.

## HTTP and persistent-worker lifecycle

At boot, register controllers, middleware configuration, health checks, and
container bindings. Container caches resolved instances, so controllers and
middleware must not retain an identity, request, response, or execution context.
Class dependencies are resolved explicitly by reflection; optional scalar or
untyped parameters use their declared defaults. Required scalar configuration
still requires an explicit binding or middleware attribute arguments.

For each worker iteration, `Application::run()`:

1. Captures one Request from globals with a configurable 1 MiB default body
   limit and initializes tracing.
2. Calls `handle()`: default CORS, registered globals, then an infrastructure
   endpoint or Router. Matched routes run controller and method middleware.
3. Emits the Response, consuming an SSE producer only at this point.
4. Ends tracing and resets its static request state in `finally`, including on
   capture, emission, or export failure.

`handle(Request): Response` performs no output and starts no trace. Pipeline
closures and route captures are invocation-local. Middleware enters in declaration
order and unwinds in reverse; it may short-circuit. CORS handles OPTIONS with an
empty 204 before later globals or routing.

Oversized or failed capture never fabricates a Request for middleware. The outer
boundary maps oversized input to 413 and always resets tracing. Ingress limits
remain necessary to reject traffic before PHP.

Request attributes carry identity (`auth`) and captured client address
(`remote_addr`). Readonly values are shallow: object-valued attributes must
themselves be immutable. Rate-limit counters are deliberate external storage,
not retained request context. Forwarded addresses affect rate limiting only
when the immediate peer is explicitly trusted; untrusted or malformed chains
fall back to the peer.

Before emission, exceptions become [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457.html)
responses with media type `application/problem+json`, `type: about:blank`, an HTTP
reason-phrase title, matching HTTP/body status, and a detail. Exception codes
400-599 are retained; others map to 500. Unrecognized statuses have generic
Client Error/Server Error titles. All 5xx details are generic and original
exceptions are logged through PHP's `error_log`, never exposed as class names
or traces. The optional instance member is omitted. Guards convert failures
before outer middleware decorates the response. CORS, authentication challenges,
and rate-limit headers are preserved. After headers are committed,
stream failures propagate without replacing the response or appending JSON.
The host must log propagated failures and decide worker recovery.

## One DTO, three outputs

- REST hydrates body/query DTOs and invokes `DtoValidator` before the controller.
  Query string casting remains a REST-specific hydration concern.
- MCP constructs tool DTOs from named JSON arguments and invokes the same
  validator before the tool. HTTP route middleware does not run inside tools.
- SchemaGen and MCP schema generation reflect the same DTO properties without
  exposing transport envelopes or middleware configuration as fields.

Email and Length validation therefore have the same runtime behavior in REST and
MCP. Validation raises ValidationException with code 422 and readonly field
errors, not JSON embedded in an exception message. REST exposes those errors as
a Problem Details `errors` extension on HTTP 422. MCP retains its JSON-RPC error
envelope and exposes the same fields under `error.data.errors`, with code 422
and message `Validation failed.`. An MCP validation error is not an HTTP 422
response from the `/mcp` endpoint; protocol replies remain ordinary JSON.

Generated TypeScript types and the current MCP input schemas are not complete
runtime validators: schema generation does not currently export Email/Length
constraints. Server-side validation remains authoritative. No new DTO fields or
schema formats are introduced by sharing validation.

## Hexagonal applications and non-goals

Application controllers and MCP tools are inbound adapters. They can translate
framework-facing exchange DTOs into application commands and call use cases.
Business code should not require Request, Response, Container, static tracing,
or Noas attributes. Applications own their business ports; PDO, HTTP clients, and
token implementations are outbound adapters wired at their composition root.

The framework does not provide a business domain, opaque auto-wiring, application
YAML/XML configuration, external PSR packages, or network service-mesh behavior.
controller/method HTTP middleware does not secure individual MCP tools. MCP
requires an authenticated request identity and an application-owned policy by
default. An explicitly configured separate policy may authorize anonymous
requests using a distinct marker; neither mode falls back to the other's policy.
MCP filters discovery and authorizes every invocation independently. Global
HTTP middleware still wraps the `/mcp` endpoint.

## Verification and migration

Tests use native PHP assertions grouped by component and behavior under
`tests/Unit/` and `tests/Integration/`. Each suite returns named test closures
to [tests/run.php](tests/run.php), which supports filtering by a test-name
substring. Shared fixtures and helpers belong in `tests/Fixtures/` and
`tests/bootstrap.php`; the isolated built-in HTTP server uses
`tests/http-server.php`.

Keep cases focused on observable behavior and public contracts. Tests should be
deterministic and independent, and must restore global/environment state and
clean temporary resources in `finally` blocks. Add regression coverage for bug
fixes, without introducing runtime dependencies or coupling tests to private
implementation details. Use `composer ci` (lint, PHPStan maximum level, tests).
Verify DTO validation parity, middleware order, error response decoration, and
reuse after failures. Verify PSR-4 with
`composer dump-autoload --optimize --strict-psr`.

Namespace migrations are breaking, without compatibility adapters. In particular,
consumers must use `Noas\Attribute`, `Noas\Middleware`, and
`Noas\Security\TokenVerifierInterface`. Skeleton, JWT, and OpenAPI changes belong
in their own repositories; Router remains `Noas\Kernel\Router`. HTTP error
consumers must adopt Problem Details instead of the former `error`/class-name
format. The former ErrorResponse factory has no compatibility alias.
