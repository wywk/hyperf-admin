# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.12.0] - 2026-12-03

### Changed

- Upgraded `relay-php/relay` to v1.10.0. RAG vectorization now uses relay's `OpenAICompatibleEmbedder` (`RelayFactory::embedder()`) instead of a hand-written Guzzle call: typed provider exceptions (401/429/5xx mapped like the chat channels), responses reordered by upstream `index` automatically, empty batches skip the HTTP call entirely, and the shared pooled Guzzle client is reused. Added an optional `ai_embedding_dimensions` config for models that support output dimension reduction (text-embedding-3, bge-m3).

## [1.11.0] - 2026-12-03

### Added

- Upgraded `relay-php/relay` to v1.7.3. RAG retrieval now goes through relay's `CachedRetriever`: queries are normalized (trim / full-width / lowercase, plus configurable synonyms) before cache-key generation, so near-duplicate questions no longer repeat embedding or knowledge-base lookups. Default store is `hyperf` (follows `config/cache.php`, shared across Swoole workers); `array`, `redis` and full config arrays are also supported. Reindexing invalidates cached entries, and the knowledge-base card shows hit / miss / hit-rate stats.

### Fixed

- The Hyperf cache store is now wired with the injected DI container instead of relying on a global `ApplicationContext`, so retrieving services works during test / CLI bootstrapping as well.

## [1.10.0] - 2026-12-02

### Added

- AI answer citations are now clickable: new `GET /ai/rag/doc` endpoint returns the full text of a whitelisted doc (`docs/*.md`, `README*.md`, path traversal blocked). The chat panel renders each source as a link that opens a drawer showing the numbered document text, auto-scrolled to and highlighting the cited line.

### Fixed

- Slow / "network error" AI requests: tool-calling loop raised from 2 to 3 rounds with the final round sent without tools, forcing the model to summarize collected tool results instead of exhausting rounds and falling back to a placeholder answer. Redis connection pool `heartbeat` set to 30s so idle connections are kept alive instead of failing with read errors after server-side idle disconnect. Frontend AI endpoints (`aiChat`, RAG reindex, codegen) now use a dedicated 120s timeout instead of the global 15s one.

## [1.9.0] - 2026-12-02

### Added

- Upgraded `relay-php/relay` to v1.5.0. All AI chat requests (plain text and built-in tools) now go through the relay gateway: the hand-written Guzzle function-calling implementation in `AiService` was removed in favor of relay v1.1 `Tool`/`ToolCall` support, so tool calls gain the same retry / fallback chain, structured logs and token stats. Added optional exponential backoff with jitter (`ai_retry_strategy=exponential` plus `ai_retry_*` config), outbound redaction via `RedactionMiddleware` (`ai_redaction_enabled`, scrubs phone/email/Chinese ID), and history trimming via `MessageWindow` (`ai_context_max_tokens`, keeps system messages and tool call/result pairs intact). HTTP 429 `Retry-After` and typed provider exceptions from relay are honored automatically.

### Fixed

- `ModelOverrideProvider` now also forwards the `tools` / `toolChoice` fields on v1.5's `ChatRequest`, so tool calls keep their tool definitions when falling back to a backup model.

## [1.8.0] - 2026-12-01

### Added

- Upgraded `relay-php/relay` to v1.0.0 (stable API, PHP 7.4+). Added an optional Anthropic (Claude Messages protocol) provider as a third fallback channel (`ai_anthropic_base_url` / `ai_anthropic_api_key` / `ai_anthropic_model`), enabling cross-protocol fallback alongside OpenAI-compatible providers. Registered `onRetry` / `onFallback` hooks to surface retry and fallback events into structured logs for observability.

### Fixed

- `ModelOverrideProvider` now forwards the `jsonSchema` field on v1.0's `ChatRequest`, so structured output (AI codegen) keeps its JSON Schema when it falls back to a backup model.

## [1.7.0] - 2026-12-01

### Changed

- Upgraded `relay-php/relay` to v0.5.0 (PHP 7.4+, API backward compatible). AI code generation now uses relay's JSON Schema structured output (`chatJson`) instead of hand-written function calling, gaining client-side validation, bad-JSON retry and provider fallback on the gateway chain. Added optional circuit breaker config (`ai_circuit_threshold` / `ai_circuit_reset_ms`) to trip and probe failing providers.

## [1.6.0] - 2026-12-01

### Added

