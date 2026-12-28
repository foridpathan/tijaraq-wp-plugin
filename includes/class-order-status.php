<?php

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * TijaraQ sync status on the WooCommerce orders list (column) and order
 * edit screen (meta box, with retry). Works with both HPOS order tables
 * and legacy post-based orders. Statuses are fetched in one signed batch
 * call per list page and cached briefly.
 */
class Ecomm_Connector_Order_Status
{
    const CACHE_SECONDS = 120;

    public static function init(): void
    {
        if (! Ecomm_Connector_Connect_Page::is_connected()) {
            return;
        }

        // HPOS screen + legacy posts screen.
        add_filter('manage_woocommerce_page_wc-orders_columns', [ __CLASS__, 'add_column' ]);
        add_action('manage_woocommerce_page_wc-orders_custom_column', [ __CLASS__, 'render_column_hpos' ], 10, 2);
        add_filter('manage_edit-shop_order_columns', [ __CLASS__, 'add_column' ]);
        add_action('manage_shop_order_posts_custom_column', [ __CLASS__, 'render_column_legacy' ], 10, 2);

        add_action('add_meta_boxes', [ __CLASS__, 'register_meta_box' ]);
        add_action('admin_enqueue_scripts', [ __CLASS__, 'enqueue' ]);
    }

    public static function add_column( array $columns ): array
    {
        $columns['tijaraq_sync'] = __('TijaraQ', 'tijaraq');

        return $columns;
    }

    public static function render_column_hpos( string $column, $order ): void
    {
        if ($column === 'tijaraq_sync' && $order instanceof WC_Order) {
            self::badge(self::status_for($order->get_id()));
        }
    }

    public static function render_column_legacy( string $column, int $post_id ): void
    {
        if ($column === 'tijaraq_sync') {
            self::badge(self::status_for($post_id));
        }
    }

    public static function register_meta_box(): void
    {
        $screen = class_exists(CustomOrdersTableController::class)
            && wc_get_container()->get(CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled()
            ? wc_get_page_screen_id('shop-order')
            : 'shop_order';

        add_meta_box('ecomm-connector-order-sync', __('TijaraQ', 'tijaraq'), [ __CLASS__, 'render_meta_box' ], $screen, 'side', 'default');
    }

    public static function render_meta_box( $post_or_order ): void
    {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID);
        if (! $order) {
            return;
        }

        $status = self::status_for($order->get_id(), true);
        echo '<p>';
        self::badge($status);
        echo '</p>';

        if (! empty($status['number'])) {
            /* translators: %s: TijaraQ order number */
            echo '<p>' . esc_html(sprintf(__('TijaraQ order #%s', 'tijaraq'), $status['number'])) . '</p>';
        }
        if (! empty($status['reason'])) {
            echo '<p class="description">' . esc_html($status['reason']) . '</p>';
        }
        if (! empty($status['url'])) {
            echo '<p><a href="' . esc_url($status['url']) . '" target="_blank" rel="noopener">' . esc_html__('Open in TijaraQ', 'tijaraq') . '</a></p>';
        }
        if (in_array($status['status'], [ 'failed', 'synced', 'not_found' ], true)) {
            echo '<button type="button" class="button ecomm-connector-retry-order" data-order-id="' . esc_attr( (string) $order->get_id()) . '">' . esc_html__('Retry sync', 'tijaraq') . '</button>';
        }
    }

    public static function enqueue(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (! $screen || ! in_array($screen->id, [ 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ], true)) {
            return;
        }

        wp_enqueue_style('ecomm-connector-product-mapping', plugins_url('assets/product-mapping.css', ECOMM_CONNECTOR_FILE), [], ECOMM_CONNECTOR_VERSION);
        wp_enqueue_script('ecomm-connector-orders', plugins_url('assets/orders.js', ECOMM_CONNECTOR_FILE), [ 'jquery' ], ECOMM_CONNECTOR_VERSION, true);
        wp_localize_script('ecomm-connector-orders', 'EcommConnectorOrders', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(Ecomm_Connector_Ajax_Handlers::NONCE_ACTION),
            'i18n' => [ 'queued' => __('Retry started.', 'tijaraq'), 'failed' => __('Could not retry this order.', 'tijaraq') ],
        ]);
    }

    /**
     * @return array{status: string, reason: ?string, number: ?string, url: ?string}
     */
    private static function status_for( int $order_id, bool $fresh = false ): array
    {
        static $page = null;
        $key = 'ecomm_connector_order_status_' . $order_id;

        if (! $fresh) {
            $cached = get_transient($key);
            if (is_array($cached)) {
                return $cached;
            }

            // First uncached row on a list page: fetch the whole page at once.
            if ($page === null) {
                $page = self::fetch_batch(self::visible_order_ids());
            }
            if (isset($page[ (string) $order_id ])) {
                return $page[ (string) $order_id ];
            }
        }

        $batch = self::fetch_batch([ $order_id ]);

        return $batch[ (string) $order_id ] ?? [ 'status' => 'unknown', 'reason' => null, 'number' => null, 'url' => null ];
    }

    private static function fetch_batch( array $ids ): array
    {
        $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
        if ($ids === []) {
            return [];
        }

        $result = Ecomm_Connector_Api_Client::request('POST', 'orders/statuses', [ 'ids' => array_map('strval', array_slice($ids, 0, 100)) ]);
        if (is_wp_error($result)) {
            return [];
        }

        $statuses = [];
        foreach ( (array) ( $result['data'] ?? [] ) as $id => $status) {
            $statuses[ (string) $id ] = [
                'status' => (string) ( $status['status'] ?? 'unknown' ),
                'reason' => $status['reason'] ?? null,
                'number' => $status['number'] ?? null,
                'url' => $status['url'] ?? null,
            ];
            set_transient('ecomm_connector_order_status_' . absint($id), $statuses[ (string) $id ], self::CACHE_SECONDS);
        }

        return $statuses;
    }

    /** Order ids on the current list screen (from the main query / HPOS list table). */
    private static function visible_order_ids(): array
    {
        global $wp_query;

        if (! empty($wp_query->posts)) {
            return wp_list_pluck($wp_query->posts, 'ID');
        }

        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $per_page = (int) get_user_option('edit_shop_order_per_page') ?: 20;

        return wc_get_orders([ 'limit' => $per_page, 'paged' => $paged, 'return' => 'ids', 'orderby' => 'date', 'order' => 'DESC' ]);
    }

    private static function badge( array $status ): void
    {
        $labels = [
            'synced' => __('Synced', 'tijaraq'),
            'pending' => __('Pending', 'tijaraq'),
            'failed' => __('Failed', 'tijaraq'),
            'not_found' => __('Not synced', 'tijaraq'),
            'unknown' => __('Unknown', 'tijaraq'),
        ];
        $key = isset($labels[ $status['status'] ]) ? $status['status'] : 'unknown';

        printf(
            '<span class="ecomm-connector-status is-%1$s" title="%2$s">%3$s</span>',
            esc_attr($key),
            esc_attr( (string) ( $status['reason'] ?? '' )),
            esc_html($labels[ $key ])
        );
    }
}
