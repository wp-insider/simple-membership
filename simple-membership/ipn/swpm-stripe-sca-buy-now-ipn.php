<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/*
* This class handles the new Stripe (SCA) Buy Now buttons related functionality. 
* 
* The following steps outline how the Stripe Buy Now (SCA) code flow:
* 1) When the Buy Now button is clicked, the request is intercepted by JavaScript in 'views/payments/payment-gateway/stripe_sca_button_shortcode_view.php' at line 96, which then sends an AJAX request.
* 2) The AJAX request is processed by SwpmStripeCheckoutSessionCreate::handle_session_create(), which creates the checkout session and redirects the user to the checkout page.
* 3) After the payment is completed, Stripe redirects the customer to the URL SIMPLE_WP_MEMBERSHIP_SITE_HOME_URL . '/?swpm_process_stripe_sca_buy_now=1&ref_id=%s', which was set as the success_url parameter when the Stripe session was created in the previous step.
* 4) Our IPN listener checks for the query arg swpm_process_stripe_sca_buy_now. When it detects a payload at this request, it calls SwpmStripeSCABuyNowIpnHandler::handle_stripe_ipn() to perform post-payment processing and save the transaction record.
*/

class SwpmStripeSCABuyNowIpnHandler {

	public function __construct() {
		//This class is initialized and run when a payload is present in the 'swpm_process_stripe_sca_buy_now' query arg.
		//Refer to the comments at the top of the file for code flow details.
		//Handle Stripe IPN (After payment is completed).
		$this->handle_stripe_ipn();
	}

