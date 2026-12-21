<?php
declare(strict_types=1);

namespace FormsWebhookIntegrator\Webhook;

if (!defined('ABSPATH')) exit;

use FormsWebhookIntegrator\Settings\SettingsManager;

/**
 * Sends a lightweight connectivity test POST to the configured webhook endpoint.
 *
 * The test payload is {"msg": "Webhook submission test", "url": <home URL>}.
 * Custom HTTP headers from saved settings are included. When a signing secret
 * applies, the request is signed exactly like a form submission (see
 * RequestSigner), so a receiver's signature check can be verified before
 * going live. The outcome is persisted via SettingsManager so the settings
 * page can display the last-known test status on every visit.
 */
final class WebhookTester
{
    /**
     * @param SettingsManager $settings Used to read the URL, query params,
     *                                  custom headers, and signing secrets,
     *                                  and to persist the result.
     */
    public function __construct(
        private readonly SettingsManager $settings
    ) {}

    /**
     * Performs a test POST to the given URL and saves the outcome per webhook index.
     *
     * Uses any custom headers currently saved in settings. Considers HTTP 200,
     * 201, 202, and 204 as success; any transport error or other code is a failure.
     *
     * Signing follows the normal precedence — the endpoint's own secret, else
     * the shared secret, else unsigned. The Test Webhook button passes the
     * secrets currently typed on the settings page (saved or not) so the
     * test reflects exactly what is on screen; a null secret argument falls
     * back to the saved value (for the endpoint, the one saved at
     * $webhookIndex). Secrets are never included in the result or the stored
     * test outcome — only which source signed the request.
     *
     * @param string|null $url            Override the URL to test. When null, uses the
     *                                    saved URL for the given webhook index.
     * @param int         $webhookIndex   0-based index into the webhooks array; used to
     *                                    persist the result to the correct slot.
     * @param string|null $endpointSecret The endpoint's own signing secret to use, '' for
     *                                    none, or null to use the saved one.
     * @param string|null $sharedSecret   The shared signing secret to use, '' for none,
     *                                    or null to use the saved one.
     *
     * @return array{success: bool, message: string, signing: string} signing is one of
     *                                    SettingsManager::SIGNING_SOURCE_*.
     */
    public function test(
        ?string $url = null,
        int $webhookIndex = 0,
        ?string $endpointSecret = null,
        ?string $sharedSecret = null
    ): array {
        $savedWebhook = $this->settings->getWebhooks()[$webhookIndex] ?? null;

        if ($url === null) {
            $url = $savedWebhook !== null ? $this->settings->buildWebhookUrlForWebhook($savedWebhook) : '';
        }

        if (empty($url)) {
            return [
                'success' => false,
                'message' => 'No webhook URL configured.',
                'signing' => SettingsManager::SIGNING_SOURCE_NONE,
            ];
        }

        $headers = ['Content-Type' => 'application/json'];

        foreach ($this->settings->getWebhookHeaders() as $header) {
            if (!empty($header['key'])) {
                $headers[$header['key']] = $header['value'];
            }
        }

        $signing = SettingsManager::resolveSigningSecret(
            $endpointSecret ?? ($savedWebhook !== null ? $this->settings->getWebhookSigningSecret($savedWebhook) : ''),
            $sharedSecret ?? $this->settings->getSigningSecret()
        );

        // Encode first, then sign those exact bytes and send them unchanged.
        $body    = (string) wp_json_encode(['msg' => 'Webhook submission test', 'url' => home_url()]);
        $headers = RequestSigner::sign($headers, $body, $signing['secret']);

        $response = wp_safe_remote_post($url, [
            'body'    => $body,
            'headers' => $headers,
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            $result = [
                'success' => false,
                'message' => $response->get_error_message(),
            ];
        } else {
            $code    = (int) wp_remote_retrieve_response_code($response);
            $success = in_array($code, [200, 201, 202, 204], true);
            $result  = [
                'success' => $success,
                'message' => 'HTTP ' . $code . ($success ? ' — Test passed.' : ' — Test failed.'),
            ];
        }

        $note = self::signingNote($signing['source']);
        if ($note !== '') {
            $result['message'] = rtrim($result['message']) . ' ' . $note;
        }

        $result['signing'] = $signing['source'];

        $this->settings->saveWebhookTestResult(
            webhookIndex: $webhookIndex,
            success: $result['success'],
            message: $result['message'],
            testedUrl: $url
        );

        return $result;
    }

    /**
     * Describes which secret signed a test request, for the result message.
     * Unsigned tests keep the pre-3.1.0 message unchanged.
     *
     * @param string $source One of SettingsManager::SIGNING_SOURCE_*.
     *
     * @return string
     */
    private static function signingNote(string $source): string
    {
        return match ($source) {
            SettingsManager::SIGNING_SOURCE_ENDPOINT => 'Signed with this webhook\'s own secret.',
            SettingsManager::SIGNING_SOURCE_SHARED   => 'Signed with the shared signing secret.',
            default                                  => '',
        };
    }
}
