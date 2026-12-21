<?php
declare(strict_types=1);

namespace FormsWebhookIntegrator\Admin\Pages;

if (!defined('ABSPATH')) exit;

final class AboutPage
{
    public function render(): void
    {
        ?>
        <div class="wrap fwi-wrap">
            <h1>About Forms Webhook Integrator</h1>

            <div class="fwi-about-intro fwi-card">
                <p>
                    <strong>Forms Webhook Integrator</strong> forwards form submissions — from Elementor Pro classic forms, Elementor Pro Atomic forms, or any WordPress code — to one or more configurable webhook endpoints as a structured JSON payload.
                    It includes an admin settings UI, optional HMAC request signing, automatic background retries for failed deliveries, a per-request Delivery Log with per-endpoint filtering, a read-only REST API, and automatic updates from GitHub releases.
                </p>
                <ul class="fwi-about-requirements">
                    <li><span class="fwi-about-label">PHP</span> 8.1+</li>
                    <li><span class="fwi-about-label">WordPress</span> 6.3+</li>
                    <li><span class="fwi-about-label">Elementor Pro</span> Optional — required only for the built-in Elementor bridges (classic and Atomic); all other forms use the public action hook.</li>
                </ul>
            </div>

            <!-- Elementor Forms: Classic and Atomic -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Elementor Forms — Classic and Atomic</h2>
                <p>
                    Elementor Pro ships two different form systems and this plugin supports both.
                    They differ only in how a submission reaches the plugin; everything after that point is identical.
                </p>
                <table class="fwi-about-table">
                    <thead><tr><th>Form type</th><th>How it connects</th></tr></thead>
                    <tbody>
                        <tr>
                            <td><strong>Classic Elementor form</strong><br><span class="description">the <em>Form</em> widget</span></td>
                            <td><strong>Captured automatically.</strong> Nothing to configure — every submission is forwarded as soon as the webhook is active, through Elementor's <code>elementor_pro/forms/new_record</code> hook.</td>
                        </tr>
                        <tr>
                            <td><strong>Atomic form</strong><br><span class="description">the <em>Atomic form</em> element (<code>e-form</code>)</span></td>
                            <td><strong>Opt in per form.</strong> In the Elementor editor, select the Atomic form element and add <strong>Forms Webhook Integrator</strong> under <em>Actions after submit</em>. Atomic forms run an explicit list of actions on submit, so nothing is sent until that action is selected.</td>
                        </tr>
                    </tbody>
                </table>
                <p style="margin-top:16px;">
                    Once connected, Atomic submissions run through exactly the same pipeline as classic ones: the same webhook endpoints, the same JSON payload,
                    the same Delivery Log entries, the same request signing, the same <em>Excluded Forms</em> list, the same per-form Form ID / URL query parameter / request header / page-parameter
                    overrides, and the same <em>Webhook Failure Mode</em> retry policy. Atomic forms appear in the <em>Excluded Forms</em> dropdown and the
                    <em>Specific Form URL Query And Headers</em> section under their configured <em>Form name</em>.
                </p>
                <div class="fwi-about-note">
                    <strong>Elementor's native "Webhook" action is separate and is not required.</strong> That is Elementor Pro's own action, which POSTs a flat body to a URL typed into the form itself.
                    Leave it unselected — selecting <em>Forms Webhook Integrator</em> is all this integration needs. If you do select both, each sends its own independent request: Elementor's to its own URL,
                    this plugin's to the endpoints configured in Webhook Settings. <em>Email</em> and <em>Collect submissions</em> also continue to work normally alongside it.
                </div>
                <div class="fwi-about-note">
                    <strong>Atomic field names.</strong> Atomic field IDs are opaque element IDs, so <code>submission_data</code> keys use each field's editor <em>label</em> where Elementor supplies one,
                    falling back to the raw field ID. Two fields sharing a label are disambiguated with an ID suffix (e.g. <code>Name_e1a2b3c</code>) rather than overwriting one another.
                    Multi-value fields — checkbox groups, multi-selects, and uploaded-file URL lists — are sent as JSON arrays.
                    The payload's <code>fields</code> array keeps the original Atomic field ID in <code>id</code> and the label in <code>label</code> for every field. Fields that share a label stay separate entries.
                    Classic forms use the field ID both as the <code>submission_data</code> key and as <code>fields[].id</code>, with the field's label in <code>fields[].label</code>.
                </div>
                <div class="fwi-about-note">
                    <strong>Requires Elementor Pro's Atomic Form module</strong> (verified against Elementor and Elementor Pro 4.2.3). When Elementor Pro or its Atomic Form module is unavailable the Atomic
                    integration simply stays dormant — classic forms and the action hook are unaffected. If a form already has this action saved and the webhook is later switched to <em>Inactive</em>,
                    the action reports a successful no-op so the visitor's submission never fails.
                </div>
                <div class="fwi-about-note">
                    <strong>Visitor-facing errors on Atomic forms.</strong> With <em>Show error to visitor</em> this action returns a failed result to Elementor, which records it in the action results and in the
                    Submissions action log. Note that Elementor Pro 4.2.3 only switches an Atomic form into its error state for actions that fail through its own internal failure path, so a returned failure —
                    from this action or from Elementor's own native Webhook action — does not by itself show the visitor an error. The failure is always recorded in the Delivery Log.
                    <em>Retry in background</em> (the default) is unaffected: failed deliveries are queued and replayed exactly as they are for classic forms.
                </div>
            </div>

            <!-- Settings -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Settings</h2>
                <p>All settings live under <strong>Webhook Integrator → Settings</strong>.</p>
                <table class="fwi-about-table">
                    <thead><tr><th>Setting</th><th>Description</th></tr></thead>
                    <tbody>
                        <tr><td>Webhook Status</td><td>Global enable / disable toggle. Hidden until at least one webhook URL is saved. Setting to <em>Inactive</em> stops all POSTs without removing configuration.</td></tr>
                        <tr><td>Webhook Endpoints</td><td>One or more webhook URLs the plugin POSTs JSON to on every form submission. Each block has its own URL field, optional label, optional signing secret, and <em>Test Webhook</em> button. Use <strong>+ Add Additional URL</strong> to add a second or subsequent endpoint; each additional block has a <strong>Remove</strong> button. When multiple endpoints are configured, the submission is sent to <em>all</em> of them in sequence.</td></tr>
                        <tr><td>Webhook Label</td><td>An optional human-readable name for each endpoint (e.g. <em>CRM</em>, <em>Slack</em>). Labels appear as coloured badges on Delivery Log entries and power the per-webhook filter dropdown on the Delivery Log page.</td></tr>
                        <tr><td>Webhook Signing Secret</td><td>Optional, per endpoint (since 3.1.0). When set, requests to that endpoint are signed with it instead of the shared <em>Signing secret (HMAC)</em>, so one receiver never holds the key that signs requests for the others. A status line under the field shows which secret currently applies to that block. See <em>Request Signing (HMAC)</em> below.</td></tr>
                        <tr><td>Signing secret (HMAC)</td><td>Optional shared secret (since 3.1.0) used for every endpoint without its own secret. When any secret applies, each request carries an <code>X-FWI-Signature</code> header. Leave it — and every endpoint secret — empty to keep sending unsigned requests, which is the default and how existing installations behave after upgrading.</td></tr>
                        <tr><td>Test Webhook</td><td>Each webhook block has its own <em>Test Webhook</em> button. It sends a lightweight test payload (<code>{"msg":"Webhook submission test"}</code>) to the URL currently typed in that block and shows the HTTP response code inline. It uses what is currently on the page, <strong>including unsaved edits</strong>: the block's URL and signing secret, or — when the block's secret is empty — the shared signing secret field, so a new URL or secret can be checked before saving. Custom headers come from saved settings. A signed test's result names which secret signed it (never the secret itself). The result is persisted and shown on subsequent page loads for that specific endpoint. Form submissions and retries always use saved settings.</td></tr>
                        <tr><td>Webhook Failure Mode</td><td>What happens when a webhook delivery fails for an <em>Elementor form</em> submission — classic or Atomic. <strong>Retry in background</strong> (default): the visitor still sees a successful submission and each failed delivery is retried automatically up to 5 more times on a backoff schedule spanning about 24 hours (5 minutes, 30 minutes, 2 hours, 6 hours, then 16 hours after the previous attempt) — only the endpoints that failed are retried, replaying the original URL, headers, and body (only the <code>X-FWI-Signature</code> header is recomputed — see <em>Request Signing</em>), and every attempt is logged in the Delivery Log with a <code>(retry 2/6)</code> label suffix. After the sixth failed attempt the delivery is abandoned (all attempts remain in the log). <strong>Show error to visitor</strong>: the form displays an error message immediately. Submissions blocked by the outside-US setting always show an error and are never retried. Does not apply to the action hook or <code>fwi_submit_form()</code>. Retries run on WP-Cron, so on a low-traffic site each delay is a floor rather than an exact time; deactivating the plugin discards pending retries.</td></tr>
                        <tr><td>Global Headers</td><td>Key/value HTTP headers included on every request to every endpoint, merged after <code>Content-Type: application/json</code>. While signing applies, a header named <code>X-FWI-Signature</code> (any letter case) is replaced by the generated signature; when signing is off it is sent as configured.</td></tr>
                        <tr><td>Global URL Query Parameters</td><td>Key/value pairs appended as a query string to the webhook URL on every request. Also sent in the payload's <code>custom_parameters</code> block.</td></tr>
                        <tr><td>Include Page URL Parameters</td><td>When enabled, any query parameters in the URL of the page where the form was submitted (e.g. <code>?utm_source=google</code>) are automatically appended to the webhook URL for every form submission. Can also be toggled per-form in the <em>Specific Form</em> section. Page params are merged after global params but before per-form params, so per-form values take the highest precedence.</td></tr>
                        <tr><td>Client First / Last Name</td><td>Embedded in the <code>website_info.client</code> block of every payload.</td></tr>
                        <tr><td>Client ID</td><td>Optional identifier sent as <code>website_info.client.id</code> in every payload. Leave blank if not needed.</td></tr>
                        <tr><td>Website ID</td><td>Optional identifier sent as <code>website_info.id</code> in every payload.</td></tr>
                        <tr><td>Block Outside US</td><td>Rejects submissions whose sender IP resolves to a non-US country before the webhook fires. Defaults to <em>Yes</em>.</td></tr>
                        <tr><td>Excluded Forms</td><td>Elementor form names that should never trigger the webhook. Both classic form widgets and Atomic form elements are discovered and listed. Per-form settings are preserved even while a form is excluded. An excluded Atomic form sends nothing and still reports success to Elementor, so the visitor's submission is not failed.</td></tr>
                        <tr><td>Per-Form Overrides</td><td>Per-form settings — available to classic and Atomic forms alike — that are merged on top of the global values for that form only: an optional <em>Form ID</em> (sent as <code>form_id</code> in the payload), an <em>Include Page URL Parameters</em> checkbox, additional URL query parameters (also sent in the payload's <code>custom_parameters</code> block, where they override any global parameter of the same name), and additional request headers (which, like global headers, cannot override the generated <code>X-FWI-Signature</code>).</td></tr>
                    </tbody>
                </table>
            </div>

            <!-- Webhook Payload -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Webhook Payload</h2>
                <p>Every POST uses <code>Content-Type: application/json</code>, plus an <code>X-FWI-Signature</code> header when a signing secret applies (see <em>Request Signing</em>). The body shape is:</p>
                <pre class="fwi-about-code">{
  "website_info": {
    "name": "My Site",
    "url": "https://example.com",
    "id": "site-123",
    "client": { "first_name": "Jane", "last_name": "Smith", "id": "client-456" },
    "page": {
      "url": "https://example.com/contact",
      "query": { "utm_source": "google", "utm_medium": "cpc" }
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
    "services": [ "SEO", "PPC" ],
    "message": "Hello!",
    "consent": "on"
  },
  "fields": [
    { "id": "name", "label": "Name", "value": "John Doe" },
    { "id": "email", "label": "Email Address", "value": "john@example.com" },
    { "id": "services", "label": "Services", "value": [ "SEO", "PPC" ] },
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
}</pre>
                <p>
                    <code>submission_data</code> keys are the form field IDs for classic Elementor forms and other integrations, and the field labels (falling back to field IDs) for Atomic forms; values are sanitised strings, or arrays of sanitised strings for multi-value fields.
                    When a submission has no fields at all, <code>submission_data</code> is omitted, as in earlier versions.
                    <code>fields</code> carries the same values again with each field's ID and label (see below).
                    <code>website_info.id</code> is an optional identifier configured in Webhook Settings; it is always present in the payload (empty string when not set).
                    <code>website_info.client.id</code> is an optional client identifier configured in Webhook Settings; it is always present in the payload (empty string when not set).
                    <code>website_info.page.url</code> is the clean URL of the page the form was submitted from (no query string);
                    <code>website_info.page.query</code> is an associative array of any URL parameters that were present on that page — both derived from the HTTP referrer.
                    <code>form_id</code> is an optional per-form identifier configured in the <em>Specific Form URL Query And Headers</em> section; it is always present (empty string when not set).
                    <code>custom_parameters</code> is an associative array of the configured URL query parameters — the <em>Global URL Query Parameters</em> merged with that form's <em>URL Query Parameters</em>, where a per-form key overrides the same global key. It is always present (an empty array when none are configured). Parameters from the page URL are <strong>not</strong> included here; they are reported in <code>website_info.page.query</code>.
                    <code>client_location_data</code> is populated via a live lookup to <strong>ipapi.co</strong>.
                    If the IP cannot be resolved the block contains an <code>"error"</code> key instead.
                    HTTP <code>200</code>, <code>201</code>, <code>202</code>, and <code>204</code> are treated as success.
                </p>

                <h3 class="fwi-about-subheading">The <code>timestamp</code> block</h3>
                <p>
                    All three values describe the same instant — when the submission was processed — and are always in <strong>UTC</strong>.
                    <code>date</code> (<code>YYYY-MM-DD</code>) and <code>time</code> (<code>HH:MM:SS</code>) are unchanged from earlier versions.
                    <code>datetime</code> (since 3.1.0) is the same instant in ISO 8601 form, <code>YYYY-MM-DDTHH:MM:SSZ</code>, so it always equals <code>date + "T" + time + "Z"</code>.
                    Receivers that ignore unknown keys need no changes; a receiver that validates <code>timestamp</code> against an exact schema must allow the new key.
                    A background retry re-sends the original body, so it carries the original submission time, and a retry queued before 3.1.0 has no <code>datetime</code>.
                </p>

                <h3 class="fwi-about-subheading">The <code>fields</code> array</h3>
                <p>
                    Since 3.0.0, every submission payload has a top-level <code>fields</code> key: a JSON array with one <code>{ "id", "label", "value" }</code> object per submitted field, in the same order as the <code>submission_data</code> keys.
                    <code>value</code> is exactly the value stored under the matching <code>submission_data</code> key: a sanitised string, or an array of sanitised strings for multi-value fields.
                    <code>label</code> is sanitised as text and is an empty string when no label is known. <code>id</code> is passed through as supplied, like <code>submission_data</code> keys.
                    <code>fields</code> is always present and always a JSON array. It is <code>[]</code> when the submission has no fields.
                </p>
                <p>
                    An entry may also carry an <strong>optional</strong> <code>acceptance_text</code> key: the consent wording shown next to an acceptance checkbox, sanitised as plain text (markup such as a privacy-policy link is reduced to its visible wording).
                    The key appears only when the field has non-empty acceptance text. Otherwise it is left out entirely, never sent as <code>null</code> or <code>""</code>. It never appears in <code>submission_data</code>, and receivers should treat it as optional on every entry.
                </p>
                <ul class="fwi-about-list">
                    <li><strong>Classic Elementor:</strong> each Acceptance field's <em>Acceptance Text</em> setting. It is sent whether or not the visitor ticked the box; <code>value</code> tells you which (<code>"on"</code> when ticked, <code>""</code> when not).</li>
                    <li><strong>Atomic Elementor:</strong> never included. Atomic forms have no acceptance field type, and Atomic checkboxes carry no text of their own.</li>
                    <li><strong>Public API:</strong> included for structured entries that supply a string <code>acceptance_text</code>; never for legacy values (see <em>Field input formats</em> below).</li>
                </ul>
                <table class="fwi-about-table">
                    <thead><tr><th>Source</th><th><code>submission_data</code> key</th><th><code>fields[].id</code></th><th><code>fields[].label</code></th></tr></thead>
                    <tbody>
                        <tr><td>Classic Elementor form</td><td>Field ID</td><td>Field ID (same as the key)</td><td>The field's label (the record's <code>title</code>); empty when unavailable</td></tr>
                        <tr><td>Atomic Elementor form</td><td>Field label, falling back to the field ID; duplicate labels get an ID suffix</td><td>The original Atomic field ID</td><td>The field's editor label; empty when none is set</td></tr>
                        <tr><td>Public API: legacy value</td><td>The array key</td><td>The array key, as a string</td><td>Empty string</td></tr>
                        <tr><td>Public API: structured entry</td><td>The array key</td><td>The supplied <code>id</code></td><td>The supplied <code>label</code></td></tr>
                    </tbody>
                </table>
                <div class="fwi-about-note">
                    <strong>Compatibility:</strong> <code>submission_data</code> is unchanged: same keys, same value types, same array handling. Existing mappings keep working, and receivers that ignore unknown keys need no changes.
                    A receiver that validates the body against an exact JSON schema (for example <code>additionalProperties: false</code>) must be updated to allow the new top-level <code>fields</code> property.
                    Payloads are also larger, because each submitted value now appears twice.
                </div>
            </div>

            <!-- Request Signing -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Request Signing (HMAC)</h2>
                <p>
                    Signing is optional and <strong>off by default</strong>: until a secret is saved, requests are sent exactly as before, with no new header.
                    When a secret applies to an endpoint, every request to it — form submissions (classic, Atomic, the action hook, and <code>fwi_submit_form()</code>),
                    <em>Test Webhook</em> requests, and background retries — carries:
                </p>
                <pre class="fwi-about-code">X-FWI-Signature: sha256=&lt;hex&gt;</pre>
                <p>
                    <code>&lt;hex&gt;</code> is the lowercase hexadecimal HMAC-SHA256 of the <strong>exact request body bytes</strong>, keyed with the secret.
                    The body is encoded once and those same bytes are both signed and sent, so the receiver must verify the raw body before parsing or re-encoding it.
                </p>
                <table class="fwi-about-table">
                    <thead><tr><th>Which secret signs a request</th><th>Result</th></tr></thead>
                    <tbody>
                        <tr><td>The endpoint's own <em>signing secret</em> is set</td><td>Signed with the endpoint's secret.</td></tr>
                        <tr><td>Endpoint secret empty, shared <em>Signing secret (HMAC)</em> set</td><td>Signed with the shared secret.</td></tr>
                        <tr><td>Both empty (the default)</td><td>Unsigned — no <code>X-FWI-Signature</code> header is added.</td></tr>
                    </tbody>
                </table>
                <h3 class="fwi-about-subheading">Verifying on the receiver (PHP)</h3>
                <pre class="fwi-about-code">$body      = file_get_contents( 'php://input' );   // raw bytes, before json_decode()
$expected  = 'sha256=' . hash_hmac( 'sha256', $body, $secret );
$signature = $_SERVER['HTTP_X_FWI_SIGNATURE'] ?? '';

if ( ! hash_equals( $expected, $signature ) ) {   // constant-time comparison
    http_response_code( 401 );
    exit;
}

$data = json_decode( $body, true );</pre>
                <ul class="fwi-about-list">
                    <li><strong>Custom headers cannot interfere.</strong> While a request is signed, any global, per-form, or caller-supplied header named <code>X-FWI-Signature</code> — in any letter case — is dropped and exactly one generated header is sent. When signing is off, custom headers are sent exactly as configured.</li>
                    <li><strong>Each endpoint is signed separately</strong>, so endpoints with different secrets each receive their own correct signature over the same body.</li>
                    <li><strong>Secrets stay private.</strong> They are stored in the WordPress options table (<code>FWI_signing_secret</code>, and on each endpoint in <code>FWI_webhooks</code>) and shown only in the settings fields to administrators. They are never sent in payloads, URLs, or headers, and never written to the Delivery Log, exports, REST or AJAX responses, or retry records.</li>
                    <li><strong>Secrets are stored exactly as typed</strong>, apart from surrounding whitespace and control characters, up to 512 characters, so characters such as <code>%</code> and <code>&lt;</code> are kept.</li>
                </ul>
                <h3 class="fwi-about-subheading">Retries, rotation, and removed endpoints</h3>
                <p>
                    A background retry re-sends the stored URL and body unchanged. For retries queued by 3.1.0 or later, the <code>X-FWI-Signature</code> header is recomputed on every attempt
                    from the endpoint's <em>current</em> saved secret. The endpoint is identified by its configured URL (without the query parameters added at send time), with its position used only to tell apart blocks that share a URL.
                    No secret is stored in the retry record.
                </p>
                <table class="fwi-about-table">
                    <thead><tr><th>Change after a delivery was queued</th><th>Next retry attempt</th></tr></thead>
                    <tbody>
                        <tr><td>Nothing</td><td>Same body, same signature.</td></tr>
                        <tr><td>Secret rotated (endpoint or shared)</td><td>Same body, signed with the new secret. Rotate on the receiver at the same time, or accept both secrets for about 24 hours.</td></tr>
                        <tr><td>Endpoint secret cleared, shared secret set</td><td>Signed with the shared secret.</td></tr>
                        <tr><td>All applicable secrets cleared</td><td>Sent unsigned; the earlier generated signature is removed.</td></tr>
                        <tr><td>Signing turned on</td><td>Signed with the new secret.</td></tr>
                        <tr><td>Other endpoints added, removed, or re-ordered</td><td>The endpoint is still found by its URL and signed with its own current secret.</td></tr>
                        <tr><td>This endpoint removed, or its URL edited</td><td>Replayed exactly as queued — same URL and headers, including the signature computed when it was queued. Never re-signed with another endpoint's secret and never sent to a different URL.</td></tr>
                        <tr><td>Retry queued before 3.1.0</td><td>Replayed exactly as queued, unsigned, as in earlier versions.</td></tr>
                    </tbody>
                </table>
                <div class="fwi-about-note">
                    Removing an endpoint does not cancel retries that are already queued for it; they continue until they succeed or are abandoned after the sixth attempt. Deactivating the plugin discards all pending retries.
                </div>
            </div>

            <!-- Public Action Hook -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Public Action Hook — <code>do_action('fwi_submission')</code></h2>
                <p>
                    Any WordPress code — including third-party form plugins — can trigger the webhook without depending on Elementor.
                    Call the action anywhere a form submission is processed:
                </p>
                <pre class="fwi-about-code">do_action( 'fwi_submission', $formIdentifier, $fields );</pre>
                <table class="fwi-about-table">
                    <thead><tr><th>Parameter</th><th>Type</th><th>Description</th></tr></thead>
                    <tbody>
                        <tr><td><code>$formIdentifier</code></td><td><code>array{form_name: string, form_id: string}</code></td><td>Associative array identifying the form. <code>form_name</code> is used for exclusion checks and per-form overrides. <code>form_id</code> is the native form identifier (used in the payload when no <code>form_id</code> override is configured in settings).</td></tr>
                        <tr><td><code>$fields</code></td><td><code>array&lt;string, mixed&gt;</code></td><td>Associative array of field names / IDs to either raw values (legacy) or structured <code>id</code> / <code>label</code> / <code>value</code> entries. Both kinds can be mixed. The array keys become the <code>submission_data</code> keys in the payload. See <em>Field input formats</em> below.</td></tr>
                    </tbody>
                </table>

                <p style="margin-top:16px;">Two optional parameters allow runtime overrides for a single call:</p>
                <pre class="fwi-about-code">do_action( 'fwi_submission', $formIdentifier, $fields, $urlQuery, $requestHeaders );</pre>
                <table class="fwi-about-table">
                    <thead><tr><th>Parameter</th><th>Type</th><th>Description</th></tr></thead>
                    <tbody>
                        <tr><td><code>$urlQuery</code></td><td><code>array&lt;string, mixed&gt;</code></td><td>Extra query parameters merged onto the webhook URL for this call only.</td></tr>
                        <tr><td><code>$requestHeaders</code></td><td><code>array&lt;string, string&gt;</code></td><td>Extra headers merged after global and per-form headers for this call only.</td></tr>
                    </tbody>
                </table>

                <div class="fwi-about-note">
                    <strong>Note:</strong> WordPress discards return values from <code>do_action</code>. Use <code>fwi_submit_form()</code> (see below) when you need to know whether the submission succeeded.
                </div>

                <h3 class="fwi-about-subheading">Example — Custom Form Plugin (legacy values)</h3>
                <pre class="fwi-about-code">// After your form validates and you have the field values:
do_action(
    'fwi_submission',
    [ 'form_name' => 'My Custom Contact Form', 'form_id' => $formId ],
    [                                    // field data — labels are sent as ""
        'first_name' => $firstName,
        'email'      => $email,
        'interests'  => [ 'Music', 'Travel' ],   // multi-value
        'message'    => $message,
    ]
);</pre>

                <h3 class="fwi-about-subheading">Example — Structured Entries With Labels</h3>
                <pre class="fwi-about-code">do_action(
    'fwi_submission',
    [ 'form_name' => 'My Custom Contact Form', 'form_id' => $formId ],
    [
        'email'     => [ 'id' => 'email', 'label' => 'Email Address', 'value' => $email ],
        'interests' => [ 'id' => 'interests', 'label' => 'Interests', 'value' => [ 'Music', 'Travel' ] ],
        'consent'   => [                 // optional acceptance_text for a consent checkbox
            'id'              => 'consent',
            'label'           => 'Consent',
            'value'           => 'on',
            'acceptance_text' => 'I agree to the Privacy Policy',
        ],
    ]
);</pre>

                <h3 class="fwi-about-subheading">Example — Mixed Legacy And Structured Entries</h3>
                <pre class="fwi-about-code">do_action(
    'fwi_submission',
    [ 'form_name' => 'My Custom Contact Form', 'form_id' => $formId ],
    [
        'name'      => 'Jane Smith',
        'interests' => [ 'Music', 'Travel' ],
        'email'     => [ 'id' => 'email', 'label' => 'Email Address', 'value' => 'jane@example.com' ],
    ]
);

// Payload:
// "submission_data": { "name": "Jane Smith", "interests": [ "Music", "Travel" ], "email": "jane@example.com" },
// "fields": [
//   { "id": "name", "label": "", "value": "Jane Smith" },
//   { "id": "interests", "label": "", "value": [ "Music", "Travel" ] },
//   { "id": "email", "label": "Email Address", "value": "jane@example.com" }
// ]</pre>

                <h3 class="fwi-about-subheading">Field input formats</h3>
                <p>
                    The <code>$fields</code> argument of both public APIs accepts two kinds of entries, which can be mixed freely. Signatures and argument positions are unchanged, and there is no extra metadata argument.
                </p>
                <ul class="fwi-about-list">
                    <li><strong>Legacy value:</strong> any scalar, <code>null</code>, or array, processed exactly as in 2.x. Arrays become multi-value fields: arrays of sanitised strings, with their keys preserved. Every other value becomes a sanitised string (<code>null</code> becomes <code>""</code>). In <code>fields</code>, a legacy entry's <code>id</code> is the array key cast to a string and its <code>label</code> is an empty string, because no label was supplied.</li>
                    <li><strong>Structured entry:</strong> <code>[ 'id' =&gt; string, 'label' =&gt; string, 'value' =&gt; mixed ]</code>. The outer array key is always the <code>submission_data</code> key, even when <code>id</code> differs. <code>id</code> and <code>label</code> are used in <code>fields</code>, with the label sanitised as text. <code>value</code> goes through the same sanitisation as a legacy value, so arrays stay multi-value fields and both representations carry the identical result. A nested <code>value</code> is never itself treated as a structured entry.</li>
                    <li><strong>Acceptance text:</strong> a structured entry may add an optional fourth key, <code>'acceptance_text' =&gt; string</code>, intended for consent or acceptance checkboxes. It is sanitised as plain text, so tags are removed and only their visible wording is kept, and it is copied to the <code>fields</code> entry only when the result is non-empty. A missing, non-string, or blank <code>acceptance_text</code> simply leaves the key out. It never changes <code>submission_data</code> and never affects whether an entry counts as structured.</li>
                    <li><strong>Detection:</strong> an entry is structured only when it is an array containing <em>all three</em> keys <code>id</code>, <code>label</code>, and <code>value</code>, and <code>id</code> and <code>label</code> are both strings. Presence is checked with <code>array_key_exists()</code>, so a <code>null</code> value counts as supplied. Empty strings are accepted. Extra keys do not affect detection: <code>acceptance_text</code> is read from a structured entry, and any other extra key is ignored. Anything else, including ordinary checkbox arrays, arrays missing one of the keys, and non-string <code>id</code>/<code>label</code>, is processed as a legacy value.</li>
                </ul>
                <div class="fwi-about-note">
                    <strong>Reserved shape.</strong> Since 3.0.0, a legacy integration that passes an associative multi-value array with the keys <code>id</code>, <code>label</code>, and <code>value</code> and string <code>id</code>/<code>label</code> (with or without other keys) will see it read as a structured entry.
                    For example, <code>'meta' =&gt; [ 'id' =&gt; '7', 'label' =&gt; 'Seven', 'value' =&gt; 'x' ]</code> now sends <code>"meta": "x"</code> in <code>submission_data</code> instead of the whole array.
                    To keep the old output, wrap the array as the value of a structured entry: <code>'meta' =&gt; [ 'id' =&gt; 'meta', 'label' =&gt; '', 'value' =&gt; [ … ] ]</code>.
                    The built-in Elementor bridges always wrap values this way, so Elementor submissions are not affected.
                </div>

                <h3 class="fwi-about-subheading">Example — With Runtime Overrides</h3>
                <pre class="fwi-about-code">do_action(
    'fwi_submission',
    [ 'form_name' => 'Newsletter Signup', 'form_id' => $formId ],
    [ 'email' => $email ],
    [ 'source' => 'footer-widget' ],     // extra query param for this call only
    [ 'X-Campaign' => 'spring-2025' ]    // extra header for this call only
);</pre>
            </div>

            <!-- Result-Aware Helper -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Result-Aware Helper — <code>fwi_submit_form()</code></h2>
                <p>
                    When the calling code needs to inspect the outcome, use <code>fwi_submit_form()</code> instead of <code>do_action</code>.
                    It submits the form to the webhook and returns a <code>WebhookResponse</code> object with readonly <code>ok</code> and <code>msg</code> properties:
                </p>
                <pre class="fwi-about-code">$result = fwi_submit_form( [ 'form_name' => $formName, 'form_id' => $formId ], $fields );

if ( ! $result->ok ) {
    // $result->msg contains a user-facing error description
}</pre>
                <p>It accepts the same four parameters as the action hook and respects the same active-state gate, exclusion list, and per-form overrides.</p>
                <table class="fwi-about-table">
                    <thead><tr><th>Parameter</th><th>Type</th><th>Description</th></tr></thead>
                    <tbody>
                        <tr><td><code>$formIdentifier</code></td><td><code>array{form_name: string, form_id: string}</code></td><td>Associative array with <code>form_name</code> and <code>form_id</code> keys identifying the form.</td></tr>
                        <tr><td><code>$fields</code></td><td><code>array&lt;string, mixed&gt;</code></td><td>Associative array of field names / IDs to either raw values (legacy) or structured <code>id</code> / <code>label</code> / <code>value</code> entries. Both kinds can be mixed. The rules are the same as for the action hook (see <em>Field input formats</em> above).</td></tr>
                        <tr><td><code>$urlQuery</code></td><td><code>array&lt;string, mixed&gt;</code></td><td>Optional extra query parameters for this call only.</td></tr>
                        <tr><td><code>$requestHeaders</code></td><td><code>array&lt;string, string&gt;</code></td><td>Optional extra headers for this call only.</td></tr>
                    </tbody>
                </table>
                <pre class="fwi-about-code" style="margin-top:12px;">$form = [ 'form_name' =&gt; 'Contact', 'form_id' =&gt; 'contact-1' ];

// Legacy values (unchanged from 2.x) — labels are sent as ""
$result = fwi_submit_form( $form, [
    'name'      =&gt; 'Jane Smith',
    'interests' =&gt; [ 'Music', 'Travel' ],   // multi-value
] );

// Structured entries with labels (and optional acceptance text)
$result = fwi_submit_form( $form, [
    'email'     =&gt; [ 'id' =&gt; 'email', 'label' =&gt; 'Email Address', 'value' =&gt; 'jane@example.com' ],
    'interests' =&gt; [ 'id' =&gt; 'interests', 'label' =&gt; 'Interests', 'value' =&gt; [ 'Music', 'Travel' ] ],
    'consent'   =&gt; [
        'id'              =&gt; 'consent',
        'label'           =&gt; 'Consent',
        'value'           =&gt; 'on',
        'acceptance_text' =&gt; 'I agree to the Privacy Policy',
    ],
] );

// Mixed, with the optional query and header arguments
$result = fwi_submit_form( $form, [
    'name'  =&gt; 'Jane Smith',
    'email' =&gt; [ 'id' =&gt; 'email', 'label' =&gt; 'Email Address', 'value' =&gt; 'jane@example.com' ],
], [ 'source' =&gt; 'landing-page' ], [ 'X-Campaign' =&gt; 'spring' ] );</pre>
                <p>The input format does not change the return value or retry behaviour described below.</p>
                <p style="margin-top:12px;"><strong>Return value:</strong> <code>WebhookResponse</code> — a read-only object. Properties are readonly and cannot be modified after the object is created.</p>
                <table class="fwi-about-table">
                    <thead><tr><th>Property</th><th>Type</th><th>Description</th></tr></thead>
                    <tbody>
                        <tr><td><code>ok</code></td><td><code>bool</code></td><td><code>true</code> when the webhook accepted the submission (HTTP 200/201/202/204); <code>false</code> on any failure.</td></tr>
                        <tr><td><code>status</code></td><td><code>int</code></td><td>HTTP status code returned by the webhook endpoint. <code>0</code> when no HTTP response was received (early exits, transport-level errors).</td></tr>
                        <tr><td><code>msg</code></td><td><code>string</code></td><td>User-facing error description when <code>ok</code> is <code>false</code>; empty string on success.</td></tr>
                        <tr><td><code>data</code></td><td><code>mixed</code></td><td>The webhook's response body when an HTTP response was received — JSON-decoded if valid JSON, raw string otherwise. <code>null</code> for early exits and transport-level errors. Not intended for public display.</td></tr>
                        <tr><td><code>failedDeliveries</code></td><td><code>array</code></td><td>One entry per endpoint whose dispatch failed, each with <code>url</code>, <code>headers</code>, <code>body</code>, and <code>label</code> keys describing the exact request that was sent (<code>headers</code> include that endpoint's <code>X-FWI-Signature</code> when signed). Since 3.1.0 each entry also has <code>endpoint_url</code> (the configured base URL, without appended query parameters), <code>endpoint_index</code> (its position in the settings), and <code>signed</code> (bool). Signing secrets are never included. Always empty for early exits where nothing was dispatched. Callers may use it to implement their own retry logic.</td></tr>
                    </tbody>
                </table>
                <div class="fwi-about-note">
                    If the webhook integration is disabled in settings, <code>fwi_submit_form()</code> returns immediately with <code>ok: false</code>, <code>msg</code> set to an error description, and <code>data: null</code> — no request is sent.
                </div>
                <div class="fwi-about-note">
                    <strong>Note:</strong> the background retries provided by the <em>Webhook Failure Mode</em> setting apply only to Elementor form submissions (classic and Atomic). <code>fwi_submit_form()</code> and the <code>fwi_submission</code> action hook always return the real result immediately and never queue retries.
                </div>
            </div>

            <!-- Delivery Log -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Delivery Log</h2>
                <p><strong>Webhook Integrator → Delivery Log</strong> logs every webhook request the plugin has made. (This page was named <em>Analytics</em> before 3.1.0; its address, <code>admin.php?page=FWI-analytics</code>, is unchanged, so existing bookmarks keep working.)</p>
                <ul class="fwi-about-list">
                    <li>Accordion sections for <em>Total Requests</em> and <em>Total Errors</em>, each sorted newest-first.</li>
                    <li>Each entry shows the timestamp, form name, HTTP response code, full webhook URL, request payload, and raw response body. Request headers — including <code>X-FWI-Signature</code> — are not logged, and signing secrets never appear in the log, exports, or API responses.</li>
                    <li>When multiple webhook endpoints are configured, each endpoint generates its <strong>own separate log entry</strong> per form submission. Entries for labelled endpoints display a coloured badge showing the webhook label.</li>
                    <li>Background retry attempts (see the <em>Webhook Failure Mode</em> setting) appear as their own entries, labelled with the attempt number appended to the webhook label — e.g. <em>CRM (retry 2/6)</em> — so a failed delivery and its retries can be traced together by label and timestamp.</li>
                    <li><strong>Redaction:</strong> a field counts as sensitive when its <code>submission_data</code> key, its <code>fields[].id</code>, or its <code>fields[].label</code> contains <code>password</code>, <code>pass</code>, <code>pwd</code>, <code>secret</code>, <code>token</code>, <code>api_key</code>, <code>ssn</code>, <code>social_security</code>, <code>credit_card</code>, <code>cc_number</code>, <code>cvv</code>, or <code>card_number</code> (case-insensitive). Its value is shown as <code>[REDACTED]</code> in <em>both</em> <code>submission_data</code> and <code>fields</code>, so it cannot leak through either one. Because labels count too, a field labelled "Password" is redacted even when its ID is generic, and so is any field whose label merely contains a pattern (e.g. "Passport"). <code>acceptance_text</code> is the form's own wording rather than something the visitor typed, so it is logged unredacted. Only the logged copy is altered; the webhook always receives the real values. Retry attempts are logged with the same redaction.</li>
                    <li><strong>Size limit:</strong> logged request payloads are capped at 64 KB. When a payload is larger, the <code>fields</code> array is replaced first with a <code>_truncated</code> marker, since it duplicates <code>submission_data</code>. If the payload is still too large, <code>submission_data</code> is replaced as well.</li>
                    <li>Filter by <strong>year / month</strong>, by <strong>webhook endpoint</strong> (when more than one labelled endpoint exists), or by free-text search. Paginate at 5 / 10 / 25 / 50 / 100 entries per page.</li>
                    <li><strong>Delete</strong> a single entry via AJAX, <strong>Clear All Logs</strong> after confirmation, or export as <strong>CSV</strong> / <strong>JSON</strong> (both include the webhook label column).</li>
                    <li>A daily WP-Cron event automatically purges entries older than the configured <strong>Log Retention</strong> period (default 3 months).</li>
                </ul>
            </div>

            <!-- REST API -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Delivery Log REST API</h2>
                <p>A read-only REST endpoint returns the same data as <em>Export JSON</em>.</p>
                <p><strong>Route:</strong> <code>GET /wp-json/fwi/v1/analytics</code> — unchanged by the 3.1.0 rename, as are authentication, error codes and messages, and the response structure, so existing API clients keep working.</p>
                <p>Enable the API and retrieve your key from the <strong>Delivery Log API</strong> card on the Delivery Log page. Pass the key in every request:</p>
                <pre class="fwi-about-code">Authorization: &lt;your-api-key&gt;</pre>
                <table class="fwi-about-table">
                    <thead><tr><th>Query Parameter</th><th>Default</th><th>Max</th><th>Description</th></tr></thead>
                    <tbody>
                        <tr><td><code>page</code></td><td>1</td><td>—</td><td>1-based page number, clamped to the last page.</td></tr>
                        <tr><td><code>per_page</code></td><td>25</td><td>100</td><td>Entries returned per page.</td></tr>
                    </tbody>
                </table>
                <p>Pagination metadata is returned via <code>X-WP-Total</code>, <code>X-WP-TotalPages</code>, and <code>X-FWI-Page</code> response headers. Cross-origin requests are permitted from any origin.</p>
            </div>

            <!-- Automatic Updates -->
            <div class="fwi-card">
                <h2 class="fwi-card-title">Automatic Updates</h2>
                <p>
                    The plugin checks <strong>GitHub Releases</strong> for new versions and integrates with the standard WordPress update pipeline.
                    A standard <em>"Update available"</em> notice appears on the Plugins screen when a new release is published.
                    Updates can be applied from <strong>Dashboard → Updates</strong> like any WordPress.org plugin.
                </p>
                <p>A <strong>"Check for updates"</strong> link in the plugin row clears the 12-hour release cache and forces an immediate re-check.</p>
            </div>

        </div><!-- .fwi-wrap -->
        <?php
    }
}
