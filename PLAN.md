# Pixelforge Image Generation App — Project Plan

## Goal

Build the required Laravel, Vue, and Inertia app for the Senior Product Engineer assessment. Users sign in, submit image-generation requests, see an honest cost estimate, and follow each generation through completion. Successful generations are charged Pixelforge's exact provider cost plus a 25% markup. Failed generations are free.

Prioritize exact billing, reliable asynchronous state, and clear user feedback. The required generation flow, credit balances, and admin report stretch goal are implemented. Deployment and live provider verification remain prerequisites before submission.

## Assessment constraints and provider behavior

- Pixelforge generation requests are asynchronous.
- Only successful generations are billed by Pixelforge.
- Provider rates are per million tokens and are returned as decimal strings.
- Text token usage is approximate before generation; reasoning usage is only known after generation.
- Output tokens are fixed by quality and image size; each reference image uses 765 input image tokens.
- The API exposes an idempotency key for safely retrying ambiguous create requests.
- Webhooks are signed over the timestamp and raw request body. Delivery is at least once, may be out of order, and can arrive before the create response.
- Image URLs expire after 24 hours.
- Provider usage is grouped by the UTC date on which a generation completed.
- API keys and webhook secrets are environment-specific. Keep them in deployment secrets, never source control.

## Proposed application structure

Keep the implementation small, with clear boundaries:

- **Action classes for writes:** controllers and jobs delegate each write workflow to an action, such as `CreateGenerationAction`, `HandlePixelforgeWebhookAction`, and `ReconcileGenerationAction`. Each action exposes exactly one public operation, `execute()`; apart from its constructor, all other methods are private. Keep controllers lean and make the action's orchestration explicit.
- **Service classes when needed:** use services for reusable capabilities, such as the Pixelforge API client and exact pricing calculator. Do not use a service as a second home for a write workflow that belongs in an action.
- **Generation action:** validate and persist the local request before calling Pixelforge; reconcile provider responses and ambiguous failures.
- **Webhook endpoint/action:** the controller verifies the signature against the raw body, then delegates deduplication and state changes to an action.
- **Polling command/job:** periodically find stale non-final generations and delegate reconciliation writes to an action.
- **Inertia pages:** generation form with live estimate, and the signed-in user's generation history and status details.

Use Laravel 13's official Vue/Inertia authentication starter with its default responsive UI and public registration. The setup uses PostgreSQL and the current Inertia/Vue adapter. Keep authorization scoped to the signed-in user for all generation history and detail queries.

## Database design

### users

Use the authentication starter kit's users table with an `is_admin` boolean defaulting to false. Keep the flag out of public registration and profile update input. Grant or revoke it through the `users:admin {email} {access}` Artisan command.

### generations

One row per local request. This is the source of truth for ownership, provider state, and billing.

| Column | Purpose |
| --- | --- |
| `id` | Local UUID primary key, generated before contacting Pixelforge |
| `user_id` | Owner; foreign key to users |
| `idempotency_key` | Unique UUID sent to Pixelforge and reused for retries |
| `pixelforge_id` | Nullable, unique provider generation ID |
| `submission_state` | Local create-request state: `pending`, `accepted`, `rejected`, or `outcome_unknown` |
| `provider_status` | Nullable Pixelforge lifecycle state: `queued`, `processing`, `succeeded`, or `failed`; null until a provider acceptance is known |
| `prompt` | Submitted prompt |
| `size`, `quality` | Requested generation options |
| `reference_images` | JSON array of validated HTTP(S) URLs |
| `estimate_usage` | JSON snapshot of the token assumptions/ranges used to produce the estimate |
| `estimate_rate_input_text`, `estimate_rate_input_image`, `estimate_rate_output`, `estimate_rate_reasoning` | Exact pricing endpoint rates used for the displayed estimate, DECIMAL(10,2) |
| `provider_rate_input_text`, `provider_rate_input_image`, `provider_rate_output`, `provider_rate_reasoning` | Authoritative rates returned for the accepted generation, DECIMAL(10,2) |
| `estimated_provider_cost_min`, `estimated_provider_cost_max` | Lower/upper provider-cost estimate, DECIMAL(18,9) |
| `estimated_user_charge_min`, `estimated_user_charge_max` | Lower/upper user-charge estimate including markup, DECIMAL(18,10) |
| `input_text_tokens`, `input_image_tokens`, `output_tokens`, `reasoning_tokens`, `total_tokens` | Final usage counts; nullable until known |
| `actual_provider_cost` | Exact provider cost, DECIMAL(18,9), zero for failed/rejected generations |
| `actual_user_charge` | Exact charge including markup, DECIMAL(18,10), zero for failed/rejected generations |
| `image_url`, `image_url_expires_at` | Provider's signed image URL and expiration for history display |
| `failure_code`, `failure_message` | Provider rejection/failure details safe to show to the user |
| `submitted_at`, `started_at`, `completed_at` | Provider acceptance, processing start, and terminal completion times |
| `reconciliation_attempted_at` | Last scheduled provider reconciliation attempt; throttles retries without mutating `updated_at` |
| `submission_attempts` | Number of idempotent generation-create requests made, used to bound rapid transient-response retries |
| `next_attempt_at` | Earliest time a scheduled submission retry or provider reconciliation may run |

