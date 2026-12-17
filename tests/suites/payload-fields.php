<?php
/**
 * Suite: the payload's top-level "fields" array — legacy, structured, and mixed
 * input through both public APIs, its pairing with submission_data, log
 * redaction and size handling across both representations, and retry replay.
 *
 * Runs without the Elementor stubs; bridge-specific label handling is covered
 * in without-elementor.php (classic) and atomic.php (Atomic).
 */

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use FormsWebhookIntegrator\Plugin;
use FormsWebhookIntegrator\Settings\SettingsManager;
use FormsWebhookIntegrator\Webhook\RetryManager;
use FormsWebhookIntegrator\Webhook\WebhookHandler;
use FormsWebhookIntegrator\Webhook\WebhookLogger;
use FormsWebhookIntegrator\Webhook\WebhookResponse;
use FormsWebhookIntegrator\Webhook\WebhookTester;

const FWI_FORM = ['form_name' => 'API Form', 'form_id' => 'api-1'];

/**
 * Registers the real fwi_submission listener (hooks are reset per test).
 */
function fwi_register_public_hook(): void
{
    Plugin::getInstance()->getWebhookHandler()->register();
}

/**
 * Decoded request_data of the nth log row.
 *
 * @return array<string, mixed>
 */
function fwi_logged_request(int $index = 0): array
{
    $row     = fwi_log_rows()[$index] ?? [];
    $decoded = json_decode((string) ($row['request_data'] ?? ''), true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * Asserts fields is a list pairing 1:1, in order, with submission_data and
 * carrying identical values.
 *
 * @param array<string, mixed> $payload
 */
function fwi_assert_representations_match(array $payload, string $context): void
{
    $submission = $payload['submission_data'] ?? [];
    $fields     = $payload['fields'] ?? null;

    fwi_assert(is_array($fields) && array_is_list($fields), $context . ': fields is a list');
    fwi_assert_same(count($submission), count($fields), $context . ': one fields entry per submission_data key');

    $index = 0;
    foreach ($submission as $key => $value) {
        fwi_assert_same($value, $fields[$index]['value'], $context . ': value for "' . $key . '" matches its fields entry');
        $index++;
    }
}

// ─── Legacy input is unchanged ───────────────────────────────────────────────

fwi_test('legacy: scalar and multi-value submission_data is unchanged; fields mirrors it', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'name'      => '  Jane <b>Smith</b> ',
        'interests' => ['Music', " Travel\t<i>abroad</i> "],
        'choices'   => ['a' => 'Alpha', 'b' => 'Beta'],
        'none'      => [],
        'age'       => 42,
        'agree'     => true,
        'nothing'   => null,
        'empty'     => '',
    ]);

    $payload = fwi_post_payload();

    fwi_assert_same([
        'name'      => 'Jane Smith',
        'interests' => ['Music', 'Travel abroad'],
        'choices'   => ['a' => 'Alpha', 'b' => 'Beta'],
        'none'      => [],
        'age'       => '42',
        'agree'     => '1',
        'nothing'   => '',
        'empty'     => '',
    ], $payload['submission_data'], 'legacy submission_data keys, value types, and array handling unchanged');

    fwi_assert_same([
        ['id' => 'name',      'label' => '', 'value' => 'Jane Smith'],
        ['id' => 'interests', 'label' => '', 'value' => ['Music', 'Travel abroad']],
        ['id' => 'choices',   'label' => '', 'value' => ['a' => 'Alpha', 'b' => 'Beta']],
        ['id' => 'none',      'label' => '', 'value' => []],
        ['id' => 'age',       'label' => '', 'value' => '42'],
        ['id' => 'agree',     'label' => '', 'value' => '1'],
        ['id' => 'nothing',   'label' => '', 'value' => ''],
        ['id' => 'empty',     'label' => '', 'value' => ''],
    ], $payload['fields'], 'legacy entries use the key as id and an empty label');

    fwi_assert_same(
        ['website_info', 'form_name', 'form_id', 'custom_parameters', 'submission_data', 'fields', 'client_location_data', 'timestamp'],
        array_keys($payload),
        'fields is added right after submission_data; no other top-level keys change'
    );
});

fwi_test('legacy: an empty submission still omits submission_data and sends fields: []', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $result = fwi_submit_form(FWI_FORM, []);
    $body   = (string) fwi_post_calls()[0]['args']['body'];

    fwi_assert_same(true, $result->ok, 'empty submission still dispatched');
    fwi_assert(!array_key_exists('submission_data', fwi_post_payload()), 'submission_data stays absent, as before');
    fwi_assert(str_contains($body, '"fields":[]'), 'fields serialises as an empty JSON array');
});

