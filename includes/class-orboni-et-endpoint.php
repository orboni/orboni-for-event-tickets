<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Cart;
use TEC\Tickets\Commerce\Module;
use TEC\Tickets\Commerce\Order;
use TEC\Tickets\Commerce\Sale_Window_Validator;
use TEC\Tickets\Commerce\Stock_Validator;

/**
 * `POST /wp-json/orboni-event-tickets/v1/order`: what the checkout's "Pay
 * with crypto" button posts, as Event Tickets' own gateways' scripts post
 * to theirs (the buyer's name and email from its purchaser form, its REST
 * nonce). Tickets Commerce makes the order from the cart
 * (`create_from_cart()`, as its Stripe and PayPal do), the order takes its
 * tickets (Pending, when "Stock Handling" is Pending), and the answer is
 * the address of Orboni's payment page, where the script sends the buyer.
 *
 * Tickets Commerce gives a cart a new hash each time tickets are added to
 * it, so a buyer's earlier crypto order is found by the cart's hash or by a
 * cookie of this browser ({@see COOKIE}), and counts when it has a ticket
 * of the cart among its own. While such an order has money on its way, is
 * held for the site's review, part paid, paid short, or paid after its
 * tickets sold out, the cart is refused, saying why; one for exactly the
 * same tickets is paid instead of a new one (its open page, or a new one);
 * otherwise its payable pages with nothing paid are closed, its tickets
 * given back, and a new order is made.
 *
 * Each call is counted, for this visitor (a one-way hash of their address)
 * and for this cart, and a visitor may hold only a few open crypto pages at
 * once ({@see limits()}): every new page holds tickets for half an hour,
 * and costs a request to Orboni.
 */
class Orboni_ET_Endpoint
{
    public const ROUTE_NAMESPACE = 'orboni-event-tickets/v1';

    public const ROUTE = '/order';

    /** The buyer's last crypto orders in this browser, for two days: "<order id>.<its random key>", the newest first, comma-separated. */
    public const COOKIE = 'orboni_event_tickets';

    /** How many of them the cookie keeps. */
    private const COOKIE_ORDERS = 5;

    /**
     * The limits {@see limits()} starts from: calls a visitor and a cart may
     * make in a window of seconds, and open crypto pages a visitor may hold.
     */
    private const LIMITS = ['visitor' => 20, 'cart' => 6, 'window' => 600, 'open' => 3];

