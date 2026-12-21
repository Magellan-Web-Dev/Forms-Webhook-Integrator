<?php
declare(strict_types=1);

namespace FormsWebhookIntegrator\Webhook;

if (!defined('ABSPATH')) exit;

use FormsWebhookIntegrator\Settings\SettingsManager;

/**
 * Listens for form submissions via the fwi_submission action and forwards them
 * to the configured webhook.
 *
 * Hooks into the fwi_submission action only when the webhook is marked active in
 * settings. On each submission it assembles a structured JSON payload — including
 * website metadata, client info, sanitised field values, IP-based geolocation
 * data via ipapi.co, and a UTC timestamp (date, time, and ISO 8601 datetime)
 * — then POSTs it to every configured webhook URL. When a signing secret
 * applies to an endpoint, its request carries an X-FWI-Signature HMAC of the
 * exact body (see RequestSigner). All requests (successful and failed) are
 * written to the Delivery Log via WebhookLogger.
 *
 * External code can trigger a submission via:
 *   do_action('fwi_submission', $formIdentifier, $formFields);
 * where $formIdentifier is an associative array with 'form_name' (string) and
 * 'form_id' (string) keys, and $formFields is an associative array of field
 * names to either legacy field values or structured field entries
 * (['id' => string, 'label' => string, 'value' => mixed]); both may be mixed.
 *
 * The payload carries the submitted values twice: submission_data (the
 * original key → value map) and fields (a JSON array of {id, label, value}
 * objects in submission order).
 */
final class WebhookHandler
{
    /**
     * Records each webhook request and its outcome for display on the Delivery Log page.
     *
     * @var WebhookLogger
     */
    private readonly WebhookLogger $logger;

    /**
     * Constructs the handler and its logging dependency.
     *
     * @param SettingsManager $settings Shared settings store used to read the webhook
     *                                  URL, client info, excluded forms, and the
     *                                  outside-US blocking flag.
     */
    public function __construct(
        private readonly SettingsManager $settings
    ) {
        $this->logger = new WebhookLogger();
    }

    /**
     * Registers the fwi_submission action hook when the webhook is active.
     *
     * Called once from {@see Plugin::init()}. When the webhook is disabled in
     * settings the hook is simply not registered, so no submission processing occurs.
     *
     * @return void
     */
    public function register(): void
    {
        add_action('fwi_submission', [$this, 'handleFormSubmission'], 10, 4);
    }

