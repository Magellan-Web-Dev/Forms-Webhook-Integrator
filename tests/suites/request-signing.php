<?php
/**
 * Suite: optional HMAC request signing (X-FWI-Signature) — unsigned defaults,
 * signature correctness over the exact transmitted bytes, shared and
 * per-endpoint secret selection, custom-header conflicts, signed test requests
 * (including the Test Webhook AJAX handler and unsaved values), settings
 * storage and rendering, and retry re-signing, rotation, and compatibility.
 */

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use FormsWebhookIntegrator\Admin\AdminMenu;
use FormsWebhookIntegrator\Admin\Pages\SettingsPage;
use FormsWebhookIntegrator\Settings\SettingsManager;
use FormsWebhookIntegrator\Webhook\RequestSigner;
use FormsWebhookIntegrator\Webhook\RetryManager;
use FormsWebhookIntegrator\Webhook\WebhookTester;

const FWI_SIGN_FORM = ['form_name' => 'API Form', 'form_id' => 'api-1'];

/**
 * Every header whose name is X-FWI-Signature in any letter case.
 *
 * @param array<int|string, mixed> $headers
 *
 * @return array<string, mixed>
 */
function fwi_signature_headers(array $headers): array
{
    $found = [];

    foreach ($headers as $name => $value) {
        if (strcasecmp(trim((string) $name), 'X-FWI-Signature') === 0) {
            $found[(string) $name] = $value;
        }
    }

    return $found;
}

/**
 * Asserts a request carries exactly one signature header, named
 * X-FWI-Signature, holding the HMAC of the body it actually sent.
 *
 * @param array{url: string, args: array} $call
 */
function fwi_assert_signed_with(array $call, string $secret, string $context): void
{
    $body       = (string) $call['args']['body'];
    $signatures = fwi_signature_headers($call['args']['headers']);
    $expected   = 'sha256=' . hash_hmac('sha256', $body, $secret);

    fwi_assert_same(['X-FWI-Signature' => $expected], $signatures, $context . ': exactly one generated signature over the sent body');
    fwi_assert(preg_match('/^sha256=[0-9a-f]{64}$/', $expected) === 1, $context . ': sha256=<lowercase hex> format');

    // What a receiver would do: recompute over the raw bytes and compare.
    fwi_assert(hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), (string) $signatures['X-FWI-Signature']), $context . ': verifies like a receiver would');
}

function fwi_assert_unsigned(array $call, string $context): void
{
    fwi_assert_same([], fwi_signature_headers($call['args']['headers']), $context . ': no signature header');
}

/** @return list<string> Pending retry ids, in scheduling order. */
function fwi_retry_ids(): array
{
    $ids = [];

    foreach (fwi_cron_events() as $event) {
        if ($event['hook'] === RetryManager::HOOK && !in_array($event['args'][0], $ids, true)) {
            $ids[] = $event['args'][0];
        }
    }

    return $ids;
}

/** @return array<string, mixed> */
function fwi_retry_row(string $id): array
{
    $row = get_option(RetryManager::OPTION_PREFIX . $id);

    return is_array($row) ? $row : [];
}

/**
 * Submits a classic Elementor form, so failures are queued for retry.
 */
function fwi_submit_classic(string $formName = 'Contact Form'): void
{
    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => $formName], ['email' => ['title' => 'Email', 'value' => 'a@b.test']]),
        new FWI_Fake_Ajax_Handler()
    );
}

/**
 * Runs the Test Webhook AJAX handler with the given POST fields and returns
 * the JSON response it sent.
 *
 * @param array<string, string> $post
 */
function fwi_run_test_ajax(array $post): FWI_Json_Response
{
    $_POST = $post;

    try {
        (new AdminMenu(new SettingsManager()))->handleTestWebhookAjax();
    } catch (FWI_Json_Response $response) {
        return $response;
    } finally {
        $_POST = [];
    }

    throw new RuntimeException('The AJAX handler returned without sending a JSON response.');
}

// ─── Unsigned by default ─────────────────────────────────────────────────────

fwi_test('unsigned: with no secret configured the headers are exactly the pre-3.1.0 headers', function (): void {
    fwi_configure([SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'X-Api-Key', 'value' => 'abc']]]);
    fwi_queue_post(200);

    fwi_assert_same(false, get_option(SettingsManager::OPTION_SIGNING_SECRET), 'precondition: the option was never saved');

    $result = fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test'], [], ['X-Caller' => 'yes']);

    fwi_assert_same(true, $result->ok, 'delivered');
    fwi_assert_same(
        ['Content-Type' => 'application/json', 'X-Api-Key' => 'abc', 'X-Caller' => 'yes'],
        fwi_post_calls()[0]['args']['headers'],
        'headers unchanged: no signature, same order and values'
    );
});

