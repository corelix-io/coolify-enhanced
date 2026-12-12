# Changelog

This changelog is the public release history for `corelix-platform`.

It is curated from the private canonical repository history and intentionally summarizes approved, user-facing changes without exposing private development history or pro-only implementation details.

## 2026-12-11

### One-off cleanup of old unencrypted backups under an S3 path prefix; encrypted delete failures surface
- New command `php artisan corelix:backups:sweep-orphans` removes unencrypted database backups that retention missed in S3 storages with a path prefix on older releases. Dry run by default; `--apply` deletes, `--storage=<id|uuid>` limits it, `--json` prints the report. By default it deletes a file only when it matches a backup record whose S3 copy is already marked deleted and no live copy uses it. `--include-rowless --older-than=<days>` also removes files whose record retention already deleted, only inside the backup folder of a schedule on that storage and only when older than every backup record left in that folder. Run it once per instance: [docs/runbooks/orphaned-backup-sweep.md](docs/runbooks/orphaned-backup-sweep.md).
- `--include-rowless` also finds schedules that store their backup destination only in the older single-storage field (no destination list), the same way Coolify picks where to upload. Before, their files were kept and reported as unmatched.
- On S3 storages with filename encryption, a failed encrypted delete during retention now fails that retention run (and is retried on the next run) instead of marking the backup deleted while the file stays in the bucket. Plain copies are still deleted first. A file that is already gone still counts as deleted.

## 2026-12-10
### Fix: the addon installer pulls a pinned image and keeps Coolify on its supported version
- `install.sh --install-addon` pulled a fixed `:1.0.0` tag that no longer matched the current release, then ran Coolify's `upgrade.sh`, which downloads Coolify's newest compose files. It now pulls the image for the supported Coolify version (or, in the private repository, the QA-approved image by digest), and restarts with `docker compose`. Pass `--image=<repository>@sha256:<digest>` (or set `CORELIX_IMAGE`) to install a specific image; malformed names are refused before anything is pulled or written. The `docker/docker-compose.custom.yml` template no longer has a default image, so a missing `CUSTOM_COOLIFY_IMAGE` stops with an error (COR-237). Test: `tests/Unit/InstallScriptImageTest.php`.

### Security: a failed permissions conversion no longer gives members team-wide read
- When the one-time conversion of old project/environment permissions to Coolify access grants failed during an upgrade, Coolify kept running and every restricted member could read every project in their team. Until the conversion succeeds, members without stored grants now see nothing; owners and admins keep full access so they can fix it. The same applies during the few seconds an upgrade's migrations take. Run `php artisan migrate` again once the cause is fixed (COR-226). Test: `tests/Feature/AccessGrantMigrationFailClosedTest.php`.

### Fix: follow-ups from the v4.6 security review (COR-131)
- **Swarm deployment configs saved before the November form fix deploy again.** Older saves wrapped the settings in a `deploy` key (plus a `healthcheck` key), which produced an invalid `deploy.deploy` block until someone re-saved the form. A data migration rewrites those rows to the current shape. Health checks for Swarm apps use Coolify's regular health check settings. The docs no longer list a Swarm-form health check.
- **Inline service scaling** in the cluster service viewer now rejects counts above 100 server-side, matching the input field and the REST API.
- **MCP:** `create_database_import` is now marked destructive (`destructiveHint: true`), because every restore overwrites data. The resource-backup create/trigger tools now state that they need a token with the write and deploy abilities.
- **Background jobs:** a network reconcile, registry sync or DNS reconcile blocked by one already running for the same target now waits until that run's lock is released, instead of retrying three times in two minutes and landing in `failed_jobs`.
- **Traefik label overrides:** the override fields now work on newly created models, not only on models loaded from the database.
- Audit rows SJ-04, CORE-04, W-14 (COR-102). Tests: `tests/Unit/Cor131FollowupsTest.php`, `tests/Feature/LegacySwarmDeployConfigMigrationTest.php`.

### Fix: installer checks no longer misread a match as a miss
- `install.sh --status` and the end of `install.sh --install-addon` could report "migrations not detected" even when the Corelix migrations had run, and the installer and uninstaller could keep waiting for a Coolify container that was already up. The check piped long `docker` output into an early-exit `grep`, which the scripts' strict shell mode turned into a failure. The scripts now read the full output before matching (COR-204). Test: `tests/Unit/InstallScriptPipefailTest.php`.

