# Mandatory development protocol

Approved 2026-11-26. Applies to all II changes; Laravel-only runtime.

- Start by verifying repository access, branch, HEAD, PR and CI. Diagnose failures from actual error evidence; never claim an outage without checking. Retry transient errors within available execution; verify uncertain writes before repeating.
- Execute a complete vertical slice (persistence, services, authorization, routes, UI, tests) within the current task where possible. Reuse native Laravel and existing packages first. Do not stop at inspection when actionable work remains.
- Prioritize P0 security/data integrity, P1 operational reliability, P2 improvements. Keep production disabled or unchanged until gates pass.
- For every incident record observed failure, root cause or uncertainty, correction, regression test and prevention. Test positive, negative, boundary and state transitions independently. Preserve security controls rather than weakening tests or middleware.
- Prefer coherent multi-file changes; avoid gratuitous CI triggers. Run focused tests then full Linux/Windows regression. Read failed logs, repair and recheck. Do not merge failed, pending or unverified candidates.
- Explicitly distinguish committed, integrated, regression-passed, merged, deployed and accepted. Record evidence in repository. Never equate synthetic provider tests with live entitlement or local runtime acceptance.
- Credentials stay local and encrypted. No secrets in source, queue, logs, session or reports. Authorization changes must invalidate stale work; failures must fail closed.
- Continue related steps autonomously within available tools and current session until a real blocker, external authorization or acceptance requiring user action. No background execution claims. Report exact blocker and evidence, not speculation.
- Preserve existing baseline, user data and APP_KEY; use verified backup and controlled deployment. No destructive resets or silent expansion of data rights.

Current P0: authorization generation; unify CLI/UI credential changes; failure and role isolation tests. P1: discovery freshness/quota, integration gate, deployment. P2: live provider acceptance.

## Hybrid data resilience mandate (approved 2026-11-27)
- Local-first, provider-agnostic and rights-aware. Separate historical, direct and discovery paths; seven benchmark repositories are references, not evidence of independent data supply or license.
- Quality before availability: distinguish structural validity, lineage integrity, independent corroboration, adjustment basis, freshness, entitlement and admission. No fabricated values or automatic promotion of stale or disputed data. Preserve last usable archive; managed corrupt/unregistered snapshots must not displace valid history.
- Evaluate upstream independence, costs, storage and retention rights, calendar/identity/corporate actions before routing or fallback. Unknown or incompatible data remains research-only; no trading authority. No scraping that violates terms.
- Measure continuity per capability, not global provider availability; keep offline historical research operational without claiming current signals. Test offline, outage, partial failure, conflict and recovery. Real provider and local acceptance remain separate from synthetic CI.

## Connector fusion and zero-cost mandate (approved 2026-11-27)
- Reuse before rebuild: inspect pinned upstream code and license; adapt compatible capabilities into Laravel, preserve attribution and required license notices. Repository license is not data entitlement.
- Data acquisition and subscription budget IDR 0; no paid upgrades, trials with rollover or unknown-cost activation. Prefer authorized public historical files and local continuity. No unsupported access or independent accuracy claims.
- Validate real source bytes, coverage, identity and share basis; reject conflicting or malformed series. Preserve existing accepted data and distinguish actual source acquisition, synthetic CI and production runtime acceptance.

## Autonomous incident closure mandate (approved 2026-11-27)
- A manual developer correction is not durable incident closure. For every observed actual runtime failure record detection, root cause or uncertainty, safe automated recovery or containment, regression reproducer, recovery evidence and remaining human-only prerequisites. Do not claim autonomous remediation merely from a successful manual repair.
- Reuse native Laravel mechanisms for bounded retry, locking, versioned recovery, health checks and safe fallback. Never silently alter permissions, costs, credentials, prices, admission or user data. External entitlement changes require authorized intervention; II must diagnose, contain and remain usable where possible.
- Test failure, recovery, repeated execution and return to normal; distinguish degraded research availability from successful fresh acquisition. Keep production acceptance evidence separate from synthetic CI.

## Secure continuous development mandate (2026-11-29)
- P0 security precedes speed. Execute, security-scan, verify, fix, accept, merge, protected-deploy, advance. Continue independent safe work while CI runs. Never merge failed or pending gates.
- No unqualified upstream executable, installer, script, package or AI-generated remediation may run on the personal Windows host. Inspect source and immutable version, transitive dependencies, licenses, installation hooks, network destinations, privileges and advisory status first. Use disposable hosted CI with dummy credentials, read-only permissions and no production data for first execution.
- Never disable antivirus, tamper protection, firewall, TLS verification, or add arbitrary security exclusions. Never pipe downloaded scripts into a shell. Never run development as administrator by default. No arbitrary AI access to host commands, credentials, OS configuration or production files.
- Lock dependencies; reject unreviewed plugins, install scripts, mutable action references and unexpected distribution hosts. New dependency qualification must include locked advisory audit, review of exact source and install hooks, isolated functional and security tests. Do not claim known-advisory scanning detects all malware.
- Treat external datasets as untrusted data only: bound bytes, decompression and parsing resources, validate format and provenance, preserve checksums, prevent formula injection on export and never execute dataset content. Reject unexpected executable or archive content.
- Pin deployment to accepted commit; verify clean worktree, recovery point, existing environment and credentials, local malware protection status and scan evidence. Missing or failed host protection requires diagnosis before new external dependency deployment. Preserve existing working runtime; never silently weaken protections.
- Record security findings, remediation, remaining risks and actual evidence. Functional CI, dependency advisory audit, source review, host malware assessment and desktop acceptance are distinct gates. No claim of malware-free status or completed host scan without evidence.
- No new third-party package installation on the Windows host until SEC-01 dependency and host gates are satisfied. Existing accepted source-only functionality may be investigated without executing unqualified upstream code.

## Canonical unified lean execution (owner mandate, 2026-12-02)
The latest master roadmap docs/roadmap/II_MASTER_PRODUCT_ROADMAP_EV_MFII_20261202_v0_4.md, section "Unified Lean Architecture, System Optimization & Accelerated Completion", is binding for the whole project. It supersedes linear batch/GAP sequencing and duplicate progress rubrics; preserve historical evidence, original scope, Option C, protected production and zero-cost/security gates. Execute by root cause and complete working capability; independent safe work may proceed concurrently. Audit and actually remediate, do not equate code/CI with product closure. No unnecessary new engine, database or runtime. Reuse existing Laravel and verified dependencies first.

## Canonical milestone acceptance execution (owner mandate, 2026-12-03)
- Do not hesitate to instruct the owner to execute a genuinely necessary milestone acceptance action on their local machine, or to obtain a required authorization or independent receipt, when the action cannot be performed through available development tools. Such an instruction is mandatory when withholding it would leave acceptance blocked. Do not substitute synthetic CI, hypothetical results, or a promise of future work for an actual receipt.
- First complete all safe work within available tools, verify current HEAD/CI and diagnose the remaining gate. Give the shortest necessary, exact, copy-ready commands, with expected evidence, prerequisites, stop conditions, and what to return. Consolidate host diagnostics into one read-only step whenever possible; never repeat information already established. Do not burden the owner with discretionary testing or routine repository work that the assistant can perform.
- Read-only diagnostics and essential owner actions are not blanket permission to install unreviewed binaries, pull models, expose credentials or data, change firewall/Defender, spend money, merge pending CI, change live configuration or deploy without the applicable protected-deployment authorization. Preserve backup, rollback, local user data and APP_KEY. State what the evidence can and cannot establish; milestone closure requires actual acceptance receipts.
