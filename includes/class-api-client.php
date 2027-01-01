<?php

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Signed server-to-server calls from this store to Tijaraq. The shared
 * secret only ever leaves this class inside an HMAC - never in a
 * response to the browser, never in a log line.
 */
class Ecomm_Connector_Api_Client
{
    /**
     * @param  string  $path  Relative to the Tijaraq WooCommerce API base, e.g. "catalog/search".
     * @param  string|null  $request_id  Reused for retries of the same event (Tijaraq dedupes on it).
     * @return array|WP_Error Decoded JSON body.
     */
    public static function request( string $method, string $path, array $params, ?string $request_id = null )
    {
        $secret = Ecomm_Connector_Connect_Page::get_secret();
        $webhook_url = (string) get_option(Ecomm_Connector_Connect_Page::OPTION_WEBHOOK_URL);

        if ($secret === '' || $webhook_url === '') {
            return new WP_Error('not_connected', __('This store is not connected to Tijaraq.', 'tijaraq'));
        }

        $url = $path === 'webhook' ? $webhook_url : self::base_url($webhook_url) . '/woocommerce/' . ltrim($path, '/');
        $method = strtoupper($method);
        $args = [ 'timeout' => 15, 'headers' => [ 'Accept' => 'application/json' ] ];

        if ($method === 'GET') {
            $query = http_build_query($params);
            $url .= $query !== '' ? '?' . $query : '';
            $args['headers'] += Ecomm_Connector_Signature::headers($secret, 'GET', $url, $query, $request_id);
            $response = wp_remote_get($url, $args);
        } else {
            $body = (string) wp_json_encode($params);
            $args['headers']['Content-Type'] = 'application/json';
            $args['headers'] += Ecomm_Connector_Signature::headers($secret, $method, $url, $body, $request_id);
            $args['body'] = $body;
            // Many hosts refuse PUT, PATCH and DELETE themselves. Tijaraq reads the real method, which is the signed one, from the header.
            $args['method'] = 'POST';
            if ($method !== 'POST') {
                $args['headers']['X-HTTP-Method-Override'] = $method;
            }
            $response = wp_remote_request($url, $args);
        }

        if (is_wp_error($response)) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);

        if ($status < 200 || $status >= 300) {
            $message = is_array($decoded) && ! empty($decoded['error'])
                ? (string) $decoded['error']
                /* translators: %d: HTTP status code */
                : sprintf(__('Tijaraq request failed (HTTP %d).', 'tijaraq'), $status);

            return new WP_Error('api_error', $message, [ 'status' => $status, 'code' => is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : '' ]);
        }

        return is_array($decoded) ? $decoded : [];
    }

    /** webhook_url is <base>/woocommerce/webhook; every other endpoint is a sibling. */
    private static function base_url( string $webhook_url ): string
    {
        return rtrim( (string) preg_replace('#/woocommerce/webhook/?$#', '', $webhook_url), '/');
    }
}
