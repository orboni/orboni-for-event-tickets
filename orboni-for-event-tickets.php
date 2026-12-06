<?php

/**
 * Plugin Name:       Orboni for Event Tickets
 * Plugin URI:        https://orboni.com/docs/event-tickets
 * Description:       Sell tickets in crypto — USDT, USDC, BTC, ETH and more — through Event Tickets' Tickets Commerce, paid straight to your own wallets. A payment gateway at its checkout, beside Stripe and PayPal; Orboni never holds your money.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Requires Plugins:  event-tickets
 * Author:            Orboni
 * Author URI:        https://orboni.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       orboni-for-event-tickets
 */
defined('ABSPATH') || exit;

define('ORBONI_ET_VERSION', '1.0.0');
define('ORBONI_ET_FILE', __FILE__);
define('ORBONI_ET_DIR', plugin_dir_path(__FILE__));
define('ORBONI_ET_URL', plugin_dir_url(__FILE__));

/**
 * The Event Tickets this is written against: 5.24.0 gave Tickets Commerce's
 * gateway contracts the shape the gateway, its merchant and its settings
 * extend, and 5.26.7 is the first that checks the tickets' stock when an
 * order changes status, so an order paid after its tickets sold out is
 * refused instead of selling more than there are.
 */
define('ORBONI_ET_MIN_EVENT_TICKETS', '5.26.7');

/** The plugin's classes, loaded when first named. Four extend Event Tickets' own, so they are named only once it is there. */
spl_autoload_register(static function ($class) {
    if (strpos($class, 'Orboni_ET_') !== 0) {
        return;
    }
    $file = ORBONI_ET_DIR.'includes/class-'.str_replace('_', '-', strtolower($class)).'.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

// Event Tickets is loaded by now; Tickets Commerce asks for its gateways later.
add_action('plugins_loaded', 'orboni_et_init', 20);

/** Hooks in once Event Tickets 5.26.7 or later is there, with Tickets Commerce. */
function orboni_et_init()
{
    if (! class_exists('Tribe__Tickets__Main') || ! defined('Tribe__Tickets__Main::VERSION') || version_compare(Tribe__Tickets__Main::VERSION, ORBONI_ET_MIN_EVENT_TICKETS, '<')
        || ! class_exists('TEC\Tickets\Commerce\Gateways\Contracts\Abstract_Gateway') || ! class_exists('TEC\Tickets\Commerce\Stock_Validator') || ! function_exists('tribe')) {
        add_action('admin_notices', 'orboni_et_missing_notice');

        return;
    }

    Orboni_ET_Plugin::register();
}

/** Whether the Plugins screen is open, to whoever can activate plugins: the only place this plugin's notices show. */
function orboni_et_on_plugins_screen()
{
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;

    return $screen && $screen->id === 'plugins' && current_user_can('activate_plugins');
}

/** Shown on the Plugins screen only, while Event Tickets is missing or older than it needs. */
function orboni_et_missing_notice()
{
    if (! orboni_et_on_plugins_screen()) {
        return;
    }

    echo '<div class="notice notice-warning"><p>'.esc_html(sprintf(
        /* translators: %s: the least Event Tickets version, e.g. 5.26.7 */
        __('Orboni for Event Tickets needs Event Tickets %s or later, active.', 'orboni-for-event-tickets'),
        ORBONI_ET_MIN_EVENT_TICKETS
    )).'</p></div>';
}

add_filter('plugin_action_links_'.plugin_basename(__FILE__), static function ($links) {
    $url = admin_url('admin.php?page=tec-tickets-settings&tab=orboni');
    array_unshift($links, '<a href="'.esc_url($url).'">'.esc_html__('Settings', 'orboni-for-event-tickets').'</a>');

    return $links;
});