    /**
     * Processes a form submission and POSTs it to the webhook.
     *
     * Can be called directly or via do_action('fwi_submission', $formIdentifier, $fields).
     * When called directly the return value indicates whether the webhook was sent
     * successfully, allowing callers (e.g. ElementorFormsBridge) to surface errors
     * back to the user. When invoked through do_action WordPress discards the return
     * value, which is fine for integrations that do not need feedback.
     *
     * Execution flow:
     *  1. Verify the webhook integration is active.
     *  2. Verify the form is not excluded.
     *  3. Build the full webhook URL (base URL + configured query params).
     *  4. Assemble the payload: website info, client data, sanitised fields
     *     (as both submission_data and the fields array), IP geolocation via
     *     ipapi.co, and a timestamp.
     *  5. If outside-US blocking is enabled and the submitter's country is not
     *     "United States", abort and return a failure result.
     *  6. JSON-encode the payload once and POST those exact bytes to each
     *     webhook, signing each endpoint's copy of the headers with its own
     *     effective secret when one applies.
     *  7. Log the outcome (success or failure) via WebhookLogger.
     *
     * @param array{form_name: string, form_id: string} $formIdentifier
     *                                              Associative array identifying the form.
     *                                              'form_name' is used for exclusion checks and
     *                                              per-form override lookups. 'form_id' is the
     *                                              native form identifier supplied by the caller;
     *                                              it is used in the payload only when no form_id
     *                                              override is configured in settings.
     * @param array<string, mixed> $fields          Associative array of field names to values.
     *                                              Each value is either a legacy value (scalar,
     *                                              null, or multi-value array) or a structured
     *                                              field ['id' => string, 'label' => string,
     *                                              'value' => mixed], optionally with
     *                                              'acceptance_text' => string; see
     *                                              isStructuredField(). The outer key is always
     *                                              the submission_data key. Legacy entries appear
     *                                              in fields with id = the key and an empty label.
     * @param array<string, mixed> $urlQuery        Optional extra query parameters to append to
     *                                              the webhook URL (merged after the base URL and
     *                                              settings-configured params are applied).
     * @param array<string, string> $requestHeaders  Optional extra request headers (key → value).
     *                                              Merged after the settings-configured headers;
     *                                              caller-supplied values override settings values
     *                                              for any shared keys. While signing applies to an
     *                                              endpoint, a header named X-FWI-Signature (any
     *                                              case) is replaced by the generated signature.
     *
     * @return WebhookResponse 'ok' is true on success, false on any failure.
     *                          'status' is the HTTP response code (0 when no HTTP
     *                          response was received). 'msg' contains a user-facing
     *                          error description when 'ok' is false, and an empty
     *                          string on success. 'data' holds the JSON-decoded (or
     *                          raw) response body when an HTTP response was received;
     *                          null otherwise.
     */
    public function handleFormSubmission(array $formIdentifier, array $fields, array $urlQuery = [], array $requestHeaders = []): WebhookResponse
    {
        $formName     = (string) ($formIdentifier['form_name'] ?? '');
        $passedFormId = (string) ($formIdentifier['form_id'] ?? '');

        if (!$this->settings->isActive()) {
            return new WebhookResponse(ok: false, msg: 'The webhook integration is not active.');
        }

        // Check if this form is excluded
        if (in_array($formName, $this->settings->getExcludedForms(), true)) {
            return new WebhookResponse(ok: false, msg: 'This form is excluded from webhook submissions by the current settings.');
        }

        $webhooks = $this->settings->getWebhooks();
        if (empty($webhooks)) {
            return new WebhookResponse(ok: false, msg: 'No webhook URL is configured.');
        }

        // ── Build payload once (shared across all webhook endpoints) ──────────

        $formData = [];

        // Add website data
        $formData['website_info'] = [
            'name'   => get_bloginfo('name'),
            'url'    => home_url(),
            'id'     => $this->settings->getWebsiteId(),
            'client' => [
                'first_name' => $this->settings->getClientFirstName(),
                'last_name'  => $this->settings->getClientLastName(),
                'id'         => $this->settings->getClientId(),
            ],
            'page' => $this->buildPageInfo(),
        ];

        // Add form name and identifier — settings override wins; caller-supplied form_id is the fallback
        $formOverride          = $this->settings->getFormOverride($formName);
        $formData['form_name'] = $formName;
        $settingsFormId        = $formOverride['form_id'];
        $formData['form_id']   = $settingsFormId !== '' ? $settingsFormId : $passedFormId;

        // Mirror the admin-configured URL query parameters into the payload
        $formData['custom_parameters'] = $this->buildCustomParameters($formOverride);

        // Sanitize and store submission fields, preserving array structure for
        // multi-value fields such as checkbox groups. Each entry produces both
        // its submission_data key (unchanged legacy shape, absent entirely when
        // there are no fields) and one {id, label, value} object in the fields
        // list, carrying the identical sanitised value. Both are built in this
        // single pass, so fields[i] always corresponds to the i-th
        // submission_data key — WebhookLogger relies on that pairing to redact
        // both representations consistently.
        $fieldList = [];

        foreach ($fields as $key => $entry) {
            if (self::isStructuredField($entry)) {
                $value = self::sanitizeFieldValue($entry['value']);
                $field = [
                    'id'    => $entry['id'],
                    'label' => sanitize_text_field($entry['label']),
                    'value' => $value,
                ];

                $acceptanceText = self::sanitizeAcceptanceText($entry);
                if ($acceptanceText !== '') {
                    $field['acceptance_text'] = $acceptanceText;
                }
            } else {
                $value = self::sanitizeFieldValue($entry);
                $field = ['id' => (string) $key, 'label' => '', 'value' => $value];
            }

            $formData['submission_data'][$key] = $value;
            $fieldList[] = $field;
        }

        // Always a numerically indexed list, so it encodes as a JSON array — [] when empty.
        $formData['fields'] = $fieldList;

        // Attempt to get user IP address
        $ip = null;

        if (isset($_SERVER['HTTP_CLIENT_IP']) && !empty($_SERVER['HTTP_CLIENT_IP'])) {
            $ip = $_SERVER['HTTP_CLIENT_IP'];
        } elseif (isset($_SERVER['HTTP_X_FORWARDED_FOR']) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
        } elseif (isset($_SERVER['HTTP_X_REAL_IP']) && !empty($_SERVER['HTTP_X_REAL_IP'])) {
            $ip = $_SERVER['HTTP_X_REAL_IP'];
        } elseif (isset($_SERVER['REMOTE_ADDR']) && !empty($_SERVER['REMOTE_ADDR'])) {
            $ip = $_SERVER['REMOTE_ADDR'];
        }

        // Add client location data
        $clientKeyName = 'client_location_data';

        if ($ip) {
            // Handle multiple IP addresses (proxies) — take the first one
            $ip = trim(explode(',', $ip)[0]);

            $ipErrorMessage  = 'Unable to get client location information from the user IP address.';
            $ipUrl           = 'https://ipapi.co/' . $ip . '/json';

            // The geolocation lookup blocks the form submission, so keep its
            // timeout short and filterable. A slow ipapi.co response should not
            // be able to stall the submission for the full default timeout.
            $ipTimeout       = (int) apply_filters('fwi_ip_lookup_timeout', 3);
            $ipLookupRequest = wp_remote_get($ipUrl, ['timeout' => $ipTimeout]);

            if (!is_wp_error($ipLookupRequest)) {
                $ipData    = wp_remote_retrieve_body($ipLookupRequest);
                $ipDecoded = json_decode($ipData, true);

                if (isset($ipDecoded['error'])) {
                    $formData[$clientKeyName]['error'] = $ipErrorMessage;
                } else {
                    $ipKeysToParse = ['city', 'region', 'region_code', 'country_name', 'postal', 'latitude', 'longitude', 'timezone'];

                    foreach ($ipKeysToParse as $key) {
                        if (isset($ipDecoded[$key])) {
                            // Block submissions outside the US if the setting is enabled
                            if (
                                $this->settings->isBlockOutsideUs() &&
                                $key === 'country_name' &&
                                $ipDecoded[$key] !== 'United States'
                            ) {
                                return new WebhookResponse(ok: false, msg: 'Form submissions cannot be made from a location outside of the United States.');
                            }

                            $formData[$clientKeyName][$key] = sanitize_text_field($ipDecoded[$key]);
                        }
                    }
                }
            } else {
                $formData[$clientKeyName]['error'] = $ipErrorMessage;
            }
        } else {
            $ip = 'Unknown';
        }

        // Assign IP address field — value is 'Unknown' if it could not be acquired
        $formData[$clientKeyName]['ip'] = $ip;

        // Set timestamp — all three values are derived from one captured
        // instant, so they always agree (even across a second or midnight
        // boundary). date and time keep their pre-3.1.0 formats; datetime is
        // the same UTC instant in ISO 8601.
        $submittedAt = time();
        $formData['timestamp'] = [
            'date'     => gmdate('Y-m-d', $submittedAt),
            'time'     => gmdate('H:i:s', $submittedAt),
            'datetime' => gmdate('Y-m-d\TH:i:s\Z', $submittedAt),
        ];

        // Convert form data to JSON
        $jsonData = json_encode($formData);

        if ($jsonData === false) {
            error_log('FWI JSON encoding error: ' . json_last_error_msg());
            return new WebhookResponse(ok: false, msg: 'There was an issue compiling the submission data to send to the webhook.');
        }

        // Build shared headers — Content-Type first, then settings headers, then caller-supplied headers.
        // These are the base for every endpoint; each endpoint's signature (if any) is
        // added to its own copy below, because endpoints can have different secrets.
        $headers = ['Content-Type' => 'application/json'];

        foreach ($this->settings->getWebhookHeaders() as $customHeader) {
            if (!empty($customHeader['key'])) {
                $headers[$customHeader['key']] = $customHeader['value'];
            }
        }

        foreach ($requestHeaders as $key => $value) {
            if (!empty($key)) {
                $headers[$key] = $value;
            }
        }

        // ── Dispatch to each configured webhook endpoint ───────────────────────

        $overallOk        = true;
        $lastResponse     = new WebhookResponse(ok: false, msg: 'No webhook URLs with a configured URL were found.');
        $failedDeliveries = [];

        // Each endpoint POST is synchronous and blocks the submission response,
        // so the per-request timeout is filterable for site owners running slow
        // or many endpoints who need to tune the front-end wait.
        $webhookTimeout = (int) apply_filters('fwi_webhook_timeout', 10);

        foreach ($webhooks as $idx => $webhook) {
            $webhookUrl = $this->settings->buildWebhookUrlForWebhook($webhook);
            if (empty($webhookUrl)) {
                continue;
            }

            if (!empty($urlQuery)) {
                $webhookUrl = add_query_arg($urlQuery, $webhookUrl);
            }

            $label = trim((string) ($webhook['label'] ?? ''));
            if ($label === '') {
                $label = 'Webhook ' . ($idx + 1);
            }

            // Sign the final encoded body — the exact bytes sent below — with
            // this endpoint's effective secret. Unsigned endpoints get the
            // shared headers unchanged.
            $signingSecret   = $this->settings->getEffectiveSigningSecret($webhook);
            $endpointHeaders = RequestSigner::sign($headers, $jsonData, $signingSecret);

            // Exactly what was sent, plus the endpoint identity a background
            // retry needs to re-sign with the then-current secret: the
            // configured base URL (the request URL also carries appended query
            // parameters) and its position. Never the secret itself.
            $delivery = [
                'url'            => $webhookUrl,
                'headers'        => $endpointHeaders,
                'body'           => $jsonData,
                'label'          => $label,
                'endpoint_url'   => (string) ($webhook['url'] ?? ''),
                'endpoint_index' => (int) $idx,
                'signed'         => $signingSecret !== '',
            ];

            $response = wp_safe_remote_post($webhookUrl, [
                'body'    => $jsonData,
                'headers' => $endpointHeaders,
                'timeout' => $webhookTimeout,
            ]);

            if (is_wp_error($response)) {
                $errorMessage = $response->get_error_message();
                error_log('FWI Webhook error (' . $label . '): ' . $errorMessage);

                $this->logger->log(
                    requestData: $formData,
                    requestUrl: $webhookUrl,
                    responseCode: 0,
                    responseData: (string) wp_json_encode(['error' => $errorMessage]),
                    webhookLabel: $label
                );

                $overallOk          = false;
                $lastResponse       = new WebhookResponse(ok: false, msg: 'There was an issue submitting the form data through the webhook.');
                $failedDeliveries[] = $delivery;
                continue;
            }

            $responseBody = wp_remote_retrieve_body($response);
            $responseCode = (int) wp_remote_retrieve_response_code($response);
            $decodedBody  = !empty($responseBody) ? (json_decode($responseBody, true) ?? $responseBody) : null;
            $okResponse   = in_array($responseCode, [200, 201, 202, 204], true);

            if (!$okResponse) {
                error_log('FWI Webhook response (' . $label . '): ' . $responseBody);
                $overallOk          = false;
                $failedDeliveries[] = $delivery;
            }

            $this->logger->log(
                requestData: $formData,
                requestUrl: $webhookUrl,
                responseCode: $responseCode,
                responseData: $responseBody,
                webhookLabel: $label
            );

            $lastResponse = new WebhookResponse(
                ok: $okResponse,
                status: $responseCode,
                msg: $okResponse ? 'Successfully submitted form data through the webhook.' : 'There was an issue submitting the form data through the webhook.',
                data: $decodedBody
            );
        }

        if ($overallOk) {
            return new WebhookResponse(ok: true, status: $lastResponse->status, msg: 'Successfully submitted form data through all webhooks.', data: $lastResponse->data);
        }

        // ok/status/msg/data mirror $lastResponse (the final endpoint iteration)
        // for backward compatibility; $failedDeliveries carries the precise
        // per-endpoint failure data even when the last endpoint succeeded.
        return new WebhookResponse(
            ok: $lastResponse->ok,
            status: $lastResponse->status,
            msg: $lastResponse->msg,
            data: $lastResponse->data,
            failedDeliveries: $failedDeliveries
        );
    }

