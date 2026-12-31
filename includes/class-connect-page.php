<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Connect handshake, disconnect, and storage of the shared secret.
 *
 * The connect link comes from Tijaraq (token + callback_url). The
 * callback host is pinned to the Tijaraq platform host, so a crafted link
 * can't make an admin hand a fresh secret (and every future store event)
 * to someone else's server.
 */
class Ecomm_Connector_Connect_Page
{
    const OPTION_SECRET = 'ecomm_connector_shared_secret';
    const OPTION_WEBHOOK_URL = 'ecomm_connector_webhook_url';
    const OPTION_CONNECTED_AT = 'ecomm_connector_connected_at';

    /** Default platform host. Override with define('TIJARAQ_PLATFORM_HOST', '...') in wp-config.php for staging/dev. */
    const DEFAULT_PLATFORM_HOST = 'app.tijaraq.com';

    public static function init(): void
    {
        add_action('admin_menu', [ __CLASS__, 'register_menu' ]);
        add_action('admin_post_ecomm_connector_authorize', [ __CLASS__, 'handle_authorize' ]);
        add_action('admin_post_ecomm_connector_disconnect', [ __CLASS__, 'handle_disconnect' ]);
    }

    public static function register_menu(): void
    {
        // Hidden page: only reachable from the connect link Tijaraq builds.
        add_submenu_page(
            '',
            __('Connect to Tijaraq', 'tijaraq'),
            __('Tijaraq', 'tijaraq'),
            'manage_woocommerce',
            'ecomm-connector-connect',
            [ __CLASS__, 'render_connect_page' ]
        );
    }

    /** Hosts the connect callback may point at. */
    public static function allowed_hosts(): array
    {
        $host = defined('TIJARAQ_PLATFORM_HOST') ? (string) TIJARAQ_PLATFORM_HOST : self::DEFAULT_PLATFORM_HOST;

        return array_values(array_filter(array_map('strtolower', (array) apply_filters('tijaraq_allowed_platform_hosts', [ $host ]))));
    }

    /** The Tijaraq this store is connected to. */
    public static function host(): string
    {
        $host = wp_parse_url( (string) get_option(self::OPTION_WEBHOOK_URL), PHP_URL_HOST);

        return is_string($host) ? $host : ( self::allowed_hosts()[0] ?? self::DEFAULT_PLATFORM_HOST );
    }

    public static function is_allowed_platform_url( string $url ): bool
    {
        $parts = wp_parse_url($url);
        if (empty($parts['host']) || empty($parts['scheme'])) {
            return false;
        }

        $host = strtolower($parts['host']);
        $is_local = in_array($host, [ 'localhost', '127.0.0.1' ], true) || substr($host, -5) === '.test';

        // HTTPS only, except for local development hosts.
        if ($parts['scheme'] !== 'https' && !( $is_local && $parts['scheme'] === 'http' )) {
            return false;
        }

        return in_array($host, self::allowed_hosts(), true);
    }

