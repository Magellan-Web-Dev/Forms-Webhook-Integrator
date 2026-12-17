<?php
/**
 * Suite: classic Elementor bridge behaviour, the plugin's public API, and
 * graceful degradation when Elementor Pro / Atomic Forms are NOT available.
 *
 * This suite deliberately loads no Elementor stubs, so every Atomic code path
 * runs against genuinely missing classes.
 */

declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use FormsWebhookIntegrator\Forms\Atomic\FwiWebhookAction;
use FormsWebhookIntegrator\Forms\ElementorAtomicFormsBridge;
use FormsWebhookIntegrator\Settings\SettingsManager;
use FormsWebhookIntegrator\Webhook\RetryManager;

// ─── Classic Elementor bridge — unchanged behaviour ──────────────────────────

fwi_test('classic: successful submission posts the existing payload shape', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $handler = new FWI_Fake_Ajax_Handler();
    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], [
            'name'  => ['value' => 'John Doe'],
            'email' => ['value' => 'john@example.com'],
        ]),
        $handler
    );

    fwi_assert_same(1, count(fwi_post_calls()), 'exactly one webhook POST');

    $payload = fwi_post_payload();
    fwi_assert_same('Contact Form', $payload['form_name'], 'form_name in payload');
    fwi_assert_same('', $payload['form_id'], 'form_id empty when no override');
    fwi_assert_same('John Doe', $payload['submission_data']['name'], 'field forwarded');
    fwi_assert_same([], $handler->errors, 'no visitor-facing error');
    fwi_assert_same(true, $handler->is_success, 'submission stays successful');
    fwi_assert_same(1, count(fwi_log_rows()), 'request written to the analytics log');
});

fwi_test('classic: fields carry the record title as label; ids and submission_data unchanged', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], [
            'name'     => ['id' => 'name', 'title' => 'Full Name', 'value' => ' John <b>Doe</b> '],
            'email'    => ['id' => 'email', 'title' => 'Email Address', 'value' => 'john@example.com'],
            'services' => ['id' => 'services', 'title' => 'Services', 'value' => ['SEO', 'PPC']],
        ]),
        new FWI_Fake_Ajax_Handler()
    );

    $payload = fwi_post_payload();

    fwi_assert_same(
        ['name' => 'John Doe', 'email' => 'john@example.com', 'services' => ['SEO', 'PPC']],
        $payload['submission_data'],
        'submission_data still keyed by field ID with the same sanitised values'
    );
    fwi_assert_same([
        ['id' => 'name',     'label' => 'Full Name',     'value' => 'John Doe'],
        ['id' => 'email',    'label' => 'Email Address', 'value' => 'john@example.com'],
        ['id' => 'services', 'label' => 'Services',      'value' => ['SEO', 'PPC']],
    ], $payload['fields'], 'fields carry the field ID, the record title, and the value');
});

fwi_test('classic: a missing or unusable title falls back to an empty label', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], [
            'no_title'    => ['value' => 'a'],
            'null_title'  => ['title' => null, 'value' => 'b'],
            'empty_title' => ['title' => '', 'value' => 'c'],
            'array_title' => ['title' => ['x'], 'value' => 'd'],
        ]),
        new FWI_Fake_Ajax_Handler()
    );

    $payload = fwi_post_payload();

    fwi_assert_same(['no_title' => 'a', 'null_title' => 'b', 'empty_title' => 'c', 'array_title' => 'd'], $payload['submission_data'], 'values unchanged');
    fwi_assert_same(['', '', '', ''], array_column($payload['fields'], 'label'), 'every label is empty');
    fwi_assert_same(['no_title', 'null_title', 'empty_title', 'array_title'], array_column($payload['fields'], 'id'), 'field IDs preserved');
});

fwi_test('classic: a value shaped like a structured field stays a multi-value value', function (): void {
    // The bridge wraps every raw value, so the reserved structured shape never
    // applies to classic Elementor values: submission_data matches 2.x exactly.
    fwi_configure();
    fwi_queue_post(200);

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], [
            'odd' => ['title' => 'Odd', 'value' => ['id' => 'a', 'label' => 'b', 'value' => 'c']],
        ]),
        new FWI_Fake_Ajax_Handler()
    );

    $payload = fwi_post_payload();
    fwi_assert_same(['id' => 'a', 'label' => 'b', 'value' => 'c'], $payload['submission_data']['odd'], 'raw array kept whole');
    fwi_assert_same(['id' => 'odd', 'label' => 'Odd', 'value' => ['id' => 'a', 'label' => 'b', 'value' => 'c']], $payload['fields'][0], 'fields entry mirrors it');
});