fwi_test('unsigned: empty or whitespace secrets, rows without a secret key, and the legacy URL option stay unsigned', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET => '   ',
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/no-key', 'label' => 'No key'],          // saved before 3.1.0
            ['url' => 'https://hooks.test/empty', 'label' => 'Empty', 'secret' => ''],
            ['url' => 'https://hooks.test/blank', 'label' => 'Blank', 'secret' => " \t "],
        ],
    ]);

    fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test']);

    fwi_assert_same(3, count(fwi_post_calls()), 'every endpoint dispatched');
    foreach (fwi_post_calls() as $i => $call) {
        fwi_assert_unsigned($call, 'endpoint ' . ($i + 1));
    }

    fwi_reset();
    fwi_configure();
    delete_option(SettingsManager::OPTION_WEBHOOKS);
    update_option(SettingsManager::OPTION_WEBHOOK_URL, 'https://hooks.test/legacy');

    fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test']);

    fwi_assert_same('https://hooks.test/legacy', fwi_post_calls()[0]['url'], 'legacy single-URL fallback still used');
    fwi_assert_unsigned(fwi_post_calls()[0], 'legacy single-URL install');
});

fwi_test('unsigned: a custom X-FWI-Signature header is still sent unchanged when signing is off', function (): void {
    fwi_configure([SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'x-fwi-signature', 'value' => 'custom-global']]]);

    fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test'], [], ['X-FWI-Signature' => 'custom-caller']);

    fwi_assert_same(
        ['Content-Type' => 'application/json', 'x-fwi-signature' => 'custom-global', 'X-FWI-Signature' => 'custom-caller'],
        fwi_post_calls()[0]['args']['headers'],
        'existing custom-header behaviour preserved'
    );
});

// ─── Signature correctness and secret selection ──────────────────────────────

fwi_test('signing: the shared secret signs the exact JSON bytes that are transmitted', function (): void {
    fwi_configure([SettingsManager::OPTION_SIGNING_SECRET => 'top-secret']);

    // Characters json_encode escapes (slashes, unicode) must be signed as encoded.
    fwi_submit_form(FWI_SIGN_FORM, ['site' => 'https://a.test/x', 'name' => 'Zoë ☃', 'note' => "line\nbreak"]);

    $call = fwi_post_calls()[0];
    fwi_assert_signed_with($call, 'top-secret', 'shared secret');

    $body = (string) $call['args']['body'];
    fwi_assert(str_contains($body, 'https:\/\/a.test\/x'), 'the signed body is the encoded JSON as sent');
    fwi_assert_same('Zoë ☃', json_decode($body, true)['submission_data']['name'], 'body decodes to the payload');
    fwi_assert_same('application/json', $call['args']['headers']['Content-Type'], 'Content-Type kept');
});

fwi_test('signing: each endpoint is signed with its own secret, falling back to the shared secret', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET  => 'shared-secret',
        SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'X-Api-Key', 'value' => 'abc']],
        SettingsManager::OPTION_WEBHOOKS        => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-secret'],
            ['url' => 'https://hooks.test/b', 'label' => 'B'],
            ['url' => 'https://hooks.test/c', 'label' => 'C', 'secret' => 'c-secret'],
        ],
    ]);

    fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test']);

    [$a, $b, $c] = fwi_post_calls();
    fwi_assert_signed_with($a, 'a-secret', 'endpoint A (own secret)');
    fwi_assert_signed_with($b, 'shared-secret', 'endpoint B (shared fallback)');
    fwi_assert_signed_with($c, 'c-secret', 'endpoint C (own secret)');

    fwi_assert_same($a['args']['body'], $b['args']['body'], 'one body for every endpoint');
    fwi_assert_same($a['args']['body'], $c['args']['body'], 'one body for every endpoint');
    fwi_assert(
        count(array_unique([$a['args']['headers']['X-FWI-Signature'], $b['args']['headers']['X-FWI-Signature'], $c['args']['headers']['X-FWI-Signature']])) === 3,
        'no endpoint receives another endpoint\'s signature'
    );

    foreach ([$a, $b, $c] as $call) {
        fwi_assert_same('abc', $call['args']['headers']['X-Api-Key'], 'shared custom headers kept on every endpoint');
    }
});

fwi_test('signing: an endpoint secret without a shared secret leaves the other endpoints unsigned', function (): void {
    fwi_configure([
        SettingsManager::OPTION_WEBHOOKS => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-secret'],
            ['url' => 'https://hooks.test/b', 'label' => 'B', 'secret' => ''],
        ],
    ]);

    fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test']);

    fwi_assert_signed_with(fwi_post_calls()[0], 'a-secret', 'endpoint A');
    fwi_assert_same(['Content-Type' => 'application/json'], fwi_post_calls()[1]['args']['headers'], 'endpoint B headers untouched');
});

fwi_test('signing: global, per-form, and caller headers can neither override nor duplicate the signature', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET  => 'shared-secret',
        SettingsManager::OPTION_WEBHOOK_HEADERS => [
            ['key' => 'x-fwi-signature', 'value' => 'forged-global'],
            ['key' => 'X-Other', 'value' => 'kept'],
        ],
        SettingsManager::OPTION_FORM_OVERRIDES  => [
            'Contact Form' => ['query_params' => [], 'headers' => [['key' => 'X-FWI-SIGNATURE', 'value' => 'forged-form']]],
        ],
    ]);

    fwi_submit_classic();
    fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test'], [], [' X-Fwi-Signature ' => 'forged-caller', 'X-Caller' => 'kept']);

    [$classic, $api] = fwi_post_calls();
    fwi_assert_signed_with($classic, 'shared-secret', 'classic form with global + per-form collisions');
    fwi_assert_signed_with($api, 'shared-secret', 'public API with a caller collision');
    fwi_assert_same('kept', $classic['args']['headers']['X-Other'], 'unrelated global header kept');
    fwi_assert_same('kept', $api['args']['headers']['X-Caller'], 'unrelated caller header kept');
});

