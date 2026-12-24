import { test, expect } from '@playwright/test';
import { chromium } from 'playwright';

import {
	createProduct,
	doesProductExist,
	fillAddressFields,
	fillCreditCardFields,
	clearCart,
	placeOrder,
	savePaymentGatewaySettings,
} from '../utils/helper';
import dummy from '../dummy-data';

test.beforeAll( 'Setup', async ( { baseURL } ) => {
	const browser = await chromium.launch();
	const page = await browser.newPage();

	await page.goto(
		'/wp-admin/admin.php?page=wc-settings&tab=checkout&section=gift_cards_pay'
	);

	await page.getByTestId( 'gift-card-gateway-toggle-field' ).check();

	await savePaymentGatewaySettings( page );

	if ( ! ( await doesProductExist( baseURL, 'gift-card-product' ) ) ) {
		await createProduct(
			page,
			{
				name: 'Gift Card Product',
				regularPrice: '25',
				sku: 'gift-card-product',
			},
			false
		);

		await page.locator( '#_square_gift_card' ).check();
		await page.waitForTimeout( 2000 );
		await page.locator( '#publish' ).click();
	}

	await browser.close();
} );

test.beforeEach( async () => {
	const browser = await chromium.launch();
	const page = await browser.newPage();

	await clearCart( page );
} );

test( 'Purchase Gift card product @giftcard', async ( { page } ) => {
	const { giftCardSender } = dummy;

	await page.goto( '/shop' );
	await page.getByText( 'Buy Gift Card' ).click();
	await page
		.locator( 'input[name="square-gift-card-sender-name"]' )
		.fill( giftCardSender.senderName );
	await page
		.locator( 'input[name="square-gift-card-send-to-email"]' )
		.fill( giftCardSender.recipientEmail );
	await page
		.locator( 'input[name="square-gift-card-sent-to-first-name"]' )
		.fill( giftCardSender.recipientName );
	await page
		.locator( 'textarea[name="square-gift-card-sent-to-message"]' )
		.fill( giftCardSender.message );
	await page.locator( '.single_add_to_cart_button' ).click();

	await page.goto( '/checkout-old' );
	await expect(
		await page.locator( '#square-gift-card-wrapper' )
	).not.toBeVisible();
	const productData = await page.locator( '.woocommerce-checkout-review-order-table' );
	await expect( await productData.getByText( /John Doe/i ) ).toBeVisible();
	await expect( await productData.getByText( /emily@example.com/i ) ).toBeVisible();
	await expect( await productData.getByText( /Emily Doe/i ) ).toBeVisible();
	await expect( await productData.getByText( /Happy Birthday!/i ) ).toBeVisible();
	await fillAddressFields( page, false );
	await fillCreditCardFields( page, true, false );
	await placeOrder( page, false );

	await expect( page.getByText( "Sender's name: John Doe" ) ).toBeVisible();
	await expect(
		page.getByText( "Recipient's email: emily@example.com" )
	).toBeVisible();
	await expect(
		page.getByText( "Recipient's name: Emily Doe" )
	).toBeVisible();
	await expect( page.getByText( 'Message: Happy Birthday!' ) ).toBeVisible();

	const orderId = await page
		.locator( '.woocommerce-order-overview__order strong' )
		.innerText();

	await page.goto(
		`/wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
	);
	await expect( page.locator( '#order_status' ) ).toHaveValue(
		'wc-completed'
	);
	await expect( page.getByText( "Sender's name: John Doe" ) ).toBeVisible();
	await expect(
		page.getByText( "Recipient's email: emily@example.com" )
	).toBeVisible();
	await expect(
		page.getByText( "Recipient's name: Emily Doe" )
	).toBeVisible();
	await expect( page.getByText( 'Message: Happy Birthday!' ) ).toBeVisible();
	await expect(
		page.getByText( /Gift card with number: \d+ created and activated./ )
	).toBeVisible();

	const result = await page
		.getByText( /Gift card with number: \d+ created and activated./ )
		.textContent();
	const match = result.match( /(\d+)/ );

	if ( ! match ) {
		return;
	}

	process.env.PURCHASED_GAN = match[ 0 ];
} );

test( 'Gift card recipient email @giftcard', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=email-log' );
	await page.locator( 'tr', { hasText: /Gift Card!/ } ).locator( '.view-content a' ).first().dispatchEvent( 'click' );

	// Email Log shows the HTML email inside an iframe.
	const email = page.frameLocator( '#tabs-preview iframe' );
	await expect( await email.locator( '#template_container' ).getByText( 'woocommerce-square Gift Card received!' ) ).toBeVisible();
	await expect( await email.locator( '#template_container' ).getByText( 'Hey Emily Doe, you just received a gift card!' ) ).toBeVisible();
	await expect( await email.locator( '#wc-square-gift-card-email__card-balance' ) ).toContainText( '$25.00' )
	await expect( await email.locator( '#wc-square-gift-card-email__card-number' ) ).toContainText( process.env.PURCHASED_GAN )
	await expect( await email.locator( '#template_container' ).getByText( 'We look forward to seeing you soon at http://localhost:8889' ) ).toBeVisible();
} );

test( 'Reload Gift Card @giftcard', async ( { page } ) => {
	if ( ! process.env.PURCHASED_GAN ) {
		test.skip();
	}

	await page.goto( '/shop' );
	await page.getByText( 'Buy Gift Card' ).click();
	await page.locator( '#square-gift-card-buying-option__reload' ).check();
	await page
		.locator( 'input[name="square-gift-card-gan"]' )
		.fill( process.env.PURCHASED_GAN );
	await page.locator( '.single_add_to_cart_button' ).click();

	await page.goto( '/checkout-old' );
	await expect( page.getByText( process.env.PURCHASED_GAN ) ).toBeVisible();

	await fillAddressFields( page, false );
	await fillCreditCardFields( page, true, false );
	await placeOrder( page, false );
	await expect(
		page.getByText( `Gift card number: ${ process.env.PURCHASED_GAN }` )
	).toBeVisible();

	const orderId = await page
		.locator( '.woocommerce-order-overview__order strong' )
		.innerText();
	await page.goto(
		`/wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
	);
	await expect( page.locator( '#order_status' ) ).toHaveValue(
		'wc-completed'
	);
} );
