<?php

// Deleted from the Plugins screen: the gateway's settings go (the secret key
// and the signing secret with them) from Event Tickets' own options, and its
// "Enable payment gateway" toggle, with the checkout counts kept for its
// limits. Orders keep their notes, status and Orboni's session ids, which
// are the site's records.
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

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the counts' transients, whatever their names' hashes.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('_transient_orboni_et_limit_').'%', $wpdb->esc_like('_transient_timeout_orboni_et_limit_').'%'));
