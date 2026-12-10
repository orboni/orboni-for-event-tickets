<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Order;
use TEC\Tickets\Commerce\Status\Pending;
use TEC\Tickets\Commerce\Stock_Validator;
use TEC\Tickets\Commerce\Ticket;

/**
 * An order's page at Orboni: the open one for its amount, or a new
 * checkout session. The checkout's "Pay with crypto" button
 * ({@see Orboni_ET_Endpoint}) and the order's "Pay with crypto" link both
 * come here; the order then follows what is paid ({@see Orboni_ET_Orders}).
 */
class Orboni_ET_Checkout
{
    /**
     * Time a payment page must still have to be reused when the buyer opens
     * it again: less, and they get a new one. A page Orboni still calls open
     * may be past its time (held open while a network cannot be read).
     */
    public const REUSE_MIN_SECONDS = 300;

    /**
     * The order's payment page: the open one for its amount, or a new one.
     * An order whose tickets were given back (its page ran out) takes them
     * again first, through Event Tickets' Pending, when "Stock Handling" is
     * Pending: refused when they are gone.
     *
     * @return string|WP_Error the page's address; or why not, as a code of {@see refusal()}: `paid` when the order is completed already
     */
    public static function payment_page($order_id)
    {
        $order_id = (int) $order_id;
        if (! Orboni_ET_Orders::ours($order_id)) {
            return self::refused('unavailable');
        }

        $status = Orboni_ET_Orders::status($order_id);
        if ($status === Orboni_ET_Orders::COMPLETED) {
            return self::refused('paid');
        }
        if (Orboni_ET_Orders::refused($order_id)) {
            return self::refused('sold_out');
        }
        // Only an order waiting for its money is paid: not one cancelled, failed, refunded or trashed meanwhile.
        if (! Orboni_ET_Orders::waiting_status($status) || ! self::tickets_exist($order_id)) {
            return self::refused('closed');
        }

        [$amount, $currency] = Orboni_ET_Orders::due($order_id);
        if (! Orboni_ET_Settings::supports_currency($currency)) {
            return self::refused('currency', $currency);
        }
        if (Orboni_ET_Settings::secret_key() === '') {
            return self::refused('unavailable');
        }
        if ($amount <= 0) {
            return self::refused('closed');
        }
        if ($currency === 'USD' && $amount < Orboni_ET_Settings::MIN_CENTS) {
            return self::refused('minimum_usd');
        }

        $api = new Orboni_ET_Api(Orboni_ET_Settings::secret_key());

        // Opened again while money for the order is on its way, or paid meanwhile on the
        // page open before: the order follows that, never a second page. A page that
        // cannot be read now may be one of those: none is made then.
        $existing = Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_SESSION);
        $session = $existing !== '' ? $api->get_session($existing) : null;
        if (is_wp_error($session) && ! self::not_found($session)) {
            Orboni_ET_Log::error(sprintf('Order %d: could not read session %s, so no new one is made: %s', $order_id, $existing, $session->get_error_message()));

            return self::refused('unavailable');
        }
        if ((is_array($session) && self::part_paid_closed($session)) || Orboni_ET_Orders::part_paid_closed($order_id)) {
            // Part of it arrived before the page closed: the site settles that first.
            return self::refused('part_paid');
        }
        if (is_array($session) && self::money_moving($session)) {
            Orboni_ET_Orders::sync($order_id, $existing);
        }
        if ((is_array($session) && self::money_moving($session)) || Orboni_ET_Orders::on_its_way($order_id) || Orboni_ET_Orders::unfinished($order_id)) {
            if (Orboni_ET_Orders::status($order_id) === Orboni_ET_Orders::COMPLETED) {
                return self::refused('paid');
            }
            if (Orboni_ET_Orders::refused($order_id)) {
                return self::refused('sold_out');
            }
            if (Orboni_ET_Orders::gave_up($order_id)) {
                return self::refused('given_up');
            }

            // A page paid in full and not recorded yet (the webhook has the order, or a step of it failed) is
            // money on its way when it covers the order, and short when it does not.
            return self::refused(self::arrived($order_id, is_array($session) ? $session : null));
        }

