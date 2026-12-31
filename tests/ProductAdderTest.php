<?php

require_once __DIR__.'/TestCase.php';

use Brain\Monkey\Functions;

/**
 * Making the products themselves needs a real WooCommerce; see the manual checklist in tijaraq-app/README.md.
 */
class ProductAdderTest extends Tijaraq_TestCase
{
    /** @var array<int, array{0: string, 1: string}> */
    private $calls = [];

    /** @var array<int, int> delay of every queued action */
    private $queued = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->connect();
        Functions\when('is_wp_error')->alias(function ($thing) {
            return $thing instanceof WP_Error;
        });
        Functions\when('wp_json_encode')->alias('json_encode');
        Functions\when('wp_cache_delete')->justReturn(true);
        Functions\when('as_has_scheduled_action')->justReturn(false);
        Functions\when('get_posts')->justReturn([]);
        Functions\when('as_enqueue_async_action')->alias(function () {
            $this->queued[] = 0;

            return 1;
        });
        Functions\when('as_schedule_single_action')->alias(function ($when) {
            $this->queued[] = $when - time();

            return 1;
        });
    }

    private function tijaraqAnswers(int $status, array $body): void
    {
        $answer = function ($url) use ($status, $body) {
            $this->calls[] = $url;

            return ['status' => $status, 'body' => json_encode($body)];
        };
        Functions\when('wp_remote_get')->alias($answer);
        Functions\when('wp_remote_request')->alias($answer);
        Functions\when('wp_remote_retrieve_response_code')->alias(function ($response) {
            return $response['status'];
        });
        Functions\when('wp_remote_retrieve_body')->alias(function ($response) {
            return $response['body'];
        });
    }

    public function test_choosing_nothing_starts_nothing(): void
    {
        $this->assertInstanceOf(WP_Error::class, Ecomm_Connector_Product_Adder::start(['', '0'], false));
        $this->assertSame([], $this->queued);
    }

    public function test_a_second_run_waits_for_the_first(): void
    {
        $this->assertTrue(Ecomm_Connector_Product_Adder::start([1, 2, 2], false));
        $this->assertSame([1, 2], $this->options[Ecomm_Connector_Product_Adder::OPTION_RUN]['waiting']);

        Functions\when('as_has_scheduled_action')->justReturn(true);
        $this->assertInstanceOf(WP_Error::class, Ecomm_Connector_Product_Adder::start([3], false));
        $this->assertSame([1, 2], $this->options[Ecomm_Connector_Product_Adder::OPTION_RUN]['waiting']);
    }

    public function test_a_refused_product_does_not_stop_the_others(): void
    {
        $this->tijaraqAnswers(409, ['code' => 'gone']);
        Ecomm_Connector_Product_Adder::start([1, 2], false);
        Ecomm_Connector_Product_Adder::work();

        $status = Ecomm_Connector_Product_Adder::status();
        $this->assertSame(['finished', 0, 2, 0], [$status['state'], $status['done'], $status['failed'], $status['left']]);
        $this->assertCount(2, $this->calls);
        $this->assertStringContainsString('/woocommerce/catalog/offers/1', $this->calls[0]);
    }

    public function test_it_waits_longer_each_time_tijaraq_is_away_and_then_stops_without_losing_anything(): void
    {
        $this->tijaraqAnswers(503, []);
        Ecomm_Connector_Product_Adder::start([1, 2], false);
        $this->queued = [];
        for ($i = 0; $i < 6; $i++) {
            Ecomm_Connector_Product_Adder::work();
        }

        $this->assertEqualsWithDelta([30, 60, 120, 240, 480], $this->queued, 2);
        $status = Ecomm_Connector_Product_Adder::status();
        $this->assertSame(['stopped', 0, 2], [$status['state'], $status['failed'], $status['left']]);
        $this->assertNotSame('', $status['error']);
    }

    public function test_a_lost_connection_stops_at_once(): void
    {
        $this->tijaraqAnswers(401, []);
        Ecomm_Connector_Product_Adder::start([1, 2], false);
        $this->queued = [];
        Ecomm_Connector_Product_Adder::work();

        $this->assertSame([], $this->queued);
        $this->assertSame(2, Ecomm_Connector_Product_Adder::status()['left']);
    }

    public function test_a_product_that_ends_the_process_three_times_is_skipped(): void
    {
        $this->tijaraqAnswers(409, ['code' => 'gone']);
        Ecomm_Connector_Product_Adder::start([2], false);
        $this->options[Ecomm_Connector_Product_Adder::OPTION_RUN]['current'] = ['id' => 1, 'name' => 'Heavy', 'product_id' => 0, 'tries' => 3];
        Ecomm_Connector_Product_Adder::work();

        $this->assertCount(1, $this->calls);
        $this->assertSame(['Heavy', ''], array_column(Ecomm_Connector_Product_Adder::status()['problems'], 'name'));
    }

    public function test_stop_is_heard_before_the_next_product_and_continue_goes_on(): void
    {
        $this->tijaraqAnswers(409, ['code' => 'gone']);
        Ecomm_Connector_Product_Adder::start([1], false);
        Ecomm_Connector_Product_Adder::stop();
        Ecomm_Connector_Product_Adder::work();
        $this->assertSame([], $this->calls);

        $this->assertTrue(Ecomm_Connector_Product_Adder::again());
        Ecomm_Connector_Product_Adder::work();
        $this->assertCount(1, $this->calls);
    }

    public function test_disconnecting_forgets_the_run(): void
    {
        Functions\when('as_unschedule_all_actions')->justReturn(null);
        Ecomm_Connector_Product_Adder::start([1], false);
        Ecomm_Connector_Connect_Page::forget_connection();

        $this->assertNull(Ecomm_Connector_Product_Adder::status());
    }
}
