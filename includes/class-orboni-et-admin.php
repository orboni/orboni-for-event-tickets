<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Order;

/**
 * Crypto in Event Tickets' admin:
 *
 * - its tab, Tickets → Settings → Payments → Crypto (Orboni)
 *   ({@see Orboni_ET_Gateway_Settings}): the secret key and the webhook
 *   signing secret are drawn as password fields holding a mask, never the
 *   value; the mask posted back keeps the saved one, an emptied field
 *   removes it, and one of the wrong shape is refused with Event Tickets'
 *   own error ("The above setting was not saved"), the saved one kept;
 * - a "Crypto payment (Orboni)" box on a crypto order's own screen
 *   (Tickets → Orders → the order): its notes, its payment pages, what was
 *   paid. Tickets Commerce keeps no notes of its own on an order.
 */
class Orboni_ET_Admin
{
    /** @var list<string> the two secret fields */
    private const SECRETS = [Orboni_ET_Settings::SECRET_KEY_OPTION, Orboni_ET_Settings::WEBHOOK_SECRET_OPTION];

    public static function register()
    {
        add_filter('tribe_settings_get_option_value_pre_display', [self::class, 'mask'], 10, 2);
        add_filter('tribe_settings_validate_field_value', [self::class, 'unmask'], 10, 2);
        add_filter('tribe_settings_display_errors', [self::class, 'errors']);
        foreach (self::SECRETS as $id) {
            add_filter('tribe_field_output_text_'.$id, [self::class, 'password_field']);
        }
        add_action('add_meta_boxes', [self::class, 'meta_box'], 20, 2);
    }

    /**
     * What a secret field shows: the mask while one is saved, nothing
     * otherwise; never the saved value, nor one just posted.
     *
     * @param  mixed  $value
     * @param  string  $id
     * @return mixed
     */
    public static function mask($value, $id = '')
    {
        if (! in_array((string) $id, self::SECRETS, true)) {
            return $value;
        }
        $saved = (string) $id === Orboni_ET_Settings::SECRET_KEY_OPTION ? Orboni_ET_Settings::saved_secret_key() : Orboni_ET_Settings::saved_webhook_secret();

        return $saved !== '' ? Orboni_ET_Settings::MASK : '';
    }

    /**
     * What is checked and saved for a secret field: the saved one when the
     * mask comes back, the posted one trimmed otherwise.
     *
     * @param  mixed  $value
     * @param  string  $id
     * @return mixed
     */
    public static function unmask($value, $id = '')
    {
        if (! in_array((string) $id, self::SECRETS, true)) {
            return $value;
        }
        $value = is_scalar($value) ? trim(sanitize_text_field((string) $value), " \t\n\r\0\x0B") : '';
        if ($value === Orboni_ET_Settings::MASK) {
            return (string) $id === Orboni_ET_Settings::SECRET_KEY_OPTION ? Orboni_ET_Settings::saved_secret_key() : Orboni_ET_Settings::saved_webhook_secret();
        }

        return $value;
    }

    /** A key of the right shape, or nothing (the field emptied). @param  mixed  $value */
    public static function valid_secret_key($value)
    {
        return is_string($value) && ($value === '' || preg_match(Orboni_ET_Settings::SECRET_KEY, $value) === 1);
    }

    /** @param  mixed  $value */
    public static function valid_webhook_secret($value)
    {
        return is_string($value) && ($value === '' || preg_match(Orboni_ET_Settings::WEBHOOK_SECRET, $value) === 1);
    }

    /**
     * Event Tickets' list of what was not saved, with the reason for a
     * secret field in place of its general "Invalid or incomplete field".
     *
     * @param  mixed  $errors
     * @return array<mixed>
     */
    public static function errors($errors)
    {
        $errors = is_array($errors) ? $errors : [];
        if (isset($errors[Orboni_ET_Settings::SECRET_KEY_OPTION])) {
            $errors[Orboni_ET_Settings::SECRET_KEY_OPTION] = esc_html__('The secret key was not saved: it starts with sk_live_ or sk_test_ (a publishable key, pk_…, will not work).', 'orboni-for-event-tickets');
        }
        if (isset($errors[Orboni_ET_Settings::WEBHOOK_SECRET_OPTION])) {
            $errors[Orboni_ET_Settings::WEBHOOK_SECRET_OPTION] = esc_html__('The webhook signing secret was not saved: it starts with whsec_.', 'orboni-for-event-tickets');
        }

        return $errors;
    }

    /** A secret field as a password input. @param  mixed  $field */
    public static function password_field($field)
    {
        return is_string($field) ? preg_replace('/type="text"/', 'type="password"', $field, 1) : $field;
    }

