<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Custom REST routes for the Laravel platform's inbound pushes.
 * /status is a Step 2/3 pre-connect check; /stock-update (Step 4) and
 * /order-status-update (Step 5) are WooCommerceApiService's two push
 * targets - stock corrections and fulfillment sync-back respectively.
 */
class Ecomm_Connector_Rest_Endpoints
{
    const API_NAMESPACE = 'ecomm-connector/v1';

    public static function init(): void
    {
        add_action('rest_api_init', [ __CLASS__, 'register_routes' ]);
    }

    public static function register_routes(): void
    {
        // Public and secret-free on purpose - the Laravel side calls this
        // BEFORE a connection/secret exists yet, to check the plugin is
        // installed and active before attempting the connect redirect.
        register_rest_route(self::API_NAMESPACE, '/status', [
            'methods' => 'GET',
            'callback' => [ __CLASS__, 'status' ],
            'permission_callback' => '__return_true',
        ]);

        register_rest_route(self::API_NAMESPACE, '/stock-update', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'update_stock' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);

        // Fulfillment sync-back (Step 5 spec §6) - WooCommerceApiService::
        // updateOrderStatus() POSTs here when a merchant marks an order
        // fulfilled in the inbox UI.
        register_rest_route(self::API_NAMESPACE, '/order-status-update', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'update_order_status' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);

        // Manage Sales Channel: publish/unpublish a mapped product -
        // WooCommerceApiService::updateProductStatus() POSTs here when a
        // merchant toggles this store's channel off/on for a product.
        register_rest_route(self::API_NAMESPACE, '/product-status-update', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'update_product_status' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);

        // Auto product mapping ack (new feature spec §4 step 4) -
        // ChannelProductSyncService calls this right after it matches a
        // product.created/product.updated event to an internal catalog
        // item by SKU.
        register_rest_route(self::API_NAMESPACE, '/product-mapping-ack', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'product_mapping_ack' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);

        // Reconciliation pull (Step 7 §1) - WooCommerceApiService::
        // pullStockLevels()/pullOrdersSince() call these. POST (not GET)
        // so the request body carrying the actual query (skus/since) is
        // what gets HMAC-signed, same as every other endpoint here.
        register_rest_route(self::API_NAMESPACE, '/reconcile/stock', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'reconcile_stock' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);

        register_rest_route(self::API_NAMESPACE, '/reconcile/orders', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'reconcile_orders' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);

        // Single-order pull (Order Inbox redesign spec §5's "Resync This
        // Order" row action) - WooCommerceApiService::pullOrder() calls
        // this rather than reconcile/orders, since a merchant fixing one
        // order they're already looking at shouldn't wait on (or risk
        // missing, if it falls outside the lookback window) a bulk pull.
        register_rest_route(self::API_NAMESPACE, '/reconcile/order', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'reconcile_order' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);

        // Catalog page-through for the initial import and full re-match.
        register_rest_route(self::API_NAMESPACE, '/reconcile/products', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'reconcile_products' ],
            'permission_callback' => [ Ecomm_Connector_Signature::class, 'verify_rest_request' ],
        ]);
    }

    public static function status(): \WP_REST_Response
    {
        return new \WP_REST_Response([
            'active' => true,
            'connected' => Ecomm_Connector_Connect_Page::is_connected(),
            'version' => defined('ECOMM_CONNECTOR_VERSION') ? ECOMM_CONNECTOR_VERSION : null,
        ], 200);
    }

    /**
     * Body: {sku, product_id, variant_id, quantity} - matched by SKU
     * first (falls back to product_id/variant_id), same identifier
     * priority the Laravel side uses to match inbound stock webhooks.
     * Sets stock directly to the given quantity - it's already the
     * corrected, floored-at-zero value the sync engine computed, not a
     * delta to apply.
     */
    public static function update_stock( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $sku = isset($params['sku']) ? sanitize_text_field($params['sku']) : '';
        $product_id = isset($params['product_id']) ? absint($params['product_id']) : 0;
        $variant_id = isset($params['variant_id']) ? absint($params['variant_id']) : 0;
        $quantity = isset($params['quantity']) ? (int) $params['quantity'] : null;

        if ($quantity === null) {
            return new \WP_REST_Response([ 'error' => 'quantity is required' ], 422);
        }

        $product = null;
        if (!empty($sku)) {
            $product_id_from_sku = wc_get_product_id_by_sku($sku);
            if ($product_id_from_sku) {
                $product = wc_get_product($product_id_from_sku);
            }
        }
        if (!$product && $variant_id) {
            $product = wc_get_product($variant_id);
        }
        // A variation that is gone must not end up as the stock of its parent.
        if (!$product && !$variant_id && $product_id) {
            $product = wc_get_product($product_id);
        }

        if (!$product) {
            return new \WP_REST_Response([ 'error' => 'product not found' ], 404);
        }

        if (get_option('woocommerce_manage_stock') === 'no') {
            return new \WP_REST_Response([ 'error' => __('Stock management is switched off in WooCommerce > Settings > Products > Inventory.', 'tijaraq') ], 409);
        }

        // wc_update_product_stock() fires woocommerce_product_set_stock/
        // woocommerce_variation_set_stock itself, which the plugin's own
        // Event_Hooks listens on - that event will report this exact
        // quantity back to Laravel, where the last_pushed_stock echo
        // guard (spec §5) recognizes it as our own write and stops it
        // from bouncing back out again.
        // Applied without reporting it back to TijaraQ (it sent it).
        Ecomm_Connector_Event_Hooks::without_events(function () use ( $product, $quantity ) {
            // Without its own "Manage stock" WooCommerce would ignore the
            // number without saying so; a variation says 'parent' when it
            // shares the number of the whole product.
            if ($product->get_manage_stock() !== true) {
                $product->set_manage_stock(true);
                $product->set_stock_quantity($quantity);
                $product->save();

                return;
            }

            wc_update_product_stock($product, $quantity, 'set');
        });

        return new \WP_REST_Response([ 'status' => 'ok' ], 200);
    }

    /**
     * Body: {order_id, status, tracking_number}. $status is a WooCommerce
     * order status slug ('completed', etc.) - the Laravel side already
     * translated its internal unified enum before sending it, this
     * handler just applies it as-is via update_status(), which itself
     * fires woocommerce_order_status_changed - the same echo-guard
     * reasoning as update_stock() above applies here for order status.
     */
    public static function update_order_status( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $order_id = isset($params['order_id']) ? absint($params['order_id']) : 0;
        $status = isset($params['status']) ? sanitize_text_field($params['status']) : '';
        $tracking_number = isset($params['tracking_number']) ? sanitize_text_field($params['tracking_number']) : '';

        if (!$order_id || $status === '') {
            return new \WP_REST_Response([ 'error' => 'order_id and status are required' ], 422);
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return new \WP_REST_Response([ 'error' => 'order not found' ], 404);
        }

        $tracking_company = isset($params['tracking_company']) ? sanitize_text_field($params['tracking_company']) : '';
        $tracking_url = isset($params['tracking_url']) ? esc_url_raw($params['tracking_url']) : '';

        if (!in_array('wc-' . $status, array_keys(wc_get_order_statuses()), true)) {
            return new \WP_REST_Response([ 'error' => 'unknown status' ], 422);
        }

        Ecomm_Connector_Event_Hooks::without_events(function () use ( $order, $status, $tracking_number, $tracking_company, $tracking_url ) {
            if ($tracking_number !== '') {
                $order->update_meta_data('_ecomm_connector_tracking_number', $tracking_number);
                $order->update_meta_data('_ecomm_connector_tracking_company', $tracking_company);
                $order->update_meta_data('_ecomm_connector_tracking_url', $tracking_url);

                // Visible to the customer (order emails / My Account).
                $note = $tracking_company !== ''
                    /* translators: 1: carrier, 2: tracking number */
                    ? sprintf(__('Shipped with %1$s. Tracking number: %2$s', 'tijaraq'), $tracking_company, $tracking_number)
                    /* translators: %s: tracking number */
                    : sprintf(__('Shipped. Tracking number: %s', 'tijaraq'), $tracking_number);
                if ($tracking_url !== '') {
                    $note .= ' - ' . $tracking_url;
                }
                $order->add_order_note($note, 1);
            }

            $order->update_status($status);
        });

        return new \WP_REST_Response([ 'status' => 'ok' ], 200);
    }

    /**
     * Manage Sales Channel. Body: {product_id, published}. Sets the post
     * status directly to 'publish'/'draft' rather than going through
     * $product->set_status()->save() with a stock-style event-loop
     * concern - wp_update_post() still fires woocommerce_update_product,
     * but that only re-triggers auto product mapping (idempotent, keyed
     * by external_product_id), not another status push, so no echo guard
     * is needed here the way update_stock()/update_order_status() need one.
     */
    public static function update_product_status( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $product_id = isset($params['product_id']) ? absint($params['product_id']) : 0;
        $published = isset($params['published']) ? (bool) $params['published'] : null;

        if (!$product_id || $published === null) {
            return new \WP_REST_Response([ 'error' => 'product_id and published are required' ], 422);
        }

        $product = wc_get_product($product_id);
        if (!$product) {
            return new \WP_REST_Response([ 'error' => 'product not found' ], 404);
        }

        wp_update_post([
            'ID' => $product_id,
            'post_status' => $published ? 'publish' : 'draft',
        ]);

        return new \WP_REST_Response([ 'status' => 'ok' ], 200);
    }

    /**
     * Product-mapping ack. Body: {product_id, variant_id, internal_*}, or
     * {product_id, variant_id, unlinked: true} to take it back. Sets a plain post meta
     * flag directly via update_post_meta() rather than
     * $product->update_meta_data()->save() - the latter would fire
     * woocommerce_update_product again, looping this ack straight back
     * through Event_Hooks::on_product_updated() into another mapping
     * event. A raw meta write triggers no such hook.
     */
    public static function product_mapping_ack( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $product_id = isset($params['product_id']) ? absint($params['product_id']) : 0;

        if (!$product_id) {
            return new \WP_REST_Response([ 'error' => 'product_id is required' ], 422);
        }

        if (!wc_get_product($product_id)) {
            return new \WP_REST_Response([ 'error' => 'product not found' ], 404);
        }

        // A variation keeps its own link.
        $variant_id = isset($params['variant_id']) ? absint($params['variant_id']) : 0;
        if ($variant_id) {
            if (get_post_type($variant_id) !== 'product_variation' || (int) wp_get_post_parent_id($variant_id) !== $product_id) {
                return new \WP_REST_Response([ 'error' => 'variation not found' ], 404);
            }
            $product_id = $variant_id;
        }

        if (!empty($params['unlinked'])) {
            foreach ([ '_ecomm_connector_synced', '_ecomm_connector_mapped_product_id', '_ecomm_connector_mapped_product_name', '_ecomm_connector_mapped_product_sku' ] as $key) {
                delete_post_meta($product_id, $key);
            }

            return new \WP_REST_Response([ 'status' => 'ok' ], 200);
        }

        update_post_meta($product_id, '_ecomm_connector_synced', true);

        // Manual mapping metabox tie-in (spec §3) - lets the metabox
        // render the "already mapped" state (or a suggested-match
        // banner) straight from post meta, no extra API call needed.
        // Optional fields: auto-map can call this before these were
        // added, and a future ack shape change shouldn't hard-fail.
        if (!empty($params['internal_product_id'])) {
            update_post_meta($product_id, '_ecomm_connector_mapped_product_id', absint($params['internal_product_id']));
        }
        if (isset($params['internal_product_name'])) {
            update_post_meta($product_id, '_ecomm_connector_mapped_product_name', sanitize_text_field($params['internal_product_name']));
        }
        if (isset($params['internal_product_sku'])) {
            update_post_meta($product_id, '_ecomm_connector_mapped_product_sku', sanitize_text_field($params['internal_product_sku']));
        }

        return new \WP_REST_Response([ 'status' => 'ok' ], 200);
    }

    /**
     * Reconciliation pull (Step 7 §1 step 1). Body: {skus: [...], items:
     * [{key, product_id, variant_id}]}. `items` finds products by their own
     * ids, so one without a SKU is found too; its answer is a number, or
     * null when WooCommerce does not count that product by itself. Only
     * SKUs that resolve to a real product come back - the Laravel side
     * treats a missing key as "couldn't confirm", not as zero stock, so
     * it skips rather than false-correcting on an unresolved SKU.
     */
    public static function reconcile_stock( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $skus = isset($params['skus']) && is_array($params['skus']) ? $params['skus'] : [];

        $stock = [];
        foreach ($skus as $sku) {
            $sku = sanitize_text_field($sku);
            if ($sku === '') {
                continue;
            }

            $product_id = wc_get_product_id_by_sku($sku);
            $product = $product_id ? wc_get_product($product_id) : false;
            if (!$product) {
                continue;
            }

            $stock[ $sku ] = (float) $product->get_stock_quantity();
        }

        $items = [];
        foreach (isset($params['items']) && is_array($params['items']) ? array_slice($params['items'], 0, 500) : [] as $item) {
            $key = isset($item['key']) ? sanitize_text_field($item['key']) : '';
            $id = !empty($item['variant_id']) ? absint($item['variant_id']) : absint($item['product_id'] ?? 0);
            $product = $key !== '' && $id ? wc_get_product($id) : false;
            if ($product) {
                $items[ $key ] = $product->get_manage_stock() === true ? (float) $product->get_stock_quantity() : null;
            }
        }

        // Objects, also when they are empty.
        return new \WP_REST_Response([ 'stock' => (object) $stock, 'items' => (object) $items ], 200);
    }

    /**
     * Reconciliation pull (Step 7 §1 step 3). Body: {since: ISO8601}.
     * Reuses Event_Hooks::build_order_payload() - same shape the plugin
     * already sends for order.created/order.status_changed, so the
     * Laravel-side OrderIngestionService needs no separate parsing path
     * for a pulled order vs a pushed one.
     */
    public static function reconcile_orders( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $since = isset($params['since']) ? sanitize_text_field($params['since']) : '';
        $page = isset($params['page']) ? max(1, absint($params['page'])) : 1;
        $per_page = isset($params['per_page']) ? min(100, max(1, absint($params['per_page']))) : 50;

        // Paged, oldest change first, so a busy store is read completely
        // instead of being cut off at a fixed limit.
        $args = [
            'limit' => $per_page,
            'page' => $page,
            'paginate' => true,
            'orderby' => 'modified',
            'order' => 'ASC',
            'type' => 'shop_order',
        ];
        if ($since !== '') {
            $args['date_modified'] = '>=' . strtotime($since);
        }

        $result = wc_get_orders($args);

        $orders = [];
        foreach ($result->orders as $order) {
            $orders[] = Ecomm_Connector_Event_Hooks::build_order_payload($order);
        }

        return new \WP_REST_Response([
            'orders' => $orders,
            'page' => $page,
            'total_pages' => (int) $result->max_num_pages,
            'has_more' => $page < (int) $result->max_num_pages,
        ], 200);
    }

    /**
     * Single-order pull. Body: {order_id}. Returns the same
     * build_order_payload() shape reconcile_orders() already uses -
     * one order, not a list.
     */
    public static function reconcile_order( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $order_id = isset($params['order_id']) ? absint($params['order_id']) : 0;

        if (!$order_id) {
            return new \WP_REST_Response([ 'error' => 'order_id is required' ], 422);
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return new \WP_REST_Response([ 'error' => 'order not found' ], 404);
        }

        return new \WP_REST_Response([ 'order' => Ecomm_Connector_Event_Hooks::build_order_payload($order) ], 200);
    }

    /**
     * Catalog page-through. Body: {page, per_page}. Same product shape as
     * the product.created/updated events (Ecomm_Connector_Event_Hooks::product_payload()).
     */
    public static function reconcile_products( \WP_REST_Request $request ): \WP_REST_Response
    {
        $params = $request->get_json_params();
        $page = isset($params['page']) ? max(1, absint($params['page'])) : 1;
        $per_page = isset($params['per_page']) ? min(100, max(1, absint($params['per_page']))) : 50;

        $result = wc_get_products([
            'type' => [ 'simple', 'variable' ],
            'status' => [ 'publish', 'draft', 'private', 'pending' ],
            'limit' => $per_page,
            'page' => $page,
            'paginate' => true,
            'orderby' => 'ID',
            'order' => 'ASC',
        ]);

        $products = [];
        foreach ($result->products as $product) {
            $products[] = Ecomm_Connector_Event_Hooks::product_payload($product);
        }

        return new \WP_REST_Response([
            'products' => $products,
            'page' => $page,
            'total_pages' => (int) $result->max_num_pages,
            'has_more' => $page < (int) $result->max_num_pages,
        ], 200);
    }
}
