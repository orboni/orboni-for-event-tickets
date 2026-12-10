<?php

defined('ABSPATH') || exit;

/**
 * `POST /wp-json/orboni-event-tickets/v1/webhook`: Orboni's events for this site.
 * The signature is checked, the event matched to its order, and the
 * session read back from Orboni before anything changes — the order
 * follows the session as it is now, never an old event's copy of it.
 *
 * Its own route, apart from Event Tickets' gateways' webhook routes, which
 * are each written for their own gateway's events and signatures.
 *
 * Answers: 200 for an event taken or one that is not this site's (Orboni
 * sends every event of a project to each of its endpoints, and a non-2xx
 * would be sent again for days); 401 for a bad signature; 400 for a body that
 * is no event; 503 while the site cannot decide yet (no signing secret saved,
 * Orboni not answering, the order busy) — Orboni retries it later.
 */
class Orboni_ET_Webhook
{
    /** Apart from the other Orboni plugins' routes: a site may run several. */
    public const ROUTE_NAMESPACE = 'orboni-event-tickets/v1';

    public const ROUTE = '/webhook';

    public static function register()
    {
        add_action('rest_api_init', static function () {
            register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
                'methods' => 'POST',
                'callback' => [self::class, 'handle'],
                // Orboni's server, not a signed-in user: the signature is the check.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    /** The address to add in the Orboni dashboard; with plain permalinks, its `?rest_route=` form. */
    public static function url()
    {
        return rest_url(self::ROUTE_NAMESPACE.self::ROUTE);
    }

    public static function handle(WP_REST_Request $request)
    {
        $secret = Orboni_ET_Settings::webhook_secret();
        $key = Orboni_ET_Settings::secret_key();
        if ($secret === '' || $key === '') {
            return self::answer(503, 'not_configured');
        }

        $body = (string) $request->get_body();
        if (! Orboni_ET_Signature::verify($secret, $body, $request->get_header('webhook_signature'))) {
            // Anyone can post here: written only with the debug log on, so nobody fills the log.
            Orboni_ET_Log::info('Webhook refused: the signature does not match this site\'s signing secret.');

            return self::answer(401, 'bad_signature');
        }

        $event = json_decode($body, true);
        if (! is_array($event) || ! is_string($event['type'] ?? null) || ! is_array($event['data']['object'] ?? null)) {
            return self::answer(400, 'bad_event');
        }

        $type = $event['type'];
        $object = $event['data']['object'];
        if (strpos($type, 'checkout.session.') !== 0) {
            return self::answer(200, 'ignored');
        }

        $id = (string) ($object['id'] ?? '');
        $reference = (string) ($object['client_reference_id'] ?? '');
        $site = (string) (((array) ($object['metadata'] ?? []))['eventtickets_site'] ?? '');
        if (preg_match(Orboni_ET_Api::SESSION_ID, $id) !== 1 || ! ctype_digit($reference) || $site !== Orboni_ET_Settings::site_key()) {
            // Another site's, or a payment link's: not ours to act on.
            return self::answer(200, 'ignored');
        }

        if (! Orboni_ET_Orders::ours((int) $reference) || ! in_array($id, Orboni_ET_Orders::sessions((int) $reference), true)) {
            Orboni_ET_Log::info(sprintf('Webhook %s for session %s: no order of this site has it.', $type, $id));

            return self::answer(200, 'ignored');
        }

        // What the site prints while the order changes is held back: it would go out
        // before this answer's status, and a 503 sent as a 200 is a retry lost (a failed
        // database query is printed while WP_DEBUG and wpdb's error display are on).
        ob_start();
        try {
            // Pages are closed after this answer, never inside it: Orboni waits five seconds.
            Orboni_ET_Orders::answering();
            [$result] = Orboni_ET_Orders::sync((int) $reference, $id, $type, (string) ($event['id'] ?? ''));
        } finally {
            $printed = (string) ob_get_clean();
        }
        if ($printed !== '') {
            Orboni_ET_Log::error(sprintf('Webhook %s, order %d: %d bytes the site printed meanwhile were not sent with the answer.', $type, $reference, strlen($printed)));
        }
        Orboni_ET_Log::info(sprintf('Webhook %s, order %d: %s.', $type, $reference, $result));

        // Not all done: Orboni sends it again.
        if (in_array($result, ['busy', 'unavailable', 'failed'], true)) {
            return self::answer(503, $result);
        }

        return self::answer(200, $result === 'applied' ? 'received' : $result);
    }

    private static function answer($code, $result)
    {
        return new WP_REST_Response(['result' => $result], $code);
    }
}
