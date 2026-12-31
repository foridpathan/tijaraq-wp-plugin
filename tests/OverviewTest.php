<?php

use Brain\Monkey\Functions;

require_once __DIR__.'/TestCase.php';

final class OverviewTest extends Tijaraq_TestCase
{
    private $answer;

    private $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);
        defined('MINUTE_IN_SECONDS') || define('MINUTE_IN_SECONDS', 60);
        foreach ([ 'esc_html', 'esc_attr', 'esc_html__' ] as $name) {
            Functions\when($name)->alias(function ($text) {
                return htmlspecialchars((string) $text, ENT_QUOTES);
            });
        }
        Functions\when('esc_url')->returnArg(1);
        Functions\when('wp_kses_post')->returnArg(1);
        Functions\when('number_format_i18n')->alias('number_format');
        Functions\when('admin_url')->alias(function ($path = '') {
            return 'https://shop.example.test/wp-admin/'.$path;
        });
        Functions\when('wp_date')->alias(function ($format, $time) {
            return gmdate('Y-m-d', $time);
        });
        Functions\when('wc_price')->alias(function ($amount, $args) {
            return number_format($amount, 2).' '.$args['currency'];
        });
        Functions\when('is_wp_error')->alias(function ($thing) {
            return $thing instanceof WP_Error;
        });
        Functions\when('wp_remote_get')->alias(function () {
            $this->calls++;

            return $this->answer;
        });
        Functions\when('wp_remote_retrieve_response_code')->alias(function ($response) {
            return $response['code'];
        });
        Functions\when('wp_remote_retrieve_body')->alias(function ($response) {
            return json_encode($response['body']);
        });
        $this->connect();
    }

    private function overview(array $change = []): array
    {
        return array_replace([
            'sales' => [ 'currency' => 'BDT', 'net' => '150.00', 'orders' => 3, 'average' => '50.00', 'before' => [ 'net' => '100.00', 'orders' => 0 ], 'days' => [ [ 'date' => '2026-06-01', 'orders' => 3, 'net' => '150.00' ], [ 'date' => '2026-06-02', 'orders' => 0, 'net' => '0.00' ] ] ],
            'recent' => [ [ 'name' => '<b>7</b>', 'total' => '50.00', 'currency' => 'BDT', 'at' => '2026-06-01T10:00:00+00:00', 'status' => 'open', 'payment' => 'paid', 'url' => 'https://app.tijaraq.com/o/7' ] ],
            'stock' => [ 'matched' => 3, 'out' => 1, 'low' => 2, 'waiting' => 0, 'sent_at' => null ], 'missing' => 4, 'failed' => 0,
            'plan' => [ 'name' => 'Growth', 'status' => 'trialing', 'interval' => 'month', 'amount' => '99.00', 'currency' => 'USD', 'trial_ends_at' => gmdate('c', time() + 2 * 86400 - 60), 'period_end' => null, 'ends_at' => null, 'usage' => [ [ 'key' => 'orders.monthly', 'used' => 40, 'limit' => 2500, 'status' => 'ok' ], [ 'key' => 'products.max', 'used' => 9, 'limit' => null, 'status' => 'ok' ] ], 'url' => 'https://app.tijaraq.com/billing' ],
            'links' => [ 'store' => 'https://app.tijaraq.com/s', 'products' => 'https://evil.example/p', 'activity' => 'https://app.tijaraq.com/a', 'setup' => 'https://app.tijaraq.com/setup' ],
            'store' => [ 'name' => 'Shop', 'setup' => true, 'products' => 3, 'unmatched' => 0 ],
        ], $change);
    }

    public function test_shows_the_numbers_and_asks_once_a_minute(): void
    {
        $this->answer = [ 'code' => 200, 'body' => [ 'data' => $this->overview() ] ];
        $html = Ecomm_Connector_Overview::load();
        Ecomm_Connector_Overview::load();

        $this->assertSame(1, $this->calls);
        $this->assertStringContainsString('150.00 BDT', $html['main']);
        $this->assertStringContainsString('↑ 50%', $html['main']);
        $this->assertStringContainsString('Days left in your trial: 2', $html['main']);
        $this->assertStringContainsString('99.00 USD per month', $html['plan']);
        $this->assertStringContainsString('40 / 2,500', $html['plan']);
        $this->assertStringContainsString('9 · Unlimited', $html['plan']);
    }

    public function test_escapes_text_and_links_only_to_tijaraq(): void
    {
        $this->answer = [ 'code' => 200, 'body' => [ 'data' => $this->overview() ] ];
        $html = Ecomm_Connector_Overview::load()['main'];

        $this->assertStringNotContainsString('<b>7</b>', $html);
        $this->assertStringContainsString('https://app.tijaraq.com/o/7', $html);
        $this->assertStringNotContainsString('evil.example', $html);
    }

    public function test_works_without_a_plan_or_sales(): void
    {
        $this->answer = [ 'code' => 200, 'body' => [ 'data' => $this->overview([ 'plan' => null, 'stock' => null, 'missing' => null, 'recent' => [], 'sales' => [ 'currency' => 'BDT', 'net' => '0.00', 'orders' => 0, 'average' => '0.00', 'before' => [ 'net' => '0.00', 'orders' => 0 ], 'days' => [] ] ]) ] ];
        $html = Ecomm_Connector_Overview::load();

        $this->assertSame('', $html['plan']);
        $this->assertStringContainsString('New orders of this store appear here.', $html['main']);
        $this->assertStringNotContainsString('tijaraq-chart', $html['main']);
    }

    public function test_an_older_tijaraq_is_not_an_error(): void
    {
        $this->answer = [ 'code' => 404, 'body' => [] ];
        $this->assertStringContainsString('Syncing works as usual', Ecomm_Connector_Overview::load()['main']);
        $this->answer = [ 'code' => 500, 'body' => [] ];
        $this->assertStringContainsString('HTTP', Ecomm_Connector_Overview::load()['main']);
    }
}