        // A new page: within what one visitor may hold open, and, with "Stock Handling" at
        // Completed (nothing held while the page is open), only while the tickets are there.
        // A page opened again for an order whose tickets were given back takes them again: counted and checked too.
        if ((! self::reuses($order_id, $session, $amount.strtolower($currency)) && ! self::reopens($order_id, $session, $amount.strtolower($currency)))
            || Orboni_ET_Orders::status($order_id) === Orboni_ET_Orders::NOT_COMPLETED) {
            $limits = Orboni_ET_Endpoint::limits();
            if (Orboni_ET_Endpoint::open_orders(Orboni_ET_Endpoint::visitor(), $order_id) >= $limits['open']) {
                return self::refused('open_limit');
            }
            if (Orboni_ET_Settings::stock_status() !== Orboni_ET_Orders::PENDING && class_exists(Stock_Validator::class)) {
                $order = Orboni_ET_Orders::order($order_id);
                $stock = $order instanceof WP_Post ? tribe(Stock_Validator::class)->validate_order_stock($order) : true;
                if (is_wp_error($stock)) {
                    return self::refused(in_array($stock->get_error_code(), ['tec-tc-insufficient-stock', 'tec-tc-invalid-ticket'], true) ? 'no_stock' : 'unavailable');
                }
            }
        }

        // The tickets held while the page is open, as Event Tickets' PayPal holds them.
        $took = false;
        if (Orboni_ET_Settings::stock_status() === Orboni_ET_Orders::PENDING && Orboni_ET_Orders::status($order_id) !== Orboni_ET_Orders::PENDING) {
            if (! Orboni_ET_Orders::transition($order_id, Pending::SLUG)) {
                return self::refused('no_stock');
            }
            $took = true;
        }

        $url = self::session_url($order_id, $api, $amount, $currency, $session);
        if (is_wp_error($url) && $took && Orboni_ET_Orders::took_stock($order_id)) {
            // No page: the tickets just taken go back.
            Orboni_ET_Orders::transition($order_id, 'not-completed');
        }
        if (is_string($url)) {
            // The buyer pays it again: the pages an earlier giving up left open are this order's again.
            Orboni_ET_Orders::taken_up($order_id);
        }

