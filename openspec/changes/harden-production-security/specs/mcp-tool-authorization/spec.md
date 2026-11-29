# Spec Delta

## Purpose

Protect MCP tool discovery and invocation using request-local authenticated identity or explicitly enabled anonymous access, with application-owned authorization.

## ADDED Requirements

### Requirement: Authenticated MCP identity
By default, MCP processing SHALL require an explicitly authenticated identity supplied for the current request. Authentication mechanisms SHALL be interchangeable and SHALL NOT require JWT. A malformed supplied identity SHALL be rejected before tool execution and SHALL NOT be downgraded to anonymous.

#### Scenario: Missing authentication
- **WHEN** a caller sends an MCP request without an authenticated identity and anonymous access is not configured
- **THEN** access is rejected explicitly and no tool is invoked

#### Scenario: Alternative authentication mechanism
- **WHEN** an application authenticates an identity using a non-JWT mechanism
- **THEN** the same MCP authorization contract can evaluate that identity

### Requirement: Explicit anonymous MCP access
An application MAY explicitly enable anonymous access by configuring a separate anonymous policy. Anonymous requests SHALL use a distinct marker, not an authenticated identity, and SHALL NOT reuse the authenticated policy. Authentication middleware remains responsible for rejecting invalid credentials; anonymous mode SHALL NOT claim to detect every credential format or provide automatic rate limiting.

#### Scenario: Anonymous access enabled
- **WHEN** a request has no authenticated identity and the application configures an anonymous policy
- **THEN** MCP uses the anonymous marker and that policy to determine which tools may be discovered and invoked

#### Scenario: Invalid identity
- **WHEN** an authentication component supplies an invalid identity
- **THEN** the request is rejected rather than being treated as anonymous

#### Scenario: Rejected credentials
- **WHEN** authentication middleware rejects credentials
- **THEN** MCP is not invoked and the request is not retried as anonymous

### Requirement: Application-owned authorization policy
The application SHALL supply a policy with distinct discovery and invocation decisions for the selected authenticated or anonymous mode. Missing policy, denial, invalid policy responses, or policy failures SHALL fail closed. No direct MCP entrypoint SHALL bypass the explicit identity or anonymous marker and policy checks.

#### Scenario: Unconfigured policy
- **WHEN** an authenticated caller requests tools without a configured policy
- **THEN** access is denied and no tool is exposed or invoked

#### Scenario: Policy failure
- **WHEN** the configured policy fails or returns an invalid decision
- **THEN** access is denied explicitly without exposing secrets or internal exception details

#### Scenario: Direct server invocation
- **WHEN** a caller invokes the MCP server without an identity or anonymous marker, or without the corresponding policy
- **THEN** the server rejects the request rather than bypassing authorization

#### Scenario: No policy crossover
- **WHEN** an authenticated request has no authenticated policy or an anonymous request has no anonymous policy
- **THEN** the other mode's policy is not used as a fallback

### Requirement: Authorized tool discovery
Tool discovery SHALL return only tools the policy allows the current identity to discover. Discovery permission SHALL be evaluated separately from argument-sensitive invocation permission.

#### Scenario: Different identities
- **WHEN** two authenticated identities have different tool discovery permissions
- **THEN** each receives only its own permitted tools and their existing schemas

#### Scenario: Argument-sensitive policy
- **WHEN** permission to execute a tool depends on call arguments
- **THEN** discovery does not infer a future invocation decision from absent arguments

### Requirement: Authorized tool invocation
Every tool call SHALL be authorized for the current identity, tool name, and supplied arguments before controller execution. A hidden tool SHALL NOT be callable merely because its name is known.

#### Scenario: Hidden tool called by name
- **WHEN** an identity calls an undiscoverable or unauthorized tool by name
- **THEN** the call is denied explicitly and the controller is not invoked

#### Scenario: Anonymous tool permissions
- **WHEN** the anonymous policy permits one tool and denies another
- **THEN** anonymous discovery exposes only the permitted tool and direct calls to the denied tool do not invoke its controller

#### Scenario: Arguments change permission
- **WHEN** the same identity is permitted to call a tool with one argument set but denied another
- **THEN** only the permitted call invokes the controller

#### Scenario: Invalid request data
- **WHEN** an authenticated caller sends malformed JSON or invalid tool argument types
- **THEN** the request fails explicitly without invoking a controller or bypassing authorization

### Requirement: Request-local security state
Authenticated identities, anonymous markers and authorization decisions SHALL remain local to each request and SHALL NOT be retained by shared MCP servers, controllers, containers, or framework policy orchestration. Denial diagnostics SHALL NOT include credentials or private arguments.

#### Scenario: Reused worker after denial
- **WHEN** a worker handles an authorized call, a denied call, and a call from another identity
- **THEN** each decision uses only its own identity and arguments without inheriting prior permissions

### Requirement: Unchanged DTO contracts
MCP security configuration and identity SHALL NOT become DTO fields. REST hydration and validation, generated TypeScript fields, and MCP input schemas SHALL retain their existing shared DTO behavior.

#### Scenario: Same DTO across transports
- **WHEN** a DTO is used by REST and an authorized MCP tool
- **THEN** REST validation, generated TypeScript fields, and the MCP input schema remain synchronized without security metadata as DTO input