fwi_test('signing: the secret never appears in payloads, URLs, logs, retry rows, or the returned response', function (): void {
    $secrets = ['endpoint-secret-AAA', 'shared-secret-BBB'];

    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE   => 'retry',
        SettingsManager::OPTION_SIGNING_SECRET => $secrets[1],
        SettingsManager::OPTION_QUERY_PARAMS   => [['key' => 'source', 'value' => 'site']],
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => $secrets[0]],
            ['url' => 'https://hooks.test/b', 'label' => 'B'],
        ],
    ]);
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');

    fwi_submit_classic();
    $result = fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test']);

    $haystacks = [
        'requests'     => json_encode(fwi_post_calls()),
        'log rows'     => json_encode(fwi_log_rows()),
        'retry rows'   => serialize(array_map('fwi_retry_row', fwi_retry_ids())),
        'response'     => serialize($result),
    ];

    fwi_assert_same(2, count(fwi_retry_ids()), 'both failed classic deliveries queued');

    foreach ($haystacks as $where => $text) {
        foreach ($secrets as $secret) {
            fwi_assert(!str_contains((string) $text, $secret), 'secret absent from ' . $where);
        }
    }
});

fwi_test('public API: failedDeliveries keep their keys and add per-endpoint signed headers and identity', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET => 'shared-secret',
        SettingsManager::OPTION_QUERY_PARAMS   => [['key' => 'source', 'value' => 'site']],
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-secret'],
            ['url' => 'https://hooks.test/b', 'label' => ''],
        ],
    ]);
    fwi_queue_post(500, 'down');
    fwi_queue_post(new WP_Error('http_request_failed', 'timed out'));

    $result = fwi_submit_form(FWI_SIGN_FORM, ['email' => 'a@b.test'], ['campaign' => 'x']);

    fwi_assert_same(false, $result->ok, 'failure reported');
    [$a, $b] = $result->failedDeliveries;

    fwi_assert_same(['url', 'headers', 'body', 'label', 'endpoint_url', 'endpoint_index', 'signed'], array_keys($a), 'original keys first, identity appended');
    fwi_assert_same('https://hooks.test/a?source=site&campaign=x', $a['url'], 'url is the exact request URL');
    fwi_assert_same('https://hooks.test/a', $a['endpoint_url'], 'endpoint_url is the configured base URL');
    fwi_assert_same(0, $a['endpoint_index'], 'endpoint position');
    fwi_assert_same(true, $a['signed'], 'signed flag');
    fwi_assert_same(fwi_post_calls()[0]['args']['headers'], $a['headers'], 'headers are exactly those sent to A');
    fwi_assert_same(fwi_post_calls()[1]['args']['headers'], $b['headers'], 'headers are exactly those sent to B');
    fwi_assert_same('Webhook 2', $b['label'], 'label fallback unchanged');
    fwi_assert_same(1, $b['endpoint_index'], 'second endpoint position');
    fwi_assert_same('sha256=' . hash_hmac('sha256', $b['body'], 'shared-secret'), $b['headers']['X-FWI-Signature'], 'B signed with the shared secret');
});

// ─── Test Webhook requests ───────────────────────────────────────────────────

fwi_test('test: saved secrets sign the test request, and the message names the source, not the secret', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET => 'saved-shared',
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/a', 'label' => 'A'],
            ['url' => 'https://hooks.test/b', 'label' => 'B', 'secret' => 'saved-b'],
        ],
    ]);

    $tester = new WebhookTester(new SettingsManager());
    $shared = $tester->test(null, 0);
    $own    = $tester->test(null, 1);

    fwi_assert_signed_with(fwi_post_calls()[0], 'saved-shared', 'saved endpoint without its own secret');
    fwi_assert_signed_with(fwi_post_calls()[1], 'saved-b', 'saved endpoint with its own secret');
    fwi_assert_same('HTTP 200 — Test passed. Signed with the shared signing secret.', $shared['message'], 'shared-source message');
    fwi_assert_same('HTTP 200 — Test passed. Signed with this webhook\'s own secret.', $own['message'], 'endpoint-source message');
    fwi_assert_same('shared', $shared['signing'], 'source reported');
    fwi_assert_same(
        ['msg' => 'Webhook submission test', 'url' => 'https://example.test'],
        fwi_post_payload(0),
        'test payload unchanged'
    );

    $stored = serialize(get_option(SettingsManager::OPTION_WEBHOOK_TEST_RESULTS));
    fwi_assert(!str_contains($stored, 'saved-shared') && !str_contains($stored, 'saved-b'), 'stored test results never contain a secret');
});

