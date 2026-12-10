<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Cart;
use TEC\Tickets\Commerce\Checkout;
use TEC\Tickets\Commerce\Order;
use TEC\Tickets\Commerce\Success;

/**
 * The gateway in Tickets Commerce: its parts registered, and the addresses
 * an order's buyer is sent to (back from Orboni's payment page, by its back
 * link, and the order's "Pay with crypto" link). They are Tickets
 * Commerce's checkout page with the plugin's arguments: paid, or money on
 * its way → Tickets Commerce's own success page, with the order's tickets
 * and attendees; otherwise the checkout again, with what happened in its
 * own notice and, while the order can still be paid, the link to pay it.
 *
 * Tickets Commerce has no way to pay an order again (its checkout makes a
 * new order from the cart). So an unpaid crypto order is paid from its own
 * "Pay with crypto" link, which opens its payment page (the same one while
 * it is open).
 */
class Orboni_ET_Plugin
{
    /** The query argument of the return, back and pay addresses. */
    public const ACTION_ARG = 'orboni-event-tickets';

    /** Orboni puts the page's id in its place in the return and back addresses. */
    public const SESSION_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    /** The other query arguments, named apart from a page's own. */
    public const ORDER_ARG = 'orboni_order';

    public const KEY_ARG = 'orboni_key';

    public const SESSION_ARG = 'orboni_session';

    /**
     * What the checkout's notice says for the order in this request.
     *
     * @var array{order: int, what: string, message: string, link: string}|null
     */
    private static $show = null;

    /** @var bool whether the plugin's own checkout is making its order from the cart now */
    public static $creating = false;

    public static function register()
    {
        Orboni_ET_Admin::register();
        Orboni_ET_Orders::register();
        Orboni_ET_Webhook::register();
        Orboni_ET_Endpoint::register();

        add_filter('tec_tickets_commerce_gateways', [self::class, 'add_gateway']);
        // An order of this gateway gets an id of its own, as the Free gateway's does, which its success page is reached by.
        add_filter('tec_tickets_commerce_order_'.Orboni_ET_Settings::ID.'_create_args', [self::class, 'order_args']);
        add_filter('tec_tickets_commerce_order_'.Orboni_ET_Settings::ID.'_update_args', [self::class, 'order_args']);
        // A crypto order with a payment page is never rewritten by a later checkout of the same cart.
        add_filter('tec_tickets_commerce_order_upsert_existing_order_id', [self::class, 'keep_order'], 20);

        add_action('wp_enqueue_scripts', [self::class, 'register_assets'], 5);
        add_action('template_redirect', [self::class, 'on_return'], 1);
        add_filter('tec_tickets_commerce_shortcode_checkout_page_template_vars', [self::class, 'checkout_notice']);
        add_action('tribe_template_after_include:tickets/v2/commerce/order/header', [self::class, 'success_line']);
    }

    /** @param  mixed  $gateways @return array<mixed> */
    public static function add_gateway($gateways)
    {
        $gateways = is_array($gateways) ? $gateways : [];

        return tribe(Orboni_ET_Gateway::class)->register_gateway($gateways);
    }

    /** @param  mixed  $args @return mixed */
    public static function order_args($args)
    {
        if (is_array($args)) {
            $args['gateway_order_id'] = 'orboni-'.bin2hex(random_bytes(12));
        }

        return $args;
    }

    /**
     * Tickets Commerce makes one order per cart and takes up its Created or
     * Pending order at the next checkout, items, total and gateway
     * rewritten. A crypto order that has had a payment page is kept as it
     * is (money may be on its way to it): the next checkout makes a new one.
     * And the crypto checkout takes up no other gateway's order that has
     * gone to its gateway (a gateway order id, or Pending): Stripe's or
     * PayPal's webhook would no longer find the order its buyer paid.
     *
     * @param  mixed  $order_id
     * @return mixed
     */
    public static function keep_order($order_id)
    {
        $order_id = (int) $order_id;
        if ($order_id <= 0) {
            return $order_id;
        }
        if (Orboni_ET_Orders::ours($order_id)) {
            return Orboni_ET_Orders::sessions($order_id) !== [] ? 0 : $order_id;
        }
        if (self::$creating && ((string) get_post_meta($order_id, Order::$gateway_order_id_meta_key, true) !== '' || Orboni_ET_Orders::status($order_id) === Orboni_ET_Orders::PENDING)) {
            return 0;
        }

        return $order_id;
    }