    public static function render_connect_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to connect this store.', 'tijaraq'));
        }

        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: shown for confirmation; the POST that acts on it is nonce-checked.
        $callback_url = isset($_GET['callback_url']) ? esc_url_raw(wp_unslash($_GET['callback_url'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only: shown for confirmation; the POST that acts on it is nonce-checked.

        if ($token === '' || $callback_url === '') {
            wp_die(esc_html__('Missing or invalid connection request. Start the connection from Tijaraq, not from this page.', 'tijaraq'));
        }

        if (!self::is_allowed_platform_url($callback_url)) {
            wp_die(esc_html__('This connection request does not come from Tijaraq and was blocked.', 'tijaraq'));
        }

        echo '<div class="wrap"><h1>' . esc_html__('Connect to Tijaraq', 'tijaraq') . '</h1>';
        echo '<p>' . sprintf(
            /* translators: %s: platform host name */
            esc_html__('This store will send its products, stock and orders to %s.', 'tijaraq'),
            '<strong>' . esc_html( (string) wp_parse_url($callback_url, PHP_URL_HOST)) . '</strong>'
        ) . '</p>';

        if (self::is_connected()) {
            echo '<p>' . esc_html__('This store is already connected. Authorizing again replaces the existing connection.', 'tijaraq') . '</p>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ecomm_connector_authorize">';
        echo '<input type="hidden" name="token" value="' . esc_attr($token) . '">';
        echo '<input type="hidden" name="callback_url" value="' . esc_attr($callback_url) . '">';
        wp_nonce_field('ecomm_connector_authorize', 'ecomm_connector_nonce');
        submit_button(__('Authorize connection', 'tijaraq'));
        echo '</form></div>';
    }

    public static function handle_authorize(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to connect this store.', 'tijaraq'));
        }

        check_admin_referer('ecomm_connector_authorize', 'ecomm_connector_nonce');

        $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';
        $callback_url = isset($_POST['callback_url']) ? esc_url_raw(wp_unslash($_POST['callback_url'])) : '';

        if ($token === '' || $callback_url === '' || !self::is_allowed_platform_url($callback_url)) {
            wp_die(esc_html__('Missing or invalid connection request.', 'tijaraq'));
        }

        $secret = bin2hex(random_bytes(32));

        $response = wp_remote_post($callback_url, [
            'timeout' => 15,
            'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
            'body' => wp_json_encode([
                'site_url' => home_url(),
                'connection_token' => $token,
                'shared_secret' => $secret,
                'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : null,
                'plugin_version' => ECOMM_CONNECTOR_VERSION,
            ]),
        ]);

        if (is_wp_error($response)) {
            wp_die(esc_html__('Could not reach Tijaraq: ', 'tijaraq') . esc_html($response->get_error_message()));
        }

        $status = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        $webhook_url = is_array($body) && !empty($body['webhook_url']) ? esc_url_raw($body['webhook_url']) : '';

        if ($status < 200 || $status >= 300 || $webhook_url === '' || !self::is_allowed_platform_url($webhook_url)) {
            wp_die(esc_html__('Tijaraq rejected the connection. The connect link may have expired - start again from Tijaraq.', 'tijaraq'));
        }

        self::store_secret($secret);
        update_option(self::OPTION_WEBHOOK_URL, $webhook_url, false);
        update_option(self::OPTION_CONNECTED_AT, current_time('mysql'), false);

        $redirect_url = !empty($body['redirect_url']) ? esc_url_raw($body['redirect_url']) : '';
        if ($redirect_url === '' || !self::is_allowed_platform_url($redirect_url)) {
            $redirect_url = admin_url('admin.php?page=ecomm-connector-status&connected=1');
        }

        wp_redirect($redirect_url); // phpcs:ignore WordPress.Security.SafeRedirect -- host checked against the platform allow-list above.
        exit;
    }

    public static function handle_disconnect(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'tijaraq'));
        }

        check_admin_referer('ecomm_connector_disconnect', 'ecomm_connector_disconnect_nonce');

        // Tell Tijaraq first (signed, best effort), then forget the secret.
        Ecomm_Connector_Api_Client::request('POST', 'disconnect', []);
        self::forget_connection();

        wp_safe_redirect(admin_url('admin.php?page=ecomm-connector-status&disconnected=1'));
        exit;
    }

    public static function is_connected(): bool
    {
        return self::get_secret() !== '' && (string) get_option(self::OPTION_WEBHOOK_URL) !== '';
    }

    public static function forget_connection(): void
    {
        delete_option(self::OPTION_SECRET);
        delete_option(self::OPTION_WEBHOOK_URL);
        delete_option(self::OPTION_CONNECTED_AT);
        // The numbers in it belong to the account that was connected.
        delete_option(Ecomm_Connector_Product_Adder::OPTION_RUN);
        delete_transient(Ecomm_Connector_Overview::TRANSIENT);

        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], ECOMM_CONNECTOR_AS_GROUP);
        }
    }

    /**
     * The secret is stored encrypted with a key derived from this site's
     * AUTH_KEY/SECURE_AUTH_KEY salts (not autoloaded), so a database dump
     * alone doesn't reveal it. Values saved by v0.2 (plain hex) are read
     * as-is and re-encrypted on the next save.
     */
    public static function get_secret(): string
    {
        $stored = (string) get_option(self::OPTION_SECRET, '');
        if ($stored === '') {
            return '';
        }

        if (strpos($stored, 'enc:') !== 0) {
            return $stored;
        }

        $raw = base64_decode(substr($stored, 4), true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- HMAC signature / ciphertext encoding.
        if ($raw === false || strlen($raw) < 29 || !function_exists('openssl_decrypt')) {
            return '';
        }

        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);

        return $plain === false ? '' : $plain;
    }

    public static function store_secret( string $secret ): void
    {
        $value = $secret;

        if (function_exists('openssl_encrypt')) {
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($secret, 'aes-256-gcm', self::encryption_key(), OPENSSL_RAW_DATA, $iv, $tag);
            if ($cipher !== false) {
                $value = 'enc:' . base64_encode($iv . $tag . $cipher); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- HMAC signature / ciphertext encoding.
            }
        }

        update_option(self::OPTION_SECRET, $value, false);
    }

    private static function encryption_key(): string
    {
        $material = ( defined('AUTH_KEY') ? AUTH_KEY : '' ) . ( defined('SECURE_AUTH_KEY') ? SECURE_AUTH_KEY : '' ) . 'tijaraq-shared-secret';

        return hash('sha256', $material, true);
    }
}
