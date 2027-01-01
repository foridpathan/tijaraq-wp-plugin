<?php

require_once __DIR__.'/TestCase.php';

use Brain\Monkey\Functions;

class PluginBehaviourTest extends Tijaraq_TestCase
{
    public function test_every_rest_route_except_status_requires_a_signature(): void
    {
        $routes = [];
        Functions\when('register_rest_route')->alias(function ($namespace, $route, $args) use (&$routes) {
            $routes[$route] = $args['permission_callback'];
        });

        Ecomm_Connector_Rest_Endpoints::register_routes();

        $this->assertArrayHasKey('/stock-update', $routes);
        foreach ($routes as $route => $callback) {
            if ($route === '/status') {
                $this->assertSame('__return_true', $callback);

                continue;
            }
            $this->assertSame([Ecomm_Connector_Signature::class, 'verify_rest_request'], $callback, $route);
        }
    }

    public function test_events_are_queued_in_action_scheduler_with_a_stable_event_id(): void
    {
        $this->connect();
        $queued = [];
        Functions\when('as_enqueue_async_action')->alias(function ($hook, $args, $group) use (&$queued) {
            $queued[] = compact('hook', 'args', 'group');

            return 1;
        });
        Functions\when('wc_get_order')->justReturn(false);

        $product = Mockery::mock('WC_Product');
        $product->shouldReceive('get_id')->andReturn(5);
        $product->shouldReceive('get_sku')->andReturn('SKU-5');
        $product->shouldReceive('get_stock_quantity')->andReturn(7);
        $product->shouldReceive('get_stock_status')->andReturn('instock');

        Ecomm_Connector_Event_Hooks::on_product_stock_changed($product);

        $this->assertCount(1, $queued);
        $this->assertSame('ecomm_connector_send_event', $queued[0]['hook']);
        $this->assertSame('ecomm-connector', $queued[0]['group']);
        $this->assertSame('product.stock_updated', $queued[0]['args']['event_type']);
        $this->assertSame(1, $queued[0]['args']['attempt']);
        $this->assertNotEmpty($queued[0]['args']['event_id']);
    }

    public function test_changes_applied_from_tijaraq_are_not_echoed_back(): void
    {
        $this->connect();
        $queued = 0;
        Functions\when('as_enqueue_async_action')->alias(function () use (&$queued) {
            $queued++;

            return 1;
        });

        $product = Mockery::mock('WC_Product');
        $product->shouldReceive('get_id')->andReturn(5);
        $product->shouldReceive('get_sku')->andReturn('SKU-5');
        $product->shouldReceive('get_stock_quantity')->andReturn(3);
        $product->shouldReceive('get_stock_status')->andReturn('instock');

        Ecomm_Connector_Event_Hooks::without_events(function () use ($product) {
            Ecomm_Connector_Event_Hooks::on_product_stock_changed($product);
        });

        $this->assertSame(0, $queued);
    }

    public function test_nothing_is_queued_while_disconnected(): void
    {
        $queued = 0;
        Functions\when('as_enqueue_async_action')->alias(function () use (&$queued) {
            $queued++;

            return 1;
        });

        $product = Mockery::mock('WC_Product');
        $product->shouldReceive('get_id')->andReturn(5);
        $product->shouldReceive('get_sku')->andReturn('SKU-5');
        $product->shouldReceive('get_stock_quantity')->andReturn(3);
        $product->shouldReceive('get_stock_status')->andReturn('instock');

        Ecomm_Connector_Event_Hooks::on_product_stock_changed($product);

        $this->assertSame(0, $queued);
    }

    public function test_failed_delivery_is_retried_with_backoff_and_the_same_event_id(): void
    {
        $this->connect();
        $scheduled = [];
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('wp_remote_request')->justReturn(['response' => ['code' => 503]]);
        Functions\when('is_wp_error')->alias(function ($thing) {
            return $thing instanceof WP_Error;
        });
        Functions\when('wp_remote_retrieve_response_code')->justReturn(503);
        Functions\when('wp_remote_retrieve_body')->justReturn('');
        Functions\when('as_schedule_single_action')->alias(function ($when, $hook, $args) use (&$scheduled) {
            $scheduled[] = ['delay' => $when - time(), 'args' => $args];

            return 1;
        });

        global $wpdb;
        $wpdb = Mockery::mock();
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('insert')->andReturn(1);
        Functions\when('current_time')->justReturn('2026-10-08 10:00:00');
        Functions\when('wp_date')->justReturn('2026-10-08 10:00:00');

        Ecomm_Connector_Event_Sender::send_event('evt-42', 'order.created', ['order_id' => 1], 2);

        $this->assertCount(1, $scheduled);
        $this->assertSame('evt-42', $scheduled[0]['args']['event_id']);
        $this->assertSame(3, $scheduled[0]['args']['attempt']);
        $this->assertEqualsWithDelta(60, $scheduled[0]['delay'], 2);
    }

