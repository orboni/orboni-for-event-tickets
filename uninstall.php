<?php

// Deleted from the Plugins screen: the gateway's settings go (the secret key
// and the signing secret with them) from Event Tickets' own options, and its
// "Enable payment gateway" toggle, with the checkout counts kept for its
// limits; its read-backs and queued closes, the closes a webhook or the
// buyer's giving up kept on orders, and the locks an interrupted request
// left go too. Orders keep their notes, status and Orboni's session ids,
// which are the site's records. On a multisite network, only the site it is
// deleted from.
defined('WP_UNINSTALL_PLUGIN') || exit;

$orboni_et_options = get_option('tribe_events_calendar_options');
if (is_array($orboni_et_options)) {
    unset(
        $orboni_et_options['tickets-commerce-orboni-secret-key'],
        $orboni_et_options['tickets-commerce-orboni-webhook-secret'],
        $orboni_et_options['tickets-commerce-orboni-debug'],
        $orboni_et_options['_tickets_commerce_gateway_enabled_orboni']
    );
    update_option('tribe_events_calendar_options', $orboni_et_options);
}

wp_unschedule_hook('orboni_event_tickets_check_order');
wp_unschedule_hook('orboni_event_tickets_close_kept');

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the counts' transients, whatever their names' hashes.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('_transient_orboni_et_limit_').'%', $wpdb->esc_like('_transient_timeout_orboni_et_limit_').'%'));
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- the plugin's own rows, gone with it; the locks are kept outside the options' cache.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like('orboni_event_tickets_lock_').'%'));
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s)", '_orboni_close', '_orboni_cancel_spared'));
// phpcs:enable WordPress.DB.DirectDatabaseQuery
