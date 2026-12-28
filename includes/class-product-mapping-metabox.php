<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * "TijaraQ" box on the product edit screen (simple products) and one per
 * variation row. The state is read live from TijaraQ (the same mapping
 * table and matcher the Shopify app uses): Mapped / Suggested (confirm or
 * reject) / Unmapped (search and map) / Ignored. All calls go through the
 * signed admin-ajax bridge (Ecomm_Connector_Ajax_Handlers); the browser
 * never sees the shared secret.
 */
class Ecomm_Connector_Product_Mapping_Metabox
{
    public static function init(): void
    {
        add_action('add_meta_boxes', [ __CLASS__, 'register' ]);
        add_action('admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ]);
        add_action('woocommerce_product_after_variable_attributes', [ __CLASS__, 'render_variation_row' ], 10, 3);
    }

    public static function register(): void
    {
        add_meta_box('ecomm-connector-mapping', __('TijaraQ', 'tijaraq'), [ __CLASS__, 'render' ], 'product', 'side', 'default');
    }

    public static function enqueue_assets( $hook ): void
    {
        global $post;

        if (!in_array($hook, [ 'post.php', 'post-new.php' ], true) || empty($post) || $post->post_type !== 'product') {
            return;
        }

        $product = wc_get_product($post->ID);
        if ($product && !in_array($product->get_type(), [ 'simple', 'variable' ], true)) {
            return;
        }

        wp_enqueue_script('ecomm-connector-product-mapping', plugins_url('assets/product-mapping.js', ECOMM_CONNECTOR_FILE), [ 'jquery' ], ECOMM_CONNECTOR_VERSION, true);
        wp_localize_script('ecomm-connector-product-mapping', 'EcommConnectorMapping', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(Ecomm_Connector_Ajax_Handlers::NONCE_ACTION),
            'productId' => $post->ID,
            'connected' => Ecomm_Connector_Connect_Page::is_connected(),
            'i18n' => [
                'loading' => __('Loading...', 'tijaraq'),
                'loadError' => __('Could not load the TijaraQ mapping.', 'tijaraq'),
                'searchPlaceholder' => __('Search TijaraQ by name, SKU or barcode', 'tijaraq'),
                'searching' => __('Searching...', 'tijaraq'),
                'noResults' => __('No TijaraQ products found.', 'tijaraq'),
                'failed' => __('Something went wrong - try again.', 'tijaraq'),
                'map' => __('Map', 'tijaraq'),
                'mapped' => __('Mapped', 'tijaraq'),
                'suggested' => __('Suggested', 'tijaraq'),
                'unmapped' => __('Unmapped', 'tijaraq'),
                'ignored' => __('Ignored', 'tijaraq'),
                'confirm' => __('Confirm', 'tijaraq'),
                'reject' => __('Reject', 'tijaraq'),
                'unmap' => __('Unmap', 'tijaraq'),
                'ignore' => __('Ignore', 'tijaraq'),
                'findProduct' => __('Find TijaraQ product', 'tijaraq'),
                /* translators: %s: match percentage */
                'matchScore' => __('%s%% match', 'tijaraq'),
                /* translators: 1: SKU, 2: stock */
                'itemMeta' => __('SKU %1$s · %2$s in stock', 'tijaraq'),
                'saveFirst' => __('Save the product first, then map it.', 'tijaraq'),
            ],
        ]);
        wp_enqueue_style('ecomm-connector-product-mapping', plugins_url('assets/product-mapping.css', ECOMM_CONNECTOR_FILE), [], ECOMM_CONNECTOR_VERSION);
    }

    public static function render( $post ): void
    {
        if (!Ecomm_Connector_Connect_Page::is_connected()) {
            echo '<p>' . esc_html__('Connect this store to TijaraQ to map products.', 'tijaraq') . '</p>';

            return;
        }

        $product = wc_get_product($post->ID);
        if ($product && $product->get_type() === 'variable') {
            echo '<p>' . esc_html__('Each variation is mapped in the Variations tab.', 'tijaraq') . '</p>';

            return;
        }
        if ($product && $product->get_type() !== 'simple') {
            echo '<p>' . esc_html__('This product type is not synced with TijaraQ.', 'tijaraq') . '</p>';

            return;
        }

        self::box($post->ID, null, $product ? $product->get_sku() : '', $product ? $product->get_name() : '');
    }

    public static function render_variation_row( $loop, $variation_data, $variation ): void
    {
        if (!Ecomm_Connector_Connect_Page::is_connected()) {
            return;
        }

        $wc_variation = wc_get_product($variation->ID);
        echo '<div class="form-row form-row-full ecomm-connector-variation-row"><label>' . esc_html__('TijaraQ', 'tijaraq') . '</label>';
        self::box( (int) $variation->post_parent, (int) $variation->ID, $wc_variation ? $wc_variation->get_sku() : '', $wc_variation ? $wc_variation->get_name() : '');
        echo '</div>';
    }

    private static function box( int $product_id, ?int $variation_id, string $sku, string $title ): void
    {
        printf(
            '<div class="ecomm-connector-mapping-box" data-product-id="%1$s" data-variation-id="%2$s" data-sku="%3$s" data-title="%4$s"><p class="description">%5$s</p></div>',
            esc_attr( (string) $product_id),
            esc_attr($variation_id ? (string) $variation_id : ''),
            esc_attr($sku),
            esc_attr($title),
            esc_html__('Loading...', 'tijaraq')
        );
    }
}