### Security: unencrypted Resource Backups upload to the S3 address Coolify checked
- An unencrypted Resource Backup (volume, configuration, full or Coolify instance) now pins the MinIO client to the S3 endpoint IP that Coolify validated, as Coolify's own database backups do, so a DNS change after the check can't redirect the upload or the S3 keys. If the address can't be pinned, the upload fails before any container starts (COR-191).

### Fix: restore from an encrypted S3 storage says it will decrypt; Path Prefix help text
- On a database's Import page, **Check File** on an encrypted S3 storage now says the file is encrypted and will be decrypted during restore. The storage list never knew which storages were encrypted, so the note never appeared. Restores themselves already decrypted correctly. The encryption password stays on the server; the page receives only the on/off flag.
- The Path Prefix help text on an S3 storage now says which backups go under the prefix: encrypted database backups and resource backups. Unencrypted database backups and storage (volume) backups keep Coolify's standard path.
- COR-117 item 3 and the item 1 help text, re-landed on Coolify 4.7 (COR-179); item 1's retention fix shipped with COR-119. Test: `tests/Feature/ImportFormEncryptionStatusTest.php`.

### Security: Coolify storage (volume) backups no longer upload plaintext to an encrypted storage
- Coolify 4.7's scheduled storage backups use Coolify's own upload, which ignores Corelix backup encryption. A run whose destinations included an encrypted storage stored the archive there unencrypted.
- Such a run is now refused before it archives anything: it is recorded as failed with "Volume backup refused: …" naming the encrypted storage, and the team gets the backup-failed notification. Use Resource Backups (type volume) for encrypted volume backups, or select only unencrypted storages. Local-only storage backups are unaffected.
- ADR-0004 finding S2 (COR-168). Tests: `tests/Feature/VolumeBackupEncryptionGuardTest.php`.

### DNS: one writer per hostname when Corelix DNS is enabled
- Coolify 4.7 creates Cloudflare DNS records automatically, for example after a clone, an API create or a domain edit. With Corelix DNS enabled, Coolify no longer creates or replaces a record for a hostname under one of your Corelix domains, so it can't override the Corelix tunnel record. The DNS API answers `422` with a message on `hostname`, and the automatic record reports the same message.
- Corelix DNS no longer touches a hostname whose record Coolify created. The hostname shows an error that says so. Release Coolify's record to hand the hostname to Corelix DNS.

### Traefik Label Overrides and Coolify 4.7 maintenance mode
- The maintenance page still takes priority while your overrides keep the router rule. An override that lengthens a router's `rule`, sets a high `priority` or adds a longer-rule router on the same host outranks the maintenance page, so that route keeps serving during maintenance. To keep the page in front, leave `rule` and `priority` unchanged, or set a `priority` below the maintenance router's (rule length + 1).
- The override editor now shows a **Maintenance mode** warning when your saved overrides set a router `rule`, `priority` or `entryPoints`. The API's get and update responses carry the same message in a new `warnings` array. The warning never blocks the save.

