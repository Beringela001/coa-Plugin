# Retest publication candidate — December 16, 2026

State: feature branch only, **not deployed**. Paulo requires tests and the actual Control preview before deployment. No hosted report, customer message, stock, price or business record was changed by this work.

Owner: COA plugin. Control owns internal testing rounds, costs/vials, explicit owner action, file privacy, release decisions and notification suppression. Website coordinates review. Branch `codex/coa-retesting-20261216`; baseline `a206e50` (latest remote 0.7.30, December 6 name-source correction). Last shared installed release evidence is 0.7.29; installed 0.7.30 has not been independently verified. Candidate 0.7.31 preserves the newer source correction. Do not deploy over an unverified installed baseline.

## Reproduced gap and implementation

The existing endpoint mutates one evidence set on `ps_coa_test`; `certificate_version` is a label, not stored published history. Reusing it would discard previous public report evidence. The new explicit publication route retains immutable snapshots on the same post and uses the selected snapshot for existing frontend and REST field reads. One protected metadata value stores the complete report history and latest selection atomically. SQL status/stage/date indexes are updated afterward; ordinary post-update hooks invalidate existing caches. Neither report IDs nor test dates create physical batches or alter canonical/QR paths.

Original completed **published** approved/failed evidence becomes `legacy-{postId}` on the first new publication. Unpublished originals and pending/in-testing placeholders never enter public history. An explicitly published retest may therefore become the first public report. Control must never upload the original internal ILS files to WordPress to bootstrap that operation.

Previous published reports appear on the same report page with date, laboratory, measured values/results, published notes and original PDF/page/lab links. The current report remains the existing main renderer and schema source. Compound current/upcoming selection and physical identity remain unchanged.

## API contract

`POST /wp-json/pepselect-coa/v1/coa-test/{id}/reports`

Requires authentication, `edit_post` for the target and `publish_ps_coas`. Target must be a real existing batch post in publish/draft/pending state with a batch number. If absent, Control resolves/creates the canonical placeholder through the existing API **only during explicit Publish**, then uses its ID here.

```json
{
  "report_id": "control-retest-id",
  "fields": {
    "workflow_stage": "complete",
    "coa_status": "approved",
    "test_date": "2026-12-15",
    "testing_lab": "other",
    "other_testing_lab": "Selected laboratory",
    "coa_pdf_id": 123,
    "coa_page_images": [124, 125],
    "coa_number": "Laboratory reference",
    "vials_tested": 2,
    "purity_status": "pass",
    "purity_percentage": 99.8,
    "average_net_content": 10.1,
    "content_unit": "mg"
  }
}
```

The example uses illustrative attachment IDs, not existing business records. Required fields: valid `test_date`, `workflow_stage=complete`, `coa_status=approved|failed`, nonempty valid `testing_lab`, valid PDF attachment `coa_pdf_id`. Existing field/status/date/MIME and cross-field validators also apply. Existing checklist completeness remains advisory. A failed report cannot retain current/upcoming flags; resolve batch disposition separately through its owner before publishing such a report.

Report ID: 1–120 ASCII letters/numbers/hyphens/underscores, first character alphanumeric; `legacy-` prefix reserved. Identical ID plus identical canonical JSON fields is a safe retry. Changed evidence under an existing ID returns409. A retry of an older report never selects it over a subsequently published report. Control must persist uploaded attachment IDs and reuse them on retries. Explicit publication selects latest; a private/newly edited round never selects it. Control enforces its chosen chronological-publication rule.

Report fields are existing `REST_Write_Endpoint::field_names(COA_TEST)` excluding:

- `compound_id`, `batch_number`, `is_current`, `is_upcoming`;
- `claimed_content`, batch vial/identity photos and vial/crimp color fields;
- `internal_notes` and (normally) `content_unit`.

`content_unit` may be supplied when it matches the existing unit, or to fill a blank unit on the first publication. Other identity fields are inherited. **Omitted report fields are cleared**, including previous lab methods/results, lab URLs/logo, PDF/page IDs, dates and published notes. Do not merge an older testing round into the new fields object. File transport remains the existing authenticated WordPress media API, invoked only after the owner explicitly selects Publish; private uploads remain solely in Control storage.

`GET /wp-json/pepselect-coa/v1/coa-test/{id}/reports` requires edit permission. Both methods return:

```json
{
  "id": 42,
  "report_id": "control-retest-id",
  "latest_report_id": "control-retest-id",
  "replayed": false,
  "warnings": [],
  "reports": [
    {"report_id": "control-retest-id", "published_at": "UTC ISO timestamp", "fields": {}}
  ]
}
```

GET has blank `report_id`; legacy baseline `published_at` is null because the original publication timestamp is unknown. `fields` includes the complete sanitized report evidence, not internal notes or request hashes. Existing `/wp/v2/ps_coa_test/{id}` field readback also resolves the selected report. Continue resolving the canonical URL through the existing plugin resolver.

