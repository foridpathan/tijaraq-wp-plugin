<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hooks directly into WC actions (spec §2) - deliberately bypasses
 * wc_webhooks entirely, per the integration decision in §0/CLAUDE.md.
 */
class Ecomm_Connector_Event_Hooks
{
    /**
     * True while this plugin applies a change that came FROM TijaraQ
     * (inbound stock/status update) - those writes are not reported back,
     * so they can't loop. TijaraQ keeps its own echo guard as well.
     */
    private static $suppressed = false;

    /** Product events wait this long and collapse into one per product. */
    const PRODUCT_DEBOUNCE_SECONDS = 15;

    public static function without_events( callable $callback )
    {
        $previous = self::$suppressed;
        self::$suppressed = true;
        try {
            return $callback();
        } finally {
            self::$suppressed = $previous;
        }
    }

    public static function init(): void
    {
        add_action('ecomm_connector_product_event', [ __CLASS__, 'send_debounced_product_event' ], 10, 2);
        add_action('wp_trash_post', [ __CLASS__, 'on_product_trashed' ]);
        add_action('before_delete_post', [ __CLASS__, 'on_product_trashed' ]);
        add_action('woocommerce_order_refunded', [ __CLASS__, 'on_order_refunded' ], 10, 2);

        add_action('woocommerce_product_set_stock', [ __CLASS__, 'on_product_stock_changed' ]);
        add_action('woocommerce_variation_set_stock', [ __CLASS__, 'on_variation_stock_changed' ]);
        add_action('woocommerce_new_order', [ __CLASS__, 'on_new_order' ]);
        add_action('woocommerce_order_status_changed', [ __CLASS__, 'on_order_status_changed' ], 10, 4);

        // Auto product mapping on save (new feature) - WooCommerce fires
        // exactly one of these per save (create vs update), never both,
        // so there's no double-dispatch to guard against here the way
        // the echo-guard patterns above exist for.
        add_action( 'woocommerce_new_product', [ __CLASS__, 'on_product_created' ] );
        add_action( 'woocommerce_update_product', [ __CLASS__, 'on_product_updated' ] );
    }

    public static function on_product_stock_changed( $product ): void
    {
        if (!is_a($product, 'WC_Product')) {
            $product = wc_get_product($product);
        }
        if (!$product) {
            return;
        }

        self::dispatch('product.stock_updated', [
            'product_id' => $product->get_id(),
            'sku' => $product->get_sku(),
            'stock_quantity' => $product->get_stock_quantity(),
            'stock_status' => $product->get_stock_status(),
        ]);
    }

    public static function on_variation_stock_changed( $variation ): void
    {
        if (!is_a($variation, 'WC_Product_Variation')) {
            $variation = wc_get_product($variation);
        }
        if (!$variation) {
            return;
        }

        self::dispatch('variation.stock_updated', [
            'variation_id' => $variation->get_id(),
            'parent_id' => $variation->get_parent_id(),
            'sku' => $variation->get_sku(),
            'stock_quantity' => $variation->get_stock_quantity(),
            'stock_status' => $variation->get_stock_status(),
        ]);
    }

    public static function on_product_created( $product_id ): void
    {
        self::schedule_product_event('product.created', (int) $product_id);
    }

    public static function on_product_updated( $product_id ): void
    {
        self::schedule_product_event('product.updated', (int) $product_id);
    }

    /**
     * A single save (or a bulk edit of hundreds of products) fires the
     * update hook several times per product. One delayed action per
     * (event, product) is queued; the payload is built when it runs, so
     * it always carries the final saved state.
     */
    private static function schedule_product_event( string $event_type, int $product_id ): void
    {
        if (self::$suppressed || $product_id <= 0) {
            return;
        }

        $args = [ 'event_type' => $event_type, 'product_id' => $product_id ];
        if (as_has_scheduled_action('ecomm_connector_product_event', $args, ECOMM_CONNECTOR_AS_GROUP)) {
            return;
        }

        as_schedule_single_action(time() + self::PRODUCT_DEBOUNCE_SECONDS, 'ecomm_connector_product_event', $args, ECOMM_CONNECTOR_AS_GROUP);
    }