fwi_test('classic: a sensitive label redacts the value under its field ID in the log', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], [
            'field_7c1a' => ['title' => 'Password', 'value' => 'classic-secret'],
        ]),
        new FWI_Fake_Ajax_Handler()
    );

    $logged = json_decode((string) fwi_log_rows()[0]['request_data'], true);
    fwi_assert_same('[REDACTED]', $logged['submission_data']['field_7c1a'], 'submission_data redacted via the label');
    fwi_assert_same('[REDACTED]', $logged['fields'][0]['value'], 'fields redacted');
    fwi_assert_same('classic-secret', fwi_post_payload()['submission_data']['field_7c1a'], 'outbound value intact');
});

fwi_test('classic: acceptance fields carry their acceptance text; other fields do not', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $handler = new FWI_Fake_Ajax_Handler();
    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(
            ['form_name' => 'Contact Form', 'form_fields' => [
                ['custom_id' => 'name', 'field_type' => 'text', 'field_label' => 'Name'],
                ['custom_id' => 'consent', 'field_type' => 'acceptance', 'field_label' => 'Consent',
                 'acceptance_text' => 'I agree to the <a href="/privacy">Privacy Policy</a>'],
                // A stale setting left over from a former acceptance field is ignored.
                ['custom_id' => 'stale', 'field_type' => 'text', 'acceptance_text' => 'Old wording'],
            ]],
            [
                'name'    => ['id' => 'name', 'type' => 'text', 'title' => 'Name', 'value' => 'John Doe'],
                'consent' => ['id' => 'consent', 'type' => 'acceptance', 'title' => 'Consent', 'value' => 'on'],
                'stale'   => ['id' => 'stale', 'type' => 'text', 'title' => 'Stale', 'value' => 'x'],
            ]
        ),
        $handler
    );

    $payload = fwi_post_payload();

    fwi_assert_same(['name' => 'John Doe', 'consent' => 'on', 'stale' => 'x'], $payload['submission_data'], 'submission_data unchanged');
    fwi_assert_same([
        ['id' => 'name',    'label' => 'Name',    'value' => 'John Doe'],
        ['id' => 'consent', 'label' => 'Consent', 'value' => 'on', 'acceptance_text' => 'I agree to the Privacy Policy'],
        ['id' => 'stale',   'label' => 'Stale',   'value' => 'x'],
    ], $payload['fields'], 'only the acceptance field gains acceptance_text, as plain text');
    fwi_assert_same([], $handler->errors, 'no visitor-facing error');
});

fwi_test('classic: an unticked acceptance still sends its text; blank or missing text leaves the key out', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(
            ['form_name' => 'Contact Form', 'form_fields' => [
                ['custom_id' => 'unticked', 'field_type' => 'acceptance', 'acceptance_text' => 'I agree'],
                ['custom_id' => 'blank', 'field_type' => 'acceptance', 'acceptance_text' => ''],
                ['custom_id' => 'not_string', 'field_type' => 'acceptance', 'acceptance_text' => ['I agree']],
                ['custom_id' => 'no_text', 'field_type' => 'acceptance'],
            ]],
            [
                'unticked'   => ['type' => 'acceptance', 'title' => 'A', 'value' => ''],
                'blank'      => ['type' => 'acceptance', 'title' => 'B', 'value' => 'on'],
                'not_string' => ['type' => 'acceptance', 'title' => 'C', 'value' => 'on'],
                'no_text'    => ['type' => 'acceptance', 'title' => 'D', 'value' => 'on'],
                'no_setting' => ['type' => 'acceptance', 'title' => 'E', 'value' => 'on'],
            ]
        ),
        new FWI_Fake_Ajax_Handler()
    );

    $fields = fwi_post_payload()['fields'];

    fwi_assert_same(['id' => 'unticked', 'label' => 'A', 'value' => '', 'acceptance_text' => 'I agree'], $fields[0], 'unticked box still reports the wording');
    foreach (array_slice($fields, 1) as $entry) {
        fwi_assert(!array_key_exists('acceptance_text', $entry), $entry['id'] . ': key left out');
    }
    fwi_assert_same(['on', 'on', 'on', 'on'], array_column(array_slice($fields, 1), 'value'), 'values unchanged');
});