After a snapshot exists, legacy evidence-changing PATCH requests return409. Same-evidence requests and current/upcoming-only FIFO updates still work. Background reconcile must use only batch-position updates for a managed report; it must not publish drafts or upload their media. The core wp/v2 write guard remains in place. Ordinary original-batch workflows are unchanged until a report uses the new endpoint.

## Verification and release limits

Native isolated WordPress/MySQL tests cover first publication from pending and draft, original published evidence retention, stable URL/batch identity, typed REST readback, replacement of omitted evidence, idempotence/conflict, stale retry after later publication, permission and malformed/private payload rejection, FIFO promotion, actual repository/SQL discovery and rendered original/new PDF links. A fictional rendered HTML fixture is exported by CI for review; no business data is used.

Initial test discovery found the existing 0.7.30 standalone name contract was not excluded from PHPUnit, causing a duplicate WordPress function fatal. It now runs separately; the contract itself is unchanged. Final test numbers and preview/package hashes will be appended after verification. Three incoming-copy expectations already failed in the November release; they remain separately reported, not silently reclassified as passes.

Before any later authorized deployment: compare installed source/version, fresh recovery checkpoints, stage the exact tested plugin package, verify explicit Control publication against a disposable private fixture, stable report/product/QR links and current/upcoming behavior, then obtain/observe Paulo's deployment authorization. No database restore or staging-to-live database copy. New snapshot data requires this reader; an old plugin rollback alone would display old raw evidence and must not be used after actual retest publications without a reviewed data-aware rollback.

## Verified candidate checkpoint

Functional source `54b9bc68cc6a2c6446938669ac53b990bee447a5`. [Native test run43](https://github.com/Beringela001/coa-Plugin/actions/runs/49970465542): PHP8.1 and8.2 with WordPress6.5.5/MySQL8, **7 focused tests /77 assertions passed on both**. Full suite on both:366tests/2352assertions,3failures,5skipped, no errors. The failures are the same incoming carousel/default-copy expectations documented in the November9 release: `test_one_most_advanced_incoming_card_renders_second_with_privacy_safe_data`, `test_compact_variant_uses_truthful_incoming_state_without_fake_results`, and `test_report_copy_does_not_change_product_carousel_workflow_text`. CI is therefore red; it is not represented as a full green suite.

Standalone exact-current report evidence, report navigation and0.7.30name-source contracts pass. Native tests also render the actual report template and assert both original/new PDF links, old/new measurements and unchanged canonical URL. The review fixture is fictional (`RETEST-STABLE`), generated by WordPress in CI. Its document/image URLs are fixture references and are not real hosted lab files. It omits the live theme shell and its inherited fonts; it does not demonstrate a hosted Control→WordPress end-to-end publication.

Browser review of that fixture at1280×900 and390×844: prior-report disclosure expands, results/PDF/lab/page links visible, document width does not exceed viewport. Saved [desktop](retest-preview-2026-12-16/report-desktop.jpg) and [mobile](retest-preview-2026-12-16/report-mobile.jpg) images show the actual candidate template. Temporary viewport override reset. The full-page capture API failed; viewport captures succeeded.

Read-only public check on December16: BPC compound still selects BP1026232JP as current and BP1026295JP under Upcoming Batches / Testing passed. This confirms public selection at inspection time, not installed0.7.30source identity. No live publication or deployment was attempted.

Local PHP lint:130files passed. Built `dist/pepselect-coa-archive-0.7.31.zip`,124runtime files, SHA256 `6cf4ef517dfeba524205fbefc035d6121cb60a6fd87e390ece2a5af64a7227fd`; every packaged byte matches source and ZIP integrity passes. Package remains local and uninstalled. Both original BPC report routes and the matching `/product/bpc157-10/` resolve through public web reads; web results may be cached (current report result reported a five-day crawl age), so this is not fresh origin/hash verification.

Graphify updated:1871nodes/3455edges/172communities. Diagnostics:zero missing/dangling endpoints or collapsed pairs;4self-loops remain. The graph is supporting navigation only, not completeness/deployment proof. Runtime source and native tests establish the contract.

Final fixture/source follow-up `2e332326833c1bbdc0a17273a63794d5a6f38f73`: [run44](https://github.com/Beringela001/coa-Plugin/actions/runs/49971192211) repeats7/77focused pass and366/2352full with the same3failures/5skips on both PHP versions. Preview uses only frontend CSS plus the plugin's design variables. Desktop/mobile images refreshed from that native artifact and both widths rechecked with no overflow. Later closeout commits change documentation, images and graph only; runtime/package unchanged. Website coordinating owner accepted responsibility for the shared brain/inventory candidate notes. Control's actual workflow preview and broader Control checks are separate, pending its final review; no combined deployment claim.