        return $url;
    }

    /**
     * What to tell the buyer of money on the order's page that has not paid
     * it (yet), as read just now: `given_up` for an order given up (no
     * payment confirms it); `moving` for a page paid in full that
     * covers what the order costs and is still being recorded, whatever
     * another page paid short; `settle` for a page paid in full that does
     * not cover it (its own record says so, or, while another request
     * records it, the page as read), `held` for money held
     * for the site's review, `moving` for anything else on its way (a page
     * that covers it and is still being recorded, by another request that
     * holds the order or after a step that failed, included).
     *
     * @param  array<string, mixed>|null  $session
     */
    public static function arrived($order_id, $session)
    {
        // Given up: no payment confirms it, however much it covers.
        if (Orboni_ET_Orders::gave_up($order_id)) {
            return 'given_up';
        }
        // The page just read covers the order and is being recorded: on its way, whatever another page paid short.
        if (is_array($session) && self::paid_short($session) && Orboni_ET_Orders::covered($order_id, $session) && ! Orboni_ET_Orders::paid_short_by($order_id, (string) ($session['id'] ?? ''))) {
            return 'moving';
        }
        if (Orboni_ET_Orders::paid_short($order_id) || (is_array($session) && self::paid_short($session))) {
            return 'settle';
        }

        return Orboni_ET_Orders::held($order_id) || (is_array($session) && ($session['payment_status'] ?? '') === 'held') ? 'held' : 'moving';
    }

    /**
     * The order's current page, a coin chosen on it, for the same amount:
     * the buyer may be paying it, so it is opened again whatever time it has
     * left; a second page beside it would take a payment of its own.
     *
     * @param  mixed  $session
     */
    private static function reopens($order_id, $session, $priced)
    {
        return Orboni_ET_Orders::picking($order_id, $session) && is_string($session['url'] ?? null) && Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_AMOUNT) === $priced;
    }

    /**
     * The order's current page is the one to send the buyer to: open, more
     * than REUSE_MIN_SECONDS left, this site's, for the same amount.
     *
     * @param  mixed  $session
     */
    private static function reuses($order_id, $session, $priced)
    {
        return self::reusable($session) && Orboni_ET_Orders::belongs($order_id, $session) && Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_AMOUNT) === $priced;
    }

    /** Every ticket of the order still exists: a deleted one (or its event) can no longer be sold. */
    private static function tickets_exist($order_id)
    {
        $order = Orboni_ET_Orders::order($order_id);
        foreach ((array) ($order->items ?? []) as $item) {
            $ticket_id = (int) ($item['ticket_id'] ?? 0);
            if ($ticket_id > 0 && (get_post_status($ticket_id) === false || get_post_status($ticket_id) === 'trash')) {
                return false;
            }
            $event_id = (int) ($item['event_id'] ?? 0);
            if ($event_id > 0 && (get_post_status($event_id) === false || get_post_status($event_id) === 'trash')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Paid in full on its page, and the order still waits: what arrived did
     * not cover what it costs, and the site settles it.
     *
     * @param  array<string, mixed>  $session
     */
    public static function paid_short(array $session)
    {
        return ($session['status'] ?? '') === 'complete' && ($session['payment_status'] ?? '') === 'paid';
    }

    /**
     * Money arrived, or is on its way, on this session: a payment the order
     * follows. Part of the amount on a page that closed is not one.
     *
     * @param  array<string, mixed>  $session
     */
    public static function money_moving(array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');

        return in_array($payment, ['paid', 'processing', 'held'], true)
            || ($payment === 'partially_paid' && ($session['status'] ?? '') !== 'expired');
    }

    /**
     * The page closed with part of the amount paid.
     *
     * @param  array<string, mixed>  $session
     */
    public static function part_paid_closed(array $session)
    {
        return ($session['status'] ?? '') === 'expired' && ($session['payment_status'] ?? '') === 'partially_paid';
    }

    /** Orboni has no such session (another key's mode, a site moved): nothing can be paid on it. */
    public static function not_found(WP_Error $error)
    {
        $data = $error->get_error_data();

        return $error->get_error_code() === 'orboni_bad_session_id' || (is_array($data) && (int) ($data['status'] ?? 0) === 404);
    }

    /**
     * A session the buyer can still pay on: open, with its page, and more
     * than REUSE_MIN_SECONDS before it runs out.
     *
     * @param  mixed  $session
     */
    public static function reusable($session)
    {
        return is_array($session)
            && ($session['status'] ?? '') === 'open'
            && is_string($session['url'] ?? null)
            && (int) ($session['expires_at'] ?? 0) > time() + self::REUSE_MIN_SECONDS;
    }

    /** To Orboni's payment page (its host allowed for this one redirect). */
    public static function redirect_to($url)
    {
        $host = (string) wp_parse_url($url, PHP_URL_HOST);
        add_filter('allowed_redirect_hosts', static function ($hosts) use ($host) {
            $hosts[] = $host;

            return $hosts;
        });

        wp_safe_redirect($url, 303);
        exit;
    }

    /**
     * The payment page for the order: the open session for its amount, or
     * a new one.
     *
     * @param  array<string, mixed>|WP_Error|null  $current  the order's current session, already read
     * @return string|WP_Error the page's address, or what to tell the buyer
     */
    private static function session_url($order_id, Orboni_ET_Api $api, $amount, $currency, $current)
    {
        $priced = $amount.strtolower($currency);

        // Opened again for the same amount: the session still open is reused,
        // unless it has run out or is about to (REUSE_MIN_SECONDS).
        if (self::reuses($order_id, $current, $priced)) {
            Orboni_ET_Log::info(sprintf('Order %d: session %s reused.', $order_id, $current['id']));

            return $current['url'];
        }
        if (self::reopens($order_id, $current, $priced)) {
            Orboni_ET_Log::info(sprintf('Order %d: session %s, with a coin chosen on it, opened again.', $order_id, $current['id']));

            return $current['url'];
        }

        // The key is kept while a try fails, so a session Orboni made for a try
        // whose answer was lost is the one the next try gets.
        $attempt = (int) Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_ATTEMPT) + 1;
        $body = self::session_body($order_id, $amount, $currency);
        $session = $api->create_session($body, self::idempotency_key($order_id, $amount, $currency, $attempt));

        // That lost try was sent with other details (the buyer's language, a
        // changed title): Orboni refuses the key for them, and a new one is taken.
        if (is_wp_error($session) && self::error_type($session) === 'idempotency_error' && (int) (($session->get_error_data())['status'] ?? 0) === 400) {
            $attempt++;
            $session = $api->create_session($body, self::idempotency_key($order_id, $amount, $currency, $attempt));
        }

        if (is_wp_error($session)) {
            $type = self::error_type($session);
            Orboni_ET_Log::error(sprintf('Order %d: Orboni refused a session (%s): %s', $order_id, $type, $session->get_error_message()));
            Orboni_ET_Orders::note($order_id, sprintf(
                /* translators: %s: Orboni's error, e.g. "authentication_error: Invalid API key." */
                __('Orboni did not open a payment page: %s', 'orboni-for-event-tickets'),
                $type.': '.$session->get_error_message()
            ));

            // Under the minimum of every network it could be paid on.
            if ($type === 'amount_too_small') {
                return self::refused('minimum');
            }
            // Outside Orboni's own limits, at either end.
            $param = is_array($session->get_error_data()) ? (string) (($session->get_error_data())['param'] ?? '') : '';
            if ($type === 'invalid_request_error' && $param === 'amount') {
                return self::refused('amount');
            }

            return self::refused('unavailable');
        }

        if (! is_string($session['id'] ?? null) || ! is_string($session['url'] ?? null)) {
            Orboni_ET_Log::error(sprintf('Order %d: Orboni answered without a session id or url.', $order_id));

            return self::refused('unavailable');
        }

        $known = Orboni_ET_Orders::sessions($order_id);
        $known[] = $session['id'];
        $expires = (int) ($session['expires_at'] ?? 0) ?: time() + HOUR_IN_SECONDS;

        // Saved before the buyer sees the page: money on a page the order does
        // not know would be nobody's. The same page comes back on the next try.
        Orboni_ET_Orders::set_list($order_id, Orboni_ET_Orders::META_SESSIONS, array_values(array_unique($known)));
        wp_cache_delete($order_id, 'post_meta');
        if (! in_array($session['id'], Orboni_ET_Orders::sessions($order_id), true)) {
            Orboni_ET_Log::error(sprintf('Order %d: session %s was not saved with the order.', $order_id, $session['id']));

            return self::refused('unavailable');
        }
        Orboni_ET_Orders::set_meta($order_id, Orboni_ET_Orders::META_SESSION, $session['id']);
        Orboni_ET_Orders::set_meta($order_id, Orboni_ET_Orders::META_AMOUNT, $priced);
        Orboni_ET_Orders::set_meta($order_id, Orboni_ET_Orders::META_ATTEMPT, (string) $attempt);
        Orboni_ET_Orders::set_meta($order_id, Orboni_ET_Orders::META_EXPIRES, (string) $expires);
        Orboni_ET_Orders::set_meta($order_id, Orboni_ET_Orders::META_VISITOR, Orboni_ET_Endpoint::visitor());
        Orboni_ET_Orders::note($order_id, sprintf(
            /* translators: 1: Orboni checkout session id, 2: the amount, with its currency */
            __('Buyer sent to the Orboni payment page (session %1$s, %2$s).', 'orboni-for-event-tickets'),
            $session['id'],
            Orboni_ET_Settings::format_minor($amount, $currency)
        ));
        Orboni_ET_Orders::schedule($order_id, $expires);

        Orboni_ET_Log::info(sprintf('Order %d: session %s for %s.', $order_id, $session['id'], Orboni_ET_Settings::format_minor($amount, $currency)));

        return $session['url'];
    }

    /** @return array<string, mixed> */
    private static function session_body($order_id, $amount, $currency)
    {
        $order = Orboni_ET_Orders::order($order_id);
        $email = (string) get_post_meta($order_id, Order::$purchaser_email_meta_key, true);
        $user_id = (int) get_post_meta($order_id, Order::$purchaser_user_id_meta_key, true);
        $user = $user_id > 0 ? get_userdata($user_id) : null;
        $locale = $user ? get_user_locale($user) : determine_locale();
        $events = self::events($order);

        $body = [
            'amount' => $amount,
            'currency' => strtolower($currency),
            'description' => self::fit(self::items($order, $order_id), 250),
            'details' => self::fit($events !== ''
                ? sprintf(
                    /* translators: 1: order number, e.g. 42, 2: the events' titles, 3: site name */
                    __('Order #%1$d for %2$s at %3$s', 'orboni-for-event-tickets'),
                    $order_id,
                    $events,
                    wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
                )
                : sprintf(
                    /* translators: 1: order number, e.g. 42, 2: site name */
                    __('Order #%1$d at %2$s', 'orboni-for-event-tickets'),
                    $order_id,
                    wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
                ), 500),
            'client_reference_id' => (string) $order_id,
            'customer_email' => is_email($email) ? $email : null,
            'locale' => str_replace('_', '-', (string) $locale),
            // Orboni puts the page's own id in place of the placeholder: the buyer comes back to the page they left.
            'success_url' => Orboni_ET_Plugin::return_url($order_id, 'return', Orboni_ET_Plugin::SESSION_PLACEHOLDER),
            'cancel_url' => Orboni_ET_Plugin::return_url($order_id, 'cancel', Orboni_ET_Plugin::SESSION_PLACEHOLDER),
            'metadata' => [
                'eventtickets_order_id' => (string) $order_id,
                'eventtickets_site' => Orboni_ET_Settings::site_key(),
            ],
        ];

        return array_filter($body, static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /**
     * "VIP ticket × 2, Standard ticket": the order's tickets, what the
     * payment page shows as the purchase; "Order #N" when it names none.
     *
     * @param  WP_Post|null  $order
     */
    private static function items($order, $order_id)
    {
        $names = [];
        foreach ((array) ($order->items ?? []) as $item) {
            $ticket_id = (int) ($item['ticket_id'] ?? 0);
            $quantity = (int) ($item['quantity'] ?? 1);
            if ($ticket_id <= 0 || $quantity <= 0) {
                continue;
            }
            $ticket = class_exists(Ticket::class) ? tribe(Ticket::class)->get_ticket($ticket_id) : null;
            $name = is_object($ticket) && isset($ticket->name) ? (string) $ticket->name : get_the_title($ticket_id);
            $name = trim(wp_strip_all_tags(html_entity_decode($name, ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B");
            if ($name === '') {
                continue;
            }
            $names[] = $quantity > 1 ? $name.' × '.$quantity : $name;
        }

        if ($names !== []) {
            return implode(', ', $names);
        }

        return sprintf(
            /* translators: %d: order number */
            __('Order #%d', 'orboni-for-event-tickets'),
            $order_id
        );
    }

    /** "Spring concert, Open day": the titles of the order's events (or the pages its tickets are on). @param  WP_Post|null  $order */
    private static function events($order)
    {
        $titles = [];
        foreach ((array) ($order->items ?? []) as $item) {
            $event_id = (int) ($item['event_id'] ?? 0);
            if ($event_id > 0 && ! isset($titles[$event_id])) {
                $titles[$event_id] = trim(wp_strip_all_tags(html_entity_decode(get_the_title($event_id), ENT_QUOTES, 'UTF-8')), " \t\n\r\0\x0B");
            }
        }

        return implode(', ', array_filter($titles, 'strlen'));
    }

    /**
     * At most `$max` characters, cut at a word with an ellipsis. Only the
     * multibyte functions WordPress provides without mbstring
     * (`mb_strlen()`, `mb_substr()`); the space looked for is one byte.
     */
    private static function fit($text, $max)
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t\n\r\0\x0B");
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = strrpos($cut, ' ');
        if ($space !== false && mb_strlen(substr($cut, 0, $space)) > $max / 2) {
            $cut = substr($cut, 0, $space);
        }

        return rtrim($cut, ' ,.;:').'…';
    }

    /**
     * The site, the order, the amount and the try. The order's own random
     * key is in it too: a site restored from a backup numbers its orders
     * again, and Orboni keeps a key a day.
     */
    private static function idempotency_key($order_id, $amount, $currency, $attempt)
    {
        $instance = substr(hash('sha256', Orboni_ET_Orders::token($order_id)), 0, 8);

        return sprintf('et-%s-%d-%s-%d%s-%d', Orboni_ET_Settings::site_key(), (int) $order_id, $instance, $amount, strtolower($currency), $attempt);
    }

    private static function error_type(WP_Error $error)
    {
        $data = $error->get_error_data();

        return is_array($data) ? (string) ($data['type'] ?? '') : '';
    }

    public static function refused($code, $currency = '')
    {
        return new WP_Error($code, self::refusal($code, $currency));
    }

    /**
     * What the buyer is told when crypto cannot take the order: at the
     * checkout, and on the page after its "Pay with crypto" link.
     *
     * @param  string  $currency  Tickets Commerce's currency, for `currency`
     */
    public static function refusal($code, $currency = '')
    {
        switch ($code) {
            case 'paid':
                return __('This order is complete.', 'orboni-for-event-tickets');

            case 'moving':
                return Orboni_ET_Plugin::on_its_way();

            case 'held':
                return __('Your payment arrived, and waits for the site to check it before your order is confirmed. There is no need to pay again; please contact us if you have a question about it.', 'orboni-for-event-tickets');

            case 'part_paid':
                return __('Part of your payment arrived before the payment page closed. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-event-tickets');

            case 'settle':
                return __('Your payment arrived, but it does not cover what this order costs. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-event-tickets');

            case 'given_up':
                return __('Your payment arrived for an order you had replaced, or paid for another way, so it does not confirm that order. Please contact us about it before paying again: what you sent is not lost.', 'orboni-for-event-tickets');

            case 'sold_out':
                return __('Your payment went through, but the tickets you selected are no longer available. Do not pay again: contact the site for a refund.', 'orboni-for-event-tickets');

            case 'no_stock':
                return __('Sorry, the tickets you selected are no longer available.', 'orboni-for-event-tickets');

            case 'checking':
                return __('Your earlier crypto payment for these tickets could not be checked just now. Please try again in a few minutes.', 'orboni-for-event-tickets');

            case 'closed':
                return __('This order is no longer waiting for a payment, so it cannot be paid with crypto.', 'orboni-for-event-tickets');

            case 'currency':
                return sprintf(
                    /* translators: %s: the currency code, e.g. NGN */
                    __('Crypto payments are not taken in %s.', 'orboni-for-event-tickets'),
                    strtoupper((string) $currency)
                );

            case 'minimum_usd':
                return __('This amount is below the minimum for a crypto payment ($1).', 'orboni-for-event-tickets');

            case 'minimum':
                return __('This amount is below the minimum for a crypto payment.', 'orboni-for-event-tickets');

            case 'amount':
                return __('This amount is too small or too large for a crypto payment.', 'orboni-for-event-tickets');

            case 'login':
                return __('You must be logged in to purchase tickets.', 'orboni-for-event-tickets');

            case 'empty':
                return __('Your cart is empty: choose your tickets first.', 'orboni-for-event-tickets');

            case 'limit':
                return __('Too many crypto checkouts from your connection just now. Please wait a few minutes and try again.', 'orboni-for-event-tickets');

            case 'open_limit':
                return __('Several crypto payment pages are already open from your connection. Pay one of them, or leave it by its back link, before starting another; or try again once one has run out.', 'orboni-for-event-tickets');
        }

        return __('Crypto payment is not available right now. Please try again in a minute.', 'orboni-for-event-tickets');
    }
}