Add indexes for user history `(user_id, created_at)`, stale local submissions `(submission_state, updated_at)`, provider reconciliation `(provider_status, updated_at)`, reconciliation throttling `(submission_state, reconciliation_attempted_at)` and `(provider_status, reconciliation_attempted_at)`, scheduled attempts `(submission_state, next_attempt_at)` and `(provider_status, next_attempt_at)`, and completed-cost reporting `(completed_at)`. Enforce uniqueness on `idempotency_key` and non-null `pixelforge_id`.

Use exact decimal database columns or integer subunits in application logic. Never convert provider money strings to PHP/JavaScript floating-point values. Provider costs retain nine decimal places; the 25% markup can require ten, so user charges use ten decimal places.

### pixelforge_events

A compact webhook inbox for deduplication and audit:

| Column | Purpose |
| --- | --- |
| `id` | Local primary key |
| `event_id` | Unique Pixelforge event ID |
| `generation_id` | Nullable local generation relationship, retained as null if the generation is deleted |
| `pixelforge_generation_id` | Nullable provider generation ID (for example, ping events have none) |
| `event_type` | Event type |
| `received_at` | Receipt timestamp |

Do not persist secrets. Avoid storing full webhook payloads by default because they duplicate prompts and image URLs; add a payload hash or redacted diagnostic fields only if operational debugging requires them.

### credit_accounts and credit_ledger_entries

Each user has one credit account. Store balances as signed integer subunits at the generation charge scale of 10 decimal places, avoiding floating-point arithmetic. `balance_subunits` is the settled balance and may become negative if exact provider usage exceeds the reserved estimate; `reserved_subunits` tracks holds for in-flight generations. Available credits are balance minus reservations.

The ledger is append-only and records each balance or reservation change with before/after values and a unique idempotency key. Generation reservation, exact successful charge, and failure release each have at most one entry per generation. Demo top-ups add $1, $5, or $10 and are clearly labeled as non-payment credits. Accounts are created on first top-up or generation submission.

## Pricing and estimates

Fetch current pricing from Pixelforge's public pricing endpoint and cache it briefly for the estimate UI. Persist the estimate inputs and rates used with the local generation. Store the generation response's returned rates separately; they are authoritative for final billing and must not overwrite the estimate snapshot.

Compute the estimate as a range:

- Text tokens: estimate `ceil(Unicode character count / 4)`, with the documented ±15% variance.
- Image tokens: exactly 765 per reference image.
- Output tokens: exact for the chosen quality and size.
- Reasoning tokens: use the documented minimum and maximum for the selected quality.
- Convert both ends of the provider-cost range to a user-charge range using the 25% markup.

When final usage arrives, compute each token category at its generation-specific rate per million, sum without rounding, and apply the 1.25 multiplier exactly. No floating point or early rounding. Store the exact values; format customer-facing USD amounts to two decimal places using decimal-safe half-up rounding. Label estimates as approximate and make clear displayed prices are rounded to the nearest cent.

## Generation and webhook workflow

