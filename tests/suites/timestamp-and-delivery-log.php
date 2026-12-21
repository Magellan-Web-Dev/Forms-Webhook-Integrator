<?php
/**
 * Suite: the payload timestamp (legacy date/time plus ISO 8601 datetime), the
 * Analytics → Delivery Log rename, and continued operation of the existing
 * public and admin identifiers (page slug, REST route, AJAX actions, nonces,
 * option keys, API authentication and response structure, version metadata).
 */

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use FormsWebhookIntegrator\Admin\AdminMenu;
use FormsWebhookIntegrator\Admin\Pages\AboutPage;
use FormsWebhookIntegrator\Admin\Pages\AnalyticsPage;
use FormsWebhookIntegrator\Api\AnalyticsApiHandler;
use FormsWebhookIntegrator\Database\DatabaseManager;
use FormsWebhookIntegrator\Settings\SettingsManager;
use FormsWebhookIntegrator\Webhook\RetryManager;
use FormsWebhookIntegrator\Webhook\WebhookLogger;
use FormsWebhookIntegrator\Webhook\WebhookResponse;

const FWI_TS_FORM = ['form_name' => 'API Form', 'form_id' => 'api-1'];

/**
 * Renders an admin page callback and returns its HTML.
 */
function fwi_render(callable $render): string
{
    ob_start();
    $render();

    return (string) ob_get_clean();
}

// ─── Timestamp ───────────────────────────────────────────────────────────────

fwi_test('timestamp: date and time keep their formats; datetime is the same UTC instant in ISO 8601', function (): void {
    fwi_configure();

    $before = time();
    fwi_submit_form(FWI_TS_FORM, ['email' => 'a@b.test']);
    $after = time();

    $timestamp = fwi_post_payload()['timestamp'];

    fwi_assert_same(['date', 'time', 'datetime'], array_keys($timestamp), 'legacy keys first, datetime added after them');
    fwi_assert(preg_match('/^\d{4}-\d{2}-\d{2}$/', $timestamp['date']) === 1, 'date is Y-m-d');
    fwi_assert(preg_match('/^\d{2}:\d{2}:\d{2}$/', $timestamp['time']) === 1, 'time is H:i:s');
    fwi_assert(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $timestamp['datetime']) === 1, 'datetime is ISO 8601 with a Z suffix');
    fwi_assert_same($timestamp['date'] . 'T' . $timestamp['time'] . 'Z', $timestamp['datetime'], 'all three come from one instant');

    $instant = (new DateTimeImmutable($timestamp['datetime']))->getTimestamp();
    fwi_assert($instant >= $before && $instant <= $after, 'datetime is the submission time in UTC');
    fwi_assert_same(gmdate('Y-m-d', $instant), $timestamp['date'], 'date is UTC');
    fwi_assert_same(gmdate('H:i:s', $instant), $timestamp['time'], 'time is UTC');
});

fwi_test('timestamp: every endpoint, the log, and a queued retry carry the same timestamp; no other keys change', function (): void {
    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE => 'retry',
        SettingsManager::OPTION_WEBHOOKS     => [
            ['url' => 'https://hooks.test/a', 'label' => 'A'],
            ['url' => 'https://hooks.test/b', 'label' => 'B'],
        ],
    ]);
    fwi_queue_post(200);
    fwi_queue_post(500, 'down');

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], ['email' => ['title' => 'Email', 'value' => 'a@b.test']]),
        new FWI_Fake_Ajax_Handler()
    );

    $first = fwi_post_payload(0);
    fwi_assert_same(
        ['website_info', 'form_name', 'form_id', 'custom_parameters', 'submission_data', 'fields', 'client_location_data', 'timestamp'],
        array_keys($first),
        'top-level keys unchanged'
    );
    fwi_assert_same($first['timestamp'], fwi_post_payload(1)['timestamp'], 'both endpoints receive the same instant');

    $logged = json_decode((string) fwi_log_rows()[0]['request_data'], true);
    fwi_assert_same($first['timestamp'], $logged['timestamp'], 'the log records the datetime too');

    $retryId = array_values(array_filter(fwi_cron_events(), fn($e) => $e['hook'] === RetryManager::HOOK))[0]['args'][0];
    (new RetryManager())->processRetry($retryId);

    fwi_assert_same(fwi_post_calls()[1]['args']['body'], fwi_post_calls()[2]['args']['body'], 'retry body (and its timestamp) unchanged');
});

