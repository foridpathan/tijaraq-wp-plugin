<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The first tab of the Tijaraq page: what this store sold, its latest orders,
 * stock, products and plan. The numbers come from Tijaraq, so the page loads
 * first and asks for them afterwards (assets/admin.js). An older Tijaraq does
 * not know them; then only what this site knows itself is shown.
 */
class Ecomm_Connector_Overview
{
    const TRANSIENT = 'ecomm_connector_overview';

    public static function render(): void
    {
        if (!Ecomm_Connector_Connect_Page::is_connected()) {
            self::render_welcome();

            return;
        }

        echo '<div class="tijaraq-columns"><div class="tijaraq-main">';
        echo '<div id="tijaraq-overview" aria-live="polite" aria-busy="true"><div class="tijaraq-card tijaraq-loading"><span class="spinner is-active"></span> ' . esc_html__('Loading…', 'tijaraq') . '</div></div>';
        echo '</div><div class="tijaraq-side"><div id="tijaraq-plan"></div>';
        self::render_deliveries();
        self::render_connection();
        echo '</div></div>';
    }

    /** How to begin, for a store that is not connected. */
    private static function render_welcome(): void
    {
        $steps = [
            [ __('Sign in to Tijaraq', 'tijaraq'), __('Or make an account there first.', 'tijaraq') ],
            [ __('Connect this store', 'tijaraq'), __('Choose Sales channels › Connect store › WooCommerce and enter the address below.', 'tijaraq') ],
            [ __('Confirm here', 'tijaraq'), __('You come back to this site to allow the connection. Then you choose which products to bring over.', 'tijaraq') ],
        ];

        echo '<div class="tijaraq-card tijaraq-welcome"><h2>' . esc_html__('Connect this store to Tijaraq', 'tijaraq') . '</h2>';
        echo '<p>' . esc_html__('Products, stock, orders and couriers of all your sales channels in one place.', 'tijaraq') . '</p><ol class="tijaraq-steps">';
        foreach ($steps as [$title, $text]) {
            echo '<li><strong>' . esc_html($title) . '</strong><span>' . esc_html($text) . '</span></li>';
        }
        echo '</ol><p><code>' . esc_html(home_url()) . '</code></p>';
        echo '<p><a class="button button-primary button-hero" href="' . esc_url('https://' . ( Ecomm_Connector_Connect_Page::allowed_hosts()[0] ?? Ecomm_Connector_Connect_Page::DEFAULT_PLATFORM_HOST )) . '" target="_blank" rel="noopener">' . esc_html__('Open Tijaraq', 'tijaraq') . '</a></p></div>';
    }

    /** What this site sent, by its own log. */
    private static function render_deliveries(): void
    {
        $failed = Ecomm_Connector_Event_Log::count_by_status('failed');
        $last = Ecomm_Connector_Event_Log::last_success_at();
        $log = admin_url('admin.php?page=' . Ecomm_Connector_Dashboard_Page::SLUG . '&tab=log');

        echo '<div class="tijaraq-card"><h2>' . esc_html__('Sent to Tijaraq', 'tijaraq') . '</h2><dl class="tijaraq-facts">';
        self::fact(__('Last delivery', 'tijaraq'), esc_html($last ? self::when($last) : __('Never', 'tijaraq')));
        self::fact(
            __('Failed', 'tijaraq'),
            $failed === 0
                ? self::badge(__('None', 'tijaraq'), 'is-synced')
                : '<a href="' . esc_url($log . '&status=failed') . '">' . self::badge(number_format_i18n($failed), 'is-failed') . '</a>'
        );
        echo '</dl><p><a href="' . esc_url($log) . '">' . esc_html__('Open the sync log', 'tijaraq') . '</a></p></div>';
    }