fwi_test('test: secrets typed on the page take the place of saved ones, including clearing them', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET => 'saved-shared',
        SettingsManager::OPTION_WEBHOOKS       => [['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'saved-a']],
    ]);

    $tester = new WebhookTester(new SettingsManager());
    $tester->test('https://hooks.test/new', 0, 'typed-endpoint', 'typed-shared');
    $tester->test('https://hooks.test/new', 0, '', 'typed-shared');
    $cleared = $tester->test('https://hooks.test/new', 0, '', '');

    fwi_assert_signed_with(fwi_post_calls()[0], 'typed-endpoint', 'typed endpoint secret wins');
    fwi_assert_signed_with(fwi_post_calls()[1], 'typed-shared', 'blank endpoint field falls back to the typed shared secret, not the saved endpoint one');
    fwi_assert_same(['Content-Type' => 'application/json'], fwi_post_calls()[2]['args']['headers'], 'both fields cleared: unsigned despite saved secrets');
    fwi_assert_same('HTTP 200 — Test passed.', $cleared['message'], 'unsigned test keeps the original message');
    fwi_assert_same('https://hooks.test/new', fwi_post_calls()[0]['url'], 'unsaved URL tested as typed');
});

fwi_test('test: custom header conflicts resolve the same way as for submissions', function (): void {
    fwi_configure([SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'X-Fwi-Signature', 'value' => 'forged'], ['key' => 'X-Api-Key', 'value' => 'abc']]]);

    $tester = new WebhookTester(new SettingsManager());
    $tester->test('https://hooks.test/a', 0, '', 'typed-shared');
    $tester->test('https://hooks.test/a', 0, '', '');

    fwi_assert_signed_with(fwi_post_calls()[0], 'typed-shared', 'signed test');
    fwi_assert_same('abc', fwi_post_calls()[0]['args']['headers']['X-Api-Key'], 'other custom header kept');
    fwi_assert_same(
        ['Content-Type' => 'application/json', 'X-Fwi-Signature' => 'forged', 'X-Api-Key' => 'abc'],
        fwi_post_calls()[1]['args']['headers'],
        'unsigned test keeps custom headers exactly as before'
    );
});

fwi_test('ajax: Test Webhook still requires a valid nonce and manage_options', function (): void {
    fwi_configure([SettingsManager::OPTION_SIGNING_SECRET => 'saved-shared']);

    $badNonce = fwi_run_test_ajax(['nonce' => 'wrong', 'url' => 'https://hooks.test/a', 'shared_secret' => 'x']);

    $GLOBALS['FWI_T']['can_manage'] = false;
    $noCap = fwi_run_test_ajax(['nonce' => 'nonce-fwi_test_webhook', 'url' => 'https://hooks.test/a', 'shared_secret' => 'x']);

    foreach ([$badNonce, $noCap] as $response) {
        fwi_assert_same(false, $response->success, 'rejected');
        fwi_assert_same(['message' => 'Unauthorized or invalid nonce.'], $response->data, 'unchanged rejection message');
    }
    fwi_assert_same(0, count(fwi_post_calls()), 'nothing sent');
});

fwi_test('ajax: the block\'s typed secrets sign the test and are never echoed back or stored', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET => 'saved-shared',
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'saved-a'],
            ['url' => 'https://hooks.test/b', 'label' => 'B', 'secret' => 'saved-b'],
            ['url' => 'https://hooks.test/c', 'label' => 'C', 'secret' => 'saved-c'],
        ],
    ]);

    // Webhook B was removed in the browser, so block C was re-indexed to 1;
    // the script posts C's own secret from that block.
    $reindexed = fwi_run_test_ajax([
        'nonce' => 'nonce-fwi_test_webhook', 'url' => 'https://hooks.test/c', 'webhook_index' => '1',
        'endpoint_secret' => 'saved-c', 'shared_secret' => 'saved-shared',
    ]);

    // A block added in the browser (no saved row) with only the shared field typed.
    $added = fwi_run_test_ajax([
        'nonce' => 'nonce-fwi_test_webhook', 'url' => 'https://hooks.test/new', 'webhook_index' => '3',
        'endpoint_secret' => '', 'shared_secret' => 'typed-shared',
    ]);

    fwi_assert_signed_with(fwi_post_calls()[0], 'saved-c', 're-indexed block uses its own secret, not the saved row at its index');
    fwi_assert_signed_with(fwi_post_calls()[1], 'typed-shared', 'added block falls back to the typed shared secret');

    fwi_assert_same(true, $reindexed->success, 'success reported');
    fwi_assert_same(['message', 'signing'], array_keys($reindexed->data), 'response carries only the message and source');
    fwi_assert_same('endpoint', $reindexed->data['signing'], 'endpoint source');
    fwi_assert_same('shared', $added->data['signing'], 'shared source');

    $exposed = json_encode([$reindexed->data, $added->data, get_option(SettingsManager::OPTION_WEBHOOK_TEST_RESULTS)]);
    foreach (['saved-c', 'saved-shared', 'typed-shared'] as $secret) {
        fwi_assert(!str_contains((string) $exposed, $secret), 'secret "' . $secret . '" never echoed or stored');
    }
});

