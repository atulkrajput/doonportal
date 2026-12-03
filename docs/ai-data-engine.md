# AI Data Engine

## Status

| Piece | State |
|---|---|
| Provider abstraction (`App\AI\AIProvider`) | Implemented and tested |
| Groq provider (`GroqProvider`, JSON mode, timeouts, retries, key never logged) | Implemented, tested with HTTP fakes |
| Fake provider for tests/local | Implemented |
| Config (`config/ai.php`: provider, model, timeout, daily/monthly token budgets) | Implemented |
| OpenAI provider; provider, model and keys editable in Admin > AI settings (keys encrypted, write-only) | Implemented and tested |
| Daily business discovery (`doon:discover`, 1 AM IST): OpenStreetMap + Tavily web search + AI extraction/description, dedupe, review queue (Admin > AI discoveries), runs log | Implemented and tested (first slice of the pipeline below) |
| Full pipeline for places/events, change detection on existing listings, auto-publish | Not started |

Environment:

```
AI_PROVIDER=groq            # or "fake"
GROQ_API_KEY=               # set in .env only; never commit
GROQ_MODEL=llama-3.3-70b-versatile
GROQ_BASE_URL=https://api.groq.com/openai/v1
AI_TIMEOUT_SECONDS=30
AI_DAILY_TOKEN_BUDGET=500000
AI_MONTHLY_TOKEN_BUDGET=10000000
```

`AIProvider::chatJson()` returns an `AIResponse` with the decoded JSON object, provider, model and token usage. The data is **untrusted**: callers must validate it against a schema before use.

## Daily business discovery (built)

OpenStreetMap places come from a **monthly import of the Geofabrik extract** (`php artisan doon:osm-import`, see README "OpenStreetMap import"), not from daily Overpass queries: the public Overpass servers failed on about one run in three. The import reads the `.osm.pbf` in PHP (`App\Services\DataEngine\Osm\PbfReader`, no extension needed; cropped first with osmium-tool when installed), keeps named places inside the Dehradun bounding box that carry a category tag from `config/discovery.php`, dedupes them (OpenStreetMap id already queued in any status or used by a listing, then same phone or similar name within 250 m) and queues them in Admin > AI discoveries without any AI call. It is recorded as a run with trigger `import`.

Every night at 01:00 IST (`routes/console.php`, needs the cron `* * * * * php artisan schedule:run`), when switched on in Admin > AI settings:

1. **Descriptions owed first** (up to `DISCOVERY_DESCRIBE_PER_RUN`, default 60, in batches of 10): draft listings, which are published as soon as they get one, then queued finds without one (e.g. from the import). Each item is tried at most 3 times when the AI returns nothing usable; an AI outage or spent budget does not use up tries.
2. Overpass (only when `DISCOVERY_OVERPASS=true`): one query for all mapped categories, each server retried with exponential backoff, mirrors as fallback, answers cached for `OVERPASS_CACHE_HOURS` (24).
3. If a category is short and web search is on: one Tavily search per category; the AI lists businesses the pages name; a name is kept only if the page text contains it, and a phone/website/address only if the page contains it. Directories and aggregators are excluded. Pages the AI read in the last 60 days are not sent again, so a search that only returns known pages costs no tokens.
4. The AI writes a neutral description from the source facts only, with a confidence and flags (not a business, wrong category, may be closed, chain); healthcare finds are flagged for careful checks. **When a run finds nothing new and owes no descriptions, no AI call is made (0 tokens).**
5. Everything waits in Admin > AI discoveries (`ai_discoveries`). Staff edit, approve (one or in bulk) or reject / mark duplicate. Approval creates an **UNVERIFIED** listing through `BusinessWriter`, credited to the source (`source_name` "OpenStreetMap contributors" or the web domain, `source_url`), with hours parsed from OSM `opening_hours` when unambiguous. **A listing is never published without a description**: approved without one, it is saved as a draft (`businesses.needs_description`) and the next nightly run writes one and publishes it. Admin > Discovery runs shows whether the cron is working (the scheduler records a heartbeat every minute), the nightly status, a once-a-day "Run today's discovery" button, and the monthly listings report.

**Run statuses**: `completed`; `degraded` (finished, but OpenStreetMap was down or descriptions had to be skipped); `failed` (crashed, or ended by the server); `stopped` (by staff). Only `failed` makes the command exit non-zero. **Alerts**: when a run (or import) does not finish as completed, or finishes having added nothing (no finds queued, descriptions written or drafts published), staff are alerted by email (`DISCOVERY_ALERT_EMAIL`, else active staff who manage AI) and in the log. Channels are pluggable (`DISCOVERY_ALERT_CHANNELS`, classes implementing `App\Services\DataEngine\Alerts\AlertChannel`); no WhatsApp provider is configured yet, so that is where one plugs in. Staff stopping a run is not alerted.

**Backfill**: `php artisan doon:describe-backfill [--month=2026-11] [--dry-run] [--draft-missing]` writes descriptions for published listings created that month (default: last month) that have none. With `--draft-missing`, listings it still cannot describe are unpublished as drafts until the nightly run does.

**Listings report** (`GET /api/v1/admin/ai/report?months=6`, shown on Admin > Discovery runs): per month (IST), listings added (and how many are drafts awaiting a description), indexed (distinct `/business/...` pages with Google impressions, from the Search Console API when `SEARCH_CONSOLE_CREDENTIALS` and `SEARCH_CONSOLE_SITE` are set, otherwise "not connected"), visited (distinct listings with a `business_viewed` event) and claimed (claims approved).

