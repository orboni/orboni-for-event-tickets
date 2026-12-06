/**
 * The checkout's "Pay with crypto" button: the buyer's details from Tickets
 * Commerce's purchaser form posted to the plugin's order route, as Event
 * Tickets' own gateways post to theirs; then Orboni's payment page, or the
 * reason shown in the checkout's own notice.
 */
(function ($) {
	'use strict';

	var config = window.orboniEventTickets || {};
	var busy = false;

	function checkoutOf(element) {
		return $(element).closest('.tribe-tickets__commerce-checkout');
	}

	function purchaser($checkout) {
		var commerce = window.tribe && window.tribe.tickets && window.tribe.tickets.commerce;
		var $form = $checkout.find('.tribe-tickets__commerce-checkout-purchaser-info-wrapper');
		if (commerce && typeof commerce.getPurchaserData === 'function') {
			return commerce.getPurchaserData($form);
		}
		if (!$form.length) {
			return {};
		}
		return {
			name: $form.find('.tribe-tickets__commerce-checkout-purchaser-info-form-field-name').val(),
			email: $form.find('.tribe-tickets__commerce-checkout-purchaser-info-form-field-email').val()
		};
	}

	function loader($checkout, show) {
		var tickets = window.tribe && window.tribe.tickets;
		if (tickets && tickets.loader) {
			tickets.loader[show ? 'show' : 'hide']($checkout);
		}
	}

	/** The message in the checkout's own notice box: by Event Tickets' notice script when it is loaded, otherwise written in directly. */
	function notice($checkout, message) {
		var commerce = window.tribe && window.tribe.tickets && window.tribe.tickets.commerce;
		var $item = $checkout.find('.tribe-tickets__commerce-checkout-notice').first();
		if (commerce && commerce.notice && $item.length) {
			commerce.notice.populate($item, message, '');
			commerce.notice.show($item);
			return;
		}
		if ($item.length) {
			$item.find('.tribe-tickets-notice__title').text(message);
			$item.find('.tribe-tickets__commerce-checkout-notice-content').text('');
			$item.show();
			return;
		}
		var $own = $checkout.find('.orboni-et-checkout-error');
		if (!$own.length) {
			$own = $('<p class="tribe-common-b2 orboni-et-checkout-error" role="alert"></p>').insertAfter('#orboni-et-checkout-button');
		}
		$own.text(message);
	}

	function nonce($checkout) {
		var own = $checkout.find('#tec-tc-checkout-nonce').val();
		return own || config.nonce || '';
	}

	$(document).on('click', '#orboni-et-checkout-button', function (event) {
		event.preventDefault();
		if (busy) {
			return;
		}
		var $button = $(this);
		var $checkout = checkoutOf(this);
		busy = true;
		$button.prop('disabled', true);
		loader($checkout, true);

		window.fetch(config.orderEndpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce($checkout) },
			body: JSON.stringify({ purchaser: purchaser($checkout) })
		}).then(function (response) {
			return response.json().catch(function () {
				return {};
			});
		}).then(function (data) {
			if (data && data.success && data.redirect_url) {
				window.location.assign(data.redirect_url);
				return;
			}
			busy = false;
			$button.prop('disabled', false);
			loader($checkout, false);
			notice($checkout, (data && data.message) || config.failed);
		}).catch(function () {
			busy = false;
			$button.prop('disabled', false);
			loader($checkout, false);
			notice($checkout, config.failed);
		});
	});
})(jQuery);