    /**
     * Determines whether a $fields entry is a structured field rather than a
     * legacy value.
     *
     * An entry is structured only when it is an array containing all three of
     * the keys id, label, and value, and both id and label are strings. Extra
     * keys do not affect detection; the optional acceptance_text key is read
     * from a structured entry (see sanitizeAcceptanceText()) and any other
     * extra key is ignored. array_key_exists() is used so a null value still
     * counts as supplied, and empty strings are accepted. Anything else —
     * including ordinary multi-value arrays such as checkbox selections — is a
     * legacy value and is processed exactly as before.
     *
     * Reserved shape: a legacy multi-value array that happens to carry these
     * keys with string id and label is therefore read as a structured field.
     *
     * @param mixed $entry One value from the caller's $fields array.
     *
     * @return bool
     */
    private static function isStructuredField(mixed $entry): bool
    {
        return is_array($entry)
            && array_key_exists('id', $entry)
            && array_key_exists('label', $entry)
            && array_key_exists('value', $entry)
            && is_string($entry['id'])
            && is_string($entry['label']);
    }

    /**
     * Applies the plugin's existing field-value sanitisation: arrays keep their
     * keys and become arrays of sanitised strings (multi-value fields); every
     * other value is cast to a sanitised string.
     *
     * Used for both legacy values and structured fields' nested values, so the
     * submission_data and fields representations always carry identical values.
     *
     * @param mixed $value Raw field value.
     *
     * @return string|array<int|string, string>
     */
    private static function sanitizeFieldValue(mixed $value): string|array
    {
        if (is_array($value)) {
            return array_map('sanitize_text_field', array_map('strval', $value));
        }

        return sanitize_text_field((string) $value);
    }