fwi_test('fields: always a JSON array, even when submission_data encodes as an object or list', function (): void {
    fwi_configure();
    fwi_queue_post(200);
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, ['5' => 'five', '9' => 'nine']);
    fwi_submit_form(FWI_FORM, ['email' => ['id' => 'email', 'label' => 'Email', 'value' => 'a@b.test']]);

    $first  = json_decode((string) fwi_post_calls()[0]['args']['body'], false);
    $second = json_decode((string) fwi_post_calls()[1]['args']['body'], false);

    fwi_assert(is_object($first->submission_data), 'numeric-string keys keep submission_data a JSON object');
    fwi_assert(is_array($first->fields), 'fields decodes as a JSON array');
    fwi_assert_same('5', $first->fields[0]->id, 'numeric keys become string ids');
    fwi_assert(is_array($second->fields) && is_object($second->fields[0]), 'fields is an array of objects');
});

// ─── Public API: existing signatures and argument counts ─────────────────────

fwi_test('public API: signatures and the fwi_submission registration are unchanged', function (): void {
    $function = new ReflectionFunction('fwi_submit_form');
    fwi_assert_same(
        ['form_identifier', 'fields', 'url_query', 'request_headers'],
        array_map(static fn(ReflectionParameter $p) => $p->getName(), $function->getParameters()),
        'fwi_submit_form() parameters unchanged'
    );
    fwi_assert_same(2, $function->getNumberOfRequiredParameters(), 'fwi_submit_form() still needs only two arguments');
    fwi_assert_same(WebhookResponse::class, $function->getReturnType()?->getName(), 'fwi_submit_form() still returns WebhookResponse');

    $method = new ReflectionMethod(WebhookHandler::class, 'handleFormSubmission');
    fwi_assert_same(4, $method->getNumberOfParameters(), 'shared handler takes no fifth argument');
    fwi_assert_same(2, $method->getNumberOfRequiredParameters(), 'shared handler still needs only two arguments');

    fwi_register_public_hook();
    $entry = array_values($GLOBALS['FWI_HOOKS']['fwi_submission'][10])[0];
    fwi_assert_same(4, $entry['args'], 'fwi_submission still accepts four arguments');
});

fwi_test('public API: fwi_submit_form() with 2, 3, and 4 arguments', function (): void {
    fwi_configure([SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'X-Shared', 'value' => 'settings']]]);
    fwi_queue_post(200);
    fwi_queue_post(200);
    fwi_queue_post(200);

    $two   = fwi_submit_form(FWI_FORM, ['email' => 'a@b.test']);
    $three = fwi_submit_form(FWI_FORM, ['email' => 'a@b.test'], ['source' => 'api']);
    $four  = fwi_submit_form(FWI_FORM, ['email' => 'a@b.test'], ['source' => 'api'], ['X-Shared' => 'caller']);

    foreach ([$two, $three, $four] as $result) {
        fwi_assert($result instanceof WebhookResponse && $result->ok, 'each call returns a successful WebhookResponse');
    }

    $calls = fwi_post_calls();
    fwi_assert_same('https://hooks.test/primary', $calls[0]['url'], 'two-argument call: no extra query');
    fwi_assert_same('https://hooks.test/primary?source=api', $calls[1]['url'], 'three-argument call: query appended');
    fwi_assert_same('settings', $calls[1]['args']['headers']['X-Shared'], 'three-argument call: settings header kept');
    fwi_assert_same('caller', $calls[2]['args']['headers']['X-Shared'], 'four-argument call: caller header still wins');

    for ($i = 0; $i < 3; $i++) {
        fwi_assert_same(
            [['id' => 'email', 'label' => '', 'value' => 'a@b.test']],
            fwi_post_payload($i)['fields'],
            'call ' . ($i + 1) . ' carries fields'
        );
    }
});

fwi_test('public API: do_action(fwi_submission) with 2, 3, and 4 arguments', function (): void {
    fwi_configure([SettingsManager::OPTION_WEBHOOK_HEADERS => [['key' => 'X-Shared', 'value' => 'settings']]]);
    fwi_register_public_hook();

    do_action('fwi_submission', FWI_FORM, ['email' => 'a@b.test']);
    do_action('fwi_submission', FWI_FORM, ['email' => 'a@b.test'], ['source' => 'hook']);
    do_action('fwi_submission', FWI_FORM, ['email' => 'a@b.test'], ['source' => 'hook'], ['X-Shared' => 'caller']);

    $calls = fwi_post_calls();
    fwi_assert_same(3, count($calls), 'each action call dispatched once');
    fwi_assert_same('https://hooks.test/primary', $calls[0]['url'], 'two-argument action: no extra query');
    fwi_assert_same('https://hooks.test/primary?source=hook', $calls[1]['url'], 'three-argument action: query appended');
    fwi_assert_same('caller', $calls[2]['args']['headers']['X-Shared'], 'four-argument action: caller header wins');
    fwi_assert_same('email', fwi_post_payload(2)['fields'][0]['id'], 'action submissions carry fields');
});