fwi_test('ajax: typed secrets are unslashed and sanitised exactly as Save stores them', function (): void {
    fwi_configure();

    // WordPress slashes $_POST; the secret keeps %XX octets and tag-like text.
    $response = fwi_run_test_ajax([
        'nonce' => 'nonce-fwi_test_webhook', 'url' => 'https://hooks.test/a', 'webhook_index' => '0',
        'endpoint_secret' => "  it\\'s%2F<b>key</b>\x07  ", 'shared_secret' => '',
    ]);

    fwi_assert_same(true, $response->success, 'test passed');
    fwi_assert_signed_with(fwi_post_calls()[0], "it's%2F<b>key</b>", 'signed with the unslashed, trimmed secret');
    fwi_assert_same("it's%2F<b>key</b>", SettingsManager::sanitizeSigningSecret(wp_unslash("  it\\'s%2F<b>key</b>\x07  ")), 'Save would store the same value');
});

fwi_test('ajax: without secret fields (an older cached script) the saved secrets apply', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET => 'saved-shared',
        SettingsManager::OPTION_WEBHOOKS       => [['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'saved-a']],
    ]);

    fwi_run_test_ajax(['nonce' => 'nonce-fwi_test_webhook', 'url' => 'https://hooks.test/a', 'webhook_index' => '0']);

    fwi_assert_signed_with(fwi_post_calls()[0], 'saved-a', 'saved endpoint secret used');
});

// ─── Settings storage and rendering ──────────────────────────────────────────

fwi_test('settings: secrets are saved on their own endpoint row, exactly as typed', function (): void {
    fwi_configure();

    (new SettingsManager())->save([
        'fwi_active'         => '1',
        'fwi_signing_secret' => "  shared\x00secret ",
        'fwi_webhooks'       => [
            0 => ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => '  ab%2Fc<i>d</i>  e  '],
            5 => ['url' => 'https://hooks.test/b', 'label' => 'B', 'secret' => ''],
            9 => ['url' => 'https://hooks.test/c', 'label' => 'C', 'secret' => str_repeat('x', 600)],
        ],
    ]);

    $settings = new SettingsManager();
    $webhooks = $settings->getWebhooks();

    fwi_assert_same('sharedsecret', $settings->getSigningSecret(), 'control characters and surrounding space removed');
    fwi_assert_same('ab%2Fc<i>d</i>  e', $webhooks[0]['secret'], 'octets, tag-like text, and inner spaces preserved');
    fwi_assert_same(['url' => 'https://hooks.test/b', 'label' => 'B', 'secret' => ''], $webhooks[1], 'blank secret saved with its own row');
    fwi_assert_same(SettingsManager::SIGNING_SECRET_MAX_LENGTH, strlen($webhooks[2]['secret']), 'length capped');
    fwi_assert_same('ab%2Fc<i>d</i>  e', $settings->getEffectiveSigningSecret($webhooks[0]), 'own secret effective');
    fwi_assert_same('sharedsecret', $settings->getEffectiveSigningSecret($webhooks[1]), 'shared fallback effective');
});

fwi_test('settings: a form without any secret fields saves as unsigned', function (): void {
    fwi_configure([SettingsManager::OPTION_SIGNING_SECRET => 'old']);

    (new SettingsManager())->save(['fwi_webhooks' => [['url' => 'https://hooks.test/a', 'label' => 'A']]]);

    $settings = new SettingsManager();
    fwi_assert_same('', $settings->getSigningSecret(), 'shared secret cleared like any other omitted field');
    fwi_assert_same('', $settings->getEffectiveSigningSecret($settings->getWebhooks()[0]), 'endpoint unsigned');
});

fwi_test('settings page: renders escaped secret fields, precedence status lines, and the Test Webhook note', function (): void {
    fwi_configure([
        SettingsManager::OPTION_SIGNING_SECRET => 'sh"<ared>&',
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'own"<secret>'],
            ['url' => 'https://hooks.test/b', 'label' => 'B'],
        ],
    ]);

    ob_start();
    (new SettingsPage(new SettingsManager()))->render();
    $html = (string) ob_get_clean();

    fwi_assert(str_contains($html, 'name="fwi_signing_secret"'), 'shared secret field');
    fwi_assert(str_contains($html, 'Signing secret (HMAC)'), 'shared field label');
    fwi_assert(str_contains($html, 'value="sh&quot;&lt;ared&gt;&amp;"'), 'shared secret escaped in its value attribute');
    fwi_assert(str_contains($html, 'name="fwi_webhooks[0][secret]"') && str_contains($html, 'name="fwi_webhooks[1][secret]"'), 'one secret field per block');
    fwi_assert(str_contains($html, 'value="own&quot;&lt;secret&gt;"'), 'endpoint secret escaped');
    fwi_assert(!str_contains($html, 'own"<secret>') && !str_contains($html, 'sh"<ared>'), 'secrets never output raw');
    fwi_assert_same(1, substr_count($html, 'own&quot;&lt;secret&gt;'), 'endpoint secret rendered only in its own field');
    fwi_assert(str_contains($html, 'Requests to this webhook are signed with its own secret.'), 'status: own secret');
    fwi_assert(str_contains($html, 'Requests to this webhook are signed with the shared signing secret.'), 'status: shared fallback');
    fwi_assert(str_contains($html, 'X-FWI-Signature') && str_contains($html, 'sha256=&lt;hex&gt;'), 'header format documented');
    fwi_assert(str_contains($html, 'including unsaved edits'), 'Test Webhook uses unsaved values — stated explicitly');
    fwi_assert(str_contains($html, 'Form submissions and background retries always use saved settings.'), 'saved-settings behaviour stated explicitly');
    fwi_assert(str_contains($html, 'maxlength="' . SettingsManager::SIGNING_SECRET_MAX_LENGTH . '"'), 'length limit mirrored in the inputs');
    fwi_assert(str_contains($html, 'shown in the Delivery Log') && !str_contains($html, 'analytics'), 'Delivery Log terminology on the settings page');
});