    /**
     * Reads a structured field's optional acceptance_text: the consent wording
     * shown beside an acceptance checkbox.
     *
     * Only a string is accepted. It is sanitised as plain text, so markup such
     * as a privacy-policy link is reduced to its visible wording. The caller
     * adds the key to the fields entry only when this returns a non-empty
     * string; it never affects submission_data or structured-field detection.
     *
     * @param array<int|string, mixed> $entry A structured $fields entry.
     *
     * @return string Sanitised text, or '' when absent, not a string, or blank.
     */
    private static function sanitizeAcceptanceText(array $entry): string
    {
        $text = $entry['acceptance_text'] ?? null;

        return is_string($text) ? sanitize_text_field($text) : '';
    }

    /**
     * Builds page info from the HTTP referrer: the clean URL (no query string)
     * and an associative array of any query parameters that were present.
     *
     * Elementor forms submit via AJAX, so HTTP_REFERER reliably contains the
     * originating page URL. For submissions via do_action('fwi_submission')
     * the referer reflects whatever page triggered the server request.
     *
     * @return array{url: string, query: array<string, string>}
     */
    private function buildPageInfo(): array
    {
        $referer = $_SERVER['HTTP_REFERER'] ?? '';

        if (empty($referer)) {
            return ['url' => '', 'query' => []];
        }

        $parts = wp_parse_url($referer);

        $pageUrl  = ($parts['scheme'] ?? '') . '://' . ($parts['host'] ?? '');
        if (!empty($parts['port'])) {
            $pageUrl .= ':' . $parts['port'];
        }
        $pageUrl .= ($parts['path'] ?? '');

        $query = [];
        if (!empty($parts['query'])) {
            $rawParams = [];
            wp_parse_str($parts['query'], $rawParams);
            foreach ($rawParams as $key => $value) {
                $cleanKey = sanitize_text_field((string) $key);
                if ($cleanKey !== '') {
                    $query[$cleanKey] = sanitize_text_field((string) $value);
                }
            }
        }

        return [
            'url'   => esc_url_raw($pageUrl),
            'query' => $query,
        ];
    }

    /**
     * Merges the global and per-form URL query parameters into a flat map for
     * the payload's custom_parameters key.
     *
     * Global params are applied first so per-form params take precedence, matching
     * the order in which they are appended to the webhook URL. Page-URL passthrough
     * params are intentionally excluded — they are reported in website_info.page.query.
     *
     * @param array{query_params: array<int, array{key: string, value: string}>} $formOverride
     *                            A single form's overrides, as returned by
     *                            SettingsManager::getFormOverride().
     *
     * @return array<string, string> Sanitised key-value pairs, or empty array.
     */
    private function buildCustomParameters(array $formOverride): array
    {
        $rows = array_merge($this->settings->getQueryParams(), $formOverride['query_params']);

        $params = [];
        foreach ($rows as $row) {
            $key = sanitize_text_field((string) ($row['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $params[$key] = sanitize_text_field((string) ($row['value'] ?? ''));
        }

        return $params;
    }
}