    public static function register_assets()
    {
        wp_register_script('orboni-et-checkout', ORBONI_ET_URL.'assets/js/checkout.js', ['jquery'], ORBONI_ET_VERSION, true);
        wp_localize_script('orboni-et-checkout', 'orboniEventTickets', [
            'orderEndpoint' => Orboni_ET_Endpoint::url(),
            'nonce' => wp_create_nonce('wp_rest'),
            'failed' => __('Crypto payment is not available right now. Please try again in a minute.', 'orboni-for-event-tickets'),
        ]);
    }

    /** Tickets Commerce's checkout page, where the cart is; the home page without one. */
    private static function checkout_page()
    {
        $url = class_exists(Checkout::class) ? (string) tribe(Checkout::class)->get_url() : '';
        $url = (string) preg_replace('/#.*$/s', '', $url);

        return $url !== '' ? $url : home_url('/');
    }

    /** Tickets Commerce's success page for the order, with its tickets and attendees. */
    private static function success_page($order_id)
    {
        $gateway_order_id = (string) get_post_meta((int) $order_id, Order::$gateway_order_id_meta_key, true);

        return add_query_arg([Success::$order_id_query_arg => rawurlencode($gateway_order_id)], (string) tribe(Success::class)->get_url());
    }

    /**
     * Where Orboni's payment page sends the buyer (`return` once paid,
     * `cancel` by its back link), with the page's id, and the order's `pay`
     * link: the checkout page, carrying the order and its random key.
     */
    public static function return_url($order_id, $action, $session = '')
    {
        $args = [
            self::ACTION_ARG => $action,
            self::ORDER_ARG => (int) $order_id,
            self::KEY_ARG => Orboni_ET_Orders::token($order_id),
        ];
        if ($session !== '') {
            // add_query_arg() encodes nothing: the placeholder's braces, which Orboni looks for, stay as they are.
            $args[self::SESSION_ARG] = $session;
        }

        return add_query_arg($args, self::checkout_page());
    }

    /**
     * The buyer back from the payment page, or paying an order again. The
     * page they come from (the order's current one when the address does
     * not name one of its own) is read and applied first, so the order is
     * right even before the webhook comes, or without one; then: paid, on
     * its way or held → the success page; still open → the same payment
     * page; ran out, left, or Orboni has no such page → the checkout, with
     * the link to pay again. By the page's back link that page, and no
     * other, is closed while nobody may be paying it (open, nothing paid,
     * within its time, no coin chosen). Never a page money is on its way to
     * (its "Cancel and go back" shows while a payment confirms), nor one that
     * ran out (its "Back to the store", while a transfer sent at its last
     * second may still come): closed, that payment would be held for review.
     * Nor one with a coin chosen on it (the buyer may have sent from an
     * exchange): left open, said once in a note, and the buyer told so, with
     * the way back to it.
     */
    public static function on_return()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- a link from Orboni's payment page or the order's own; the order's random key checks it.
        if (! isset($_GET[self::ACTION_ARG], $_GET[self::ORDER_ARG], $_GET[self::KEY_ARG]) || ! is_string($_GET[self::ACTION_ARG]) || ! is_string($_GET[self::ORDER_ARG]) || ! is_string($_GET[self::KEY_ARG])) {
            return;
        }
        $action = sanitize_key(wp_unslash($_GET[self::ACTION_ARG]));
        $order_id = absint(wp_unslash($_GET[self::ORDER_ARG]));
        $key = sanitize_text_field(wp_unslash($_GET[self::KEY_ARG]));
        $from = isset($_GET[self::SESSION_ARG]) && is_string($_GET[self::SESSION_ARG]) ? sanitize_text_field(wp_unslash($_GET[self::SESSION_ARG])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if (! in_array($action, ['return', 'cancel', 'pay'], true)) {
            return;
        }

        nocache_headers();
        if (! defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' own constant: this page is the buyer's alone.
            define('DONOTCACHEPAGE', true);
        }
        $token = Orboni_ET_Orders::ours($order_id) ? Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_TOKEN) : '';
        if ($token === '' || ! hash_equals($token, $key)) {
            wp_safe_redirect(home_url('/'));
            exit;
        }