- Persistent AI chat history: each user now has multiple saved conversations (`ai_chat_sessions` + `ai_chat_messages` tables), with new / switch / rename / delete and full message history. Conversations are strictly isolated per user; messages (role, content, tool usage, RAG sources) are saved after a successful reply. The chat panel shows a conversation picker above the message list.
- Markdown rendering in AI chat bubbles: `**bold**` and inline `` `code` `` now render properly with HTML escaping for safety.

## [1.5.0] - 2026-12-01

### Added

- Integrated `relay-php/relay` as an optional LLM gateway for plain-text AI chat (`ai_gateway_enabled`): built-in retry with linear backoff, provider fallback chain and structured logs (`relay.chat.ok` / `relay.chat.retry`), plus token usage. Function calling, AI code generation and RAG embeddings remain on the existing implementation.
- Optional fallback model config (`ai_fallback_base_url` / `ai_fallback_api_key` / `ai_fallback_model`) for the relay fallback chain, with a model-id override decorator for cross-provider fallback.

## [1.4.1] - 2026-12-01

### Fixed

- AI assistant page 404: extracted reusable `AiPanel` component and added a dedicated `/tool/ai` page so the sidebar menu no longer leads to a missing route
- Dashboard chart styling: axis/grid colors now follow the active light/dark theme, and the user-role pie chart is centered with a scrollable bottom legend so labels no longer overlap the slices
- Dashboard "my permissions" section replaced the flat 110-item tag wall with a permission-tree view filtered to the current account
- Sidebar menu scrolling: the menu area now scrolls when items overflow the viewport, with a more visible scrollbar
- Permission and department tree tables: increased indentation and added a `└─` guide prefix to child rows for clearer hierarchy

## [1.4.0] - 2026-11-30

### Added

- AI code generation: describe a CRUD module in natural language, the model fills a strict field-metadata schema via forced function calling (never emits raw code), then preview DDL + generated files before confirmation; server-side whitelist validation, table creation via generator's idempotent templates, menu/button permissions auto-registered (requires `ai_codegen_enabled` + `gen.create`)
- RAG document search: chunk project Markdown, embed via OpenAI-compatible `/embeddings` into `ai_doc_chunks` table, cosine-similarity retrieval with cited sources (file + heading); incremental reindex by content hash, keyword-search fallback when RAG disabled

## [1.3.0] - 2026-11-30

### Added

- WebAuthn / Passkeys login: register and authenticate platform credentials (fingerprint / FaceID / hardware keys) via in-house CBOR decoder and ES256/RS256 signature verification, strict origin / challenge / rpIdHash / signCount checks against phishing and cloning; login-page passkey entry and profile bind/unbind management
- Visual workflow designer: node graph editor with approval / countersign / or-sign / CC / condition-branch node types, drag-to-reorder and per-node configuration; engine advances through the graph with automatic CC/condition handling and audit logs (backward compatible with existing linear node definitions)
- AI assistant: OpenAI-compatible chat endpoint configured via admin (key/base URL/model, secret never exposed to frontend), side chat drawer with typewriter streaming; read-only built-in function-calling tools (system stats / config summary / docs search)

## [1.2.0] - 2026-11-30

### Added

- Data visualization dashboard (ECharts): core metric cards, 14-day business trend, login activity (success/fail + 24h distribution + risk levels), workflow flow (status pie + start/handle trend + top approvers), user-role distribution and health gauge (MySQL / Redis / queue / disk / API P95); 60s auto refresh, theme-aware charts
- Global search in the header: search users / menus / operation logs / login logs / files with 300ms debounce, race protection, grouped results and deep links; masked summaries only
- Database backup / restore: pure-PDO dump (no mysqldump dependency), list / download / restore / delete, filename allowlist against path traversal, restore gated by `backup.restore` permission with confirmation
- New permissions: `backup` menu and `backup.view/create/restore/delete` buttons (auto-granted to admin)
- Open platform endpoints reorganized into per-module controllers under `app/Controller/OpenApi/` (ping / users / departments / roles / dicts / notifications), with field allowlists and per-module scopes
- New open scopes: `departments.read`, `roles.read`, `dicts.read`; new endpoints `GET /open/v1/users/{id}`, `GET /open/v1/departments`, `GET /open/v1/roles`, `GET /open/v1/dicts/{code}`

### Changed

- Dashboard upgraded from static cards to a full ECharts screen; `echarts` added as a frontend dependency
- Open API scope mapping supports parameterized routes (`{id}` / `{code}`); replay nonce is keyed by unique `key_id` instead of the database id
- `docs/openapi.md` reorganized by module with an extension guide for adding new modules

## [1.1.0] - 2026-11-30

### Added

