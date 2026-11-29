# Spec Delta

## Purpose

Resolve client addresses for rate limiting only through explicitly trusted proxy hops, preventing client-supplied forwarding headers from defining identity.

## ADDED Requirements

### Requirement: Explicit trusted proxies
Forwarded client addresses SHALL be ignored unless the immediate peer is explicitly trusted. The trust set SHALL default to empty and SHALL accept explicit IPv4 and IPv6 addresses or CIDR ranges. Invalid trust configuration SHALL fail explicitly.

#### Scenario: Spoofed header from a direct client
- **WHEN** an untrusted immediate peer sends a forged X-Forwarded-For header
- **THEN** the rate limiter uses the immediate peer rather than the supplied header

#### Scenario: Invalid trusted network
- **WHEN** an application configures an invalid address or CIDR range
- **THEN** configuration fails explicitly rather than trusting that range

### Requirement: Trusted chain resolution
When the immediate peer is trusted, the framework SHALL examine forwarded hops from nearest to farthest, skip only explicitly trusted hops, and select the first untrusted valid address. Malformed or ambiguous chains, a missing header, or a chain with no untrusted address SHALL fall back to the immediate peer.

#### Scenario: Untrusted client before trusted proxies
- **WHEN** a trusted immediate peer supplies a valid chain containing a client followed by trusted proxies
- **THEN** the first untrusted address encountered from the peer side identifies the client

#### Scenario: Spoofed prefix
- **WHEN** a client prepends a forged address before its own address in a chain ending at trusted proxies
- **THEN** the actual first untrusted hop is selected instead of the forged prefix

#### Scenario: Missing or malformed header
- **WHEN** a trusted peer supplies no forwarded header or a malformed chain
- **THEN** the immediate peer is used without accepting any untrusted header fragment

#### Scenario: IPv6 chain
- **WHEN** a trusted IPv6 proxy supplies a valid chain containing an untrusted IPv6 client
- **THEN** the client address is resolved using the same trust rules as IPv4