    private static function render_connection(): void
    {
        $since = (string) get_option(Ecomm_Connector_Connect_Page::OPTION_CONNECTED_AT, '');

        echo '<div class="tijaraq-card"><h2>' . esc_html__('Connection', 'tijaraq') . '</h2><dl class="tijaraq-facts">';
        self::fact(__('This store', 'tijaraq'), esc_html( (string) wp_parse_url(home_url(), PHP_URL_HOST)));
        self::fact(__('Tijaraq', 'tijaraq'), esc_html(Ecomm_Connector_Connect_Page::host()));
        self::fact(__('Since', 'tijaraq'), esc_html($since === '' ? '-' : (string) mysql2date(get_option('date_format'), $since)));
        self::fact(__('Plugin', 'tijaraq'), esc_html(ECOMM_CONNECTOR_VERSION));
        echo '</dl><div class="tijaraq-actions">';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ecomm_connector_resync">';
        wp_nonce_field('ecomm_connector_resync', 'ecomm_connector_resync_nonce');
        submit_button(__('Run connection check', 'tijaraq'), 'secondary', 'submit', false);
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" onsubmit="return confirm(\'' . esc_js(__('Disconnect this store from Tijaraq? Stock and orders stop syncing until you reconnect from Tijaraq.', 'tijaraq')) . '\');">';
        echo '<input type="hidden" name="action" value="ecomm_connector_disconnect">';
        wp_nonce_field('ecomm_connector_disconnect', 'ecomm_connector_disconnect_nonce');
        echo '<button type="submit" class="button button-link-delete">' . esc_html__('Disconnect', 'tijaraq') . '</button>';
        echo '</form></div></div>';
    }

    /**
     * The parts that come from Tijaraq, as HTML. Kept for a minute, so going back and forth does not ask again.
     *
     * @return array{main: string, plan: string}
     */
    public static function load(): array
    {
        $data = get_transient(self::TRANSIENT);

        if (!is_array($data)) {
            $result = Ecomm_Connector_Api_Client::request('GET', 'overview', []);

            if (is_wp_error($result)) {
                $old = (int) ( ( (array) $result->get_error_data() )['status'] ?? 0 ) === 404;

                return [
                    'main' => '<div class="tijaraq-card"><p>' . esc_html($old ? __('Your Tijaraq does not send an overview yet. Syncing works as usual.', 'tijaraq') : $result->get_error_message()) . '</p></div>',
                    'plan' => '',
                ];
            }

            $data = (array) ( $result['data'] ?? [] );
            set_transient(self::TRANSIENT, $data, MINUTE_IN_SECONDS);
        }

        return [ 'main' => self::notice($data) . self::sales($data) . self::tiles($data) . self::orders($data), 'plan' => self::plan($data) ];
    }

    private static function notice( array $data ): string
    {
        $plan = (array) ( $data['plan'] ?? [] );
        $status = $plan['status'] ?? '';
        $left = $status === 'trialing' ? self::days_left($plan['trial_ends_at'] ?? null) : null;
        $html = '';

        if (empty($data['store']['setup'])) {
            $html .= '<div class="notice notice-info inline"><p><strong>' . esc_html__('One step left: bring your products over.', 'tijaraq') . '</strong> ' . esc_html__('Stock is only sent after that.', 'tijaraq') . ' ' . self::link($data['links']['setup'] ?? '', __('Import products', 'tijaraq')) . '</p></div>';
        }
        if ($status === 'past_due' || $status === 'grace') {
            $html .= '<div class="notice notice-error inline"><p><strong>' . esc_html__('The last payment for your plan failed.', 'tijaraq') . '</strong> ' . self::link($plan['url'] ?? '', __('Open billing', 'tijaraq')) . '</p></div>';
        } elseif ($left !== null && $left <= 3) {
            /* translators: %s: number of days */
            $html .= '<div class="notice notice-warning inline"><p><strong>' . esc_html(sprintf(__('Days left in your trial: %s', 'tijaraq'), number_format_i18n($left))) . '</strong> ' . self::link($plan['url'] ?? '', __('See plans', 'tijaraq')) . '</p></div>';
        }

        return $html;
    }

    private static function sales( array $data ): string
    {
        $sales = (array) ( $data['sales'] ?? [] );
        $currency = (string) ( $sales['currency'] ?? '' );
        $days = (array) ( $sales['days'] ?? [] );
        $orders = (int) ( $sales['orders'] ?? 0 );
        $html = '<div class="tijaraq-card"><h2>' . esc_html__('Sales in the last 30 days', 'tijaraq') . '</h2><div class="tijaraq-figures">';
        $html .= self::figure(__('Net sales', 'tijaraq'), self::money($sales['net'] ?? 0, $currency), self::change( (float) ( $sales['net'] ?? 0 ), (float) ( $sales['before']['net'] ?? 0 )));
        $html .= self::figure(__('Orders', 'tijaraq'), esc_html(number_format_i18n($orders)), self::change($orders, (float) ( $sales['before']['orders'] ?? 0 )));
        $html .= self::figure(__('Average order', 'tijaraq'), self::money($sales['average'] ?? 0, $currency), '');
        $html .= '</div>';

        return $html . ( $orders > 0 && $days ? self::chart($days, $currency) : '' ) . '</div>';
    }

    /** One column a day. The same numbers are in a table for screen readers. */
    private static function chart( array $days, string $currency ): string
    {
        $most = max(1, max(array_map(function ( $day ) {
            return (float) $day['net'];
        }, $days)));
        $columns = '';
        $rows = '';

        foreach ($days as $day) {
            $net = (float) $day['net'];
            $date = self::day($day['date']);
            $money = self::money($day['net'], $currency);
            /* translators: %s: number of orders */
            $orders = sprintf(__('Orders: %s', 'tijaraq'), number_format_i18n( (int) $day['orders']));
            $columns .= '<div class="tijaraq-day"><span class="tijaraq-day-bar" style="height:' . esc_attr($net <= 0 ? '0' : max(2, round($net / $most * 100, 1)) . '%') . '"></span>';
            $columns .= '<span class="tijaraq-tip">' . esc_html($date) . '<strong>' . $money . '</strong>' . esc_html($orders) . '</span></div>';
            $rows .= '<tr><th scope="row">' . esc_html($date) . '</th><td>' . $money . '</td><td>' . esc_html($orders) . '</td></tr>';
        }

        return '<div class="tijaraq-chart" aria-hidden="true">' . $columns . '</div>'
            . '<div class="tijaraq-ends" aria-hidden="true"><span>' . esc_html(self::day($days[0]['date'])) . '</span><span>' . esc_html(self::day($days[ count($days) - 1 ]['date'])) . '</span></div>'
            . '<table class="screen-reader-text"><caption>' . esc_html__('Sales per day', 'tijaraq') . '</caption><tbody>' . $rows . '</tbody></table>';
    }

    private static function tiles( array $data ): string
    {
        $store = (array) ( $data['store'] ?? [] );
        $links = (array) ( $data['links'] ?? [] );
        $stock = $data['stock'] ?? null;
        $open = (int) ( $store['unmatched'] ?? 0 );
        $failed = (int) ( $data['failed'] ?? 0 );
        $add = admin_url('admin.php?page=' . Ecomm_Connector_Dashboard_Page::SLUG . '&tab=products');

        /* translators: %s: number of products */
        $html = self::tile(__('Products', 'tijaraq'), (int) ( $store['products'] ?? 0 ), $open === 0 ? __('All matched', 'tijaraq') : sprintf(__('Not matched: %s', 'tijaraq'), number_format_i18n($open)), $links['products'] ?? '', $open > 0 ? 'is-warning' : '');
        if (isset($data['missing'])) {
            $html .= self::tile(__('Not in this store yet', 'tijaraq'), (int) $data['missing'], (int) $data['missing'] === 0 ? __('Nothing to do', 'tijaraq') : __('Add products', 'tijaraq'), $add);
        }
        if (is_array($stock)) {
            /* translators: %s: number of products */
            $html .= self::tile(__('Out of stock', 'tijaraq'), (int) $stock['out'], sprintf(__('Almost out: %s', 'tijaraq'), number_format_i18n( (int) $stock['low'])), $links['products'] ?? '', (int) $stock['out'] > 0 ? 'is-warning' : '');
        }
        $html .= self::tile(__('Failed in Tijaraq', 'tijaraq'), $failed, $failed === 0 ? __('Everything arrived', 'tijaraq') : __('Needs a look', 'tijaraq'), $links['activity'] ?? '', $failed > 0 ? 'is-error' : '');

        return '<div class="tijaraq-tiles">' . $html . '</div>';
    }

    private static function orders( array $data ): string
    {
        $states = [
            'draft' => [ __('Draft', 'tijaraq'), '' ],
            'open' => [ __('Open', 'tijaraq'), 'is-open' ],
            'completed' => [ __('Completed', 'tijaraq'), 'is-synced' ],
            'cancelled' => [ __('Cancelled', 'tijaraq'), 'is-failed' ],
        ];
        $html = '<div class="tijaraq-card"><h2>' . esc_html__('Latest orders in Tijaraq', 'tijaraq') . '</h2>';

        if (empty($data['recent'])) {
            return $html . '<p>' . esc_html__('New orders of this store appear here.', 'tijaraq') . '</p></div>';
        }

        $html .= '<table class="tijaraq-table"><thead><tr><th>' . esc_html__('Order', 'tijaraq') . '</th><th>' . esc_html__('Date', 'tijaraq') . '</th><th>' . esc_html__('Status', 'tijaraq') . '</th><th class="tijaraq-number">' . esc_html__('Total', 'tijaraq') . '</th></tr></thead><tbody>';
        foreach ( (array) $data['recent'] as $order) {
            [$label, $class] = $states[ $order['status'] ] ?? [ (string) $order['status'], '' ];
            $html .= '<tr><td>' . self::link($order['url'], (string) $order['name']) . '</td><td>' . esc_html($order['at'] ? (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) strtotime($order['at'])) : '-') . '</td>';
            $html .= '<td>' . self::badge($label, $class) . '</td><td class="tijaraq-number">' . self::money($order['total'], (string) $order['currency']) . '</td></tr>';
        }

        return $html . '</tbody></table></div>';
    }

