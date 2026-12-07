import { useState, useEffect, useRef } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

import { getSquareServerData } from '../square-utils';
import {
	getPaymentRequest,
	handleShippingOptionChanged,
	handleShippingAddressChanged,
	verifyBuyer,
	buildVerificationDetails,
} from './utils';

/**
 * Initialises Square.
 *
 * @return {Object} Returns the Square window object.
 */
export function useSquare() {
	const [ payment, setPayments ] = useState( null );

	useEffect( () => {
		const applicationId = getSquareServerData().applicationId;
		const locationId = getSquareServerData().locationId;

		if ( ! window.Square ) {
			return;
		}

		try {
			const __payments = window.Square.payments(
				applicationId,
				locationId
			);
			setPayments( __payments );
		} catch ( e ) {
			console.error( e );
		}
	}, [] );

	return payment;
}

/**
 * Keeps the payment request total in step with the cart.
 *
 * Without this, the wallet sheet shows the total from when the buttons
 * mounted. Carts that ship get corrected when the sheet opens, but carts
 * that don't ship never do.
 *
 * @param {Object} paymentRequest The payment request object.
 * @return {boolean} Whether an update is in flight. Square can't update an open sheet, so block clicks meanwhile.
 */
export function useCartTotalSync( paymentRequest ) {
	const cartTotal = useSelect(
		( select ) => select( 'wc/store/cart' ).getCartTotals()?.total_price
	);
	const syncedTotal = useRef( cartTotal );
	const [ isSyncing, setIsSyncing ] = useState( false );

	useEffect( () => {
		if ( ! paymentRequest || cartTotal === syncedTotal.current ) {
			// A superseded request leaves the flag on, e.g. when a coupon is added and removed quickly.
			setIsSyncing( false );
			return;
		}

		let isStale = false;
		setIsSyncing( true );

		// The server builds the line items, so ask it rather than rebuilding them here.
		getPaymentRequest()
			.then( ( paymentRequestJson ) => {
				if ( isStale ) {
					return;
				}

				const { total, lineItems } = JSON.parse( paymentRequestJson );

				if ( paymentRequest.update( { total, lineItems } ) ) {
					syncedTotal.current = cartTotal;
				}
			} )
			.catch( () => {} )
			.finally( () => {
				if ( ! isStale ) {
					setIsSyncing( false );
				}
			} );

		return () => {
			isStale = true;
		};
	}, [ paymentRequest, cartTotal ] );

	return isSyncing;
}

/**
 * Builds and returns the payment request object.
 *
 * @param {Object}  payments      The Square payments object used to create the payment request.
 * @param {boolean} needsShipping A value from the Block checkout that indicates whether shipping
 *                                is required or not.
 * @return {Object} The payment request object.
 */
export function usePaymentRequest( payments, needsShipping ) {
	const [ paymentRequest, setPaymentRequest ] = useState( null );

	useEffect( () => {
		if ( ! payments ) {
			return;
		}

		const createPaymentRequest = async () => {
			try {
				const __paymentRequestJson = await getPaymentRequest();
				const __paymentRequestObject =
					JSON.parse( __paymentRequestJson );
				const __paymentRequest = payments.paymentRequest(
					__paymentRequestObject
				);

				setPaymentRequest( __paymentRequest );
			} catch {
				// When payment request fails, no action require.
			}
		};

		createPaymentRequest();
	}, [ payments, needsShipping ] );

	return paymentRequest;
}

/**
 * Registers event handler on `shippingcontactchanged`
 *
 * @param {Object} paymentRequest The payment request object.
 * @return {Function} Function to remove the listener on unmount.
 */
export function useShippingContactChangeHandler( paymentRequest ) {
	useEffect( () => {
		paymentRequest?.addEventListener(
			'shippingcontactchanged',
			( shippingContact ) =>
				handleShippingAddressChanged( shippingContact )
		);
	}, [ paymentRequest ] );

	return () => paymentRequest?.removeListener( 'shippingcontactchanged' );
}

/**
 * Registers event handler on `shippingoptionchanged`
 *
 * @param {Object} paymentRequest The payment request object.
 * @return {Function} Function to remove the listener on unmount.
 */
