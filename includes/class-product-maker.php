<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Makes a WooCommerce product out of a product of Tijaraq. Every step can be
 * done again after it was cut off: what was already made is found by its
 * Tijaraq id and not made twice.
 */
class Ecomm_Connector_Product_Maker
{
    const META_PRODUCT = '_ecomm_connector_origin_product';
    const META_VARIANT = '_ecomm_connector_origin_variant';
    /** Set until Tijaraq has matched the product. */
    const META_UNFINISHED = '_ecomm_connector_unfinished';
    /** Photos to fetch: [{url, id, tries}], removed when all are there. */
    const META_PHOTOS = '_ecomm_connector_photos';
    /** On a photo in the media library: the address it came from. */
    const META_SOURCE = '_ecomm_connector_source';

    const PHOTO_TRIES = 2;

    /** The product that was made here for a product of Tijaraq, or 0. */
    public static function find( int $tijaraq_id ): int
    {
        return self::post_with(self::META_PRODUCT, self::key($tijaraq_id), 'product', [ 'publish', 'draft', 'pending', 'private', 'future' ]);
    }

    /** Numbers of another Tijaraq account must not match, so this connection is part of it. */
    private static function key( int $tijaraq_id ): string
    {
        return substr(hash_hmac('sha256', 'origin', Ecomm_Connector_Connect_Page::get_secret()), 0, 12) . '-' . $tijaraq_id;
    }

    /**
     * Make the product as a draft, without photos. One that was finished
     * before is left as it is: the shop may have changed it.
     *
     * @param  array  $offer  The answer of catalog/offers/{id}.
     * @return int|WP_Error Id of the product.
     */
    public static function make( array $offer )
    {
        $variants = array_values( (array) ( $offer['variants'] ?? [] ));
        if (empty($offer['product_id']) || empty($offer['name']) || !$variants) {
            return new WP_Error('tijaraq_incomplete', __('Tijaraq sent an incomplete product.', 'tijaraq'));
        }

        $variable = ( $offer['type'] ?? 'simple' ) === 'variable';
        $existing = self::find( (int) $offer['product_id']);
        if ($existing && !get_post_meta($existing, self::META_UNFINISHED, true)) {
            return $existing;
        }
        $taken = self::taken_sku($variants, self::key( (int) $offer['product_id']));
        if ($taken) {
            /* translators: %s: SKU */
            return new WP_Error('tijaraq_sku', sprintf(__('This store already has a product with the SKU %s. Open that product and match it there.', 'tijaraq'), $taken['sku']), [ 'product_id' => $taken['product_id'] ]);
        }

        try {
            $product = $variable ? new WC_Product_Variable($existing) : new WC_Product_Simple($existing);
            if (!$existing) {
                $product->set_status('draft');
                $product->update_meta_data(self::META_PRODUCT, self::key( (int) $offer['product_id']));
                $product->update_meta_data(self::META_UNFINISHED, '1');
                $product->update_meta_data(self::META_PHOTOS, self::photo_list( (array) ( $offer['images'] ?? [] )));
            }
            $product->set_name(sanitize_text_field($offer['name']));
            $product->set_description(wp_kses_post( (string) ( $offer['description'] ?? '' )));
            $category = self::term( (string) ( $offer['category'] ?? '' ), 'product_cat');
            if ($category) {
                $product->set_category_ids([ $category ]);
            }

            if ($variable) {
                $product->set_attributes(self::attributes($variants));
            } else {
                self::fill($product, $variants[0]);
            }
            $id = $product->save();

            $brand = self::term( (string) ( $offer['brand'] ?? '' ), 'product_brand');
            if ($brand) {
                wp_set_object_terms($id, [ $brand ], 'product_brand');
            }

            if ($variable) {
                foreach ($variants as $position => $variant) {
                    self::variation($id, $variant, $position);
                }
                WC_Product_Variable::sync($id);
            }
        } catch (Exception $e) {
            return new WP_Error('tijaraq_refused', $e->getMessage());
        }

        return $id ? $id : new WP_Error('tijaraq_refused', __('WooCommerce could not save the product.', 'tijaraq'));
    }

    /**
     * What Tijaraq has to know to match the product.
     */
    public static function report( int $product_id, array $offer ): array
    {
        $variable = ( $offer['type'] ?? 'simple' ) === 'variable';
        $made = [];
        foreach ( (array) ( $offer['variants'] ?? [] ) as $variant) {
            $variation = $variable ? self::find_variation($product_id, (int) $variant['variant_id']) : 0;
            if ($variable && !$variation) {
                continue;
            }
            $made[] = [
                'variant_id' => (int) $variant['variant_id'],
                'external_variant_id' => $variation ? (string) $variation : null,
                'sku' => ( $variant['sku'] ?? '' ) !== '' ? $variant['sku'] : null,
                'price' => (float) ( $variant['price'] ?? 0 ) > 0 ? $variant['price'] : null,
            ];
        }

        return [ 'external_product_id' => (string) $product_id, 'published' => get_post_status($product_id) === 'publish', 'variants' => $made ];
    }

