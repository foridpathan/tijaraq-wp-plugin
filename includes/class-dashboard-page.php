<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Top-level "Tijaraq" admin page: Connection, Sync log (filter + retry),
 * Settings (stored on Tijaraq, per connection) and Health check.
 */
class Ecomm_Connector_Dashboard_Page
{
    const SLUG = 'ecomm-connector-status';
    const LOG_PER_PAGE = 25;

    public static function init(): void
    {
        add_action('admin_menu', [ __CLASS__, 'register_menu' ]);
        add_action('admin_post_ecomm_connector_resync', [ __CLASS__, 'handle_resync' ]);
        add_action('admin_post_ecomm_connector_save_settings', [ __CLASS__, 'handle_save_settings' ]);
        add_action('admin_enqueue_scripts', [ __CLASS__, 'enqueue' ]);
    }

    public static function register_menu(): void
    {
        add_menu_page(__('Tijaraq', 'tijaraq'), __('Tijaraq', 'tijaraq'), 'manage_woocommerce', self::SLUG, [ __CLASS__, 'render' ], 'dashicons-randomize', 56);
    }

    public static function enqueue( $hook ): void
    {
        if ($hook !== 'toplevel_page_' . self::SLUG) {
            return;
        }

        wp_enqueue_style('ecomm-connector-product-mapping', plugins_url('assets/product-mapping.css', ECOMM_CONNECTOR_FILE), [], ECOMM_CONNECTOR_VERSION);
        wp_enqueue_script('ecomm-connector-admin', plugins_url('assets/admin.js', ECOMM_CONNECTOR_FILE), [ 'jquery' ], ECOMM_CONNECTOR_VERSION, true);
        wp_localize_script('ecomm-connector-admin', 'EcommConnectorAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(Ecomm_Connector_Ajax_Handlers::NONCE_ACTION),
            'i18n' => [ 'queued' => __('Queued', 'tijaraq'), 'failed' => __('Could not retry', 'tijaraq') ],
        ]);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab is shown.
        if (!isset($_GET['tab']) || $_GET['tab'] !== 'products' || !Ecomm_Connector_Connect_Page::is_connected()) {
            return;
        }