export function useShippingOptionChangeHandler( paymentRequest ) {
	useEffect( () => {
		paymentRequest?.addEventListener( 'shippingoptionchanged', ( option ) =>
			handleShippingOptionChanged( option )
		);
	}, [ paymentRequest ] );

	return () => paymentRequest?.removeListener( 'shippingoptionchanged' );
}

/**
 * Initializes Google Pay with the provided payments and paymentRequest objects.
 *
 * @param {Object} payments       The Square payments object used to create the payment request.
 * @param {Object} paymentRequest The payment request object.
 * @return {Array} Array containing the Google Pay instance and its reference.
 */
export function useGooglePay( payments, paymentRequest ) {
	const [ googlePay, setGooglePay ] = useState( null );
	const googlePayRef = useRef( null );

	useEffect( () => {
		if ( ! ( payments && paymentRequest ) ) {
			return;
		}

		( async () => {
			try {
				const __googlePay = await payments.googlePay( paymentRequest );
				await __googlePay
					.attach( googlePayRef.current, {
						buttonColor: getSquareServerData().googlePayColor,
						buttonSizeMode: 'fill',
						buttonType: 'long',
					} )
					.then( () => {
						// Append 'opens in a new window' to the aria-label of the Google Pay button.
						const button =
							googlePayRef.current.querySelector( 'button' );
						if ( button ) {
							const opensInNewWindowText =
								getSquareServerData().opensInNewWindowText;
							const existingAriaLabel =
								button.getAttribute( 'aria-label' ) ||
								getSquareServerData().buyWithGpayText;
							button.setAttribute(
								'aria-label',
								`${ existingAriaLabel }, ${ opensInNewWindowText }`
							);
						}
					} );

				setGooglePay( __googlePay );
			} catch ( e ) {}
		} )();
	}, [ payments, paymentRequest ] );

	return [ googlePay, googlePayRef ];
}

/**
 * Initializes Apple Pay with the provided payments and paymentRequest objects.
 *
 * @param {Object} payments       The Square payments object used to create the payment request.
 * @param {Object} paymentRequest The payment request object.
 * @return {Array} Array containing the Apple Pay instance and its reference.
 */
export function useApplePay( payments, paymentRequest ) {
	const [ applePay, setApplePay ] = useState( null );
	const applePayRef = useRef( null );

	useEffect( () => {
		if ( ! ( payments && paymentRequest ) ) {
			return;
		}

		( async () => {
			try {
				const __applePay = await payments.applePay( paymentRequest );

				setApplePay( __applePay );
			} catch ( e ) {}
		} )();
	}, [ payments, paymentRequest ] );

	useEffect( () => {
		if ( ! applePayRef?.current || ! applePay ) {
			return;
		}

		const color = getSquareServerData().applePayColor;
		const type = getSquareServerData().applePayType;

		if ( type !== 'plain' ) {
			applePayRef.current.querySelector( '.text' ).innerText = `${ type
				.charAt( 0 )
				.toUpperCase() }${ type.slice( 1 ) } with`;
			applePayRef.current.classList.add(
				'wc-square-wallet-button-with-text'
			);
		}

		applePayRef.current.style.cssText += `-apple-pay-button-type: ${ type };`;
		applePayRef.current.style.cssText += `-apple-pay-button-style: ${ color };`;
		applePayRef.current.style.display = 'block';
		applePayRef.current.classList.add(
			`wc-square-wallet-button-${ color }`
		);
	}, [ applePay, applePayRef ] );

	return [ applePay, applePayRef ];
}

/**
 *
 * @param {Object}   payments       The Square payments object used to create the payment request.
 * @param {Object}   billing        The billing data object.
 * @param {Object}   tokenResult    Tokenization response object.
 * @param {Object}   emitResponse   Object containing properties referencing the various response types.
 * @param {Function} onPaymentSetup Event emitter when payment method context is `PROCESSING`.
 * @param {Object}   tokenResultRef Tokenization response object.
 */
