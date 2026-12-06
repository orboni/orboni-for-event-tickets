<?php

defined('ABSPATH') || exit;

use TEC\Common\StellarWP\DB\DB;
use TEC\Tickets\Commerce\Order;
use TEC\Tickets\Commerce\Status\Completed;
use TEC\Tickets\Commerce\Status\Not_Completed;
use TEC\Tickets\Commerce\Status\Pending;
use TEC\Tickets\Commerce\Status\Refunded;
use TEC\Tickets\Commerce\Status\Status_Handler;
use TEC\Tickets\Commerce\Stock_Validator;
use TEC\Tickets\Commerce\Ticket;

/**
 * An Orboni checkout session, read back, onto its Tickets Commerce order.
 * The one place a crypto order changes: the webhook, the buyer's return,
 * the page's back link and the scheduled check all come here with the
 * session as Orboni shows it now, so the order follows whatever arrives
 * first, twice or out of order.
 *
 * Tickets Commerce takes the tickets' stock and makes the attendees at the
 * status its "Stock Handling" setting names: Pending (its default) or
 * Completed. The order is Pending, its tickets held, while its payment page
 * is open ({@see Orboni_ET_Endpoint}); with Completed it stays Created.
 *
 * - complete + paid → the order Completed: Event Tickets' own actions (the
 *   attendees' tickets, the purchase receipt, the admin's email) run once.
 *   Event Tickets refuses Completed (or the Pending before it) when the
 *   tickets sold out meanwhile: the payment is then recorded on the order,
 *   which stays as it is, with a note to send the money back; the buyer is
 *   told so, in Event Tickets' own words for a Stripe payment that lost its
 *   tickets;
 * - on its way (processing), short of the amount (partially_paid) or held
 *   for the site's review (held) → a note; the tickets stay held;
 * - its page expired with nothing paid → a note, and tickets held at
 *   Pending are given back (Not Completed, as Event Tickets' PayPal does
 *   with a payment that did not complete). A payment that still arrives on
 *   the page, which Orboni takes up to a day late, takes them again through
 *   Pending if they are still there;
 * - money that paid it left the chain → Reversed, as Event Tickets' PayPal
 *   marks a reversed payment. Event Tickets lets no order out of Reversed:
 *   paid in full again, it is said in a note;
 * - cancelled, failed, refunded, trashed or deleted, or its event or one of
 *   its tickets deleted → its pages that can still be paid, late payments
 *   included, are closed at Orboni; never one money is on its way to.
 *
 * An order is marked in steps. {@see META_STEP} keeps how far the order
 * got and which page paid it, so a later call does what is left. Event
 * Tickets changes the status, makes the attendees, takes the stock and
 * queues its emails (the tickets, the receipt, the admin's) in one database
 * transaction, and refuses a second Completed. From 5.31.1 its database
 * layer nests transactions as savepoints, so a request that ends inside it
 * leaves nothing done and nothing queued. Before 5.31.1 the email queue's
 * own transaction commits Event Tickets' half way: {@see META_ACTIONS} is
 * saved `began` before and `ended` after, and a later call that finds an
 * order Completed with `began` checks Event Tickets' own markers of what
 * ran and says in a note what did not (an email, the stock), never running
 * anything twice.
 *
 * The notes are the order's ("Crypto payment (Orboni)" on its screen), for
 * the site's admins; the buyer hears only Event Tickets' own emails.
 */
class Orboni_ET_Orders
{
    /** The session the order is paid on now. */
    public const META_SESSION = '_orboni_session_id';

    /** Every session made for the order, as JSON: a buyer may still pay an older one. */
    public const META_SESSIONS = '_orboni_session_ids';

    /** The amount the current session asks, in the currency's smallest unit, and its currency. */
    public const META_AMOUNT = '_orboni_amount';

    public const META_ATTEMPT = '_orboni_attempt';

    public const META_EXPIRES = '_orboni_expires_at';

    /** What was last applied, by page, as JSON: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    /**
     * How far its payment got, and the page that paid it, in one value:
     * "paying cs_…", "paid cs_…", "refused cs_…" (paid, and Event Tickets
     * refused the order: its tickets sold out), "reversing cs_…" or
     * "reversed cs_…".
     */
    public const META_STEP = '_orboni_step';

    /** The webhook events already taken, as JSON, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** The random key the return, back and pay addresses carry. */
    public const META_TOKEN = '_orboni_token';

    /** Sessions already said, in a note, to carry another site's marker (JSON). */
    public const META_FOREIGN = '_orboni_foreign';

    /** What the payment page took: coin, amount, network (JSON). */
    public const META_PAID = '_orboni_payment';

    /** The order's notes, one meta row each (JSON: time and text). */
    public const META_NOTE = '_orboni_note';

    /** "began <time>" once the plugin started Event Tickets' Completed actions, "ended" once they returned or were checked. */
    public const META_ACTIONS = '_orboni_actions';

    /** The site's admin was emailed about the order: one row per reason ("refused", "watch"). */
    public const META_ALERTED = '_orboni_alerted';

    /** A one-way hash of the address the order was checked out from, to count a visitor's open pages. */
    public const META_VISITOR = '_orboni_visitor';

    public const EVENTS_KEPT = 30;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REFUSED = 'refused';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    /** Tickets Commerce's status slugs. */
    public const COMPLETED = 'completed';

    public const PENDING = 'pending';

    public const CREATED = 'created';

    public const NOT_COMPLETED = 'not-completed';

    /** The scheduled read-back (WP-Cron). */
    public const CHECK_HOOK = 'orboni_event_tickets_check_order';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still take a payment on it. */
    private const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * An order whose money is on its way or held for review is read back,
     * further apart the longer ago its page ended (at most this many
     * minutes), for as long as Orboni watches a transfer on its way
     * (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The order's newest pages read by a check: a buyer may have paid an older one. */
    private const PAGES_READ = 10;

    /** The statuses of an order still waiting for its money. */
    private const WAITING = ['created', 'pending', 'not-completed', 'action-req', 'approved'];

    /** Statuses another hand sets that end an order: its pages are closed. */
    private const CLOSING = ['not-completed', 'denied', 'voided', 'refunded', 'trash'];

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /** @var array<int, bool> orders whose status this plugin is changing now */
    private static $changing = [];

    /** @var array<int, bool> orders another hand ended in this request, whose pages are closed at its end */
    private static $to_close = [];

    /** @var array<int, bool> orders this plugin is completing from Pending now */
    private static $completing = [];

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        // Cancelled, failed or refunded in the order's Actions box, trashed, or ended by Event Tickets itself.
        add_action('tec_tickets_commerce_order_status_transition', [self::class, 'status_changed'], 10, 3);
        // An order, an event, or one of its tickets deleted for good.
        add_action('before_delete_post', [self::class, 'deleting'], 10, 1);
        add_action('shutdown', [self::class, 'close_ended'], 0);
        // Completed only from Pending, as it was read: checked inside Event Tickets' own transaction.
        add_action('tec_tickets_commerce_order_status_transition', [self::class, 'guard_completion'], 0, 3);
        // Refunded or Not Completed gives back only stock an order holds (Event Tickets' own action adds it back whatever).
        add_filter('tec_tickets_commerce_order_status_refunded_get_flags', [self::class, 'stockless_flags'], 20, 2);
        add_filter('tec_tickets_commerce_order_status_not-completed_get_flags', [self::class, 'stockless_flags'], 20, 2);
    }