fwi_test('public API: failures return the real result and never queue background retries', function (): void {
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'retry']);
    fwi_register_public_hook();
    fwi_queue_post(500, 'down');
    fwi_queue_post(500, 'down');

    $result = fwi_submit_form(FWI_FORM, ['email' => ['id' => 'email', 'label' => 'Email', 'value' => 'a@b.test']]);
    do_action('fwi_submission', FWI_FORM, ['email' => 'a@b.test']);

    fwi_assert_same(false, $result->ok, 'failure reported to the caller');
    fwi_assert_same(1, count($result->failedDeliveries), 'failed delivery described for the caller');

    $failedBody = json_decode($result->failedDeliveries[0]['body'], true);
    fwi_assert_same('Email', $failedBody['fields'][0]['label'], 'failedDeliveries body carries the fields array');
    fwi_assert_same([], array_values(array_filter(fwi_cron_events(), fn($e) => $e['hook'] === RetryManager::HOOK)), 'no retries scheduled for the public API');
});

fwi_test('public API: pre-dispatch checks are unchanged', function (): void {
    fwi_configure([SettingsManager::OPTION_ACTIVE => false]);
    $inactive = fwi_submit_form(FWI_FORM, ['email' => ['id' => 'email', 'label' => 'Email', 'value' => 'a@b.test']]);

    fwi_reset();
    fwi_configure([SettingsManager::OPTION_EXCLUDED_FORMS => ['API Form']]);
    $excluded = fwi_submit_form(FWI_FORM, ['email' => 'a@b.test']);

    fwi_assert_same('The webhook integration is not active.', $inactive->msg, 'inactive gate unchanged');
    fwi_assert_same(false, $excluded->ok, 'exclusion unchanged');
    fwi_assert_same(0, count(fwi_post_calls()), 'nothing dispatched');
});

// ─── Structured and mixed input ──────────────────────────────────────────────

fwi_test('structured: fwi_submit_form() forwards ids and labels', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'email' => ['id' => 'email', 'label' => 'Email Address', 'value' => 'person@example.com'],
    ]);

    $payload = fwi_post_payload();
    fwi_assert_same(['email' => 'person@example.com'], $payload['submission_data'], 'submission_data keeps key → value');
    fwi_assert_same(
        [['id' => 'email', 'label' => 'Email Address', 'value' => 'person@example.com']],
        $payload['fields'],
        'fields carries id, label, and value'
    );
});

fwi_test('structured: do_action(fwi_submission) forwards ids and labels', function (): void {
    fwi_configure();
    fwi_register_public_hook();

    do_action('fwi_submission', FWI_FORM, [
        'email' => ['id' => 'email', 'label' => 'Email Address', 'value' => 'person@example.com'],
    ]);

    $payload = fwi_post_payload();
    fwi_assert_same(['email' => 'person@example.com'], $payload['submission_data'], 'submission_data keeps key → value');
    fwi_assert_same('Email Address', $payload['fields'][0]['label'], 'label forwarded through the action');
});

fwi_test('mixed: legacy and structured entries together through both public APIs', function (): void {
    fwi_configure();
    fwi_register_public_hook();

    $fields = [
        'name'      => 'Jane Smith',
        'interests' => ['Music', 'Travel'],
        'email'     => ['id' => 'email', 'label' => 'Email Address', 'value' => 'jane@example.com'],
    ];

    $expectedSubmission = [
        'name'      => 'Jane Smith',
        'interests' => ['Music', 'Travel'],
        'email'     => 'jane@example.com',
    ];
    $expectedFields = [
        ['id' => 'name',      'label' => '',              'value' => 'Jane Smith'],
        ['id' => 'interests', 'label' => '',              'value' => ['Music', 'Travel']],
        ['id' => 'email',     'label' => 'Email Address', 'value' => 'jane@example.com'],
    ];

    fwi_submit_form(FWI_FORM, $fields);
    do_action('fwi_submission', FWI_FORM, $fields);

    foreach ([0 => 'fwi_submit_form()', 1 => 'do_action()'] as $index => $api) {
        $payload = fwi_post_payload($index);
        fwi_assert_same($expectedSubmission, $payload['submission_data'], $api . ': submission_data');
        fwi_assert_same($expectedFields, $payload['fields'], $api . ': fields in submission order');
    }
});

