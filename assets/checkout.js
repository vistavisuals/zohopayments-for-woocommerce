( function () {
	'use strict';

	var config = window.zpwcPayConfig;
	if ( ! config ) {
		return;
	}

	var busy = false;
	var statusEl = document.getElementById( 'zpwc-status' );
	var payBtn = document.getElementById( 'zpwc-pay-btn' );

	function setMessage( message ) {
		if ( statusEl ) {
			statusEl.textContent = message;
		}
	}

	function post( data ) {
		return fetch( config.ajax_url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
			body: new URLSearchParams( data ),
		} )
			.then( function ( response ) {
				return response.json().catch( function () { return {}; } );
			} )
			.catch( function () {
				return {};
			} );
	}

	function pollStatus() {
		return post( {
			action: 'zpwc_payment_status',
			order_id: config.order_id,
			order_key: config.order_key,
			_ajax_nonce: config.nonce,
		} );
	}

	async function openCheckout() {
		if ( busy ) {
			return;
		}

		busy = true;
		if ( payBtn ) {
			payBtn.disabled = true;
		}
		setMessage( 'Opening Zoho Payments…' );

		for ( var i = 0; i < 60 && ! window.ZPayments; i++ ) {
			await new Promise( function ( resolve ) { window.setTimeout( resolve, 100 ); } );
		}

		if ( ! window.ZPayments ) {
			busy = false;
			if ( payBtn ) {
				payBtn.disabled = false;
			}
			setMessage( 'Failed to load Zoho Payments widget. Please refresh.' );
			return;
		}

		var widget = null;
		try {
			var otherOptions = { api_key: config.api_key };
			if ( config.test_mode ) {
				otherOptions.is_test_mode = true;
			}

			widget = new window.ZPayments( {
				account_id: config.account_id,
				domain: config.domain || 'IN',
				otherOptions: otherOptions,
			} );

			var options = {
				payments_session_id: config.session_id,
				payment_session_id: config.session_id,
				amount: config.amount,
				currency_code: config.currency,
				currency_symbol: config.symbol,
				description: config.description,
				reference_number: config.reference_number,
			};

			if ( config.address && ( config.address.name || config.address.email || config.address.phone ) ) {
				options.address = config.address;
			}

			var result = await widget.requestPaymentMethod( options );
			try {
				await widget.close();
			} catch ( _closeErr ) {
				// Ignore close errors.
			}

			var paymentId =
				( result && result.payment_id ) ||
				( result && result.payment && result.payment.payment_id ) ||
				( result && result.payments && result.payments[ 0 ] && result.payments[ 0 ].payment_id ) ||
				'';
			var signature =
				( result && result.signature ) ||
				( result && result.payment && result.payment.signature ) ||
				'';
			var status = String( ( result && ( result.status || result.payment_status ) ) || '' ).toLowerCase();
			var closed =
				( result && result.code === 'widget_closed' ) ||
				status === 'closed' ||
				status === 'canceled' ||
				status === 'cancelled';

			if ( ! closed && ( paymentId || status === 'succeeded' || status === 'success' ) ) {
				setMessage( 'Verifying payment…' );
				var confirmed = await post( {
					action: 'zpwc_confirm_payment',
					order_id: config.order_id,
					order_key: config.order_key,
					payment_id: paymentId,
					signature: signature,
					_ajax_nonce: config.nonce,
				} );
				if ( confirmed && confirmed.success && confirmed.data && confirmed.data.redirect_url ) {
					window.location.assign( confirmed.data.redirect_url );
					return;
				}
			}

			if ( closed ) {
				setMessage( 'Payment canceled. Click below to try again.' );
			} else {
				var polled = await pollStatus();
				if ( polled && polled.success && polled.data && polled.data.redirect_url ) {
					window.location.assign( polled.data.redirect_url );
					return;
				}
				setMessage( 'Payment not completed. Click below to try again.' );
			}
		} catch ( err ) {
			try {
				if ( widget ) {
					await widget.close();
				}
			} catch ( _closeErr2 ) {
				// Ignore close errors.
			}
			var isClosed = err && err.code === 'widget_closed';
			if ( ! isClosed ) {
				var fallback = await pollStatus();
				if ( fallback && fallback.success && fallback.data && fallback.data.redirect_url ) {
					window.location.assign( fallback.data.redirect_url );
					return;
				}
			}
			setMessage(
				isClosed
					? 'Payment canceled. Click below to try again.'
					: ( ( err && err.message ) || 'Payment failed. Click below to try again.' )
			);
		} finally {
			busy = false;
			if ( payBtn ) {
				payBtn.disabled = false;
			}
		}
	}

	if ( payBtn ) {
		payBtn.addEventListener( 'click', openCheckout );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', openCheckout );
	} else {
		openCheckout();
	}
} )();
