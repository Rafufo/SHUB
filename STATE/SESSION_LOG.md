# Session log

Appendere solo checkpoint brevi quando necessario: data, task, stato, test, prossimo passo.

- 2026-09-09T19:59:42.526573+00:00 DONE P000: GAzie 9.13 pinned (vendor/GAZIE_PIN.json sha256 d101...); reproducible dev bootstrap (scripts/dev_bootstrap.sh + dev_smoke.sh, dedicated MySQL :3308, PHP :8092) + docker/compose; smoke green (106 tables, app 302)

- 2026-09-09T20:01:46.891897+00:00 DONE P001: COMMANDS.json: lint='bash scripts/lint_php.sh' (tested green); unit/integration/full/static/frontend/smoke_ai=null (no tooling yet). GAzie has no test suite.

- 2026-09-09T20:02:29.013736+00:00 DONE P002: Baseline logged in STATE/BASELINE.md: GAzie has no upstream test suite (no pre-existing failures); lint+bootstrap smoke GREEN. Attribution rule recorded.

- 2026-09-09T20:05:49.366046+00:00 DONE P003: CulturaETS module skeleton at vendor/gazie/modules/culturets (lib.data.php registry stub + admin-only health.php using datlib, no new framework). module_smoke.sh green: anon->302 login, GAzie index 302, lint clean.

- 2026-09-09T20:07:32.957971+00:00 DONE P004: Minimal migration runner modules/culturets/migrate.php (reuses gconfig, tracks ct_schema_migrations, apply/status/version). 0001_init.sql creates ct_setting. Clean install + idempotency verified; version recorded. No new framework.

- 2026-09-09T20:10:42.380758+00:00 DONE S001: Public landing at modules/culturets/public/landing.php (+ reusable layout.php), no auth/datlib, separate from admin. Real content: value prop, funzioni, moduli (Base+add-on), prezzi (packaging, no invented amounts), FAQ. CTA Registrati/Accedi(->GAzie login)/Prezzi. Responsive, accessible. public_smoke green.

- 2026-09-09T20:14:01.626033+00:00 DONE S002: Pricing catalog single source: modules/culturets/config/catalog.php + CtCatalog accessor. Stable codes BASE/ETS/CULTURA/MUSEO/BIBLIOTECA/REPUTATION_AI/USER_SLOT. Landing renders moduli+prezzi from catalog (no duplicated hardcoded text); amounts/stripe_price_id null (configurable). Framework-free test runner (scripts/run_tests.sh) + tests/pricing_test.php PASS; COMMANDS.json unit/full set.

- 2026-09-09T20:17:11.258750+00:00 DONE S003: ct_organizations (migration 0002) 1:1 GAzie company, gazie_company_id UNIQUE. CtOrganization transactional create (rejects duplicate mapping), find/byCompanyId/update. CtTenant.currentOrganization resolves server-side from session company_id, fail-closed. CtDb boundary. Tests organization CRUD + tenant context GREEN.

- 2026-09-09T21:12:23.303942+00:00 DONE S004: ct_organization_users (0003) + CtMembership (addOwner/add/members/isOwner/setActive), CtRoles (12 preset + granular perms), CtPermission.can tenant-scoped default-deny (* no cross-tenant bypass), canCurrent from context. Tests membership + cross-tenant denial GREEN.

- 2026-09-09T21:17:09.572608+00:00 DONE S005: CtRegistration.register: validate (email/pw/org/CF via GAzie validator), dedup email+CF, single transaction -> ct_users + ct_organizations(onboarding, company_id>=1000) + Owner; rollback on failure. Migration 0004. registration_test GREEN (4 suites).

- 2026-09-09T21:19:11.394206+00:00 DONE S006: Migration 0005 (ct_subscriptions + ct_entitlements). CtEntitlement grant/revoke/has (time-bounded starts_at/ends_at, default-deny, code validated vs catalog) + activeCodes. CtSubscription upsert/get/isActive (local projection). Authorization reads local tables only, no Stripe per request. entitlement_test GREEN (5 suites).

- 2026-09-09T21:21:35.704494+00:00 DONE S007: CtBillingProvider interface + CtStripeProvider: secret from env STRIPE_SECRET_KEY, price map server-side (config/stripe_prices.php env-driven), createCheckoutSession binds org (metadata+client_reference_id) + mapped line items, subscription mode, success/cancel urls, injectable transport (fixtures in tests, cURL in prod). Failure paths no_price/invalid_item/no_items/missing_urls/missing_secret/stripe error. billing_test GREEN, no hardcoded secret.

- 2026-09-09T21:24:11.458368+00:00 DONE S008: CtStripeWebhook: HMAC-SHA256 signature verify (t/v1 + tolerance), idempotent via ct_webhook_events (migration 0006, INSERT IGNORE replay-safe), transactional apply of checkout.session.completed/subscription.created-updated-deleted/invoice.paid-payment_failed to CtSubscription projection + BASE entitlement. Secret from env. webhook_test incl replay GREEN (7 suites).

- 2026-09-09T21:25:51.196563+00:00 DONE S009: CtSlots: BASE_SLOTS=5 (owner included), purchased_slots (migration 0007) raise capacity, usedSlots=active members, canAdmit enforces active+reserved+1<=capacity, canDowngradeSlotsTo blocks when used>newCapacity. slots_test GREEN.

- 2026-09-09T21:27:57.379454+00:00 DONE S010: CtInvite (migration 0008): create reserves a slot (availableSlots incl reserved), secure 64-hex token stored hashed (sha256), TTL 7d. accept joins invite.org (no client tenant -> no cross-org abuse), consumes reservation, capacity guard. revoke/expire release reservation; accepted/expired/revoked tokens unusable. invite_test GREEN.

- 2026-09-09T21:29:38.443873+00:00 DONE S011: CtModuleGuard: module->code map (MODULES.md), isEntitled (BASE always under active subscription, add-on requires entitlement), canAccess = entitlement AND CtPermission. guard_test GREEN; full suite 10 green.

- 2026-09-09T21:31:27.861870+00:00 DONE S012: CtOnboarding (migration 0009): 8 steps, REQUIRED=ENTE/RAPPRESENTANTE/PROFILO/CONTABILITA. init/get/saveStep (persist data, advance to first incomplete), resumeStep, isComplete, guardRedirect (dashboard->onboarding until required done; billing/logout/support allowlisted). onboarding_test GREEN.

- 2026-09-09T21:33:41.889885+00:00 DONE S013: Migration 0010 (ct_org_profile tenant-scoped + ct_representatives append-only). CtValidation (reuses GAzie CF/PIVA validator). CtOrgProfile.submitEnteStep (validate CF/PIVA/email/PEC, upsert, advance onboarding ENTE). CtRepresentative.submitStep/add/current/history (history-ready). onboarding_forms_test GREEN (29 files lint).

- 2026-09-09T21:34:59.728530+00:00 DONE S014: CtOnboardingTeam: slotUsage (capacity/used/reserved/available), invite (CtInvite capacity-enforced) marks TEAM, skip completes TEAM without invites. Up-to-capacity, cannot-exceed, extra slots, skip verified. onboarding_team_test GREEN.