fwi_test('timestamp: bodies queued before 3.1.0 are replayed without a datetime being added', function (): void {
    fwi_configure();

    $legacyBody = (string) json_encode([
        'form_name'       => 'Old Form',
        'submission_data' => ['email' => 'old@b.test'],
        'timestamp'       => ['date' => '2026-12-01', 'time' => '10:00:00'],
    ]);

    add_option(RetryManager::OPTION_PREFIX . 'legacy-row', [
        'url'        => 'https://hooks.test/primary',
        'headers'    => ['Content-Type' => 'application/json'],
        'body'       => $legacyBody,
        'label'      => 'Primary',
        'attempts'   => 1,
        'created_at' => time(),
    ]);

    (new RetryManager())->processRetry('legacy-row');

    fwi_assert_same($legacyBody, fwi_post_calls()[0]['args']['body'], 'queued body not rewritten');
    fwi_assert_same(['date' => '2026-12-01', 'time' => '10:00:00'], json_decode((string) fwi_log_rows()[0]['request_data'], true)['timestamp'], 'log keeps the original timestamp');
});

// ─── Delivery Log rename ─────────────────────────────────────────────────────

fwi_test('delivery log: the menu shows "Delivery Log" under the unchanged FWI-analytics slug', function (): void {
    (new AdminMenu(new SettingsManager()))->addMenuPages();

    $bySlug = [];
    foreach ($GLOBALS['FWI_T']['menu'] as $entry) {
        $bySlug[$entry['menu_slug']][] = $entry;
    }

    $log = $bySlug['FWI-analytics'][0] ?? null;
    fwi_assert(is_array($log), 'FWI-analytics page still registered');
    fwi_assert_same('FWI-settings', $log['parent_slug'], 'same parent menu');
    fwi_assert_same('Delivery Log', $log['menu_title'], 'menu label');
    fwi_assert_same('Delivery Log', $log['page_title'], 'page / browser title');
    fwi_assert_same('manage_options', $log['capability'], 'capability unchanged');
    fwi_assert_same(['FWI-settings', 'FWI-analytics', 'FWI-about'], array_keys($bySlug), 'no slug added, removed, or renamed');
    fwi_assert_same([], array_filter($GLOBALS['FWI_T']['menu'], fn($e) => str_contains($e['menu_title'] . $e['page_title'], 'Analytics')), 'no "Analytics" menu title remains');
});

fwi_test('delivery log: heading and API card are renamed; links, export URLs, nonces, and element IDs are unchanged', function (): void {
    fwi_configure([SettingsManager::OPTION_ANALYTICS_API_ACTIVE => true, SettingsManager::OPTION_ANALYTICS_API_KEY => 'key-123']);
    $GLOBALS['FWI_T']['db_var'] = 3;

    $html = fwi_render(fn() => (new AnalyticsPage(new SettingsManager()))->render());

    fwi_assert(str_contains($html, '<h1>Webhook Delivery Log</h1>'), 'page heading');
    fwi_assert(str_contains($html, '<h2 class="fwi-card-title">Delivery Log API</h2>'), 'API card title');
    fwi_assert(!str_contains($html, 'Webhook Analytics') && !str_contains($html, 'Analytics API'), 'old visible titles gone');
    fwi_assert(str_contains($html, 'https://example.test/wp-json/fwi/v1/analytics'), 'REST endpoint shown unchanged');
    fwi_assert(str_contains($html, 'page=FWI-analytics&amp;fwi_export=csv&amp;_wpnonce=nonce-fwi_export_csv'), 'CSV export link unchanged');
    fwi_assert(str_contains($html, 'page=FWI-analytics&amp;fwi_export=json&amp;_wpnonce=nonce-fwi_export_json'), 'JSON export link unchanged');
    fwi_assert(str_contains($html, 'name="fwi_clear_nonce" value="nonce-fwi_clear_logs"'), 'clear-logs nonce unchanged');
    fwi_assert(str_contains($html, 'id="fwi-analytics-api-toggle"') && str_contains($html, 'id="fwi-api-key-value"'), 'element IDs used by admin.js unchanged');
    fwi_assert(str_contains($html, 'key-123'), 'API key still shown to the admin');
});