fwi_test('structured: multi-value values stay arrays and are sanitised like legacy arrays', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'interests' => ['id' => 'interests', 'label' => 'Interests', 'value' => ['Music', ' <b>Travel</b> ', 42]],
        'choices'   => ['id' => 'choices', 'label' => 'Choices', 'value' => ['a' => 'Alpha', 'b' => 'Beta']],
        'none'      => ['id' => 'none', 'label' => 'None', 'value' => []],
        // A nested value is never re-detected as a structured field — it is an ordinary multi-value array.
        'nested'    => ['id' => 'nested', 'label' => 'Nested', 'value' => ['id' => 'inner', 'label' => 'Inner', 'value' => 'v']],
    ]);

    $payload = fwi_post_payload();
    fwi_assert_same(['Music', 'Travel', '42'], $payload['submission_data']['interests'], 'list values sanitised and stringified');
    fwi_assert_same(['a' => 'Alpha', 'b' => 'Beta'], $payload['submission_data']['choices'], 'associative multi-value keys preserved');
    fwi_assert_same([], $payload['submission_data']['none'], 'empty multi-value stays an empty array');
    fwi_assert_same(['id' => 'inner', 'label' => 'Inner', 'value' => 'v'], $payload['submission_data']['nested'], 'nested lookalike stays a value');
    fwi_assert_representations_match($payload, 'structured multi-value');
});

fwi_test('structured: the outer key stays the submission_data key when the id differs', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'contact_email' => ['id' => 'email', 'label' => 'Email', 'value' => 'a@b.test'],
        'renamed'       => ['id' => ' Raw ID <x> ', 'label' => 'Raw', 'value' => 'r'],
    ]);

    $payload = fwi_post_payload();
    fwi_assert_same(['contact_email' => 'a@b.test', 'renamed' => 'r'], $payload['submission_data'], 'outer keys used in submission_data');
    fwi_assert_same('email', $payload['fields'][0]['id'], 'explicit id used in fields');
    fwi_assert_same(' Raw ID <x> ', $payload['fields'][1]['id'], 'ids pass through verbatim, like submission_data keys');
});

fwi_test('structured: labels are sanitised as text', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'email' => ['id' => 'email', 'label' => "  <b>Email</b>\tAddress\n ", 'value' => '<i>a@b.test</i>'],
    ]);

    fwi_assert_same(
        ['id' => 'email', 'label' => 'Email Address', 'value' => 'a@b.test'],
        fwi_post_payload()['fields'][0],
        'label and value sanitised'
    );
});

// ─── Optional acceptance_text ────────────────────────────────────────────────

fwi_test('acceptance_text: forwarded through both public APIs as plain text, after value', function (): void {
    fwi_configure();
    fwi_register_public_hook();

    $fields = [
        'consent' => [
            'id'              => 'consent',
            'label'           => 'Consent',
            'value'           => 'on',
            'acceptance_text' => "  I agree to the <a href=\"/privacy\">Privacy\nPolicy</a> ",
        ],
    ];

    fwi_submit_form(FWI_FORM, $fields);
    do_action('fwi_submission', FWI_FORM, $fields);

    foreach ([0 => 'fwi_submit_form()', 1 => 'do_action()'] as $index => $api) {
        $payload = fwi_post_payload($index);

        fwi_assert_same(['consent' => 'on'], $payload['submission_data'], $api . ': submission_data carries only the value');
        fwi_assert_same(
            [['id' => 'consent', 'label' => 'Consent', 'value' => 'on', 'acceptance_text' => 'I agree to the Privacy Policy']],
            $payload['fields'],
            $api . ': acceptance_text sanitised as plain text'
        );
        fwi_assert_same(['id', 'label', 'value', 'acceptance_text'], array_keys($payload['fields'][0]), $api . ': key order');
    }
});

fwi_test('acceptance_text: omitted when missing, non-string, or blank after sanitising', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $variants = [
        'missing'   => null, // sentinel: key not supplied at all
        'null'      => ['acceptance_text' => null],
        'int'       => ['acceptance_text' => 5],
        'bool'      => ['acceptance_text' => true],
        'array'     => ['acceptance_text' => ['I agree']],
        'empty'     => ['acceptance_text' => ''],
        'blank'     => ['acceptance_text' => " \t\n "],
        'tags_only' => ['acceptance_text' => '<a href="/privacy"></a>'],
    ];

    $fields = [];
    foreach ($variants as $key => $extra) {
        $fields[$key] = ['id' => $key, 'label' => 'Label ' . $key, 'value' => 'on'] + ($extra ?? []);
    }

    fwi_submit_form(FWI_FORM, $fields);

    $payload = fwi_post_payload();
    $body    = (string) fwi_post_calls()[0]['args']['body'];

    fwi_assert(!str_contains($body, 'acceptance_text'), 'no acceptance_text key anywhere in the payload');
    fwi_assert_same(array_fill_keys(array_keys($variants), 'on'), $payload['submission_data'], 'submission_data unchanged');

    foreach ($payload['fields'] as $index => $entry) {
        $key = array_keys($variants)[$index];
        fwi_assert_same(['id' => $key, 'label' => 'Label ' . $key, 'value' => 'on'], $entry, $key . ': still structured, key left out');
    }
});