    private static function plan( array $data ): string
    {
        if (empty($data['plan']) || !is_array($data['plan'])) {
            return '';
        }

        $plan = $data['plan'];
        $states = [
            'trialing' => [ __('Trial', 'tijaraq'), 'is-open' ],
            'active' => [ __('Active', 'tijaraq'), 'is-synced' ],
            'past_due' => [ __('Payment failed', 'tijaraq'), 'is-failed' ],
            'grace' => [ __('Payment failed', 'tijaraq'), 'is-failed' ],
            'paused' => [ __('Paused', 'tijaraq'), 'is-pending' ],
            'cancelled' => [ __('Ending', 'tijaraq'), 'is-pending' ],
        ];
        $limits = [
            'orders.monthly' => __('Orders this month', 'tijaraq'),
            'products.max' => __('Products', 'tijaraq'),
            'channels.max' => __('Sales channels', 'tijaraq'),
        ];
        $status = (string) ( $plan['status'] ?? '' );
        $html = '<div class="tijaraq-card"><h2>' . esc_html__('Your plan', 'tijaraq') . '</h2><p class="tijaraq-plan-name"><strong>' . esc_html( (string) $plan['name']) . '</strong> ';
        $html .= isset($states[ $status ]) ? self::badge($states[ $status ][0], $states[ $status ][1]) : '';
        $html .= '</p>';

        if ( (float) ( $plan['amount'] ?? 0 ) > 0) {
            $price = self::money($plan['amount'], (string) $plan['currency']);
            /* translators: %s: price */
            $html .= '<p>' . sprintf($plan['interval'] === 'year' ? esc_html__('%s per year', 'tijaraq') : esc_html__('%s per month', 'tijaraq'), $price) . '</p>';
        }

        $left = $status === 'trialing' ? self::days_left($plan['trial_ends_at'] ?? null) : null;
        if (!empty($plan['ends_at'])) {
            /* translators: %s: date */
            $html .= '<p class="description">' . esc_html(sprintf(__('Ends on %s.', 'tijaraq'), self::date($plan['ends_at']))) . '</p>';
        } elseif ($left !== null) {
            /* translators: 1: number of days, 2: date */
            $html .= '<p class="description">' . esc_html(sprintf(__('Days left in your trial: %1$s (%2$s)', 'tijaraq'), number_format_i18n($left), self::date($plan['trial_ends_at']))) . '</p>';
        } elseif ($status === 'active' && !empty($plan['period_end']) && (float) ( $plan['amount'] ?? 0 ) > 0) {
            /* translators: %s: date */
            $html .= '<p class="description">' . esc_html(sprintf(__('Next payment on %s.', 'tijaraq'), self::date($plan['period_end']))) . '</p>';
        }

        foreach ( (array) ( $plan['usage'] ?? [] ) as $usage) {
            $limit = $usage['limit'];
            $used = (int) $usage['used'];
            $html .= '<div class="tijaraq-usage"><span>' . esc_html($limits[ $usage['key'] ] ?? $usage['key']) . '</span><span>' . esc_html(number_format_i18n($used) . ( $limit === null ? ' · ' . __('Unlimited', 'tijaraq') : ' / ' . number_format_i18n( (int) $limit) )) . '</span>';
            if ($limit !== null) {
                $percent = (int) $limit <= 0 ? 100 : min(100, round($used / (int) $limit * 100, 1));
                $html .= '<div class="tijaraq-bar is-' . esc_attr($usage['status']) . '" aria-hidden="true"><span style="width:' . esc_attr( (string) $percent) . '%"></span></div>';
            }
            $html .= '</div>';
        }

        return $html . '<p>' . self::link($plan['url'] ?? '', __('Manage plan', 'tijaraq'), 'button') . '</p></div>';
    }