- 2026-09-09T21:40:36.973346+00:00 DONE D001: Migration 0011 (ct_documents + immutable ct_document_versions). CtStorage (non-web root, safeName anti-traversal, per-org tree). CtDocument.upload: MIME+ext allowlist, size limit (env), sanitized filename, sha256, identical-duplicate dedupe (no new binary), version chain (previous retained), non-exec perms. Authorized download (permission-gated). Fixed bind_param type order bug (sha). document_test GREEN; full suite 14 green.

- 2026-09-09T21:43:34.663446+00:00 DONE D002: Migration 0012 (ct_document_text + needs_ocr/text_chars). CtTextExtraction: extractPdf (zlib inflate FlateDecode streams, per-page Tj/TJ text in BT..ET, no external binary), deterministic needsOcr(total<MIN_CHARS 16), process stores per-page text + sets version flags/status (text_extracted|needs_ocr), idempotent. text_extraction_test GREEN.

- 2026-09-09T21:47:23.273004+00:00 DONE D003: services/ocr (Python Flask + PaddleOCR local inference, Dockerfile, requirements): GET /health, POST /ocr (multipart/base64) -> structured page result {engine,pages:[{page,text,lines:[{text,confidence,bbox}]}]}, no hosted API/token. CtOcrProvider boundary (interface + CtLocalOcrProvider, env OCR_SERVICE_URL local default, injectable transport). ocr_test GREEN + py_compile ok; live smoke skipped (service not running).

- 2026-09-09T23:43:44.810233+00:00 DONE D004: CtDocumentProcessor (migration 0013 ocr_attempts): text extraction first; OCR only when needs_ocr (digital PDFs bypass, OCR provider not called); status processing->text/ocr->ready|failed; runOcr stores per-page OCR text tenant/version scoped; retry() on failed up to MAX_OCR_ATTEMPTS. Injectable OCR provider. document_processing_test GREEN; full 17 green.

- 2026-09-09T23:45:32.713914+00:00 DONE D005: CtOllamaClient (boundary, ARCHITECTURE §9): local URL/models/timeout/temperature/num_ctx env-configurable, health (/api/version), generate (stream=false + JSON-schema structured output), structured(), embeddings(); injectable transport; NO cloud fallback (local failure -> error), no credentials. ollama_test GREEN; live smoke passed (Ollama running).

- 2026-09-09T23:48:48.296289+00:00 DONE D006: Migration 0014 (class_source/class_confidence). CtDocumentClassifier: 12 V1 types, ordered deterministic keyword/filename hints (filename separators normalized) -> Ollama structured fallback (enum schema) -> ALTRO. Every result has confidence+source. store()/correct() on version (source=user, conf=1.0); classification never mutates ct_org_profile. classification_test GREEN.

- 2026-09-09T23:50:57.438192+00:00 DONE D007: Migration 0015 (ct_document_extractions). CtExtractionSchema: versioned per-type JSON schemas (STATUTO/ATTRIBUZIONE_CF_PIVA/RUNTS/VISURA/VERBALE/BILANCIO). CtExtraction.extract: Ollama structured output driven by schema, deterministic validate() rejects wrong type/enum/absent-required (invalid_output), missing values stay null (never invented). extractAndStore persists with schema_version. extraction_test GREEN.

- 2026-09-09T23:52:48.650247+00:00 DONE D008: CtFieldValidator: deterministic normalize+isValid for cf/piva (GAzie checksum)/pec/email/date (IT + ISO formats, checkdate). validate() flags invalid fields, nulls their normalized value, leaves missing unflagged, preserves raw untouched. field_validator_test GREEN.

- 2026-09-09T23:55:18.390448+00:00 DONE D009: Migration 0016 (ct_facts, ARCHITECTURE §6 fields). CtFacts: recordExtracted (is_current=0, machine interpretation != confirmed), confirm (supersedes prev current, demotes old with valid_to, chain via supersedes_fact_id, sets confirmed_by), currentValue/currentProjection (deterministic, current only), history (append-only), recordExternalObserved (RUNTS marked current). Source traceable (type/version/external ref/confirmer). Fixed insert bind types. facts_test GREEN.

- 2026-09-09T23:58:42.459901+00:00 DONE D010: Migration 0017 (ct_audit_log) + CtAudit. CtExtractionReview.build (current fact vs extracted value + confidence + source/page), accept/reject/edit (confirm/supersede facts via CtFacts, each audited), batchConfirm (per-field + batch audit). document_review.php UI (split view, permission/tenant gated). review_test GREEN, lint clean.

- 2026-09-10T00:01:01.962786+00:00 DONE D011: VISURA schema extended (denominazione/rea/cf/natura_giuridica/sede/data). Migration 0018 (ct_visura_snapshots). CtVisura.ingest (upload raw retained -> extract -> versioned snapshot), createSnapshot/confirm, latestConfirmed (default = newest confirmed), snapshots history; missing fields null. visura_test GREEN.

- 2026-09-10T00:03:30.329250+00:00 DONE D012: CtDiff.fields (added/removed/modified, unchanged excluded). Migration 0019 (ct_timeline_events) + CtTimeline. CtExtractionReview.confirmValue records a timeline event only when the confirmed value actually changes; unconfirmed AI output (recordExtracted) creates no event; reject none. diff_timeline_test GREEN; full suite green.

- 2026-09-10T00:05:17.511286+00:00 DONE D013: Migration 0020 (ct_runts_datasets). CtRuntsDownloader.fetch: official host only (servizi.lavoro.gov.it), records source_url/publication_date/retrieved_at/sha256 checksum, stores raw file, supersedes previous current, identical-checksum dedupe; download failure returns error and PRESERVES previous current (no wipe). Injectable transport. runts_download_test GREEN.

- 2026-09-10T00:10:47.957891+00:00 DONE D014: RUNTS registry: migration 0021 (ct_runts_staging + ct_runts_registry CF-indexed); CtRuntsRegistry parses xlsx (ZipArchive, inline+shared strings) and CSV, validates required columns, stages then atomically promotes staging->current, CF lookup; bad schema/format rejected preserving prior current; test green

- 2026-09-10T00:12:03.981845+00:00 DONE D015: CtRuntsLookup::byCf normalizes CF, searches current registry: not_found/unique(proposal)/ambiguous(review); read-only (no silent commit); source publication_date+retrieved_at from ct_runts_datasets; test green

- 2026-09-10T00:13:45.935639+00:00 DONE D016: CtRuntsSnapshot: migration 0022 ct_runts_snapshots; observe() reads current registry (unique only), retains a snapshot per observation, latest=current, diffs tracked fields -> per-field timeline events, every observation audited; not_found/ambiguous fabricate nothing; test green

- 2026-09-10T00:17:10.076785+00:00 DONE D017: CtOnboarding: async DOCUMENTI step (saveDocumentsStep/documentsPending, no block on OCR), RUNTS step integrates unique match as org snapshot, reviewRequiredFields gate, complete() transitions to dashboard when required steps+fields done; e2e test green; full suite 30/30