fwi_test('classic: missing or malformed form_fields settings never break a submission', function (): void {
    foreach (['absent' => null, 'string' => 'garbage', 'odd items' => ['junk', ['field_type' => 'acceptance', 'acceptance_text' => 'No id'], ['custom_id' => ['x'], 'acceptance_text' => 'Bad id']]] as $case => $formFields) {
        fwi_reset();
        fwi_configure();
        fwi_queue_post(200);

        $settings = ['form_name' => 'Contact Form'];
        if ($formFields !== null) {
            $settings['form_fields'] = $formFields;
        }

        $handler = new FWI_Fake_Ajax_Handler();
        fwi_classic_bridge()->handleElementorSubmission(
            new FWI_Fake_Record($settings, ['consent' => ['type' => 'acceptance', 'title' => 'Consent', 'value' => 'on']]),
            $handler
        );

        fwi_assert_same(1, count(fwi_post_calls()), $case . ': webhook still posted');
        fwi_assert_same(
            [['id' => 'consent', 'label' => 'Consent', 'value' => 'on']],
            fwi_post_payload()['fields'],
            $case . ': no acceptance_text, everything else intact'
        );
        fwi_assert_same([], $handler->errors, $case . ': no visitor-facing error');
    }
});

fwi_test('classic: excluded form sends nothing and shows no error', function (): void {
    fwi_configure([SettingsManager::OPTION_EXCLUDED_FORMS => ['Contact Form']]);

    $handler = new FWI_Fake_Ajax_Handler();
    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], ['name' => ['value' => 'John']]),
        $handler
    );

    fwi_assert_same(0, count(fwi_post_calls()), 'nothing dispatched');
    fwi_assert_same([], $handler->errors, 'no error surfaced');
    fwi_assert_same(true, $handler->is_success, 'submission left successful');
});

fwi_test('classic: empty form name returns before dispatch', function (): void {
    fwi_configure();

    $handler = new FWI_Fake_Ajax_Handler();
    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => ''], ['name' => ['value' => 'John']]),
        $handler
    );

    fwi_assert_same(0, count(fwi_post_calls()), 'nothing dispatched');
});

fwi_test('classic: retry mode queues failures and hides the error', function (): void {
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'retry']);
    fwi_queue_post(500, 'server error');

    $handler = new FWI_Fake_Ajax_Handler();
    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], ['name' => ['value' => 'John']]),
        $handler
    );

    $retries = array_values(array_filter(fwi_cron_events(), fn($e) => $e['hook'] === RetryManager::HOOK));
    fwi_assert_same(1, count($retries), 'one retry scheduled');
    fwi_assert_same([], $handler->errors, 'visitor sees no error in retry mode');
    fwi_assert_same(true, $handler->is_success, 'submission reported successful');
});

fwi_test('classic: show_error mode surfaces the failure on the form', function (): void {
    fwi_configure([SettingsManager::OPTION_FAILURE_MODE => 'show_error']);
    fwi_queue_post(500, 'server error');

    $handler = new FWI_Fake_Ajax_Handler();
    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], ['name' => ['value' => 'John']]),
        $handler
    );

    fwi_assert_same(1, count($handler->errors), 'one error message added');
    fwi_assert_same(false, $handler->is_success, 'submission marked failed');
    fwi_assert_same(0, count(array_filter(fwi_cron_events(), fn($e) => $e['hook'] === RetryManager::HOOK)), 'no retry queued');
});

fwi_test('classic: page params come from HTTP_REFERER, per-form params win', function (): void {
    fwi_configure([
        SettingsManager::OPTION_INCLUDE_PAGE_PARAMS => true,
        SettingsManager::OPTION_FORM_OVERRIDES      => [
            'Contact Form' => [
                'query_params' => [['key' => 'utm_source', 'value' => 'per-form']],
                'headers'      => [['key' => 'X-Form', 'value' => 'contact']],
            ],
        ],
    ]);
    $_SERVER['HTTP_REFERER'] = 'https://example.test/contact/?utm_source=google&utm_medium=cpc';
    fwi_queue_post(200);

    fwi_classic_bridge()->handleElementorSubmission(
        new FWI_Fake_Record(['form_name' => 'Contact Form'], ['name' => ['value' => 'John']]),
        new FWI_Fake_Ajax_Handler()
    );

    $call = fwi_post_calls()[0];
    parse_str((string) parse_url($call['url'], PHP_URL_QUERY), $query);

    fwi_assert_same('per-form', $query['utm_source'], 'per-form param overrides the page param');
    fwi_assert_same('cpc', $query['utm_medium'], 'other page params passed through');
    fwi_assert_same('contact', $call['args']['headers']['X-Form'], 'per-form header applied');
});

