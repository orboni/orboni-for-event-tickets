<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Abstract_Order;

/**
 * What Tickets Commerce asks a gateway about one of its orders: where to
 * see its payment. Its order screen and admin emails link a crypto order's
 * payment to the Orboni dashboard, as Stripe's link to Stripe's. Refunds are
 * Tickets Commerce's own and only recorded: the money goes back from the
 * site's wallet.
 */
class Orboni_ET_Order_Controller extends Abstract_Order
{
    /** The Orboni dashboard, where the order's pages are. */
    public static function dashboard()
    {
        return untrailingslashit((string) apply_filters('orboni_event_tickets_api_url', 'https://orboni.com')).'/dashboard';
    }

    public function get_gateway_dashboard_url_by_order(WP_Post $order): ?string
    {
        return Orboni_ET_Orders::sessions((int) $order->ID) !== [] ? self::dashboard() : null;
    }
}
