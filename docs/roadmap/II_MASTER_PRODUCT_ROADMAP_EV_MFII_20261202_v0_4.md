# II — Evidence-Validated Multi-Factor Investment Intelligence (EV-MFII)
Date: 2026-12-02 WIB. Status: OWNER_MANDATE / SUCCESSOR / IMPLEMENTATION_IN_PROGRESS.
Baseline: ef49f7a5db00d37a60551724913fe2bcff298ca9. Preserve successor v0.3 and historical milestones; canonical pre-successor base still unresolved. Owner approves option C and reuse/adopt/adapt, complete coherent implementation packages before integrated acceptance; avoid repetitive standalone test gates, do not bypass security, source integrity or final acceptance.

## Product doctrine
Three pillars: historical market prices/cross-asset data; economic releases/news/information; issuer fundamentals. Permanent versioned data, point-in-time availability, reproducible features and factor research, model competition, calibrated return/risk forecasts, net expected profit optimization, validation and prospective outcome learning. Generative AI extracts and reviews evidence, predictive models must demonstrate incremental out-of-sample value. No fabricated probabilities, no guaranteed profits or autonomous trading. Laravel-only local-first, zero additional cost, no billing or paid API activation, retain existing databases/accounts/APP_KEY/rollback. SIFI and EVCMFI are optional final extensions, excluded from critical path. Existing features preserved, no wholesale rewrite.

## Prioritized problem register (all are open until actual acceptance)
| ID | Problem | Priority | Acceptance |
|---|---|---|---|
| GAP-01 | Historical market data | P0 | Unified verified access, historical prices, calendar, identity, corporate action, universe, cross-assets, backfill/coverage |
| GAP-02 | Fundamental intelligence | P0 | Filing-level annual/quarterly/TTM, original and restated vintages, valuation basis, issuer mapping |
| GAP-03 | Economic and news intelligence | P0 | Historical official releases, economic calendar, actual/consensus/revisions, news evidence, source dedup |
| GAP-04 | Point-in-time architecture | P0 critical | Distinguish reference/publication/availability/acquisition, no look-ahead |
| GAP-05 | Unified feature store | P0 critical | Versioned multi-pillar feature snapshots and separate matured labels |
| GAP-06 | Factor research | P0 | IC, rank IC, quantiles, stability, correlation, ablation, market-specific tests |
| GAP-07 | Predictive model competition | P0 | Benchmarks, linear/regularized models, nonlinear challenger, champion selection |
| GAP-08 | Event impact | P0 | Event timestamp/session alignment, abnormal return, sample uncertainty and confounds |
| GAP-09 | AI intelligence | P0 | Secure zero-cost model gateway, evidence extraction, structured output, comparison against no AI |
| GAP-10 | Scientific validation | P0 | Purged walk-forward, immutable final holdout, costs, benchmark, survivorship and multiple-test controls |
| GAP-11 | Decision and profit optimization | P0 | Calibrated expected net return, risk distribution, portfolio constraints, abstain |
| GAP-12 | Outcome and model monitoring | P0 critical | Immutable prediction ledger, matured outcomes, calibration, drift, shadow evaluation |

## GAP-01 work packages
R1 unified market data access; R2 calendar/security identity; R3 corporate action/price adjustment; R4 historical bulk expansion; R5 autonomous global backfill/fallback; R6 cross-asset expansion; R7 predictive readiness acceptance. Track subproblems 01A unified read, 01B acquisition, 01C adjustments, 01D sessions, 01E historical universe/delisting, 01F cross-assets, 01G assurance/coverage, 01H scalable storage, 01I durable backfill. Reuse current Laravel/League CSV/MathPHP, existing warehouses and scheduler; adapt Qlib data-access separation and Zipline adjustment concepts. Pinned Exchange Calendars CSV fixtures are candidates, not official historical exchange evidence. Pinned S&P 500 membership snapshots are candidates, not issuer identity or delisting evidence. Source licenses and underlying data scopes differ. No redistribution. Flow/Codename Parquet adoption only if required for actual storage scale and compatible with protected PHP/lockfile; no new binaries or paid services. Bulk archive expansion, ISO MIC, authoritative calendar reconciliation, verified corporate action acquisition, cross-asset expansion and general scheduler remain open. This first batch provides native reference acquisition/storage/read, unified historical read, and corporate-action arithmetic foundation; no claim of full GAP-01 closure.