- 2026-09-10T00:19:22.782182+00:00 DONE U001: CtAppLayout: authenticated shell (topbar w/ tenant name + responsive sidebar); accessibleNav filters catalog via CtModuleGuard (entitlement AND permission) so no inaccessible links; dashboard always for members; escaped output; render/access test green

- 2026-09-10T00:21:14.905388+00:00 DONE U002: CtAppLayout dynamic sidebar: base groups shown, add-on groups only when entitled, per-module actions filtered by permission (permissions hide actions), catalog/known route parity proves no placeholder links; menu matrix test green

- 2026-09-10T00:22:52.925669+00:00 DONE U003: CtDashboard: tenant-scoped counter layer (members/invites/documents/processing/timeline/entitlements/runts + subscription status) via bound indexed COUNT in SQL, no N+1; empty orgs -> real zeros / 'none'; cross-tenant isolated; test green

- 2026-09-10T00:24:30.172809+00:00 DONE U004: CtDashboardView: required base widgets from real CtDashboard counters (zeros not faked), permission-aware quick actions bar (derived from access-checked catalog actions), responsive grid, rendered inside CtAppLayout shell; feature test green

- 2026-09-10T00:26:57.345660+00:00 DONE U005: CtAnagrafiche adapter: reuses GAzie native anagrafiche (vendit/admin_client.php clienti, acquis/admin_fornit.php fornitori), no duplicated local master data (hasLocalMasterData=false), tenant mapping via gazie_company_id, coherent per-tenant entry points into real GAzie screens; smoke green; full suite 35/35

- 2026-09-10T00:27:54.450830+00:00 DONE U006: CtProducts adapter: reuses GAzie native articoli (magazz/admin_artico.php) + categorie (admin_catmer.php) for products/services, no local catalog tables (reusesGazie), tenant-safe mapping via gazie_company_id, coherent per-tenant entry points into real GAzie screens; smoke green

- 2026-09-10T00:29:48.419920+00:00 DONE U007: CtCommercialDocs adapter: preventivo/ordine (broven) + DDT/fattura/nota_credito (docven) reachable with real tipdoc codes, tenant-scoped; proforma exposed as non-fiscal (no posting); fiscal posting delegated to GAzie only (no local doc/posting tables, no post() writer) => no duplicate fiscal posting; flow test green

- 2026-09-10T00:31:11.373077+00:00 DONE U008: CtAccounting adapter: prima_nota(movcon)/pdc(piacon)/scadenzario(expiry)/banca_cassa(payment)/cespiti(acquis assets) reachable via GAzie contab, permission+entitlement gated (accounting.view) and tenant-scoped; no second ledger (no local ledger tables, no post writer) => quadrature stays in GAzie; smoke green

- 2026-09-10T00:36:14.975512+00:00 DONE U009: CtLedgerMaster: Libro Mastro over existing GAzie ledger (gaz_NNNrigmoc+tesmov, injectable rowSource for tests); account filter + date/exercise range, opening balance from prior movements, chronological D/A with running balance, document reference, CSV export; read-only (no posting); calc/report test green

- 2026-09-10T00:37:23.398952+00:00 DONE U010: CtAccountingReports: exposes GAzie Libro Giornale/registri IVA/liquidazione IVA/situazione conti/situazione contabile, exercise-filterable, tenant-scoped; every report legal_valid=false with clear informative status label (no false legal-validity claim); report smoke green

- 2026-09-10T04:42:26.490533+00:00 DONE U011: Gate 3 accounting/document regression suite: re-runs anagrafica/product/document_flow/accounting_smoke/ledger_master/report_smoke (all green) + asserts no-duplicate-posting invariants (no post writers, no local doc/ledger tables, single GAzie ledger); green

- 2026-09-10T04:44:26.771838+00:00 DONE I001: CtProject: migration 0023 ct_projects (tenant-scoped, status/period/responsible/budget/funder); full CRUD + setStatus + validation; optional gazie_commessa_id link reuses native ledger (no duplicate accounting entity); cross-tenant isolation enforced; CRUD test green

- 2026-09-10T04:45:53.463145+00:00 DONE I002: CtObjective: migration 0024 ct_project_objectives; OUTPUT/OUTCOME/IMPACT levels, project relationship enforced within tenant, full CRUD + list/filter, validation, create/update/delete audited; test green

- 2026-09-10T04:48:35.278107+00:00 DONE I003: CtIndicator: migration 0025 ct_indicators (type/category/unit/baseline/target point+range/direction/calculation+collection method/source/frequency/owner/weight/confidence rule); tenant+project scoped, optional objective link (same project), full CRUD; deterministic validation incl. direction/range/type/date/number/weight edge cases; test green

- 2026-09-10T04:50:01.364772+00:00 DONE I004: CtMeasurement: migration 0026 ct_measurements; append-only (no update method) — new measure = new row, previous retained; records value/sample_size/source/evidence_document/collection_method/confidence/notes; list chronological + latest; validation (value/date/confidence/sample); tenant+indicator scoped; test green

- 2026-09-10T04:52:09.506907+00:00 DONE I005: CtEvent: migration 0027 ct_events; dates/location/capacity/planned+actual participants (first_time/returning/local)/cost/revenue/staff/volunteers; optional project link (activity of a project); contributeToIndicator records immutable measurement (activity contribution); full CRUD + validation; tenant-scoped; test green

- 2026-09-10T04:54:06.040337+00:00 DONE I006: CtAudienceMetrics: first-time/returning/local + occupation + cost-per-participant from event COUNTS only (no PII); aggregation sums numerators/denominators (not averaged rates), each rate returned with numerator+denominator (denominators derivable/auditable), null on zero denominator; project/org aggregates; tenant-safe; test green

- 2026-09-10T04:56:20.855959+00:00 DONE I007: CtSurvey: migration 0028 (templates/questions/responses/answers); typed questions (LIKERT/NUMERIC/BOOLEAN/SINGLE_CHOICE/MULTI_CHOICE/TEXT) validated per type; responses captured at T0/T1/T2 with optional project/event link; privacy-by-design (respondent_ref hashed, no identity columns); tenant-scoped; feature test green

- 2026-09-10T04:57:41.421196+00:00 DONE I008: CtFormula: pure V1 engine (occupation/cost_per_participant/new_audience/local/return rates, knowledge_gain, target_progress w/ direction+edge cases); every ratio null on zero denominator, carries numerator+denominator; aggregateRate sums num/den (percent aggregation mathematically correct, not mean of rates); unit suite green

- 2026-09-10T04:59:17.396005+00:00 DONE I009: CtProjectDashboard: real-data model — per-indicator progress (CtFormula target_progress from latest measurement, by level), economy (budget vs event cost/revenue), people (audience aggregate), objective/indicator level counts, evidence coverage, alerts (indicator_no_measurement/budget_exceeded/no_events/target_undefined); missing data => null + alerts, never fake; tenant-safe; feature test green

