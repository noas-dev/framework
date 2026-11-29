# Noas — Manifest, Architecture, and Coding Rules

> **Context for AI assistants and developers (Claude, Cursor, Copilot, Gemini):**
> This document defines the coding principles for **Noas**. Read [ARCHITECTURE.md](../ARCHITECTURE.md) for component ownership and dependency boundaries. Every code generation, refactor, or feature addition must strictly follow these principles and boundaries.

---

## 1. Project History and DNA

- **Origin (2005):** Created after the release of PHP 5, *Noas PHP* defended a radical vision: pure object-oriented programming, autonomous code, no external library, and no hidden magic.
- **Renaissance (v2 / Noas):** Rebuilt from scratch for **PHP 8.4 through 8.6** with the blessing of the original creator, **Noas**. It is an API-first micro-framework designed for:
  - High-performance backends behind JS/TS frontends such as Next.js, Angular, and Vue.
  - In-memory persistent execution in **FrankenPHP worker mode**.
  - Native interoperability with AI agents through the **Model Context Protocol (MCP)**.

---

## 2. The Five Strict Rules

### Rule 1: Zero External Dependencies

- The `noas/framework` core must **never** depend on third-party packages.
- PHP extensions declared in `require` or `suggest` are allowed. `vendor/` must not contain third-party runtime dependencies.
- If a feature requires an external library, such as complex JWT support or Redis integration, it must live in an official extension such as `noas/*`, never in the core.

### Rule 2: Zero Magic ("Code as Truth")

- Do not use magic methods (`__call`, `__get`, `__set`), global static facades, YAML/XML configuration, or opaque auto-wiring.
- Use native PHP 8.4+ features: `declare(strict_types=1);`, `final readonly` classes, PHP Attributes (`#[Route]`, `#[Body]`, `#[Query]`, `#[McpTool]`, `#[UseMiddleware]`, `#[AuthUser]`), and explicit reflection.
- Keep all framework code under the `Noas\` namespace.

### Rule 3: Stateless and FrankenPHP Worker-Ready

- The application is instantiated once in memory and processes thousands of requests in a loop.
- Do not store user or request data in uncleared static properties or mutable singletons.
- Reset all request-scoped state in `finally` blocks, including HTTP context and tracer state.

### Rule 4: "One DTO, Three Outputs"

A single `final readonly` DTO PHP class must feed:

1. **REST API:** Declarative hydration and validation through attributes such as `#[Email]`, `#[Length]`, and `#[Body]`, and automatic `#[Query]` casting.
2. **TypeScript frontend:** Automatic `.ts` interfaces and `NoasApiRoutes` generation at `GET /api/_types.ts` for `@noas/client`.
3. **AI agents through MCP:** JSON-RPC 2.0 tool exposure at `POST /mcp` through `#[McpTool]`, including JSON Schema `inputSchema` generation.

Any DTO reflection or validation change in `Router.php` must remain synchronized with `SchemaGen.php` and `McpServer.php`.

### Rule 5: Cloud-Native and Mesh-Ready

- Networking infrastructure, including mTLS, load balancing, and service discovery, belongs to Kubernetes/Istio/Linkerd rather than framework code.
- The framework provides only standard hooks:
  - Native health probe at `GET /healthz`.
  - Zero-SDK OpenTelemetry OTLP/HTTP JSON export and W3C `traceparent` propagation through `OtelTracer` and `TracedPDOStatement`.
  - Lightweight real-time streaming through `SseStream` and PHP generators, never heavy asynchronous brokers such as Kafka or RabbitMQ.

---

## 3. Official Ecosystem

| Repository / Package | Role | Dependencies |
| :--- | :--- | :--- |
| `noas/framework` | Core: Router, DI Container, DTO hydration, TypeScript SchemaGen, MCP Server, telemetry, SSE, and native middleware | `php: ^8.4`, `ext-json`, `ext-mbstring` |
| `noas/skeleton` | Starter application with SQLite/PDO, authentication, CRUD, and Docker Compose using FrankenPHP and Jaeger | `noas/framework` |
| `noas/jwt` | Official HS256 JWT signing and verification extension implementing `TokenVerifierInterface` | `noas/framework` |
| `noas/openapi` | Official OpenAPI 3.1 / Swagger JSON generation extension | `noas/framework` |
| `@noas/client` | Typed TypeScript `fetch` and `EventSource` client generated from `NoasApiRoutes` | Zero npm runtime dependencies |

---

## 4. Core Structure

The current tree and dependency rules are maintained in
[ARCHITECTURE.md](../ARCHITECTURE.md#component-ownership), rather than duplicated
here. Router remains in `Noas\Kernel`; attributes use `Noas\Attribute`, native
middleware uses `Noas\Middleware`, shared DTO validation uses `Noas\Validation`,
and the token verification port uses `Noas\Security`.

---

## 5. Coding and Testing Standards

- Keep the entire `src/` core concise and readable, ideally under approximately 800 lines of code.
- Every new feature or bug fix must include focused native PHP `assert()` coverage in the appropriate `tests/Unit/` or `tests/Integration/` suite, which is loaded by `tests/run.php`.
- Keep tests deterministic and independent; restore global/environment state and clean temporary resources in `finally` blocks. Prefer observable behavior and public contracts over private implementation details.
- PHP files must start with `declare(strict_types=1);`.
- Prefer `final readonly` classes, native attributes, explicit constructor promotion, and explicit reflection.
- Run `composer ci`, which executes linting, PHPStan level max, and the native test suite.
- Before a release, verify PHP 8.4, 8.5, and 8.6 compatibility, GitHub CodeQL, and Trivy container scanning.

---

## 6. Compatibility Reminder

> “Work on **Noas**, a PHP 8.4–8.6 API-first micro-framework. Read the instructions in `.github/copilot-instructions.md` before coding. Preserve zero third-party runtime dependencies, FrankenPHP worker-mode statelessness, and synchronization between REST, TypeScript through `SchemaGen`, and MCP through `McpServer`. Keep the core minimal.”