    public static function send_debounced_product_event( $event_type, $product_id ): void
    {
        self::dispatch_product_event( (string) $event_type, (int) $product_id);
    }

    /** Trash and permanent delete of a product or variation. */
    public static function on_product_trashed( $post_id ): void
    {
        $post_type = get_post_type($post_id);
        if (!in_array($post_type, [ 'product', 'product_variation' ], true)) {
            return;
        }

        // A deleted variation is reported with its parent. TijaraQ then
        // forgets that variation only.
        $is_variation = $post_type === 'product_variation';
        self::dispatch('product.deleted', [
            'id' => $is_variation ? (int) wp_get_post_parent_id($post_id) : (int) $post_id,
            'product_id' => $is_variation ? (int) wp_get_post_parent_id($post_id) : (int) $post_id,
            'variation_id' => $is_variation ? (int) $post_id : null,
        ]);
    }

    /**
     * Full and partial refunds. Each refund line points at the original
     * order line (TijaraQ matches it by line_item_id).
     */
    public static function on_order_refunded( $order_id, $refund_id ): void
    {
        $order = wc_get_order($order_id);
        $refund = wc_get_order($refund_id);
        if (!$order || !$refund) {
            return;
        }

        $lines = [];
        foreach ($refund->get_items() as $refund_item) {
            $original_id = (int) $refund_item->get_meta('_refunded_item_id');
            if (!$original_id) {
                continue;
            }

            $original = $order->get_item($original_id);
            $lines[] = [
                'line_item_id' => $original_id,
                'quantity' => abs( (float) $refund_item->get_quantity()),
                'restock' => $original ? (float) $original->get_meta('_restock_refunded_items') > 0 : false,
            ];
        }

        self::dispatch('order.refunded', [
            'order_id' => $order->get_id(),
            'refund_id' => $refund->get_id(),
            'amount' => (float) $refund->get_amount(),
            'reason' => $refund->get_reason(),
            'lines' => $lines,
            'order' => self::build_order_payload($order),
        ]);
    }

    /**
     * Shared by both product hooks. Sends {product_id, sku, title,
     * price, stock_quantity, type, variations} through the same
     * dispatch() pipeline as every other event.
     *
     * Variable products are no longer skipped (Product Variants feature -
     * this is the "variations are a follow-up" this file's own comment
     * used to point at). Each variation is sent as its own entry in
     * `variations` ({variation_id, sku, price, stock_quantity}) since a
     * variable product has per-variation SKUs, not one at the product
     * level - the Laravel side maps each variation independently rather
     * than trying to collapse them into the single sku/stock_quantity
     * fields this payload still carries for simple products.
     */
    private static function dispatch_product_event( string $event_type, int $product_id ): void
    {
        $product = wc_get_product($product_id);
        if (!$product) {
            return;
        }

        if (!in_array($product->get_type(), [ 'simple', 'variable' ], true)) {
            return;
        }

        self::dispatch($event_type, self::product_payload($product));
    }

    /** Shared by product events and the reconcile/products page-through. */
    public static function product_payload( $product ): array
    {
        $type = $product->get_type();

        $variations = [];
        if ($type === 'variable' && method_exists($product, 'get_children')) {
            foreach ($product->get_children() as $variation_id) {
                $variation = wc_get_product($variation_id);
                if (!$variation) {
                    continue;
                }

                $variations[] = [
                    'variation_id' => $variation->get_id(),
                    'sku' => $variation->get_sku(),
                    'barcode' => (string) $variation->get_meta('_global_unique_id'),
                    'label' => wc_get_formatted_variation($variation, true, false, false),
                    'price' => $variation->get_price(),
                    'stock_quantity' => $variation->get_stock_quantity(),
                    'options' => self::variation_options($variation, $product),
                ] + self::product_details($variation);
            }
        }

        $image_id = $product->get_image_id();

        return [
            'product_id' => $product->get_id(),
            'sku' => $product->get_sku(),
            'title' => $product->get_name(),
            'price' => $product->get_price(),
            'stock_quantity' => $product->get_stock_quantity(),
            'type' => $type,
            'status' => $product->get_status(),
            'barcode' => (string) $product->get_meta('_global_unique_id'),
            'image' => $image_id ? wp_get_attachment_image_url($image_id, 'medium_large') : null,
            'description' => $product->get_description() !== '' ? $product->get_description() : $product->get_short_description(),
            'category' => self::category_name($product->get_id()),
            'brand' => self::first_term($product->get_id(), 'product_brand'),
            'variations' => $variations,
        ] + self::product_details($product);
    }