fwi_test('classic: hook registration is still gated on the active flag', function (): void {
    fwi_configure([SettingsManager::OPTION_ACTIVE => false]);
    fwi_classic_bridge()->register();
    fwi_assert_same(0, fwi_hook_count('elementor_pro/forms/new_record'), 'not registered while inactive');

    fwi_reset();
    fwi_configure([SettingsManager::OPTION_ACTIVE => true]);
    fwi_classic_bridge()->register();
    fwi_assert_same(1, fwi_hook_count('elementor_pro/forms/new_record'), 'registered once when active');
});

// ─── Public API preserved ────────────────────────────────────────────────────

fwi_test('plugin wiring: one boot registers the classic, Atomic, and public hooks', function (): void {
    fwi_configure();

    // Plugin is a singleton whose init() runs once per request, so this is the
    // only test that boots it; everything the boot must wire is asserted here.
    fwi_boot_plugin();
    fwi_queue_post(200);

    fwi_assert(function_exists('fwi_submit_form'), 'fwi_submit_form() is defined');
    fwi_assert_same(1, fwi_hook_count('fwi_submission'), 'fwi_submission listener registered exactly once');
    fwi_assert_same(1, fwi_hook_count('elementor_pro/forms/new_record'), 'classic Elementor hook registered exactly once');
    fwi_assert_same(1, fwi_hook_count('elementor_pro/atomic_forms/actions/register'), 'Atomic action registration hook added once');
    fwi_assert_same(1, fwi_hook_count('elementor/atomic-widgets/controls'), 'Atomic editor controls filter added once');
    fwi_assert_same(1, fwi_hook_count('elementor_pro/atomic_forms/action_log_label'), 'Atomic action log label filter added once');
    fwi_assert_same(1, fwi_hook_count(FormsWebhookIntegrator\Webhook\RetryManager::HOOK), 'retry cron callback still registered');

    $result = fwi_submit_form(['form_name' => 'API Form', 'form_id' => 'api-1'], ['email' => 'a@b.test']);

    fwi_assert_same(true, $result->ok, 'fwi_submit_form reports success');
    fwi_assert_same('api-1', fwi_post_payload()['form_id'], 'caller form_id used as the payload fallback');

    fwi_queue_post(200);
    do_action('fwi_submission', ['form_name' => 'Hook Form', 'form_id' => 'hook-1'], ['email' => 'c@d.test']);
    fwi_assert_same(2, count(fwi_post_calls()), 'action hook dispatched a second submission');
});

// ─── Graceful degradation without Elementor Pro / Atomic Forms ───────────────

fwi_test('no Elementor: repeated register() does not duplicate callbacks', function (): void {
    fwi_configure();

    $bridge = fwi_atomic_bridge();
    $bridge->register();
    $bridge->register();

    fwi_assert_same(1, fwi_hook_count('elementor_pro/atomic_forms/actions/register'), 'no duplicate action hook');
    fwi_assert_same(1, fwi_hook_count('elementor/atomic-widgets/controls'), 'no duplicate controls filter');
});

fwi_test('no Elementor: action registration is skipped without fataling', function (): void {
    fwi_configure();

    $bridge = fwi_atomic_bridge();
    $bridge->register();

    // Fire the hook exactly as Elementor Pro would, plus a few hostile shapes.
    do_action('elementor_pro/atomic_forms/actions/register', 'ElementorPro\\Modules\\AtomicForm\\Actions\\Action_Runner');
    do_action('elementor_pro/atomic_forms/actions/register', null);
    do_action('elementor_pro/atomic_forms/actions/register', 12345);
    do_action('elementor_pro/atomic_forms/actions/register', new stdClass());
    do_action('elementor_pro/atomic_forms/actions/register');

    // The action class must not even be loaded — its parent class is missing,
    // so autoloading it would be a fatal error.
    fwi_assert(
        !in_array(FwiWebhookAction::class, get_declared_classes(), true),
        'FwiWebhookAction was not autoloaded while Action_Base is unavailable'
    );
});

fwi_test('no Elementor: controls filter is a pass-through', function (): void {
    fwi_configure();
    fwi_atomic_bridge()->register();

    $controls = ['unchanged'];
    fwi_assert_same($controls, apply_filters('elementor/atomic-widgets/controls', $controls, null), 'null element ignored');
    fwi_assert_same($controls, apply_filters('elementor/atomic-widgets/controls', $controls, new stdClass()), 'unknown element ignored');
    fwi_assert_same('not-an-array', apply_filters('elementor/atomic-widgets/controls', 'not-an-array', new stdClass()), 'non-array value returned as-is');
});

