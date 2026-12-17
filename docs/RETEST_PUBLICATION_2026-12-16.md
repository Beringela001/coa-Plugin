# Retest publication candidate — December 16, 2026

State: feature branch only, **not deployed**. Paulo requires tests and the actual Control preview before deployment. No hosted report, customer message, stock, price or business record was changed by this work.

Owner: COA plugin. Control owns internal testing rounds, costs/vials, explicit owner action, file privacy, release decisions and notification suppression. Website coordinates review. Branch `codex/coa-retesting-20261216`; baseline `a206e50` (latest remote 0.7.30, December 6 name-source correction). Last shared installed release evidence is 0.7.29; installed 0.7.30 has not been independently verified. Candidate 0.7.31 preserves the newer source correction. Do not deploy over an unverified installed baseline.

## Reproduced gap and implementation

The existing endpoint mutates one evidence set on `ps_coa_test`; `certificate_version` is a label, not stored published history. Reusing it would discard previous public report evidence. The new explicit publication route retains immutable snapshots on the same post and uses the selected snapshot for existing frontend and REST field reads. One protected metadata value stores the complete report history and latest selection atomically. SQL status/stage/date indexes are updated afterward; ordinary post-update hooks invalidate existing caches. Neither report IDs nor test dates create physical batches or alter canonical/QR paths.

Original completed **published** approved/failed evidence becomes `legacy-{postId}` on the first new publication. Unpublished originals and pending/in-testing placeholders never enter public history. An explicitly published retest may therefore become the first public report. Control must never upload the original internal ILS files to WordPress to bootstrap that operation.

The public report keeps its original layout. Only the selected published round appears on the existing batch URL. Previously published evidence and attachment IDs remain available through the authenticated reports endpoint. Existing batch-to-batch history and FIFO selection are unchanged.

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

## Original layout verified on December 16, 2026

Paulo rejected the draft history panel. Commit `6230b3e` removes it, the alternate history renderer, and the standalone preview. The earlier screenshots and package are withdrawn. No staging or Live deployment occurred.

All 75 packaged templates, assets and frontend classes match both `d58a55c` (the documented 0.7.29 release) and `a206e50` (0.7.30 source) byte for byte. Neither baseline is missing a presentation file. This comparison checks source and package contents. It does not establish the exact currently installed version.

[WordPress test run 45](https://github.com/Beringela001/coa-Plugin/actions/runs/49971908795) passed all 7 retest tests and 78 assertions on PHP 8.1 and 8.2. The rendered batch page contains one PDF action, the new result and the selected PDF. The old measurement and PDF are absent from the page and retained in authenticated history. The checks cover first publication from a placeholder, privacy, retry handling, FIFO promotion, archive discovery and stable URLs. Report navigation, evidence, QR and carousel contracts also pass.

The full suite ran 366 tests and 2,353 assertions on each PHP version. Five were skipped. The same three pre-existing wording expectations for incoming reports and the product carousel still fail. The standalone name contract runs separately so its WordPress stubs do not collide with PHPUnit.

The local replacement package `dist/pepselect-coa-archive-0.7.31-original-layout.zip` contains 123 verified files. SHA-256 is `76cf2aee28391a666ffd306bf0a8a476be1b952d328d8ae1f608557fe15dfb02`. Graphify recorded 1,869 nodes and 3,454 edges with four self-loops and no dangling endpoints.

Control and Website owners were notified. The Website coordinator owns shared notes. Hosted integration remains untested. Before deployment, verify installed source and recovery options and test on staging after Paulo authorizes deployment. Once a real retest is published, reverting to the old plugin alone could show stale evidence because it cannot read snapshots.

## Deployed December 16, 2026 Eastern time

This release supersedes the earlier preview and source-only status above. Following Paulo's approval in the Website chat, the COA owner installed the original-layout build from `6230b3e` on Staging and then Live. The version option, active plugin and HTTP pages all report 0.7.31. Control deployment is tracked separately by the Control and Website owners.

### Installation and recovery

Verified both WordPress homes, installed sources and design settings over SSH. Saved manual file archives outside the site with settings exports and compared every archived file to the installed hashes. Recovery covers the plugin and its settings only. No MyKinsta snapshot was deleted or created, and no database or site push was used. Keep all order and inventory data in place during recovery. Before reverting code, check for any newly published snapshots and coordinate with Control to avoid exposing stale evidence.

| Environment | Starting version | Checkpoint UTC on Dec 17 | Original tar.gz SHA-256 | Installed manifest SHA-256 |
| --- | --- | --- | --- | --- |
| Staging | 0.7.30 | 04:49:25 | `eb1f798b9893cbb367162ee167731b3884505e5db2b2932f254b99cfadcf0e14` | `85640f87302ca910ba40ecbbe64ef85d1ba612ccff42dec15744636ad84fee29` |
| Live | 0.7.29 | 04:55:59 | `39ec946e2e5e36636396da89b409825c961787e381d12befd6a4dd8aee5d622f` | `08c32b6b7a3d61cbf9237632e0e6a66149c3e36971889ca96fae12e03a6efd5d` |

The verified ZIP above supplied only the changed files. Staging retained its line endings and composer.json. Live retained its existing documentation exclusions and received the 0.7.30 product matching change already on Staging. All 75 presentation files remained byte-identical to each site's own baseline. Both design settings matched. Readback verified all 124 Staging and 120 Live files. Manifest hashes cover sorted JSON maps of relative path to file SHA-256.

### Joint checks

Control used isolated SQLite records and the installed Staging WordPress REST handlers through SSH and WP-CLI with email, outbound HTTP and Woo webhook suppression. This exercised the actual publishing code and handlers, with a local transport adapter instead of production HTTP credentials.

- An incomplete placeholder acquired its first report on the same URL with one history entry. A previously completed batch retained its original PDF in authenticated history and showed only the new evidence publicly. Both new report pages and their PDF links returned 200. Anonymous history requests returned 401.
- The first run identified the physical unit readback mismatch. Control now checks the batch for that field. The corrected run verified the screen result, a held release on simulated mismatch and recovery by reading the same publication again. No duplicate publication was needed.
- A stale evidence update returned 409. Upcoming, Current and neutral transitions returned 200 and preserved the selected evidence and history. All tagged fixtures and files were removed. Their three page URLs returned 404.
- After the Live site cache purge, the testing archive, BPC-157 compound page and both batch pages returned 200 with the same text, markup structure, links and canonical URLs. Both existing PDF links returned PDF data. Anonymous history returned 401. Desktop and mobile user-agent requests agreed on all four pages and the product's main content, price, stock and COA links. Related product recommendations varied. The cart returned 200 and empty checkout redirected to cart as before.

No actual retest was published. No Live stock, order or notification test was performed. The earlier suite caveats remain in the test record above.