    public function test_connect_callback_must_point_at_the_tijaraq_host(): void
    {
        $this->assertTrue(Ecomm_Connector_Connect_Page::is_allowed_platform_url('https://app.tijaraq.com/woocommerce/callback'));
        $this->assertFalse(Ecomm_Connector_Connect_Page::is_allowed_platform_url('https://evil.example.com/woocommerce/callback'));
        $this->assertFalse(Ecomm_Connector_Connect_Page::is_allowed_platform_url('http://app.tijaraq.com/woocommerce/callback'), 'https only');
        $this->assertFalse(Ecomm_Connector_Connect_Page::is_allowed_platform_url('https://app.tijaraq.com.evil.com/x'));
    }

    /** A product as WooCommerce would give it; anything not listed answers null. */
    private function product(array $values)
    {
        $product = Mockery::mock('WC_Product')->shouldIgnoreMissing();
        foreach ($values as $method => $value) {
            $product->shouldReceive($method)->andReturn($value)->byDefault();
        }

        return $product;
    }

    private function post(string $route, array $body): WP_REST_Request
    {
        return new WP_REST_Request('POST', $route, [], json_encode($body));
    }

    public function test_stock_update_switches_manage_stock_on_so_the_number_is_not_ignored(): void
    {
        $product = $this->product(['get_manage_stock' => false]);
        $product->shouldReceive('set_manage_stock')->once()->with(true);
        $product->shouldReceive('set_stock_quantity')->once()->with(8);
        $product->shouldReceive('save')->once();
        Functions\when('wc_get_product')->justReturn($product);
        Functions\when('get_option')->justReturn('yes');
        Functions\expect('wc_update_product_stock')->never();

        $response = Ecomm_Connector_Rest_Endpoints::update_stock($this->post('/stock-update', ['product_id' => 5, 'quantity' => 8]));

        $this->assertSame(200, $response->status);
    }

    public function test_stock_update_of_a_missing_variation_never_touches_its_parent(): void
    {
        $parent = $this->product(['get_manage_stock' => true]);
        Functions\when('wc_get_product')->alias(function ($id) use ($parent) {
            return $id === 5 ? $parent : false;
        });
        Functions\expect('wc_update_product_stock')->never();

        $response = Ecomm_Connector_Rest_Endpoints::update_stock($this->post('/stock-update', ['product_id' => 5, 'variant_id' => 51, 'quantity' => 8]));

        $this->assertSame(404, $response->status);
    }

    public function test_stock_update_says_so_when_woocommerce_keeps_no_stock_at_all(): void
    {
        Functions\when('wc_get_product')->justReturn($this->product(['get_manage_stock' => true]));
        Functions\when('get_option')->justReturn('no');
        Functions\expect('wc_update_product_stock')->never();

        $response = Ecomm_Connector_Rest_Endpoints::update_stock($this->post('/stock-update', ['product_id' => 5, 'quantity' => 8]));

        $this->assertSame(409, $response->status);
    }

    public function test_stock_is_read_by_id_and_is_null_when_it_is_not_counted(): void
    {
        $products = [
            5 => $this->product(['get_manage_stock' => true, 'get_stock_quantity' => 3]),
            6 => $this->product(['get_manage_stock' => false, 'get_stock_quantity' => null]),
            71 => $this->product(['get_manage_stock' => 'parent', 'get_stock_quantity' => 40]),
        ];
        Functions\when('wc_get_product')->alias(function ($id) use ($products) {
            return $products[$id] ?? false;
        });

        $response = Ecomm_Connector_Rest_Endpoints::reconcile_stock($this->post('/reconcile/stock', ['items' => [
            ['key' => '1', 'product_id' => 5], ['key' => '2', 'product_id' => 6], ['key' => '3', 'product_id' => 7, 'variant_id' => 71], ['key' => '4', 'product_id' => 99],
        ]]));

        $this->assertSame(['1' => 3.0, '2' => null, '3' => null], (array) $response->data['items']);
        $this->assertSame('{}', json_encode($response->data['stock']));
    }

