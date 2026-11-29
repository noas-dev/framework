# Spec Delta

## MODIFIED Requirements

### Requirement: Globals boundary
The globals factory SHALL capture the current request once, including HTTP and content headers, query, raw body, uppercase method, and the URI path without its query string. Missing method and URI SHALL default to GET and /. It MUST NOT retain data from previous requests. Body capture SHALL enforce a configurable positive byte limit, defaulting to 1,048,576 bytes, during reading rather than after buffering.

#### Scenario: Capture a URI with query data
- **WHEN** the environment contains POST, `/items?page=2`, HTTP authorization, content type, and query page `2`
- **THEN** the request has method POST, path `/items`, normalized headers, and the current query data

#### Scenario: Minimal environment
- **WHEN** method, URI, and HTTP headers are absent
- **THEN** capture produces GET, /, and empty headers without inventing an identity

#### Scenario: Capture failure
- **WHEN** reading the incoming request body fails
- **THEN** capture raises an explicit error rather than substituting a successful empty body

#### Scenario: Body at the configured limit
- **WHEN** the raw body contains exactly the configured number of bytes
- **THEN** capture succeeds and preserves the complete body

#### Scenario: Oversized body without a trustworthy length header
- **WHEN** the body exceeds the configured limit even if Content-Length is missing or inaccurate
- **THEN** capture stops after detecting the excess without buffering the rest
- **AND** the application boundary returns HTTP 413 Problem Details without invoking request middleware on fabricated input

#### Scenario: Invalid body limit
- **WHEN** the configured capture limit is not a positive byte count
- **THEN** configuration fails explicitly rather than disabling the limit silently

#### Scenario: Cleanup after oversized capture
- **WHEN** a reused worker rejects an oversized body and subsequently handles a valid request
- **THEN** tracing and request state from the failed capture do not leak into the next request