    /**
     * Put the next photo in the media library of this store.
     *
     * @return bool Whether there is more to fetch.
     */
    public static function next_photo( int $product_id ): bool
    {
        $photos = get_post_meta($product_id, self::META_PHOTOS, true);
        foreach (is_array($photos) ? $photos : [] as $i => $photo) {
            if ($photo['id'] || $photo['tries'] >= self::PHOTO_TRIES) {
                continue;
            }

            // Counted first, so a photo that breaks PHP is not tried forever.
            ++$photos[ $i ]['tries'];
            update_post_meta($product_id, self::META_PHOTOS, $photos);
            $id = self::photo($photo['url'], $product_id);
            if (!is_wp_error($id)) {
                $photos[ $i ]['id'] = $id;
                update_post_meta($product_id, self::META_PHOTOS, $photos);
            }

            return true;
        }

        return false;
    }

    /**
     * Give the product its photos, the first one as the main one, and put it
     * on sale when that was asked.
     *
     * @return int How many photos could not be fetched.
     */
    public static function finish( int $product_id, bool $publish ): int
    {
        $product = wc_get_product($product_id);
        if (!$product) {
            return 0;
        }

        $photos = get_post_meta($product_id, self::META_PHOTOS, true);
        $photos = is_array($photos) ? $photos : [];
        $ids = array_values(array_unique(array_filter(array_map('intval', array_column($photos, 'id')))));
        $missing = count(array_filter($photos, function ( $photo ) {
            return !$photo['id'];
        }));

        if ($ids) {
            $product->set_image_id(array_shift($ids));
            $product->set_gallery_image_ids($ids);
        }
        if ($publish) {
            $product->set_status('publish');
        }
        if ($missing) {
            // Kept for "Try again".
            foreach ($photos as $i => $photo) {
                $photos[ $i ]['tries'] = 0;
            }
            $product->update_meta_data(self::META_PHOTOS, $photos);
        } else {
            $product->delete_meta_data(self::META_PHOTOS);
        }
        $product->save();

        return $missing;
    }

    private static function variation( int $parent_id, array $variant, int $position ): void
    {
        $id = self::find_variation($parent_id, (int) $variant['variant_id']);
        $variation = $id ? wc_get_product($id) : new WC_Product_Variation();
        $variation->set_parent_id($parent_id);
        $variation->set_status('publish');
        $variation->set_menu_order($position);
        $attributes = [];
        foreach ( (array) ( $variant['options'] ?? [] ) as $option) {
            $attributes[ sanitize_title(self::option_text($option['name'])) ] = self::option_text($option['value']);
        }
        $variation->set_attributes($attributes);
        $variation->update_meta_data(self::META_VARIANT, (string) (int) $variant['variant_id']);
        self::fill($variation, $variant);
        $variation->save();
    }