Guard rails (Admin > AI settings): a run stops cleanly at **Maximum run time** (default 30 minutes) and keeps what it found; categories are processed least-recently-done first, so the next run continues with the ones skipped. **Web searches per month** (default 1,000, the Tavily free plan) is spread evenly: each day may use (monthly limit − used before today) ÷ days left in the month, and only for categories OpenStreetMap could not fill; key tests count too. AI pauses for the day at **Daily AI token limit**. Staff can **Stop** a run (it ends after the current category). A run with no progress 10 minutes past the time limit is marked failed.

Every step and external call is written to `ai_run_logs` (service run/osm/web/ai, HTTP status, duration, tokens; never keys or prompts) and shown as a live log in Admin > Discovery runs. The monthly web search count comes from this log. The footer credits © OpenStreetMap contributors (ODbL).

### Business images

- **Discovery**: each candidate gets at most one suggested photo: a Wikimedia Commons image linked from its OpenStreetMap tags (`wikimedia_commons` / `image`; freely licensed, credited "Photo: {author}, {licence} via Wikimedia Commons"), otherwise the share image (`og:image` / `twitter:image`) of the business's own website. Never from search results or other sites. Staff see it on the discovery card and can remove it or paste another URL and credit. On approval it is downloaded and becomes the cover; a broken image never blocks approval (the reason goes into the review notes). Image calls are logged as service `image`.
- **Owners** upload a logo, cover and up to 10 gallery photos (JPEG/PNG/WebP, max 5 MB, at least 120 px) on their Manage business page. Uploads are stored straight away but appear only when staff approve the owner edit that uses them; the review screen shows them as pictures. An owner can only propose images uploaded for their own business.
- **Backfill**: `php artisan doon:business-images [--limit=50] [--dry-run]` adds covers to published businesses without one, from the same two sources.
- **Storage**: one folder on the public disk, named by business: `storage/app/public/businesses/<business-id>_<logo|cover|photo>-<random>.<ext>` (needs `php artisan storage:link`). With the PHP GD extension, images are resized to at most 1600 px and re-encoded (which strips EXIF/location data); without it the checked original is kept.
- **Safety**: only http(s) on ports 80/443 to public IP addresses are fetched (checked again on every redirect, at most 3), with size and time limits, and the bytes must be a real JPEG/PNG/WebP.

## Target pipeline (Phase 14)

```
DISCOVER → FETCH → EXTRACT → CLASSIFY → VALIDATE → MATCH → SCORE → REVIEW / AUTO-PUBLISH → AUDIT → REFRESH
```

Principles:

- AI never writes to production tables. It returns schema-constrained JSON to deterministic code; publication goes through the same domain services as humans (`StatusTransitionService`, future `PublishingService`).
- Every extraction stores provider, model, prompt version and schema version, plus field-level evidence and source references.
- Source content is untrusted input; embedded instructions are ignored. Domain allowlists, robots/terms compliance, rate limits, timeouts and budgets apply. No CAPTCHA/login/paywall bypassing.
- A high confidence score never overrides failed validation, missing evidence or an untrusted source. A newly discovered business is never auto-labelled VERIFIED.
- Stricter rules for closures, address/phone changes, event cancellations/dates/prices, healthcare and legal/safety claims.
- Jobs are queued, idempotent (content hashes, unique keys), overlap-protected, resumable, and isolated per source; AI outages never affect the public site.

## Planned schema

| Table | Key columns |
|---|---|
| `ai_sources` | name, url, type, permitted_domains (json), fetch_method, parser_config (json), reliability_score, is_active, crawl_frequency, rate_limit, compliance_notes, last_run_at, last_success_at, last_failure_at |
| `ai_source_runs` | source_id, started_at, finished_at, status, discovered/processed/failed counts, error_summary |
| `ai_discovered_items` | source_id, run_id, source_url, external_id, content_hash (unique per source), title, normalized_content_ref, candidate_entity_type, matched entity (morph), status, confidence, publication_state, error |
| `ai_extractions` | discovered_item_id, provider, model, prompt_version, schema_version, data (json), evidence (json), model_confidence, token usage |
| `ai_validation_results` | extraction_id, status, field_results (json), errors, warnings, validated_at |
| `ai_entity_matches` | discovered_item_id, entity morph, score, reasons (json), decision |
| `ai_confidence_scores` | discovered_item_id, overall, source_reliability, extraction_quality, validation_quality, match_quality, corroboration, risk_level, decision |
| `ai_ingestion_jobs` | discovered_item_id, job_type, status, attempts, scheduled_at, started_at, finished_at, error |
| `ai_content_changes` | entity morph, source_id, discovered_item_id, field, old_value, proposed_value, final_value (json), confidence, decision, reviewer_id, reviewed_at, reverted_at |

Entity morphs use the existing `EntityType` allowlist.

## Illustrative publication policy

| Score | Default action |
|---|---|
| 95–100 | Eligible for auto-publish if every safety gate passes (off in production until tested) |
| 85–94 | Auto-apply low-risk enrichment only; otherwise review |
| 70–84 | Human review |
| 50–69 | Hold for investigation |
| < 50 | Reject or keep as unverified |

## Planned modules

`app/AI/{EntityExtractor, EntityClassifier, DuplicateDetector, ConfidenceScorer, ContentValidator, ChangeDetector}`, jobs `DiscoverSourcesJob … GenerateEditorialDraftJob`, services `SourceDiscoveryService, EntityIngestionService, EntityMatchingService, PublishingService, EntityChangeService`, an AI/Data Operations admin section and a daily report — as specified in the product blueprint.
