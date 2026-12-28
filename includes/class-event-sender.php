<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Action Scheduler callback. AS does not retry failed one-off actions
 * by itself, so this class does: sign, POST, and on failure schedule a
 * new action with the SAME event_id (TijaraQ dedupes on it), an
 * incremented attempt count and exponential backoff. After MAX_ATTEMPTS
 * the event is parked as 'failed' in the event log (the dead-letter
 * list) and can be retried from the TijaraQ admin page.
 */
class Ecomm_Connector_Event_Sender
{
    const MAX_ATTEMPTS = 5;
    const HOOK = 'ecomm_connector_send_event';

    public static function init(): void
    {
        add_action(self::HOOK, [ __CLASS__, 'send_event' ], 10, 4);
    }

    public static function send_event( $event_id, $event_type, $data, $attempt ): void
    {
        if (!Ecomm_Connector_Connect_Page::is_connected()) {
            // Disconnected since the event was queued - nothing to deliver to.
            return;
        }

        $attempt = max(1, (int) $attempt);
        $result = Ecomm_Connector_Api_Client::request('POST', 'webhook', [
            'event_id' => $event_id,
            'event_type' => $event_type,
            'site_url' => home_url(),
            'occurred_at' => gmdate('c'),
            'data' => $data,
        ], (string) $event_id);

        $status = is_wp_error($result) ? (int) ( $result->get_error_data()['status'] ?? 0 ) : 200;

        if (!is_wp_error($result)) {
            Ecomm_Connector_Event_Log::record($event_id, $event_type, 'sent', $attempt, $status, $data);
            return;
        }

        if ($attempt >= self::MAX_ATTEMPTS) {
            Ecomm_Connector_Event_Log::record($event_id, $event_type, 'failed', $attempt, $status, $data, $result->get_error_message());
            return;
        }

        Ecomm_Connector_Event_Log::record($event_id, $event_type, 'retrying', $attempt, $status, $data, $result->get_error_message());

        // Exponential backoff: 30s, 60s, 120s, 240s before the final attempt.
        $delay = 30 * ( 2 ** ( $attempt - 1 ) );

        as_schedule_single_action(time() + $delay, self::HOOK, [
            'event_id' => $event_id,
            'event_type' => $event_type,
            'data' => $data,
            'attempt' => $attempt + 1,
        ], ECOMM_CONNECTOR_AS_GROUP);
    }

    /** Re-queue a dead-lettered event (same event_id, attempts reset). */
    public static function retry( string $event_id ): bool
    {
        $row = Ecomm_Connector_Event_Log::latest_for_event($event_id);
        if (!$row || $row['status'] !== 'failed' || $row['payload'] === null) {
            return false;
        }

        as_enqueue_async_action(self::HOOK, [
            'event_id' => $event_id,
            'event_type' => $row['event_type'],
            'data' => json_decode($row['payload'], true) ?: [],
            'attempt' => 1,
        ], ECOMM_CONNECTOR_AS_GROUP);

        Ecomm_Connector_Event_Log::record($event_id, $row['event_type'], 'requeued', 0, 0, null);

        return true;
    }
}
