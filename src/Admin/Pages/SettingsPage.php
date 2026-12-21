<?php
declare(strict_types=1);

namespace FormsWebhookIntegrator\Admin\Pages;

if (!defined('ABSPATH')) exit;

use FormsWebhookIntegrator\Settings\SettingsManager;
use FormsWebhookIntegrator\Forms\ElementorFormsHelper;

/**
 * Handles the plugin's main settings admin page.
 *
 * Responsible for two distinct concerns:
 *  - Processing the settings form POST early (via admin_init / processSave) so
 *    that a post-redirect-get pattern can be applied cleanly.
 *  - Rendering the full settings page HTML, including the webhook toggle,
 *    excluded-forms list, webhook URLs with their optional signing secrets,
 *    the shared signing secret, URL query-parameter builder, client fields,
 *    and the outside-US blocking select.
 */
final class SettingsPage
{
    /**
     * Helper that discovers all Elementor form names present on the site,
     * used to populate the excluded-forms dropdown.
     *
     * @var ElementorFormsHelper
     */
    private readonly ElementorFormsHelper $formsHelper;

    /**
     * Constructs the settings page and its form-discovery dependency.
     *
     * @param SettingsManager $settingsManager Shared settings store used to read
     *                                         current values and persist new ones.
     */
    public function __construct(
        private readonly SettingsManager $settingsManager
    ) {
        $this->formsHelper = new ElementorFormsHelper();
    }

