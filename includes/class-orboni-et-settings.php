<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Status\Status_Handler;
use TEC\Tickets\Commerce\Utils\Currency;

/**
 * The gateway's settings, kept as Event Tickets keeps its own: in its
 * options (`tribe_get_option()`), saved by its own screen (Tickets →
 * Settings → Payments → Crypto (Orboni)) with its nonce, through the fields
 * of {@see Orboni_ET_Gateway_Settings}. The gateway is switched on by the
 * same screen's "Enable payment gateway" toggle, Event Tickets' own.
 */
class Orboni_ET_Settings
{
    /** The gateway's key in Tickets Commerce: an order's `gateway`, the settings tab. */
    public const ID = 'orboni';

    public const SECRET_KEY_OPTION = 'tickets-commerce-orboni-secret-key';

    public const WEBHOOK_SECRET_OPTION = 'tickets-commerce-orboni-webhook-secret';

    public const DEBUG_OPTION = 'tickets-commerce-orboni-debug';

    /**
     * The currencies Orboni takes a price in, and the decimals of each one's
     * smallest unit (ISO 4217): Orboni turns a price into dollars at the
     * rate of the day, the ECB's or the market's.
     */
    public const CURRENCIES = [
        'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'CHF' => 2, 'PLN' => 2, 'CZK' => 2,
        'HUF' => 2, 'RON' => 2, 'DKK' => 2, 'SEK' => 2, 'NOK' => 2, 'ISK' => 0,
        'TRY' => 2, 'JPY' => 0, 'KRW' => 0, 'CNY' => 2, 'HKD' => 2, 'SGD' => 2,
        'INR' => 2, 'IDR' => 2, 'MYR' => 2, 'PHP' => 2, 'THB' => 2, 'ILS' => 2,
        'AUD' => 2, 'NZD' => 2, 'CAD' => 2, 'MXN' => 2, 'BRL' => 2, 'ZAR' => 2,
        'UAH' => 2, 'ARS' => 2, 'CLP' => 0, 'AED' => 2, 'SAR' => 2, 'TWD' => 2,
        'VND' => 0,
    ];

    /** The same codes, as the gateway's supported currencies. */
    public const CURRENCY_CODES = [
        'USD', 'EUR', 'GBP', 'CHF', 'PLN', 'CZK', 'HUF', 'RON', 'DKK', 'SEK', 'NOK', 'ISK',
        'TRY', 'JPY', 'KRW', 'CNY', 'HKD', 'SGD', 'INR', 'IDR', 'MYR', 'PHP', 'THB', 'ILS',
        'AUD', 'NZD', 'CAD', 'MXN', 'BRL', 'ZAR', 'UAH', 'ARS', 'CLP', 'AED', 'SAR', 'TWD',
        'VND',
    ];

    /** Orboni's least payment is worth $1: checked here for dollars, by Orboni in any other currency. */
    public const MIN_CENTS = 100;

    public const SECRET_KEY = '/^sk_(live|test)_[A-Za-z0-9]+$/';

    public const WEBHOOK_SECRET = '/^whsec_[A-Za-z0-9]+$/';

    /** What the settings screen shows in place of a saved key or secret: they never go back to the browser. */
    public const MASK = 'ORBONI_SAVED_KEY';

    /** A saved setting, as a string on one line. */
    private static function option($key)
    {
        $value = function_exists('tribe_get_option') ? tribe_get_option($key, '') : '';

        return is_scalar($value) ? trim((string) $value, " \t\n\r\0\x0B") : '';
    }

    /** The saved secret key, or '' while it is missing or not one. */
    public static function secret_key()
    {
        $key = self::saved_secret_key();

        return preg_match(self::SECRET_KEY, $key) === 1 ? $key : '';
    }

    /** What was saved as the secret key, valid or not. */
    public static function saved_secret_key()
    {
        return self::option(self::SECRET_KEY_OPTION);
    }

    public static function webhook_secret()
    {
        $secret = self::saved_webhook_secret();

        return preg_match(self::WEBHOOK_SECRET, $secret) === 1 ? $secret : '';
    }

    public static function saved_webhook_secret()
    {
        return self::option(self::WEBHOOK_SECRET_OPTION);
    }

    /** The "Debug Log" box. */
    public static function debug()
    {
        return tribe_is_truthy(self::option(self::DEBUG_OPTION));
    }

    public static function is_test_key()
    {
        return strpos(self::secret_key(), 'sk_test_') === 0;
    }

    /** A well-formed key is saved. */
    public static function is_ready()
    {
        return self::secret_key() !== '';
    }

    /**
     * "Enable payment gateway", Event Tickets' own toggle on the gateway's
     * tab, as saved (the gateway's `is_enabled()` also asks whether the
     * current cart costs anything).
     */
    public static function enabled()
    {
        return function_exists('tribe_get_option') && tribe_is_truthy(tribe_get_option('_tickets_commerce_gateway_enabled_'.self::ID));
    }

    public static function supports_currency($currency)
    {
        return isset(self::CURRENCIES[strtoupper((string) $currency)]);
    }

    public static function decimals($currency)
    {
        return self::CURRENCIES[strtoupper((string) $currency)] ?? 2;
    }

    /** Tickets Commerce's currency, the one setting every ticket is priced in. */
    public static function currency()
    {
        return class_exists(Currency::class) ? strtoupper((string) Currency::get_currency_code()) : '';
    }

    /**
     * A Tickets Commerce amount (a decimal, as its orders keep it: 12.5,
     * 1500) in the currency's smallest unit, as Orboni takes it: 1250 for
     * 12.50 EUR, 1500 for 1500 JPY.
     */
    public static function minor($amount, $currency)
    {
        return (int) round(((float) $amount) * (10 ** self::decimals($currency)));
    }

    /** "12.50 EUR" for 1250 euro cents, "1500 JPY" for 1500 yen. */
    public static function format_minor($amount, $currency)
    {
        $decimals = self::decimals($currency);

        return number_format(((int) $amount) / (10 ** $decimals), $decimals, '.', '').' '.strtoupper((string) $currency);
    }

    /**
     * This site among others on the same Orboni project: in the idempotency
     * key and the session's metadata, so two sites' order 42 never meet.
     * The home address as saved, not `home_url()`, which a language plugin
     * (WPML's language directories) or the request's scheme can change from
     * one request to the next.
     */
    public static function site_key()
    {
        return substr(hash('sha256', untrailingslashit((string) get_option('home'))), 0, 12);
    }

    /**
     * The status at which Tickets Commerce takes the tickets' stock and makes
     * the attendees, as its "Stock Handling" setting says: Pending (its
     * default) or Completed.
     */
    public static function stock_status()
    {
        if (! class_exists(Status_Handler::class)) {
            return 'pending';
        }
        $status = tribe(Status_Handler::class)->get_inventory_decrease_status();

        return is_object($status) ? (string) $status->get_slug() : 'pending';
    }

    /** Tickets → Settings → Payments → Crypto (Orboni). */
    public static function settings_url()
    {
        return admin_url('admin.php?page=tec-tickets-settings&tab='.self::ID);
    }
}