    /**
     * What TijaraQ needs to make a product out of this one.
     *
     * `manage_stock` is true, false, or 'parent' for a variation that
     * shares the number of the whole product: then stock_quantity is not
     * the number of this variation.
     */
    private static function product_details( $product ): array
    {
        $weight = $product->get_weight();

        return [
            'manage_stock' => $product->get_manage_stock(),
            'regular_price' => $product->get_regular_price(),
            'weight_grams' => is_numeric($weight) ? (int) round(wc_get_weight( (float) $weight, 'g')) : null,
            'cost' => self::cost($product),
        ];
    }

    /** WooCommerce's own cost of goods, or the one of the two common plugins for it. */
    private static function cost( $product ): ?string
    {
        $cost = method_exists($product, 'get_cogs_value') ? $product->get_cogs_value() : null;
        foreach ([ '_wc_cog_cost', '_alg_wc_cog_cost' ] as $key) {
            if (!is_numeric($cost)) {
                $cost = $product->get_meta($key);
            }
        }

        return is_numeric($cost) && $cost > 0 ? (string) $cost : null;
    }

    /** [{name: "Size", value: "M"}], with the names customers see. */
    private static function variation_options( $variation, $product ): array
    {
        $options = [];
        foreach ($variation->get_attributes() as $name => $value) {
            $term = $value !== '' && taxonomy_exists($name) ? get_term_by('slug', $value, $name) : false;
            $options[] = [
                'name' => wc_attribute_label($name, $product),
                'value' => $term ? $term->name : $value,
            ];
        }

        return $options;
    }

    /** The first category that is not the default "Uncategorized" one. */
    private static function category_name( int $product_id ): ?string
    {
        return self::first_term($product_id, 'product_cat', (int) get_option('default_product_cat', 0));
    }

    private static function first_term( int $product_id, string $taxonomy, int $except = 0 ): ?string
    {
        $terms = taxonomy_exists($taxonomy) ? get_the_terms($product_id, $taxonomy) : false;
        foreach (is_array($terms) ? $terms : [] as $term) {
            if ( (int) $term->term_id !== $except) {
                return html_entity_decode($term->name, ENT_QUOTES, 'UTF-8');
            }
        }

        return null;
    }

