# http-dispatch Specification

## Purpose

Define typed HTTP dispatch and preserve the framework's application endpoints, DTO contracts, streaming, and persistent-worker lifecycle.

## Requirements

### Requirement: Typed dispatch and convenience entrypoint
Routing SHALL accept a request and return a response. Ordinary controller DTO/array/scalar results SHALL be JSON encoded, explicit responses SHALL retain their status/body/headers, and SSE results SHALL remain streaming bodies. A globals-based convenience entrypoint SHALL handle and send one current request.

#### Scenario: DTO-returning route
- **WHEN** a matched route returns a DTO
- **THEN** dispatch returns status 200 and its JSON representation without emitting output

#### Scenario: Explicit response
- **WHEN** a route returns an explicit response with status 202 and a custom header
- **THEN** dispatch preserves that status and header without JSON-encoding the response envelope

#### Scenario: No matching route
- **WHEN** no route matches the request method and path
- **THEN** application handling returns status 404 with an RFC 9457 Problem Details body

### Requirement: Problem Details HTTP errors
HTTP exception failures SHALL use Noas\Http\ProblemDetails and media type application/problem+json, with type about:blank, a reason-phrase title, status equal to the HTTP response status, and detail. Exception codes 400-599 SHALL be preserved and other codes mapped to 500. All 5xx details SHALL be generic and the original exceptions SHALL be logged using native PHP error_log. PHP class names and traces SHALL NOT be exposed in HTTP error bodies.

#### Scenario: Explicit client failure
- **WHEN** a route or middleware reports a client exception with status 401, 404, 413, 422, or 429
- **THEN** the response uses application/problem+json and matching HTTP/body status
- **AND** its type is about:blank, its title describes the status, and its detail retains the public message

#### Scenario: Unrecognized status code
- **WHEN** an exception uses an unrecognized status within the 400-599 range
- **THEN** its HTTP/body status is preserved and its title is Client Error or Server Error

#### Scenario: Internal diagnostics remain server-side
- **WHEN** an exception maps to a 5xx HTTP status
- **THEN** the original exception is logged and the response contains only a generic detail, not the exception class, trace, or private message

#### Scenario: Outer response decoration
- **WHEN** an exception-backed response passes through CORS, authentication, or rate-limit response composition
- **THEN** its problem body and media type are preserved alongside the applicable policy headers

### Requirement: REST DTO and argument compatibility
REST SHALL preserve body DTO validation, query DTO casting/defaults, dynamic path argument injection, and authenticated-user injection. Invalid input SHALL remain explicit errors rather than silently hydrating an empty successful DTO.

#### Scenario: Body validation and query casting
- **WHEN** a valid body is submitted or a query supplies string values for integer and boolean DTO fields
- **THEN** REST retains the existing hydration, validation, casting, and defaults

#### Scenario: Invalid body values
- **WHEN** an email validation constraint fails
- **THEN** the application returns status 422 with a Problem Details errors extension containing structured field validation messages

#### Scenario: Malformed or wrong-shaped body
- **WHEN** a body contains malformed JSON, a scalar instead of constructor data, or a value incompatible with a DTO field type
- **THEN** the application returns a Problem Details response under its existing exception/status mapping without exposing internal 5xx diagnostics
- **AND** the controller is not invoked

### Requirement: Synchronized DTO discovery
Transport and middleware changes SHALL NOT alter DTO fields or their discovery in REST, generated TypeScript routes/interfaces, or MCP input schemas. Middleware attributes SHALL control HTTP execution only and SHALL NOT become DTO fields or tool-schema properties.

#### Scenario: One DTO across outputs
- **WHEN** a controller uses a DTO for a REST route and an exposed MCP tool and carries middleware attributes
- **THEN** REST still hydrates that DTO, TypeScript still describes its fields and route request type, and MCP still describes the same input properties
- **AND** transport envelopes and middleware configuration do not appear as DTO input fields