    /** Whole days until a moment, 0 when it is over; null without one. */
    public static function days_left( $at ): ?int
    {
        $time = is_string($at) ? strtotime($at) : false;

        return $time === false ? null : max(0, (int) ceil(( $time - time() ) / DAY_IN_SECONDS));
    }

    private static function change( float $now, float $before ): string
    {
        if ($before <= 0) {
            return '';
        }

        $percent = (int) round(( $now - $before ) / $before * 100);
        $class = $percent > 0 ? 'is-up' : ( $percent < 0 ? 'is-down' : '' );
        $arrow = $percent > 0 ? '↑ ' : ( $percent < 0 ? '↓ ' : '' );

        return '<span class="' . esc_attr($class) . '">' . esc_html($arrow . number_format_i18n(abs($percent)) . '%') . '</span> ' . esc_html__('vs 30 days before', 'tijaraq');
    }

    /** $value and $note are safe HTML. */
    private static function figure( string $label, string $value, string $note ): string
    {
        return '<div class="tijaraq-figure"><span>' . esc_html($label) . '</span><strong>' . $value . '</strong><small>' . $note . '</small></div>';
    }

    private static function tile( string $label, int $value, string $note, string $url, string $class_name = '' ): string
    {
        $external = strpos($url, admin_url()) !== 0;
        $url = $external && !Ecomm_Connector_Connect_Page::is_allowed_platform_url($url) ? '' : $url;
        $body = '<span>' . esc_html($label) . '</span><strong>' . esc_html(number_format_i18n($value)) . '</strong><small class="' . esc_attr($class_name) . '">' . esc_html($note) . '</small>';

        return $url === '' ? '<div class="tijaraq-card tijaraq-tile">' . $body . '</div>' : '<a class="tijaraq-card tijaraq-tile" href="' . esc_url($url) . '"' . ( $external ? ' target="_blank" rel="noopener"' : '' ) . '>' . $body . '</a>';
    }