- Third-party login: GitHub OAuth and WeCom QR login (state CSRF protection, one-time ticket for token exchange), LDAP directory login (form-based, optional LDAPS), auto-binding by email and auto-registration for new identities
- Open platform: API Key management (issue/rotate/disable/delete, secret stored encrypted, shown once), HMAC-SHA256 request signature auth with timestamp tolerance and nonce replay protection, scope-based access control, `/open/v1` sample endpoints and per-call audit logs (see docs/openapi.md)

- User management, online session management and a system config center (grouped config items with DB + Redis cache)
- Department org tree with role-based data scope (all / dept / dept-and-children / self)
- Notification center: header bell with unread badge, notification page, auto push on five business events
- Login security pack: SVG captcha, password policy and TOTP two-factor verification
- Async queue & job center: Redis queue, job ledger, async Excel export with header badge
- Login risk assessment: new IP / unknown network segment / odd-hour detection with security alerts
- System health monitoring: MySQL / Redis / runtime / queue / disk / crontab / API P95 latency in one view
- Operation log field-level diff: before/after values side by side, sensitive fields masked
- Workflow approval module (process definition / start / approve / reject / withdraw / audit trail) with RBAC permissions
- WebSocket realtime push on a dedicated Swoole server (port 9502): JWT handshake auth, Redis-backed fd↔user mapping for multi-worker/multi-tab, automatic reconnect with exponential backoff, heartbeat
- Realtime notifications to the header bell and forced logout on session kick (matched by token family ID)
- Pluggable notification channels: SMTP mail (PHPMailer) and WeCom group robot webhook, dispatched by notification type via the config center; channel failures never block business flows
- Internationalization (zh-CN / en-US) with vue-i18n: sidebar menu, header, Element Plus locale, persisted language switcher
- Quality gate CI (php-cs-fixer strict + phpstan + tests with coverage), issue/PR templates, SECURITY, CoC and `demo:seed` demo data command
- Login audit Excel export; generator tree tables, detail drawer and batch delete; Docker Compose one-click deploy pack

### Changed

- README now ships with 8 core-page screenshots and a full-page preview GIF (zh/en)

## [1.0.0] - 2026-11-27

First stable release. A full-featured admin scaffold built on Hyperf 3.1 + Swoole + Vue 3.

### Core Framework

- JWT authentication with Redis session registry: multi-device session list, per-session kick, current-device preservation on password change
- RBAC: roles / permissions (menu & button level) / menus, front-end route and directive integration
- Departments: materialized-path tree CRUD, move with subtree rewrite, cycle guards
- Role data scope: `all` / `dept` / `dept_and_children` / `self`, enforced on user list, login & operation audit (incl. export)
- Config center: DB-backed key-value store with type-aware editing, Redis cache with per-database isolation, hot reload for thresholds & feature toggles

### Security

- SVG captcha (drawn in-process, no GD dependency), one-time consumption, graceful degradation when Redis is down
- Password policy: length/complexity, username exclusion, weak-password blacklist; enforced on create / reset / change
- TOTP two-factor (self-implemented RFC 6238, ±1 time window, 90 s replay protection), bind-then-confirm flow, two-step login
- Login throttle with configurable attempt threshold
- Login risk assessment: known IP / new IP same subnet / unknown subnet / odd hours rules; medium+ risk triggers an in-app security alert
- API & operation audit logs with Excel export (5,000-row cap), prunable by retention days

### Productivity

- Async queue (Redis driver) + Job center: status ledger (waiting/executing/succeeded/failed), duration tracking, retry, result-file download, in-app notifications, header badge
- Excel import/export for products (template download, batch upsert)
- Code generator: from DB table to controller/service/model/routes/vue pages, tree-mode support, OpenAPI annotations
- Swagger export (OpenAPI 3.0 JSON + Redoc viewer at `/api/docs`)
- Notifications: per-user inbox, unread summary, event-driven pushes (crontab failure, password reset, account changes, welcome)
- Crontab manager with alerting (failure notification, configurable threshold & webhook)
- File management: upload, list, download with storage abstraction
- Health monitor: MySQL/Redis/runtime/queue backlog/disk/crontab next-run/API latency (p50/p95/slowest paths)/recent error logs
- Dark mode and layout polish

### Tooling

- Docker deployment pack (docker-compose for mysql/redis/php-swoole)
- CI: lint, strict php-cs-fixer, phpstan, phpunit (117 tests / 579 assertions), vue-tsc + build; coverage report artifact
- `demo:seed` command to populate demo data (users, departments, roles, logs) for instant preview

[1.0.0]: https://github.com/wywk/hyperf-admin/releases/tag/v1.0.0
