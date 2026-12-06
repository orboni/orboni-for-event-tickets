<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Cart;
use TEC\Tickets\Commerce\Gateways\Contracts\Abstract_Gateway;

/**
 * Crypto in Tickets Commerce: a gateway beside Stripe, PayPal and Square,
 * registered through `tec_tickets_commerce_gateways` as Event Tickets'
 * own are. Its settings are a tab of Tickets → Settings → Payments, its
 * "Enable payment gateway" toggle Event Tickets' own; at checkout it draws
 * a "Pay with crypto" button that sends the buyer to Orboni's payment page
 * ({@see Orboni_ET_Endpoint}).
 */
class Orboni_ET_Gateway extends Abstract_Gateway
{
    protected static string $key = Orboni_ET_Settings::ID;

    protected static string $settings = Orboni_ET_Gateway_Settings::class;

    protected static string $merchant = Orboni_ET_Merchant::class;

    protected static array $supported_currencies = Orboni_ET_Settings::CURRENCY_CODES;

    protected string $order_controller_class = Orboni_ET_Order_Controller::class;

    public static function get_label()
    {
        return __('Crypto (Orboni)', 'orboni-for-event-tickets');
    }

    /** Notices are kept to the gateway's own tab (and the Plugins screen): none in Event Tickets' notice area. */
    public function get_admin_notices()
    {
        return [];
    }

    public function get_logo_url(): string
    {
        return ORBONI_ET_URL.'assets/images/orboni.svg';
    }

    public function get_subtitle(): string
    {
        return __('USDT, USDC, BTC, ETH and more, paid straight to your own wallets.', 'orboni-for-event-tickets');
    }

    /** Nothing to connect: a key is saved on the tab, so its toggle is never greyed out. */
    public static function is_connected()
    {
        return true;
    }

    /**
     * In the admin, always (the tab); at a checkout, only for a cart that
     * costs something: Tickets Commerce's own Free gateway takes the rest.
     */
    public static function should_show()
    {
        if (is_admin()) {
            return true;
        }

        return self::cart_total() > 0;
    }

    /**
     * Offered at checkout: a well-formed key saved, Tickets Commerce's
     * currency one Orboni takes, and in dollars at least $1.
     */
    public static function is_active()
    {
        if (! static::should_show() || ! Orboni_ET_Settings::is_ready()) {
            return false;
        }
        $currency = Orboni_ET_Settings::currency();
        if (! Orboni_ET_Settings::supports_currency($currency)) {
            return false;
        }
        if (! is_admin() && $currency === 'USD' && Orboni_ET_Settings::minor(self::cart_total(), 'USD') < Orboni_ET_Settings::MIN_CENTS) {
            return false;
        }

        return true;
    }

    /** Beside the other gateways, never instead of them. */
    public function renders_solo(): bool
    {
        return false;
    }

    /** The cart's total as Tickets Commerce adds it up (coupons and fees included), 0 without one. */
    public static function cart_total()
    {
        if (! class_exists(Cart::class)) {
            return 0.0;
        }

        return (float) tribe(Cart::class)->get_cart_total();
    }

    /**
     * The checkout's crypto section: a line and the button. Event Tickets'
     * checkout template prints nothing it is given back, so it is printed
     * here, inside the gateway container its own script shows and hides.
     */
    public function render_checkout_template(Tribe__Template $template): string
    {
        wp_enqueue_script('orboni-et-checkout');
        // Event Tickets' notice script, which its own gateways load for their messages, shows the button's too;
        // its toggler, which they load as well, shows the first gateway and the others under "Additional payment options".
        foreach (['tribe-tickets-commerce-notice-js', 'tribe-tickets-commerce-base-gateway-checkout-toggler'] as $handle) {
            if (wp_script_is($handle, 'registered')) {
                wp_enqueue_script($handle);
            }
        }

        $html = '<div class="tribe-tickets__commerce-checkout-gateway tribe-tickets__commerce-checkout-orboni">'
            .'<p class="tribe-common-b2 orboni-et-checkout-note">'.esc_html__('Pay with USDT, USDC, BTC, ETH or another coin on the next page, straight from your wallet or exchange.', 'orboni-for-event-tickets').'</p>'
            .'<button type="button" id="orboni-et-checkout-button" class="tribe-common-c-btn tribe-tickets__commerce-checkout-form-submit-button">'
            .esc_html__('Pay with crypto', 'orboni-for-event-tickets')
            .'</button></div>';

        echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built above from escaped parts.

        return $html;
    }
}
