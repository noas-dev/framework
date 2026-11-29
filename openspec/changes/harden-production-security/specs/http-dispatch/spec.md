# Spec Delta

## MODIFIED Requirements

### Requirement: Infrastructure endpoints
GET /healthz SHALL return the existing 200 healthy or 503 unhealthy JSON. GET /api/_types.ts SHALL return generated TypeScript as text. POST /mcp SHALL require authenticated identity and an application authorization policy by default; an application MAY explicitly configure a separate policy for anonymous access. It SHALL return the existing JSON-RPC serialization without double encoding. All SHALL use the same request/response boundary and global middleware.

#### Scenario: Health checks
- **WHEN** all health checks pass, or one returns false or throws
- **THEN** the response is respectively 200 with `{"status":"ok"}` or 503 with `{"status":"unhealthy"}`

#### Scenario: TypeScript endpoint
- **WHEN** GET /api/_types.ts is handled
- **THEN** the response has a text content type and the generated interfaces and NoasApiRoutes rather than a JSON string

#### Scenario: MCP methods
- **WHEN** an authenticated and authorized POST /mcp carries initialize, tools/list, or a valid tools/call request
- **THEN** the response body contains the existing JSON-RPC result object and preserves its id and DTO-derived tool schemas

#### Scenario: Malformed MCP JSON
- **WHEN** an authenticated POST /mcp carries malformed JSON
- **THEN** the parsing failure becomes an explicit application error response rather than escaping the HTTP lifecycle or returning a success result

#### Scenario: Unauthenticated MCP request
- **WHEN** POST /mcp lacks an authenticated identity and anonymous access is not configured
- **THEN** access is denied explicitly without invoking a tool

#### Scenario: Explicit anonymous MCP request
- **WHEN** POST /mcp lacks an authenticated identity and an anonymous policy is configured
- **THEN** the request uses the anonymous policy and only its authorized tools are discoverable or callable

#### Scenario: Invalid authentication
- **WHEN** authentication middleware rejects credentials or supplies an invalid identity
- **THEN** the request is not downgraded to anonymous and no tool is invoked

#### Scenario: Missing MCP policy
- **WHEN** POST /mcp has an authenticated identity but no authorization policy is configured
- **THEN** access is denied explicitly without exposing or invoking tools