### Requirement: Shared runtime DTO validation
REST body/query DTOs and MCP tool DTOs SHALL use the same property-attribute validator before controller invocation. Existing Email/Length rules and field-error details SHALL be preserved. TypeScript and MCP schema generation SHALL retain their current fields and formats; static contracts SHALL NOT replace runtime validation.

#### Scenario: Invalid shared DTO
- **WHEN** REST and MCP receive equivalent DTO input violating Email, Length, or both
- **THEN** neither invokes the controller and both report the same validation details
- **AND** REST uses HTTP 422 while MCP uses its JSON-RPC error envelope with code 422 and the original request id
- **AND** REST errors and MCP error.data.errors contain the same field errors, with message/detail Validation failed. rather than JSON embedded in a message

#### Scenario: Valid input after rejected tool calls
- **WHEN** reused REST and MCP handlers receive valid DTO input after validation failures
- **THEN** both invoke the controller successfully without retaining earlier field errors

### Requirement: Infrastructure endpoints
GET /healthz SHALL return the existing 200 healthy or 503 unhealthy JSON. GET /api/_types.ts SHALL return generated TypeScript as text. POST /mcp SHALL return the existing JSON-RPC serialization without double encoding. All SHALL use the same request/response boundary and global middleware.

#### Scenario: Health checks
- **WHEN** all health checks pass, or one returns false or throws
- **THEN** the response is respectively 200 with `{"status":"ok"}` or 503 with `{"status":"unhealthy"}`

#### Scenario: TypeScript endpoint
- **WHEN** GET /api/_types.ts is handled
- **THEN** the response has a text content type and the generated interfaces and NoasApiRoutes rather than a JSON string

#### Scenario: MCP methods
- **WHEN** POST /mcp carries initialize, tools/list, or a valid tools/call request
- **THEN** the response body contains the existing JSON-RPC result object and preserves its id and DTO-derived tool schemas

#### Scenario: Malformed MCP JSON
- **WHEN** POST /mcp carries malformed JSON
- **THEN** the parsing failure becomes an explicit application error response rather than escaping the HTTP lifecycle or returning a success result

### Requirement: Request lifecycle and telemetry cleanup
Each request SHALL release request-scoped tracing state in a finally boundary on success, short-circuit, capture or initialization failure, and streaming emission failure. Traceparent headers SHALL remain response-scoped. HTTP telemetry SHALL retain the committed status when output has started; emission failures SHALL remain explicit without corrupting the response.

#### Scenario: Reused worker after failures
- **WHEN** a worker handles an error or a throwing stream producer and then handles another request
- **THEN** tracing state from the earlier request is cleared and the later response contains no prior request headers or identity

#### Scenario: Stream response lifecycle
- **WHEN** a streaming route produces events and a response middleware adds headers
- **THEN** those headers are emitted before events and telemetry remains active during streaming

#### Scenario: Failure before request capture completes
- **WHEN** request capture fails before a request value exists
- **THEN** the outer HTTP boundary produces an explicit mapped error response and guarantees tracing cleanup
- **AND** it does not invoke request-based middleware with fabricated input

#### Scenario: Stream fails after headers are committed
- **WHEN** a producer throws after a streaming response has committed headers
- **THEN** the failure is surfaced and tracing state is cleared
- **AND** the committed HTTP status is not rewritten and no JSON error body is appended to the stream

### Requirement: Deliberate public API migration
The published API SHALL retain Noas\Kernel\Router, group native middleware and their interface under Noas\Middleware, group all attributes in individual Noas\Attribute files, and expose Noas\Security\TokenVerifierInterface independently of HTTP. Documentation SHALL identify removed middleware/attribute/token-verifier imports and the process-to-handle migration. Legacy aliases, adapters, and overloads SHALL NOT be provided.

#### Scenario: Consumer migration
- **WHEN** a consumer retains its Router import, updates its middleware/interface/attribute imports, and implements the typed middleware method
- **THEN** its explicit middleware configuration works with the new API
- **AND** documentation identifies skeleton imports/bindings, JWT token-verifier imports, and OpenAPI middleware/attribute imports and reflection as migration requirements