fwi_test('delivery log: AJAX actions and nonce identifiers are unchanged', function (): void {
    $menu = new AdminMenu(new SettingsManager());
    $menu->register();

    foreach (['fwi_test_webhook', 'fwi_delete_log', 'fwi_get_logs', 'fwi_toggle_analytics_api', 'fwi_regen_analytics_api_key'] as $action) {
        fwi_assert_same(1, fwi_hook_count('wp_ajax_' . $action), 'wp_ajax_' . $action . ' registered once');
    }

    $menu->enqueueAssets('webhook-integrator_page_FWI-analytics');

    $localized = array_values(array_filter($GLOBALS['FWI_T']['scripts'], fn($s) => $s['type'] === 'localize'))[0];
    fwi_assert_same('FWI', $localized['object'], 'script object name unchanged');
    fwi_assert_same('nonce-fwi_test_webhook', $localized['data']['testNonce'], 'test nonce action');
    fwi_assert_same('nonce-fwi_delete_log', $localized['data']['deleteNonce'], 'delete nonce action');
    fwi_assert_same('nonce-fwi_get_logs', $localized['data']['logsNonce'], 'logs nonce action');
    fwi_assert_same('nonce-fwi_toggle_analytics_api', $localized['data']['apiToggleNonce'], 'API toggle nonce action');
    fwi_assert_same('nonce-fwi_regen_analytics_api_key', $localized['data']['apiRegenNonce'], 'API regenerate nonce action');
    fwi_assert(!array_key_exists('signingSecret', $localized['data']), 'no secret localized into the page script');
    fwi_assert_same(FWI_VERSION, array_values(array_filter($GLOBALS['FWI_T']['scripts'], fn($s) => $s['type'] === 'script'))[0]['ver'], 'assets versioned with FWI_VERSION (cache busting on upgrade)');
});

fwi_test('delivery log API: route, authentication, errors, and response structure are unchanged', function (): void {
    $api = new AnalyticsApiHandler(new SettingsManager(), new WebhookLogger());
    $api->registerRoutes();

    $route = $GLOBALS['FWI_T']['rest_routes'][0];
    fwi_assert_same(['fwi/v1', '/analytics', 'GET'], [$route['namespace'], $route['route'], $route['args']['methods']], 'GET /wp-json/fwi/v1/analytics');

    fwi_configure([SettingsManager::OPTION_ANALYTICS_API_ACTIVE => false, SettingsManager::OPTION_ANALYTICS_API_KEY => 'key-123']);
    $disabled = $api->handleRequest(new WP_REST_Request(['authorization' => 'key-123']));
    fwi_assert_same(['api_disabled', 'The analytics API is not enabled.', ['status' => 403]], [$disabled->get_error_code(), $disabled->get_error_message(), $disabled->get_error_data()], 'disabled error unchanged');

    update_option(SettingsManager::OPTION_ANALYTICS_API_ACTIVE, true);
    $denied = $api->handleRequest(new WP_REST_Request(['authorization' => 'wrong']));
    fwi_assert_same(['unauthorized', ['status' => 401]], [$denied->get_error_code(), $denied->get_error_data()], 'bad key rejected as before');

    $GLOBALS['FWI_T']['db_var']     = 1;
    $GLOBALS['FWI_T']['db_results'] = [[
        'id'            => '7',
        'created_at'    => '2026-12-21 14:32:00',
        'success'       => '1',
        'webhook_label' => 'CRM',
        'request_url'   => 'https://hooks.test/a',
        'request_data'  => json_encode(['form_name' => 'Contact', 'timestamp' => ['date' => '2026-12-21', 'time' => '14:32:00', 'datetime' => '2026-12-21T14:32:00Z']]),
        'response_data' => '{"ok":true}',
        'response_code' => '200',
    ]];

    $response = $api->handleRequest(new WP_REST_Request(['authorization' => 'key-123'], ['page' => 1, 'per_page' => 25]));

    fwi_assert($response instanceof WP_REST_Response, 'authorised request answered');
    fwi_assert_same(
        ['id', 'created_at', 'success', 'form_name', 'request_url', 'response_code', 'request_data', 'response_data'],
        array_keys($response->get_data()[0]),
        'entry structure unchanged'
    );
    fwi_assert_same('2026-12-21T14:32:00Z', $response->get_data()[0]['request_data']['timestamp']['datetime'], 'logged datetime passes through');
    fwi_assert_same(['X-WP-Total' => '1', 'X-WP-TotalPages' => '1', 'X-FWI-Page' => '1'], $response->headers, 'pagination headers unchanged');
});