fwi_test('acceptance_text: never affects detection or legacy entries', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        // Missing label: a legacy multi-value array, kept whole as in 2.x.
        'no_label' => ['id' => 'x', 'value' => 'on', 'acceptance_text' => 'I agree'],
        // Non-string id: legacy as well.
        'int_id'   => ['id' => 7, 'label' => 'Seven', 'value' => 'on', 'acceptance_text' => 'I agree'],
        // A legacy scalar beside a structured acceptance entry.
        'name'     => 'Jane Smith',
        'consent'  => ['id' => 'consent', 'label' => 'Consent', 'value' => '', 'acceptance_text' => 'I agree'],
    ]);

    $payload = fwi_post_payload();

    fwi_assert_same([
        'no_label' => ['id' => 'x', 'value' => 'on', 'acceptance_text' => 'I agree'],
        'int_id'   => ['id' => '7', 'label' => 'Seven', 'value' => 'on', 'acceptance_text' => 'I agree'],
        'name'     => 'Jane Smith',
        'consent'  => '',
    ], $payload['submission_data'], 'legacy arrays keep every key in submission_data, exactly as before');

    fwi_assert_same([
        ['id' => 'no_label', 'label' => '', 'value' => ['id' => 'x', 'value' => 'on', 'acceptance_text' => 'I agree']],
        ['id' => 'int_id',   'label' => '', 'value' => ['id' => '7', 'label' => 'Seven', 'value' => 'on', 'acceptance_text' => 'I agree']],
        ['id' => 'name',     'label' => '', 'value' => 'Jane Smith'],
        ['id' => 'consent',  'label' => 'Consent', 'value' => '', 'acceptance_text' => 'I agree'],
    ], $payload['fields'], 'only the structured entry gains acceptance_text, even when unticked');

    fwi_assert_representations_match($payload, 'mixed with acceptance_text');
});

fwi_test('acceptance_text: logged as-is, while a sensitive value beside it is redacted', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        // Wording that mentions a sensitive pattern does not make the field sensitive.
        'consent'    => ['id' => 'consent', 'label' => 'Consent', 'value' => 'on', 'acceptance_text' => 'I will never share my password'],
        // A sensitive id still redacts the value; the wording stays readable.
        'agree_pass' => ['id' => 'agree_pass', 'label' => 'Pass terms', 'value' => 'pass-secret', 'acceptance_text' => 'I accept'],
    ]);

    $logged = fwi_logged_request();
    fwi_assert_same('on', $logged['submission_data']['consent'], 'acceptance wording does not trigger redaction');
    fwi_assert_same('I will never share my password', $logged['fields'][0]['acceptance_text'], 'acceptance_text logged unredacted');
    fwi_assert_same('[REDACTED]', $logged['submission_data']['agree_pass'], 'sensitive value redacted under its key');
    fwi_assert_same('[REDACTED]', $logged['fields'][1]['value'], 'sensitive value redacted in fields');
    fwi_assert_same('I accept', $logged['fields'][1]['acceptance_text'], 'acceptance_text kept beside a redacted value');
    fwi_assert(!str_contains((string) fwi_log_rows()[0]['request_data'], 'pass-secret'), 'secret absent from the log row');
});

fwi_test('acceptance_text: an oversized text cannot bypass the 64 KB log cap', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $text = str_repeat('c', 70000);
    fwi_submit_form(FWI_FORM, ['consent' => ['id' => 'consent', 'label' => 'Consent', 'value' => 'on', 'acceptance_text' => $text]]);

    $raw    = (string) fwi_log_rows()[0]['request_data'];
    $logged = fwi_logged_request();

    fwi_assert(strlen($raw) <= 65536, 'logged request stays within the 64 KB cap');
    fwi_assert_same(['consent' => 'on'], $logged['submission_data'], 'submission_data still logged intact');
    fwi_assert_same([['_truncated' => 'Request payload exceeded the 64 KB log limit.']], $logged['fields'], 'fields truncated');
    fwi_assert_same($text, fwi_post_payload()['fields'][0]['acceptance_text'], 'outbound acceptance_text untouched');
});