    /** A link to Tijaraq. An address anywhere else becomes plain text. */
    private static function link( $url, string $label, string $class_name = '' ): string
    {
        return is_string($url) && Ecomm_Connector_Connect_Page::is_allowed_platform_url($url)
            ? '<a class="' . esc_attr($class_name) . '" href="' . esc_url($url) . '" target="_blank" rel="noopener">' . esc_html($label) . '</a>'
            : esc_html($label);
    }

    private static function badge( string $label, string $class_name ): string
    {
        return '<span class="ecomm-connector-status ' . esc_attr($class_name) . '">' . esc_html($label) . '</span>';
    }

    private static function money( $amount, string $currency ): string
    {
        return wp_kses_post(wc_price( (float) $amount, [ 'currency' => $currency ]));
    }

    /** $value is safe HTML. */
    private static function fact( string $label, string $value ): void
    {
        echo '<div><dt>' . esc_html($label) . '</dt><dd>' . $value . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the caller.
    }

    private static function date( string $at ): string
    {
        return (string) wp_date(get_option('date_format'), (int) strtotime($at));
    }

    /** A calendar day, whatever the time zone of the site. */
    private static function day( string $date ): string
    {
        return (string) wp_date(get_option('date_format'), (int) strtotime($date . ' 12:00:00 UTC'), new DateTimeZone('UTC'));
    }

    /** The log keeps times in the time zone of the site. */
    private static function when( string $local ): string
    {
        return (string) mysql2date(get_option('date_format') . ' ' . get_option('time_format'), $local);
    }
}