fwi_test('compatibility: option keys, hooks, table, and public signatures are unchanged', function (): void {
    fwi_assert_same(
        [
            'FWI_active', 'FWI_webhook_url', 'FWI_webhooks', 'FWI_webhook_headers', 'FWI_query_params',
            'FWI_failure_mode', 'FWI_form_overrides', 'FWI_webhook_test_results', 'FWI_log_retention_months',
            'FWI_analytics_api_active', 'FWI_analytics_api_key',
        ],
        [
            SettingsManager::OPTION_ACTIVE, SettingsManager::OPTION_WEBHOOK_URL, SettingsManager::OPTION_WEBHOOKS,
            SettingsManager::OPTION_WEBHOOK_HEADERS, SettingsManager::OPTION_QUERY_PARAMS, SettingsManager::OPTION_FAILURE_MODE,
            SettingsManager::OPTION_FORM_OVERRIDES, SettingsManager::OPTION_WEBHOOK_TEST_RESULTS,
            SettingsManager::OPTION_LOG_RETENTION_MONTHS, SettingsManager::OPTION_ANALYTICS_API_ACTIVE,
            SettingsManager::OPTION_ANALYTICS_API_KEY,
        ],
        'option keys'
    );
    fwi_assert_same('FWI_signing_secret', SettingsManager::OPTION_SIGNING_SECRET, 'new option uses the existing FWI_ prefix');
    fwi_assert_same(['fwi_webhook_retry', 'FWI_retry_'], [RetryManager::HOOK, RetryManager::OPTION_PREFIX], 'retry hook and row prefix');
    fwi_assert_same('wp_FWI_webhook_logs', DatabaseManager::getTableName(), 'log table');

    fwi_assert_same(
        ['ok', 'status', 'msg', 'data', 'failedDeliveries'],
        array_map(fn(ReflectionParameter $p) => $p->getName(), (new ReflectionMethod(WebhookResponse::class, '__construct'))->getParameters()),
        'WebhookResponse properties unchanged'
    );
    fwi_assert_same(0, (new ReflectionMethod(RetryManager::class, '__construct'))->getNumberOfRequiredParameters(), 'new RetryManager() still works');
    fwi_assert_same(0, (new ReflectionMethod(\FormsWebhookIntegrator\Webhook\WebhookTester::class, 'test'))->getNumberOfRequiredParameters(), 'WebhookTester::test() callable as before');
});

fwi_test('about page: documents the timestamp, signing header, retry behaviour, and Delivery Log', function (): void {
    $html = fwi_render(fn() => (new AboutPage())->render());

    fwi_assert(str_contains($html, '"datetime": "2026-12-21T14:32:00Z"'), 'payload example shows timestamp.datetime');
    fwi_assert(str_contains($html, 'X-FWI-Signature') && str_contains($html, 'sha256=&lt;hex&gt;'), 'signature header and format');
    fwi_assert(str_contains($html, 'hash_hmac'), 'receiver verification example');
    fwi_assert(str_contains($html, 'Webhook Integrator → Delivery Log'), 'Delivery Log navigation');
    fwi_assert(str_contains($html, 'Delivery Log API'), 'API card name');
    fwi_assert(str_contains($html, '/wp-json/fwi/v1/analytics'), 'unchanged route documented');
    fwi_assert(!str_contains($html, 'Webhook Integrator → Analytics'), 'no stale navigation');
});

fwi_test('version: plugin header and FWI_VERSION both declare 3.1.0', function (): void {
    $header = (string) file_get_contents(dirname(__DIR__, 2) . '/forms-webhook-integrator.php');

    fwi_assert(preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $header, $m) === 1, 'Version header present');
    fwi_assert_same('3.1.0', $m[1], 'plugin header version');
    fwi_assert_same('3.1.0', FWI_VERSION, 'FWI_VERSION');
});

exit(fwi_run_tests('Suite: timestamp, Delivery Log rename, and compatibility'));