1. Validate prompt length, size, quality, and at most four HTTP(S) reference URLs.
2. Create the local generation row with `submission_state=pending`, a null `provider_status`, a UUID, and an idempotency key.
3. Send the UUID as a string metadata value to Pixelforge, along with the idempotency key.
4. Save the returned provider ID and rates, set `submission_state=accepted`, and set `provider_status` from the response. Update conditionally so a webhook that already marked the row terminal is never overwritten.
5. On a definite rejection (such as content policy or overload), set `submission_state=rejected`, leave `provider_status` null, and store a useful message; charge zero.
6. On a timeout or ambiguous transport error, set `submission_state=outcome_unknown` unless a webhook already established acceptance. Retry only with the same idempotency key so the provider cannot create a duplicate.
7. On retryable HTTP responses (rate limit, concurrency limit, or server overload), honor `Retry-After`, apply bounded exponential backoff, and cap rapid create attempts at seven so transient concurrency limits can outlast the provider's documented 60–90 second generation window. If a prior request has an ambiguous outcome, never treat retry exhaustion as proof of rejection: keep its credit reservation and continue checking with the same idempotency key at a low frequency until a provider response or webhook establishes the outcome. A daily quota error is surfaced without automatic retries for requests known not to have been accepted.
8. For each webhook, verify the timestamped HMAC against the raw body using constant-time comparison and reject timestamps older than five minutes.
9. In one database transaction, insert the webhook event (unique event ID), find/attach the generation via metadata UUID or provider ID, set `submission_state=accepted`, and apply `provider_status`/usage/cost updates. Return success for an already-recorded event.
10. Never move a terminal provider status (`succeeded` or `failed`) back to a non-terminal state. Treat succeeded and failed as final.
11. Run scheduled reconciliation for stale accepted generations whose provider status is `queued`/`processing`, and for `outcome_unknown` or retry-scheduled submissions. Retrieve by provider ID when known; when acceptance is still unknown and no provider ID is stored, retry creation with the same idempotency key. Apply the same terminal-state rules.

The local row exists before the provider request and carries the UUID in metadata. This handles the documented webhook-before-create-response race. Database uniqueness and transaction locking protect against concurrent duplicate deliveries.

## User experience

### Generate page

- Prompt editor, size and quality selectors, and up to four reference image URLs.
- Live estimated user-charge range before submission.
- Clear statement that the amount is an estimate and successful usage determines the final charge.
- Submission progress and actionable errors for validation, provider limits, overload, and content-policy rejection.

### History page

- Newest generations first, scoped to the signed-in user.
- User-facing status labels derived from both fields: submitting/pending, queued, processing, succeeded, failed, rejected, and unclear provider outcomes.
- Prompt, options, estimated range, final charge, and failure explanation.
- Show the image while its signed URL remains valid; explain when it has expired.
- Use Inertia's polling helper to partially reload generation data every three seconds while visible generations are active; stop polling when they are terminal. Poll the app database, not Pixelforge, from the browser.

## Build sequence

1. Scaffold Laravel with Vue, Inertia, authentication, and the chosen database.
2. Add migrations/models for generations and webhook events, constraints, and indexes.
3. Implement the exact-money calculator and pricing endpoint client.
4. Build estimate and generation submission flow with local-first persistence and idempotency.
5. Implement signed, deduplicated, order-safe webhook handling.
6. Build generation history and status refresh/polling; add scheduled stale-generation reconciliation.
7. Exercise provider scenarios deliberately: `[succeed]`, `[fail]`, `[slow]`, `[duplicate]`, `[blocked]`, and `[overloaded]`.
8. Configure separate local/deployed Pixelforge keys, expose a public webhook URL, deploy, and leave sample generations for review.
9. Add customer credit accounts, append-only integer-subunit ledger entries, demo top-ups, and atomic estimate reservations; settle exact charges once or release reservations on terminal failure.
10. Add an admin-only report by UTC completion day and user, compare provider costs with Pixelforge `GET /v1/usage`, and expose admin access through the user flag and console command.

## Remaining setup and deployment prerequisites

- PostgreSQL is the selected database for local development and deployment. Configure its credentials before running migrations.
- Choose a public host and provision its PostgreSQL database and scheduler before deployment.
- Create separate local and deployed Pixelforge API keys and signing secrets, then configure the deployed public webhook URL.
- Pricing estimates use a five-minute cache TTL. Expired provider image URLs show an expired state; the app does not copy images to permanent storage.
