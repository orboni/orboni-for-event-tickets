<?php

defined('ABSPATH') || exit;

use TEC\Tickets\Commerce\Gateways\Contracts\Abstract_Merchant;

/**
 * Tickets Commerce asks each gateway for a merchant: the account it sells
 * through. Orboni's is the secret key saved on the gateway's tab, read
 * from Event Tickets' options each time; nothing is connected, stored or
 * disconnected here, and the key is never handed out.
 */
class Orboni_ET_Merchant extends Abstract_Merchant
{
    protected string $disconnect_action = 'orboni-et-merchant-disconnect';

    public function get_account_key()
    {
        return 'tec_tickets_commerce_'.Orboni_ET_Settings::ID.'_account';
    }

    /** No browser ever gets a secret of this gateway. */
    public function get_client_secret(): ?string
    {
        return null;
    }

    /** @return array<string, mixed> */
    public function to_array()
    {
        return ['ready' => Orboni_ET_Settings::is_ready(), 'test' => Orboni_ET_Settings::is_test_key()];
    }

    /** The settings are saved by the tab's own fields. */
    public function from_array(array $data, $needs_save = true)
    {
        return true;
    }

    public function save()
    {
        return true;
    }

    public function needs_save()
    {
        return false;
    }

    public function is_connected()
    {
        return true;
    }

    public function is_active()
    {
        return Orboni_ET_Settings::is_ready();
    }

    public function is_ready_to_sell(): bool
    {
        return Orboni_ET_Settings::is_ready();
    }
}