    /** What keeps crypto off the checkout, and test mode: lines at the top of the gateway's tab. */
    public static function status_html()
    {
        $lines = [];
        if (function_exists('tec_tickets_commerce_is_enabled') && ! tec_tickets_commerce_is_enabled()) {
            $lines[] = ['warning', __('Tickets Commerce is switched off (Tickets → Settings → Payments → Tickets Commerce): no gateway sells tickets until it is on.', 'orboni-for-event-tickets')];
        }
        $key = Orboni_ET_Settings::saved_secret_key();
        if ($key === '') {
            $lines[] = ['warning', __('Crypto is offered at checkout once its secret key is saved here.', 'orboni-for-event-tickets')];
        } elseif (Orboni_ET_Settings::secret_key() === '') {
            $lines[] = ['error', __('The secret key is not one: it starts with sk_live_ or sk_test_ (a publishable key, pk_…, will not work). Crypto is not offered at checkout until it is.', 'orboni-for-event-tickets')];
        } elseif (! Orboni_ET_Settings::enabled()) {
            $lines[] = ['warning', __('Switch on "Enable payment gateway" above to offer crypto at checkout.', 'orboni-for-event-tickets')];
        }
        $webhook = Orboni_ET_Settings::saved_webhook_secret();
        if ($webhook !== '' && Orboni_ET_Settings::webhook_secret() === '') {
            $lines[] = ['error', __('The webhook signing secret starts with whsec_: until it does, webhooks are refused, and orders are completed only when the buyer comes back or at the next scheduled check, which can be hours later.', 'orboni-for-event-tickets')];
        }
        $currency = Orboni_ET_Settings::currency();
        if ($currency !== '' && ! Orboni_ET_Settings::supports_currency($currency)) {
            $lines[] = ['warning', sprintf(
                /* translators: 1: Tickets Commerce's currency code, e.g. NGN, 2: the codes Orboni takes, comma-separated */
                __('Orboni does not take prices in %1$s, the currency of Tickets Commerce: crypto is not offered at checkout while it is. It takes %2$s.', 'orboni-for-event-tickets'),
                $currency,
                implode(', ', array_keys(Orboni_ET_Settings::CURRENCIES))
            )];
        }
        if (Orboni_ET_Settings::is_test_key()) {
            $lines[] = ['info', __('Crypto is in test mode: a test key makes test payments only. Open the payment page while signed in to your Orboni dashboard to simulate one.', 'orboni-for-event-tickets')];
        } elseif (Orboni_ET_Settings::is_ready() && function_exists('tec_tickets_commerce_is_sandbox_mode') && tec_tickets_commerce_is_sandbox_mode()) {
            $lines[] = ['warning', __('Tickets Commerce\'s test mode is on, but the secret key is a live key: crypto payments are real. Save a test key (sk_test_…) to test.', 'orboni-for-event-tickets')];
        }
        $lines[] = ['info', Orboni_ET_Settings::stock_status() === 'completed'
            ? __('Stock Handling (Tickets Commerce\'s setting) is Completed: tickets are taken only once a crypto payment is complete. A buyer who pays for tickets that sold out meanwhile is told to ask you for a refund, and the order says so.', 'orboni-for-event-tickets')
            : __('Stock Handling (Tickets Commerce\'s setting) is Pending: a buyer\'s tickets are held while they are on the payment page, and given back when it runs out unpaid. A payment that arrives later takes them again if they are still there; if they sold out meanwhile, the buyer is told to ask you for a refund, and the order says so.', 'orboni-for-event-tickets')];

        $html = '';
        foreach ($lines as [$type, $text]) {
            $html .= '<p class="orboni-et-status orboni-et-status-'.esc_attr($type).'"><strong>'.esc_html($text).'</strong></p>';
        }

        return $html;
    }

    /**
     * The "Crypto payment (Orboni)" box on a crypto order's screen.
     *
     * @param  string  $post_type
     * @param  mixed  $post
     */
    public static function meta_box($post_type, $post = null)
    {
        if (! class_exists(Order::class) || $post_type !== Order::POSTTYPE || ! $post instanceof WP_Post || ! Orboni_ET_Orders::ours($post->ID)) {
            return;
        }

        add_meta_box('orboni-et-payment', __('Crypto payment (Orboni)', 'orboni-for-event-tickets'), [self::class, 'render_box'], $post_type, 'normal', 'default');
    }

    /** @param  WP_Post  $post */
    public static function render_box($post)
    {
        $order_id = (int) $post->ID;
        $summary = json_decode(Orboni_ET_Orders::meta($order_id, Orboni_ET_Orders::META_PAID), true);
        echo '<div class="orboni-et-box">';
        if (is_array($summary) && $summary !== []) {
            echo '<p><strong>'.esc_html__('Paid:', 'orboni-for-event-tickets').'</strong> '.esc_html(implode(', ', array_map(static function ($key, $value) {
                return $key.': '.(is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value);
            }, array_keys($summary), $summary))).'</p>';
        }
        $sessions = Orboni_ET_Orders::sessions($order_id);
        if ($sessions !== []) {
            echo '<p><strong>'.esc_html__('Payment pages:', 'orboni-for-event-tickets').'</strong> <code>'.esc_html(implode(', ', $sessions)).'</code> — <a href="'.esc_url(Orboni_ET_Order_Controller::dashboard()).'" target="_blank" rel="noopener noreferrer">'.esc_html__('View in Orboni', 'orboni-for-event-tickets').'</a></p>';
        }
        $notes = Orboni_ET_Orders::notes($order_id);
        if ($notes === []) {
            echo '<p>'.esc_html__('No crypto payment page was made for this order.', 'orboni-for-event-tickets').'</p>';
        } else {
            echo '<ol class="orboni-et-notes">';
            foreach (array_reverse($notes) as $note) {
                echo '<li><span class="orboni-et-note-time">'.esc_html(wp_date((string) get_option('date_format').' '.(string) get_option('time_format'), (int) $note['time'])).'</span> — <span class="orboni-et-note">'.esc_html((string) $note['text']).'</span></li>';
            }
            echo '</ol>';
        }
        echo '</div>';
    }
}