    /**
     * The order as Tickets Commerce reads it, past its cache, or null.
     *
     * @return WP_Post|null
     */
    public static function order($order_id)
    {
        $order_id = (int) $order_id;
        if ($order_id <= 0 || ! function_exists('tec_tc_get_order')) {
            return null;
        }
        $order = tec_tc_get_order($order_id, OBJECT, 'raw', true);

        return $order instanceof WP_Post && $order->post_type === Order::POSTTYPE ? $order : null;
    }

    /** An order of this gateway. */
    public static function ours($order_id)
    {
        $order_id = (int) $order_id;

        return $order_id > 0 && get_post_type($order_id) === Order::POSTTYPE && (string) get_post_meta($order_id, Order::$gateway_meta_key, true) === Orboni_ET_Settings::ID;
    }

    /** The order's status as saved, read past every cache: pending, completed, not-completed… */
    public static function status($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the order as it is now: another request may have changed it.
        $wp_status = (string) $wpdb->get_var($wpdb->prepare("SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", (int) $order_id));
        if ($wp_status === '') {
            return '';
        }
        $status = tribe(Status_Handler::class)->get_by_wp_slug($wp_status);

        return is_object($status) ? (string) $status->get_slug() : $wp_status;
    }

    public static function waiting_status($status)
    {
        return in_array((string) $status, self::WAITING, true);
    }

    /** "Completed", "Not Completed", "Failed": Event Tickets' name for an order status. */
    public static function status_label($status)
    {
        $object = tribe(Status_Handler::class)->get_by_slug((string) $status);

        return is_object($object) && method_exists($object, 'get_name') ? (string) $object->get_name() : (string) $status;
    }

    /** @return string the meta's value, or '' */
    public static function meta($order_id, $key)
    {
        $value = get_post_meta((int) $order_id, $key, true);

        return is_scalar($value) ? (string) $value : '';
    }

    public static function set_meta($order_id, $key, $value)
    {
        update_post_meta((int) $order_id, $key, wp_slash((string) $value));
    }

    /** @return array<mixed> a meta kept as JSON */
    private static function json_meta($order_id, $key)
    {
        $value = json_decode(self::meta($order_id, $key), true);

        return is_array($value) ? $value : [];
    }

    /** @param  array<mixed>  $value */
    public static function set_list($order_id, $key, array $value)
    {
        self::set_meta($order_id, $key, (string) wp_json_encode($value));
    }

    /** @return list<string> */
    public static function sessions($order_id)
    {
        return array_values(array_filter(self::json_meta($order_id, self::META_SESSIONS), 'is_string'));
    }

    /** The order's random key for its return, back and pay addresses, made the first time it is asked. */
    public static function token($order_id)
    {
        $token = self::meta($order_id, self::META_TOKEN);
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            self::set_meta($order_id, self::META_TOKEN, $token);
        }