// ─── Retries ─────────────────────────────────────────────────────────────────

fwi_test('retry: a new row records endpoint identity and the signed flag, never a secret', function (): void {
    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE   => 'retry',
        SettingsManager::OPTION_SIGNING_SECRET => 'shared-secret',
        SettingsManager::OPTION_QUERY_PARAMS   => [['key' => 'source', 'value' => 'site']],
        SettingsManager::OPTION_FORM_OVERRIDES => ['Contact Form' => ['query_params' => [['key' => 'form', 'value' => 'contact']], 'headers' => []]],
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-secret'],
            ['url' => 'https://hooks.test/b', 'label' => 'B'],
        ],
    ]);
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');

    fwi_submit_classic();

    [$a, $b] = array_map('fwi_retry_row', fwi_retry_ids());

    fwi_assert_same('https://hooks.test/a?source=site&form=contact', $a['url'], 'stored URL keeps its appended query');
    fwi_assert_same('https://hooks.test/a', $a['endpoint_url'], 'identity is the configured base URL');
    fwi_assert_same(0, $a['endpoint_index'], 'position stored');
    fwi_assert_same(true, $a['signed'], 'original send was signed');
    fwi_assert_same(fwi_post_calls()[0]['args']['headers'], $a['headers'], 'stored headers are those originally sent');
    fwi_assert_same(1, $b['endpoint_index'], 'second endpoint position');
    fwi_assert_same(
        ['url', 'headers', 'body', 'label', 'attempts', 'created_at', 'endpoint_url', 'endpoint_index', 'signed'],
        array_keys($a),
        'pre-3.1.0 keys unchanged; identity appended'
    );

    $rows = serialize([$a, $b]);
    fwi_assert(!str_contains($rows, 'a-secret') && !str_contains($rows, 'shared-secret'), 'no raw secret stored');
});

fwi_test('retry: with secrets unchanged the identical body and signature are re-sent to the same URL', function (): void {
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'retry', SettingsManager::OPTION_SIGNING_SECRET => 'shared-secret']);
    fwi_queue_post(500, 'down');

    fwi_submit_classic();
    $id = fwi_retry_ids()[0];

    (new RetryManager())->processRetry($id);

    [$original, $retry] = fwi_post_calls();
    fwi_assert_same($original['url'], $retry['url'], 'same URL');
    fwi_assert_same($original['args']['body'], $retry['args']['body'], 'byte-identical body');
    fwi_assert_same($original['args']['headers'], $retry['args']['headers'], 'identical headers, including the signature');
    fwi_assert_signed_with($retry, 'shared-secret', 'retry');
    fwi_assert_same(false, get_option(RetryManager::OPTION_PREFIX . $id), 'row removed after success');
});

fwi_test('retry: rotated secrets re-sign the unchanged body; each endpoint keeps its own precedence', function (): void {
    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE   => 'retry',
        SettingsManager::OPTION_SIGNING_SECRET => 'shared-v1',
        SettingsManager::OPTION_QUERY_PARAMS   => [['key' => 'source', 'value' => 'site']],
        SettingsManager::OPTION_WEBHOOKS       => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-v1'],
            ['url' => 'https://hooks.test/b', 'label' => 'B'],
            ['url' => 'https://hooks.test/c', 'label' => 'C', 'secret' => 'c-v1'],
        ],
    ]);
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');

    fwi_submit_classic();
    [$idA, $idB, $idC] = fwi_retry_ids();

    // Rotate the shared secret and A's secret; C keeps its own.
    update_option(SettingsManager::OPTION_SIGNING_SECRET, 'shared-v2');
    update_option(SettingsManager::OPTION_WEBHOOKS, [
        ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-v2'],
        ['url' => 'https://hooks.test/b', 'label' => 'B'],
        ['url' => 'https://hooks.test/c', 'label' => 'C', 'secret' => 'c-v1'],
    ]);

    $retryManager = new RetryManager();
    $retryManager->processRetry($idA);
    $retryManager->processRetry($idB);
    $retryManager->processRetry($idC);

    $calls = fwi_post_calls();
    fwi_assert_signed_with($calls[3], 'a-v2', 'A re-signed with its rotated secret');
    fwi_assert_signed_with($calls[4], 'shared-v2', 'B re-signed with the rotated shared secret');
    fwi_assert_signed_with($calls[5], 'c-v1', 'C still signed with its own (unchanged) secret');

    for ($i = 0; $i < 3; $i++) {
        fwi_assert_same($calls[$i]['url'], $calls[$i + 3]['url'], 'retry ' . ($i + 1) . ' URL unchanged (query parameters included)');
        fwi_assert_same($calls[$i]['args']['body'], $calls[$i + 3]['args']['body'], 'retry ' . ($i + 1) . ' body unchanged');
    }
});