- 2026-09-10T05:01:13.668944+00:00 DONE I010: CtEventDashboard: attendance (occupation, planned-vs-actual), cost (cost_per_participant/balance), audience (new/returning/local rates), survey aggregates (per-question avg by moment + paired T0->T1 gain by respondent_ref), indicator contributions with target comparison; real data, null on missing; tenant-safe; feature test green

- 2026-09-10T05:02:58.674812+00:00 DONE I011: CtEvaluationReport: structured report + Markdown export with all required sections; per-indicator baseline/target/result+progress; deterministic confidence (coverage+evidence) and data-driven limitations; strictly observational language + containsCausalLanguage guard (no unsupported causal claims); tenant-safe; content test green

- 2026-09-10T05:03:59.164601+00:00 DONE I012: Gate 4 (Projects/Events) suite: project/objective/indicator/measurement/event/audience/survey/formula/project+event dashboards/evaluation report all green (11 suites)

- 2026-09-10T05:05:20.763490+00:00 DONE E001: CtEtsModule: ETS shell gated by ETS entitlement (isEnabled/setProfileField only-entitled); ETS profile fields stored as versioned CtFacts (recordExtracted+confirm) -> historical/superseding, current projection; no dedicated ETS table (no duplicate organization master); validation; test green

- 2026-09-10T05:08:00.563744+00:00 DONE E002: CtGovernance: migration 0029 (bodies/mandates/appointments); all effective-dated; appointmentsAt(date) reconstructs body composition historically; appointments/mandates carry document references; create/appoint/end audited; validation; tenant-scoped; test green

- 2026-09-10T05:10:05.173336+00:00 DONE E003: CtMeeting: migration 0030 (meetings/attendance/resolutions); workflow schedule->attendance/proxy->resolutions(outcome computed)->close w/ required minutes document; effectiveVoters (present+proxies); mutations gated by governance.manage, reads by governance.view; closed meeting locked; audited; tenant-scoped; test green

- 2026-09-10T05:14:26.985745+00:00 DONE E004: CtSocio: migration 0031 ct_soci; membership references existing anagrafica (person_ref, no person master duplication); lifecycle REQUESTED->ADMITTED->SUSPENDED->ENDED (period-based history, historyForPerson keeps all periods); categories/fee_plan/voting_eligible; active+voting queries; validation/transitions; tenant-scoped; soci_test green. NOTE: recovered original membership_test.php after accidental overwrite; soci test now lives in soci_test.php

- 2026-09-10T05:16:33.964902+00:00 DONE E005: CtVolunteer: migration 0032 (volunteers/insurance/hours/reimbursements); profile refs anagrafica (person_ref); insurance history + isCoveredOn/uninsuredOn expiry checks; append-only hours with project/event links + totals (project-scoped); reimbursement status workflow with links; validation; tenant-scoped; test green

- 2026-09-10T05:19:05.735669+00:00 DONE E006: CtRegulatoryRule: migration 0033 (global versioned rule catalog, code+version unique, effective dates, source/source_url); structured conditions (clauses [field,op,value] + any/OR groups, ops eq/ne/gt/gte/lt/lte/in/not_in/exists); currentVersion by date, generic deterministic evaluate() -> thresholds live in data not code; obligation_template; validation; unit test green

- 2026-09-10T05:20:58.937364+00:00 DONE E007: CtCompliance: migration 0034 ct_compliance_obligations; generateFromRule evaluates rule version and creates obligation (records rule_id/version, title+deadline from template due_month/due_date); status/responsible/evidence workflow (assign/setStatus/complete); checklist; dashboard alerts (overdue/due_soon); tenant-scoped; test green

- 2026-09-10T05:23:39.045362+00:00 DONE E008: CtEtsReporting: migration 0035 (versioned global report schemas + tenant account mappings, no amount columns so GAzie ledger stays source); registerSchema (versioned, validated lines), mapAccount validated against schema lines (upsert), lineFor, unmappedAccounts flags ledger accounts w/o mapping, validateMapping; tenant-scoped; mapping test green

- 2026-09-10T05:25:39.775503+00:00 DONE E009: CtEtsReport: migration 0036 (immutable snapshots); applicability from regulatory rule or config; calculate aggregates GAzie ledger (read-only, period-filtered) per mapped report line; review_issues flag unmapped-active accounts; freeze blocked until issues resolved -> immutable snapshot w/ checksum; export/snapshots; ledger never mutated; report calc test green

- 2026-09-10T05:27:16.773848+00:00 DONE E010: CtFundraising: migration 0037 (campaigns/donations); campaign goal/cost/status; donations append-only referencing anagrafica donor_ref (CRM reuse, anonymous allowed, no donor master duplication); campaignMetrics (raised/net/goal_progress/avg/distinct donors/ROI) with null on zero denominator; validation; tenant-scoped; test green

- 2026-09-10T05:29:51.680033+00:00 DONE E011: CtTransparency: migration 0038 ct_transparency_items; selectable publishable items (publishableData exposes only publishable+non-PII); privacy enforced (PII items can never be published, blocked at upsert+setPublishable); optional AI draft stored only when used (ai_generated flag, exposed only if generated, clearable); tenant-scoped; visibility test green

- 2026-09-10T05:30:22.376085+00:00 DONE E012: Gate 5 (ETS) suite: ets_module/governance/meeting/membership/soci/volunteer/rule_evaluation/compliance/mapping/report_calc/fundraising/visibility all green (12 suites)

- 2026-09-10T05:32:04.837894+00:00 DONE C001: CtStakeholder: migration 0039 ct_stakeholder_roles; roles/relations on existing anagrafica (entity_ref, no master duplication); multi-role per entity simultaneously; effective-dated with rolesAt/entitiesWithRole/historyForEntity (relationship history, re-engagement periods retained); endRole; validation; tenant-scoped; test green

- 2026-09-10T05:33:44.866575+00:00 DONE C002: CtCulturalPlace: migration 0040 (places + place_documents); full CRUD; org relationship (org_id + relationship type OWNED/MANAGED/PARTNER/HOSTED); basic accessibility as structured boolean flags; document attachments (cascade delete); validation; tenant-scoped; place test green

- 2026-09-10T05:35:35.380696+00:00 DONE C003: CtEducation: migration 0041 (activities + group_bookings); activity records target_audience/school_level/operator/materials, integrates event_id+project_id, evaluation link via survey_template_id (linkEvaluation); school/group bookings with participants/status workflow + confirmedParticipants; validation; tenant-scoped; test green

- 2026-09-10T05:37:57.868577+00:00 DONE C004: CtAudienceAnalytics: filtered audience aggregates (project/event/date) over events + education bookings; counts-only (minimal PII, no individual-level fields); rates via summed numerators/denominators (CtFormula), null on zero denom; tenant-scoped; test green

- 2026-09-10T05:39:54.042953+00:00 DONE C005: CtFunding: migration 0042 (opportunities/applications/app_documents/app_partners); opportunity funder/deadline/requirements/amount/cofinance_pct/status; application links project + requested/cofinance amounts + status workflow (DRAFT->SUBMITTED->GRANTED/REJECTED w/ dates); documents + partners(anagrafica refs); validation; tenant-scoped; funding CRUD test green