        return $token;
    }

    /** A note on the order, shown to its admins in its "Crypto payment (Orboni)" box. */
    public static function note($order_id, $message)
    {
        if (get_post_type((int) $order_id) !== Order::POSTTYPE) {
            return;
        }
        add_post_meta((int) $order_id, self::META_NOTE, wp_slash((string) wp_json_encode(['time' => time(), 'text' => sanitize_textarea_field($message)])));
    }

    /** @return list<array{time: int, text: string}> the order's notes, the oldest first */
    public static function notes($order_id)
    {
        $notes = [];
        foreach ((array) get_post_meta((int) $order_id, self::META_NOTE, false) as $row) {
            $note = json_decode((string) $row, true);
            if (is_array($note) && isset($note['text'])) {
                $notes[] = ['time' => (int) ($note['time'] ?? 0), 'text' => (string) $note['text']];
            }
        }

        return $notes;
    }

    /**
     * The order's total, in the currency's smallest unit, and its currency.
     *
     * @return array{0: int, 1: string}
     */
    public static function due($order_id)
    {
        $currency = strtoupper((string) get_post_meta((int) $order_id, Order::$currency_meta_key, true));
        $total = (string) get_post_meta((int) $order_id, Order::$total_value_meta_key, true);

        return [Orboni_ET_Settings::minor($total, $currency), $currency];
    }

    /**
     * The session is this order's (its id among the order's pages, the
     * order as its reference) but names another site: this site's address
     * changed (http to https, a www) after the page was made. It is left
     * alone, and a note says why, once a page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function foreign($order_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');
        if ($id === '' || ! in_array($id, self::sessions($order_id), true) || (string) ($session['client_reference_id'] ?? '') !== (string) (int) $order_id) {
            return;
        }
        $said = array_values(array_filter(self::json_meta($order_id, self::META_FOREIGN), 'is_string'));
        if (in_array($id, $said, true)) {
            return;
        }
        $said[] = $id;
        self::set_list($order_id, self::META_FOREIGN, $said);
        self::note($order_id, sprintf(
            /* translators: %s: Orboni checkout session id */
            __('Orboni\'s payment page %s was made for this order, but under another address of this site (the site\'s address changed since, from http to https or to or from www, say). It is left alone here; check it in the Orboni dashboard and complete the order by hand if it was paid.', 'orboni-for-event-tickets'),
            $id
        ));
    }

    /**
     * One of the order's sessions read back and applied, with the order to
     * itself: the webhook, the buyer's return and a check can land in the
     * same second, and a session read before the lock could be older than
     * what another request has applied. A step that fails is logged, and a
     * later call goes on from it; the event is taken only after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such order) or
     *                                                        `gone` (Orboni has no such session); or, to be tried again, `busy`,
     *                                                        `unavailable` (Orboni did not answer) or `failed`. Then the session,
     *                                                        when it was read.
     */
    public static function sync($order_id, $session_id, $event = '', $event_id = '')
    {
        $order_id = (int) $order_id;
        $lock = 'orboni_event_tickets_lock_'.$order_id;
        if (! Orboni_ET_Lock::take($lock)) {
            self::check_again($order_id);

            return ['busy', null];
        }

        $session = null;
        try {
            if (! self::ours($order_id)) {
                return ['none', null];
            }
            // What another request wrote while this one waited for the lock.
            wp_cache_delete($order_id, 'post_meta');
            clean_post_cache($order_id);

            $taken = self::json_meta($order_id, self::META_EVENTS);
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $read = (new Orboni_ET_Api(Orboni_ET_Settings::secret_key()))->get_session($session_id);
            if (is_wp_error($read) && Orboni_ET_Checkout::not_found($read)) {
                // Another key's mode, a site moved: nothing can be paid on it, and nothing reads it again for that.
                Orboni_ET_Log::info(sprintf('Order %d: Orboni has no session %s.', $order_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_ET_Log::error(sprintf('Order %d: could not read session %s: %s', $order_id, $session_id, $read->get_error_message()));
                self::check_again($order_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($order_id, $session, $event);
            self::keep_watching($order_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                self::set_list($order_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_ET_Log::error(sprintf('Order %d, session %s: %s Tried again later.', $order_id, $session_id, $e->getMessage()));
            self::check_again($order_id);

            return ['failed', $session];
        } finally {
            Orboni_ET_Lock::release($lock);
        }
    }

    /**
     * Read-backs for a new session: the order is right even when no webhook
     * is set up and the buyer never comes back, and a payment that arrives
     * up to a day after the page expired is still found.
     */
    public static function schedule($order_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $order_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($order_id, array $times)
    {
        wp_clear_scheduled_hook(self::CHECK_HOOK, [$order_id]);
        foreach (array_unique($times) as $time) {
            wp_schedule_single_event($time, self::CHECK_HOOK, [$order_id]);
        }
    }

    /** A read-back at `$at`, unless one comes sooner. */
    private static function add_check($order_id, $at)
    {
        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $order_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $order_id]);
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from 15 minutes. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the order's newest page ended, for three days.
     * While money is on its way as last read back ({@see watched()}), for
     * as long as {@see keep_watching()} would read it: one read that fails
     * on day four must not end the watch, which only a read that worked
     * goes on with.
     */
    private static function check_again($order_id)
    {
        $past = time() - (int) self::meta($order_id, self::META_EXPIRES);
        if ($past < self::WATCH_DAYS * DAY_IN_SECONDS && self::watched($order_id)) {
            self::add_check($order_id, time() + self::back_off($past, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($past, DAY_IN_SECONDS));
        }
    }

    /** One of the order's pages, as last read back, has money on its way, held, or part paid while open, and the order still waits. */
    private static function watched($order_id)
    {
        if (! self::waiting_status(self::status($order_id))) {
            return false;
        }
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way, held for review, or part paid on a page still open,
     * for an order still waiting: read back again, further apart the longer
     * ago its page ended, for 14 days, so it is recorded once final (or
     * accepted in the Orboni dashboard) even when no webhook comes.
     *
     * @param  array<string, mixed>  $session
     */
    private static function keep_watching($order_id, array $session)
    {
        $payment = (string) ($session['payment_status'] ?? '');
        $on_its_way = in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && ($session['status'] ?? '') === 'open');
        if (! $on_its_way || ! self::belongs($order_id, $session) || ! self::waiting_status(self::status($order_id))) {
            return;
        }

        $since = time() - (int) ($session['expires_at'] ?? 0);
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));

            return;
        }

        // The last read of the watch: nothing reads it again by itself, and the order holds its tickets.
        if (self::alert($order_id, 'watch', sprintf(
            /* translators: 1: order number, 2: Orboni session id, 3: what Orboni shows, e.g. "processing" or "held" */
            __('A crypto payment for order #%1$d has not been completed after 14 days: its Orboni payment page %2$s still shows it %3$s. The order is still waiting, and holds its tickets. Check the payment in the Orboni dashboard: accept it there, or settle it with the buyer and cancel the order.', 'orboni-for-event-tickets'),
            $order_id,
            (string) $session['id'],
            $payment
        ))) {
            self::note($order_id, sprintf(
                /* translators: %s: Orboni session id */
                __('Its payment on Orboni page %s was still not complete 14 days after the page ended, and is no longer checked by itself; the site\'s admin was emailed. Accept it in the Orboni dashboard, or settle it with the buyer and cancel the order.', 'orboni-for-event-tickets'),
                (string) $session['id']
            ));
        }
    }

    /**
     * One email to the site's admin about an order, once for each reason:
     * money that needs them (paid while its tickets sold out, or still not
     * complete after the watch). Plain text, a link to the order's screen.
     *
     * @return bool whether it was sent now (false when it was sent before)
     */
    private static function alert($order_id, $reason, $text)
    {
        if (in_array($reason, (array) get_post_meta((int) $order_id, self::META_ALERTED, false), true)) {
            return false;
        }
        add_post_meta((int) $order_id, self::META_ALERTED, $reason);
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $summary = json_decode(self::meta($order_id, self::META_PAID), true);
        $paid = is_array($summary) && isset($summary['amount'], $summary['coin'])
            ? sprintf('%s %s (%s)', $summary['amount'], $summary['coin'], (string) ($summary['received'] ?? ''))
            : '';
        $body = $text."\n\n"
            .($paid !== '' ? sprintf(
                /* translators: %s: what was paid, e.g. "25.00 USDT (25.00 USD)" */
                __('Paid: %s', 'orboni-for-event-tickets'),
                $paid
            )."\n" : '')
            .sprintf(
                /* translators: %s: the order's screen in the admin */
                __('The order: %s', 'orboni-for-event-tickets'),
                admin_url('post.php?post='.(int) $order_id.'&action=edit')
            )."\n";
        wp_mail((string) get_option('admin_email'), sprintf(
            /* translators: 1: site name, 2: order number */
            __('[%1$s] A crypto payment needs your attention: order #%2$d', 'orboni-for-event-tickets'),
            $site,
            $order_id
        ), $body);
        Orboni_ET_Log::error(sprintf('Order %d: the site\'s admin was emailed (%s).', $order_id, $reason));

        return true;
    }

    /** A scheduled read-back: the order's newest pages, the oldest of them first. */
    public static function check($order_id)
    {
        $order_id = (int) $order_id;
        if (! self::ours($order_id) || Orboni_ET_Settings::secret_key() === '') {
            return;
        }

        self::read_back($order_id);
    }

    /**
     * The order's newest pages read back and applied now, the oldest of
     * them first.
     *
     * @return bool false when one of them could not be (Orboni did not
     *              answer, another request has the order, a step failed)
     */
    public static function read_back($order_id)
    {
        $read = true;
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            [$result] = self::sync($order_id, $id);
            $read = $read && in_array($result, ['applied', 'duplicate', 'gone'], true);
        }

        return $read;
    }

    /**
     * How far the order got, and the page that paid it; two empty strings
     * while none has.
     *
     * @return array{0: string, 1: string}
     */
    private static function step($order_id)
    {
        $parts = explode(' ', self::meta($order_id, self::META_STEP), 2);
        if (count($parts) !== 2 || ! in_array($parts[0], [self::PAYING, self::PAID, self::REFUSED, self::REVERSING, self::REVERSED_STEP], true)) {
            return ['', ''];
        }

        return $parts;
    }

    /** Paid or taken back, with a step not done yet. */
    public static function unfinished($order_id)
    {
        return in_array(self::step($order_id)[0], [self::PAYING, self::REVERSING], true);
    }

    /** Paid, and Event Tickets refused the order: its tickets sold out meanwhile. */
    public static function refused($order_id)
    {
        return self::step($order_id)[0] === self::REFUSED;
    }

    /** @return array<string, string> by page */
    private static function states($order_id)
    {
        return self::json_meta($order_id, self::META_STATE);
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($order_id, array $session)
    {
        $states = self::states($order_id);
        $states[(string) $session['id']] = self::state($session);
        self::set_list($order_id, self::META_STATE, $states);
    }

    /**
     * Money arrived, or is on its way, on one of the order's pages: an
     * order that completes by itself once it is final. Part of the amount
     * on a page that closed does not: the site settles it.
     */
    public static function on_its_way($order_id)
    {
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if (in_array($payment, ['processing', 'held', 'paid'], true) || ($payment === 'partially_paid' && $status !== 'expired')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Money on its way to one of the order's pages, as last read back: on
     * the chain, or part of it on a page still open. Not held for review,
     * nor closed part paid: those wait for the site, not for the chain.
     */
    public static function moving($order_id)
    {
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = array_pad(explode(':', (string) $state, 2), 2, '');
            if ($payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')) {
                return true;
            }
        }

        return false;
    }

    /** Held for the site's review on one of the order's pages, as last read back. */
    public static function held($order_id)
    {
        foreach (self::states($order_id) as $state) {
            if (substr((string) $state, -5) === ':held') {
                return true;
            }
        }

        return false;
    }

    /**
     * One of the order's pages was paid in full, and the order still waits
     * without having been refused: what arrived did not cover what it costs.
     * Not on its way.
     */
    public static function paid_short($order_id)
    {
        return in_array('complete:paid', self::states($order_id), true) && self::step($order_id)[0] === '' && self::waiting_status(self::status($order_id));
    }

    /** One of the order's pages closed with part of the amount paid: the buyer is to settle it with the site. */
    public static function part_paid_closed($order_id)
    {
        return in_array('expired:partially_paid', self::states($order_id), true);
    }

    /**
     * The order's newest page ended less than LATE_HOURS ago, or has not
     * ended: Orboni may still take a payment on it.
     */
    private static function late($order_id)
    {
        return (int) self::meta($order_id, self::META_EXPIRES) > time() - self::LATE_HOURS * HOUR_IN_SECONDS;
    }

    /**
     * An order's status changed by another hand (an admin's Actions box,
     * Event Tickets ending the duplicates of an order paid another way, the
     * trash): an order that can no longer be paid has its payable pages
     * closed at the end of the request, outside Event Tickets' database
     * transaction. Refunded gets a note: nothing goes back by itself.
     *
     * @param  mixed  $new_status
     * @param  mixed  $old_status
     * @param  mixed  $post
     */
    public static function status_changed($new_status, $old_status, $post)
    {
        if (! $post instanceof WP_Post || ! is_object($new_status) || ! method_exists($new_status, 'get_slug')) {
            return;
        }
        $order_id = (int) $post->ID;
        if (isset(self::$changing[$order_id]) || ! self::ours($order_id) || self::sessions($order_id) === []) {
            return;
        }
        $slug = (string) $new_status->get_slug();
        if ($slug === 'refunded') {
            self::note($order_id, __('Marked Refunded in Event Tickets. Orboni sends nothing back by itself: send the money back to the buyer from your wallet.', 'orboni-for-event-tickets'));
        }
        if (in_array($slug, self::CLOSING, true)) {
            self::$to_close[$order_id] = true;
        }
    }

    /**
     * The plugin completes an order only from Pending, where Event Tickets
     * took its stock: when another hand moved it on in between (Event
     * Tickets' duplicate cleanup, an admin), Event Tickets would let Not
     * Completed go straight to Completed (its Pending is in the order's
     * log), taking no stock and making no attendees. The status it leaves,
     * read here inside Event Tickets' own transaction, must be Pending;
     * otherwise the change is refused and the next call goes through Pending.
     *
     * @param  mixed  $new_status
     * @param  mixed  $old_status
     * @param  mixed  $post
     *
     * @throws RuntimeException when the order left Pending meanwhile
     */
    public static function guard_completion($new_status, $old_status, $post)
    {
        if (! $post instanceof WP_Post || ! isset(self::$completing[(int) $post->ID]) || ! is_object($new_status) || $new_status->get_slug() !== self::COMPLETED) {
            return;
        }
        $old = is_object($old_status) && method_exists($old_status, 'get_slug') ? (string) $old_status->get_slug() : '';
        if ($old !== self::PENDING) {
            throw new RuntimeException(sprintf('The order was %s, not Pending, when it was to be completed.', esc_html($old !== '' ? $old : 'unknown')));
        }
    }

    /**
     * Event Tickets' Refunded and Not Completed add the order's tickets back
     * to the stock whether the order holds them or not. A crypto order that
     * holds none (refused when its tickets sold out, given back when its page
     * ran out, or never taken with "Stock Handling" at Completed) gives none
     * back: the event would otherwise sell them twice.
     *
     * @param  mixed  $flags
     * @param  mixed  $post
     * @return mixed
     */
    public static function stockless_flags($flags, $post = null)
    {
        if (! is_array($flags) || ! $post instanceof WP_Post || ! self::ours($post->ID) || self::holds_stock($post->ID)) {
            return $flags;
        }

        return array_values(array_diff($flags, ['increase_stock']));
    }

    /** The pages of the orders ended in this request, closed now that Event Tickets' transaction is over. */
    public static function close_ended()
    {
        $orders = array_keys(self::$to_close);
        self::$to_close = [];
        foreach ($orders as $order_id) {
            $status = self::status($order_id);
            if ($status === '' || ! in_array($status, self::CLOSING, true)) {
                continue;
            }
            self::close_pages($order_id, true);
        }
    }

    /**
     * Posts about to be deleted for good. A crypto order: its pages that can
     * still be paid are closed first, and its read-backs dropped; it has
     * nowhere to keep a note, so only the debug log says what happened. An
     * event, or a ticket: the crypto orders still waiting for it can no
     * longer give their tickets, so their pages are closed, each with a note.
     *
     * @param  int  $post_id
     */
    public static function deleting($post_id)
    {
        global $wpdb;

        $post_id = (int) $post_id;
        if ($post_id <= 0 || ! class_exists(Order::class) || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        $type = (string) get_post_type($post_id);
        $ticket_types = function_exists('tribe_get_option') ? (array) tribe_get_option('ticket-enabled-post-types', []) : [];
        if ($type !== Order::POSTTYPE && $type !== Ticket::POSTTYPE && ! in_array($type, $ticket_types, true)) {
            return;
        }
        if ($type === Order::POSTTYPE) {
            if (self::ours($post_id) && self::sessions($post_id) !== []) {
                self::close_pages($post_id, false);
                wp_clear_scheduled_hook(self::CHECK_HOOK, [$post_id]);
            }

            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tickets Commerce's own order meta, read as it is now.
        $ids = (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->postmeta} g ON g.post_id = m.post_id AND g.meta_key = %s AND g.meta_value = %s WHERE m.meta_key IN (%s, %s) AND m.meta_value = %s",
            Order::$gateway_meta_key,
            Orboni_ET_Settings::ID,
            Order::$tickets_in_order_meta_key,
            Order::$events_in_order_meta_key,
            (string) $post_id
        ));
        foreach (array_map('intval', $ids) as $order_id) {
            if (! self::waiting_status(self::status($order_id)) || self::sessions($order_id) === []) {
                continue;
            }
            self::note($order_id, sprintf(
                /* translators: %d: the deleted post's id */
                __('An event or a ticket of this order (#%d) was deleted, so its crypto payment pages that could still be paid are closed.', 'orboni-for-event-tickets'),
                $post_id
            ));
            self::close_pages($order_id, true);
        }
    }

    /**
     * An order no longer to be paid: its pages that can still be paid are
     * closed at Orboni — the open ones, and those that ran out less than a
     * day ago, on which Orboni would still complete a late payment. Money
     * that still arrives on a closed page is held for the site's review in
     * the Orboni dashboard, never completed; a page paid meanwhile stays
     * paid, and the webhook or a check says so on the order.
     *
     * Never a page money is on its way to: closed, a payment sent in time
     * would be held too. So that page is left as it is, and a note names it.
     * Nor one that cannot be read just now: a note asks to look at it, and
     * nothing tries again. Nor one that is not this site's (a copy of the
     * site with its database and key, under another address). A page seen
     * run out, of an order whose newest page ended over LATE_HOURS ago,
     * cannot be paid any more and is not asked about. Each page is asked
     * once, with a short wait: once Orboni is not reached, no other page of
     * that request is asked, and each page left unread gets its note.
     *
     * @param  bool  $notes  whether the order stays to keep notes (a delete has none)
     * @return string `moving` when money is on its way to one of its pages, `checking` when one could not be read, '' otherwise
     */
    public static function close_pages($order_id, $notes)
    {
        $order_id = (int) $order_id;
        if (self::sessions($order_id) === [] || Orboni_ET_Settings::secret_key() === '') {
            return '';
        }
        $found = '';

        $say = static function ($message) use ($order_id, $notes) {
            if ($notes) {
                self::note($order_id, $message);
            } else {
                Orboni_ET_Log::error(sprintf('Order %d, deleted: %s', $order_id, $message));
            }
        };
        $api = new Orboni_ET_Api(Orboni_ET_Settings::secret_key(), true);
        $states = self::states($order_id);
        $ended = ! self::late($order_id);
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            $state = (string) ($states[$id] ?? '');
            if (strpos($state, 'complete:') === 0 || ($ended && strpos($state, 'expired:') === 0)) {
                continue;
            }
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                // Orboni has no such page: nothing to close.
                if (! Orboni_ET_Checkout::not_found($session)) {
                    $found = $found === '' ? 'checking' : $found;
                    Orboni_ET_Log::error(sprintf('Order %d: session %s could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                    $say(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This order is no longer to be paid, but its Orboni payment page %s could not be checked, so it was not closed. Check it in the Orboni dashboard, and close it there if it can still be paid.', 'orboni-for-event-tickets'),
                        $id
                    ));
                }

                continue;
            }
            if (! self::belongs($order_id, $session)) {
                Orboni_ET_Log::error(sprintf('Order %d: session %s is not this site\'s; not closed.', $order_id, $id));
                if ($notes) {
                    self::foreign($order_id, $session);
                }

                continue;
            }
            if (self::money_on_its_way($session)) {
                $found = 'moving';
                $say(sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('This order is no longer to be paid, but money for it is on its way to, or has arrived on, its Orboni payment page %s, which was left as it is, so that payment is not held for review. Check it in the Orboni dashboard.', 'orboni-for-event-tickets'),
                    $id
                ));

                continue;
            }
            if (! self::payable($session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_ET_Checkout::not_found($closed)) {
                    Orboni_ET_Log::error(sprintf('Order %d: session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    $say(sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This order is no longer to be paid, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so it cannot be paid.', 'orboni-for-event-tickets'),
                        $id
                    ));
                }

                continue;
            }
            // Orboni leaves a page it cannot close as it is: said only once it is closed.
            if (($closed['status'] ?? '') === 'expired' && ! empty($closed['closed_at'])) {
                if ($id === self::meta($order_id, self::META_SESSION)) {
                    self::set_meta($order_id, self::META_EXPIRES, (string) time());
                }
                $say(sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('Its Orboni payment page %s is closed, so it can no longer be paid. A payment that still arrives on it is held for your review in the Orboni dashboard.', 'orboni-for-event-tickets'),
                    $id
                ));
            }
        }

        return $found;
    }

    /**
     * A page Orboni may still complete a payment on: open, or ran out less
     * than LATE_HOURS ago and not closed since; not one held for the site's
     * review, which Orboni does not close.
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return empty($session['needs_review']) && ($status === 'open'
            || ($status === 'expired' && empty($session['closed_at']) && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS));
    }

    /**
     * Money on its way on the page, at any age (processing), part of it on a
     * page still open, or all of it there and not recorded yet: a page that
     * is never closed.
     *
     * @param  array<string, mixed>  $session
     */
    private static function money_on_its_way(array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open') || ($status === 'complete' && $payment === 'paid');
    }

    /**
     * This order's session: made for it by this site. The webhook checks
     * the same before reading anything back, and a session read back is
     * checked again here.
     *
     * @param  array<string, mixed>  $session
     */
    public static function belongs($order_id, array $session)
    {
        $id = (string) ($session['id'] ?? '');

        return $id !== ''
            && in_array($id, self::sessions($order_id), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) (int) $order_id
            && (string) (((array) ($session['metadata'] ?? []))['eventtickets_site'] ?? '') === Orboni_ET_Settings::site_key();
    }

    /**
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     */
    private static function apply($order_id, array $session, $event = '')
    {
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($order_id, $session)) {
            Orboni_ET_Log::error(sprintf('Order %d: session %s is not this order\'s; left alone.', $order_id, $id));
            self::foreign($order_id, $session);

            return;
        }

        $payment = (string) ($session['payment_status'] ?? '');
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        // Closed before its time (its back link, a cancel): its end as Orboni has it now.
        $ends = (int) ($session['expires_at'] ?? 0);
        if ($id === self::meta($order_id, self::META_SESSION) && $ends > 0 && $ends < (int) self::meta($order_id, self::META_EXPIRES)) {
            self::set_meta($order_id, self::META_EXPIRES, (string) $ends);
        }

        [$step, $paid_by] = self::step($order_id);
        if ($paid_by !== '') {
            self::follow($order_id, $session, $event, $step, $paid_by);

            return;
        }

        if ((self::states($order_id)[$id] ?? '') !== $state) {
            if (! self::waiting_status(self::status($order_id))) {
                // Cancelled, failed, refunded or completed another way meanwhile: not changed by itself. Money that arrives anyway is said.
                if ($paid_here || in_array($payment, ['processing', 'partially_paid', 'held'], true)) {
                    self::left_alone($order_id, $session);
                }
            } elseif ($paid_here) {
                if (! self::complete($order_id, $session)) {
                    return;
                }
            } else {
                self::note_unpaid($order_id, $session);
            }

            self::set_state($order_id, $session);
        }

        self::maybe_release($order_id);
    }

    /**
     * Tickets held at Pending given back once the order's current page
     * expired with nothing paid and no money is on any of its pages: Not
     * Completed, as Event Tickets' PayPal leaves a payment that did not
     * complete. With "Stock Handling" at Completed a Pending order holds
     * nothing, and stays as it is.
     */
    private static function maybe_release($order_id)
    {
        $current = self::meta($order_id, self::META_SESSION);
        if ($current === '' || (self::states($order_id)[$current] ?? '') !== 'expired:unpaid' || self::step($order_id)[0] !== ''
            || self::status($order_id) !== self::PENDING || self::on_its_way($order_id) || self::part_paid_closed($order_id) || ! self::took_stock($order_id)) {
            return;
        }
        if (self::transition($order_id, Not_Completed::SLUG)) {
            self::note($order_id, __('The Orboni payment page expired with nothing paid, so the order\'s tickets were given back: it is Not Completed now. A payment that still arrives on the page within a day takes them again, if they are still there.', 'orboni-for-event-tickets'));
            Orboni_ET_Log::info(sprintf('Order %d: released, its page expired unpaid.', $order_id));
        } else {
            Orboni_ET_Log::error(sprintf('Order %d: its page expired unpaid, but Event Tickets did not mark it Not Completed; tried again later.', $order_id));
        }
    }

    /**
     * Whether the order's Pending took its tickets' stock (Event Tickets'
     * "Stock Handling" at Pending, its default) and has not given it back
     * since: Event Tickets marks each of the two each time it runs.
     */
    public static function took_stock($order_id)
    {
        $taken = self::marker($order_id, 'decrease_stock', Pending::class);
        $given = self::marker($order_id, 'increase_stock', Not_Completed::class);

        return $taken > 0 && $taken > $given;
    }

    /**
     * Whether the order holds its tickets' stock now: Event Tickets took it
     * (at Pending, or at Completed with "Stock Handling" at Completed) after
     * it last gave it back (at Not Completed or Refunded).
     */
    public static function holds_stock($order_id)
    {
        $taken = max(self::marker($order_id, 'decrease_stock', Pending::class), self::marker($order_id, 'decrease_stock', Completed::class));
        $given = max(self::marker($order_id, 'increase_stock', Not_Completed::class), self::marker($order_id, 'increase_stock', Refunded::class));

        return $taken > 0 && $taken > $given;
    }

    /** The latest time Event Tickets ran a flag's action for the order at a status, 0 for never. */
    private static function marker($order_id, $flag, $status_class)
    {
        $times = (array) get_post_meta((int) $order_id, Order::get_flag_action_marker_meta_key($flag, tribe($status_class)), false);

        return $times === [] ? 0 : max(array_map('intval', $times));
    }

    /**
     * The order moved to a status by Event Tickets' own `modify_status()`,
     * which runs its actions (stock, attendees, emails queued) in a
     * database transaction and refuses what the stock does not allow. An
     * exception thrown inside it (another plugin's hook) leaves that
     * transaction open, and Event Tickets' lock on the order taken: every
     * level of it is rolled back here (from 5.31.1 nested ones are
     * savepoints) and the lock given back, so the next call starts clean.
     * Completed is asked only from Pending ({@see guard_completion()}).
     */
    public static function transition($order_id, $slug)
    {
        $order_id = (int) $order_id;
        self::$changing[$order_id] = true;
        if ($slug === self::COMPLETED) {
            self::$completing[$order_id] = true;
        }
        try {
            return (bool) tribe(Order::class)->modify_status($order_id, $slug);
        } catch (Throwable $e) {
            if (class_exists(DB::class)) {
                if (method_exists(DB::class, 'transactionLevel')) {
                    for ($i = 0; $i < 10 && DB::transactionLevel() > 0; $i++) {
                        DB::rollback();
                    }
                } else {
                    DB::rollback();
                }
            }
            $orders = tribe(Order::class);
            if (method_exists($orders, 'get_lock_id') && $orders->get_lock_id() !== '') {
                $orders->unlock_order($order_id);
            }

            throw $e;
        } finally {
            unset(self::$changing[$order_id], self::$completing[$order_id]);
            clean_post_cache($order_id);
        }
    }

    /**
     * The order's tickets are not there any more for it: Event Tickets
     * refused it for lack of stock.
     */
    private static function sold_out($order_id)
    {
        if (! class_exists(Stock_Validator::class)) {
            return false;
        }
        $order = self::order($order_id);
        $checked = $order instanceof WP_Post ? tribe(Stock_Validator::class)->validate_order_stock($order) : true;

        // Only "not enough" is an answer: a lock that timed out (`tec-tc-stock-lock-failed`) is tried again.
        return is_wp_error($checked) && in_array($checked->get_error_code(), ['tec-tc-insufficient-stock', 'tec-tc-invalid-ticket'], true);
    }

    /**
     * Money arrived for an order that is not waiting for it.
     *
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($order_id, array $session)
    {
        $status = self::status($order_id);
        if ($status === self::COMPLETED) {
            // Completed another way, as an admin may have done.
            self::note($order_id, sprintf(
                /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                __('A payment arrived on Orboni session %1$s (%2$s received) for this order, which was completed another way before this one was recorded. Check whether the buyer also paid another way before sending anything back.', 'orboni-for-event-tickets'),
                (string) $session['id'],
                self::money($session, 'amount_received')
            ));

            return;
        }

        self::note($order_id, sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the order's status, e.g. "Cancelled" */
            __('A payment arrived on Orboni session %1$s (%2$s received) for this order, whose status is %3$s. It was left as it is: send the money back from your wallet, or sell the buyer the tickets another way.', 'orboni-for-event-tickets'),
            (string) $session['id'],
            self::money($session, 'amount_received'),
            self::status_label($status)
        ));
        Orboni_ET_Log::error(sprintf('Order %d: paid on session %s while %s.', $order_id, $session['id'], $status));
    }

    /**
     * The note for a session that has not paid the order.
     *
     * @param  array<string, mixed>  $session
     */
    private static function note_unpaid($order_id, array $session)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        switch ($payment) {
            case 'processing':
                self::note($order_id, __('A payment is on the chain and waiting for confirmations. The order is marked Completed by itself once it is final.', 'orboni-for-event-tickets'));

                return;

            case 'partially_paid':
                self::note($order_id, $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the buyer (send it back, or ask for the difference and complete the order by hand); Orboni will not complete this payment.', 'orboni-for-event-tickets'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the buyer for the rest.', 'orboni-for-event-tickets'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::note($order_id, sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this order is marked Completed.', 'orboni-for-event-tickets'),
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;
        }

        if ($status === 'expired' && $payment === 'unpaid' && self::meta($order_id, self::META_SESSION) === (string) $session['id'] && self::status($order_id) !== self::PENDING) {
            self::note($order_id, __('The Orboni payment page expired with nothing paid. The order holds no tickets; a payment that still arrives on the page within a day completes it, if its tickets are still there.', 'orboni-for-event-tickets'));
        } elseif ($status === 'expired' && $payment === 'unpaid' && self::meta($order_id, self::META_SESSION) === (string) $session['id'] && ! self::took_stock($order_id)) {
            self::note($order_id, __('The Orboni payment page expired with nothing paid. The order stays Pending and holds no tickets ("Stock Handling" is Completed); a payment that still arrives on the page within a day completes it, if its tickets are still there.', 'orboni-for-event-tickets'));
        }
    }

    /**
     * Paid in full: the page that paid it saved first, then the order
     * marked Completed by Event Tickets.
     *
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when a step was not done
     */
    private static function complete($order_id, array $session)
    {
        $id = (string) $session['id'];
        if (! self::covers($order_id, $session)) {
            return true;
        }

        self::reach($order_id, self::PAYING, $id);
        self::note($order_id, self::paid_note($session));
        self::grant($order_id, $session);

        return false;
    }

    /**
     * Whether the page asked the order's whole total, in its currency. Said
     * once in a note when it does not.
     *
     * @param  array<string, mixed>  $session
     */
    private static function covers($order_id, array $session)
    {
        [$due, $currency] = self::due($order_id);
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        if ($asked_in === $currency && $asked >= $due) {
            return true;
        }

        if ((self::states($order_id)[(string) $session['id']] ?? '') !== self::state($session)) {
            self::note($order_id, sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the order's total, with its currency */
                __('Orboni completed a payment of %1$s, but this order totals %2$s. Check it before marking it paid another way.', 'orboni-for-event-tickets'),
                Orboni_ET_Settings::format_minor($asked, $asked_in),
                Orboni_ET_Settings::format_minor($due, $currency)
            ));
            Orboni_ET_Log::error(sprintf('Order %d: session %s paid %d %s, the order totals %d %s.', $order_id, (string) $session['id'], $asked, $asked_in, $due, $currency));
        }

        return false;
    }

    /**
     * What is left of a paid order: the order Completed by Event Tickets,
     * through Pending when it is not there (its tickets taken again, if they
     * are still there). With "Stock Handling" at Completed the stock is
     * checked before the order is moved to Pending, which it would keep. A
     * refusal for lack of stock records the payment and leaves the order.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($order_id, array $session)
    {
        $id = (string) $session['id'];

        if (self::status($order_id) !== self::COMPLETED) {
            self::set_meta($order_id, self::META_PAID, (string) wp_json_encode(self::payment_summary($session)));

            // The status that takes the stock is the one Event Tickets checks it at; an order not holding it is checked.
            $pending_takes = Orboni_ET_Settings::stock_status() === self::PENDING;
            $status = self::status($order_id);
            if (in_array($status, [self::CREATED, self::NOT_COMPLETED, 'action-req', 'approved'], true)) {
                if (! $pending_takes && self::sold_out($order_id)) {
                    self::refuse($order_id, $session);

                    return;
                }
                if (! self::transition($order_id, Pending::SLUG) && self::status($order_id) !== self::PENDING) {
                    if ($pending_takes && self::sold_out($order_id)) {
                        self::refuse($order_id, $session);

                        return;
                    }
                    throw new RuntimeException('Event Tickets did not mark the order Pending.');
                }
            }

            self::set_meta($order_id, self::META_ACTIONS, 'began '.time());
            if (strpos(self::meta($order_id, self::META_ACTIONS), 'began ') !== 0) {
                throw new RuntimeException('The mark that Event Tickets\' actions began was not saved.');
            }
            if (! self::transition($order_id, 'completed') && self::status($order_id) !== self::COMPLETED) {
                // Nothing ran: Event Tickets refused before it changed anything.
                self::set_meta($order_id, self::META_ACTIONS, '');
                if (! $pending_takes && self::sold_out($order_id)) {
                    self::refuse($order_id, $session);

                    return;
                }
                throw new RuntimeException('Event Tickets did not mark the order Completed.');
            }
            self::set_meta($order_id, self::META_ACTIONS, 'ended');
        }

        if (self::status($order_id) !== self::COMPLETED) {
            throw new RuntimeException('Event Tickets did not mark the order Completed.');
        }
        self::check_actions($order_id);

        self::settle($order_id, self::PAID, $session);
        Orboni_ET_Log::info(sprintf('Order %d: paid by session %s.', $order_id, $id));
    }

    /**
     * An order Completed whose Completed actions began in an earlier request
     * that stopped before they returned. From Event Tickets 5.31.1 that
     * cannot leave half of them done, and all its markers are there. Before
     * it, the email queue's own transaction commits Event Tickets' half way,
     * so an error or an exit in a later hook leaves the order Completed with
     * an email unqueued or, with "Stock Handling" at Completed, its stock
     * not taken. Event Tickets marks each action once it ran: the ones
     * missing are named in a note, and nothing is run twice. Its own lock on
     * the order, left taken by such a request, is given back (this request
     * holds the plugin's own lock on the order, so no other is inside).
     */
    private static function check_actions($order_id)
    {
        $began = self::meta($order_id, self::META_ACTIONS);
        if (strpos($began, 'began ') !== 0) {
            return;
        }
        $order = self::order($order_id);
        $flags = $order instanceof WP_Post ? (array) tribe(Completed::class)->get_flags($order) : [];
        $names = [
            'generate_attendees' => __('the attendees', 'orboni-for-event-tickets'),
            'decrease_stock' => __('the tickets\' stock', 'orboni-for-event-tickets'),
            'send_email' => __('the tickets\' email', 'orboni-for-event-tickets'),
            'send_email_completed_order' => __('your "Completed order" email', 'orboni-for-event-tickets'),
            'send_email_purchase_receipt' => __('the buyer\'s receipt', 'orboni-for-event-tickets'),
        ];
        $missing = [];
        foreach ($names as $flag => $name) {
            if (in_array($flag, $flags, true) && get_post_meta($order_id, Order::get_flag_action_marker_meta_key($flag, tribe(Completed::class)), false) === []) {
                $missing[] = $name;
            }
        }
        self::set_meta($order_id, self::META_ACTIONS, 'ended');
        $orders = tribe(Order::class);
        if (method_exists($orders, 'is_order_locked') && $orders->is_order_locked($order_id)) {
            $orders->unlock_order($order_id);
        }
        if ($missing === []) {
            return;
        }
        self::note($order_id, sprintf(
            /* translators: %s: what did not run, comma-separated, e.g. "the buyer's receipt, the tickets' stock" */
            __('Event Tickets completed this order, but another plugin stopped the request part way through its Completed actions, and these did not run: %s. Nothing is run twice: send what is missing from the order\'s attendee list, and correct the ticket\'s stock by hand if it is named.', 'orboni-for-event-tickets'),
            implode(', ', $missing)
        ));
        Orboni_ET_Log::error(sprintf('Order %d: its Completed actions stopped part way; missing: %s.', $order_id, implode(', ', $missing)));
    }

    /**
     * Paid, but Event Tickets refused the order: its tickets sold out while
     * the payment was on its way (or after its page ran out and gave them
     * back). The payment is recorded on the order, which is left as it is,
     * as Event Tickets leaves a Stripe order that lost its tickets.
     *
     * @param  array<string, mixed>  $session
     */
    private static function refuse($order_id, array $session)
    {
        self::note($order_id, __('This order was paid, but its tickets sold out before the payment completed, so Event Tickets did not confirm it, and no tickets were sent; the buyer is told to ask you for a refund. Send the money back from your wallet, then mark the order Refunded in its Actions box: it holds no tickets, so none are given back to the event. If you make room for the buyer instead, sell them the tickets another way.', 'orboni-for-event-tickets'));
        $summary = self::payment_summary($session);
        self::alert($order_id, 'refused', sprintf(
            /* translators: 1: order number, 2: the amount received, with its currency */
            __('Order #%1$d was paid with crypto (%2$s received), but its tickets sold out before the payment completed, so Event Tickets did not confirm it and sent no tickets. The buyer is told to ask you for a refund. Send the money back from your wallet, then mark the order Refunded.', 'orboni-for-event-tickets'),
            $order_id,
            (string) ($summary['received'] ?? '')
        ));
        Orboni_ET_Log::error(sprintf('Order %d: paid by session %s, but Event Tickets refused it for lack of stock.', $order_id, (string) $session['id']));
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Event Tickets' own log, where its Stripe writes the same refusal.
        do_action('tribe_log', 'error', __METHOD__, [
            'message' => 'The buyer paid with crypto, but the order refused the paid status for lack of stock.',
            'order_id' => (int) $order_id,
            'session' => (string) $session['id'],
        ]);
        self::settle($order_id, self::REFUSED, $session);
    }

    /**
     * What is left of taking a completed order back: Reversed, as Event
     * Tickets' PayPal marks a reversed payment.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when it is still not done
     */
    private static function take_back($order_id, array $session)
    {
        if (self::status($order_id) === self::COMPLETED) {
            self::transition($order_id, 'reversed');
        } elseif (self::status($order_id) === self::PENDING && self::took_stock($order_id)) {
            // Taken back before Event Tickets completed it: the tickets it holds are given back.
            self::transition($order_id, Not_Completed::SLUG);
        }
        if (self::status($order_id) === self::COMPLETED) {
            throw new RuntimeException('Event Tickets did not mark the reversed order Reversed.');
        }

        self::settle($order_id, self::REVERSED_STEP, $session);
    }

    /** @throws RuntimeException when it was not saved */
    private static function reach($order_id, $step, $session_id)
    {
        $value = $step.' '.$session_id;
        self::set_meta($order_id, self::META_STEP, $value);
        if (self::meta($order_id, self::META_STEP) !== $value) {
            throw new RuntimeException('The order\'s step was not saved.');
        }
    }

    /**
     * Paid, refused or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     */
    private static function settle($order_id, $step, array $session)
    {
        self::reach($order_id, $step, (string) $session['id']);
        self::set_state($order_id, $session);
        self::schedule_at((int) $order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * An order a page paid: the rest of a step that failed, its money gone
     * or back, and money on another page.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $step  how far the order got
     * @param  string  $paid_by  the page that paid it
     *
     * @throws RuntimeException when a step was not done
     */
    private static function follow($order_id, array $session, $event, $step, $paid_by)
    {
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($order_id)[$id] ?? '') !== $state;
        $status = self::status($order_id);

        if ($paid_by === $id) {
            $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');

            if ($step === self::REFUSED) {
                // Never confirmed: money that left, or more of it, is only said.
                if ($left && $new) {
                    self::note($order_id, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order was never confirmed: check it before sending anything back.', 'orboni-for-event-tickets'),
                        self::money($session, 'amount_received')
                    ));
                    self::set_state($order_id, $session);
                }
            } elseif (! in_array($status, ['pending', self::COMPLETED, 'reversed', self::CREATED, self::NOT_COMPLETED], true)) {
                // Refunded, cancelled or failed by an admin meanwhile: left so. Money that came
                // back, or left, is said, before anyone sends back what never came.
                if ($paid_here && $new && in_array($step, [self::REVERSING, self::REVERSED_STEP], true)) {
                    self::left_alone($order_id, $session);
                    self::set_state($order_id, $session);
                } elseif ($left && $new) {
                    self::note($order_id, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order was left as it is.', 'orboni-for-event-tickets'),
                        self::money($session, 'amount_received')
                    ));
                    self::set_state($order_id, $session);
                    Orboni_ET_Log::error(sprintf('Order %d: reversed on session %s, left as it is.', $order_id, $id));
                }
            } elseif ($paid_here && $step === self::PAYING) {
                // A step left to do.
                if (self::covers($order_id, $session)) {
                    self::grant($order_id, $session);
                } else {
                    self::set_state($order_id, $session);
                }
            } elseif ($paid_here && in_array($step, [self::REVERSING, self::REVERSED_STEP], true) && $new && $status !== 'reversed' && self::covers($order_id, $session)) {
                // Taken back before Event Tickets completed it, and paid in full again: completed now.
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni session id */
                    __('Orboni shows session %s paid in full again: the order is completed now.', 'orboni-for-event-tickets'),
                    $id
                ));
                self::reach($order_id, self::PAYING, $id);
                self::grant($order_id, $session);
            } elseif ($paid_here && in_array($step, [self::REVERSING, self::REVERSED_STEP], true) && $new) {
                // Event Tickets lets no order out of Reversed.
                self::note($order_id, sprintf(
                    /* translators: %s: Orboni session id */
                    __('Orboni shows session %s paid in full again, after its money had left the chain. Event Tickets lets no order out of Reversed: if the payment is final now, sell the buyer the tickets another way.', 'orboni-for-event-tickets'),
                    $id
                ));
                self::set_state($order_id, $session);
            } elseif (! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID], true)))) {
                if ($step !== self::REVERSING) {
                    self::note($order_id, sprintf(
                        /* translators: %s: the amount still counted as received, with its currency */
                        __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order is marked Reversed, so its tickets no longer check in; the emails sent when it was completed are not undone.', 'orboni-for-event-tickets'),
                        self::money($session, 'amount_received')
                    ));
                    Orboni_ET_Log::error(sprintf('Order %d: reversed on session %s.', $order_id, $id));
                    self::reach($order_id, self::REVERSING, $id);
                }
                self::take_back($order_id, $session);
            }

            if ($event === self::EXTRA) {
                self::note($order_id, sprintf(
                    /* translators: %s: the amount received in all, with its currency */
                    __('More money arrived after this order was paid: %s received in all. Orboni does not complete a payment twice; send the difference back from your wallet if the buyer asks.', 'orboni-for-event-tickets'),
                    self::money($session, 'amount_received')
                ));
            }

            return;
        }

        if ($paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && $status !== 'reversed' && self::waiting_status($status)) {
                // Its first payment left the chain before Event Tickets completed it: this one pays it now.
                if (self::complete($order_id, $session)) {
                    self::set_state($order_id, $session);
                }

                return;
            }

            // Another of the order's sessions paid too.
            self::note($order_id, $step === self::REVERSED_STEP
                ? sprintf(
                    /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                    __('Another payment page of this order (%1$s) was paid after its first payment left the chain: %2$s. Event Tickets lets no order out of Reversed: sell the buyer the tickets another way, or send the money back.', 'orboni-for-event-tickets'),
                    $id,
                    self::money($session, 'amount_received')
                )
                : sprintf(
                    /* translators: 1: Orboni session id, 2: the amount received, with its currency */
                    __('This order was already paid, and another payment page (%1$s) was paid as well: %2$s. Send it back to the buyer from your wallet.', 'orboni-for-event-tickets'),
                    $id,
                    self::money($session, 'amount_received')
                ));
            self::set_state($order_id, $session);
            Orboni_ET_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order_id, $id));
        }
    }

    /**
     * What the order keeps of what was paid: the coin, its amount and
     * network, and whether it came late.
     *
     * @param  array<string, mixed>  $session
     * @return array<string, mixed>
     */
    private static function payment_summary(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];

        return array_filter([
            'orboni_session' => (string) $session['id'],
            'coin' => isset($payment['coin']) ? (string) $payment['coin'] : null,
            'amount' => isset($payment['amount']) ? (string) $payment['amount'] : null,
            'network' => isset($payment['chain']) ? self::chain($payment) : null,
            'received' => self::money($session, 'amount_received'),
            'paid_late' => ! empty($session['paid_late']) ? true : null,
            'test' => empty($session['livemode']) ? true : null,
        ], static function ($value) {
            return $value !== null && $value !== '';
        });
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-event-tickets') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-event-tickets') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-event-tickets'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::chain($payment),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-event-tickets'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /** "TRON", "BNB Chain". @param  array<string, mixed>  $payment */
    private static function chain(array $payment)
    {
        $chain = (string) ($payment['chain'] ?? '');

        return self::CHAIN_NAMES[$chain] ?? ucfirst($chain);
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_ET_Settings::decimals($currency), '.', '').' '.$currency;
    }
}
