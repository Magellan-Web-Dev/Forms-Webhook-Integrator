<?php
declare(strict_types=1);

namespace FormsWebhookIntegrator\Webhook;

if (!defined('ABSPATH')) exit;

/**
 * Computes and applies the optional HMAC request signature.
 *
 * When a signing secret applies to an endpoint, the request carries an
 * X-FWI-Signature header of the form 'sha256=<hex>': the lowercase hex
 * HMAC-SHA256 of the exact request body bytes, keyed with the secret. The
 * signature is always computed from the final encoded body that is sent, so a
 * receiver can recompute it over the raw bytes it received.
 *
 * The generated header is authoritative: while signing applies, any other
 * header whose name matches X-FWI-Signature case-insensitively (from global,
 * per-form, or caller-supplied headers, or a stale stored signature) is
 * removed first, so exactly one signature header is ever sent. When no secret
 * applies, headers are returned untouched, preserving custom-header behaviour
 * for unsigned delivery.
 *
 * Only the signature ever leaves this class: the secret is never added to
 * headers, payloads, URLs, or return values.
 */
final class RequestSigner
{
    /**
     * Request header that carries the signature.
     */
    public const HEADER = 'X-FWI-Signature';

    /**
     * Prefix identifying the algorithm in the header value.
     */
    public const PREFIX = 'sha256=';

    /**
     * Returns the header value for a body signed with a secret.
     *
     * @param string $body   The exact request body bytes that will be sent.
     * @param string $secret A non-empty signing secret.
     *
     * @return string 'sha256=' followed by 64 lowercase hex characters.
     */
    public static function signature(string $body, string $secret): string
    {
        return self::PREFIX . hash_hmac('sha256', $body, $secret);
    }

    /**
     * Signs a request: removes any header that collides with the signature
     * header (case-insensitive) and adds the generated signature.
     *
     * Returns the headers unchanged when $secret is empty, so unsigned
     * delivery keeps every custom header exactly as configured.
     *
     * @param array<int|string, mixed> $headers Headers that will be sent.
     * @param string                   $body    The exact request body bytes that will be sent.
     * @param string                   $secret  The effective signing secret, or '' for none.
     *
     * @return array<int|string, mixed>
     */
    public static function sign(array $headers, string $body, string $secret): array
    {
        if ($secret === '') {
            return $headers;
        }

        $headers = self::withoutSignatureHeader($headers);
        $headers[self::HEADER] = self::signature($body, $secret);

        return $headers;
    }

    /**
     * Removes every header whose name is X-FWI-Signature in any letter case
     * (surrounding whitespace ignored).
     *
     * @param array<int|string, mixed> $headers
     *
     * @return array<int|string, mixed>
     */
    public static function withoutSignatureHeader(array $headers): array
    {
        foreach (array_keys($headers) as $name) {
            if (self::isSignatureHeader((string) $name)) {
                unset($headers[$name]);
            }
        }

        return $headers;
    }

    /**
     * Whether a header name refers to the signature header.
     *
     * @param string $name Header name as supplied.
     *
     * @return bool
     */
    public static function isSignatureHeader(string $name): bool
    {
        return strcasecmp(trim($name), self::HEADER) === 0;
    }
}