- 2026-09-10T05:42:27.609117+00:00 DONE C006: CtBandoAssist: requirement extraction via local Ollama only (non-local endpoint refused), structured JSON schema, confidence carried, missing values never invented, flagged is_draft; deterministic assessEligibility against provided evidence (met/unmet/unknown, undecidable while unknowns exist) -> explicit non-binding draft (is_official_decision=false + disclaimer), LLM never the decision-maker; AI contract fixture test green

- 2026-09-10T05:44:03.371087+00:00 DONE C007: CtPartnership: migration 0043; sponsorship/partnership agreements referencing anagrafica partner (CRM reuse), cash+in-kind value tracking (totalValue), project + contract document links, validity period; expiringBy alerts; renew() creates successor (renewed_from_id) + marks original RENEWED, carries partner/terms; validation; tenant-scoped; test green

- 2026-09-10T05:45:32.779841+00:00 DONE C008: CtImpactAggregation: rolls impact event->project->organization; org+per-project audience via CtAudienceAnalytics (summed denominators, not mean of rates); indicator progress rollup by level (latest measurement in period via CtFormula.targetProgress); period filter constrains events + measurements; tenant-scoped; aggregation test green

- 2026-09-10T05:46:01.275468+00:00 DONE C009: Gate 6 (Cultura) suite: stakeholder/place/education/audience_analytics/funding/bando_ai/partnership/impact_aggregation all green (8 suites)

- 2026-09-10T05:47:30.975190+00:00 DONE M001: CtMuseum: migration 0044 (collections + catalog_records); MUSEO entitlement gate; tenant-scoped collections/records; draft workflow DRAFT->PUBLISHED (requires inventory_no+title)->ARCHIVED with reopen-to-DRAFT; records listing/filter; validation; collection test green

- 2026-09-10T05:49:38.777695+00:00 DONE M002: CtCatalogSchema: migration 0045 (data-driven versioned schemas + generic ct_catalog_field_values EAV); registerSchema validates sections/fields/type/dup; fieldDefs; validateValues enforces required/repeatable/type/vocab-ref + unknown-field; setValues/getValues store generically (repeatable round-trips), proving no hardcoded one-schema table; schema engine test green

- 2026-09-10T17:39:20.932204+00:00 DONE M003: CtCatalogRecord: migration 0046 binds record to schema_code+schema_version; attachSchema (schema must exist), saveValues validates+stores against the BOUND version (typed/repeatable/required) via CtCatalogSchema, validateRecord, values; version binding matters (title required only in v2); tenant-scoped; catalog validation test green

- 2026-09-10T17:40:49.486876+00:00 DONE M004: CtIccdImport: migration 0047 adds source/source_url to schemas; imports curated official ICCD definition file (JSON, no network) via CtCatalogSchema, registering EXACTLY the file's fields (no invention), storing source+version; idempotent (re-import of same code+version = safe no-op, no duplicate), new version imports separately; validation; schema import fixture test green

- 2026-09-10T17:42:26.220355+00:00 DONE M005: CtInventory: migration 0048 (locations + append-only movements); current location DERIVED from latest movement (never stored mutable); move auto-sets from=current, workflow guards (already_at_location/unknown location+record/invalid type); immutable history (no update/delete); recordsAtLocation derived; tenant-scoped; movement test green

- 2026-09-10T17:44:24.671346+00:00 DONE M006: CtLoan: migration 0049 (loans + condition_reports); loan borrower/dates/insurance/contract doc; workflow REQUESTED->OUT(checkout w/ OUT report)->RETURNED(checkin w/ IN report), cancel from REQUESTED; addConditionReport OUT/IN; all transitions audited via CtAudit; tenant-scoped; loan workflow test green

- 2026-09-10T17:46:37.047566+00:00 DONE M007: CtConservation: migration 0050; interventions with condition_before/after, treatment, provider, dates, cost, document; workflow PLANNED->IN_PROGRESS->COMPLETED (complete records end_date+after-condition), cancel; historyForRecord keeps all interventions newest-first; validation; tenant-scoped; conservation test green

- 2026-09-10T17:48:30.289021+00:00 DONE M008: CtDam: migration 0051 ct_dam_assets; originals immutable (no content-update method; sha/filename fixed, only rights/access mutable); derivatives reference an original (cannot chain off a derivative); rights metadata (license/holder/usage); authorized access by level (PUBLIC/INTERNAL=member/RESTRICTED=dam.restricted perm) via CtPermission; validation; tenant-scoped; DAM test green

- 2026-09-10T17:49:57.172764+00:00 DONE M009: CtRights: migration 0052 ct_rights; rights holder/license/validity dates/restrictions/source doc for ASSET or RECORD; canPublish publication gate is default-closed (needs valid rights on date, blocked by explicit restrictions.publication=false); rightsFor listing; validation; tenant-scoped; rights test green

- 2026-09-10T17:50:20.850351+00:00 DONE M010: Gate 7 (Museo) suite: collection/schema_engine/catalog_validation/schema_import/movement/loan_workflow/conservation/dam/rights all green (9 suites)

- 2026-09-10T17:52:26.185469+00:00 DONE AR001: CtArchive: migration 0053 ct_archival_nodes; self-referential fonds/series/subseries/file/item hierarchy, tenant-scoped; parent must be strictly higher level (fonds=root), path/children; moveNode cycle-safe (isDescendant + self-parent + level rule); visibility field; validation; archive hierarchy test green

- 2026-09-10T17:54:04.455669+00:00 DONE AR002: CtArchiveAuthority: migration 0054 (authorities + producer_links); authority reuses anagrafica (entity_ref, no duplicate name) or standalone historical name; effective-dated producer links (PRODUCER/COLLECTOR/CUSTODIAN) with producersAt(date) + history + endLink; validation; tenant-scoped; archive authority test green

- 2026-09-10T17:55:41.356473+00:00 DONE AR003: CtArchiveAsset: migration 0055 (representations = links to DAM assets, unique per node+asset, no binary columns => no duplicate store); attach reuses CtDam binaries; representations() joins DAM metadata; canAccessRepresentation enforces BOTH DAM access level AND archival node visibility; validation; tenant-scoped; archive asset test green

- 2026-09-10T17:58:46.510953+00:00 DONE AR004: CtArchiveSearch: migration 0056 adds extent dates to nodes (createNode extended); search with text/level/hierarchical(ancestor descendants)/producer/date-range-overlap filters; publicSearch projection returns only PUBLIC (excludes INTERNAL/RESTRICTED); tenant-scoped; archive search/security test green; AR001-003 regress green

- 2026-09-10T17:59:08.432719+00:00 DONE AR005: Gate 8A (Archive) suite: archive_hierarchy/archive_authority/archive_asset/archive_search all green (4 suites)

- 2026-09-10T18:00:56.557628+00:00 DONE L001: CtLibrary: migration 0057 (biblio_records + biblio_authors); BIBLIOTECA entitlement gate; records with ISBN/ISSN (format-validated + normalized), findByIsbn; authors reuse anagrafica (author_ref, no duplicate name) or standalone (authority foundation), roles; validation; tenant-scoped; bibliographic test green

