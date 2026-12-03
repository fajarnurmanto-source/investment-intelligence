# GAP-09 — real local acceptance gates (2026-12-03)

Code candidate `4edc863509b8c87a45bf0c4fca124c89ba8a8998`: 15/15 CI PASS, 322 tests passed, 7 skipped, 2969 assertions; mergeable and simulated merge tree identical. CI fakes the HTTP daemon; no real model inference or local production acceptance is implied. Production security framework update is included in the candidate, not yet proven deployed.

## Gate A — read-only owner host discovery
Inspect actual local repository HEAD and clean status, PHP, memory, Defender/firewall state, existence of Ollama executable, its hash/signature/version metadata and port 11434 listener/address/process. Do not start daemon, install or pull a model, run an unknown binary, change environment or security, or send document data. If no verified local runtime/model is available, hold and select an official zero-cost compatible release under the existing SEC-01 qualification policy. Loopback binding alone does not prove no daemon egress. A model name or tag is not a reviewed digest.

## Gate B — real model qualification
After verifying exact runtime version, distribution source, hashes, license, dependencies, model artifact/digest, host protection and offline isolation: run the existing synthetic-only `ii:local-evidence qualify-ai` in an isolated disposable Laravel/SQLite acceptance environment (never a production database), with configuration scoped only to that process. Capture exact candidate SHA, runtime/model identity, actual request status, baseline and AI precision/recall/F1, duration, security boundaries and no-cost receipt. F1 no worse than deterministic baseline, exact span validation and ABSTAIN on failures are minimum engineering gates, not scientific generalization. No real content before isolation and rights review.

## Gate C — real document and independent evaluation
Use a small independently reviewed public-domain or explicitly licensed real publisher text, with original URL/bytes and independently labeled relevant spans. Owner-attested import is insufficient to authorize AI: separately review document/model-specific receipt and network isolation, pin its SHA-256, exercise the same approved model, verify exact spans and compare against no-AI baseline and labels. Record false positives/negatives, misses, runtime, fallback and provenance, no invented facts or rights. No claim of independent credibility simply from a matching quotation; broader credibility and sector evidence stay explicitly open if not verified.

## Gate D — protected production
After exact candidate CI and security approval, reconcile clean local development branch with accepted merge, follow existing protected deployment and recovery workflow (preserve .env, APP_KEY, DB, accounts, vendor rollback), verify migrations, Laravel 13.43.0, health, owner login, database integrity and real owner-side GAP09 functionality. No new runtime configuration in production until Gate B/C and specific authorization. Keep model disabled otherwise. Record exact receipts and only then determine closure.

Status: implementation complete, real runtime acceptance required. Owner action only where no connected tool can execute the local gate. No added dependency, fee, host mutation or deployment in this document.
