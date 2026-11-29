# middleware-pipeline Specification

## Purpose

Define explicit HTTP middleware composition and request-scoped data propagation without cross-request state in persistent workers.

## Requirements

### Requirement: Typed middleware contract
Middleware SHALL accept an immutable request and a callable taking a request and returning a response, and SHALL return a response. It SHALL be able to forward a modified request, compose response headers, or short-circuit without invoking downstream handlers.

#### Scenario: Attribute propagation
- **WHEN** middleware forwards a request copied with a correlation attribute
- **THEN** later middleware and the route handler see that attribute
- **AND** the original input request remains unchanged

#### Scenario: Short-circuit
- **WHEN** middleware returns a rejection response without calling the next handler
- **THEN** later middleware and the controller are not executed
- **AND** earlier middleware can still compose the rejection response

### Requirement: Deterministic scope order
Global middleware SHALL execute in registration order before controller middleware and then method middleware in attribute declaration order. Response processing SHALL unwind in reverse order. The middleware attribute SHALL be repeatable on classes and methods and support explicit constructor arguments.

#### Scenario: All middleware scopes
- **WHEN** two globals, two controller attributes, and two method attributes wrap a route
- **THEN** entry order is G1, G2, C1, C2, M1, M2, handler
- **AND** exit order is M2, M1, C2, C1, G2, G1

#### Scenario: Explicit attribute arguments
- **WHEN** a method middleware attribute specifies named constructor arguments
- **THEN** those arguments configure that middleware execution without modifying configuration for other routes

#### Scenario: Constructor defaults without explicit arguments
- **WHEN** a middleware such as JsonBodyLimitMiddleware is resolved without explicit constructor arguments
- **THEN** the container uses declared optional scalar defaults instead of rejecting those parameters
- **AND** required scalar parameters still require explicit configuration

### Requirement: Application-wide global coverage
Global middleware SHALL wrap ordinary routes, health checks, TypeScript generation, MCP HTTP requests, unknown routes, and application-generated error responses after successful request capture, unless earlier middleware short-circuits. Controller and method middleware SHALL apply only to their matched REST route, not to individual MCP tool calls.

#### Scenario: Infrastructure endpoint
- **WHEN** global middleware adds a response header and a health or TypeScript request is handled
- **THEN** the response contains that header without executing unrelated controller middleware

#### Scenario: Route failure
- **WHEN** a route throws a validation error or an unknown path is requested
- **THEN** global response middleware still receives the corresponding error response

#### Scenario: CORS preflight short-circuit
- **WHEN** the first global CORS middleware handles OPTIONS
- **THEN** later global middleware, route matching, and controller/method middleware are not executed

### Requirement: Native middleware data and headers
Authentication SHALL pass verified claims through request attributes for authenticated-parameter injection and use Noas\Security\TokenVerifierInterface as its verification port. Authentication failures, oversized bodies, and rate limits SHALL retain their existing status codes and relevant response headers without direct HTTP emission. Native middleware SHALL use Noas\Http\ProblemDetails for exception-backed errors without depending on Kernel pipeline orchestration.

#### Scenario: Missing or invalid bearer header
- **WHEN** a protected route receives no bearer header or an invalid token
- **THEN** it returns status 401 with the applicable bearer challenge and does not invoke the controller

#### Scenario: Authenticated user injection
- **WHEN** a valid bearer token resolves to claims accepted by an authenticated-user DTO
- **THEN** the controller receives that identity through request-scoped attribute injection

#### Scenario: Body limit rejection
- **WHEN** the raw body exceeds the configured byte limit
- **THEN** the response is 413 and downstream handlers do not execute

#### Scenario: Rate limit rejection
- **WHEN** a client's configured rate limit is exceeded
- **THEN** the response is 429 with retry-after and rate-limit metadata

### Requirement: Worker-local isolation
Request, identity, route captures, response headers, and pipeline execution state SHALL NOT be stored in shared controller, middleware, application, or container properties. Deliberate rate-limit counters SHALL remain separate from request identity and execution state.

#### Scenario: Reuse after success and failure
- **WHEN** the same application handles an authenticated request, a failing request, and then an anonymous request
- **THEN** the final request sees no prior claims, route captures, or request-specific response headers
