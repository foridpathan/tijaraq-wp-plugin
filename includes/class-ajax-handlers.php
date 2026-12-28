<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * admin-ajax bridge between wp-admin screens and the TijaraQ channel API.
 * Browser → admin-ajax (nonce + capability) → signed server-to-server call
 * (Ecomm_Connector_Api_Client). The shared secret never reaches the browser.
 */
// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- every handler calls self::guard() (check_ajax_referer + capability) first.
class Ecomm_Connector_Ajax_Handlers
{
    const NONCE_ACTION = 'ecomm_connector_mapping';

    public static function init(): void
    {
        foreach ([ 'mapping_state', 'search_products', 'map_product', 'mapping_action', 'retry_order', 'retry_event' ] as $action) {
            add_action('wp_ajax_ecomm_connector_' . $action, [ __CLASS__, $action ]);
        }
    }

    private static function guard(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error([ 'message' => __('Permission denied.', 'tijaraq') ], 403);
        }
    }

    private static function respond( $result ): void
    {
        if (is_wp_error($result)) {
            wp_send_json_error([ 'message' => $result->get_error_message() ], 502);
        }

        wp_send_json_success($result['data'] ?? $result);
    }

    /** Mapping rows of one product (all its variations). */
    public static function mapping_state(): void
    {
        self::guard();
        $product_id = isset($_GET['product_id']) ? absint($_GET['product_id']) : 0;

        self::respond(Ecomm_Connector_Api_Client::request('GET', 'mappings', [ 'external_product_id' => (string) $product_id ]));
    }

    public static function search_products(): void
    {
        self::guard();
        $query = isset($_GET['q']) ? sanitize_text_field(wp_unslash($_GET['q'])) : '';
        if (mb_strlen($query) < 2) {
            wp_send_json_success([]);
        }

        self::respond(Ecomm_Connector_Api_Client::request('GET', 'catalog/search', [ 'q' => $query ]));
    }

    public static function map_product(): void
    {
        self::guard();
        $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
        $variation_id = isset($_POST['variation_id']) ? absint($_POST['variation_id']) : 0;
        $tijaraq_product = isset($_POST['tijaraq_product_id']) ? absint($_POST['tijaraq_product_id']) : 0;
        $tijaraq_variant = isset($_POST['tijaraq_variant_id']) ? absint($_POST['tijaraq_variant_id']) : 0;

        $wc_product = wc_get_product($variation_id ?: $product_id);
        if (!$wc_product || !$tijaraq_product) {
            wp_send_json_error([ 'message' => __('Missing product selection.', 'tijaraq') ], 422);
        }

        self::respond(Ecomm_Connector_Api_Client::request('POST', 'mappings', [
            'external_product_id' => (string) $product_id,
            'external_variant_id' => $variation_id ? (string) $variation_id : null,
            'external_sku' => $wc_product->get_sku(),
            'external_title' => $wc_product->get_name(),
            'product_id' => $tijaraq_product,
            'variant_id' => $tijaraq_variant ?: null,
        ]));
    }

    /** confirm | reject | ignore | unmap one mapping row. */
    public static function mapping_action(): void
    {
        self::guard();
        $mapping_id = isset($_POST['mapping_id']) ? absint($_POST['mapping_id']) : 0;
        $op = isset($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '';

        if (!$mapping_id || !in_array($op, [ 'confirm', 'reject', 'ignore', 'unmap' ], true)) {
            wp_send_json_error([ 'message' => __('Invalid request.', 'tijaraq') ], 422);
        }

        $result = $op === 'unmap'
            ? Ecomm_Connector_Api_Client::request('DELETE', 'mappings/' . $mapping_id, [])
            : Ecomm_Connector_Api_Client::request('POST', 'mappings/' . $mapping_id . '/' . $op, []);

        self::respond($result);
    }

    public static function retry_order(): void
    {
        self::guard();
        $order_id = isset($_POST['order_id']) ? absint($_POST['order_id']) : 0;
        if (!$order_id) {
            wp_send_json_error([ 'message' => __('Invalid request.', 'tijaraq') ], 422);
        }

        delete_transient('ecomm_connector_order_status_' . $order_id);
        $result = Ecomm_Connector_Api_Client::request('POST', 'orders/' . $order_id . '/retry', []);

        // TijaraQ never received this order: send it again from here.
        if (is_wp_error($result) && (int) ( $result->get_error_data()['status'] ?? 0 ) === 404) {
            Ecomm_Connector_Event_Hooks::on_new_order($order_id);
            wp_send_json_success([ 'queued' => true ]);
        }

        self::respond($result);
    }

    /** Re-queue a dead-lettered outbound event from the sync log. */
    public static function retry_event(): void
    {
        self::guard();
        $event_id = isset($_POST['event_id']) ? sanitize_text_field(wp_unslash($_POST['event_id'])) : '';

        if ($event_id === '' || !Ecomm_Connector_Event_Sender::retry($event_id)) {
            wp_send_json_error([ 'message' => __('This event cannot be retried.', 'tijaraq') ], 422);
        }

        wp_send_json_success([ 'queued' => true ]);
    }
}
