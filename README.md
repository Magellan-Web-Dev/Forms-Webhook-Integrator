# Forms Webhook Integrator

A WordPress plugin that forwards Elementor Pro form submissions — classic forms and Atomic forms — and any other form to one or more configurable webhook endpoints as a structured JSON payload. Includes an admin settings UI, optional HMAC request signing, automatic background retries for failed deliveries, a per-endpoint Delivery Log with label-based filtering, a read-only REST API, and automatic updates from GitHub releases.

---

## Requirements

| Requirement | Minimum |
|---|---|
| PHP | 8.1 |
| WordPress | 6.3 |
| Elementor Pro | Any version that provides `elementor_pro/forms/new_record` (classic forms) |
| Elementor Pro Atomic Forms | Elementor and Elementor Pro 4.2.3+ with the Atomic Form module active (Atomic forms only) |

Elementor Pro is required only for the built-in Elementor bridges. Other form plugins can integrate via the [public action hook](#public-action-hook). When Elementor Pro or its Atomic Form module is unavailable, the Atomic integration stays dormant and nothing else is affected.

---

## Installation

1. Download the latest release ZIP from [GitHub Releases](https://github.com/Magellan-Web-Dev/Forms-Webhook-Integrator/releases).
2. In WordPress admin go to **Plugins → Add New → Upload Plugin** and upload the ZIP.
3. Activate **Forms Webhook Integrator**.
4. Go to **Webhook Integrator → Settings** to configure the endpoint.

Once at least one webhook URL is saved, the **Webhook Status** toggle appears. The webhook will not fire until the toggle is set to **Active**.

---

## Elementor Forms — Classic and Atomic

Elementor Pro ships two different form systems and this plugin supports both. They differ only in how a submission reaches the plugin; everything after that point is identical.

| Form type | How it connects |
|---|---|
| **Classic Elementor form** (the *Form* widget) | **Captured automatically.** Nothing to configure — every submission is forwarded as soon as the webhook is Active, through Elementor's `elementor_pro/forms/new_record` hook. |
| **Atomic form** (the *Atomic form* element, `e-form`) | **Opt in per form.** In the Elementor editor, select the Atomic form element and add **Forms Webhook Integrator** under *Actions after submit*. Atomic forms run an explicit list of actions on submit, so nothing is sent until that action is selected. |

Once connected, Atomic submissions run through exactly the same pipeline as classic ones: the same webhook endpoints, the same JSON payload, the same [request signing](#request-signing-hmac), the same Delivery Log entries, the same [Excluded Forms](#excluded-forms) list, the same [per-form overrides](#specific-form-url-query-and-headers), and the same [Webhook Failure Mode](#failure-handling--background-retries) retry policy. Atomic forms are discovered from the site's Elementor data and appear in the settings UI under their configured **Form name**.

### Elementor's native "Webhook" action is separate

Elementor Pro's built-in **Webhook** action POSTs a flat body to a URL typed into the form itself. It is **not** required for this integration — leave it unselected. If both are selected, each sends its own independent request: Elementor's to its own URL, this plugin's to the endpoints configured in Webhook Settings. **Email** and **Collect submissions** also continue to work normally alongside it.

### Atomic field names

Atomic field IDs are opaque element IDs, so `submission_data` keys use each field's editor **label** where Elementor supplies one, falling back to the raw field ID. Two fields sharing a label are disambiguated with an ID suffix (e.g. `Name_e1a2b3c`) rather than overwriting one another. Multi-value fields — checkbox groups, multi-selects, and uploaded-file URL lists — are sent as JSON arrays.

The payload's [`fields` array](#the-fields-array) keeps the original Atomic field ID in `id` and the label in `label` for every field, so receivers can match on the stable ID instead of the label-based `submission_data` key. Classic forms use the field ID both as the `submission_data` key and as `fields[].id`, with the field's label in `fields[].label`.

### Behaviour when the integration is off

If a form already has this action saved and the webhook is later switched to **Inactive**, or the form is on the **Excluded Forms** list, the action sends nothing and reports a successful no-op — the visitor's submission is never failed.

### Visitor-facing errors on Atomic forms

With **Show error to visitor**, this action returns a failed result to Elementor, which records it in the action results and the Submissions action log. Note that Elementor Pro 4.2.3 only switches an Atomic form into its error state for actions that fail through its own internal failure path, so a returned failure — from this action or from Elementor's own native Webhook action — does not by itself show the visitor an error. The failure is always recorded in the Delivery Log. **Retry in background** (the default) is unaffected: failed deliveries are queued and replayed exactly as they are for classic forms.

---

## Settings

All settings live under **Webhook Integrator → Settings** in the WordPress admin.

### Webhook Status

A toggle that enables or disables the webhook globally. The toggle is hidden until a webhook URL has been saved. Setting the status to **Inactive** stops all webhook POSTs without removing any configuration.

### Webhook Settings

#### Webhook Endpoints

The settings page starts with a single webhook block. Use **+ Add Additional URL** to add more endpoints; the second and subsequent blocks each have a **Remove** button. When more than one endpoint is configured, every form submission is sent to **all** of them in sequence, with each endpoint producing its own separate entry in the [Delivery Log](#delivery-log).

Each webhook block contains:

| Field | Description |
|---|---|
| **Webhook URL** | The full URL the plugin POSTs JSON to for this endpoint on every form submission. |
| **Label** | An optional human-readable name for this endpoint (e.g. `CRM`, `Slack`). Labels appear as coloured badges on Delivery Log entries and are available as a filter on the Delivery Log page. |
| **Signing secret** | *Optional, since 3.1.0.* When set, requests to this endpoint are signed with it instead of the shared **Signing secret (HMAC)**, so one receiver never holds the key that signs requests for the others. A status line under the field shows which secret currently applies to this block (its own, the shared one, or none) and flags unsaved changes. See [Request Signing (HMAC)](#request-signing-hmac). |
| **Test Webhook** | Sends a lightweight test payload (`{"msg": "Webhook submission test"}`) to the URL currently typed in this block's URL field. Displays the HTTP response code inline without saving, and persists the result so it is visible on the next page load for that specific endpoint. See [Test Webhook and unsaved changes](#test-webhook-and-unsaved-changes). |

#### Test Webhook and unsaved changes

**Test Webhook** uses what is currently on the page, **including unsaved edits**, so a new URL or secret can be checked before saving:

- The URL typed in that block.
- That block's signing secret, or — when it is empty — the value currently in the shared **Signing secret (HMAC)** field. If neither is filled in, the test is sent unsigned.
- Custom headers (global headers) always come from **saved** settings.

A signed test's result message names which secret signed it (*"Signed with this webhook's own secret."* or *"Signed with the shared signing secret."*), never the secret itself. An unsigned test shows the same message as before 3.1.0. This works the same for blocks added with **+ Add Additional URL** and for blocks that move up after another is removed.

Form submissions and background retries always use **saved** settings. The status line under each secret field says so when it shows an unsaved change.

#### Other Settings

| Field | Description |
|---|---|
| **Webhook Failure Mode** | What happens when a webhook delivery fails for an **Elementor form** submission. **Retry in background** (default): the visitor still sees a successful submission and the failed delivery is retried automatically in the background. **Show error to visitor**: the form displays an error message immediately. See [Failure Handling & Background Retries](#failure-handling--background-retries). |
| **Signing secret (HMAC)** | *Optional, since 3.1.0.* A shared secret used to sign requests to every endpoint that has no signing secret of its own. When any secret applies, each request carries an `X-FWI-Signature: sha256=<hex>` header. Leave it, and every endpoint secret, empty to keep sending unsigned requests, which is the default and how existing installations behave after upgrading. See [Request Signing (HMAC)](#request-signing-hmac). |
| **Global Headers** | Custom HTTP headers included on every webhook request to every endpoint (e.g. `Authorization: Bearer …`). Added via a key/value builder; any header here is merged after `Content-Type: application/json`. While signing applies, a header named `X-FWI-Signature` (in any letter case) is replaced by the generated signature; when signing is off it is sent as configured. |
| **Global URL Query Parameters** | Key/value pairs appended as a query string to every webhook URL on every request, and also sent in the payload's `custom_parameters` block. Also includes an **Include Page URL Parameters** checkbox — when enabled, any query parameters present in the URL of the page where the form was submitted (e.g. `?utm_source=google&gclid=…`) are automatically appended to the webhook URL on every form submission. |
| **Client First Name** | Embedded in the `website_info.client` block of every payload. |
| **Client Last Name** | Embedded in the `website_info.client` block of every payload. |
| **Client ID** | Optional identifier sent as `website_info.client.id` in every payload. Leave blank if not needed. |
| **Website ID** | Optional identifier sent as `website_info.id` in every payload. Leave blank if not needed. |
| **Block Submissions Outside US** | When set to **Yes**, any submission where the sender's IP resolves to a country other than the United States is rejected before the webhook fires. Defaults to **Yes**. |
| **Log Retention** | How long log entries are kept before the daily purge removes them. Options: 1, 3, 6, 12, or 24 months. Defaults to 3 months. |

### Excluded Forms

A list of Elementor form names that should **not** trigger the webhook even when the webhook is active. Add a form from the dropdown selector; remove it from the list with the **Remove** button. Only forms detected in the site's Elementor data appear in the dropdown — both classic form widgets (`form_name` setting) and Atomic form elements (`form-name` setting).

### Specific Form URL Query And Headers

Per-form overrides for URL query parameters and request headers. Each active (non-excluded) Elementor form — classic or Atomic — is listed here with its own controls for:

- **Form ID** — an optional identifier sent as `form_id` directly alongside `form_name` in the webhook payload for that form's submissions only.
- **Include Page URL Parameters** — a checkbox that enables page URL parameter passthrough for this form only, regardless of the global setting. When enabled, query parameters from the page URL are appended to the webhook URL for that form's submissions.
- **URL Query Parameters** — appended on top of the global query parameters for that form's requests only. Also sent in the payload's `custom_parameters` block, where they override any global parameter of the same name.
- **Request Headers** — merged after the global headers for that form's requests only. Like global headers, they cannot override the generated `X-FWI-Signature` header while signing applies.

Per-form settings are preserved in the database even while a form is excluded, so the configuration is restored automatically when the form is re-enabled.

#### Page URL parameter precedence

When page URL parameters are included, they are merged in the following order (later values override earlier ones for any shared key):

1. Global URL query parameters (configured in Webhook Settings)
2. Page URL parameters (from the submitting page's URL)
3. Per-form URL query parameters (the highest priority)

---

## Webhook Payload

Every webhook POST sends `Content-Type: application/json`, plus an `X-FWI-Signature` header when a signing secret applies (see [Request Signing (HMAC)](#request-signing-hmac)), with the following body structure:

```json
{
  "website_info": {
    "name": "My Site",
    "url": "https://example.com",
    "id": "site-123",
    "client": {
      "first_name": "Jane",
      "last_name": "Smith",
      "id": "client-456"
    },
    "page": {
      "url": "https://example.com/contact",
      "query": {
        "utm_source": "google",
        "utm_medium": "cpc"
      }
    }
  },
  "form_name": "Contact Form",
  "form_id": "contact-form-01",
  "custom_parameters": {
    "source": "microsite",
    "campaign": "spring"
  },
  "submission_data": {
    "name": "John Doe",
    "email": "john@example.com",
    "services": ["SEO", "PPC"],
    "message": "Hello!",
    "consent": "on"
  },
  "fields": [
    { "id": "name", "label": "Name", "value": "John Doe" },
    { "id": "email", "label": "Email Address", "value": "john@example.com" },
    { "id": "services", "label": "Services", "value": ["SEO", "PPC"] },
    { "id": "message", "label": "Message", "value": "Hello!" },
    { "id": "consent", "label": "Consent", "value": "on", "acceptance_text": "I agree to the Privacy Policy" }
  ],
  "client_location_data": {
    "city": "Chicago",
    "region": "Illinois",
    "region_code": "IL",
    "country_name": "United States",
    "postal": "60601",
    "latitude": "41.8781",
    "longitude": "-87.6298",
    "timezone": "America/Chicago",
    "ip": "203.0.113.5"
  },
  "timestamp": {
    "date": "2026-12-21",
    "time": "14:32:00",
    "datetime": "2026-12-21T14:32:00Z"
  }
}
```

`submission_data` keys are the Elementor field IDs for classic forms (and the field labels, falling back to field IDs, for Atomic forms); values are sanitised strings, or arrays of sanitised strings for multi-value fields. When a submission has no fields at all, `submission_data` is omitted, as in earlier versions. `fields` carries the same values again with each field's ID and label — see [The `fields` array](#the-fields-array). `website_info.id` is the optional identifier configured in Webhook Settings (empty string when not set). `website_info.client.id` is the optional client identifier configured in Webhook Settings (empty string when not set). `website_info.page.url` is the clean URL of the page the form was submitted from (no query string), and `website_info.page.query` is an associative array of any URL parameters that were present on that page — both derived from the HTTP referrer. `form_id` is an optional per-form identifier configured in the Specific Form URL Query And Headers section (empty string when not set). `custom_parameters` is an associative array of the configured URL query parameters — the global query parameters merged with that form's per-form query parameters, where a per-form key overrides the same global key. It is always present (an empty array when none are configured). Parameters from the page URL are **not** included there; they are reported in `website_info.page.query`. `client_location_data` is populated via a live lookup to [ipapi.co](https://ipapi.co). If the IP cannot be resolved, the block contains an `"error"` key instead of location fields.

HTTP `200`, `201`, `202`, and `204` responses are treated as success. Any other status code, or a transport-level error, is recorded as a failure.

### The `timestamp` block

All three values describe the same instant (when the submission was processed) and are always in **UTC**.

| Key | Format | Example | Since |
|---|---|---|---|
| `date` | `YYYY-MM-DD` | `2026-12-21` | Unchanged from earlier versions |
| `time` | `HH:MM:SS` (24-hour) | `14:32:00` | Unchanged from earlier versions |
| `datetime` | ISO 8601 UTC, `YYYY-MM-DDTHH:MM:SSZ` | `2026-12-21T14:32:00Z` | 3.1.0 |

`datetime` always equals `date + "T" + time + "Z"`, and it is always present; there is no setting to turn it off. When a submission goes to several endpoints, all of them receive the same timestamp.

> **Compatibility:** `date` and `time` keep their names, formats, and time zone. Receivers that ignore unknown keys need no changes. A receiver that validates `timestamp` against an exact schema must allow the new `datetime` key. A [background retry](#failure-handling--background-retries) re-sends the original body, so it carries the original submission time, and a retry queued before 3.1.0 has no `datetime`. Existing Delivery Log entries are not rewritten.

### The `fields` array

Since 3.0.0, every submission payload has a top-level `fields` key: a JSON array with one object per submitted field, in the same order as the `submission_data` keys.

| Key | Description |
|---|---|
| `id` | The field's identifier (see the table below). Passed through as supplied, like `submission_data` keys. |
| `label` | The field's human-readable label, sanitised as text. An empty string when no label is known. |
| `value` | Exactly the value stored under the matching `submission_data` key: a sanitised string, or an array of sanitised strings for multi-value fields (checkbox groups, multi-selects, uploaded-file URL lists). |
| `acceptance_text` | **Optional.** The consent wording shown next to an acceptance checkbox, sanitised as plain text (markup such as a privacy-policy link is reduced to its visible wording). The key appears only when the field has non-empty acceptance text. Otherwise it is left out entirely, never sent as `null` or `""`. |

`fields` is always present and always a JSON array. It is `[]` when the submission has no fields.

`acceptance_text` never appears in `submission_data`, and receivers should treat it as optional on every entry. Where it comes from:

- **Classic Elementor:** each Acceptance field's **Acceptance Text** setting. It is sent whether or not the visitor ticked the box; `value` tells you which (`"on"` when ticked, `""` when not).
- **Atomic Elementor:** never included. Atomic forms have no acceptance field type, and Atomic checkboxes carry no text of their own.
- **Public API:** included for structured entries that supply a string `acceptance_text`; never for legacy values. See [Field Input Formats](#field-input-formats).

How keys, IDs, and labels are chosen depends on where the submission came from:

| Source | `submission_data` key | `fields[].id` | `fields[].label` |
|---|---|---|---|
| Classic Elementor form | Field ID | Field ID (same as the key) | The field's label (the record's `title`); `""` when unavailable |
| Atomic Elementor form | Field label, falling back to the field ID; duplicate labels get an ID suffix (e.g. `Name_e2`) | The original Atomic field ID | The field's editor label; `""` when none is set |
| Public API: legacy value | The array key | The array key, as a string | `""` |
| Public API: structured entry | The array key | The supplied `id` | The supplied `label` |

For Atomic forms, `fields` keeps each field's original ID next to its label. Two fields that share a label remain two separate `fields` entries, each with its own ID, even though their `submission_data` keys are disambiguated.

> **Compatibility:** `submission_data` is unchanged: same keys, same value types, same array handling. Existing mappings keep working. Receivers that ignore unknown keys need no changes. A receiver that validates the body against an exact JSON schema (for example `additionalProperties: false`) must be updated to allow the new top-level `fields` property. Payloads are also larger, because each submitted value now appears twice.

---

## Failure Handling & Background Retries

The **Webhook Failure Mode** setting controls what an Elementor form visitor experiences — on classic and Atomic forms alike — when one or more webhook deliveries fail (for example, when an endpoint is temporarily down):

- **Retry in background** (default) — the form shows its normal success state, so visitors never see an error for a temporary outage and are not tempted to re-submit. Each failed delivery is retried automatically on a backoff schedule: roughly **5 minutes**, **30 minutes**, **2 hours**, **6 hours**, and finally **16 hours** after the previous attempt — up to 5 retries spanning about 24 hours in total, so short blips recover within minutes while an overnight outage is still covered. After the sixth failed attempt the delivery is abandoned; every attempt remains visible in the Delivery Log.
- **Show error to visitor** — the form displays an error message immediately when any delivery fails (the original behavior).

How retries work:

- **Only the endpoints that failed are retried.** With multiple webhooks configured, endpoints that already accepted the submission are never sent a duplicate.
- **The original request is replayed** — same URL (including query parameters), same headers, same JSON body byte for byte (including its `fields` array and `timestamp`) — even if the webhook settings change between the submission and the retry. The one exception is the `X-FWI-Signature` header of retries queued by 3.1.0 or later, which is recomputed from the endpoint's current saved secret on each attempt; see [Retries, rotation, and removed endpoints](#retries-rotation-and-removed-endpoints). Retries queued by an earlier version are replayed exactly as they were queued.
- **Every attempt is logged.** Retry attempts appear as their own Delivery Log entries with the attempt number appended to the webhook label, e.g. `CRM (retry 2/6)`, making them easy to correlate with the original failed entry.
- **The schedule is tunable per site.** The delays are filterable via `fwi_retry_schedule` (an array of seconds before each retry), so an individual site can shorten or stretch the backoff without code changes to the plugin.
- **Scope: Elementor submissions only** (classic and Atomic). Submissions sent through the [`fwi_submission` action hook](#public-action-hook) or [`fwi_submit_form()`](#result-aware-helper-function) are never retried automatically — those callers receive the real result and are expected to handle failures themselves.
- **Pre-dispatch rejections are never retried.** A submission blocked by the **Block Submissions Outside US** setting (or one that never dispatched because the integration is inactive, the form is excluded, or no URL is configured) still shows an error even in retry mode — there is nothing to retry.
- **Timing is a floor, not a guarantee.** Retries run on WP-Cron, which fires on page traffic. On a low-traffic site a retry executes on the first page load after its scheduled time has passed.
- **Deactivating the plugin discards pending retries.** Their earlier attempts remain in the log; nothing is rescheduled on reactivation.

---

## Request Signing (HMAC)

*Since 3.1.0.* Signing is optional and **off by default**. Until a secret is saved, requests are sent exactly as before, with no new header, so upgrading changes nothing for existing sites and receivers.

### Header format

When a secret applies to an endpoint, every request to it carries one extra header:

```
X-FWI-Signature: sha256=<hex>
```

`<hex>` is the lowercase hexadecimal HMAC-SHA256 of the **exact request body bytes**, keyed with the secret. The body is JSON-encoded once, and those same bytes are both signed and sent, so the receiver must verify the raw body before parsing or re-encoding it.

Signed requests include:

- form submissions from classic and Atomic Elementor forms, the [`fwi_submission` action hook](#public-action-hook), and [`fwi_submit_form()`](#result-aware-helper-function)
- **Test Webhook** requests (see [Test Webhook and unsaved changes](#test-webhook-and-unsaved-changes))
- [background retries](#failure-handling--background-retries)

### Configuring

1. Go to **Webhook Integrator → Settings**.
2. To sign every endpoint with one key, fill in **Signing secret (HMAC)**.
3. To give an endpoint its own key, fill in the **Signing secret** field in that endpoint's block. It takes precedence over the shared secret for that endpoint only.
4. Click **Save Settings**, then give each secret to the receiver that will verify it, over a secure channel.

| Which secret signs a request | Result |
|---|---|
| The endpoint's own signing secret is set | Signed with the endpoint's secret |
| Endpoint secret empty, shared **Signing secret (HMAC)** set | Signed with the shared secret |
| Both empty (the default) | Unsigned. No `X-FWI-Signature` header is added |

Each endpoint is signed separately, so endpoints with different secrets each receive their own correct signature over the same body.

### Verifying on the receiver

PHP:

```php
$body      = file_get_contents('php://input');   // raw bytes, before json_decode()
$expected  = 'sha256=' . hash_hmac('sha256', $body, $secret);
$signature = $_SERVER['HTTP_X_FWI_SIGNATURE'] ?? '';

if (!hash_equals($expected, $signature)) {       // constant-time comparison
    http_response_code(401);
    exit;
}

$data = json_decode($body, true);
```

Node.js:

```js
const crypto = require('crypto');

// rawBody: the request body as a Buffer, captured before JSON.parse()
const expected = Buffer.from('sha256=' + crypto.createHmac('sha256', secret).update(rawBody).digest('hex'));
const received = Buffer.from(req.get('X-FWI-Signature') || '');

if (expected.length !== received.length || !crypto.timingSafeEqual(expected, received)) {
  return res.status(401).end();
}
```

### Custom headers

While a request is signed, any global, per-form, or caller-supplied header named `X-FWI-Signature`, in any letter case, is dropped and exactly one generated header is sent. When signing is off for an endpoint, custom headers, including one named `X-FWI-Signature`, are sent exactly as configured, as in earlier versions.

### Secret storage

- Secrets are stored in the WordPress options table: the shared secret in `FWI_signing_secret`, and each endpoint secret as a `secret` key on its entry in `FWI_webhooks`.
- They are shown only in the settings fields, to users who can manage the settings.
- They are never sent in payloads, request URLs, or headers (only the derived signature is sent). They are never written to the Delivery Log, CSV/JSON exports, REST API or AJAX responses, `failedDeliveries`, or retry records.
- Secrets are stored exactly as typed, apart from surrounding whitespace and control characters, up to 512 characters. Characters such as `%`, `<`, and `&` are kept, so the receiver's copy matches.

### Retries, rotation, and removed endpoints

A background retry re-sends the stored URL and body unchanged. For retries queued by 3.1.0 or later, the `X-FWI-Signature` header is recomputed on every attempt from the endpoint's **current** saved secret. The retry record stores which endpoint the delivery belongs to (its configured URL, without the query parameters added at send time, and its position, used only to tell apart blocks that share a URL) and whether it was signed. It never stores a secret.

| Change after a delivery was queued | Next retry attempt |
|---|---|
| Nothing | Same body, same signature |
| Secret rotated (endpoint or shared) | Same body, signed with the new secret. Update the receiver at the same time, or have it accept both secrets for about 24 hours (the length of the retry schedule) |
| Endpoint secret cleared, shared secret set | Signed with the shared secret |
| All applicable secrets cleared | Sent unsigned. The earlier generated signature is removed |
| Signing turned on | Signed with the new secret |
| Other endpoints added, removed, or re-ordered | The endpoint is still found by its URL and signed with its own current secret |
| This endpoint removed, or its URL edited | Replayed exactly as queued: same URL and headers, including the signature computed when it was queued. Never re-signed with another endpoint's secret and never sent to a different URL |
| Retry queued before 3.1.0 | Replayed exactly as queued, unsigned, as in earlier versions |

Removing an endpoint does not cancel retries that are already queued for it; they continue until they succeed or are abandoned after the sixth attempt. Deactivating the plugin discards all pending retries.

---

## Public Action Hook

Any WordPress code — including third-party form plugins — can trigger the webhook without depending on Elementor:

```php
do_action('fwi_submission', $formIdentifier, $fields);
```

| Parameter | Type | Description |
|---|---|---|
| `$formIdentifier` | `array{form_name: string, form_id: string}` | Associative array identifying the form. `form_name` is used for exclusion checks and per-form overrides. `form_id` is the native form identifier supplied by the caller; it is used in the payload only when no `form_id` override is configured in settings. |
| `$fields` | `array<string, mixed>` | Associative array of field names/IDs to either raw values (legacy) or structured `id` / `label` / `value` entries. Both kinds can be mixed. See [Field Input Formats](#field-input-formats). |

```php
// Legacy values (unchanged from 2.x): labels are sent as ""
do_action('fwi_submission', ['form_name' => 'Contact', 'form_id' => 'contact-1'], [
    'name'      => 'Jane Smith',
    'interests' => ['Music', 'Travel'],   // multi-value
]);

// Structured entries: supply each field's label (and, optionally, acceptance text)
do_action('fwi_submission', ['form_name' => 'Contact', 'form_id' => 'contact-1'], [
    'email'     => ['id' => 'email', 'label' => 'Email Address', 'value' => 'jane@example.com'],
    'interests' => ['id' => 'interests', 'label' => 'Interests', 'value' => ['Music', 'Travel']],
    'consent'   => [
        'id'              => 'consent',
        'label'           => 'Consent',
        'value'           => 'on',
        'acceptance_text' => 'I agree to the Privacy Policy',
    ],
]);

// Mixed: legacy and structured entries in the same call
do_action('fwi_submission', ['form_name' => 'Contact', 'form_id' => 'contact-1'], [
    'name'      => 'Jane Smith',
    'interests' => ['Music', 'Travel'],
    'email'     => ['id' => 'email', 'label' => 'Email Address', 'value' => 'jane@example.com'],
]);
```

The hook also accepts two optional parameters for runtime URL query params and headers:

```php
do_action('fwi_submission', $formIdentifier, $fields, $urlQuery, $requestHeaders);
```

| Parameter | Type | Description |
|---|---|---|
| `$urlQuery` | `array<string, mixed>` | Extra query parameters merged onto the webhook URL for this call only. |
| `$requestHeaders` | `array<string, string>` | Extra headers merged after global and per-form headers for this call only. |

> **Note:** `do_action` discards return values. Use [`fwi_submit_form()`](#result-aware-helper-function) when you need to know whether the submission succeeded.

---

## Field Input Formats

The `$fields` argument of both public APIs (`do_action('fwi_submission', …)` and `fwi_submit_form()`) accepts two kinds of entries, which can be mixed freely. Signatures and argument positions are unchanged, and there is no extra metadata argument.

**Legacy value:** any scalar, `null`, or array, processed exactly as in 2.x. Arrays become multi-value fields: arrays of sanitised strings, with their keys preserved. Every other value becomes a sanitised string (`null` becomes `""`). In `fields`, a legacy entry's `id` is the array key cast to a string and its `label` is `""`, because no label was supplied.

**Structured entry:** an array with `id`, `label`, and `value` keys:

```php
'email' => ['id' => 'email', 'label' => 'Email Address', 'value' => 'jane@example.com'],
```

- The outer array key (`'email'` above) is always the `submission_data` key, even when the supplied `id` differs.
- `id` and `label` are used for `fields[].id` and `fields[].label`. The label is sanitised as text. The ID is passed through as supplied.
- `value` goes through the same sanitisation as a legacy value, so arrays stay multi-value fields. `submission_data` and `fields` always carry the identical result. A nested `value` is never itself treated as a structured entry.
- `acceptance_text` is an **optional** fourth key, intended for consent or acceptance checkboxes:

  ```php
  'consent' => ['id' => 'consent', 'label' => 'Consent', 'value' => 'on', 'acceptance_text' => 'I agree to the <a href="/privacy">Privacy Policy</a>'],
  // fields entry: { "id": "consent", "label": "Consent", "value": "on", "acceptance_text": "I agree to the Privacy Policy" }
  ```

  It must be a string, and it is sanitised as plain text, so tags are removed and only their visible wording is kept. It is copied to the `fields` entry only when the sanitised text is non-empty. A missing, non-string, or blank `acceptance_text` simply leaves the key out. It never changes `submission_data` and never affects whether an entry counts as structured.

### Detection rules

An entry is treated as **structured** only when **both** of the following hold:

1. It is an array containing **all three** keys `id`, `label`, and `value`. Presence is checked with `array_key_exists()`, so `'value' => null` counts as supplied. Empty strings are accepted. Extra keys do not affect detection: `acceptance_text` is read from a structured entry, and any other extra key is ignored.
2. `id` and `label` are both **strings**.

Anything else is a legacy value. That includes ordinary multi-value arrays such as checkbox selections, arrays missing one of the three keys, and arrays whose `id` or `label` is an integer, `null`, a boolean, or an array. The whole entry is then processed as a legacy multi-value value.

### Reserved shape

Because of these rules, the shape `['id' => string, 'label' => string, 'value' => …]` is **reserved**. Since 3.0.0, a legacy integration that passes an associative multi-value array with these keys and string `id`/`label` (with or without other keys) will see it read as a structured entry. For example, `'meta' => ['id' => '7', 'label' => 'Seven', 'value' => 'x']` now sends `"meta": "x"` in `submission_data` instead of the whole array. Such arrays are uncommon, but review any integration that sends them. To keep the old output, wrap the array as the value of a structured entry: `'meta' => ['id' => 'meta', 'label' => '', 'value' => ['id' => '7', 'label' => 'Seven', 'value' => 'x']]`. The built-in Elementor bridges always wrap values this way, so Elementor submissions are not affected.

### Resulting payload

The mixed example above produces:

```json
"submission_data": {
  "name": "Jane Smith",
  "interests": ["Music", "Travel"],
  "email": "jane@example.com"
},
"fields": [
  { "id": "name", "label": "", "value": "Jane Smith" },
  { "id": "interests", "label": "", "value": ["Music", "Travel"] },
  { "id": "email", "label": "Email Address", "value": "jane@example.com" }
]
```

---

## Result-Aware Helper Function

When the calling code needs to inspect the outcome, use `fwi_submit_form()` instead of `do_action`. It submits the form to the webhook and returns a `WebhookResponse` object:

```php
$result = fwi_submit_form(['form_name' => $formName, 'form_id' => $formId], $fields);

if (!$result->ok) {
    // $result->msg contains a user-facing error description
}
```

`fwi_submit_form()` accepts the same four parameters as the action hook and respects the same active-state gate, exclusion list, and per-form overrides.

| Parameter | Type | Description |
|---|---|---|
| `$formIdentifier` | `array{form_name: string, form_id: string}` | Associative array with `form_name` and `form_id` keys identifying the form. |
| `$fields` | `array<string, mixed>` | Associative array of field names/IDs to either raw values (legacy) or structured `id` / `label` / `value` entries. Both kinds can be mixed. See [Field Input Formats](#field-input-formats). |
| `$urlQuery` | `array<string, mixed>` | Optional extra query parameters for this call only. |
| `$requestHeaders` | `array<string, string>` | Optional extra headers for this call only. |

```php
$form = ['form_name' => 'Contact', 'form_id' => 'contact-1'];

// Legacy values (unchanged from 2.x): labels are sent as ""
$result = fwi_submit_form($form, [
    'name'      => 'Jane Smith',
    'interests' => ['Music', 'Travel'],   // multi-value
]);

// Structured entries: supply each field's label (and, optionally, acceptance text)
$result = fwi_submit_form($form, [
    'email'     => ['id' => 'email', 'label' => 'Email Address', 'value' => 'jane@example.com'],
    'interests' => ['id' => 'interests', 'label' => 'Interests', 'value' => ['Music', 'Travel']],
    'consent'   => [
        'id'              => 'consent',
        'label'           => 'Consent',
        'value'           => 'on',
        'acceptance_text' => 'I agree to the Privacy Policy',
    ],
]);

// Mixed, with the optional query and header arguments
$result = fwi_submit_form($form, [
    'name'  => 'Jane Smith',
    'email' => ['id' => 'email', 'label' => 'Email Address', 'value' => 'jane@example.com'],
], ['source' => 'landing-page'], ['X-Campaign' => 'spring']);
```

The input format does not change the return value or retry behaviour described below.

**Return value:** `WebhookResponse` — a read-only object with five properties:

| Property | Type | Description |
|---|---|---|
| `ok` | `bool` | `true` when the webhook accepted the submission (HTTP 200/201/202/204); `false` on any failure. |
| `status` | `int` | HTTP status code returned by the webhook endpoint. `0` when no HTTP response was received (early exits, transport-level errors). |
| `msg` | `string` | User-facing error description when `ok` is `false`; empty string on success. |
| `data` | `mixed` | The webhook's response body when an HTTP response was received. JSON-decoded if the body is valid JSON, raw string otherwise. `null` for early exits (inactive integration, excluded form, missing URL, etc.) and transport-level errors. Not intended for public display. |
| `failedDeliveries` | `array` | One entry per endpoint whose dispatch failed, each an array with `url`, `headers`, `body`, and `label` keys describing the exact request that was sent (`headers` include that endpoint's `X-FWI-Signature` when it was signed). Since 3.1.0 each entry also has `endpoint_url` (the configured base URL, without appended query parameters), `endpoint_index` (the endpoint's position in the settings), and `signed` (`bool`). Signing secrets are never included. Always empty for early exits where nothing was dispatched. The Elementor bridge uses this to queue [background retries](#failure-handling--background-retries); external callers may use it to implement their own retry logic. |

Properties are readonly and cannot be modified after the object is created.

> **Note:** [Background retries](#failure-handling--background-retries) apply only to Elementor form submissions. `fwi_submit_form()` and the action hook always return the real result immediately and never queue retries.

If the webhook integration is disabled in settings, `fwi_submit_form()` returns a `WebhookResponse` with `ok: false`, `msg: 'The webhook integration is not active.'`, and `data: null` immediately without sending any request.

---

## Delivery Log

**Webhook Integrator → Delivery Log** displays a log of every webhook request the plugin has made.

> **Renamed in 3.1.0.** This page was called **Analytics** in earlier versions. Only the wording changed: its address (`wp-admin/admin.php?page=FWI-analytics`), the [REST route](#delivery-log-rest-api), AJAX actions, nonces, option keys, the database table, exports, and filters are all unchanged, so bookmarks, API clients, and existing log entries keep working.

### Total Requests / Total Errors

Each accordion shows its entries newest-first. Per-entry data includes:

- Timestamp, form name, HTTP response code, and success/failure status
- The webhook label badge (when the endpoint has a label configured)
- The full webhook URL (including query string) that was used
- The JSON request payload that was sent
- The raw response body received

Request headers, including `X-FWI-Signature`, are not logged, and signing secrets never appear in the log, its exports, or the REST API.

When multiple webhook endpoints are configured, each endpoint generates its **own separate log entry** per form submission, making it easy to see which endpoint succeeded or failed independently.

[Background retry](#failure-handling--background-retries) attempts also appear as their own entries, labelled with the attempt number appended to the webhook label (e.g. `CRM (retry 2/6)`), so a failed delivery and its subsequent retries can be traced together by label and timestamp.

### Redaction and Size Limits

Only the logged copy of a request is altered. The webhook endpoint always receives the real, complete payload.

- **Sensitive values are redacted.** A field counts as sensitive when its name contains `password`, `pass`, `pwd`, `secret`, `token`, `api_key`, `ssn`, `social_security`, `credit_card`, `cc_number`, `cvv`, or `card_number` (case-insensitive). The name checked is its `submission_data` key, its `fields[].id`, or its `fields[].label`. A sensitive field's value is replaced with `[REDACTED]` in **both** `submission_data` and `fields`. The two are paired by position, so a value hidden under its `submission_data` key cannot leak through its `fields` entry, even when the ID or label differs from the key. Because labels count too, a classic field keyed `field_1a2b` but labelled "Password" is redacted. So is any field whose label merely contains a pattern (e.g. "Passport", "Compass"). Sensitive `custom_parameters` and webhook URL query parameters are redacted as before. `acceptance_text` is the form's own wording rather than something the visitor typed, so it is logged unredacted. Retry attempts are logged with the same redaction.
- **Request payloads are capped at 64 KB.** If the logged JSON is larger, the `fields` array is replaced first with `[{"_truncated": "Request payload exceeded the 64 KB log limit."}]`, since its values duplicate `submission_data`. If it is still too large, `submission_data` is replaced with `{"_truncated": "…"}` as in earlier versions.

### Filtering and Pagination

Each accordion has independent controls:

- **Year / Month** dropdowns to filter by calendar period
- **Webhook** dropdown to filter by a specific endpoint label (visible only when more than one distinct labelled endpoint exists in the log)
- **Search** field to filter by any text in the request data
- **Per page** selector: 5, 10, 25, 50, or 100 entries per page
- Page navigation with a windowed page-number selector

### Log Management

- **Delete** — removes a single log entry immediately via AJAX (no page reload)
- **Clear All Logs** — truncates the entire log table after a confirmation prompt
- **Export CSV** — downloads all logs as a UTF-8 CSV file (Excel-compatible); includes a **Webhook** column for the endpoint label
- **Export JSON** — downloads all logs as a pretty-printed JSON file; includes a `webhook_label` field per entry

### Retention

A daily WP-Cron event automatically purges log rows older than the **Log Retention** period configured in settings (default 3 months), keeping the table size manageable without manual intervention.

---

## Delivery Log REST API

The plugin exposes a read-only REST endpoint that returns the same data as the **Export JSON** action on the Delivery Log page.

**Route:** `GET /wp-json/fwi/v1/analytics`

The route keeps its original `analytics` path. The 3.1.0 rename did not change the route, authentication, error codes or messages, pagination headers, or response structure, so existing API clients need no changes.

### Enabling the API

On the **Webhook Integrator → Delivery Log** page, find the **Delivery Log API** card (called **Analytics API** before 3.1.0). Toggle the switch to **Active**. An API key is generated on first activation and displayed in the card. The endpoint returns `403` while the toggle is inactive.

### Authentication

Pass the API key as the value of the `Authorization` request header:

```
Authorization: <your-api-key>
```

The key can be regenerated at any time using the **Regenerate Key** button in the admin card. Regenerating immediately invalidates the previous key. A missing or incorrect key returns `401`.

### Query Parameters

| Parameter | Default | Maximum | Description |
|---|---|---|---|
| `page` | `1` | — | 1-based page number. Clamped to the last page if it exceeds the total. |
| `per_page` | `25` | `100` | Number of entries to return per page. |

### Response

The response body is a JSON array. Each element matches the shape produced by **Export JSON**:

```json
[
  {
    "id": 42,
    "created_at": "2025-04-15 14:32:00",
    "success": true,
    "form_name": "Contact Form",
    "request_url": "https://hooks.example.com/webhook",
    "response_code": 200,
    "request_data": { "form_name": "Contact Form", "submission_data": { ... } },
    "response_data": { ... }
  }
]
```

Pagination metadata is returned in response headers:

| Header | Description |
|---|---|
| `X-WP-Total` | Total number of log entries |
| `X-WP-TotalPages` | Total number of pages at the current `per_page` value |
| `X-FWI-Page` | The page number returned in this response |

### CORS

Cross-origin requests are permitted from any origin. The endpoint adds the following headers to every response, including `OPTIONS` preflight requests:

```
Access-Control-Allow-Origin:   *
Access-Control-Allow-Methods:  GET, OPTIONS
Access-Control-Allow-Headers:  Authorization, Content-Type
Access-Control-Expose-Headers: X-WP-Total, X-WP-TotalPages, X-FWI-Page
Access-Control-Max-Age:        86400
```

`Access-Control-Expose-Headers` ensures that browser-based clients can read the pagination headers in cross-origin contexts.

### Error Responses

| Status | Code | Condition |
|---|---|---|
| `403` | `api_disabled` | The Delivery Log API toggle is inactive. The message text, `The analytics API is not enabled.`, is unchanged from earlier versions |
| `401` | `unauthorized` | The `Authorization` header is missing or does not match the stored key |

---

## Automatic Updates

The plugin checks [GitHub Releases](https://github.com/Magellan-Web-Dev/Forms-Webhook-Integrator/releases) for new versions and integrates with the standard WordPress update pipeline.

- When a new release is published, a standard **"Update available"** notice appears on the Plugins screen and the WordPress Updates page, identical to a plugin sourced from the WordPress.org directory.
- Clicking **View version X details** opens the standard plugin-info thickbox with release metadata.
- The update can be applied from **Dashboard → Updates** like any other plugin.

### Check for Updates

A **"Check for updates"** link appears in the plugin's row on the Plugins screen. Clicking it:

1. Clears the 12-hour release cache.
2. Forces WordPress to re-evaluate all plugin updates immediately.
3. Redirects back to the Plugins screen with a notice indicating either the latest available version or confirmation that the current version is up to date.

### Folder Integrity

GitHub release archives are extracted into a version-stamped folder by default (e.g. `Forms-Webhook-Integrator-1.2.3/`). Two complementary hooks — `upgrader_package_options` and `upgrader_post_install` — ensure the plugin is always installed into the canonical `forms-webhook-integrator/` folder so it does not deactivate after an update.

---

## File Structure

```
forms-webhook-integrator/
├── forms-webhook-integrator.php   # Main plugin file; defines constants, bootstraps autoloader
├── assets/
│   ├── css/admin.css              # Admin UI styles
│   └── js/admin.js                # Admin UI behaviour (toggles, builders, pagination, AJAX)
└── src/
    ├── Autoloader.php             # PSR-4 autoloader (no Composer required)
    ├── Plugin.php                 # Composition root / singleton bootstrap
    ├── Admin/
    │   ├── AdminMenu.php          # Registers admin menu pages and AJAX handlers
    │   └── Pages/
    │       ├── SettingsPage.php   # Settings page render and form processing
    │       ├── AnalyticsPage.php  # Delivery Log page render, export, and log-clear (slug FWI-analytics)
    │       └── AboutPage.php      # About / documentation page render
    ├── Api/
    │   └── AnalyticsApiHandler.php  # Delivery Log REST API endpoint: GET /wp-json/fwi/v1/analytics
    ├── Database/
    │   └── DatabaseManager.php    # Table creation, schema upgrades, log purge
    ├── Forms/
    │   ├── Atomic/
    │   │   └── FwiWebhookAction.php  # Elementor Pro Atomic "Actions after submit" action (slug: fwi-webhook)
    │   ├── ElementorAtomicFormsBridge.php  # Registers the Atomic action + editor option; forwards Atomic submissions
    │   ├── ElementorFormsBridge.php  # Bridges classic Elementor Pro submissions to the webhook
    │   └── ElementorFormsHelper.php  # Discovers classic and Atomic form names from post meta
    ├── Settings/
    │   └── SettingsManager.php    # Centralised read/write layer for all plugin options
    ├── Updates/
    │   └── GitHubUpdater.php      # GitHub release checking and WordPress update integration
    └── Webhook/
        ├── RequestSigner.php      # Optional HMAC-SHA256 X-FWI-Signature header over the exact body
        ├── RetryManager.php       # Schedules and executes background retries; re-signs new retries
        ├── WebhookHandler.php     # Builds payload, performs IP lookup, signs and POSTs to each webhook
        ├── WebhookLogger.php      # Inserts and retrieves log rows from the custom DB table
        ├── WebhookResponse.php    # Readonly value object returned by handleFormSubmission()
        └── WebhookTester.php      # Sends lightweight (optionally signed) test POST to a webhook URL

tests/                             # Dependency-free test harness — run with: php tests/run-tests.php
├── run-tests.php                  # Runs each suite in its own PHP process
├── bootstrap.php                  # WordPress API stubs, recording HTTP layer, assertions
├── doubles.php                    # Shared test doubles and fixture helpers
├── stubs/elementor.php            # Stand-ins mirroring Elementor / Elementor Pro 4.2.3 Atomic classes
├── wp/                            # The single WordPress include the plugin requires at runtime
└── suites/
    ├── atomic.php                 # Atomic Forms integration (runs with the Elementor stubs)
    ├── payload-fields.php         # fields array, field input formats, log redaction/size, retry replay
    ├── request-signing.php        # HMAC signing: secret selection, header conflicts, tests, retries, rotation
    ├── timestamp-and-delivery-log.php  # timestamp.datetime, Delivery Log rename, unchanged public identifiers
    └── without-elementor.php      # Classic bridge, public API, and no-Elementor fallbacks
```

---

## Database

The plugin creates a single custom table — `{prefix}FWI_webhook_logs` — on activation via `dbDelta`. The table is never removed on deactivation; data is preserved across deactivate/reactivate cycles.

| Column | Type | Description |
|---|---|---|
| `id` | `BIGINT UNSIGNED AUTO_INCREMENT` | Primary key |
| `success` | `TINYINT(1)` | `1` for HTTP 200/201/202/204, `0` for everything else |
| `request_url` | `TEXT` | Full webhook URL including query string |
| `request_headers` | `LONGTEXT` | JSON-encoded headers sent (not currently populated) |
| `request_data` | `LONGTEXT` | JSON-encoded request payload |
| `response_data` | `LONGTEXT` | Raw response body, or error JSON on transport failure |
| `response_code` | `INT` | HTTP status code (`0` for transport errors) |
| `webhook_label` | `VARCHAR(255)` | Optional label of the webhook endpoint that produced this row (empty string when unlabelled) |
| `created_at` | `DATETIME` | UTC timestamp of the request |

---

## Changelog

### 3.1.0
- **New `timestamp.datetime` payload field.** Every submission's `timestamp` block now also includes `datetime`, the submission instant in ISO 8601 UTC (e.g. `2026-12-21T14:32:00Z`). `date` and `time` keep their names, formats, and UTC time zone, and all three come from one captured instant, so they always agree. The field is always sent; there is no toggle. Receivers that validate `timestamp` against an exact schema must allow the new key. See [The `timestamp` block](#the-timestamp-block).
- **Optional HMAC request signing.** A new optional **Signing secret (HMAC)** setting, plus an optional **Signing secret** on each webhook endpoint, adds an `X-FWI-Signature: sha256=<hex>` header: the lowercase hex HMAC-SHA256 of the exact JSON body bytes sent. An endpoint's own secret takes precedence over the shared one. Signing is off by default: with no secret set, requests are unchanged and no re-save is needed after upgrading. Form submissions (classic, Atomic, action hook, `fwi_submit_form()`), Test Webhook requests, and background retries are all signed, and each endpoint gets its own signature. See [Request Signing (HMAC)](#request-signing-hmac).
- **Signature header conflicts.** While a request is signed, custom global, per-form, or caller-supplied headers named `X-FWI-Signature` (any letter case) are dropped so exactly one generated signature is sent. When signing is off, custom headers are sent exactly as before.
- **Test Webhook signs with on-page values.** Test requests use the block's typed URL and secret, or the shared secret field, including unsaved edits. A status line under each secret shows which secret applies and flags unsaved changes, and a signed test's result names the secret source (never the secret). Unsigned test results show the same message as before.
- **Retries and secret changes.** New retry records store the endpoint's configured URL, its position, and whether it was signed, but never a secret. Each attempt re-sends the stored URL and body unchanged and recomputes `X-FWI-Signature` from the endpoint's current saved secret, so rotating, clearing, or enabling a secret applies to pending retries. If the endpoint was removed or its URL edited, the retry is replayed exactly as queued and is never sent to, or signed for, another endpoint. Retries queued before 3.1.0 replay exactly as before, unsigned. The retry schedule, attempt limit, and success codes are unchanged.
- **Secrets stay private.** Signing secrets are never sent in payloads, URLs, or headers, and never written to the Delivery Log, exports, REST or AJAX responses, `failedDeliveries`, or retry records. They are stored exactly as typed (surrounding whitespace and control characters removed, up to 512 characters). Saving settings and testing still require the same capability and nonces.
- **`failedDeliveries` entries gain `endpoint_url`, `endpoint_index`, and `signed` keys.** Existing keys (`url`, `headers`, `body`, `label`) are unchanged; `headers` includes the signature when one was sent. `RetryManager`'s constructor takes an optional `SettingsManager` argument; calling it with no argument still works, because it then creates its own.
- **Analytics is now the Delivery Log.** The admin menu item, page title, heading, descriptions, and documentation now say **Delivery Log**, and the **Analytics API** card is now **Delivery Log API**. Nothing else changed: the page slug (`FWI-analytics`), REST route (`/wp-json/fwi/v1/analytics`), its authentication, error codes and messages, and response structure, the AJAX actions, nonces, option keys, database table, exports, filters, existing log entries, and internal class names all stay the same, so bookmarks and API clients keep working.
- **Unchanged.** Every other payload key and value, form handling, exclusions, per-form overrides, URL query and header precedence, failure-mode behaviour, retry scope, the test payload body, the database schema, and logged entries. Existing logs and queued retry bodies are not rewritten.
- **Tests.** New `request-signing` and `timestamp-and-delivery-log` suites cover the timestamp fields, unsigned delivery, signatures over the exact body, secret selection, test requests, header conflicts, retry compatibility and rotation, and the unchanged admin, AJAX, and REST identifiers.

### 3.0.0
- **New top-level `fields` array in submission payloads.** Every submission now also sends `fields`, a JSON array of `{ "id", "label", "value" }` objects, one per submitted field, in `submission_data` order. Values are identical to those in `submission_data`. The key is always present and is `[]` when there are no fields. See [The `fields` array](#the-fields-array).
- **`submission_data` is unchanged.** Keys, value types, multi-value array handling, and omission of the key for an empty submission all stay as before. Existing mappings keep working.
- **Structured field input for the public API.** `do_action('fwi_submission', …)` and `fwi_submit_form()` now accept structured entries (`['id' => string, 'label' => string, 'value' => mixed]`) inside the existing `$fields` argument, alongside or instead of legacy values. Signatures and argument positions are unchanged, and there is no new argument. See [Field Input Formats](#field-input-formats) for the detection rules.
- **Optional `acceptance_text` on `fields` entries.** Classic Elementor Acceptance fields now include their **Acceptance Text** setting, sanitised as plain text. Public API callers can pass it as an optional fourth key on a structured entry. The key is left out whenever there is no non-empty text, including for every Atomic form field, legacy value, and non-acceptance classic field. It never appears in `submission_data`.
- **Reserved shape (why this is a major version).** A legacy associative value that already has `id`, `label`, and `value` keys with string `id`/`label` is now read as a structured entry, so only its `value` reaches `submission_data`. Integrations that send such arrays should wrap them as described in [Reserved shape](#reserved-shape).
- **Classic Elementor labels.** `fields[].label` comes from each record field's `title`, or `""` when unavailable. Field IDs and values are unchanged.
- **Atomic Elementor IDs and labels.** `fields[].id` keeps the original Atomic field ID and `fields[].label` keeps the label. `submission_data` keeps its label-based keys, ID fallback, and duplicate-label disambiguation. Duplicate labels remain separate `fields` entries.
- **Log redaction covers both representations.** Sensitive values are redacted in `fields` as well as `submission_data`. Sensitivity now also considers each field's ID and label, so the Analytics log may redact more than before. For example, a classic field labelled "Password" is now redacted even though its ID is generic. Outbound payloads are never redacted.
- **Log size handling.** When a logged request exceeds 64 KB, `fields` is truncated first, then `submission_data` as before. The duplicated values cannot bypass the cap.
- **Retries.** Newly queued retries replay the stored body, including `fields`, byte for byte. Retries queued before upgrading replay unchanged, without `fields`.
- **Schema-strict receivers.** Endpoints that reject unknown top-level properties must be updated to allow `fields`. Payloads are larger because submitted values appear twice.
- **Unchanged.** Return values, retry scope (Elementor submissions only), URL query and header precedence, active-state checks, exclusions, per-form settings, multi-endpoint dispatch, the connectivity-test payload, and the database schema.

### 2.5.0
- **Elementor Pro Atomic Forms support** — Atomic form submissions can now be forwarded to the configured webhook endpoints. In the Elementor editor, select the Atomic form element and add **Forms Webhook Integrator** under *Actions after submit*. The action is registered under the unique slug `fwi-webhook` via `elementor_pro/atomic_forms/actions/register`, and the editor choice is added through the `elementor/atomic-widgets/controls` filter on the Atomic Form root element only.
- **Same pipeline as classic forms** — Atomic submissions reuse the existing `WebhookHandler`, so the payload shape, Analytics logging, Excluded Forms list, per-form Form ID / query parameter / request header / page-parameter overrides, multi-endpoint dispatch, and background-retry policy are all identical.
- **Atomic form discovery** — the settings page now lists Atomic form elements (`e-form`, `form-name` setting) alongside classic form widgets, supporting both typed (`{"$$type":"string","value":"…"}`) and plain stored values.
- **Atomic-safe field handling** — checkbox, radio, select, textarea, date/time, and uploaded-file URL values are handled without ever collapsing a multi-value field to the string `"Array"`. Field labels are used as `submission_data` keys, with the field ID as a fallback and ID-suffix disambiguation for duplicate labels.
- **Page URL parameters** — Atomic submissions prefer Elementor's sanitised `context['referrer']`, falling back to `HTTP_REFERER`.
- **Elementor's native Webhook action is untouched** — it can be used alongside this action, or not at all.
- **Safe when Elementor Pro is absent** — every Atomic class reference is guarded; the plugin loads without Elementor Pro, and without Atomic Forms, with no warnings or errors. A saved `fwi-webhook` action reports a successful no-op while the integration is Inactive, so it never fails a visitor's submission.
- **Backward compatible** — the classic `elementor_pro/forms/new_record` bridge, `do_action('fwi_submission', …)`, `fwi_submit_form()`, all options, and the payload format are unchanged.
- **Test harness** — a dependency-free suite (`php tests/run-tests.php`) covering the classic bridge, the public API, and the Atomic integration.

### 2.3.0
- **`custom_parameters` in the payload** — the configured URL query parameters are now always sent in the JSON body as a new top-level `custom_parameters` key, alongside `website_info`, `form_name`, and `form_id`. It holds the global query parameters merged with the submitting form's per-form query parameters, where a per-form key overrides the same global key — matching the precedence already used when building the webhook URL. The key is always present, as an empty array when nothing is configured.
- **Page URL parameters are not duplicated** — parameters picked up from the submitting page's URL continue to be reported in `website_info.page.query` only, and never appear in `custom_parameters`.
- **Log redaction extended** — sensitive parameter names (`api_key`, `token`, `secret`, …) are now redacted from `custom_parameters` in the Analytics log, matching the existing redaction of the logged webhook URL. The receiving endpoint still gets the real values.
- **Backward compatible** — the webhook URL is built exactly as before, and existing payload keys are unchanged; consumers that ignore unknown keys are unaffected.

### 2.2.0
- **Extended retry backoff schedule** — background retries now make up to 5 attempts after the original send (was 2), on a widening backoff of 5 minutes, 30 minutes, 2 hours, 6 hours, and 16 hours — covering outages up to ~24 hours (was ~4 hours). Analytics labels now read `(retry N/6)`. Retries already pending at upgrade time transition to the new schedule automatically.
- **`fwi_retry_schedule` filter** — the backoff delays are now filterable per site.

### 2.1.0
- **Webhook Failure Mode setting** — a new option in Webhook Settings controlling what happens when a delivery fails for an Elementor form submission: **Retry in background** (default) shows the visitor a normal success state and retries the failed delivery automatically, or **Show error to visitor** keeps the previous behavior of surfacing the error on the form.
- **Background retries** — failed deliveries are retried up to 2 more times, roughly 2 hours apart, via WP-Cron. Only the endpoints that failed are retried, and the exact original request (URL, headers, body) is replayed. Retry attempts are logged in Analytics with a `(retry 2/3)` / `(retry 3/3)` label suffix. Pending retries are discarded on plugin deactivation.
- **`WebhookResponse::$failedDeliveries`** — new readonly property listing the exact request for each endpoint whose dispatch failed, enabling external callers of `fwi_submit_form()` to implement their own retry logic. Backward compatible; existing callers are unaffected.
- **Scope** — background retries apply to Elementor form submissions only; the `fwi_submission` action hook and `fwi_submit_form()` behave exactly as before. Submissions rejected before dispatch (e.g. by the outside-US block) always show an error and are never retried.

### 2.0.0
- **Multi-webhook support** — configure any number of webhook endpoints under a single settings page. Each additional URL is added via the **+ Add Additional URL** button; additional blocks can be removed individually.
- **Webhook labels** — each endpoint can have an optional label (e.g. `CRM`, `Slack`) that appears as a badge on Analytics log entries.
- **Per-endpoint logging** — every configured endpoint generates its own separate log entry per form submission, making success/failure visible independently for each destination.
- **Per-endpoint test button** — each webhook block has its own **Test Webhook** button; test results are stored and displayed per endpoint.
- **Analytics webhook filter** — a new dropdown on the Analytics page filters log entries by webhook endpoint label when more than one labelled endpoint exists.
- **Log Retention setting** — choose how long log entries are kept (1, 3, 6, 12, or 24 months); previously hardcoded to 3 months.
- **Database schema update** — added `webhook_label` column to `{prefix}FWI_webhook_logs`; existing rows default to an empty string. Schema version bumped to `6.0`; `dbDelta` upgrades existing installs non-destructively.
- **Backward compatible** — the legacy `FWI_webhook_url` option is read as a fallback when `FWI_webhooks` is not yet set, so existing installs upgrade seamlessly without losing the configured URL.
- **CSV / JSON export** — exports now include a `Webhook` / `webhook_label` column.

### 1.0.0
- Initial release.
