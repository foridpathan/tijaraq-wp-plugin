<?php

/**
 * Unit tests run without WordPress: WP functions are mocked per test with
 * Brain Monkey; the few WP classes the plugin type-hints are stubbed here.
 * (Integration against a real WP + WooCommerce install is covered by the
 * manual checklist in tijaraq-app/README.md.)
 */

require dirname(__DIR__).'/vendor/autoload.php';

define('ABSPATH', __DIR__.'/');
define('ECOMM_CONNECTOR_VERSION', 'test');
define('ECOMM_CONNECTOR_FILE', dirname(__DIR__).'/tijaraq.php');
define('ECOMM_CONNECTOR_PATH', dirname(__DIR__).'/');
define('ECOMM_CONNECTOR_AS_GROUP', 'ecomm-connector');
define('AUTH_KEY', 'test-auth-key');
define('SECURE_AUTH_KEY', 'test-secure-auth-key');

class WP_REST_Request
{
    private $method;

    private $route;

    private $headers;

    private $body;

    public function __construct(string $method, string $route, array $headers = [], string $body = '')
    {
        $this->method = $method;
        $this->route = $route;
        $this->headers = array_change_key_case($headers);
        $this->body = $body;
    }

    public function get_method()
    {
        return $this->method;
    }

    public function get_route()
    {
        return $this->route;
    }

    public function get_body()
    {
        return $this->body;
    }

    public function get_json_params()
    {
        return json_decode($this->body, true) ?: [];
    }

    public function get_header($key)
    {
        return $this->headers[strtolower(str_replace('-', '_', $key))] ?? null;
    }
}

class WP_REST_Response
{
    public $data;

    public $status;

    public function __construct($data = null, int $status = 200)
    {
        $this->data = $data;
        $this->status = $status;
    }
}

class WC_Product_Variable
{
    public function get_children()
    {
        return [];
    }
}

class WP_Error
{
    private $code;

    private $message;

    private $data;

    public function __construct($code = '', $message = '', $data = '')
    {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }

    public function get_error_message()
    {
        return $this->message;
    }

    public function get_error_data()
    {
        return $this->data;
    }
}

spl_autoload_register(function ($class_name) {
    if (strpos($class_name, 'Ecomm_Connector_') === 0) {
        require_once ECOMM_CONNECTOR_PATH.'includes/class-'.str_replace('_', '-', strtolower(substr($class_name, 16))).'.php';
    }
});