fwi_test('no Elementor: action log label filter only claims its own slug', function (): void {
    fwi_configure();
    fwi_atomic_bridge()->register();

    fwi_assert_same(
        'Forms Webhook Integrator',
        apply_filters('elementor_pro/atomic_forms/action_log_label', 'Fwi Webhook', ElementorAtomicFormsBridge::ACTION_SLUG),
        'own slug relabelled'
    );
    fwi_assert_same(
        'Webhook',
        apply_filters('elementor_pro/atomic_forms/action_log_label', 'Webhook', 'webhook'),
        "Elementor's native action label untouched"
    );
});

fwi_test('no Elementor: submission forwarding still works through the bridge', function (): void {
    fwi_configure();
    fwi_queue_post(200);

    $result = fwi_atomic_bridge()->handleAtomicSubmission(
        ['e1' => 'John'],
        fwi_atomic_context(['field_metadata' => ['e1' => ['label' => 'Name', 'type' => 'text']]])
    );

    fwi_assert_same(true, $result['ok'], 'delivery succeeded');
    fwi_assert_same('John', fwi_post_payload()['submission_data']['Name'], 'label used as the submission key');
});

// ─── Form discovery without Elementor loaded ─────────────────────────────────

fwi_test('discovery: finds classic and Atomic forms, with Atomic fallbacks', function (): void {
    fwi_configure();
    fwi_clear_elementor_data();

    fwi_seed_elementor_data(1, [
        [
            'elType'   => 'container',
            'elements' => [
                ['elType' => 'widget', 'widgetType' => 'form', 'settings' => ['form_name' => 'Classic Contact']],
                ['id' => 'aaa111', 'elType' => 'e-form', 'settings' => ['form-name' => ['$$type' => 'string', 'value' => 'Typed Atomic']], 'elements' => []],
                ['id' => 'bbb222', 'elType' => 'e-form', 'settings' => ['form-name' => 'Plain Atomic'], 'elements' => []],
                // No form-name at all: Elementor resolves the prop default.
                ['id' => 'ccc333', 'elType' => 'e-form', 'settings' => [], 'elements' => []],
                // Explicitly blank: Elementor falls back to the element id.
                ['id' => 'ddd444', 'elType' => 'e-form', 'settings' => ['form-name' => ['$$type' => 'string', 'value' => '']], 'elements' => []],
            ],
        ],
    ]);

    $forms = fwi_forms_helper()->getAllFormNames();

    foreach (['Classic Contact', 'Typed Atomic', 'Plain Atomic', 'Form', 'ddd444'] as $expected) {
        fwi_assert(in_array($expected, $forms, true), 'discovered "' . $expected . '" (got: ' . implode(', ', $forms) . ')');
    }

    fwi_assert_same(5, count($forms), 'no extra or duplicate entries');
});

fwi_test('discovery: Atomic field widgets are never listed as forms', function (): void {
    fwi_configure();
    fwi_clear_elementor_data();

    fwi_seed_elementor_data(2, [
        [
            'id'       => 'form1',
            'elType'   => 'e-form',
            'settings' => ['form-name' => 'Root Only'],
            'elements' => [
                ['id' => 'in1', 'elType' => 'widget', 'widgetType' => 'e-form-input', 'settings' => ['placeholder' => 'Name']],
                ['id' => 'cb1', 'elType' => 'widget', 'widgetType' => 'e-form-checkbox', 'settings' => []],
            ],
        ],
    ]);

    fwi_assert_same(['Root Only'], fwi_forms_helper()->getAllFormNames(), 'only the form root is listed');
});

fwi_test('discovery: malformed and non-form data is skipped safely', function (): void {
    fwi_configure();
    fwi_clear_elementor_data();

    fwi_seed_elementor_data(3, [
        'not-an-element',
        ['elType' => 'widget', 'widgetType' => 'form', 'settings' => ['form_name' => '']],
        ['elType' => 'e-form', 'settings' => ['form-name' => ['$$type' => 'string', 'value' => '']]], // no id either
        ['elType' => 'e-form', 'settings' => ['form-name' => ['$$type' => 'dynamic', 'value' => ['name' => 'post-title']]], 'id' => 'dyn1'],
    ]);

    fwi_assert_same(['dyn1'], fwi_forms_helper()->getAllFormNames(), 'unresolvable names fall back to the element id');
});

exit(fwi_run_tests('Suite: classic bridge, public API, and no-Elementor fallbacks'));