    public static function on_new_order( $order_id ): void
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        self::dispatch('order.created', self::build_order_payload($order));
    }

    public static function on_order_status_changed( $order_id, $from_status, $to_status, $order ): void
    {
        if (!is_a($order, 'WC_Order')) {
            $order = wc_get_order($order_id);
        }
        if (!$order) {
            return;
        }

        $payload = self::build_order_payload($order);
        $payload['from_status'] = $from_status;
        $payload['to_status'] = $to_status;

        self::dispatch('order.status_changed', $payload);
    }

    /**
     * Shared by both order events - the Laravel-side OrderIngestionService
     * (Step 5, extended for the Order Detail panel's billing/shipping
     * expansion) needs order_number/customer_name/customer_email/total/
     * currency/date_created/line_items with per-item unit_price and a
     * stable external_line_item_id, not just {order_id, line_items:
     * [{sku,quantity}]} (the original Step 3/4 scaffold, which only had
     * enough for the stock-decrement guard, nothing to actually populate
     * an order record with).
     *
     * Public (not private) so Ecomm_Connector_Rest_Endpoints::reconcile_orders()
     * (Step 7) can reuse it for pulled orders too - one payload shape for
     * both the push and pull paths, not two.
     */
    public static function build_order_payload( $order ): array
    {
        $line_items = [];
        foreach ($order->get_items() as $item_id => $item) {
            $product = $item->get_product();
            $quantity = $item->get_quantity();

            // For a variation line item, get_product() returns a
            // WC_Product_Variation whose own get_id() is the VARIATION's
            // post id, not the parent product's - get_parent_id() is what
            // actually matches the product_id a product.created/updated
            // event carries for that same item (see
            // dispatch_product_event above). Sending both separately
            // (rather than only the variation id, which is what this
            // used to send unconditionally) is what lets the Laravel side
            // match a variable-product order line to the same
            // ChannelProductMapping row auto-mapping produces, instead of
            // never finding one - a mapping created either way lands on
            // the same (product_id, variation_id) pair.
            $is_variation = $product && $product->get_type() === 'variation';
            $parent_id = $is_variation ? $product->get_parent_id() : ( $product ? $product->get_id() : null );
            $variation_id = $is_variation ? $product->get_id() : null;

            $image_id = $product ? $product->get_image_id() : 0;

            $line_items[] = [
                'line_item_id' => $item_id,
                'product_id' => $parent_id,
                'variation_id' => $variation_id,
                'sku' => $product ? $product->get_sku() : '',
                'name' => $item->get_name(),
                'image' => $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : null,
                'quantity' => $quantity,
                'unit_price' => $quantity > 0 ? round($item->get_total() / $quantity, 6) : 0,
            ];
        }

        $date_created = $order->get_date_created();
        $date_paid = $order->get_date_paid();

        // WooCommerce's own get_address() already returns exactly the
        // shape (first_name/last_name/company/address_1/address_2/city/
        // state/postcode/country/phone/email) the Laravel side's
        // canonical address format uses - no remapping needed here the
        // way Shopify's address1/province/zip fields need on the other
        // side.
        $shipping_address = $order->get_address('shipping');
        $billing_address = $order->get_address('billing');

        return [
            'order_id' => $order->get_id(),
            'order_number' => $order->get_order_number(),
            'status' => $order->get_status(),
            'customer_name' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'customer_email' => $order->get_billing_email(),
            'customer_phone' => $order->get_billing_phone(),
            'shipping_address' => $shipping_address,
            'billing_address' => $billing_address,
            'payment_method' => $order->get_payment_method_title() ?: $order->get_payment_method(),
            'payment_method_id' => $order->get_payment_method(),
            // Empty for cash on delivery until the order is completed.
            'date_paid' => $date_paid ? $date_paid->date('c') : null,
            'customer_note' => $order->get_customer_note(),
            'total' => $order->get_total(),
            'subtotal' => $order->get_subtotal(),
            'shipping_total' => $order->get_shipping_total(),
            'total_tax' => $order->get_total_tax(),
            'discount_total' => $order->get_total_discount(),
            'currency' => $order->get_currency(),
            'date_created' => $date_created ? $date_created->date('c') : null,
            'line_items' => $line_items,
        ];
    }

    /**
     * Generates event_id exactly once, here, at the moment the WC action
     * fires. It's carried through every retry attempt as part of the
     * scheduled action's args and must never be regenerated on retry - if
     * it were, the Laravel-side unique-constraint dedupe (which keys on
     * this value) would treat every retry as a brand new event.
     */
    private static function dispatch( string $event_type, array $data ): void
    {
        if (self::$suppressed || !Ecomm_Connector_Connect_Page::is_connected()) {
            return;
        }

        $event_id = wp_generate_uuid4();

        as_enqueue_async_action('ecomm_connector_send_event', [
            'event_id' => $event_id,
            'event_type' => $event_type,
            'data' => $data,
            'attempt' => 1,
        ], ECOMM_CONNECTOR_AS_GROUP);
    }
}
