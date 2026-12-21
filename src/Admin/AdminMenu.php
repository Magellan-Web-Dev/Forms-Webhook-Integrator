<?php
declare(strict_types=1);

namespace FormsWebhookIntegrator\Admin;

if (!defined('ABSPATH')) exit;

use FormsWebhookIntegrator\Admin\Pages\AboutPage;
use FormsWebhookIntegrator\Admin\Pages\AnalyticsPage;
use FormsWebhookIntegrator\Admin\Pages\SettingsPage;
use FormsWebhookIntegrator\Settings\SettingsManager;
use FormsWebhookIntegrator\Webhook\WebhookTester;

/**
 * Registers the plugin's WordPress admin menu and wires up related hooks.
 *
 * Responsible for three concerns:
 *  - Adding the top-level menu page and its sub-pages via add_menu_page /
 *    add_submenu_page.
 *  - Delegating early (pre-output) form-submission handling to the individual
 *    page classes so that wp_safe_redirect() can be called cleanly.
 *  - Enqueueing the shared admin stylesheet and JavaScript only on plugin pages.
 */
final class AdminMenu
{
    /**
     * The settings page renderer and form processor.
     *
     * @var SettingsPage
     */
    private readonly SettingsPage $settingsPage;

    /**
     * The Delivery Log page renderer and log-clear processor (class name kept
     * from when the page was titled "Analytics").
     *
     * @var AnalyticsPage
     */
    private readonly AnalyticsPage $analyticsPage;

    /**
     * The about / documentation page renderer.
     *
     * @var AboutPage
     */
    private readonly AboutPage $aboutPage;

    /**
     * Runs connectivity tests against the configured webhook endpoint.
     *
     * @var WebhookTester
     */
    private readonly WebhookTester $webhookTester;

    /**
     * Constructs the menu and instantiates the two admin page objects.
     *
     * @param SettingsManager $settingsManager Shared settings store injected into
     *                                         the settings page.
     */
    public function __construct(
        private readonly SettingsManager $settingsManager
    ) {
        $this->settingsPage  = new SettingsPage($settingsManager);
        $this->analyticsPage = new AnalyticsPage($settingsManager);
        $this->webhookTester = new WebhookTester($settingsManager);
        $this->aboutPage     = new AboutPage();
    }

    /**
     * Attaches all WordPress action hooks needed by this class.
     *
     * Should be called once from {@see Plugin::init()}.
     *
     * @return void
     */
    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenuPages']);
        add_action('admin_init', [$this, 'handleFormSubmissions']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('wp_ajax_fwi_test_webhook',         [$this, 'handleTestWebhookAjax']);
        add_action('wp_ajax_fwi_delete_log',           [$this, 'handleDeleteLogAjax']);
        add_action('wp_ajax_fwi_get_logs',             [$this, 'handleGetLogsAjax']);
        add_action('wp_ajax_fwi_toggle_analytics_api', [$this, 'handleApiToggleAjax']);
        add_action('wp_ajax_fwi_regen_analytics_api_key', [$this, 'handleApiRegenKeyAjax']);
    }

    /**
     * Registers the top-level menu entry and its two sub-pages with WordPress.
     *
     * Hooked onto admin_menu.
     *
     * @return void
     */
    public function addMenuPages(): void
    {
        add_menu_page(
            page_title: 'Forms Webhook Integrator',
            menu_title: 'Webhook Integrator',
            capability: 'manage_options',
            menu_slug:  'FWI-settings',
            callback:   [$this->settingsPage, 'render'],
            icon_url:   'dashicons-rest-api',
            position:   80
        );

        add_submenu_page(
            parent_slug: 'FWI-settings',
            page_title:  'Settings',
            menu_title:  'Settings',
            capability:  'manage_options',
            menu_slug:   'FWI-settings',
            callback:    [$this->settingsPage, 'render']
        );

        // Shown as "Delivery Log" since 3.1.0. The FWI-analytics slug is kept
        // so existing bookmarks and links to admin.php?page=FWI-analytics work.
        add_submenu_page(
            parent_slug: 'FWI-settings',
            page_title:  'Delivery Log',
            menu_title:  'Delivery Log',
            capability:  'manage_options',
            menu_slug:   'FWI-analytics',
            callback:    [$this->analyticsPage, 'render']
        );

        add_submenu_page(
            parent_slug: 'FWI-settings',
            page_title:  'About',
            menu_title:  'About',
            capability:  'manage_options',
            menu_slug:   'FWI-about',
            callback:    [$this->aboutPage, 'render']
        );
    }

    /**
     * Delegates early request handling to each page class before any output is sent.
     *
     * Runs on the admin_init hook, which fires early enough to allow both
     * wp_safe_redirect() and raw header() calls to succeed. Each page class
     * guards itself and exits early when its own nonce/action is not present.
     *
     * @return void
     */
    public function handleFormSubmissions(): void
    {
        $this->settingsPage->processSave();
        $this->analyticsPage->processClearLogs();
        $this->analyticsPage->processExport();
    }