fwi_test('detection: missing keys or non-string id/label fall back to the legacy path', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $fields = [
        'no_value'   => ['id' => 'x', 'label' => 'X'],
        'no_label'   => ['id' => 'x', 'value' => 'v'],
        'no_id'      => ['label' => 'X', 'value' => 'v'],
        'int_id'     => ['id' => 5, 'label' => 'X', 'value' => 'v'],
        'null_label' => ['id' => 'x', 'label' => null, 'value' => 'v'],
        'bool_label' => ['id' => 'x', 'label' => false, 'value' => 'v'],
        'null_id'    => ['id' => null, 'label' => 'X', 'value' => 'v'],
        'list'       => ['id', 'label', 'value'],
    ];

    fwi_submit_form(FWI_FORM, $fields);
    $payload = fwi_post_payload();

    fwi_assert_same([
        'no_value'   => ['id' => 'x', 'label' => 'X'],
        'no_label'   => ['id' => 'x', 'value' => 'v'],
        'no_id'      => ['label' => 'X', 'value' => 'v'],
        'int_id'     => ['id' => '5', 'label' => 'X', 'value' => 'v'],
        'null_label' => ['id' => 'x', 'label' => '', 'value' => 'v'],
        'bool_label' => ['id' => 'x', 'label' => '', 'value' => 'v'],
        'null_id'    => ['id' => '', 'label' => 'X', 'value' => 'v'],
        'list'       => ['id', 'label', 'value'],
    ], $payload['submission_data'], 'each whole entry is treated as a legacy multi-value value');

    $index = 0;
    foreach (array_keys($fields) as $key) {
        fwi_assert_same($key, $payload['fields'][$index]['id'], $key . ': legacy id is the outer key');
        fwi_assert_same('', $payload['fields'][$index]['label'], $key . ': legacy label is empty');
        $index++;
    }
    fwi_assert_representations_match($payload, 'legacy fallback');
});

fwi_test('detection: empty strings and null values still count as supplied', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'blank'    => ['id' => '', 'label' => '', 'value' => ''],
        'zeros'    => ['id' => '0', 'label' => '0', 'value' => '0'],
        'nullable' => ['id' => 'nullable', 'label' => 'Optional', 'value' => null],
        'legacy'   => null,
    ]);

    $payload = fwi_post_payload();
    fwi_assert_same(
        ['blank' => '', 'zeros' => '0', 'nullable' => '', 'legacy' => ''],
        $payload['submission_data'],
        'structured values (including null) sanitised like legacy values'
    );
    fwi_assert_same([
        ['id' => '',         'label' => '',         'value' => ''],
        ['id' => '0',        'label' => '0',        'value' => '0'],
        ['id' => 'nullable', 'label' => 'Optional', 'value' => ''],
        ['id' => 'legacy',   'label' => '',         'value' => ''],
    ], $payload['fields'], 'empty and falsey strings do not fail detection');
});

fwi_test('detection: a legacy array in the reserved shape is read as a structured field', function (): void {
    // Documented compatibility ambiguity: an associative legacy value with
    // id, label, and value keys and string id/label is now structured input.
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, ['meta' => ['id' => '7', 'label' => 'Seven', 'value' => 'x']]);

    fwi_assert_same(['meta' => 'x'], fwi_post_payload()['submission_data'], 'only the nested value reaches submission_data');
    fwi_assert_same(['id' => '7', 'label' => 'Seven', 'value' => 'x'], fwi_post_payload()['fields'][0], 'id and label used in fields');
});

fwi_test('fields: values match submission_data exactly after sanitisation', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'a' => " <p>Hello\n\nworld</p> ",
        'b' => ['id' => 'b-id', 'label' => 'B', 'value' => ["x\ty", '<br>z']],
        'c' => ['x', 'y'],
        'd' => ['id' => 'd', 'label' => 'D', 'value' => 3.25],
        'e' => false,
    ]);

    fwi_assert_representations_match(fwi_post_payload(), 'mixed sanitisation');
});

// ─── Logging: redaction and size across both representations ─────────────────

fwi_test('redaction: a sensitive legacy key is redacted in submission_data and fields', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, ['email' => 'a@b.test', 'password' => 'hunter2']);

    $logged = fwi_logged_request();
    fwi_assert_same('[REDACTED]', $logged['submission_data']['password'], 'submission_data redacted');
    fwi_assert_same('[REDACTED]', $logged['fields'][1]['value'], 'fields entry redacted');
    fwi_assert_same('a@b.test', $logged['fields'][0]['value'], 'non-sensitive value left alone');
    fwi_assert(!str_contains((string) fwi_log_rows()[0]['request_data'], 'hunter2'), 'secret absent from the log row');
    fwi_assert_same('hunter2', fwi_post_payload()['fields'][1]['value'], 'outbound fields keeps the real value');
    fwi_assert_same('hunter2', fwi_post_payload()['submission_data']['password'], 'outbound submission_data keeps the real value');
});