    public static function register()
    {
        add_action('rest_api_init', static function () {
            register_rest_route(self::ROUTE_NAMESPACE, self::ROUTE, [
                'methods' => 'POST',
                'callback' => [self::class, 'handle'],
                // A buyer, signed in or not: the cart is theirs by its cookie, as at Event Tickets' own order routes.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    public static function url()
    {
        return rest_url(self::ROUTE_NAMESPACE.self::ROUTE);
    }

    /** @return WP_REST_Response|WP_Error */
    public static function handle(WP_REST_Request $request)
    {
        if (! function_exists('tec_tickets_commerce_is_enabled') || ! tec_tickets_commerce_is_enabled() || ! Orboni_ET_Settings::enabled() || ! Orboni_ET_Settings::is_ready()) {
            return self::error('unavailable');
        }
        if (self::must_login()) {
            return self::error('login', rest_authorization_required_code());
        }

        $cart = tribe(Cart::class);
        if (! $cart->has_items()) {
            return self::error('empty');
        }
        $total = (float) $cart->get_cart_total();
        $currency = Orboni_ET_Settings::currency();
        if ($total <= 0) {
            return self::error('closed');
        }
        if (! Orboni_ET_Settings::supports_currency($currency)) {
            return self::error('currency', 400, $currency);
        }
        if ($currency === 'USD' && Orboni_ET_Settings::minor($total, 'USD') < Orboni_ET_Settings::MIN_CENTS) {
            return self::error('minimum_usd');
        }

        $limits = self::limits();
        $visitor = self::visitor();
        $hash = (string) $cart->get_cart_hash();
        if (($visitor !== '' && ! self::counted('v'.$visitor, $limits['visitor'], $limits['window'])) || ($hash !== '' && ! self::counted('c'.$hash, $limits['cart'], $limits['window']))) {
            return self::error('limit', 429);
        }

        $data = (array) $request->get_json_params();
        $purchaser = tribe(Order::class)->get_purchaser_data($data);
        if (is_wp_error($purchaser)) {
            return $purchaser;
        }
        if (class_exists(Sale_Window_Validator::class)) {
            $window = tribe(Sale_Window_Validator::class)->validate_items($cart->get_items_in_cart());
            if (is_wp_error($window)) {
                return $window;
            }
        }

        $earlier = self::earlier_orders($cart);
        foreach ($earlier as $order_id) {
            $why = self::taken($order_id);
            if ($why !== '') {
                return self::error($why, 409);
            }
        }
        // Read back by taken(): one may be completed now.
        $earlier = array_values(array_filter($earlier, static function ($order_id) {
            return Orboni_ET_Orders::waiting_status(Orboni_ET_Orders::status($order_id));
        }));

        $order_id = 0;
        $replaced = [];
        foreach ($earlier as $earlier_id) {
            if (self::same_cart($earlier_id, $cart, $purchaser)) {
                // The same tickets for the same buyer checked out again: the same order, its open page or a new one.
                $order_id = $earlier_id;
                break;
            }
        }
        if ($order_id === 0) {
            foreach ($earlier as $earlier_id) {
                $found = self::replace($earlier_id);
                if ($found !== '') {
                    return self::error($found, 409);
                }
                $replaced[] = $earlier_id;
            }
            if (self::open_orders($visitor) >= $limits['open']) {
                return self::error('open_limit', 429);
            }
            // As Event Tickets' Stripe checks the cart before it makes its order.
            if (class_exists(Stock_Validator::class)) {
                $stock = tribe(Stock_Validator::class)->validate_cart_stock_with_lock($cart);
                if (is_wp_error($stock)) {
                    return self::error(in_array($stock->get_error_code(), ['tec-tc-insufficient-stock', 'tec-tc-invalid-ticket'], true) ? 'no_stock' : 'unavailable', 409);
                }
            }
            Orboni_ET_Plugin::$creating = true;
            try {
                $order = tribe(Order::class)->create_from_cart(tribe(Orboni_ET_Gateway::class), $purchaser);
            } finally {
                Orboni_ET_Plugin::$creating = false;
            }
            if (! $order instanceof WP_Post || ! Orboni_ET_Orders::ours($order->ID)) {
                Orboni_ET_Log::error('Event Tickets made no order from the cart.');

                return self::error('unavailable');
            }
            $order_id = (int) $order->ID;
            Orboni_ET_Orders::token($order_id);
        }

        $page = Orboni_ET_Checkout::payment_page($order_id);
        if (is_wp_error($page)) {
            $code = $page->get_error_code();

            return self::error($code, $code === 'no_stock' ? 409 : ($code === 'open_limit' ? 429 : 400), '', $page->get_error_message());
        }
        // The new order has its page: the earlier ones are given up, and a payment that still arrives on a page of
        // theirs left open does not complete them. A checkout refused before it leaves them as they were.
        foreach ($replaced as $earlier_id) {
            Orboni_ET_Orders::give_up($earlier_id);
        }
        self::remember($order_id);

        return new WP_REST_Response([
            'success' => true,
            'order_id' => $order_id,
            'redirect_url' => $page,
        ], 200);
    }

    /** Event Tickets' "Require users to log in before they purchase tickets", as its own order routes ask it. */
    private static function must_login()
    {
        $orders = tribe(Order::class);
        if (method_exists($orders, 'must_login')) {
            return (bool) $orders->must_login();
        }

        return ! is_user_logged_in() && tribe(Module::class)->login_required();
    }

    /**
     * The buyer's crypto orders that still wait, have had a payment page and
     * have a ticket of this cart: those made from this cart, and this
     * browser's last one, the newest first.
     *
     * @param  Cart  $cart
     * @return list<int>
     */
    private static function earlier_orders($cart)
    {
        global $wpdb;

        $hash = (string) $cart->get_cart_hash();
        $ids = [];
        if ($hash !== '') {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tickets Commerce's own orders, read as they are now.
            $ids = (array) $wpdb->get_col($wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} h ON h.post_id = p.ID AND h.meta_key = %s AND h.meta_value = %s JOIN {$wpdb->postmeta} g ON g.post_id = p.ID AND g.meta_key = %s AND g.meta_value = %s WHERE p.post_type = %s ORDER BY p.ID DESC LIMIT 10",
                Order::$hash_meta_key,
                (string) $hash,
                Order::$gateway_meta_key,
                Orboni_ET_Settings::ID,
                Order::POSTTYPE
            ));
        }
        $ids = array_merge($ids, self::browser_orders());

        $orders = [];
        foreach (array_unique(array_map('intval', $ids)) as $order_id) {
            if ($order_id > 0 && Orboni_ET_Orders::sessions($order_id) !== [] && Orboni_ET_Orders::waiting_status(Orboni_ET_Orders::status($order_id))
                && array_intersect_key(self::tickets_of_order($order_id), self::tickets_of_cart($cart)) !== []) {
                $orders[] = $order_id;
            }
        }
        rsort($orders);

        return $orders;
    }

    /**
     * This browser's last crypto orders, each named in the cookie with the
     * order's own random key.
     *
     * @return list<int>
     */
    private static function browser_orders()
    {
        $raw = isset($_COOKIE[self::COOKIE]) && is_string($_COOKIE[self::COOKIE]) ? sanitize_text_field(wp_unslash($_COOKIE[self::COOKIE])) : '';
        $orders = [];
        foreach (array_slice(explode(',', $raw), 0, self::COOKIE_ORDERS) as $pair) {
            [$order_id, $key] = array_pad(explode('.', trim($pair, " \t\n\r\0\x0B"), 2), 2, '');
            $order_id = absint($order_id);
            if ($order_id <= 0 || $key === '' || ! Orboni_ET_Orders::ours($order_id)) {
                continue;
            }
            $token = Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_TOKEN);
            if ($token !== '' && hash_equals($token, $key)) {
                $orders[] = $order_id;
            }
        }

        return $orders;
    }

    /** The order kept, first, among this browser's last crypto orders, for two days. */
    private static function remember($order_id)
    {
        if (headers_sent()) {
            return;
        }
        $orders = array_values(array_diff(self::browser_orders(), [(int) $order_id]));
        array_unshift($orders, (int) $order_id);
        $pairs = array_map(static function ($id) {
            return $id.'.'.Orboni_ET_Orders::token($id);
        }, array_slice($orders, 0, self::COOKIE_ORDERS));
        setcookie(self::COOKIE, implode(',', $pairs), [
            'expires' => time() + 2 * DAY_IN_SECONDS,
            'path' => COOKIEPATH ? COOKIEPATH : '/',
            'domain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Why the cart may not be checked out again by this buyer while an
     * earlier crypto order of theirs still waits: money for it is on its way
     * (on the chain, part of it on a page still open, paid and not recorded
     * yet, a step of it not done), held for the site's review, closed part
     * paid or paid short (the site settles those), paid while its tickets
     * sold out, or its current page cannot be read just now and money may
     * have come since the last read-back. '' when it may.
     */
    private static function taken($order_id)
    {
        if (Orboni_ET_Orders::refused($order_id)) {
            return 'sold_out';
        }
        if (Orboni_ET_Orders::gave_up($order_id) && (Orboni_ET_Orders::on_its_way($order_id) || Orboni_ET_Orders::unfinished($order_id))) {
            return 'given_up';
        }
        if (Orboni_ET_Orders::unfinished($order_id) || Orboni_ET_Orders::moving($order_id)) {
            return 'moving';
        }
        if (Orboni_ET_Orders::held($order_id)) {
            return 'held';
        }
        if (Orboni_ET_Orders::part_paid_closed($order_id)) {
            return 'part_paid';
        }
        if (Orboni_ET_Orders::paid_short($order_id)) {
            return 'settle';
        }
        $current = Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_SESSION);
        if ($current === '') {
            return '';
        }
        $session = (new Orboni_ET_Api(Orboni_ET_Settings::secret_key()))->get_session($current);
        if (is_wp_error($session)) {
            return Orboni_ET_Checkout::not_found($session) ? '' : 'checking';
        }
        $payment = (string) ($session['payment_status'] ?? '');
        if (in_array($payment, ['processing', 'paid', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open')) {
            // Recorded as it is now: paid, or still on its way. Another request recording it (busy) is told
            // from the page as read.
            [$result] = Orboni_ET_Orders::sync($order_id, $current);
            if (! in_array($result, ['applied', 'duplicate', 'gone', 'busy'], true)) {
                return 'checking';
            }
            wp_cache_delete($order_id, 'post_meta');
            if (Orboni_ET_Orders::status($order_id) === Orboni_ET_Orders::COMPLETED) {
                // Paid already: a new order of the cart is the buyer's to make.
                return '';
            }

            return Orboni_ET_Orders::refused($order_id) ? 'sold_out' : Orboni_ET_Checkout::arrived($order_id, $session);
        }
        if ($payment === 'partially_paid') {
            return 'part_paid';
        }

        return '';
    }

    /**
     * The order asks for exactly what the cart holds now, for the same
     * buyer: the same tickets, as many, with the same details (an
     * attendee's information, opting out of the attendee list), the same
     * total, and the same purchaser. A buyer who corrected their email or
     * name gets a new order: Tickets Commerce made the earlier one's
     * attendees, whose tickets are emailed, with the details it had then.
     *
     * @param  Cart  $cart
     * @param  array<string, mixed>  $purchaser  as Tickets Commerce read it from the checkout
     */
    private static function same_cart($order_id, $cart, array $purchaser)
    {
        $want = self::tickets_of_cart($cart);
        $have = self::tickets_of_order($order_id);
        ksort($want);
        ksort($have);
        [$due, $currency] = Orboni_ET_Orders::due($order_id);
        if ($have === [] || $want !== $have || $currency !== Orboni_ET_Settings::currency() || $due !== Orboni_ET_Settings::minor($cart->get_cart_total(), $currency)) {
            return false;
        }
        if (self::extras((array) $cart->get_items_in_cart(true)) !== self::extras((array) (Orboni_ET_Orders::order($order_id)->items ?? []))) {
            return false;
        }

        return strtolower((string) get_post_meta($order_id, Order::$purchaser_email_meta_key, true)) === strtolower((string) ($purchaser['purchaser_email'] ?? ''))
            && (string) get_post_meta($order_id, Order::$purchaser_full_name_meta_key, true) === (string) ($purchaser['purchaser_full_name'] ?? '')
            && (int) get_post_meta($order_id, Order::$purchaser_user_id_meta_key, true) === (int) ($purchaser['purchaser_user_id'] ?? 0);
    }

    /**
     * The items' details by ticket, comparable.
     *
     * @param  array<mixed>  $items
     * @return array<int, string>
     */
    private static function extras(array $items)
    {
        $extras = [];
        foreach ($items as $item) {
            $ticket_id = (int) ($item['ticket_id'] ?? 0);
            if ($ticket_id <= 0) {
                continue;
            }
            $extra = is_array($item['extra'] ?? null) ? $item['extra'] : [];
            ksort($extra);
            $extras[$ticket_id] = (string) wp_json_encode($extra);
        }
        ksort($extras);

        return $extras;
    }

    /** @param  Cart  $cart @return array<int, int> how many of each ticket the cart holds */
    private static function tickets_of_cart($cart)
    {
        $tickets = [];
        foreach ((array) $cart->get_items_in_cart() as $item) {
            $ticket_id = (int) ($item['ticket_id'] ?? 0);
            if ($ticket_id > 0) {
                $tickets[$ticket_id] = ($tickets[$ticket_id] ?? 0) + (int) ($item['quantity'] ?? 0);
            }
        }

        return $tickets;
    }

    /** @return array<int, int> how many of each ticket the order asks for */
    private static function tickets_of_order($order_id)
    {
        $order = Orboni_ET_Orders::order($order_id);
        $tickets = [];
        foreach ((array) ($order->items ?? []) as $item) {
            $ticket_id = (int) ($item['ticket_id'] ?? 0);
            if ($ticket_id > 0) {
                $tickets[$ticket_id] = ($tickets[$ticket_id] ?? 0) + (int) ($item['quantity'] ?? 0);
            }
        }

        return $tickets;
    }

    /**
     * An earlier crypto order of the buyer's, with nothing paid, replaced by
     * a new one for other tickets: its pages that can still be paid are
     * closed, and the tickets it holds given back. The buyer's own giving
     * up: a page with a coin chosen on it is left open, and closed an hour
     * after its end. Not when a page of it turns out to have money on its
     * way, or cannot be read just now: that is said instead, and the new
     * checkout refused.
     *
     * @return string '' when it was replaced; otherwise the refusal's code
     */
    private static function replace($order_id)
    {
        $found = Orboni_ET_Orders::close_pages($order_id, true, true);
        if ($found !== '') {
            return $found;
        }
        Orboni_ET_Orders::note($order_id, __('The buyer checked out again with other tickets or details, which makes a new order: this order\'s payment pages nobody is paying are closed (one with a coin chosen on it an hour after its end), and its tickets given back.', 'orboni-for-event-tickets'));
        if (Orboni_ET_Orders::status($order_id) === Orboni_ET_Orders::PENDING && Orboni_ET_Orders::took_stock($order_id)) {
            Orboni_ET_Orders::transition($order_id, 'not-completed');
        }

        return '';
    }

    /**
     * The limits, filterable (`orboni_event_tickets_limits`): `visitor` and
     * `cart`, the calls to this route a visitor and a cart may make in
     * `window` seconds; `open`, the crypto pages one visitor may hold open
     * at once (each holds its tickets while it is open).
     *
     * @return array{visitor: int, cart: int, window: int, open: int}
     */
    public static function limits()
    {
        $limits = apply_filters('orboni_event_tickets_limits', self::LIMITS);
        $limits = is_array($limits) ? $limits : [];
        $out = [];
        foreach (self::LIMITS as $name => $default) {
            $out[$name] = max(1, (int) ($limits[$name] ?? $default));
        }

        return $out;
    }

    /**
     * This visitor, as a one-way hash of their address: their address as
     * the server sees it, or as `orboni_event_tickets_visitor_address` gives
     * it (a site behind a proxy reads its forwarded header there).
     */
    public static function visitor()
    {
        $address = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $address = (string) apply_filters('orboni_event_tickets_visitor_address', $address);

        return $address === '' ? '' : substr(hash_hmac('sha256', $address, wp_salt('nonce')), 0, 32);
    }

    /**
     * One more call counted in a window, in a transient.
     *
     * @return bool whether it is within the limit
     */
    public static function counted($key, $max, $window)
    {
        $name = 'orboni_et_limit_'.md5((string) $key);
        $seen = get_transient($name);
        $count = is_array($seen) ? (int) ($seen[0] ?? 0) : 0;
        $start = is_array($seen) ? (int) ($seen[1] ?? 0) : 0;
        if ($start <= time() - $window) {
            $count = 0;
            $start = time();
        }
        $count++;
        set_transient($name, [$count, $start], max(1, $start + $window - time()));

        return $count <= $max;
    }

    /** How many crypto pages a visitor holds open now: their orders still waiting whose current page has not ended. */
    public static function open_orders($visitor, $except = 0)
    {
        global $wpdb;

        if ($visitor === '') {
            return 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the orders as they are now.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} v ON v.post_id = p.ID AND v.meta_key = %s AND v.meta_value = %s JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s AND CAST(e.meta_value AS UNSIGNED) > %d WHERE p.post_type = %s AND p.post_status IN ('tec-tc-pending', 'tec-tc-created') AND p.ID <> %d",
            Orboni_ET_Orders::META_VISITOR,
            $visitor,
            Orboni_ET_Orders::META_EXPIRES,
            time(),
            Order::POSTTYPE,
            (int) $except
        ));
    }

    /** @return WP_Error with Tickets Commerce's shape of a refused order: a code, a message, an HTTP status */
    private static function error($code, $status = 400, $currency = '', $message = '')
    {
        return new WP_Error('orboni-et-'.$code, $message !== '' ? $message : Orboni_ET_Checkout::refusal($code, $currency), ['status' => $status]);
    }
}