    /** Price, codes, weight and stock of a simple product or a variation. */
    private static function fill( $product, array $variant ): void
    {
        $price = (float) ( $variant['price'] ?? 0 ) > 0 ? (string) $variant['price'] : '';
        $before = (float) ( $variant['compare_at_price'] ?? 0 ) > (float) $price && $price !== '' ? (string) $variant['compare_at_price'] : '';
        // Without a price WooCommerce does not sell it, which is better than for nothing.
        $product->set_regular_price($before !== '' ? $before : $price);
        $product->set_sale_price($before !== '' ? $price : '');

        if (!empty($variant['sku'])) {
            $product->set_sku( (string) $variant['sku']);
        }
        if (!empty($variant['barcode']) && method_exists($product, 'set_global_unique_id')) {
            try {
                $product->set_global_unique_id( (string) $variant['barcode']);
            } catch (Exception $e) {
                // WooCommerce takes only some kinds of barcodes, each one once. The product is fine without.
                unset($e);
            }
        }
        if (!empty($variant['weight_grams'])) {
            $product->set_weight( (string) wc_get_weight( (float) $variant['weight_grams'], get_option('woocommerce_weight_unit', 'kg'), 'g'));
        }
        if (isset($variant['stock'])) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity(max(0, (int) $variant['stock']));
        }
    }

    /** @return WC_Product_Attribute[] */
    private static function attributes( array $variants ): array
    {
        $values = [];
        foreach ($variants as $variant) {
            foreach ( (array) ( $variant['options'] ?? [] ) as $option) {
                $values[ self::option_text($option['name']) ][] = self::option_text($option['value']);
            }
        }

        $attributes = [];
        foreach ($values as $name => $options) {
            $attribute = new WC_Product_Attribute();
            $attribute->set_name( (string) $name);
            $attribute->set_options(array_values(array_unique($options)));
            $attribute->set_position(count($attributes));
            $attribute->set_visible(true);
            $attribute->set_variation(true);
            $attributes[] = $attribute;
        }

        return $attributes;
    }

    /** WooCommerce keeps the values of an option in one text, with | between them. */
    private static function option_text( $text ): string
    {
        return trim(str_replace('|', '/', sanitize_text_field( (string) $text)));
    }

    /**
     * A SKU that something else in this store has.
     *
     * @return array{sku: string, product_id: int}|null
     */
    private static function taken_sku( array $variants, string $key ): ?array
    {
        foreach ($variants as $variant) {
            $sku = (string) ( $variant['sku'] ?? '' );
            $id = $sku === '' ? 0 : (int) wc_get_product_id_by_sku($sku);
            if (!$id) {
                continue;
            }
            $parent = (int) wp_get_post_parent_id($id);
            // Ours, from an attempt that was cut off.
            if (get_post_meta($parent ? $parent : $id, self::META_PRODUCT, true) !== $key) {
                return [ 'sku' => $sku, 'product_id' => $parent ? $parent : $id ];
            }
        }

        return null;
    }

    private static function find_variation( int $parent_id, int $variant_id ): int
    {
        return self::post_with(self::META_VARIANT, (string) $variant_id, 'product_variation', [ 'publish', 'private' ], $parent_id);
    }

    private static function post_with( string $key, string $value, string $type, array $statuses, int $parent_id = 0 ): int
    {
        $query = [
            'post_type' => $type,
            'post_status' => $statuses,
            'meta_key' => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one product at a time, in the background.
            'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'fields' => 'ids',
            'numberposts' => 1,
        ];
        if ($parent_id) {
            $query['post_parent'] = $parent_id;
        }
        $found = get_posts($query);

        return $found ? (int) $found[0] : 0;
    }

    /** A category or brand with this name; made when there is none. */
    private static function term( string $name, string $taxonomy ): int
    {
        $name = sanitize_text_field($name);
        if ($name === '' || !taxonomy_exists($taxonomy)) {
            return 0;
        }

        $term = get_term_by('name', $name, $taxonomy);
        if ($term) {
            return (int) $term->term_id;
        }
        $made = wp_insert_term($name, $taxonomy);

        return is_wp_error($made) ? (int) ( $made->get_error_data('term_exists') ?? 0 ) : (int) $made['term_id'];
    }

    private static function photo_list( array $urls ): array
    {
        $photos = [];
        foreach (array_slice(array_unique(array_filter($urls, 'is_string')), 0, 10) as $url) {
            $photos[] = [ 'url' => esc_url_raw($url, [ 'http', 'https' ]), 'id' => 0, 'tries' => 0 ];
        }

        return $photos;
    }

    /** @return int|WP_Error Id in the media library. */
    private static function photo( string $url, int $product_id )
    {
        $known = self::post_with(self::META_SOURCE, $url, 'attachment', [ 'inherit' ]);
        if ($known) {
            return $known;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        // WordPress fetches nothing from the local network. A Tijaraq that runs there, for development, is an exception.
        $allow = function ( $external, $host ) {
            return $external || in_array(strtolower($host), Ecomm_Connector_Connect_Page::allowed_hosts(), true);
        };
        $ports = function ( $safe, $host ) {
            $port = wp_parse_url( (string) get_option(Ecomm_Connector_Connect_Page::OPTION_WEBHOOK_URL), PHP_URL_PORT);

            return $port && in_array(strtolower($host), Ecomm_Connector_Connect_Page::allowed_hosts(), true) ? array_merge($safe, [ $port ]) : $safe;
        };
        add_filter('http_request_host_is_external', $allow, 10, 2);
        add_filter('http_allowed_safe_ports', $ports, 10, 2);
        $file = download_url($url, 20);
        remove_filter('http_request_host_is_external', $allow, 10);
        remove_filter('http_allowed_safe_ports', $ports, 10);
        if (is_wp_error($file)) {
            return $file;
        }

        // The address may say nothing about the kind of file, so look inside.
        $kinds = [ 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', 'image/avif' => 'avif' ];
        $mime = wp_get_image_mime($file);
        if (!isset($kinds[ $mime ])) {
            wp_delete_file($file);

            return new WP_Error('tijaraq_photo', __('This is not a photo.', 'tijaraq'));
        }

        $title = get_the_title($product_id);
        $name = sanitize_title($title);
        // A name in another script becomes a long row of codes.
        $name = $name === '' || strpos($name, '%') !== false ? 'product-' . $product_id : substr($name, 0, 80);
        $id = media_handle_sideload([ 'name' => $name . '.' . $kinds[ $mime ], 'tmp_name' => $file ], $product_id, $title);
        if (is_wp_error($id)) {
            wp_delete_file($file);

            return $id;
        }
        update_post_meta($id, self::META_SOURCE, $url);
        update_post_meta($id, '_wp_attachment_image_alt', $title);

        return $id;
    }
}