        wp_enqueue_script('ecomm-connector-add-products', plugins_url('assets/add-products.js', ECOMM_CONNECTOR_FILE), [ 'jquery' ], ECOMM_CONNECTOR_VERSION, true);
        wp_localize_script('ecomm-connector-add-products', 'TijaraqAddProducts', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(Ecomm_Connector_Ajax_Handlers::NONCE_ACTION),
            'i18n' => [
                'loading' => __('Loading…', 'tijaraq'),
                'error' => __('Something went wrong. Try again.', 'tijaraq'),
                'empty' => __('This store has every product of Tijaraq that fits.', 'tijaraq'),
                'allCategories' => __('All categories', 'tijaraq'),
                /* translators: %s: number of products */
                'addSelected' => __('Add selected (%s)', 'tijaraq'),
                /* translators: %s: number of products */
                'addAll' => __('Add all (%s)', 'tijaraq'),
                /* translators: %s: number of products */
                'confirmAll' => __('Add %s products to this store? Products that look like one you already have are left out.', 'tijaraq'),
                /* translators: %s: number of variants */
                'variants' => __('%s variants', 'tijaraq'),
                /* translators: %s: name of a product in this store */
                'similar' => __('Looks like "%s" in this store. If it is the same, match it on that product instead.', 'tijaraq'),
                /* translators: 1: page, 2: number of pages */
                'page' => __('Page %1$s of %2$s', 'tijaraq'),
                /* translators: %s: name of a product */
                'select' => __('Select %s', 'tijaraq'),
                /* translators: 1: finished products, 2: all products */
                'running' => __('Adding products: %1$s of %2$s. You can leave this page.', 'tijaraq'),
                /* translators: 1: added products, 2: failed products */
                'finished' => __('Done: %1$s added, %2$s not added.', 'tijaraq'),
                /* translators: %s: number of products */
                'stopped' => __('Stopped. %s products are left.', 'tijaraq'),
                'stop' => __('Stop', 'tijaraq'),
                'continue' => __('Continue', 'tijaraq'),
                'again' => __('Try again', 'tijaraq'),
                'open' => __('Open product', 'tijaraq'),
            ],
        ]);
    }

    private static function tabs(): array
    {
        return [
            'connection' => __('Connection', 'tijaraq'),
            'products' => __('Add products', 'tijaraq'),
            'log' => __('Sync log', 'tijaraq'),
            'settings' => __('Settings', 'tijaraq'),
            'health' => __('Health check', 'tijaraq'),
        ];
    }

    public static function render(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to view this page.', 'tijaraq'));
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only tab/notice switches.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'connection';
        $tab = array_key_exists($tab, self::tabs()) ? $tab : 'connection';

        echo '<div class="wrap"><h1>' . esc_html__('Tijaraq', 'tijaraq') . '</h1>';

        $notices = [
            'connected' => __('Store connected to Tijaraq.', 'tijaraq'),
            'disconnected' => __('Store disconnected from Tijaraq.', 'tijaraq'),
            'resynced' => __('Connection check sent - see the sync log shortly.', 'tijaraq'),
            'saved' => __('Settings saved.', 'tijaraq'),
        ];
        foreach ($notices as $flag => $message) {
            if (isset($_GET[ $flag ])) {
                echo '<div class="notice notice-success is-dismissible"><p>' . esc_html($message) . '</p></div>';
            }
        }
        if (isset($_GET['error'])) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html(sanitize_text_field(wp_unslash($_GET['error']))) . '</p></div>';
        }
        // phpcs:enable

        echo '<nav class="nav-tab-wrapper">';
        foreach (self::tabs() as $key => $label) {
            printf('<a href="%s" class="nav-tab %s">%s</a>', esc_url(admin_url('admin.php?page=' . self::SLUG . '&tab=' . $key)), $key === $tab ? 'nav-tab-active' : '', esc_html($label));
        }
        echo '</nav><div style="max-width:960px;margin-top:16px;">';

        switch ($tab) {
            case 'products':
                self::render_products();
                break;
            case 'log':
                self::render_log();
                break;
            case 'settings':
                self::render_settings();
                break;
            case 'health':
                self::render_health();
                break;
            default:
                self::render_connection();
        }

        echo '</div></div>';
    }

    private static function render_connection(): void
    {
        $connected = Ecomm_Connector_Connect_Page::is_connected();

        echo '<table class="widefat striped"><tbody>';
        echo '<tr><th style="width:200px;">' . esc_html__('Status', 'tijaraq') . '</th><td>';
        echo $connected
            ? '<span class="ecomm-connector-status is-synced">' . esc_html__('Connected', 'tijaraq') . '</span>'
            : '<span class="ecomm-connector-status is-failed">' . esc_html__('Not connected', 'tijaraq') . '</span>';
        echo '</td></tr>';
        echo '<tr><th>' . esc_html__('Site URL', 'tijaraq') . '</th><td>' . esc_html(home_url()) . '</td></tr>';
        echo '<tr><th>' . esc_html__('Connected at', 'tijaraq') . '</th><td>' . esc_html( (string) get_option(Ecomm_Connector_Connect_Page::OPTION_CONNECTED_AT, '-')) . '</td></tr>';
        echo '<tr><th>' . esc_html__('Tijaraq host', 'tijaraq') . '</th><td>' . esc_html(implode(', ', Ecomm_Connector_Connect_Page::allowed_hosts())) . '</td></tr>';
        echo '</tbody></table>';

        if (!$connected) {
            echo '<p>' . esc_html__('Start the connection from Tijaraq: Sales channels › Connect store › WooCommerce.', 'tijaraq') . '</p>';

            return;
        }

        echo '<div style="display:flex;gap:8px;margin-top:12px;">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ecomm_connector_resync">';
        wp_nonce_field('ecomm_connector_resync', 'ecomm_connector_resync_nonce');
        submit_button(__('Run connection check', 'tijaraq'), 'secondary', 'submit', false);
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'' . esc_js(__('Disconnect this store from Tijaraq? Stock and orders stop syncing until you reconnect from Tijaraq.', 'tijaraq')) . '\');">';
        echo '<input type="hidden" name="action" value="ecomm_connector_disconnect">';
        wp_nonce_field('ecomm_connector_disconnect', 'ecomm_connector_disconnect_nonce');
        submit_button(__('Disconnect', 'tijaraq'), 'delete', 'submit', false);
        echo '</form></div>';
    }

    /** The list itself is filled in by assets/add-products.js. */
    private static function render_products(): void
    {
        if (!Ecomm_Connector_Connect_Page::is_connected()) {
            echo '<p>' . esc_html__('Connect this store to Tijaraq first.', 'tijaraq') . '</p>';

            return;
        }

        echo '<div id="tijaraq-add-products">';
        echo '<p>' . esc_html__('These products are in Tijaraq but not in this store. Add them with their variants, prices, stock and photos. The photos are saved in the media library of this store.', 'tijaraq') . '</p>';
        echo '<div class="tijaraq-run" role="status" hidden></div>';
        echo '<form class="tijaraq-filter">';
        echo '<label class="screen-reader-text" for="tijaraq-q">' . esc_html__('Search products', 'tijaraq') . '</label>';
        echo '<input type="search" id="tijaraq-q" placeholder="' . esc_attr__('Name, SKU or barcode', 'tijaraq') . '"> ';
        echo '<label class="screen-reader-text" for="tijaraq-category">' . esc_html__('Category', 'tijaraq') . '</label>';
        echo '<select id="tijaraq-category"><option value="">' . esc_html__('All categories', 'tijaraq') . '</option></select> ';
        submit_button(__('Search', 'tijaraq'), 'secondary', '', false);
        echo '</form>';
        echo '<table class="widefat striped"><thead><tr><td class="check-column"><label class="screen-reader-text" for="tijaraq-page-all">' . esc_html__('Select this page', 'tijaraq') . '</label><input type="checkbox" id="tijaraq-page-all"></td>';
        echo '<th class="tijaraq-photo"><span class="screen-reader-text">' . esc_html__('Photo', 'tijaraq') . '</span></th><th>' . esc_html__('Product', 'tijaraq') . '</th><th>' . esc_html__('Category', 'tijaraq') . '</th>';
        echo '<th class="tijaraq-number">' . esc_html__('Price', 'tijaraq') . '</th><th class="tijaraq-number">' . esc_html__('Stock', 'tijaraq') . '</th></tr></thead><tbody></tbody></table>';
        echo '<div class="tijaraq-pages"><button type="button" class="button tijaraq-previous">' . esc_html__('Previous', 'tijaraq') . '</button> <span></span> <button type="button" class="button tijaraq-next">' . esc_html__('Next', 'tijaraq') . '</button></div>';
        echo '<fieldset class="tijaraq-status"><legend>' . esc_html__('Add them as', 'tijaraq') . '</legend>';
        echo '<label><input type="radio" name="tijaraq-publish" value="0" checked> ' . esc_html__('Draft, so you can check them first', 'tijaraq') . '</label>';
        echo '<label><input type="radio" name="tijaraq-publish" value="1"> ' . esc_html__('Published, for sale at once', 'tijaraq') . '</label></fieldset>';
        echo '<p><button type="button" class="button button-primary tijaraq-add-selected" disabled></button> <button type="button" class="button tijaraq-add-all" disabled></button></p>';
        echo '<p class="description">' . esc_html__('Afterwards Tijaraq keeps only the stock up to date. Names, descriptions, photos and prices you change here stay as you leave them.', 'tijaraq') . '</p>';
        echo '</div>';
    }

    private static function render_log(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : '';
        $type = isset($_GET['event_type']) ? sanitize_text_field(wp_unslash($_GET['event_type'])) : '';
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
        // phpcs:enable

        $result = Ecomm_Connector_Event_Log::query([ 'status' => $status, 'event_type' => $type ], self::LOG_PER_PAGE, ( $paged - 1 ) * self::LOG_PER_PAGE);
        $statuses = [ '' => __('All statuses', 'tijaraq'), 'sent' => __('Sent', 'tijaraq'), 'retrying' => __('Retrying', 'tijaraq'), 'failed' => __('Failed', 'tijaraq'), 'requeued' => __('Requeued', 'tijaraq') ];
        $types = [ '', 'product.created', 'product.updated', 'product.deleted', 'product.stock_updated', 'variation.stock_updated', 'order.created', 'order.status_changed', 'order.refunded', 'connection.ping' ];

        echo '<form method="get" style="margin-bottom:12px;display:flex;gap:8px;">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::SLUG) . '"><input type="hidden" name="tab" value="log">';
        echo '<select name="status">';
        foreach ($statuses as $value => $label) {
            printf('<option value="%s" %s>%s</option>', esc_attr($value), selected($status, $value, false), esc_html($label));
        }
        echo '</select><select name="event_type">';
        foreach ($types as $value) {
            printf('<option value="%s" %s>%s</option>', esc_attr($value), selected($type, $value, false), esc_html($value === '' ? __('All events', 'tijaraq') : $value));
        }
        echo '</select>';
        submit_button(__('Filter', 'tijaraq'), 'secondary', '', false);
        echo '</form>';

        if (empty($result['rows'])) {
            echo '<p>' . esc_html__('No events yet.', 'tijaraq') . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach ([ __('Event', 'tijaraq'), __('Status', 'tijaraq'), __('Attempt', 'tijaraq'), __('Response', 'tijaraq'), __('Error', 'tijaraq'), __('When', 'tijaraq'), '' ] as $heading) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ($result['rows'] as $row) {
            $class = $row['status'] === 'sent' ? 'is-synced' : ( $row['status'] === 'failed' ? 'is-failed' : 'is-pending' );
            echo '<tr>';
            echo '<td>' . esc_html($row['event_type']) . '</td>';
            echo '<td><span class="ecomm-connector-status ' . esc_attr($class) . '">' . esc_html($statuses[ $row['status'] ] ?? $row['status']) . '</span></td>';
            echo '<td>' . esc_html( (string) $row['attempt_count']) . '</td>';
            echo '<td>' . esc_html($row['response_code'] ? (string) $row['response_code'] : '-') . '</td>';
            echo '<td>' . esc_html( (string) ( $row['error_message'] ?? '' )) . '</td>';
            echo '<td>' . esc_html($row['created_at']) . '</td>';
            echo '<td>';
            if ($row['status'] === 'failed') {
                echo '<button type="button" class="button button-small ecomm-connector-retry-event" data-event-id="' . esc_attr($row['event_id']) . '">' . esc_html__('Retry', 'tijaraq') . '</button>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';

        $pages = (int) ceil($result['total'] / self::LOG_PER_PAGE);
        if ($pages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links([
                'base' => add_query_arg('paged', '%#%'),
                'format' => '',
                'current' => $paged,
                'total' => $pages,
            ])) . '</div></div>';
        }
    }

    private static function render_settings(): void
    {
        if (!Ecomm_Connector_Connect_Page::is_connected()) {
            echo '<p>' . esc_html__('Connect this store to Tijaraq first.', 'tijaraq') . '</p>';

            return;
        }

        $result = Ecomm_Connector_Api_Client::request('GET', 'settings', []);
        if (is_wp_error($result)) {
            echo '<div class="notice notice-error inline"><p>' . esc_html($result->get_error_message()) . '</p></div>';

            return;
        }
        $settings = $result['data'] ?? [];

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ecomm_connector_save_settings">';
        wp_nonce_field('ecomm_connector_save_settings', 'ecomm_connector_settings_nonce');
        echo '<table class="form-table"><tbody>';

        echo '<tr><th>' . esc_html__('Stock', 'tijaraq') . '</th><td><p>' . esc_html__('Tijaraq sends its stock numbers to this store. Change stock in Tijaraq: a number that is changed here is set back.', 'tijaraq') . '</p></td></tr>';

        echo '<tr><th><label for="tq-buffer">' . esc_html__('Safety buffer', 'tijaraq') . '</label></th><td><input id="tq-buffer" type="number" min="0" name="buffer_stock" value="' . esc_attr( (string) ( $settings['buffer_stock'] ?? 0 )) . '" class="small-text"> <p class="description">' . esc_html__('Units held back from WooCommerce to avoid overselling.', 'tijaraq') . '</p></td></tr>';

        echo '<tr><th>' . esc_html__('Mapping', 'tijaraq') . '</th><td><label><input type="checkbox" name="auto_map" value="1" ' . checked(!empty($settings['auto_map']), true, false) . '> ' . esc_html__('Map products automatically when SKU or barcode match exactly', 'tijaraq') . '</label></td></tr>';
        echo '<tr><th>' . esc_html__('Notifications', 'tijaraq') . '</th><td><label><input type="checkbox" name="notify_sync_failures" value="1" ' . checked(!empty($settings['notify_sync_failures']), true, false) . '> ' . esc_html__('Notify me in Tijaraq when a sync fails', 'tijaraq') . '</label></td></tr>';

        echo '</tbody></table>';
        submit_button(__('Save settings', 'tijaraq'));
        echo '</form>';
    }

    public static function handle_save_settings(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'tijaraq'));
        }
        check_admin_referer('ecomm_connector_save_settings', 'ecomm_connector_settings_nonce');

        $result = Ecomm_Connector_Api_Client::request('POST', 'settings', [
            'sync_direction' => 'push_only',
            'buffer_stock' => isset($_POST['buffer_stock']) ? absint($_POST['buffer_stock']) : 0,
            'auto_map' => !empty($_POST['auto_map']),
            'notify_sync_failures' => !empty($_POST['notify_sync_failures']),
        ]);

        $args = is_wp_error($result) ? [ 'error' => rawurlencode($result->get_error_message()) ] : [ 'saved' => 1 ];
        wp_safe_redirect(add_query_arg(array_merge([ 'page' => self::SLUG, 'tab' => 'settings' ], $args), admin_url('admin.php')));
        exit;
    }

    private static function render_health(): void
    {
        global $wp_version;

        $as_pending = function_exists('as_get_scheduled_actions') ? count(as_get_scheduled_actions([ 'group' => ECOMM_CONNECTOR_AS_GROUP, 'status' => 'pending', 'per_page' => 500 ], 'ids')) : null;
        $as_failed = function_exists('as_get_scheduled_actions') ? count(as_get_scheduled_actions([ 'group' => ECOMM_CONNECTOR_AS_GROUP, 'status' => 'failed', 'per_page' => 500 ], 'ids')) : null;
        $last_ok = Ecomm_Connector_Event_Log::last_success_at();
        $ping = Ecomm_Connector_Connect_Page::is_connected() ? Ecomm_Connector_Api_Client::request('GET', 'settings', []) : null;

        $checks = [
            [ __('WordPress', 'tijaraq'), $wp_version, version_compare($wp_version, '6.4', '>=') ],
            [ __('WooCommerce', 'tijaraq'), defined('WC_VERSION') ? WC_VERSION : '-', defined('WC_VERSION') && version_compare(WC_VERSION, '8.2', '>=') ],
            [ __('PHP', 'tijaraq'), PHP_VERSION, version_compare(PHP_VERSION, '7.4', '>=') ],
            [ __('OpenSSL (secret encryption)', 'tijaraq'), function_exists('openssl_encrypt') ? __('Available', 'tijaraq') : __('Missing', 'tijaraq'), function_exists('openssl_encrypt') ],
            [ __('Action Scheduler', 'tijaraq'), $as_pending === null ? __('Missing', 'tijaraq') : sprintf(/* translators: 1: pending, 2: failed */ __('%1$d pending, %2$d failed', 'tijaraq'), $as_pending, $as_failed), $as_pending !== null && $as_pending < 500 ],
            [ __('WP-Cron', 'tijaraq'), defined('DISABLE_WP_CRON') && DISABLE_WP_CRON ? __('Disabled (needs a server cron)', 'tijaraq') : __('Enabled', 'tijaraq'), true ],
            [ __('Last event delivered', 'tijaraq'), $last_ok ?: __('Never', 'tijaraq'), (bool) $last_ok ],
            [ __('Failed deliveries (stored)', 'tijaraq'), (string) Ecomm_Connector_Event_Log::count_by_status('failed'), Ecomm_Connector_Event_Log::count_by_status('failed') === 0 ],
            [ __('Round trip to Tijaraq', 'tijaraq'), $ping === null ? __('Not connected', 'tijaraq') : ( is_wp_error($ping) ? $ping->get_error_message() : __('OK', 'tijaraq') ), $ping !== null && !is_wp_error($ping) ],
        ];

        echo '<table class="widefat striped"><tbody>';
        foreach ($checks as [$label, $value, $ok]) {
            echo '<tr><th style="width:240px;">' . esc_html($label) . '</th><td>' . esc_html( (string) $value) . '</td><td style="width:60px;">';
            echo $ok ? '<span class="ecomm-connector-status is-synced">OK</span>' : '<span class="ecomm-connector-status is-failed">!</span>';
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /** Sends a connection.ping event through the normal pipeline (visible in the sync log). */
    public static function handle_resync(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have permission to do this.', 'tijaraq'));
        }

        check_admin_referer('ecomm_connector_resync', 'ecomm_connector_resync_nonce');

        as_enqueue_async_action(Ecomm_Connector_Event_Sender::HOOK, [
            'event_id' => wp_generate_uuid4(),
            'event_type' => 'connection.ping',
            'data' => [ 'site_url' => home_url() ],
            'attempt' => 1,
        ], ECOMM_CONNECTOR_AS_GROUP);

        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG . '&tab=log&resynced=1'));
        exit;
    }
}
