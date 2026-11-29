# cors-policy Specification

## Purpose

Define configurable native CORS behavior for ordinary HTTP responses and bodyless preflight responses across the application.

## Requirements

### Requirement: Explicit CORS configuration
CORS SHALL support allowed origins, methods, headers, credentials, and nonnegative max age. Defaults SHALL preserve wildcard origins and the current advertised method/header lists, with credentials disabled. Credentialed wildcard-origin configuration and invalid configuration types SHALL be rejected explicitly.

#### Scenario: Default policy
- **WHEN** CORS is registered with default configuration
- **THEN** eligible responses advertise wildcard origin, GET/POST/PUT/PATCH/DELETE/OPTIONS, and Content-Type/Authorization/X-Request-Id/traceparent
- **AND** they do not advertise credential support

#### Scenario: Invalid credentials policy
- **WHEN** wildcard origins are configured together with credential support
- **THEN** configuration fails explicitly rather than emitting the invalid wildcard/credentials combination

#### Scenario: Invalid configuration values
- **WHEN** a policy receives a negative max age, non-string list entries, or values with header line breaks
- **THEN** configuration fails explicitly without emitting CORS headers

### Requirement: Origin-specific response composition
For an allowed origin, CORS SHALL add the configured allow headers and credentials policy while preserving downstream status, body, and unrelated headers. Every response under an explicit-origin policy SHALL vary by Origin, including disallowed or absent origins, without discarding existing Vary tokens or weakening Vary: *. Disallowed origins SHALL receive no access-control allow headers.

#### Scenario: Allowed credentialed origin
- **WHEN** an origin exactly matches an explicit allowed origin and credentials are enabled
- **THEN** the response advertises that origin and credentials true
- **AND** Vary includes Origin and any preexisting downstream tokens

#### Scenario: Disallowed origin
- **WHEN** an origin is not in the explicit allow list
- **THEN** ordinary routing continues without access-control allow headers
- **AND** Vary includes Origin unless Vary is already *

#### Scenario: Missing origin
- **WHEN** an ordinary request has no Origin header
- **THEN** routing continues unchanged
- **AND** wildcard defaults retain the existing wildcard response behavior, while an explicit-origin policy does not invent an origin
- **AND** an explicit-origin policy still varies the response by Origin

#### Scenario: Existing wildcard variation
- **WHEN** an explicit-origin policy decorates a response with Vary: *
- **THEN** Vary remains * rather than being narrowed to Origin

### Requirement: Bodyless OPTIONS handling
CORS SHALL short-circuit OPTIONS before route matching with status 204 and an empty body. Allowed preflights SHALL advertise configured methods, headers, max age, origin, and applicable credentials. Requested methods and headers SHALL NOT be reflected beyond the configured policy.

#### Scenario: Allowed preflight on an unregistered path
- **WHEN** OPTIONS targets an unregistered path with an allowed origin and supported requested method/headers
- **THEN** the response is 204 with an empty body and the configured CORS headers and max age
- **AND** the route handler is not invoked

#### Scenario: Unsupported requested method or header
- **WHEN** a preflight requests a method or header outside the configured lists
- **THEN** the 204 response does not grant that unsupported method or header

#### Scenario: Disallowed-origin preflight
- **WHEN** OPTIONS includes an origin outside the explicit allowed list
- **THEN** the response is 204 with an empty body and no access-control allow headers
- **AND** Vary includes Origin unless Vary is already *

#### Scenario: OPTIONS without preflight headers
- **WHEN** OPTIONS has no Origin or Access-Control-Request-Method headers
- **THEN** it still returns a bodyless 204, preserving the previous OPTIONS short-circuit behavior

### Requirement: CORS isolation on errors
CORS SHALL compose headers on application error responses as well as successful responses and SHALL NOT retain origin decisions across requests.

#### Scenario: Failure and subsequent different origin
- **WHEN** an allowed-origin request fails and the same application later handles a disallowed-origin request
- **THEN** the first error response has its permitted CORS headers and the second response inherits none of them