### Fix: Heroku/Paketo builds keep their variables and their Docker daemon; clear SSH host-key errors on cluster pages
- Heroku and Paketo Buildpacks builds now receive every variable marked *Available at Buildtime*, plus `COOLIFY_*` and `SOURCE_COMMIT`, by name only, so values never appear in the deployment log. Before, only `NIXPACKS_*` variables reached the build.
- Docker client variables (`DOCKER_HOST`, `DOCKER_CONTEXT`, `BUILDKIT_HOST`, `DOCKER_TLS_VERIFY` and the rest of Coolify's list) are no longer passed to `pack build` or the builder pull, so an application variable cannot point the build at another Docker daemon. Railpack already worked this way.
- With Coolify 4.7's SSH host-key checking, a cluster whose manager server's host key could not be verified showed "Is this a Swarm manager?" in the Add Node wizard and only "Unreachable" on the dashboard. Both now say that the host key could not be verified and point to the server's Security page; other SSH failures say the manager could not be reached over SSH.

### Whitelabel: alert-email sender name defaults to your brand
- Coolify 4.7 adds an optional notification sender for alert emails (Settings > Email). On whitelabel images the sender name is now pre-filled with `PAAS_BRAND_NAME` while it is empty, on fresh installs and once on upgrade. A name you have set is kept. Coolify uses it only when a notification sender address is set too.

### Enhanced Database Classification works on Coolify's current compose parser
- `coolify.database` labels and `# type: database|application` compose headers used to affect only services on Coolify's legacy compose parser. They now apply to every service and compose application. The extra database images apply everywhere too.
- **Behaviour change:** Labels and `# type:` headers now work on Coolify's current compose parser, but they decide the type of **new** service parts only. Coolify keeps the type of a part that already exists; use the part's **Convert to database / application** action to change it. **Check before upgrading:** if an existing application part with a domain sits in a compose file whose service carries `coolify.database: true` (custom templates with `# type: database` have written such labels for a long time), that part loses its domain routing (proxy labels and `SERVICE_FQDN_*`) on its next deploy. Remove the label, or convert the part to a database if it is one. The `# type:` header is applied when the service is created: it is written into the compose file as labels then, and editing the header later changes nothing, so edit the labels instead.
- When a service is created, a `# type:` header in the comment block at the top of its compose file becomes a visible `coolify.database` label on every service without one. Comments in the file are kept.
- The extra image list moved to `config('corelix-platform.extra_database_images')`; operators can extend it.

### MCP server 1.3.1: Coolify 4.7.10 compatibility
- Coolify 4.7 blocks an API token for 1, then 5, then 15 minutes after repeated 401/403 responses. The MCP server now stops at the first `429 Too many failed API requests` and explains that the token's abilities or project scope need fixing, instead of retrying into the block. Startup feature detection reports the block too.
- New optional tool parameters that follow Coolify 4.7.10: `deploy` (`force`, `pr`, `docker_tag`, `cancel_previous`), `delete_application` / `delete_database` / `delete_service` (`delete_backups`), `delete_server` (`force`, `remove_ssh_key`, `remove_resources_from_server`), `create_server` (`ssh_host_key`), `update_server` (`public_ipv4`, `public_ipv6`). `create_database` notes that type `redis` now creates Valkey unless an image is given.
- No tool added, removed or renamed. The 80 core tools deprecated in 1.3.0 stay deprecated until 2.0.0; Coolify 4.7's new image-scanning tools are available through Coolify's built-in MCP.
- API docs: token scopes now include `delete`, the real 403 message, project-scoped tokens and the lockout; `POST /deploy` replaces a non-existent per-application deploy route; server deletion documents that `force` deletes resources with their volumes and files by default.

## 2026-11-12

### Fix: Corelix REST API is served at `/api/v1`, and scoped tokens are held to upstream's route limits
- Every Corelix API route was registered at `/v1/*` instead of the documented `/api/v1/*`. Calls to `/api/v1/*` (including all MCP tools) reached upstream Coolify routes instead: `GET /api/v1/projects/{uuid}/access` returned upstream's "environment not found", and the other Corelix endpoints returned 404. All Corelix routes are now under `/api/v1`. The undocumented `/v1/*` paths are removed.
- Because the routes were outside `/api/v1`, upstream's check that limits project-, environment- or resource-scoped API tokens to resource-level endpoints did not apply to them. Scoped tokens are now denied on team-level Corelix endpoints (registries, clusters, DNS, networks, template sources, resource backups). The Permissions API stays team-wide only.
- Audit row T-08 (COR-51). Tests: `tests/Unit/ApiAbilityContractTest.php`.

## 2026-11-06

### Security: restrict `coolify_instance` backups to the instance admin on the root team
- A team admin on any team could create a `coolify_instance` backup (a tar of `/data/coolify`, including `APP_KEY` and SSH keys) and ship it to their own S3 storage. Creating, triggering and deleting such a schedule now requires an instance admin acting on the root team (id 0), in the API and the Livewire backup manager. `ResourceBackupJob` refuses and disables any `coolify_instance` schedule owned by another team.
- `ResourceBackupManager`: identity props (`mode`, `resourceType`, `resourceId`, `resourceName`) are locked; `backupType` is validated against the mode's options; authorization fails closed (allowlisted resource type, resource must belong to the current team); schedule and execution lookups are scoped to the component's resource; the fail-open team-scope `catch` in `loadBackups()` now lists nothing.
- Audit rows SJ-01, W-01, W-02, W-03 (COR-51). Tests: `tests/Unit/ResourceBackupAccessTest.php`.

## 2026-06-18

### Security audit: fix cross-tenant IDOR, registry SSRF, and a restore-backup authorization gap
- **Cross-tenant IDOR (CWE-639)** in the Traefik label-overrides API: all nine endpoints loaded resources by UUID without scoping to the caller's team, so a team admin could read or modify another tenant's container labels by UUID. Every lookup is now scoped to the API token's team.
- **SSRF (CWE-918)** in the Docker registry connection test: a user-supplied registry URL was fetched server-side, and the OAuth Bearer flow then followed an attacker-controlled auth realm host with the user's credentials attached. Added a centralized SSRF guard (`Support\SsrfGuard`) that blocks loopback / cloud-metadata / reserved targets (private ranges gated by `CORELIX_REGISTRY_ALLOW_PRIVATE_NETWORKS`), disables redirect-following, and always verifies TLS. The existing DNS-provider SSRF guard now shares this single implementation.
- **Authorization gap (CWE-285)** in the backup-restore screen: a non-admin team member could import environment variables because the admin check used an unreturned `redirect()` and the import action had no re-check. Both now `abort(403)`.
- Hardening: registry connection tests no longer disable TLS verification outside production. Added `SsrfGuardTest` unit coverage.
- Methodology: audit grounded in Anthropic's claude-code-security-review prompt + the OWASP Laravel cheat sheet (data-flow tracing, adversarial exploitability verification, confidence ≥0.8). See `docs/audits/2026-06-18-security-audit.md`.

### Full-project audit: fixes for free-build crash, API tenant scoping, and proxy state
- **Critical free-build fix**: corrected a misordered `@feature`/`PREMIUM` marker in the service configuration page that stripped the `@feature` directive out of free builds, leaving a dangling `@else`/`@endfeature` that fatally broke Blade compilation on every service page. The Traefik-label upsell now survives free builds on both the service and application Advanced tabs.
- **API tenant isolation**: the DNS and Network management API endpoints resolved resources via the session-based `ownedByCurrentTeam()` on stateless Sanctum token routes, which could 500 (no session) or mis-scope to a leaked web-session team. They now derive the team from the API token and scope every lookup accordingly.
- **Network reliability**: proxy-network migration recorded resources as "connected" without verifying the Docker `network connect` succeeded, masking failures as healthy attachments (intermittent 502s). It now records the verified connection state and reports partial failures.
- **MCP client**: non-idempotent `POST` requests are no longer retried on `503` (which could duplicate create/deploy operations); enhanced-mode auto-detection now retries transient errors instead of disabling all enhanced tools for the session on a single blip.
- **Hardening & docs**: guarded the free-shipped label-override Livewire methods against the stripped pro service, registered the whole free-edition test suite into the `free` Pest group (the documented `--group=free` command previously ran only 3 of 41 tests), restored regression tests for the `PermissionService` authorization boundary, and corrected stale MCP tool counts (143 → 148) and the `AUDIT_TRAIL` placeholder status across the docs.

## 2026-05-06

### Sync upstream Coolify v4.0.0 GA + freeze base image
- Pinned the published Docker image's Coolify base to `4.0.0` GA (was floating `latest`). The CI workflows and Dockerfile now share a single canonical pin; bumping requires re-running the upstream sync skill in the same PR. This eliminates an entire class of "undefined function / TypeError" 500s caused by the base floating ahead of overlays.
- Resolved the production 500 `Call to undefined function find_destination_for_current_team()` seen on Corelix Open running against v4.0.0 GA. Same merge fixes two latent siblings (`validateFilenameSafe` undefined on Postgres init scripts; `create_standalone_*` TypeError when picking a destination).
- Re-based 9 overlay files onto upstream v4.0.0 GA: shared helpers (new helpers + ssh URL hardening + dropped removed helper), database factories (new model-typed signatures), service Index Blade (Advanced sub-page split), application general Blade (https examples + responsive widths), select Blade (AMD/ARM template badges + Swarm deprecated badge), application configuration/swarm/server-sidebar/ApplicationDeploymentJob (Swarm deprecation banners + healthcheck path regex extension).
- Documentation: pinning policy added to README, AGENTS, CLAUDE; sync report archived under `docs/syncs/`.

## 2026-03-07

### Platform positioning clarified
- Documented the Corelix cloud platform direction as a managed offering built on top of the `corelix-platform` codebase.
- Started formalizing the repository split between the private canonical source and the public free-edition mirror.

## 2026-03-06

### Pro edition and release pipeline hardening
- Added Docker Registry Management for team-level registry credentials, provider-specific authentication, server sync, and ECR token refresh support.
- Refined the feature-gating system so the free and pro editions can be built more reliably from the same codebase.

## 2026-02-28 to 2026-02-27

### Branding, themes, and build workflows
- Added a build-time and runtime whitelabeling system for commercial/platform distributions.
- Introduced additional application build types including Railpack, Heroku Buildpacks, and Paketo Buildpacks.
- Expanded the theming work into a multi-theme system with improved TailAdmin integration and safer SPA navigation behavior.

## 2026-02-26 to 2026-02-25

### Cluster management and UI maturity
- Added Docker Swarm cluster management with dashboards, service and task visibility, visualizer views, structured swarm configuration, and operational tooling.
- Stabilized the theme system with multiple follow-up fixes for PHP errors, route behavior, and color consistency.
- Improved custom template logo rendering and related UI polish.

## 2026-02-21 to 2026-02-20

### MCP server and automation
- Added the standalone MCP server package for AI-driven Coolify management.
- Documented the MCP workflow and added npm publishing automation.
- Expanded the project’s operational docs, including Coolify upstream issue tracking.

### Network management launch
- Delivered environment-level Docker network isolation, proxy isolation, and Docker Swarm overlay network support.
- Addressed early security and reliability findings after the first implementation wave.

## 2026-02-19

### Database classification and networking foundations
- Added enhanced database classification with a broader database image registry and explicit override support.
- Added multi-port database proxy support for database services that expose more than one TCP interface.
- Introduced the initial architecture and documentation framework for large feature work, including feature-specific PRDs, implementation plans, and READMEs.

## 2026-02-17

### Custom template sources
- Added support for external GitHub repositories as custom service template sources.
- Added source labels, source filtering, and warning handling for ignored or untested templates on the New Resource page.
- Reworked the README to cover the expanding feature set with clearer screenshots and onboarding guidance.

## 2026-02-15 to 2026-02-13

### Restore flows and backup reliability
- Added the Restore / Import Backups page in Settings.
- Fixed edge cases in volume backups, including file-based bind mounts.
- Improved backup schedule reliability and fixed `coolify_instance` edge-case crashes.

## 2026-02-12 to 2026-02-11

### Resource Backups
- Added full resource backups covering Docker volumes, configuration snapshots, and full combined backups.
- Added Coolify instance backup support and S3 path-prefix handling.
- Integrated Resource Backups into native Coolify-style navigation and views for applications, databases, services, and server-level management.
- Continued refining the UX to better match native Coolify patterns.

## 2026-02-10 to 2026-02-09

### Encrypted S3 backups and addon identity
- Renamed the project to `corelix-platform`.
- Added encrypted S3 backups using rclone crypt integration.
- Reworked the encryption settings UI to use view overlays and Coolify-native form components for better compatibility.
- Fixed policy coverage gaps and rclone execution issues discovered during early adoption.

## 2026-02-09 to 2026-02-08

### Permissions, install flow, and core usability
- Added the interactive installer and CLI install/uninstall/status flows.
- Expanded and refined the Access Matrix UI.
- Hardened permission enforcement for project, environment, and resource-level access control.
- Fixed boot-order and policy registration issues so custom authorization correctly overrides permissive upstream defaults.

## 2026-02-07 to 2026-02-04

### Initial public foundation
- Published the project to GitHub for public use.
- Added the first Docker image publishing workflow.
- Introduced the initial addon installation model, `docker-compose.custom.yml` integration, access matrix UI, and uninstall support.
- Added early documentation for revert and uninstall operations.

## Notes

- The public repository may use fresh snapshot history as part of the free-edition mirror workflow.
- The canonical implementation history remains in the private source repository.
- Public documentation and this changelog are the intended source of release context for the community edition.