fwi_test('redaction: a sensitive outer key hides the value even when id and label are innocuous', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, ['api_token' => ['id' => 'field_7', 'label' => 'Code', 'value' => 's3cr3t-value']]);

    $logged = fwi_logged_request();
    fwi_assert_same('[REDACTED]', $logged['submission_data']['api_token'], 'submission_data redacted by key');
    fwi_assert_same(['id' => 'field_7', 'label' => 'Code', 'value' => '[REDACTED]'], $logged['fields'][0], 'paired fields entry redacted');
    fwi_assert(!str_contains((string) fwi_log_rows()[0]['request_data'], 's3cr3t-value'), 'secret absent from the log row');
});

fwi_test('redaction: a sensitive id or label hides the value in both representations', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, [
        'field_9' => ['id' => 'field_9', 'label' => 'Your Password', 'value' => 'pw-by-label'],
        'q2'      => ['id' => 'cc_number', 'label' => 'Card', 'value' => 'pw-by-id'],
        'note'    => ['id' => 'note', 'label' => 'Note', 'value' => 'visible'],
    ]);

    $logged = fwi_logged_request();
    fwi_assert_same('[REDACTED]', $logged['submission_data']['field_9'], 'label-matched value redacted under its key');
    fwi_assert_same('[REDACTED]', $logged['fields'][0]['value'], 'label-matched fields entry redacted');
    fwi_assert_same('[REDACTED]', $logged['submission_data']['q2'], 'id-matched value redacted under its key');
    fwi_assert_same('[REDACTED]', $logged['fields'][1]['value'], 'id-matched fields entry redacted');
    fwi_assert_same('visible', $logged['submission_data']['note'], 'other values untouched');
    fwi_assert_same('Your Password', $logged['fields'][0]['label'], 'ids and labels themselves stay readable');

    $raw = (string) fwi_log_rows()[0]['request_data'];
    fwi_assert(!str_contains($raw, 'pw-by-label') && !str_contains($raw, 'pw-by-id'), 'secrets absent from the log row');
    fwi_assert_same('pw-by-label', fwi_post_payload()['submission_data']['field_9'], 'outbound payload unredacted');
});

fwi_test('redaction: multi-value sensitive fields are replaced whole in both representations', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, ['secret_answers' => ['first', 'second']]);

    $logged = fwi_logged_request();
    fwi_assert_same('[REDACTED]', $logged['submission_data']['secret_answers'], 'submission_data array redacted');
    fwi_assert_same('[REDACTED]', $logged['fields'][0]['value'], 'fields array redacted');
});

fwi_test('redaction: an unpairable payload still cannot leak a redacted value through fields', function (): void {
    // WebhookHandler never builds this shape (counts differ), so the logger
    // falls back to hiding any fields value identical to a redacted one.
    (new WebhookLogger())->log(
        requestData: [
            'submission_data' => ['password' => 'unpaired-secret', 'city' => 'Austin'],
            'fields'          => [['id' => 'innocuous', 'label' => 'Innocuous', 'value' => 'unpaired-secret']],
        ],
        requestUrl: 'https://hooks.test/primary',
        responseCode: 200,
        responseData: ''
    );

    $logged = fwi_logged_request();
    fwi_assert_same('[REDACTED]', $logged['submission_data']['password'], 'submission_data redacted by key');
    fwi_assert_same('[REDACTED]', $logged['fields'][0]['value'], 'matching fields value redacted');
    fwi_assert_same('Austin', $logged['submission_data']['city'], 'other values untouched');
});

fwi_test('log size: fields are dropped first so submission_data that fits is still logged', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $message = str_repeat('a', 40000); // fits once (~40 KB), not twice (~80 KB)
    fwi_submit_form(FWI_FORM, ['message' => $message]);

    $raw    = (string) fwi_log_rows()[0]['request_data'];
    $logged = fwi_logged_request();

    fwi_assert(strlen($raw) <= 65536, 'logged request stays within the 64 KB cap');
    fwi_assert_same($message, $logged['submission_data']['message'], 'submission_data logged intact');
    fwi_assert_same([['_truncated' => 'Request payload exceeded the 64 KB log limit.']], $logged['fields'], 'fields replaced by a marker list');
    fwi_assert_same($message, fwi_post_payload()['fields'][0]['value'], 'outbound fields untouched');
});

fwi_test('log size: an oversized submission truncates both representations', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_submit_form(FWI_FORM, ['message' => ['id' => 'message', 'label' => 'Message', 'value' => str_repeat('b', 70000)]]);

    $raw    = (string) fwi_log_rows()[0]['request_data'];
    $logged = fwi_logged_request();

    fwi_assert(strlen($raw) <= 65536, 'logged request stays within the 64 KB cap');
    fwi_assert(!str_contains($raw, str_repeat('b', 100)), 'the oversized value is not logged in either block');
    fwi_assert_same(['_truncated' => 'Request payload exceeded the 64 KB log limit.'], $logged['submission_data'], 'submission_data truncated as before');
    fwi_assert_same([['_truncated' => 'Request payload exceeded the 64 KB log limit.']], $logged['fields'], 'fields truncated too');
});