- 2026-09-10T18:02:30.187210+00:00 DONE L002: CtHolding: migration 0058 ct_holdings; copies separate from bibliographic record (many per record), inventory_no unique per org (duplicate rejected, same number allowed cross-org), status workflow + location + availableCount + byInventory lookup; validation; tenant-scoped; holding test green

- 2026-09-10T18:04:44.010541+00:00 DONE L003: CtCirculation: migration 0059 (patrons + circulation_loans); patrons reuse anagrafica (privacy); checkout gated by library.manage, enforces availability (AVAILABLE->ON_LOAN), due date; renew capped (MAX_RENEWALS, must extend); checkin frees copy (->AVAILABLE); patronLoans borrowing history gated by permission (privacy); validation; tenant-scoped; circulation test green

- 2026-09-10T18:21:29.448678+00:00 DONE L004: CtZ3950: migration 0060 ct_z3950_searches; SBN/Z39.50 adapter searches by ISBN/TITLE/AUTHOR via injectable transport (real needs yaz+server); timeout/error surfaced explicitly with no fabricated records; raw response retained (getSearch); no-transport -> explicit failure; validation; tenant-scoped; adapter fixture test green

- 2026-09-10T18:22:50.731271+00:00 DONE L005: CtMarcImport: MARC21 field mapping (245/020/022/264/041->title/subtitle/isbn/issn/publisher/pub_year/language, 100/700->authors) with full trace (biblio field <- MARC tag); importSelected imports a user-selected record via CtLibrary; holding fields (852) never imported (local holdings stay separate); validation; MARC fixture test green

- 2026-09-10T18:24:07.110106+00:00 DONE L006: CtOpac: public catalogue search (title/author/isbn/type filters) + detail (bibliographic + authors + aggregate availability); availability computed from holdings (available vs total, withdrawn excluded, reflects active loans); exposes NO private patron/borrower data; tenant-scoped; OPAC feature test green

- 2026-09-10T18:25:36.419240+00:00 DONE L006A: CtLibraryApi: read API with public (bibliographic + aggregate availability) and private (adds internal fields + per-copy holdings) projections; tenant-scoped, paginated (per_page capped 100) + filters (q/author/isbn/type), stable envelope {items,page,per_page,total}; neither projection leaks patron identity/borrowing history; library API test green

- 2026-09-10T18:25:56.602666+00:00 DONE L007: Gate 8 (Biblioteca) suite: bibliographic/holding/circulation/z3950/marc_import/opac/library_api all green (7 suites)

- 2026-09-10T18:27:34.282533+00:00 DONE API001: CtApi: migration 0061 (api_tokens + rate_counters); token/app auth (raw shown once, sha256-hashed stored), tenant-bound (org_id), scopes (+ '*'), per-minute rate limiting (window counters, resets), authorize() one-call auth+scope+rate; stable error envelope {code,message,status} (401/403/429); pagination + list envelope helpers; revoke; tenant-isolated; API auth/security test green

- 2026-09-10T18:28:57.775710+00:00 DONE API002: CtProjectEventApi: migration 0062 (is_public on projects/events); tenant endpoints (token+scope+org-bound) return full fields; public endpoints return only is_public items with published-field projection (no budget/funder/cost/revenue); setPublic toggle needs manage scope; filters (status/text/date) + pagination via CtApi; project/event API test green

- 2026-09-10T18:30:29.014480+00:00 DONE API003: CtMuseumArchiveApi: public projections for museum records (PUBLISHED only), assets (PUBLIC access AND rights permit publication via CtRights.canPublish -> both gates enforced), archive nodes (PUBLIC visibility only); tenant museumRecords requires museum.read scope; pagination via CtApi; museum/archive API security test green

- 2026-09-10T18:31:59.350865+00:00 DONE API004: CtPublicPortal: migration 0063 ct_portal_config; configurable sections (PROFILE/PROJECTS/EVENTS/PATRIMONY, invalid dropped) + approved public profile fields (whitelist, non-approved dropped); portal() assembles only enabled sections from PUBLIC projections (CtProjectEventApi/CtMuseumArchiveApi); no private data leaked; public portal test green

- 2026-09-10T18:33:19.867899+00:00 DONE API005: CtOpenData: JSON/CSV export for allowed public datasets (projects/events/museum_records/museum_assets/archive) drawn from public projections (rights/visibility already gated -> no private/restricted data); deterministic CSV (union columns, RFC-ish quoting); machine-readable discovery() doc (datasets/formats/endpoints/api meta); validation; export test green

- 2026-09-10T18:33:41.039972+00:00 DONE API006: Gate 9A (API/Public portal) suite: api_auth/project_event_api/museum_archive_api/public_portal/export all green (5 suites)

- 2026-09-10T18:35:30.035472+00:00 DONE R001: CtReputation: migration 0064 ct_reputation_sources; REPUTATION_AI entitlement gate; authorized source definitions (type/name/config), sync status workflow (IDLE/SYNCING/OK/ERROR + last_sync_at/last_error); credentials encrypted at rest (AES-256-CBC, never plaintext, never returned by find/sources), internal-only decrypt for sync engine, hasCredential; tenant-scoped; connector model test green

- 2026-09-10T18:37:07.070483+00:00 DONE R002: CtReputationMetric: migration 0065 ct_reputation_metrics (unique org+source+metric+observed_at); normalized time series (source/time/metric/value/unit); dedupe via idempotent upsert (re-ingest updates value, no dup row, flagged duplicate); series/latest/count with date range; validation; tenant-scoped; metric test green; full suite 104/104

- 2026-09-10T18:38:51.300610+00:00 DONE R003: CtReputationNlp: migration 0066 ct_reputation_nlp; local-only Ollama sentiment/topic pipeline (non-local endpoint refused), structured output (sentiment enum + clamped score + topics, malformed rejected not invented), cache by text_hash (identical text never re-sent), analyzeBatch (cache reuse + llm_calls/cache_hits stats), model/version stored; tenant-scoped; NLP fixture test green

- 2026-09-10T20:03:36.461442+00:00 DONE R004: CtReputationScore: explainable composite score over a period from named weighted components (each -> reputation metric, normalized by max + direction); returns per-component raw/normalized/weight/has_data, transparent weighted-average score (recomputable, not opaque), confidence=data coverage, explicit missing list; null score when no in-period data; validation; score unit test green

- 2026-09-10T20:05:11.408441+00:00 DONE R005: CtReputationCampaign: migration 0067; generateStrategy produces 30/90-day campaign DRAFTS via local Ollama only (non-local refused), structured actions (missing->empty not invented), stores model + source metrics_ref (traceability); status workflow DRAFT->APPROVED->ARCHIVED (human decision, never auto-approved); validation; tenant-scoped; generation contract test green