fwi_test('retry: clearing secrets falls back to the shared secret, then sends unsigned with no stale signature', function (): void {
    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE    => 'retry',
        SettingsManager::OPTION_SIGNING_SECRET  => 'shared-secret',
        SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'X-Api-Key', 'value' => 'abc']],
        SettingsManager::OPTION_WEBHOOKS        => [['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-secret']],
    ]);
    fwi_queue_post(500, 'down');

    fwi_submit_classic();
    $id = fwi_retry_ids()[0];

    // Endpoint secret cleared: the shared secret applies.
    update_option(SettingsManager::OPTION_WEBHOOKS, [['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => '']]);
    fwi_queue_post(500, 'still down');
    (new RetryManager())->processRetry($id);
    fwi_assert_signed_with(fwi_post_calls()[1], 'shared-secret', 'endpoint secret cleared');

    // Shared secret cleared too: unsigned, other headers intact.
    update_option(SettingsManager::OPTION_SIGNING_SECRET, '');
    (new RetryManager())->processRetry($id);
    fwi_assert_same(
        ['Content-Type' => 'application/json', 'X-Api-Key' => 'abc'],
        fwi_post_calls()[2]['args']['headers'],
        'all secrets cleared: generated signature removed, nothing else changed'
    );
});

fwi_test('retry: signing enabled after queueing signs the next attempt; a custom header survives only while unsigned', function (): void {
    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE    => 'retry',
        SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'x-fwi-signature', 'value' => 'custom']],
    ]);
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');

    fwi_submit_classic();
    fwi_submit_classic();
    [$first, $second] = fwi_retry_ids();

    fwi_assert_same(false, fwi_retry_row($first)['signed'], 'queued unsigned');

    fwi_queue_post(200);
    (new RetryManager())->processRetry($first);
    fwi_assert_same(fwi_post_calls()[0]['args']['headers'], fwi_post_calls()[2]['args']['headers'], 'still unsigned: custom header replayed as before');

    update_option(SettingsManager::OPTION_SIGNING_SECRET, 'new-secret');
    (new RetryManager())->processRetry($second);
    fwi_assert_signed_with(fwi_post_calls()[3], 'new-secret', 'signing enabled after queueing');
});

fwi_test('retry: a removed or edited endpoint is replayed verbatim to its original URL, never with another secret', function (): void {
    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE => 'retry',
        SettingsManager::OPTION_WEBHOOKS     => [
            ['url' => 'https://hooks.test/a', 'label' => 'A', 'secret' => 'a-secret'],
            ['url' => 'https://hooks.test/b', 'label' => 'B', 'secret' => 'b-secret'],
        ],
    ]);
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');

    fwi_submit_classic();
    [$idA, $idB] = fwi_retry_ids();
    $storedA = fwi_retry_row($idA);
    $storedB = fwi_retry_row($idB);

    // A removed (B moves to index 0, with a new secret); B's URL then edited.
    update_option(SettingsManager::OPTION_SIGNING_SECRET, 'shared-secret');
    update_option(SettingsManager::OPTION_WEBHOOKS, [['url' => 'https://hooks.test/b2', 'label' => 'B', 'secret' => 'b-v2']]);

    $retryManager = new RetryManager();
    $retryManager->processRetry($idA);
    $retryManager->processRetry($idB);

    [, , $retryA, $retryB] = fwi_post_calls();
    fwi_assert_same('https://hooks.test/a', $retryA['url'], 'removed endpoint: original URL');
    fwi_assert_same($storedA['headers'], $retryA['args']['headers'], 'removed endpoint: stored headers verbatim (original signature)');
    fwi_assert_signed_with($retryA, 'a-secret', 'removed endpoint keeps the signature computed when queued');
    fwi_assert_same('https://hooks.test/b', $retryB['url'], 'edited endpoint: never redirected to the new URL');
    fwi_assert_same($storedB['headers'], $retryB['args']['headers'], 'edited endpoint: stored headers verbatim');
});

fwi_test('retry: endpoints that moved or share a URL still resolve their own secret', function (): void {
    fwi_configure([
        SettingsManager::OPTION_FAILURE_MODE => 'retry',
        SettingsManager::OPTION_WEBHOOKS     => [
            ['url' => 'https://hooks.test/x', 'label' => 'X', 'secret' => 'x-secret'],
            ['url' => 'https://hooks.test/y', 'label' => 'Y', 'secret' => 'y-secret'],
            ['url' => 'https://hooks.test/dup', 'label' => 'D1', 'secret' => 'd1-secret'],
            ['url' => 'https://hooks.test/dup', 'label' => 'D2', 'secret' => 'd2-secret'],
        ],
    ]);
    fwi_queue_post(200);
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');

    fwi_submit_classic();
    [$idY, $idD1, $idD2] = fwi_retry_ids();

    $retryManager = new RetryManager();
    $retryManager->processRetry($idD1);
    $retryManager->processRetry($idD2);
    fwi_assert_signed_with(fwi_post_calls()[4], 'd1-secret', 'duplicate URL at index 2 keeps its own secret');
    fwi_assert_signed_with(fwi_post_calls()[5], 'd2-secret', 'duplicate URL at index 3 keeps its own secret');

    // X removed: Y moves from index 1 to 0 and rotates its secret.
    update_option(SettingsManager::OPTION_WEBHOOKS, [['url' => 'https://hooks.test/y', 'label' => 'Y', 'secret' => 'y-v2']]);
    $retryManager->processRetry($idY);

    $retryY = fwi_post_calls()[6];
    fwi_assert_same('https://hooks.test/y', $retryY['url'], 'URL unchanged');
    fwi_assert_signed_with($retryY, 'y-v2', 'moved endpoint found by URL and re-signed with its current secret');
});

