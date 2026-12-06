<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Gateways\Contracts\Abstract_Settings;

/**
 * The fields of the gateway's tab, Tickets → Settings → Payments → Crypto
 * (Orboni), below Event Tickets' own "Enable payment gateway" toggle: what
 * keeps crypto off the checkout and test mode, the secret key, the webhook
 * signing secret with the webhook address, and the debug log. Event
 * Tickets' settings screen draws, checks (its nonce) and saves them into
 * its options; {@see Orboni_ET_Admin} keeps the key and the secret from
 * ever going back to the browser and refuses ones of the wrong shape.
 */
class Orboni_ET_Gateway_Settings extends Abstract_Settings
{
    public static $option_sandbox = 'tickets-commerce-orboni-sandbox';

    /** @return array<string, array<string, mixed>> */
    public function get_settings()
    {
        return [
            'tickets-commerce-orboni-section-start' => [
                'type' => 'html',
                'html' => '<div class="tec-settings-form__content-section">',
            ],
            'tickets-commerce-orboni-heading' => [
                'type' => 'html',
                'html' => '<h3 class="tec-settings-form__section-header tec-settings-form__section-header--sub">'.esc_html__('Crypto (Orboni)', 'orboni-for-event-tickets').'</h3>',
            ],
            'tickets-commerce-orboni-description' => [
                'type' => 'html',
                'html' => $this->get_connection_settings_html(),
            ],
            Orboni_ET_Settings::SECRET_KEY_OPTION => [
                'type' => 'text',
                'label' => esc_html__('Secret Key', 'orboni-for-event-tickets'),
                'tooltip' => esc_html__('In the Orboni dashboard, Developers → API keys. A test key (sk_test_…) makes test payments only.', 'orboni-for-event-tickets'),
                'size' => 'large',
                'default' => '',
                'placeholder' => 'sk_live_… / sk_test_…',
                'attributes' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
                'can_be_empty' => true,
                'validation_callback' => [Orboni_ET_Admin::class, 'valid_secret_key'],
            ],
            Orboni_ET_Settings::WEBHOOK_SECRET_OPTION => [
                'type' => 'text',
                'label' => esc_html__('Webhook Signing Secret', 'orboni-for-event-tickets'),
                'tooltip' => esc_html__('In the Orboni dashboard, Developers → Webhooks: add an endpoint at this address, then paste its signing secret here:', 'orboni-for-event-tickets')
                    .' <code class="orboni-et-webhook-url">'.esc_html(Orboni_ET_Webhook::url()).'</code><br>'
                    .esc_html__('Orders are completed without it too, when the buyer comes back from the payment page or at the next scheduled check, which can be hours later; with it, at once.', 'orboni-for-event-tickets'),
                'size' => 'large',
                'default' => '',
                'placeholder' => 'whsec_…',
                'attributes' => ['autocomplete' => 'off', 'spellcheck' => 'false'],
                'can_be_empty' => true,
                'validation_callback' => [Orboni_ET_Admin::class, 'valid_webhook_secret'],
            ],
            Orboni_ET_Settings::DEBUG_OPTION => [
                'type' => 'checkbox_bool',
                'label' => esc_html__('Debug Log', 'orboni-for-event-tickets'),
                'tooltip' => esc_html__('Write requests and webhooks to the site\'s PHP error log. Errors are written either way; keys never.', 'orboni-for-event-tickets'),
                'default' => false,
                'validation_type' => 'boolean',
            ],
            'tickets-commerce-orboni-section-end' => [
                'type' => 'html',
                'html' => '</div>',
            ],
        ];
    }

    /** What the gateway does, and the lines that keep crypto off the checkout. */
    public function get_connection_settings_html()
    {
        return '<div class="tec-tickets__admin-settings-tickets-commerce-description orboni-et-settings">'
            .'<p>'.esc_html__('Buyers choose USDT, USDC, BTC, ETH or another coin on Orboni\'s payment page and pay straight to the wallets set in your Orboni dashboard. Crypto is offered at Tickets Commerce\'s checkout beside your other payment gateways.', 'orboni-for-event-tickets').'</p>'
            .Orboni_ET_Admin::status_html()
            .'</div>';
    }
}