- 2026-09-10T20:06:59.396509+00:00 DONE R006: CtCampaignWorkflow: migration 0068 adds scheduled_at/published_at/results/reviewed_by/approved_by; state machine DRAFT->IN_REVIEW->APPROVED(approver required)->SCHEDULED->PUBLISHED(+results), REJECTED/ARCHIVED; publish() only from SCHEDULED AND requires approved_by => no autopublish without human approval; recordResults only on PUBLISHED; tenant-scoped; workflow test green

- 2026-09-10T20:08:36.720127+00:00 DONE R007: CtDecisionSupport: deterministic MCDA (weighted-sum over benefit/cost criteria, max-normalized, transparent per-criterion breakdown + carried evidence, ranking+winner); basic sensitivity (weight shift flips winner detection); explain() deterministic by default, optional LOCAL-only Ollama narrative (cloud never used -> falls back); pure/no side effects; DSS unit test green

- 2026-09-10T20:10:16.665746+00:00 DONE R008: CtVectorIndex: migration 0069 ct_vector_index (unique org+source_type+source_id+chunk_id); local-only Ollama embeddings (non-local refused), index/upsert with chunk/source ids, atomic reindex (embed-first so failure preserves existing), cosine searchByVector/searchByText topK, tenant-separated, deleteSource; stub-embedding test green

- 2026-09-10T20:11:28.783720+00:00 DONE R009: CtKnowledgeRag: grounded RAG over tenant's own vector index (CtVectorIndex, org-scoped -> tenant-safe), answered by local Ollama only (non-local refused); relevance threshold; answers carry source refs; no relevant source -> explicit 'insufficient evidence' (no hallucination, no sources); validation; RAG fixture test green

- 2026-09-10T20:11:49.229298+00:00 DONE R010: Gate 9 (Reputation/AI) suite: connector_model/reputation_metric/nlp/reputation_score/campaign_generation/campaign_workflow/dss/vector_index/rag all green (9 suites)

- 2026-09-10T20:12:58.558144+00:00 DONE H001: tenant_security_test: cross-tenant IDOR regression across 16 critical resources (project/objective/indicator/measurement/event/socio/volunteer/governance/museum record/bibliographic/holding/archive/reputation source+credential/DAM/place); org B cannot read by id, cannot see in listings, cannot update/delete/mutate org A rows; owner-tenant control access preserved; suite green (33 checks)

- 2026-09-10T20:15:35.282000+00:00 DONE H002: upload_security_test: verifies CtDocument upload hardening — extension allowlist (executable ext rejected), content-sniffed MIME allowlist (php-disguised-as-pdf rejected), size limit, empty-file, filename traversal neutralized (no separators), non-web-root storage (not /public/), non-exec storage, authorized-download-only permission gate, no file content/secrets in DB row; suite green

- 2026-09-10T20:17:08.154821+00:00 DONE H003: billing_regression_test: webhook replay-safe (idempotent via ct_webhook_events, dup flagged, event recorded once), bad signature rejected; failed payment -> past_due (isActive false, base access lost) and recovery via invoice.paid -> active; cancellation -> canceled; slot downgrade rules (canDowngradeSlotsTo blocks below used capacity) + canAdmit cap; suite green

- 2026-09-10T20:18:32.357129+00:00 DONE H004: upgrade_migration_test: applies all 69 CulturaETS migrations to a fresh empty temp DB (clean->current succeeds, all recorded in ct_schema_migrations, representative tables from every phase present); re-run is a safe no-op (idempotent); inserted data retained across re-run; temp DB dropped; suite green

- 2026-09-10T20:20:18.130144+00:00 DONE H005: Backup/restore: scripted procedure scripts/backup.sh + scripts/restore.sh (mysqldump + storage tar; documented, env-parametrized). backup_restore_test smoke: representative DB record survives mysqldump->drop->restore on an isolated temp DB; organization document survives backup->delete->restore with identical SHA-256; suite green

- 2026-09-10T20:21:25.727699+00:00 DONE H006: performance_smoke_test: lookup columns indexed (RUNTS codice_fiscale, holdings/biblio/catalog/org_users/vector/metrics/documents org_id), RUNTS CF lookup index-backed (EXPLAIN possible_keys=idx_ct_runts_cf), large lists paginate + per_page capped at 100 (no unbounded fetch), dashboard counter layer uses aggregate COUNT(*) via single-query helper (no per-row N+1); suite green

- 2026-09-10T20:23:25.348425+00:00 DONE H007: RELEASE GATE GREEN: 126/126 tasks complete, full suite 119/119 PASS 0 FAIL (all phase gates incl. hardening: tenant/IDOR, upload security, billing replay/downgrade, clean->current migration, backup/restore, performance). No fake/placeholder in production code. Release status recorded in STATE/RELEASE_STATUS.md

- 2026-09-14T05:46:03+00:00 POST-LOOP UI: superadmin cross-tenant console (page_admin.php: org list, subscription toggle, entitlement grant/revoke, members, impersonation "Entra") + Gestionale grid (page_gestionale.php + CtGazieModules) exposing all GAzie modules inside CulturaETS shell. Fixed unconstrained inline ic() SVGs via global svg{width:18px;height:18px} default in culturets-app.css. Verified end-to-end in browser: entitlement grant flash OK, module grid renders, impersonation banner correct.

- 2026-09-17T17:31:03+00:00 COHERENCE FIX: GAzie modules now open INSIDE the CulturaETS shell via an embedded iframe (no more full-window jump to GAzie). New route r=gaz + views/page_gaz.php (whitelisted GAzie URL in iframe, back link, title bar); page_gestionale.php embeds the full GAzie workspace (root/admin.php?gazie=1, its navbar reaches every module); page_contabilita/anagrafiche/fatturazione cards repointed to app.php?r=gaz&u=...&back=<route>. CSS .content-embed/.gaz-embed fill the area under the CulturaETS topbar/sidebar. Frame-buster in app.php head prevents accidental nested CulturaETS. Verified: gestionale workspace + Prima Nota deep-link render embedded with CulturaETS chrome intact; same-origin (no X-Frame block).

- 2026-09-17T18:14:57+00:00 WHITE-LABEL HARD: GAzie is now fully headless/invisible. culturets-skin.css hides the engine chrome globally (.navbar.navbar-default, .main-footer/version) so only functional page content renders; app.php sidebar group "Gestionale (GAzie)"->"Contabilità & Fisco", removed "Tutti i moduli"/GAzie-shell embed, footer "Motore fiscale: GAzie"->"CulturaETS · piattaforma gestionale", titles de-branded; page_gaz.php bar drops GAzie text + fallback now a real content page (not the GAzie dashboard); page_gestionale.php repurposed to a native CulturaETS launcher. Verified in browser: Prima Nota + Fatture render with NO GAzie navbar/logo/footer/version, only content under CulturaETS chrome; document.body has zero "GAzie"/"gazie" text; deep-links (incl. ?tipdoc=FAI) work.