fwi_test('retry: rows queued before 3.1.0 replay verbatim and are never re-signed', function (): void {
    fwi_configure([SettingsManager::OPTION_SIGNING_SECRET => 'shared-secret']);

    $legacyHeaders = ['Content-Type' => 'application/json', 'x-fwi-signature' => 'legacy-custom'];
    $legacyBody    = (string) json_encode(['form_name' => 'Old Form', 'submission_data' => ['email' => 'old@b.test'], 'timestamp' => ['date' => '2026-12-01', 'time' => '10:00:00']]);

    add_option(RetryManager::OPTION_PREFIX . 'legacy-row', [
        'url'        => 'https://hooks.test/primary?source=old',
        'headers'    => $legacyHeaders,
        'body'       => $legacyBody,
        'label'      => 'Primary',
        'attempts'   => 2,
        'created_at' => time(),
    ]);

    fwi_queue_post(500, 'down');
    (new RetryManager())->processRetry('legacy-row');

    $call = fwi_post_calls()[0];
    fwi_assert_same('https://hooks.test/primary?source=old', $call['url'], 'URL verbatim');
    fwi_assert_same($legacyHeaders, $call['args']['headers'], 'headers verbatim — not signed, custom header untouched');
    fwi_assert_same($legacyBody, $call['args']['body'], 'body verbatim');
    fwi_assert_same('Primary (retry 3/6)', fwi_log_rows()[0]['webhook_label'], 'attempt numbering unchanged');
    fwi_assert_same(3, fwi_retry_row('legacy-row')['attempts'], 'row still processed and rescheduled');
});

fwi_test('retry: schedule, attempt limit, and success codes are unchanged for signed deliveries', function (): void {
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'retry', SettingsManager::OPTION_SIGNING_SECRET => 'shared-secret']);
    fwi_queue_post(500, 'down');

    $before = time();
    fwi_submit_classic();
    $id = fwi_retry_ids()[0];

    $first = fwi_cron_events()[0];
    fwi_assert($first['ts'] - $before >= 300 && $first['ts'] - time() <= 300, 'first retry after 5 minutes');

    $retryManager = new RetryManager();
    $delays       = [];
    for ($attempt = 2; $attempt <= RetryManager::MAX_ATTEMPTS; $attempt++) {
        $GLOBALS['FWI_T']['cron'] = [];
        fwi_queue_post(500, 'down');
        $now = time();
        $retryManager->processRetry($id);

        if ($attempt < RetryManager::MAX_ATTEMPTS) {
            $delays[] = fwi_cron_events()[0]['ts'] - $now;
        }
    }

    fwi_assert_same([1800, 7200, 21600, 57600], $delays, 'backoff after attempts 2–5 unchanged');
    fwi_assert_same(false, get_option(RetryManager::OPTION_PREFIX . $id), 'given up after six attempts');
    fwi_assert_same(RetryManager::MAX_ATTEMPTS, count(fwi_post_calls()), 'six attempts in total');

    foreach (fwi_post_calls() as $call) {
        fwi_assert_signed_with($call, 'shared-secret', 'every attempt signed');
    }

    fwi_reset();
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'retry', SettingsManager::OPTION_SIGNING_SECRET => 'shared-secret']);
    fwi_queue_post(500, 'down');
    fwi_submit_classic();
    $id = fwi_retry_ids()[0];
    fwi_queue_post(204, '');
    (new RetryManager())->processRetry($id);
    fwi_assert_same(false, get_option(RetryManager::OPTION_PREFIX . $id), 'a 204 still counts as success');
});

fwi_test('signer: header matching ignores case and whitespace and never touches other headers', function (): void {
    $headers = ['Content-Type' => 'application/json', 'X-FWI-Signature-Extra' => 'keep', ' x-FwI-sIgNaTuRe ' => 'drop', 0 => 'numeric'];

    fwi_assert_same(
        ['Content-Type' => 'application/json', 'X-FWI-Signature-Extra' => 'keep', 0 => 'numeric'],
        RequestSigner::withoutSignatureHeader($headers),
        'only exact name matches are removed'
    );
    fwi_assert_same($headers, RequestSigner::sign($headers, '{}', ''), 'no secret: headers returned untouched');
    fwi_assert_same('sha256=' . hash_hmac('sha256', '{}', 'k'), RequestSigner::sign([], '{}', 'k')['X-FWI-Signature'], 'hash_hmac sha256');
});

exit(fwi_run_tests('Suite: request signing, signed test requests, and retry re-signing'));
