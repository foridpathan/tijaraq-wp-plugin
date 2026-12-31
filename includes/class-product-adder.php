<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Adds chosen products of Tijaraq to this store, in the background. One
 * Action Scheduler action at a time does the work and queues the next one, so
 * only one process ever writes the run.
 */
class Ecomm_Connector_Product_Adder
{
    const HOOK = 'ecomm_connector_add_products';
    const OPTION_RUN = 'ecomm_connector_add_run';
    /** On its own, because the process that does the work writes the run. */
    const OPTION_STOP = 'ecomm_connector_add_stop';

    const MOST = 5000;
    /** One action goes on for about this long, well inside the limits of cheap hosting. */
    const SECONDS = 15;
    const TRIES = 3;
    const WAITS = 5;
    const PROBLEMS = 200;

    public static function init(): void
    {
        add_action(self::HOOK, [ __CLASS__, 'work' ]);
    }

    /**
     * @param  int[]  $ids  Products of Tijaraq.
     * @return true|WP_Error
     */
    public static function start( array $ids, bool $publish )
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('absint', $ids)))), 0, self::MOST);
        if (!$ids) {
            return new WP_Error('tijaraq_nothing', __('Choose at least one product.', 'tijaraq'));
        }
        if (self::busy()) {
            return new WP_Error('tijaraq_busy', __('Products are being added already. Wait until that is done.', 'tijaraq'));
        }

        update_option(self::OPTION_STOP, '0', false);
        self::save([ 'publish' => $publish, 'total' => count($ids), 'done' => 0, 'failed' => 0, 'waiting' => $ids, 'current' => null, 'problems' => [], 'waits' => 0, 'error' => '', 'stopped' => false ]);
        self::queue();

        return true;
    }

    /** Go on after it stopped, and try again what failed. */
    public static function again()
    {
        $run = self::run();
        if (!$run || self::busy()) {
            return new WP_Error('tijaraq_busy', __('There is nothing to try again right now.', 'tijaraq'));
        }

        // "done" counts a product with missing photos too, so it is not counted twice.
        foreach ($run['problems'] as $problem) {
            $run['waiting'][] = (int) $problem['id'];
            --$run[ $problem['kind'] === 'photos' ? 'done' : 'failed' ];
        }
        $run = array_merge($run, [ 'problems' => [], 'waits' => 0, 'error' => '', 'stopped' => false ]);
        if (!$run['waiting'] && !$run['current']) {
            return new WP_Error('tijaraq_nothing', __('There is nothing to try again right now.', 'tijaraq'));
        }
        update_option(self::OPTION_STOP, '0', false);
        self::save($run);
        self::queue();

        return true;
    }

    public static function stop(): void
    {
        update_option(self::OPTION_STOP, '1', false);
    }

    /** For the page. */
    public static function status(): ?array
    {
        $run = self::run();
        if (!$run) {
            return null;
        }

        $left = count($run['waiting']) + ( $run['current'] ? 1 : 0 );
        $busy = $left > 0 && self::busy();

        return [
            'state' => $left === 0 ? 'finished' : ( $busy ? 'running' : 'stopped' ),
            'total' => $run['total'],
            'done' => $run['done'],
            'failed' => $run['failed'],
            'left' => $left,
            'error' => $run['error'],
            'problems' => array_map(function ( $problem ) {
                $problem['url'] = $problem['product_id'] ? (string) get_edit_post_link($problem['product_id'], 'raw') : '';

                return $problem;
            }, array_slice($run['problems'], 0, 50)),
        ];
    }

    public static function work(): void
    {
        $run = self::run();
        $until = time() + self::SECONDS;

        while ($run && ( $run['current'] || $run['waiting'] ) && Ecomm_Connector_Connect_Page::is_connected()) {
            if (self::asked_to_stop()) {
                $run['stopped'] = true;
                self::save($run);

                return;
            }
            if (time() >= $until) {
                self::queue();

                return;
            }

            if (!$run['current']) {
                $run['current'] = [ 'id' => (int) array_shift($run['waiting']), 'name' => '', 'product_id' => 0, 'tries' => 0 ];
            }
            if ($run['current']['tries'] >= self::TRIES) {
                // Each time the process ended in the middle of it.
                $run = self::problem($run, 'failed', __('This product could not be added: the server stopped while working on it.', 'tijaraq'));
                self::save($run);

                continue;
            }

            ++$run['current']['tries'];
            self::save($run);

            if ($run['current']['product_id']) {
                $run = self::photos($run);
            } else {
                $run = self::product($run);
                if ($run['error'] !== '') {
                    self::save($run);

                    return;
                }
                if ($run['waits'] > 0) {
                    self::save($run);
                    self::queue(30 * ( 2 ** ( $run['waits'] - 1 ) ));

                    return;
                }
            }
            self::save($run);
        }
    }

    /** Make the product and have Tijaraq match it. */
    private static function product( array $run ): array
    {
        $id = $run['current']['id'];
        $offer = Ecomm_Connector_Api_Client::request('GET', 'catalog/offers/' . $id, []);

        if (is_wp_error($offer)) {
            $made = self::code($offer) === 'added' ? Ecomm_Connector_Product_Maker::find($id) : 0;
            if ($made) {
                // Matched already; its photos may still be missing.
                $run['current'] = [ 'id' => $id, 'name' => get_the_title($made), 'product_id' => $made, 'tries' => 0 ];

                return $run;
            }

            return self::refused($run, $offer);
        }

        $offer = (array) ( $offer['data'] ?? [] );
        $run['current']['name'] = sanitize_text_field( (string) ( $offer['name'] ?? '' ));
        // Tijaraq knows about it already, and must not take it for a new product.
        $made = Ecomm_Connector_Event_Hooks::without_events(function () use ( $offer ) {
            return Ecomm_Connector_Product_Maker::make($offer);
        });
        if (is_wp_error($made)) {
            $about = $made->get_error_data();

            return self::problem($run, 'failed', $made->get_error_message(), (int) ( is_array($about) ? $about['product_id'] ?? 0 : 0 ));
        }

        $answer = Ecomm_Connector_Api_Client::request('POST', 'catalog/offers/' . $id . '/added', Ecomm_Connector_Product_Maker::report($made, $offer));
        if (is_wp_error($answer)) {
            return self::refused($run, $answer);
        }

        delete_post_meta($made, Ecomm_Connector_Product_Maker::META_UNFINISHED);
        $run['waits'] = 0;
        $run['current']['product_id'] = $made;
        $run['current']['tries'] = 0;

        return $run;
    }

    /** One photo, or the end of this product when it has them all. */
    private static function photos( array $run ): array
    {
        $product_id = $run['current']['product_id'];
        $run['current']['tries'] = 0;
        $more = Ecomm_Connector_Event_Hooks::without_events(function () use ( $product_id ) {
            return Ecomm_Connector_Product_Maker::next_photo($product_id);
        });
        if ($more) {
            return $run;
        }

        // Not muted: Tijaraq wants to know that the product is for sale now.
        $missing = Ecomm_Connector_Product_Maker::finish($product_id, $run['publish']);
        if ($missing) {
            /* translators: %d: number of photos */
            $message = sprintf(_n('The product was added, but %d photo could not be fetched.', 'The product was added, but %d photos could not be fetched.', $missing, 'tijaraq'), $missing);

            return self::problem($run, 'photos', $message, $product_id);
        }
        ++$run['done'];
        $run['current'] = null;

        return $run;
    }

    /** Tijaraq said no: to this product, to this store, or not now. */
    private static function refused( array $run, $error ): array
    {
        $status = (int) ( $error->get_error_data()['status'] ?? 0 );
        $reasons = self::reasons();
        $code = self::code($error);

        if (in_array($code, [ 'gone', 'added', 'rate' ], true) || $status === 422) {
            return self::problem($run, 'failed', $reasons[ $code ] ?? $error->get_error_message());
        }

        // It did nothing wrong, so this does not count as one of its tries.
        $run['current']['tries'] = 0;
        ++$run['waits'];
        if (isset($reasons[ $code ]) || in_array($status, [ 401, 403, 404 ], true) || $run['waits'] > self::WAITS) {
            $run['error'] = $reasons[ $code ] ?? ( $status === 0 ? __('Tijaraq cannot be reached right now. Try again later.', 'tijaraq') : $error->get_error_message() );
        }

        return $run;
    }

    /** What the codes of Tijaraq mean. */
    public static function reasons(): array
    {
        return [
            'reading' => __('Tijaraq has not read the products of this store completely yet. Try again in a few minutes.', 'tijaraq'),
            'setup' => __('Finish setting up this store in Tijaraq first: open Channels, choose this store and import its products.', 'tijaraq'),
            'gone' => __('This product is not for sale in Tijaraq any more.', 'tijaraq'),
            'added' => __('This product is already matched to a product of this store.', 'tijaraq'),
            'rate' => __('Tijaraq has no exchange rate for the currency of this store. Enter one in the settings of the store in Tijaraq.', 'tijaraq'),
        ];
    }

    public static function code( $error ): string
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ( $data['code'] ?? '' ) : '';
    }

    private static function problem( array $run, string $kind, string $message, int $product_id = 0 ): array
    {
        ++$run[ $kind === 'photos' ? 'done' : 'failed' ];
        if (count($run['problems']) < self::PROBLEMS) {
            $run['problems'][] = [ 'id' => $run['current']['id'], 'name' => $run['current']['name'], 'kind' => $kind, 'message' => $message, 'product_id' => $product_id ];
        }
        $run['current'] = null;

        return $run;
    }

    private static function queue( int $delay = 0 ): void
    {
        if ($delay > 0) {
            as_schedule_single_action(time() + $delay, self::HOOK, [], ECOMM_CONNECTOR_AS_GROUP);
        } else {
            as_enqueue_async_action(self::HOOK, [], ECOMM_CONNECTOR_AS_GROUP);
        }
    }

    /** An action is waiting or at work. */
    private static function busy(): bool
    {
        return (bool) as_has_scheduled_action(self::HOOK, null, ECOMM_CONNECTOR_AS_GROUP);
    }

    private static function run(): ?array
    {
        $run = get_option(self::OPTION_RUN);

        return is_array($run) ? $run : null;
    }

    private static function save( array $run ): void
    {
        update_option(self::OPTION_RUN, $run, false);
    }

    /** Read past the cache: the wish comes from another process. */
    private static function asked_to_stop(): bool
    {
        wp_cache_delete(self::OPTION_STOP, 'options');

        return get_option(self::OPTION_STOP) === '1';
    }
}