    public function test_product_payload_has_what_a_new_product_needs(): void
    {
        $variation = $this->product(['get_id' => 71, 'get_type' => 'variation', 'get_sku' => 'S-M', 'get_price' => '15', 'get_regular_price' => '20', 'get_weight' => '0.2', 'get_manage_stock' => 'parent', 'get_stock_quantity' => 9, 'get_attributes' => ['pa_size' => 'm', 'colour' => 'Blue']]);
        $variation->shouldReceive('get_meta')->andReturnUsing(function ($key) {
            return $key === '_wc_cog_cost' ? '7.5' : '';
        });
        $product = Mockery::mock('WC_Product_Variable')->shouldIgnoreMissing();
        foreach (['get_id' => 7, 'get_type' => 'variable', 'get_name' => 'Shirt', 'get_children' => [71], 'get_description' => '', 'get_short_description' => 'Soft', 'get_image_id' => 0] as $method => $value) {
            $product->shouldReceive($method)->andReturn($value);
        }
        Functions\when('wc_get_product')->justReturn($variation);
        Functions\when('wc_get_formatted_variation')->justReturn('Size: M');
        Functions\when('wc_get_weight')->alias(function ($weight) {
            return $weight * 1000;
        });
        Functions\when('taxonomy_exists')->alias(function ($name) {
            return in_array($name, ['pa_size', 'product_cat'], true);
        });
        Functions\when('get_term_by')->justReturn((object) ['name' => 'M']);
        Functions\when('wc_attribute_label')->alias(function ($name) {
            return $name === 'pa_size' ? 'Size' : 'Colour';
        });
        Functions\when('get_option')->justReturn(15);
        Functions\when('get_the_terms')->justReturn([(object) ['term_id' => 15, 'name' => 'Uncategorized'], (object) ['term_id' => 16, 'name' => 'Tops &amp; tees']]);

        $payload = Ecomm_Connector_Event_Hooks::product_payload($product);

        $this->assertSame(['Soft', 'Tops & tees', null], [$payload['description'], $payload['category'], $payload['brand']]);
        $this->assertSame([['name' => 'Size', 'value' => 'M'], ['name' => 'Colour', 'value' => 'Blue']], $payload['variations'][0]['options']);
        $this->assertSame(['parent', '20', 200, '7.5'], [$payload['variations'][0]['manage_stock'], $payload['variations'][0]['regular_price'], $payload['variations'][0]['weight_grams'], $payload['variations'][0]['cost']]);
    }

    public function test_a_deleted_variation_is_reported_with_its_own_id(): void
    {
        $this->connect();
        $queued = [];
        Functions\when('as_enqueue_async_action')->alias(function ($hook, $args) use (&$queued) {
            $queued[] = $args;

            return 1;
        });
        Functions\when('get_post_type')->justReturn('product_variation');
        Functions\when('wp_get_post_parent_id')->justReturn(7);

        Ecomm_Connector_Event_Hooks::on_product_trashed(71);

        $this->assertSame(['id' => 7, 'product_id' => 7, 'variation_id' => 71], $queued[0]['data']);
    }

    public function test_a_link_can_be_taken_back(): void
    {
        $deleted = [];
        Functions\when('wc_get_product')->justReturn($this->product([]));
        Functions\when('delete_post_meta')->alias(function ($id, $key) use (&$deleted) {
            $deleted[] = $id;

            return true;
        });
        Functions\expect('update_post_meta')->never();

        Ecomm_Connector_Rest_Endpoints::product_mapping_ack($this->post('/product-mapping-ack', ['product_id' => 5, 'unlinked' => true]));

        $this->assertSame([5, 5, 5, 5], $deleted);
    }

    public function test_a_delete_travels_as_a_post_that_names_and_signs_the_real_method(): void
    {
        $this->connect();
        $sent = [];
        Functions\when('wp_remote_request')->alias(function ($url, $args) use (&$sent) {
            $sent = $args;

            return [];
        });
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('wp_remote_retrieve_response_code')->justReturn(200);
        Functions\when('wp_remote_retrieve_body')->justReturn('{}');

        Ecomm_Connector_Api_Client::request('DELETE', 'mappings/7', []);

        $this->assertSame('POST', $sent['method']);
        $this->assertSame('DELETE', $sent['headers']['X-HTTP-Method-Override']);

        Ecomm_Connector_Api_Client::request('POST', 'mappings/7/confirm', []);

        $this->assertArrayNotHasKey('X-HTTP-Method-Override', $sent['headers']);
    }
}
