# Audit TODO — `Projects/hadithresearch`

Audited against live code and `hadiths_v4` (`hadithresearch` + `corpus` schemas) on 2026-12-09.

## P0 — Critical Scientific & Data Accuracy Bugs (Fix First)

- [x] **Fix false-positive anachronisms in `TemporalCspService.php` (line 33):**
  - Removed the `death - 70` birth-year guess; missing `studentBirth` now returns `inconclusive` (`INCONCLUSIVE_MISSING_STUDENT_BIRTH`) unless `studentDeath < teacherBirth` (strict impossibility). Verified by `tests/Unit/TemporalCspAndTopologyTest.php`.
- [x] **Fix `IsnadTopologyService.php` chain ordering & missing death years:**
  - Reconstructs chain order via `told_by_id` adjacency (with graceful `id` fallback) and batch-loads parsed `birth_year`/`death_year` from `corpus.narrator_geo_ext` (plus regex fallback on `deathdate`). Verified against live `corpus.sanads` in `tests/Unit/TemporalCspAndTopologyTest.php`.
- [x] **Fix `RefreshDatabase` test blocker (`ExportAndPackageImportTest` & `SecurityAndEdgeCasesTest`):**
  - Switched both tests to `DatabaseTransactions` against `hadiths_v4.hadithresearch_test`; all 11 feature tests now pass (`14/14` total with the new unit suite). *(Note: if you ever run `migrate:fresh` from scratch, add a `database/schema/pgsql-schema.sql` dump for the base tables.)*

## P1 — Test Suite & Schema Hygiene

- [x] **Seed fixtures for `hadithresearch_test`** — cloned all 71 reference tables into `hadiths_v4.hadithresearch_test`; `ScholarlyCaseStudyTest` and `AdvancedResearchWorkbenchR2bTest::test_project_templates_and_instantiation` now pass.
- [x] **Switch Laravel DB credentials from `postgres` superuser to dedicated `hadithresearch_app` login role** (member of `openhadith_research`, `SELECT`-only on `corpus.*`, `statement_timeout = 5min`, `work_mem = 256MB`). Verified by `HadithsV4EnrichmentsTest::test_corpus_connection_is_enforced_read_only`.
- [~] **Fix pre-existing PHPUnit API contract failures:** Fixed `FrontendAuditFixesTest` (`"recovery_codes":` check) and `DocumentApiTest` v2 `expected_version`. Remaining pre-existing non-v4 contract assertions to update later: `EditorialPublishingApiTest`, `AnalysisWorkbenchR2Test`, `DocumentApiTest:145` (409), `AdvancedResearchWorkbenchR2bTest:307` (403).
- [ ] **Unify identity with `auth.users` (Phase 2):** Decide whether `hadithresearch.users` (2,632 rows) becomes the canonical seed for `auth.users` or stays separate during beta.

## P2 — High-Value Features Now Unlocked by `hadiths_v4`

- [x] **Connect `GeospatialService.php` to `corpus.narrator_geo_ext`:** Added automatic fallback & classical-city geocoder over the **23,630 `iqama`** and **4,163 `death_place`** records in `hadiths_v4` (verified by `HadithsV4EnrichmentsTest`).
- [x] **Expose `corpus.topics` (54,862 `ltree` nodes)** in `CorpusController` + `routes/api.php`: `GET /api/v1/corpus/topics` and `GET /api/v1/corpus/topics/{id}/subtree` (verified live).
- [x] **Expose `hadithresearch.embeddings` (20,744 `gemini-embedding-001` family vectors):** Added `GET /api/v1/corpus/families/{id}/similar` computing live cosine similarity in PostgreSQL (verified live; run `hadith_db/v4_pipeline/upgrade_to_pgvector.sql` once `pgvector` DLL is installed on PG 18 for HNSW indexing).
- [ ] **Wire Python research engines (Branches A–F)** into `AnalysisWorkbenchService` (IER, HEFI, ECR, Dawid–Skene, MFRM critic calibration, hitting-set *ʿilal* diagnosis).
- [ ] **Upgrade `CollationEngineService.php`** from pairwise Needleman–Wunsch to multi-witness collation (or CollateX adapter) for full family apparatus (S6).