	public function handle_stripe_ipn() {
		//Stripe API upgrade change log - https://stripe.com/docs/upgrades

		SwpmLog::log_simple_debug( 'Stripe SCA Buy Now IPN received. Processing request...', true );
		//SwpmLog::log_simple_debug(print_r($_REQUEST, true), true);//Useful for debugging purpose

		//Read and sanitize the request parameters.
		$ref_id = isset( $_GET['ref_id'] ) ? sanitize_text_field( stripslashes( $_GET['ref_id'] ) ) : '';
		$session_id = isset( $_GET['session_id'] ) ? sanitize_text_field( stripslashes( $_GET['session_id'] ) ) : '';

		if ( empty( $ref_id ) ) {
			//no ref id provided, cannot proceed
			SwpmLog::log_simple_debug( 'Fatal Error! No ref_id provied.', false );
			wp_die( esc_html( 'Fatal Error! No ref_id provied.' ) );

		}

		//The ref_id is sent as "swpm_<hash>|<button_id>". If the pipe separator is missing but a percent-encoded
		//pipe is present, an intermediary double-encoded the value on the way back from Stripe. Decode and retry.
		if ( strpos( $ref_id, '|' ) === false && stripos( $ref_id, '%7C' ) !== false ) {
			$ref_id = rawurldecode( $ref_id );
		}

		$trans_info = explode( '|', $ref_id );
		$button_id  = isset( $trans_info[1] ) ? absint( $trans_info[1] ) : false;

		if ( ! SwpmMiscUtils::check_if_valid_payment_btn_cpt_id( $button_id ) ) {
			SwpmLog::log_simple_debug( 'Fatal Error! Invalid payment button ID received: ' . $button_id, false );
			wp_die( esc_html( 'Fatal Error! Invalid payment button ID.' ) );
		}

		// Retrieve the CPT for this button
		$button_cpt = get_post( $button_id );
		if ( ! $button_cpt ) {
			// Fatal error. Could not find this payment button post object.
			SwpmLog::log_simple_debug( 'Fatal Error! Failed to retrieve the payment button post object for the given button ID: ' . $button_id, false );
			wp_die( esc_html( sprintf( 'Fatal Error! Payment button (ID: %d) does not exist. This request will fail.', $button_id ) ) );
		}

		//Initialize the discount amount variables to 0. These will be used to set and calculate values (if discount was applied to this transaction).
		$discount_amount          = 0;
		$discount_amount_in_cents = 0;
		//The tax amount Stripe calculated for this transaction (if any).
		$tax_amount_in_cents = 0;

		// Check if the sandbox mode is enabled
		$settings        = SwpmSettings::get_instance();
		$sandbox_enabled = $settings->get_value( 'enable-sandbox-testing' );

		//API keys
		$api_keys = SwpmMiscUtils::get_stripe_api_keys_from_payment_button( $button_id, ! $sandbox_enabled );

		// Include the Stripe library.
		SwpmMiscUtils::load_stripe_lib();

		try {
			\Stripe\Stripe::setApiKey( $api_keys['secret'] );

			$sess = false;

			if ( ! empty( $session_id ) ) {
				//Retrieve the checkout session using the session ID from the return URL.
				$session = \Stripe\Checkout\Session::retrieve( $session_id );
				if ( isset( $session->client_reference_id ) && $session->client_reference_id === $ref_id && isset( $session->status ) && $session->status === 'complete' ) {
					$sess = $session;
				}
			} else {
				//Return URL without the session ID (a checkout started before the session ID was added to the return URL).
				//Find the session in the completed checkout sessions of the last hour.
				$events = \Stripe\Event::all(
					array(
						'type'    => 'checkout.session.completed',
						'created' => array(
							'gte' => time() - 60 * 60,
						),
					)
				);

				foreach ( $events->autoPagingIterator() as $event ) {
					$session = $event->data->object;
					if ( isset( $session->client_reference_id ) && $session->client_reference_id === $ref_id ) {
						$sess = $session;
						break;
					}
				}
			}

			if ( false === $sess ) {
				// Can't find session.
				$error_msg = sprintf( "Fatal error! Payment with ref_id %s can't be found", $ref_id );
				SwpmLog::log_simple_debug( $error_msg, false );
				wp_die( esc_html( $error_msg ) );
			}

			//Check if the return URL is opened in the browser that started the checkout.
			require_once SIMPLE_WP_MEMBERSHIP_PATH . 'lib/stripe-util-functions.php';
			$is_checkout_browser = StripeUtilFunctions::is_checkout_from_this_browser( $sess->client_reference_id, $button_id );
			if ( ! $is_checkout_browser ) {
				SwpmLog::log_simple_debug( 'The return URL was not opened in the browser that started the checkout. The payment will be processed, but it will not be applied to the logged-in account (if any) and the paid registration link will not be shown.', true );
			}

			$pi_id = $sess->payment_intent;

			$is_full_discount = false;

			// Read the tax amount from Stripe, not from the button's automatic tax setting (it can change after the checkout, and the session options filter can also add tax).
			if ( isset( $sess->total_details->amount_tax ) ) {
				$tax_amount_in_cents = floatval( $sess->total_details->amount_tax );
			}

			// Check if any coupon/promo code was applied
			if ( $sess instanceof \Stripe\Checkout\Session && isset( $sess->allow_promotion_codes ) && $sess->allow_promotion_codes == '1' ) {
				if ( isset( $sess->total_details ) && isset( $sess->total_details->amount_discount ) ) {
					$discount_amount_in_cents = floatval( $sess->total_details->amount_discount );
					SwpmLog::log_simple_debug( 'Discount amount (in cents) applied to this Stripe checkout session is: ' . $discount_amount_in_cents . ' (amount in cents).', true );
				}
				if ( $sess->amount_total == 0 ) {
					// First check if it is a valid full discount checkout or not.
					// This is to prevent forgery.
					$session_object = \Stripe\Checkout\Session::retrieve($sess->id);
					if ( ! $session_object){
						throw new Exception('Invalid Session ID.');
					}

					// Session ID validation successful.
					$is_full_discount = true;
				}
			}

			$pi = null;
			if ( $is_full_discount ) {
				// Mimicking payment intent object because for full discount no pi object gets created.
				$pi = new stdClass();
				$pi->amount_received = $sess->amount_total;
				$pi->currency = $sess->currency;
			} else {
				$pi = \Stripe\PaymentIntent::retrieve( $pi_id );
			}

		} catch ( Exception $e ) {
			$error_msg = 'Error occurred: ' . $e->getMessage();
			SwpmLog::log_simple_debug( $error_msg, false );
			wp_die( esc_html( $error_msg ) );
		}


		if ($is_full_discount) {
			// Mimicking charge object because for full discount no charge object gets created.
			$charge = new stdClass();
			$charge->billing_details = new stdClass();
			$charge->billing_details->email = isset($sess->customer_details->email) ? $sess->customer_details->email : '';
			$charge->billing_details->name = isset($sess->customer_details->name) ? $sess->customer_details->name : '';

			if (empty($charge->billing_details->name)){
				// if name is empty, try to get the username form email address.
				$email_parts = explode('@', $sess->customer_details->email);
				$charge->billing_details->name = sanitize_text_field($email_parts[0]);
			}

			$charge->billing_details->address = isset($sess->customer_details->address) ? $sess->customer_details->address : array();
			$charge_id = 'free_' . hash('md5', $sess->id); // custom charge_id.

		//Get the charge object based on the Stripe API version used in the payment intents object.
		} else if ( isset ( $pi->latest_charge ) ){
			//Using the new Stripe API version 2022-11-15 or later
			SwpmLog::log_simple_debug( 'Using the Stripe API version 2025-02-24.acacia or later for Payment Intents object. Need to retrieve the charge object.', true );
			$charge_id = $pi->latest_charge;
			//For Stripe API version 2022-11-15 or later, the charge object is not included in the payment intents object. It needs to be retrieved using the charge ID.
			try {
				//Retrieve the charge object using the charge ID (with its balance transaction, for the Stripe fee)
				try {
					$charge = \Stripe\Charge::retrieve( array( 'id' => $charge_id, 'expand' => array( 'balance_transaction' ) ) );
				} catch ( \Stripe\Exception\PermissionException $e ) {
					//Safety net: retrieve the charge without its balance transaction (the fee will be empty).
					SwpmLog::log_simple_debug( 'Could not expand the balance transaction, so the Stripe fee will be empty. Retrieving the charge without it: ' . $e->getMessage(), false );
					$charge = \Stripe\Charge::retrieve( $charge_id );
				}
			} catch (\Stripe\Exception\ApiErrorException $e) {
				// Handle the error
				SwpmLog::log_simple_debug( 'Stripe error occurred trying to retrieve the charge object using the charge ID. ' . $e->getMessage(), false );
				exit;
			}
		} else {
			//Using the old Stripe API version 2022-08-01 or earlier
			$charge = $pi->charges;
			$charge = $pi->charges->data[0];
			$charge_id = $charge->id;
			//The old method that is not needed anymore as we will read it from the charge object below.
			// $stripe_email = $charge->data[0]->billing_details->email;
			// $name = trim( $charge->data[0]->billing_details->name );
			// $bd_addr = $charge->data[0]->billing_details->address;		
		}

		//Get the email, name and address from the charge object.
		$stripe_email = $charge->billing_details->email;
		$name = trim( $charge->billing_details->name );
		$bd_addr = $charge->billing_details->address;

		SwpmLog::log_simple_debug( "Email: " . $stripe_email . ", Name: " . $name . ", Charge ID: " . $charge_id, true );

		// Grab the charge ID and set it as the transaction ID.
		$txn_id = $charge_id;//The charge ID.

		//check if this payment has already been processed
		$payment = get_posts(
			array(
				'meta_key'       => 'txn_id',
				'meta_value'     => $txn_id,
				'posts_per_page' => 1,
				'offset'         => 0,
				'post_type'      => 'swpm_transactions',
			)
		);
		wp_reset_postdata();

		if ( $payment ) {
			//payment has already been processed. Redirecting user to return_url
			$return_url = get_post_meta( $button_id, 'return_url', true );
			if ( empty( $return_url ) ) {
				$return_url = SIMPLE_WP_MEMBERSHIP_SITE_HOME_URL;
			}
			SwpmMiscUtils::redirect_to_url( $return_url );
			return;
		}

		$price_in_cents = floatval( $pi->amount_received );
		$currency_code  = strtoupper( $pi->currency );

		//Check and convert the amounts to dollars or equivalent (if needed).
		$zero_cents_currency = unserialize( SIMPLE_WP_MEMBERSHIP_STRIPE_ZERO_CENTS );
		if ( in_array( $currency_code, $zero_cents_currency, true ) ) {
			// No decimal (zero cents) currency. Use the amount as is.
			$payment_amount = $price_in_cents;
			$discount_amount = $discount_amount_in_cents;
			$tax_amount = $tax_amount_in_cents;
		} else {
			// Currency has decimal. Convert the amount to dollars or equivalent.
			$payment_amount = $price_in_cents / 100;
			$discount_amount = $discount_amount_in_cents / 100;
			$tax_amount = $tax_amount_in_cents / 100;
		}

		//Round to 2 decimal places. Round should be used when math operations are involved. We will compare the payment amount with the expected amount.
		$payment_amount = floatval( $payment_amount );
		$payment_amount = round( $payment_amount, 2 );

		$membership_level_id = get_post_meta( $button_id, 'membership_level_id', true );

		// === Validate and verify some of the main values ===
		$expected_amount = get_post_meta( $button_id, 'payment_amount', true );

		// Check if this button has Stripe promo code enabled
		$allow_promotion_codes = get_post_meta( $button_id, 'allow_promotion_codes', true );
		if ( !empty($allow_promotion_codes) && $allow_promotion_codes == '1' ) {
			// Promo code option is enabled for this button. Let's decuct any discount (if it was applied in the transation).
			$expected_amount = $expected_amount - $discount_amount;
			SwpmLog::log_simple_debug( 'Promo code is enabled for this button. Setting expected payment amount to: ' . $expected_amount . '. Discount amount: ' . $discount_amount, true );
		}
		$expected_amount = apply_filters( 'swpm_payment_amount_filter', $expected_amount, $button_id );

		//Round to 2 decimal places. Round should be used when math operations are involved. We will use this amount for comparison.
		$expected_amount = floatval( $expected_amount );//Convert to float (in case it is a string)
		$expected_amount = round( $expected_amount, 2 );
		SwpmLog::log_simple_debug( 'Expected payment amount for this transaction: ' . $expected_amount, true );

		if ( $tax_amount > 0 ) {
			SwpmLog::log_simple_debug( 'Tax amount for this transaction: ' . $tax_amount . '. Expected payment amount if the tax is added on top of the price: ' . round( $expected_amount + $tax_amount, 2 ), true );
		}

		// Check if the payment amount matches the expected amount (with or without the tax added on top of it).
		if ( ! StripeUtilFunctions::is_expected_payment_amount( $payment_amount, $expected_amount, $tax_amount ) ) {
			//Fatal error. Payment amount may have been tampered with.
			$error_msg = 'Fatal Error! Received payment amount (' . $payment_amount . ') does not match with the expected amount (' . $expected_amount . ')';
			SwpmLog::log_simple_debug( $error_msg . '. Tax amount: ' . $tax_amount, false );
			wp_die( esc_html( $error_msg ) );
		}
		$expected_currency_code = get_post_meta( $button_id, 'payment_currency', true );
		if ( $currency_code !== $expected_currency_code ) {
			// Fatal error. Currency code may have been tampered with.
			$error_msg = 'Fatal Error! Received currency code (' . $currency_code . ') does not match with the expected currency code (' . $expected_currency_code . ')';
			SwpmLog::log_simple_debug( $error_msg, false );
			wp_die( esc_html( $error_msg ) );
		}
		//=== End of validation and verification ===

		// Everything went ahead smoothly with the charge.
		SwpmLog::log_simple_debug( 'Stripe SCA Buy Now charge successful.', true );

		$user_ip = SwpmUtils::get_user_ip_address();
		if ( ! $is_checkout_browser ) {
			//Not the browser that started the checkout. Use the buyer's IP address saved with the session (the IP address is used to show the paid registration link).
			$user_ip = isset( $sess->metadata->swpm_user_ip ) ? sanitize_text_field( $sess->metadata->swpm_user_ip ) : '';
		}

		//Custom field data
		$custom_field_value  = 'subsc_ref=' . $membership_level_id;
		$custom_field_value .= '&user_ip=' . $user_ip;
		if ( $is_checkout_browser && SwpmMemberUtils::is_member_logged_in() ) {
			//Apply the payment to the logged-in account (only in the browser that started the checkout).
			$custom_field_value .= '&swpm_id=' . SwpmMemberUtils::get_logged_in_members_id();
		}
		$custom_field_value = apply_filters( 'swpm_custom_field_value_filter', $custom_field_value );

		$custom = $custom_field_value;

		$custom_var = SwpmTransactions::parse_custom_var( $custom );
		$swpm_id    = isset( $custom_var['swpm_id'] ) ? $custom_var['swpm_id'] : '';

		// Let's try to get first_name and last_name from full name
		$last_name  = ( strpos( $name, ' ' ) === false ) ? '' : preg_replace( '#.*\s([\w-]*)$#', '$1', $name );
		$first_name = trim( preg_replace( '#' . $last_name . '#', '', $name ) );

		// Create the $ipn_data array.
		$ipn_data                     = array();
		$ipn_data['mc_gross']         = $payment_amount;
		$ipn_data['mc_currency']      = $currency_code;
		$ipn_data['first_name']       = $first_name;
		$ipn_data['last_name']        = $last_name;
		$ipn_data['payer_email']      = $stripe_email;
		$ipn_data['membership_level'] = $membership_level_id;
		$ipn_data['txn_id']           = $txn_id;
		$ipn_data['subscr_id']        = $txn_id;/* Set the txn_id as subscriber_id so it is similar to PayPal buy now. Also, it can connect to the profile in the "payments" menu. */
		$ipn_data['swpm_id']          = $swpm_id;
		$ipn_data['ip']               = $custom_var['user_ip'];
		$ipn_data['custom']           = $custom;
		$ipn_data['gateway']          = 'stripe-sca';
		$ipn_data['txn_type']         = 'standard_payment';
		$ipn_data['status']           = 'completed';

		$ipn_data['address_street']  = isset( $bd_addr->line1 ) ? $bd_addr->line1 : '';
		$ipn_data['address_city']    = isset( $bd_addr->city ) ? $bd_addr->city : '';
		$ipn_data['address_state']   = isset( $bd_addr->state ) ? $bd_addr->state : '';
		$ipn_data['address_zipcode'] = isset( $bd_addr->postal_code ) ? $bd_addr->postal_code : '';

		//Get country value from the Stripe response. It can be a country code or a country name.
		$country = isset( $bd_addr->country ) ? $bd_addr->country : '';
		if( strlen($country) == 2 ){//We have a country code. Let's convert it to country name.
			$ipn_data['address_country'] = SwpmMiscUtils::get_country_name_by_country_code($country);
		} else {
			$ipn_data['address_country'] = $country;
		}

		// More details for reports and tax evidence (e.g. EU VAT): the billing country code (the country name above
		// does not always convert back to a code), the payment method, the country of the card and Stripe's fee.
		$ipn_data['address_country_code'] = ( strlen( $country ) == 2 ) ? strtoupper( $country ) : '';
		$ipn_data = array_merge( $ipn_data, self::get_charge_details( $charge ) );

		$ipn_data['payment_button_id'] = $button_id;
		$ipn_data['is_live'] = ! $sandbox_enabled;

		$ipn_data['discount_amount'] = $discount_amount;//Discount amount applied to the payment.

		// Handle the membership signup related tasks.
		swpm_handle_subsc_signup_stand_alone( $ipn_data, $membership_level_id, $txn_id, $swpm_id );

		// For a new member: only show the paid registration link to the browser that made the payment (the member also gets it by email).
		// Only for a member created by this checkout (never for an existing member found by the swpm_id or email).
		if ( ! empty( $ipn_data['member_id'] ) && ! empty( $ipn_data['new_member_created'] ) ) {
			SwpmUtils::set_paid_registration_link_browser_only( $ipn_data['member_id'], $is_checkout_browser );
		}

		// Save the transaction record
		SwpmTransactions::save_txn_record( $ipn_data );
		SwpmLog::log_simple_debug( 'Transaction data saved.', true );

		// Trigger the stripe IPN processed action hook (so other plugins can can listen for this event).
		do_action( 'swpm_stripe_sca_ipn_processed', $ipn_data );

		do_action( 'swpm_payment_ipn_processed', $ipn_data );

		SwpmLog::log_simple_debug( 'End of Stripe SCA Buy Now IPN processing.', true, true );

		if ( ! $is_checkout_browser ) {
			//Not the browser that started the checkout. Don't redirect to the paid registration link (the member gets it by email). Redirect to the return URL.
			$return_url = get_post_meta( $button_id, 'return_url', true );
			if ( empty( $return_url ) ) {
				$return_url = SIMPLE_WP_MEMBERSHIP_SITE_HOME_URL;
			}
			SwpmMiscUtils::redirect_to_url( $return_url );
			return;
		}

		// Redirect the user to the registration URL or return URL (or to the homepage if a return URL is not specified for this payment button).
		SwpmMiscUtils::handle_after_payment_redirect( $button_id );
	}