    /**
     * Validates and saves the settings form if a valid nonce-protected POST is detected.
     *
     * Runs on admin_init — before any page output — so wp_safe_redirect() can be
     * called to implement a post-redirect-get flow and prevent duplicate submissions
     * on page refresh. Exits early if the request is not a POST, the nonce is
     * invalid, or the current user lacks the manage_options capability.
     *
     * @return void
     */
    public function processSave(): void
    {
        if (
            ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' ||
            !isset($_POST['fwi_settings_nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['fwi_settings_nonce'])), 'fwi_save_settings') ||
            !current_user_can('manage_options')
        ) {
            return;
        }

        // Test-result clearing for changed URLs is handled inside save().
        $this->settingsManager->save(wp_unslash($_POST));

        wp_safe_redirect(
            add_query_arg(['page' => 'FWI-settings', 'fwi_saved' => '1'], admin_url('admin.php'))
        );
        exit;
    }

    /**
     * Renders the full settings page HTML inside the WordPress admin wrapper.
     *
     * Outputs the webhook status toggle, excluded-forms section, webhook URL,
     * URL query-parameter list, client name fields, and the outside-US blocking
     * select. A success notice is shown when redirected back after a successful save.
     * Exits immediately if the current user does not have manage_options capability.
     *
     * @return void
     */
    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $saved         = isset($_GET['fwi_saved']) && $_GET['fwi_saved'] === '1';
        $allForms      = $this->formsHelper->getAllFormNames();
        $excludedForms = $this->settingsManager->getExcludedForms();
        $activeForms   = array_values(array_filter($allForms, fn($f) => !in_array($f, $excludedForms, true)));
        $queryParams   = $this->settingsManager->getQueryParams();
        $isActive      = $this->settingsManager->isActive();
        $webhooks      = $this->settingsManager->getWebhooks();
        $formOverrides = $this->settingsManager->getFormOverrides();
        $sharedSecret  = $this->settingsManager->getSigningSecret();
        $secretMaxLen  = SettingsManager::SIGNING_SECRET_MAX_LENGTH;

        // Ensure at least one (potentially empty) block is rendered.
        if (empty($webhooks)) {
            $webhooks = [['url' => '', 'label' => '', 'secret' => '']];
        }

        ?>
        <div class="wrap fwi-wrap">
            <h1>Forms Webhook Integrator</h1>

            <?php if ($saved): ?>
                <div class="notice notice-success is-dismissible"><p>Settings saved successfully.</p></div>
            <?php endif; ?>

            <form method="post" action="" id="fwi-settings-form">
                <?php wp_nonce_field('fwi_save_settings', 'fwi_settings_nonce'); ?>

                <!-- ── Webhook Status Toggle ───────────────────────────────── -->
                <?php $hasAnyUrl = !empty(array_filter(array_column($webhooks, 'url'))); ?>
                <div class="fwi-card fwi-toggle-card" id="fwi-webhook-toggle-card"<?php if (!$hasAnyUrl): ?> style="display:none"<?php endif; ?>>
                    <h2 class="fwi-card-title">Webhook Status</h2>
                    <div class="fwi-toggle-row">
                        <label class="fwi-toggle" for="fwi_active" aria-label="Toggle webhook active state">
                            <input
                                type="checkbox"
                                id="fwi_active"
                                name="fwi_active"
                                value="1"
                                <?php checked($isActive, true); ?>
                            >
                            <span class="fwi-toggle-slider" aria-hidden="true"></span>
                        </label>
                        <span class="fwi-toggle-label" id="fwi-toggle-label">
                            <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                        </span>
                    </div>
                </div>

                <!-- ── Webhook Settings ────────────────────────────────────── -->
                <div class="fwi-card">
                    <h2 class="fwi-card-title">Webhook Settings</h2>

                    <!-- ── Webhook Endpoints ──────────────────────────────── -->
                    <div id="fwi-webhooks-container">
                        <p class="description" style="margin-bottom:8px;">
                            Form submissions are sent to every endpoint listed below. Add a label so each webhook's logs are easy to identify in the Delivery Log.
                            Each webhook can have its own signing secret; webhooks without one use the shared <em>Signing secret (HMAC)</em> below.
                        </p>
                        <p class="description" id="fwi-test-webhook-note" style="margin-bottom:14px;">
                            <strong>Test Webhook</strong> uses what is currently on this page, including unsaved edits: the URL in its block, and that block's signing secret (or, when it is empty, the shared signing secret field).
                            This lets you check a new URL or secret before saving. Custom headers come from saved settings.
                            Form submissions and background retries always use saved settings.
                        </p>

                        <?php foreach ($webhooks as $idx => $webhook):
                            $wUrl       = (string) ($webhook['url']   ?? '');
                            $wLabel     = (string) ($webhook['label'] ?? '');
                            $wSecret    = $this->settingsManager->getWebhookSigningSecret($webhook);
                            $testResult = $this->settingsManager->getWebhookTestResult($idx);
                            $isFirst    = $idx === 0;
                        ?>
                        <div class="fwi-webhook-block" data-webhook-index="<?php echo $idx; ?>">
                            <div class="fwi-webhook-block-header">
                                <strong class="fwi-webhook-block-title">Webhook <?php echo ($idx + 1); ?></strong>
                                <?php if (!$isFirst): ?>
                                    <button type="button" class="button fwi-remove-webhook-btn" aria-label="Remove webhook <?php echo ($idx + 1); ?>">Remove</button>
                                <?php endif; ?>
                            </div>

                            <div class="fwi-webhook-url-row" style="margin-bottom:6px;">
                                <input
                                    type="url"
                                    class="fwi-webhook-url-input regular-text"
                                    name="fwi_webhooks[<?php echo $idx; ?>][url]"
                                    value="<?php echo esc_attr($wUrl); ?>"
                                    placeholder="https://..."
                                    aria-label="Webhook <?php echo ($idx + 1); ?> URL"
                                >
                                <button type="button" class="button fwi-test-webhook-btn" data-webhook-index="<?php echo $idx; ?>"<?php echo empty($wUrl) ? ' disabled' : ''; ?>>
                                    Test Webhook
                                </button>
                            </div>

                            <div class="fwi-webhook-live-result fwi-test-result" hidden></div>

                            <?php if (!empty($testResult)): ?>
                                <?php $testOk = !empty($testResult['success']); ?>
                                <div class="fwi-last-test <?php echo $testOk ? 'fwi-last-test-success' : 'fwi-last-test-error'; ?>">
                                    <strong>Last test:</strong>
                                    <?php echo esc_html($testResult['message'] ?? ''); ?>
                                    <span class="fwi-last-test-meta">— <?php echo esc_html($testResult['time'] ?? ''); ?></span>
                                </div>
                            <?php endif; ?>

                            <div style="margin-top:8px;">
                                <input
                                    type="text"
                                    class="regular-text fwi-webhook-label-input"
                                    name="fwi_webhooks[<?php echo $idx; ?>][label]"
                                    value="<?php echo esc_attr($wLabel); ?>"
                                    placeholder="Label (optional — shown in the Delivery Log)"
                                    aria-label="Webhook <?php echo ($idx + 1); ?> label"
                                >
                            </div>

                            <div class="fwi-webhook-secret-row" style="margin-top:8px;">
                                <input
                                    type="text"
                                    class="regular-text code fwi-webhook-secret-input"
                                    name="fwi_webhooks[<?php echo $idx; ?>][secret]"
                                    value="<?php echo esc_attr($wSecret); ?>"
                                    placeholder="Signing secret (optional — overrides the shared secret)"
                                    autocomplete="off"
                                    spellcheck="false"
                                    maxlength="<?php echo (int) $secretMaxLen; ?>"
                                    aria-label="Webhook <?php echo ($idx + 1); ?> signing secret"
                                >
                                <p class="description fwi-signing-status" aria-live="polite"><?php echo esc_html(self::signingStatusText($wSecret, $sharedSecret)); ?></p>
                            </div>
                        </div>
                        <?php endforeach; ?>

                        <button type="button" id="fwi-add-webhook" class="button" style="margin-top:12px;">
                            + Add Additional URL
                        </button>
                    </div>

                    <hr style="border:none;border-top:1px solid #f0f0f1;margin:20px 0;">

                    <table class="form-table" role="presentation">

                        <!-- Webhook Failure Mode -->
                        <tr>
                            <th scope="row">Webhook Failure Mode</th>
                            <td>
                                <?php $failureMode = $this->settingsManager->getFailureMode(); ?>
                                <fieldset>
                                    <legend class="screen-reader-text"><span>Webhook Failure Mode</span></legend>
                                    <label style="display:block;margin-bottom:8px;">
                                        <input
                                            type="radio"
                                            name="fwi_failure_mode"
                                            value="retry"
                                            <?php checked($failureMode, 'retry'); ?>
                                        >
                                        <strong>Retry in background</strong> — the visitor sees a successful submission; failed webhook deliveries are retried automatically up to 5 more times over about 24 hours (after 5 minutes, 30 minutes, 2 hours, 6 hours, and 16 hours).
                                    </label>
                                    <label style="display:block;">
                                        <input
                                            type="radio"
                                            name="fwi_failure_mode"
                                            value="show_error"
                                            <?php checked($failureMode, 'show_error'); ?>
                                        >
                                        <strong>Show error to visitor</strong> — the form displays an error message when a webhook delivery fails.
                                    </label>
                                    <p class="description" style="margin-top:8px;">
                                        Applies to Elementor form submissions only. Every attempt is recorded in the Delivery Log. Submissions blocked by the outside-US setting always show an error and are never retried.
                                    </p>
                                </fieldset>
                            </td>
                        </tr>

                        <!-- Shared Signing Secret -->
                        <tr>
                            <th scope="row">
                                <label for="fwi_signing_secret">Signing secret (HMAC) <span class="description">(optional)</span></label>
                            </th>
                            <td>
                                <input
                                    type="text"
                                    id="fwi_signing_secret"
                                    name="fwi_signing_secret"
                                    value="<?php echo esc_attr($sharedSecret); ?>"
                                    class="regular-text code"
                                    autocomplete="off"
                                    spellcheck="false"
                                    maxlength="<?php echo (int) $secretMaxLen; ?>"
                                >
                                <p class="description">
                                    When a secret applies, every webhook request — form submissions, <em>Test Webhook</em> requests, and background retries — includes an
                                    <code>X-FWI-Signature</code> header: <code>sha256=&lt;hex&gt;</code>, the HMAC-SHA256 of the exact JSON request body, keyed with the secret.
                                    A webhook's own signing secret (in its block above) takes precedence; this shared secret signs requests to every webhook without one.
                                    Leave both empty to send unsigned requests (the default).
                                </p>
                                <p class="description">
                                    While a request is signed, the generated header replaces any custom header named <code>X-FWI-Signature</code> (in any letter case).
                                    After a secret is changed or cleared and saved, pending background retries are re-signed with the new value — or sent unsigned — from their next attempt.
                                    Share secrets with endpoint operators over a secure channel.
                                </p>
                            </td>
                        </tr>

                        <!-- Global Headers -->
                        <tr>
                            <th scope="row">Global Headers</th>
                            <td>
                                <p class="description" style="margin-bottom:10px;">
                                    Custom HTTP headers sent with every webhook request. While signing applies, an <code>X-FWI-Signature</code> header here is replaced by the generated signature.
                                </p>
                                <div class="fwi-row-add">
                                    <input
                                        type="text"
                                        id="fwi-header-key"
                                        placeholder="Header Name"
                                        class="fwi-param-input"
                                        aria-label="Header name"
                                    >
                                    <input
                                        type="text"
                                        id="fwi-header-value"
                                        placeholder="Value"
                                        class="fwi-param-input"
                                        aria-label="Header value"
                                    >
                                    <button type="button" id="fwi-add-header" class="button">Add Header</button>
                                </div>
                                <ul id="fwi-webhook-headers-list" class="fwi-list">
                                    <?php $webhookHeaders = $this->settingsManager->getWebhookHeaders(); ?>
                                    <?php if (empty($webhookHeaders)): ?>
                                        <li id="fwi-no-webhook-headers" class="fwi-empty-msg">No custom headers added.</li>
                                    <?php else: ?>
                                        <?php foreach ($webhookHeaders as $i => $header): ?>
                                            <li class="fwi-list-item">
                                                <span class="fwi-item-label">
                                                    <code><?php echo esc_html($header['key']); ?></code>
                                                    &nbsp;=&nbsp;
                                                    <code><?php echo esc_html($header['value']); ?></code>
                                                </span>
                                                <input type="hidden" name="fwi_webhook_headers[<?php echo $i; ?>][key]"   value="<?php echo esc_attr($header['key']); ?>">
                                                <input type="hidden" name="fwi_webhook_headers[<?php echo $i; ?>][value]" value="<?php echo esc_attr($header['value']); ?>">
                                                <button type="button" class="button fwi-remove-btn" aria-label="Remove header <?php echo esc_attr($header['key']); ?>">Remove</button>
                                            </li>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </ul>
                            </td>
                        </tr>

                        <!-- Global URL Query Parameters -->
                        <tr>
                            <th scope="row">Global URL Query Parameters</th>
                            <td>
                                <p class="description" style="margin-bottom: 10px;">
                                    These key/value pairs are appended as a query string to the webhook URL on every request.
                                </p>
                                <label style="display:inline-flex;align-items:center;gap:6px;margin-bottom:10px;">
                                    <input
                                        type="checkbox"
                                        name="fwi_include_page_params"
                                        value="1"
                                        <?php checked($this->settingsManager->isIncludePageParams(), true); ?>
                                    >
                                    Include URL parameters from the page where the form was submitted
                                </label>
                                <p class="description" style="margin-bottom:10px;">
                                    When enabled, any URL parameters on the page (e.g. <code>?utm_source=google</code>) are automatically appended to the webhook URL for every form submission. Can also be set per-form below.
                                </p>
                                <div class="fwi-row-add">
                                    <input
                                        type="text"
                                        id="fwi-param-key"
                                        placeholder="Key"
                                        class="fwi-param-input"
                                        aria-label="Query parameter key"
                                    >
                                    <input
                                        type="text"
                                        id="fwi-param-value"
                                        placeholder="Value"
                                        class="fwi-param-input"
                                        aria-label="Query parameter value"
                                    >
                                    <button type="button" id="fwi-add-param" class="button">Add Parameter</button>
                                </div>

                                <ul id="fwi-query-params-list" class="fwi-list">
                                    <?php if (empty($queryParams)): ?>
                                        <li id="fwi-no-query-params" class="fwi-empty-msg">No query parameters added.</li>
                                    <?php else: ?>
                                        <?php foreach ($queryParams as $i => $param): ?>
                                            <li class="fwi-list-item">
                                                <span class="fwi-item-label">
                                                    <code><?php echo esc_html($param['key']); ?></code>
                                                    &nbsp;=&nbsp;
                                                    <code><?php echo esc_html($param['value']); ?></code>
                                                </span>
                                                <input type="hidden" name="fwi_query_params[<?php echo $i; ?>][key]"   value="<?php echo esc_attr($param['key']); ?>">
                                                <input type="hidden" name="fwi_query_params[<?php echo $i; ?>][value]" value="<?php echo esc_attr($param['value']); ?>">
                                                <button type="button" class="button fwi-remove-btn" aria-label="Remove parameter <?php echo esc_attr($param['key']); ?>">Remove</button>
                                            </li>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </ul>
                            </td>
                        </tr>

                        <!-- Client First Name -->
                        <tr>
                            <th scope="row">
                                <label for="fwi_client_first_name">Client First Name</label>
                            </th>
                            <td>
                                <input
                                    type="text"
                                    id="fwi_client_first_name"
                                    name="fwi_client_first_name"
                                    value="<?php echo esc_attr($this->settingsManager->getClientFirstName()); ?>"
                                    class="regular-text"
                                >
                            </td>
                        </tr>

                        <!-- Client Last Name -->
                        <tr>
                            <th scope="row">
                                <label for="fwi_client_last_name">Client Last Name</label>
                            </th>
                            <td>
                                <input
                                    type="text"
                                    id="fwi_client_last_name"
                                    name="fwi_client_last_name"
                                    value="<?php echo esc_attr($this->settingsManager->getClientLastName()); ?>"
                                    class="regular-text"
                                >
                            </td>
                        </tr>

                        <!-- Client ID -->
                        <tr>
                            <th scope="row">
                                <label for="fwi_client_id">Client ID <span class="description">(optional)</span></label>
                            </th>
                            <td>
                                <input
                                    type="text"
                                    id="fwi_client_id"
                                    name="fwi_client_id"
                                    value="<?php echo esc_attr($this->settingsManager->getClientId()); ?>"
                                    class="regular-text"
                                >
                                <p class="description">Sent as <code>website_info.client.id</code> in every webhook payload.</p>
                            </td>
                        </tr>

                        <!-- Website ID -->
                        <tr>
                            <th scope="row">
                                <label for="fwi_website_id">Website ID <span class="description">(optional)</span></label>
                            </th>
                            <td>
                                <input
                                    type="text"
                                    id="fwi_website_id"
                                    name="fwi_website_id"
                                    value="<?php echo esc_attr($this->settingsManager->getWebsiteId()); ?>"
                                    class="regular-text"
                                >
                                <p class="description">Sent as <code>website_info.id</code> in every webhook payload.</p>
                            </td>
                        </tr>

                        <!-- Block Outside US -->
                        <tr>
                            <th scope="row">
                                <label for="fwi_block_outside_us">Block Submissions Outside US</label>
                            </th>
                            <td>
                                <select id="fwi_block_outside_us" name="fwi_block_outside_us">
                                    <option value="1" <?php selected($this->settingsManager->isBlockOutsideUs(), true); ?>>Yes — block non-US submissions</option>
                                    <option value="0" <?php selected($this->settingsManager->isBlockOutsideUs(), false); ?>>No — allow all submissions</option>
                                </select>
                                <p class="description">When enabled, form submissions from outside the United States are rejected to reduce spam.</p>
                            </td>
                        </tr>

                        <!-- Log Retention -->
                        <tr>
                            <th scope="row">
                                <label for="fwi_log_retention_months">Log Retention</label>
                            </th>
                            <td>
                                <?php $retention = $this->settingsManager->getLogRetentionMonths(); ?>
                                <select id="fwi_log_retention_months" name="fwi_log_retention_months">
                                    <?php foreach ([1, 3, 6, 12, 24] as $months): ?>
                                        <option value="<?php echo $months; ?>" <?php selected($retention, $months); ?>>
                                            <?php echo $months === 1 ? '1 month' : "{$months} months"; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description">Log entries older than this are purged automatically each day.</p>
                            </td>
                        </tr>

                    </table>
                </div>

                <!-- ── Excluded Forms ──────────────────────────────────────── -->
                <div class="fwi-card">
                    <h2 class="fwi-card-title">Excluded Forms</h2>
                    <p class="description">Select Elementor forms that should <strong>not</strong> trigger the webhook.</p>

                    <div class="fwi-row-add">
                        <select id="fwi-form-select" aria-label="Select a form to exclude">
                            <option value="">— Select a form —</option>
                            <?php foreach ($allForms as $formName): ?>
                                <option value="<?php echo esc_attr($formName); ?>">
                                    <?php echo esc_html($formName); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" id="fwi-add-excluded-form" class="button">Add to Excluded List</button>
                    </div>

                    <ul id="fwi-excluded-forms-list" class="fwi-list">
                        <?php if (empty($excludedForms)): ?>
                            <li id="fwi-no-excluded-forms" class="fwi-empty-msg">
                                All Elementor forms are currently enabled to use the webhook.
                            </li>
                        <?php else: ?>
                            <?php foreach ($excludedForms as $formName): ?>
                                <li class="fwi-list-item">
                                    <span class="fwi-item-label"><?php echo esc_html($formName); ?></span>
                                    <input type="hidden" name="fwi_excluded_forms[]" value="<?php echo esc_attr($formName); ?>">
                                    <button type="button" class="button fwi-remove-btn" aria-label="Remove <?php echo esc_attr($formName); ?>">Remove</button>
                                </li>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </ul>
                </div>

                <!-- ── Specific Form URL Query And Headers ────────────────── -->
                <div class="fwi-card">
                    <h2 class="fwi-card-title">Specific Form URL Query And Headers</h2>
                    <p class="description">
                        Configure additional URL query parameters and request headers for individual forms.
                        These are merged on top of the global webhook settings for that form's submission only.
                    </p>

                    <?php if (empty($activeForms)): ?>
                        <p class="fwi-empty-msg" style="margin-top:10px;">
                            No active Elementor forms found. Forms appear here once they exist in Elementor and are not excluded above.
                        </p>
                    <?php else: ?>
                        <div class="fwi-form-overrides-list">
                        <?php foreach ($activeForms as $formName): ?>
                            <?php
                            $override              = $formOverrides[$formName] ?? [];
                            $formQP                = is_array($override['query_params'] ?? null) ? $override['query_params'] : [];
                            $formHeaders           = is_array($override['headers']      ?? null) ? $override['headers']      : [];
                            $formIncludePageParams = (bool) ($override['include_page_params'] ?? false);
                            $formId                = (string) ($override['form_id'] ?? '');
                            ?>
                            <div class="fwi-form-override">
                                <input type="hidden" name="fwi_rendered_form_overrides[]" value="<?php echo esc_attr($formName); ?>">
                                <h3 class="fwi-form-override-title"><?php echo esc_html($formName); ?></h3>

                                <table class="form-table" role="presentation">

                                    <!-- Per-form Include Page URL Parameters -->
                                    <tr>
                                        <th scope="row">Include Page URL Parameters</th>
                                        <td>
                                            <label style="display:inline-flex;align-items:center;gap:6px;">
                                                <input
                                                    type="checkbox"
                                                    name="fwi_form_overrides[<?php echo esc_attr($formName); ?>][include_page_params]"
                                                    value="1"
                                                    <?php checked($formIncludePageParams, true); ?>
                                                >
                                                Append URL parameters from the page where this form was submitted
                                            </label>
                                            <p class="description">Enables page URL parameter passthrough for this form regardless of the global setting.</p>
                                        </td>
                                    </tr>

                                    <!-- Per-form Form ID -->
                                    <tr>
                                        <th scope="row">
                                            <label for="fwi_form_id_<?php echo esc_attr($formName); ?>">Form ID <span class="description">(optional)</span></label>
                                        </th>
                                        <td>
                                            <input
                                                type="text"
                                                id="fwi_form_id_<?php echo esc_attr($formName); ?>"
                                                name="fwi_form_overrides[<?php echo esc_attr($formName); ?>][form_id]"
                                                value="<?php echo esc_attr($formId); ?>"
                                                class="regular-text"
                                            >
                                            <p class="description">Sent as <code>form_id</code> alongside <code>form_name</code> in the webhook payload for this form only.</p>
                                        </td>
                                    </tr>

                                    <!-- Per-form URL Query Parameters -->
                                    <tr>
                                        <th scope="row">URL Query Parameters</th>
                                        <td>
                                            <p class="description" style="margin-bottom:10px;">
                                                Additional query parameters appended to the webhook URL for this form only.
                                            </p>
                                            <div class="fwi-form-override-builder"
                                                 data-fwi-builder
                                                 data-form-name="<?php echo esc_attr($formName); ?>"
                                                 data-type="query_params">
                                                <div class="fwi-row-add">
                                                    <input type="text" placeholder="Key"   class="fwi-param-input fwi-builder-key"   aria-label="Query parameter key">
                                                    <input type="text" placeholder="Value" class="fwi-param-input fwi-builder-value" aria-label="Query parameter value">
                                                    <button type="button" class="button fwi-builder-add-btn">Add Parameter</button>
                                                </div>
                                                <ul class="fwi-list fwi-builder-list">
                                                    <?php if (empty($formQP)): ?>
                                                        <li class="fwi-builder-empty-msg fwi-empty-msg">No query parameters added.</li>
                                                    <?php else: ?>
                                                        <?php foreach ($formQP as $i => $param): ?>
                                                            <li class="fwi-list-item">
                                                                <span class="fwi-item-label">
                                                                    <code><?php echo esc_html($param['key']); ?></code>
                                                                    &nbsp;=&nbsp;
                                                                    <code><?php echo esc_html($param['value']); ?></code>
                                                                </span>
                                                                <input type="hidden" name="fwi_form_overrides[<?php echo esc_attr($formName); ?>][query_params][<?php echo $i; ?>][key]"   value="<?php echo esc_attr($param['key']); ?>">
                                                                <input type="hidden" name="fwi_form_overrides[<?php echo esc_attr($formName); ?>][query_params][<?php echo $i; ?>][value]" value="<?php echo esc_attr($param['value']); ?>">
                                                                <button type="button" class="button fwi-remove-btn" aria-label="Remove parameter <?php echo esc_attr($param['key']); ?>">Remove</button>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    <?php endif; ?>
                                                </ul>
                                            </div>
                                        </td>
                                    </tr>

                                    <!-- Per-form Request Headers -->
                                    <tr>
                                        <th scope="row">Request Headers</th>
                                        <td>
                                            <p class="description" style="margin-bottom:10px;">
                                                Additional HTTP headers sent with the webhook request for this form only.
                                            </p>
                                            <div class="fwi-form-override-builder"
                                                 data-fwi-builder
                                                 data-form-name="<?php echo esc_attr($formName); ?>"
                                                 data-type="headers">
                                                <div class="fwi-row-add">
                                                    <input type="text" placeholder="Header Name" class="fwi-param-input fwi-builder-key"   aria-label="Header name">
                                                    <input type="text" placeholder="Value"        class="fwi-param-input fwi-builder-value" aria-label="Header value">
                                                    <button type="button" class="button fwi-builder-add-btn">Add Header</button>
                                                </div>
                                                <ul class="fwi-list fwi-builder-list">
                                                    <?php if (empty($formHeaders)): ?>
                                                        <li class="fwi-builder-empty-msg fwi-empty-msg">No custom headers added.</li>
                                                    <?php else: ?>
                                                        <?php foreach ($formHeaders as $i => $header): ?>
                                                            <li class="fwi-list-item">
                                                                <span class="fwi-item-label">
                                                                    <code><?php echo esc_html($header['key']); ?></code>
                                                                    &nbsp;=&nbsp;
                                                                    <code><?php echo esc_html($header['value']); ?></code>
                                                                </span>
                                                                <input type="hidden" name="fwi_form_overrides[<?php echo esc_attr($formName); ?>][headers][<?php echo $i; ?>][key]"   value="<?php echo esc_attr($header['key']); ?>">
                                                                <input type="hidden" name="fwi_form_overrides[<?php echo esc_attr($formName); ?>][headers][<?php echo $i; ?>][value]" value="<?php echo esc_attr($header['value']); ?>">
                                                                <button type="button" class="button fwi-remove-btn" aria-label="Remove header <?php echo esc_attr($header['key']); ?>">Remove</button>
                                                            </li>
                                                        <?php endforeach; ?>
                                                    <?php endif; ?>
                                                </ul>
                                            </div>
                                        </td>
                                    </tr>

                                </table>
                            </div>
                        <?php endforeach; ?>
                        </div><!-- /.fwi-form-overrides-list -->
                    <?php endif; ?>
                </div>

                <?php submit_button('Save Settings'); ?>

            </form>
        </div>
        <?php
    }

    /**
     * Describes which secret signs requests to a webhook, for the status line
     * under its signing-secret field. Mirrors the precedence used at send
     * time and the live text admin.js shows as the fields are edited. Never
     * includes the secret itself.
     *
     * @param string $endpointSecret The webhook's own saved secret, or ''.
     * @param string $sharedSecret   The saved shared secret, or ''.
     *
     * @return string
     */
    private static function signingStatusText(string $endpointSecret, string $sharedSecret): string
    {
        return match (SettingsManager::resolveSigningSecret($endpointSecret, $sharedSecret)['source']) {
            SettingsManager::SIGNING_SOURCE_ENDPOINT => 'Requests to this webhook are signed with its own secret.',
            SettingsManager::SIGNING_SOURCE_SHARED   => 'Requests to this webhook are signed with the shared signing secret.',
            default                                  => 'Requests to this webhook are unsigned (no signing secret is set).',
        };
    }
}
