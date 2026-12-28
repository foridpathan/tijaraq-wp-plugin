<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Request signing shared by every call between this plugin and TijaraQ,
 * in both directions (must match TijaraQ\WooCommerce\Support\PluginSignature).
 *
 * The signature covers a timestamp, the HTTP method, the request path,
 * a unique request id and the body, so a captured request can't be
 * replayed later (±5 min window), replayed twice inside the window
 * (request id remembered), or re-pointed at a different endpoint.
 */
class Ecomm_Connector_Signature
{
    const HEADER_SIGNATURE = 'X-Ecomm-Connector-Signature';

    const HEADER_TIMESTAMP = 'X-Ecomm-Connector-Timestamp';

    const HEADER_REQUEST_ID = 'X-Ecomm-Connector-Event-Id';

    const MAX_SKEW_SECONDS = 300;

    public static function sign( string $secret, int $timestamp, string $method, string $path, string $request_id, string $body ): string
    {
        $payload = implode("\n", [ 'v2', $timestamp, strtoupper($method), $path, $request_id, $body ]);

        return base64_encode(hash_hmac('sha256', $payload, $secret, true)); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- HMAC signature / ciphertext encoding.
    }

    /**
     * Headers for an outbound request to $url.
     *
     * @return array<string, string>
     */
    public static function headers( string $secret, string $method, string $url, string $body, ?string $request_id = null ): array
    {
        $timestamp = time();
        $request_id = $request_id ?: wp_generate_uuid4();
        $path = (string) wp_parse_url($url, PHP_URL_PATH);

        return [
            self::HEADER_TIMESTAMP => (string) $timestamp,
            self::HEADER_REQUEST_ID => $request_id,
            self::HEADER_SIGNATURE => self::sign($secret, $timestamp, $method, $path, $request_id, $body),
            'X-Ecomm-Connector-Site-Url' => home_url(),
        ];
    }

    /**
     * permission_callback for inbound REST routes. TijaraQ signs the
     * logical route (e.g. /ecomm-connector/v1/stock-update), which is the
     * same whether the site uses pretty permalinks or ?rest_route=.
     */
    public static function verify_rest_request( WP_REST_Request $request ): bool
    {
        $secret = Ecomm_Connector_Connect_Page::get_secret();
        if ($secret === '') {
            return false;
        }

        $timestamp = (int) $request->get_header('x_ecomm_connector_timestamp');
        $request_id = (string) $request->get_header('x_ecomm_connector_event_id');
        $signature = (string) $request->get_header('x_ecomm_connector_signature');

        if ($timestamp <= 0 || $request_id === '' || $signature === '' || strlen($request_id) > 64) {
            return false;
        }

        if (abs(time() - $timestamp) > self::MAX_SKEW_SECONDS) {
            return false;
        }

        $expected = self::sign($secret, $timestamp, $request->get_method(), $request->get_route(), $request_id, $request->get_body());
        if (! hash_equals($expected, $signature)) {
            return false;
        }

        // Replay inside the window: remember each (request id, timestamp)
        // pair a little longer than the window itself.
        $seen_key = 'ecomm_connector_seen_' . md5($request_id . '|' . $timestamp);
        if (get_transient($seen_key)) {
            return false;
        }
        set_transient($seen_key, 1, self::MAX_SKEW_SECONDS * 2);

        return true;
    }
}