	/**
	 * Details of the payment read from the Stripe charge, added to the IPN data (empty string when not known):
	 * - payment_method_type: 'card', 'bancontact', 'eps'...
	 * - card_country: 2-letter country of the bank that issued the card (cards only);
	 * - payment_fee / payment_fee_currency: the balance transaction's fee, in the currency of the Stripe balance
	 *   (can differ from mc_currency). Read from the expanded charge, no extra API call. Empty when Stripe has not
	 *   created the balance transaction yet (seen with Bancontact and EPS).
	 */
	public static function get_charge_details( $charge ) {
		$details = array(
			'payment_method_type'  => '',
			'card_country'         => '',
			'payment_fee'          => '',
			'payment_fee_currency' => '',
		);

		if ( isset( $charge->payment_method_details->type ) ) {
			$details['payment_method_type'] = $charge->payment_method_details->type;
		}
		if ( isset( $charge->payment_method_details->card->country ) ) {
			$details['card_country'] = strtoupper( $charge->payment_method_details->card->country );
		}

		// The balance transaction is an object only when it was expanded (otherwise just its ID, or empty).
		$bt = isset( $charge->balance_transaction ) ? $charge->balance_transaction : null;
		if ( is_object( $bt ) && isset( $bt->fee ) && ! empty( $bt->currency ) ) {
			$currency            = strtoupper( $bt->currency );
			$zero_cents_currency = unserialize( SIMPLE_WP_MEMBERSHIP_STRIPE_ZERO_CENTS );
			$fee                 = in_array( $currency, $zero_cents_currency, true ) ? $bt->fee : $bt->fee / 100;

			$details['payment_fee']          = round( floatval( $fee ), 2 );
			$details['payment_fee_currency'] = $currency;
		}

		return $details;
	}

}

new SwpmStripeSCABuyNowIpnHandler();
