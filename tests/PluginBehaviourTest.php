<?php

require_once __DIR__.'/TestCase.php';

use Brain\Monkey\Functions;

class PluginBehaviourTest extends TijaraQ_TestCase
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
}