- 2026-09-17T18:47:06+00:00 SIDEBAR DROPDOWN + PROGETTI CRUD: (1) Sidebar submenus now render as native <details> dropdowns — group "Contabilità & Fisco" has Contabilità/Anagrafiche/Fatturazione parents, each expanding sub-items that open the embedded engine page; the parent auto-opens and the child shows active based on r=gaz&u=. CSS .nav-tree/.nav-parent/.nav-sub/.nav-subitem + chevron rotation. (2) page_progetti.php rebuilt: clickable list rows -> detail view (Descrizione + Dettagli panel) with Modifica/Elimina; shared create/edit form (prefilled); app.php POST project_update + project_delete, project_create now redirects to the new detail. CtProject already had find/update/delete. Verified end-to-end in browser: create->detail, edit persists (status Sospeso, budget 18.000, responsabile), dropdowns open/active correct, GAzie chrome still hidden.

- 2026-09-17T18:54:03+00:00 UNIFIED THEME over engine: culturets-skin.css now aligns the embedded fiscal pages to the CulturaETS design tokens 1:1 (brand #6d28d9 not the old magenta #6a2c70; Inter font; violet focus rings). Added a real theme layer: .breadcrumb -> clean pill toolbar, legacy .table/.Tlarge/.table-bordered/.table-condensed -> soft hairline borders + airy padding + panel-2 uppercase headers (was harsh bordered/condensed grid), .alert -> soft rounded cards, .btn one pill language (.btn-warning -> accent pink), .gaz-body max-width+centered. Verified in browser: Fatture (admin_docven) and Clienti (admin_client) now read as CulturaETS. Note: legacy forms remain inherently dense (full fiscal data entry) but now follow one graphic identity.

- 2026-09-17T20:07:55+00:00 NATIVE SCREEN (Clienti): first fully-native CulturaETS module over the GAzie SERVER only — no iframe, no GAzie UI. New CtCustomer class wraps GAzie server logic (Anagrafica::queryPartners/getPartner/anagra_to_clfoco/updatePartners over gaz_anagra + <prefix>clfoco); native views/page_clienti.php (list+search, detail, create, edit) in culturets-app.css; app.php route r=clienti + POST customer_create/customer_update; sidebar Anagrafiche->Clienti now native (r=clienti). Verified end-to-end incl. DB: created customer "Comune di Verona" -> wrote gaz_001clfoco #103000009 + gaz_anagra #30 (usable by the fiscal engine, no parallel store); edit persisted codfis/e_mail. This is the proven pattern to roll out to the other engine entities (fornitori, articoli, fatture list/detail). NOTE: tenant company still = session GAzie company (impersonation caveat) until per-org company switch is wired.

- 2026-09-18T04:16:48+00:00 NATIVE SCREENS +2 (Fornitori, Articoli): rolled the native pattern (CulturaETS UI over GAzie server only) to two more entities. CtSupplier (mirror of CtCustomer, masfor mastro) + views/page_fornitori.php: full CRUD list/detail/create/edit via Anagrafica over gaz_anagra+clfoco; app.php route r=fornitori + supplier_create/update; sidebar Anagrafiche->Fornitori native. Verified incl DB: created "Tipografia Alfa S.r.l." -> gaz_001clfoco #212000009 (supplier range) + gaz_anagra #31. CtArticle (read) + views/page_articoli.php: native list(search, capped 200 of total)+detail over gaz_001artico joined aliiva; route r=articoli; sidebar "Prodotti e servizi" native. Verified: 10.630 articoli listed natively, detail loads. Articoli create/edit still TODO (needs reference selects VAT/UoM/group + safe engine defaults). Anagrafiche group now fully native (Clienti+Fornitori CRUD, Articoli read).

- 2026-09-18 CODEX CONSOLIDAMENTO: individuato nucleo vendor/gazie/modules/culturets (123 classi/24 viste). Aggiunto CtAppRequest: CSRF sessione+ente, autorizzazioni azioni native, blocco accesso GAzie con company disallineata; membership attiva richiesta; cambio contesto admin protetto. Tutti i form POST nativi includono token. CtCustomer/CtSupplier verificano mastro prima di read/update. Nuova native_request_security_test (36 controlli) e 5 casi in guard_test. Suite completa: 120, 119 PASS + backup_restore FAIL per porta hardcoded 3308; corretto a configurazione GAzie, riesecuzione PASS. PHP lint modulo PASS. Nessuna modifica al motore fiscale. README_FIRST e RELEASE_STATUS aggiornati con nucleo reale e lacune aperte: provisioning aziende, switch contabile, autorizzazioni GET/menu, flussi ETS end-to-end. Alcuni test hanno cleanup rm non portabile Windows. Non dichiarata release pronta.

- 2026-09-24 RIPRESA / PROVISIONING AZIENDE: aggiunta CtGazieCompany. La console superadmin ora inizializza le aziende GAzie da schema pinned 9.13 con codice nel range 1..999, piano dei conti e riferimenti IVA, ma senza copiare clienti, fornitori, articoli o movimenti. Verifica di tutte le tabelle, lock di provisioning, retry idempotente, audit e cleanup compensativo. `admin_org_create` esegue il provisioning; organizzazioni esistenti incomplete mostrano il comando di inizializzazione e non vengono riparate distruttivamente. L’ingresso in workspace cambia temporaneamente l’azienda GAzie e l’uscita ripristina quella precedente. Nuova company_provision_test: 17 PASS su database temporaneo. Lint app/classes/view PASS. Il test richiede MySQL attivo e va rieseguito nell’ambiente dev completo.

- 2026-09-24 VERIFICA BROWSER E PERMESSI: avviato PHP/MySQL locale e autenticato con demo. Trovata organizzazione storica mappata a company #3 senza tabelle GAzie: il provisioning ora distingue codice orfano da azienda esistente incompleta, ha rimappato Biblioteca Civica Aps a company #4. Verificato da UI provisioning riuscito, ingresso workspace e dashboard. Prima nota inizialmente negata perché la nuova azienda non aveva righe `gaz_admin_module`; aggiunto clone delle sole autorizzazioni GAzie dell’attore, con fallback a una sua azienda già abilitata e sincronizzazione manuale idempotente. Riprova browser: prima nota renderizzata nell’iframe CulturaETS senza access_error. `company_provision_test`: 18 PASS, incluso permesso modulo dell’attore. Nessun dato contabile copiato.

- 2026-11-14 SHUB / TRASPARENZA CONTRIBUTI PUBBLICI: aggiunto modulo Django `/organizations/<id>/trasparenza/` con lettura nativa degli incassi GAzie, classificazioni per incasso e associazione su più rate dello stesso contributo, esclusione degli accrediti identificati nel cinque per mille, benefici in natura/esterni, soglia annuale, HTML/CSV, versioni immutabili e registrazione manuale della pubblicazione. Migrazione 0017 applicata. Dati modificati/stornati/mancanti richiedono nuova verifica. Suite core + ledger_acceptance + browser_tests: 71 PASS; 15 test specifici PASS anche dopo la revisione finale. Lettura e browser sulla contabilità locale verificati senza alterare incassi o classificazioni dell'ente. Dettagli e limiti: shub/TRASPARENZA_CONTRIBUTI.md. Non è una dichiarazione di completamento dell'intera piattaforma.
