<?php

require_once __DIR__.'/TestCase.php';

class SignatureTest extends TijaraQ_TestCase
{
    private function signedRequest(string $secret, string $route, string $body, ?int $ts = null, string $requestId = 'req-1', string $method = 'POST'): WP_REST_Request
    {
        $ts = $ts ?? time();

        return new WP_REST_Request($method, $route, [
            'x_ecomm_connector_timestamp' => (string) $ts,
            'x_ecomm_connector_event_id' => $requestId,
            'x_ecomm_connector_signature' => Ecomm_Connector_Signature::sign($secret, $ts, $method, $route, $requestId, $body),
        ], $body);
    }

    public function test_valid_request_passes_once_then_replay_is_rejected(): void
    {
        $secret = $this->connect();
        $request = $this->signedRequest($secret, '/ecomm-connector/v1/stock-update', '{"sku":"A","quantity":3}');

        $this->assertTrue(Ecomm_Connector_Signature::verify_rest_request($request));
        $this->assertFalse(Ecomm_Connector_Signature::verify_rest_request($request), 'identical request must not be accepted twice');
    }

    public function test_stale_timestamp_is_rejected(): void
    {
        $secret = $this->connect();

        $this->assertFalse(Ecomm_Connector_Signature::verify_rest_request($this->signedRequest($secret, '/ecomm-connector/v1/stock-update', '{}', time() - 600)));
    }

    public function test_signature_is_bound_to_route_and_body(): void
    {
        $secret = $this->connect();
        $request = $this->signedRequest($secret, '/ecomm-connector/v1/stock-update', '{"quantity":1}');

        $moved = new WP_REST_Request('POST', '/ecomm-connector/v1/order-status-update', [
            'x_ecomm_connector_timestamp' => $request->get_header('x_ecomm_connector_timestamp'),
            'x_ecomm_connector_event_id' => 'req-2',
            'x_ecomm_connector_signature' => $request->get_header('x_ecomm_connector_signature'),
        ], '{"quantity":1}');

        $this->assertFalse(Ecomm_Connector_Signature::verify_rest_request($moved));
    }

    public function test_wrong_secret_and_not_connected_are_rejected(): void
    {
        $this->connect();
        $this->assertFalse(Ecomm_Connector_Signature::verify_rest_request($this->signedRequest('some-other-secret', '/ecomm-connector/v1/stock-update', '{}')));

        $this->options = [];
        $this->assertFalse(Ecomm_Connector_Signature::verify_rest_request($this->signedRequest('x', '/ecomm-connector/v1/stock-update', '{}')));
    }

    /** Must stay byte-identical to TijaraQ\WooCommerce\Support\PluginSignature::sign(). */
    public function test_signature_format_matches_the_platform(): void
    {
        $expected = base64_encode(hash_hmac('sha256', "v2\n1700000000\nPOST\n/woocommerce/webhook\nevt-1\n{\"a\":1}", 'secret', true));

        $this->assertSame($expected, Ecomm_Connector_Signature::sign('secret', 1700000000, 'post', '/woocommerce/webhook', 'evt-1', '{"a":1}'));
    }

    public function test_secret_is_stored_encrypted(): void
    {
        $secret = $this->connect('plain-secret-value');

        $this->assertStringStartsWith('enc:', $this->options[Ecomm_Connector_Connect_Page::OPTION_SECRET]);
        $this->assertStringNotContainsString('plain-secret-value', $this->options[Ecomm_Connector_Connect_Page::OPTION_SECRET]);
        $this->assertSame($secret, Ecomm_Connector_Connect_Page::get_secret());
    }
}
