# http-exchange Specification

## Purpose

Define immutable HTTP exchanges that can be inspected without emitting output and safely reused within a persistent worker.

## Requirements

### Requirement: Immutable request values
Requests SHALL expose method, path, lowercase string-valued headers, query data, raw body, and request-local attributes. Header lookup SHALL be case-insensitive. Attribute replacement SHALL return a new request without changing the original or its other fields.

#### Scenario: Replace an attribute independently
- **WHEN** a request with an existing identity attribute is copied with a replacement identity
- **THEN** the new request contains the replacement and the original retains its identity
- **AND** method, path, headers, query, and raw body remain equal

#### Scenario: Mixed-case and missing headers
- **WHEN** a request is constructed with an `Authorization` header and queried using `AUTHORIZATION` and an absent header name
- **THEN** storage uses `authorization`, the first lookup returns its value, and the absent lookup returns null

#### Scenario: Direct mutation is prohibited
- **WHEN** a caller attempts to replace a request property or an entry of its attributes array
- **THEN** mutation is rejected and the request remains unchanged

### Requirement: Globals boundary
The globals factory SHALL capture the current request once, including HTTP and content headers, query, raw body, uppercase method, and the URI path without its query string. Missing method and URI SHALL default to GET and /. It MUST NOT retain data from previous requests.

#### Scenario: Capture a URI with query data
- **WHEN** the environment contains POST, `/items?page=2`, HTTP authorization, content type, and query page `2`
- **THEN** the request has method POST, path `/items`, normalized headers, and the current query data

#### Scenario: Minimal environment
- **WHEN** method, URI, and HTTP headers are absent
- **THEN** capture produces GET, /, and empty headers without inventing an identity

#### Scenario: Capture failure
- **WHEN** reading the incoming request body fails
- **THEN** capture raises an explicit error rather than substituting a successful empty body

### Requirement: Immutable response composition
Responses SHALL expose body, status defaulting to 200, and string-valued headers. JSON construction SHALL encode data and add a JSON content type. Header composition SHALL return a new response, preserve body/status, and replace same-name headers case-insensitively.

#### Scenario: Compose response headers
- **WHEN** a JSON response with status 201 is copied with a lowercase content-type replacement and an additional header
- **THEN** the copy has one effective content-type header, the added header, the original body, and status 201
- **AND** the original response is unchanged

#### Scenario: Unencodable JSON
- **WHEN** JSON construction receives data that cannot be encoded
- **THEN** it raises an explicit encoding error rather than returning an empty successful response

#### Scenario: Direct response mutation
- **WHEN** a caller attempts to change a response property or its headers array
- **THEN** mutation is rejected without changing the response

### Requirement: Explicit response emission
Constructing or handling a response SHALL NOT emit headers or body. Sending SHALL apply its status and headers before emitting its string body or lazily consuming its SSE body. A 204 response SHALL emit no body.

#### Scenario: Handle without sending
- **WHEN** a handler returns a response without invoking emission
- **THEN** no HTTP output is produced and its status, body, and headers remain inspectable

#### Scenario: Lazy stream
- **WHEN** a streaming response is handled and subsequently sent
- **THEN** its producer starts only during send, event framing is preserved, and stream data is not buffered into a JSON string