    /**
     * AJAX handler for the "Test Webhook" button on the settings page.
     *
     * Accepts the webhook URL from the POST body (so it can test an unsaved
     * value currently typed in the form field), performs a test POST, persists
     * the result, and returns a JSON response.
     *
     * The button also posts the signing secrets currently typed on the page —
     * that block's own secret (endpoint_secret) and the shared secret
     * (shared_secret) — read from the same block as the URL, so dynamically
     * added or re-indexed blocks are tested with their own values. They are
     * sanitised exactly as Save would sanitise them, used only to sign the
     * test request, and never stored or echoed back: the response carries
     * only the outcome message and which source signed it. When a field is
     * absent from the request, the saved value is used instead.
     *
     * @return never
     */
    public function handleTestWebhookAjax(): never
    {
        if (
            !isset($_POST['nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'fwi_test_webhook') ||
            !current_user_can('manage_options')
        ) {
            wp_send_json_error(['message' => 'Unauthorized or invalid nonce.']);
        }

        $url          = esc_url_raw(wp_unslash($_POST['url'] ?? ''));
        $webhookIndex = max(0, (int) ($_POST['webhook_index'] ?? 0));

        $endpointSecret = isset($_POST['endpoint_secret'])
            ? SettingsManager::sanitizeSigningSecret(wp_unslash($_POST['endpoint_secret']))
            : null;
        $sharedSecret   = isset($_POST['shared_secret'])
            ? SettingsManager::sanitizeSigningSecret(wp_unslash($_POST['shared_secret']))
            : null;

        $result = $this->webhookTester->test(!empty($url) ? $url : null, $webhookIndex, $endpointSecret, $sharedSecret);

        $data = ['message' => $result['message'], 'signing' => $result['signing']];

        if ($result['success']) {
            wp_send_json_success($data);
        } else {
            wp_send_json_error($data);
        }
    }

    /**
     * AJAX handler for paginated log fetching on the Delivery Log page.
     *
     * Delegates to AnalyticsPage::handleGetLogsAjax() which owns the query and
     * rendering logic.
     *
     * @return never
     */
    public function handleGetLogsAjax(): never
    {
        $this->analyticsPage->handleGetLogsAjax();
    }

    /**
     * AJAX handler that toggles the Delivery Log API active state.
     *
     * @return never
     */
    public function handleApiToggleAjax(): never
    {
        $this->analyticsPage->handleApiToggleAjax();
    }

    /**
     * AJAX handler that regenerates the Delivery Log API key.
     *
     * @return never
     */
    public function handleApiRegenKeyAjax(): never
    {
        $this->analyticsPage->handleApiRegenKeyAjax();
    }

    /**
     * AJAX handler for the per-entry delete button on the Delivery Log page.
     *
     * Verifies the nonce and capability, then delegates to WebhookLogger::deleteLog().
     *
     * @return never
     */
    public function handleDeleteLogAjax(): never
    {
        if (
            !isset($_POST['nonce']) ||
            !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'fwi_delete_log') ||
            !current_user_can('manage_options')
        ) {
            wp_send_json_error(['message' => 'Unauthorized or invalid nonce.']);
        }

        $id = isset($_POST['log_id']) ? (int) $_POST['log_id'] : 0;

        if ($id <= 0) {
            wp_send_json_error(['message' => 'Invalid log ID.']);
        }

        (new \FormsWebhookIntegrator\Webhook\WebhookLogger())->deleteLog($id);

        wp_send_json_success();
    }

    /**
     * Enqueues the plugin's admin stylesheet and script on plugin pages only.
     *
     * Uses a substring check on the hook suffix so assets are not loaded on
     * unrelated admin screens.
     *
     * @param string $hookSuffix The hook suffix for the current admin screen,
     *                           as provided by WordPress to admin_enqueue_scripts.
     *
     * @return void
     */
    public function enqueueAssets(string $hookSuffix): void
    {
        if (!str_contains($hookSuffix, 'FWI')) {
            return;
        }

        wp_enqueue_style(
            handle: 'FWI-admin',
            src:    FWI_PLUGIN_URL . 'assets/css/admin.css',
            deps:   [],
            ver:    FWI_VERSION
        );

        // Positional arguments are used deliberately for the final parameter:
        // it was renamed from $in_footer to $args in WordPress 6.3, so a named
        // argument (args: / in_footer:) would fatal on either side of that
        // boundary. Passing `true` positionally loads the script in the footer
        // and is compatible with every supported WordPress version.
        wp_enqueue_script(
            'FWI-admin',
            FWI_PLUGIN_URL . 'assets/js/admin.js',
            [],
            FWI_VERSION,
            true
        );

        wp_localize_script('FWI-admin', 'FWI', [
            'ajaxUrl'      => admin_url('admin-ajax.php'),
            'testNonce'    => wp_create_nonce('fwi_test_webhook'),
            'deleteNonce'  => wp_create_nonce('fwi_delete_log'),
            'logsNonce'    => wp_create_nonce('fwi_get_logs'),
            'apiToggleNonce' => wp_create_nonce('fwi_toggle_analytics_api'),
            'apiRegenNonce'  => wp_create_nonce('fwi_regen_analytics_api_key'),
            'signingSecretMaxLength' => SettingsManager::SIGNING_SECRET_MAX_LENGTH,
        ]);
    }
}