        if ($action === 'pay') {
            self::pay($order_id);

            return;
        }

        // The page the buyer left, when it is one of the order's own; otherwise its current one.
        $id = in_array($from, Orboni_ET_Orders::sessions($order_id), true) ? $from : Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_SESSION);
        $secret = Orboni_ET_Settings::secret_key();
        $session = null;
        $result = '';
        if ($id !== '' && $secret !== '' && (self::open($order_id) || Orboni_ET_Orders::unfinished($order_id))) {
            $api = new Orboni_ET_Api($secret);
            [$result, $session] = Orboni_ET_Orders::sync($order_id, $id);
            if ($action === 'cancel' && $result === 'applied' && Orboni_ET_Orders::picking($order_id, $session)) {
                // An address was shown: the buyer may have sent to it from an exchange. Left open, its tickets
                // held; said once.
                if (Orboni_ET_Orders::spare($order_id, $id)) {
                    Orboni_ET_Orders::note($order_id, Orboni_ET_Orders::gave_up($order_id)
                        ? sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('The buyer went back from the Orboni payment page %s after choosing a coin on it, so it was left open: they may have sent the payment from an exchange. This order was given up, so a payment that arrives on it does not complete it unless the order is paid again from its "Pay with crypto" link.', 'orboni-for-event-tickets'),
                            $id
                        )
                        : sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('The buyer went back from the Orboni payment page %s after choosing a coin on it, so it was left open, with its tickets held: they may have sent the payment from an exchange. A payment that arrives on it still pays this order.', 'orboni-for-event-tickets'),
                            $id
                        ));
                }
            } elseif ($action === 'cancel' && $result === 'applied' && Orboni_ET_Orders::untouched($order_id, $session)) {
                // Nobody may be paying it: closed, so nothing arrives on it later.
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    Orboni_ET_Log::error(sprintf('Order %d: the buyer went back, but session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                } else {
                    if (! empty($closed['closed_at'])) {
                        Orboni_ET_Orders::note($order_id, __('The buyer left the Orboni payment page by its back link; the page was closed.', 'orboni-for-event-tickets'));
                    }
                    // Paid in the meantime, it is answered as it is: the order follows that.
                    [$result, $read] = Orboni_ET_Orders::sync($order_id, $id);
                    $session = is_array($read) ? $read : $closed;
                }
            }
            if ($result === 'busy') {
                // The webhook is applying it: read only to tell the buyer, with what that request saved so far.
                wp_cache_delete($order_id, 'post_meta');
                $read = $api->get_session($id);
                $result = is_wp_error($read) && Orboni_ET_Checkout::not_found($read) ? 'gone' : $result;
                $session = is_wp_error($read) ? null : $read;
                if (is_array($session) && Orboni_ET_Checkout::paid_short($session) && ! Orboni_ET_Orders::refused($order_id) && Orboni_ET_Orders::status($order_id) !== Orboni_ET_Orders::COMPLETED
                    && Orboni_ET_Checkout::arrived($order_id, $session) === 'moving') {
                    // Paid in full for what the order costs, and being recorded now: on its way, as far as the buyer
                    // is concerned. One that does not cover it is told so below.
                    self::to_success($order_id);
                }
            }
        }

        if (Orboni_ET_Orders::status($order_id) === Orboni_ET_Orders::COMPLETED) {
            self::to_success($order_id);
        }
        if (Orboni_ET_Orders::refused($order_id)) {
            self::show($order_id, 'sold_out');

            return;
        }
        // Money on a page of an order its buyer gave up (checked out again, paid another way): never completed by it.
        if (Orboni_ET_Orders::gave_up($order_id) && ((is_array($session) && Orboni_ET_Checkout::money_moving($session)) || Orboni_ET_Orders::on_its_way($order_id))) {
            self::show($order_id, 'given_up');

            return;
        }
        if (! self::open($order_id)) {
            self::show($order_id, 'closed');

            return;
        }
        // Paid in full on its page, and the order still waits: it did not cover it, and is not on its way.
        if ((is_array($session) && Orboni_ET_Checkout::paid_short($session) && ! Orboni_ET_Orders::unfinished($order_id)) || Orboni_ET_Orders::paid_short($order_id)) {
            self::show($order_id, 'settle');

            return;
        }
        if (is_array($session) && Orboni_ET_Checkout::part_paid_closed($session)) {
            self::show($order_id, 'part_paid');

            return;
        }
        // On its way, or held for the site's review: the order is received, its tickets follow.
        if ((is_array($session) && Orboni_ET_Checkout::money_moving($session)) || Orboni_ET_Orders::unfinished($order_id)) {
            self::to_success($order_id);
        }
        // Still open: the page they came from, never another.
        if ($action === 'return' && Orboni_ET_Checkout::reusable($session) && $session['id'] === $id && ! Orboni_ET_Orders::gave_up($order_id)) {
            Orboni_ET_Checkout::redirect_to($session['url']);
        }
        // A coin chosen on the page they left: open still, its tickets held, and said so, with the way back to it.
        // Left open by this back link, found so while another request holds the order, or come back to with too
        // little time left to be sent on to it.
        if (Orboni_ET_Orders::picking($order_id, $session) && $session['id'] === $id) {
            self::show($order_id, Orboni_ET_Orders::gave_up($order_id) ? 'left_given_up' : 'left_open', '', self::back_to($order_id, $session));

            return;
        }
        // Gone back from a page that is still open (another request holds the order, or Orboni did not close it).
        if ($action === 'cancel' && is_array($session) && ($session['status'] ?? '') === 'open') {
            self::show($order_id, 'left');

            return;
        }
        // Orboni could not be read: nothing is said to be paid or not. It has no such page
        // (`gone`): nothing can be paid on it, and the buyer is told as of a page that ran out.
        if (! is_array($session) && $result !== 'gone' && $id !== '' && $secret !== '') {
            self::show($order_id, 'checking_return');

            return;
        }

        self::show($order_id, $action === 'cancel' ? 'cancelled' : 'expired');
    }

    /**
     * The way back to a page left open for the coin chosen on it: the
     * order's "Pay with crypto" link, which opens it again, when it is the
     * order's current page; the page itself when it is an older one.
     *
     * @param  array<string, mixed>  $session
     */
    private static function back_to($order_id, array $session)
    {
        // A given-up order is paid again only through its link, which takes it up within the limits and the stock.
        if (! Orboni_ET_Orders::gave_up($order_id) && $session['id'] !== Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_SESSION) && is_string($session['url'] ?? null)) {
            return $session['url'];
        }

        return self::return_url($order_id, 'pay');
    }

    /**
     * Tickets Commerce's success page, as after a card payment, its cart
     * emptied: the order is paid, or its money arrived or is on its way.
     */
    private static function to_success($order_id)
    {
        if (class_exists(Cart::class)) {
            tribe(Cart::class)->clear_cart();
        }
        wp_safe_redirect(self::success_page($order_id), 303);
        exit;
    }

    /** "Pay with crypto" on an order still waiting: its payment page, the one open or a new one; or what to say instead. */
    private static function pay($order_id)
    {
        $limits = Orboni_ET_Endpoint::limits();
        $visitor = Orboni_ET_Endpoint::visitor();
        if ($visitor !== '' && ! Orboni_ET_Endpoint::counted('v'.$visitor, $limits['visitor'], $limits['window'])) {
            self::show($order_id, 'limit');

            return;
        }
        $page = Orboni_ET_Checkout::payment_page($order_id);
        if (is_string($page)) {
            Orboni_ET_Checkout::redirect_to($page);
        }
        $code = $page->get_error_code();
        if ($code === 'paid' || in_array($code, ['moving', 'held'], true)) {
            self::to_success($order_id);
        }

        self::show($order_id, (string) $code, $page->get_error_message());
    }

    /** Waiting for its money, as Tickets Commerce has it. */
    private static function open($order_id)
    {
        return Orboni_ET_Orders::waiting_status(Orboni_ET_Orders::status($order_id));
    }

    public static function on_its_way()
    {
        return __('Your payment is on its way. Your order is confirmed and your tickets are emailed to you as soon as the network confirms the transfer; you can close this page.', 'orboni-for-event-tickets');
    }

    /** What the checkout's notice says for the order in this request. */
    private static function show($order_id, $what, $message = '', $link = '')
    {
        self::$show = ['order' => (int) $order_id, 'what' => (string) $what, 'message' => (string) $message, 'link' => (string) $link];
    }

    /**
     * The checkout's own notice, Tickets Commerce's error box, for the order
     * the buyer comes back with: what happened, and the "Pay with crypto"
     * link while the order can still be paid with crypto.
     *
     * @param  mixed  $vars
     * @return mixed
     */
    public static function checkout_notice($vars)
    {
        if (self::$show === null || ! is_array($vars)) {
            return $vars;
        }
        $order_id = self::$show['order'];
        $what = self::$show['what'];
        $titles = [
            'cancelled' => __('Crypto payment cancelled', 'orboni-for-event-tickets'),
            'expired' => __('Payment page closed', 'orboni-for-event-tickets'),
            'sold_out' => __('Tickets no longer available', 'orboni-for-event-tickets'),
            'no_stock' => __('Tickets no longer available', 'orboni-for-event-tickets'),
        ];
        $texts = [
            'cancelled' => __('You left the payment page before paying, and it is closed. Pay with crypto again below, or choose another way to pay.', 'orboni-for-event-tickets'),
            'expired' => __('The payment page closed before a payment arrived. Pay with crypto again below, or choose another way to pay.', 'orboni-for-event-tickets'),
            'checking_return' => __('Your payment could not be checked just now. If you paid, your order is confirmed by itself once the payment is; you can close this page.', 'orboni-for-event-tickets'),
            'left_open' => __('The payment page was left open, since a coin was chosen on it, and your tickets are held while it is: a payment sent to it still pays this order. To go back to it, use the link below.', 'orboni-for-event-tickets'),
            'left' => __('You left the payment page before paying. Pay with crypto again below, or choose another way to pay.', 'orboni-for-event-tickets'),
            'left_given_up' => __('The payment page was left open, since a coin was chosen on it, but this order was replaced or paid for another way: a payment sent to that page does not confirm it. To pay this order again, use the link below.', 'orboni-for-event-tickets'),
        ];
        $text = self::$show['message'] !== '' ? self::$show['message'] : ($texts[$what] ?? Orboni_ET_Checkout::refusal($what));

        $content = '<p>'.esc_html($text).'</p>';
        if (in_array($what, ['cancelled', 'expired', 'unavailable', 'left_open', 'left', 'left_given_up'], true) && self::open($order_id) && ! Orboni_ET_Orders::on_its_way($order_id) && ! Orboni_ET_Orders::part_paid_closed($order_id)) {
            $link = self::$show['link'] !== '' ? self::$show['link'] : self::return_url($order_id, 'pay');
            $content .= '<p><a class="tribe-common-c-btn-link orboni-et-pay" href="'.esc_url($link).'">'.esc_html(sprintf(
                /* translators: %d: order number */
                __('Pay with crypto (order #%d)', 'orboni-for-event-tickets'),
                $order_id
            )).'</a></p>';
        }

        $vars['has_error'] = true;
        $vars['error'] = [
            'title' => $titles[$what] ?? __('Crypto payment', 'orboni-for-event-tickets'),
            'content' => $content,
        ];

        return $vars;
    }

    /**
     * Under the success page's title, for a crypto order whose money is on
     * its way or held: that its tickets follow.
     */
    public static function success_line()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tickets Commerce's own argument of its success page.
        $gateway_order_id = isset($_GET[Success::$order_id_query_arg]) && is_string($_GET[Success::$order_id_query_arg]) ? sanitize_text_field(wp_unslash($_GET[Success::$order_id_query_arg])) : '';
        if ($gateway_order_id === '' || strpos($gateway_order_id, 'orboni-') !== 0) {
            return;
        }
        $order = tribe(Order::class)->get_from_gateway_order_id($gateway_order_id);
        $order_id = is_object($order) ? (int) $order->ID : 0;
        if ($order_id <= 0 || ! Orboni_ET_Orders::ours($order_id) || Orboni_ET_Orders::status($order_id) === Orboni_ET_Orders::COMPLETED || ! self::open($order_id) || Orboni_ET_Orders::gave_up($order_id)) {
            return;
        }
        $text = Orboni_ET_Orders::held($order_id) ? Orboni_ET_Checkout::refusal('held') : (Orboni_ET_Orders::on_its_way($order_id) || Orboni_ET_Orders::unfinished($order_id) ? self::on_its_way() : '');
        if ($text !== '') {
            echo '<p class="tribe-common-b1 orboni-et-success-line" role="status"><strong>'.esc_html($text).'</strong></p>';
        }
    }
}