export function usePaymentProcessing(
	payments,
	billing,
	tokenResult,
	emitResponse,
	onPaymentSetup,
	tokenResultRef
) {
	const verificationDetails = buildVerificationDetails( billing );

	useEffect(
		() =>
			onPaymentSetup( () => {
				async function handlePaymentProcessing() {
					const paymentStore = wp.data.select( 'wc/store/payment' );

					/*
					 * WooCommerce runs this for every payment method. Only handle it when the Square
					 * wallet is the active express method, so other payment methods are not blocked.
					 */
					if (
						! paymentStore.isExpressPaymentMethodActive() ||
						paymentStore.getActivePaymentMethod() !==
							'square-credit-card'
					) {
						return;
					}

					let response = { type: emitResponse.responseTypes.SUCCESS };

					if ( ! tokenResultRef.current ) {
						response = {
							type: emitResponse.responseTypes.FAIL,
							message: __(
								'Unable to process the payment. Please try again.',
								'woocommerce-square'
							),
						};
						return response;
					}

					const {
						details: { card, method },
						token,
					} = tokenResultRef.current;

					const billingContact =
						tokenResultRef.current?.details?.billing || {};
					const {
						contact: shippingContact = {},
						option: shippingOption = {},
					} = tokenResultRef.current?.details?.shipping || {};

					const verificationResult = await verifyBuyer(
						payments,
						token,
						verificationDetails
					);
					const keyPrefix = 'wc-square-credit-card';

					const { token: verificationToken } = verificationResult;

					/*
					 * For key contact details fall back to anything that is provided.
					 *
					 * This accounts for slight differences in how Apple Pay and Google Pay provide
					 * contact details. Apple Pay provides contact details in the shipping object,
					 * even for products that don't require shipping. Google Pay provides contact
					 * details in the billing object.
					 */
					const billingEmailAddress =
						billingContact?.email ?? shippingContact?.email ?? '';
					const billingPhoneNumber =
						billingContact?.phone ?? shippingContact?.phone ?? '';
					const shippingPhoneNumber =
						shippingContact?.phone ?? billingContact?.phone ?? '';

					response.meta = {
						paymentMethodData: {
							[ `${ keyPrefix }-card-type` ]: method || '',
							[ `${ keyPrefix }-last-four` ]: card?.last4 || '',
							[ `${ keyPrefix }-exp-month` ]:
								card?.expMonth?.toString() || '',
							[ `${ keyPrefix }-exp-year` ]:
								card?.expYear?.toString() || '',
							[ `${ keyPrefix }-payment-postcode` ]:
								card?.postalCode || '',
							[ `${ keyPrefix }-payment-nonce` ]: token || '',
							[ `${ keyPrefix }-buyer-verification-token` ]:
								verificationToken || '',
							shipping_method: shippingOption.id ?? false,
						},
						billingAddress: {
							email: billingEmailAddress,
							first_name: billingContact.givenName ?? '',
							last_name: billingContact.familyName ?? '',
							company: '',
							address_1: billingContact.addressLines
								? billingContact.addressLines[ 0 ]
								: '',
							address_2: billingContact.addressLines
								? billingContact.addressLines[ 1 ]
								: '',
							city: billingContact.city ?? '',
							state: billingContact.state ?? '',
							postcode: billingContact.postalCode ?? '',
							country: billingContact.countryCode ?? '',
							phone: billingPhoneNumber,
						},
						shippingAddress: {
							first_name: shippingContact.givenName ?? '',
							last_name: shippingContact.familyName ?? '',
							company: '',
							address_1: shippingContact.addressLines
								? shippingContact.addressLines[ 0 ]
								: '',
							address_2: shippingContact.addressLines
								? shippingContact.addressLines[ 1 ]
								: '',
							city: shippingContact.city ?? '',
							state: shippingContact.state ?? '',
							postcode: shippingContact.postalCode ?? '',
							country: shippingContact.countryCode ?? '',
							phone: shippingPhoneNumber,
						},
					};

					wp.data
						.dispatch( 'wc/store/cart' )
						.setBillingAddress( response.meta.billingAddress );

					const needsShipping = wp.data
						.select( 'wc/store/cart' )
						.getNeedsShipping();

					/*
					 * Do not check shipping rates in the cart store here. The wallet sheet sets the address and
					 * rate through its own request, so the store can still hold the rates for the old address.
					 * Checkout validates the chosen shipping rate on the server.
					 */
					if ( needsShipping ) {
						wp.data
							.dispatch( 'wc/store/cart' )
							.setShippingAddress(
								response.meta.shippingAddress
							);
					}

					return response;
				}

				return handlePaymentProcessing();
			} ),
		[
			onPaymentSetup,
			billing.billingData,
			tokenResult,
			payments,
			emitResponse.responseTypes.SUCCESS,
			emitResponse.responseTypes.FAIL,
		]
	);
}