// ─── Retries replay the stored body ──────────────────────────────────────────

fwi_test('retry: a queued payload keeps fields and replays byte-for-byte, with redacted logs', function (): void {
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'retry']);
    fwi_queue_post(500, 'down');

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], [
            'name'     => ['title' => 'Full Name', 'value' => 'John Doe'],
            'field_pw' => ['title' => 'Password', 'value' => 'hunter2'],
        ]),
        new FWI_Fake_Ajax_Handler()
    );

    $retries = array_values(array_filter(fwi_cron_events(), fn($e) => $e['hook'] === RetryManager::HOOK));
    fwi_assert_same(1, count($retries), 'retry queued');

    $retryId = $retries[0]['args'][0];
    $stored  = get_option(RetryManager::OPTION_PREFIX . $retryId);
    fwi_assert_same('Full Name', json_decode($stored['body'], true)['fields'][0]['label'], 'stored body retains fields');

    fwi_queue_post(200);
    (new RetryManager())->processRetry($retryId);

    $calls = fwi_post_calls();
    fwi_assert_same(2, count($calls), 'retry dispatched');
    fwi_assert_same($calls[0]['args']['body'], $calls[1]['args']['body'], 'retry body identical to the original');
    fwi_assert_same('hunter2', fwi_post_payload(1)['fields'][1]['value'], 'replayed body is unredacted');
    fwi_assert_same(false, get_option(RetryManager::OPTION_PREFIX . $retryId), 'row removed after success');

    $retryLog = fwi_logged_request(1);
    fwi_assert_same('[REDACTED]', $retryLog['submission_data']['field_pw'], 'retry log: submission_data redacted via the label');
    fwi_assert_same('[REDACTED]', $retryLog['fields'][1]['value'], 'retry log: fields redacted');
    fwi_assert(!str_contains((string) fwi_log_rows()[1]['request_data'], 'hunter2'), 'retry log row never holds the secret');
});

fwi_test('retry: acceptance_text is kept in the queued body and replayed byte-for-byte', function (): void {
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'retry']);
    fwi_queue_post(500, 'down');

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(
            ['form_name' => 'Contact Form', 'form_fields' => [
                ['custom_id' => 'consent', 'field_type' => 'acceptance', 'acceptance_text' => 'I agree to the terms'],
            ]],
            ['consent' => ['id' => 'consent', 'type' => 'acceptance', 'title' => 'Consent', 'value' => 'on']]
        ),
        new FWI_Fake_Ajax_Handler()
    );

    $retries = array_values(array_filter(fwi_cron_events(), fn($e) => $e['hook'] === RetryManager::HOOK));
    fwi_assert_same(1, count($retries), 'retry queued');

    fwi_queue_post(200);
    (new RetryManager())->processRetry($retries[0]['args'][0]);

    $calls = fwi_post_calls();
    fwi_assert_same(2, count($calls), 'retry dispatched');
    fwi_assert_same($calls[0]['args']['body'], $calls[1]['args']['body'], 'retry body identical to the original');
    fwi_assert_same('I agree to the terms', fwi_post_payload(1)['fields'][0]['acceptance_text'], 'acceptance_text replayed');
    fwi_assert_same('I agree to the terms', fwi_logged_request(1)['fields'][0]['acceptance_text'], 'retry log keeps acceptance_text');
});

fwi_test('retry: a payload queued before fields existed replays unchanged', function (): void {
    fwi_configure();

    $legacyBody = (string) json_encode([
        'form_name'       => 'Old Form',
        'form_id'         => '',
        'submission_data' => ['email' => 'old@b.test', 'password' => 'legacy-secret'],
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

    fwi_queue_post(200);
    (new RetryManager())->processRetry('legacy-row');

    fwi_assert_same($legacyBody, fwi_post_calls()[0]['args']['body'], 'old body replayed verbatim (no fields added)');

    $logged = fwi_logged_request();
    fwi_assert(!array_key_exists('fields', $logged), 'log of an old payload gains no fields key');
    fwi_assert_same('[REDACTED]', $logged['submission_data']['password'], 'existing redaction still applies');
    fwi_assert_same('old@b.test', $logged['submission_data']['email'], 'other values untouched');
});

// ─── Connectivity test stays separate ────────────────────────────────────────

fwi_test('tester: the connectivity-test payload does not gain submission keys', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    (new WebhookTester(new SettingsManager()))->test('https://hooks.test/primary', 0);

    fwi_assert_same(
        ['msg' => 'Webhook submission test', 'url' => 'https://example.test'],
        fwi_post_payload(),
        'test payload unchanged'
    );
});

exit(fwi_run_tests('Suite: payload fields array, public API input formats, logging, and retries'));
