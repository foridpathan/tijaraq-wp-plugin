<?php

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

abstract class Tijaraq_TestCase extends TestCase
{
    /** In-memory wp_options / transients. */
    protected $options = [];

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        $options = &$this->options;
        Functions\when('get_option')->alias(function ($key, $default = false) use (&$options) {
            return array_key_exists($key, $options) ? $options[$key] : $default;
        });
        Functions\when('update_option')->alias(function ($key, $value) use (&$options) {
            $options[$key] = $value;

            return true;
        });
        Functions\when('delete_option')->alias(function ($key) use (&$options) {
            unset($options[$key]);

            return true;
        });
        Functions\when('get_transient')->alias(function ($key) use (&$options) {
            return $options['_transient_'.$key] ?? false;
        });
        Functions\when('set_transient')->alias(function ($key, $value) use (&$options) {
            $options['_transient_'.$key] = $value;

            return true;
        });
        Functions\when('delete_transient')->alias(function ($key) use (&$options) {
            unset($options['_transient_'.$key]);

            return true;
        });
        Functions\when('wp_parse_url')->alias('parse_url');
        Functions\when('home_url')->justReturn('https://shop.example.test');
        Functions\when('wp_generate_uuid4')->alias(function () {
            return sprintf('%04x%04x-%04x-4%03x-%04x-%04x%04x%04x', mt_rand(0, 0xFFFF), mt_rand(0, 0xFFFF), mt_rand(0, 0xFFFF), mt_rand(0, 0xFFF), mt_rand(0x8000, 0xBFFF), mt_rand(0, 0xFFFF), mt_rand(0, 0xFFFF), mt_rand(0, 0xFFFF));
        });
        Functions\when('__')->returnArg(1);
        Functions\when('sanitize_text_field')->returnArg(1);
        Functions\when('absint')->alias(function ($value) {
            return abs((int) $value);
        });
        Functions\when('apply_filters')->returnArg(2);
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    protected function connect(string $secret = 'test-shared-secret-0123456789abcdef0123456789abcdef'): string
    {
        Ecomm_Connector_Connect_Page::store_secret($secret);
        $this->options[Ecomm_Connector_Connect_Page::OPTION_WEBHOOK_URL] = 'https://app.tijaraq.com/woocommerce/webhook';

        return $secret;
    }
}
