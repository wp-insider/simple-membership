<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}


class swpm_paypal_ipn_handler { // phpcs:ignore

	public $ipn_log = false;                    // bool: log IPN results to text file?
	public $ipn_log_file;               // filename of the IPN log
	public $ipn_response;               // holds the IPN response from paypal
	public $ipn_data     = array();         // array contains the POST values for IPN
	public $fields       = array();           // array holds the fields to submit to paypal
	public $sandbox_mode = false;
	public $paypal_url = '';
	public $post_string = '';


	public function __construct() {
		$this->paypal_url   = 'https://www.paypal.com/cgi-bin/webscr';
		$this->ipn_log_file = 'ipn_handle_debug_swpm.log';
		$this->ipn_response = '';
	}

	/**
	 * Refund or reversal of a payment: marks the transaction as "Refunded" or "Partially Refunded", and returns the refund
	 * data for the swpm_payment_refunded action (with 'repeat' => true if this refund was already saved).
	 * PayPal Standard only sends the amount of each refund, so they are added up and compared with the amount paid.
	 */
	public function update_refunded_transaction( $gross_total ) {
		$parent_txn_id = isset( $this->ipn_data['parent_txn_id'] ) ? sanitize_text_field( $this->ipn_data['parent_txn_id'] ) : '';
		$txn_db_row    = empty( $parent_txn_id ) ? null : SwpmTransactions::get_transaction_row_by_txn_id( $parent_txn_id, true );
		if ( ! $txn_db_row ) {
			$this->debug_log( 'No transaction record found for the parent transaction ID: ' . $parent_txn_id, true );
		}

		$payment_status  = isset( $this->ipn_data['payment_status'] ) ? $this->ipn_data['payment_status'] : '';
		$customvariables = SwpmTransactions::parse_custom_var( isset( $this->ipn_data['custom'] ) ? $this->ipn_data['custom'] : '' );
		return swpm_save_payment_refund( $txn_db_row, array(
			'gateway'        => 'paypal',
			'txn_id'         => $parent_txn_id,
			'refund_id'      => isset( $this->ipn_data['txn_id'] ) ? sanitize_text_field( $this->ipn_data['txn_id'] ) : '',
			'refund_amount'  => $gross_total,
			'currency'       => isset( $this->ipn_data['mc_currency'] ) ? sanitize_text_field( $this->ipn_data['mc_currency'] ) : '',
			// A reversal (chargeback) takes back the whole payment. Otherwise, the total refunded is compared with the amount paid.
			'is_full_refund' => ( 'Reversed' === $payment_status ) ? true : null,
			'subscr_id'      => isset( $this->ipn_data['subscr_id'] ) ? sanitize_text_field( $this->ipn_data['subscr_id'] ) : '',
			'member_id'      => isset( $customvariables['swpm_id'] ) ? SwpmMemberUtils::get_valid_member_id( $customvariables['swpm_id'] ) : '',
		) );
	}

	public function swpm_validate_and_create_membership() {
		// Check Product Name , Price , Currency , Receivers email ,
		$error_msg = '';

		// Read the IPN and validate
		$gross_total      = (float)$this->ipn_data['mc_gross'];
		$transaction_type = isset($this->ipn_data['txn_type']) ? $this->ipn_data['txn_type'] : '';
		$txn_id           = isset($this->ipn_data['txn_id']) ? (string)$this->ipn_data['txn_id'] : '';
		$payment_status   = isset($this->ipn_data['payment_status']) ? $this->ipn_data['payment_status'] : '';

		// Check payment status
		if ( ! empty( $payment_status ) ) {
			if ( 'Denied' == $payment_status ) {
				$this->debug_log( 'Payment status for this transaction is DENIED. You denied the transaction... most likely a cancellation of an eCheque. Nothing to do here.', false );
				return false;
			}
			if ( 'Canceled_Reversal' === $payment_status ) {
				$this->debug_log( 'This is a dispute closed notification in your favour. The plugin will not do anyting.', false );
				return true;
			}
			if ( 'Completed' !== $payment_status && 'Processed' !== $payment_status && 'Refunded' !== $payment_status && 'Reversed' !== $payment_status ) {
				$error_msg .= 'Funds have not been cleared yet. Transaction will be processed when the funds clear!';
				$this->debug_log( $error_msg, false );
				return false;
			}
		}

		// Check txn type
		if ( 'new_case' === $transaction_type ) {
			$this->debug_log( 'This is a dispute case. Nothing to do here.', true );
			return true;
		}

		//Retrieve the membership level ID from the button's post meta data.
		$button_id = isset( $this->ipn_data['item_number'] ) ? sanitize_text_field($this->ipn_data['item_number']) : '';
		if ( ! SwpmMiscUtils::check_if_valid_payment_btn_cpt_id( $button_id ) ) {
			$this->debug_log( 'Error! Invalid payment button ID received: ' . $button_id . '. Cannot handle this IPN data.', false );
			return false;
		}
		$configured_level_id = get_post_meta( $button_id, 'membership_level_id', true );
		if ( !SwpmUtils::membership_level_id_exists( $configured_level_id ) ) {
			$this->debug_log( 'Error! Could not find a valid membership level for the given item_number/button_id ('.$button_id.'). Cannot handle this IPN.', false);
			return false;
		}

		// Parse the custom variable.
		$custom = urldecode( $this->ipn_data['custom'] );
		$this->ipn_data['custom'] = $custom;
		$customvariables = SwpmTransactions::parse_custom_var( $custom );

		// Validate/verify the subsc_ref value in the custom variable.
		$received_membership_level_id = isset( $customvariables['subsc_ref'] ) ? sanitize_text_field($customvariables['subsc_ref']) : '';
		if ( $received_membership_level_id != $configured_level_id ) {
			$this->debug_log( 'Error: Invalid subsc_ref parameter received! Cannot handle this IPN data.', false );
			return false;
		}

		// Handle refunds
		if ( $gross_total < 0 ) {
			// This is a refund or reversal
			$this->debug_log( 'This is a refund notification. Refund amount: ' . $gross_total, true );
			$refund_data = $this->update_refunded_transaction( $gross_total );
			// For the swpm_deactivate_account_on_refund filter: full or partial, amounts.
			$this->ipn_data['refund_data'] = $refund_data;
			swpm_handle_subsc_cancel_stand_alone( $this->ipn_data, true );
			swpm_trigger_payment_refunded_action( $refund_data );
			return true;
		}
		if ( isset( $this->ipn_data['reason_code'] ) && 'refund' === $this->ipn_data['reason_code'] ) {
			$this->debug_log( 'This is a refund notification. Refund amount: ' . $gross_total, true );
			$refund_data = $this->update_refunded_transaction( $gross_total );
			// For the swpm_deactivate_account_on_refund filter: full or partial, amounts.
			$this->ipn_data['refund_data'] = $refund_data;
			swpm_handle_subsc_cancel_stand_alone( $this->ipn_data, true );
			swpm_trigger_payment_refunded_action( $refund_data );
			return true;
		}

		if ( ( 'subscr_signup' === $transaction_type ) ) {
			$this->debug_log( 'Subscription signup IPN received... (handled by the subscription IPN handler)', true );
			// Code to handle the signup IPN for subscription
			$subsc_ref = $customvariables['subsc_ref'];

			//The subscription terms must match the button. The subscribe form is plain HTML, so the buyer can change them.
			$terms_error = $this->get_subscription_signup_terms_error( $button_id );
			if ( '' !== $terms_error ) {
				$this->debug_log( $terms_error . ' This subscription signup will not be processed.', false );
				return false;
			}

			if ( ! empty( $subsc_ref ) ) {
				$this->debug_log( 'Found a membership level ID. Creating member account...', true );
				$swpm_id = isset($customvariables['swpm_id']) ? SwpmMemberUtils::get_valid_member_id($customvariables['swpm_id']) : '';
				swpm_handle_subsc_signup_stand_alone( $this->ipn_data, $subsc_ref, $this->ipn_data['subscr_id'], $swpm_id );
				// For a new member: save the checkout token of the buyer's browser, so the paid registration link is only shown in it.
				// Only for a member created by this checkout (never for an existing member found by the swpm_id or email).
				if ( ! empty( $this->ipn_data['new_member_created'] ) ) {
					SwpmUtils::save_paid_registration_browser_token( isset( $this->ipn_data['member_id'] ) ? $this->ipn_data['member_id'] : '', isset( $customvariables['swpm_pp_ct'] ) ? $customvariables['swpm_pp_ct'] : '' );
				}

				// Save in the Transactions CPT so there is a 'subscription created' entry for paypal standard subscriptions.
				$pp_std_sub_created_ipn = $this->create_pp_std_sub_created_ipn_data($this->ipn_data);
				//SwpmLog::log_array_data_to_debug($pp_std_sub_created_ipn, true);
				SwpmTransactions::save_txn_record( $pp_std_sub_created_ipn );
			}
			return true;
		} elseif ( ( $transaction_type == 'subscr_cancel' ) || ( $transaction_type == 'subscr_eot' ) || ( $transaction_type == 'subscr_failed' ) ) {
			// Code to handle the IPN for subscription cancellation
			$this->debug_log( 'Subscription cancellation IPN received... (handled by the subscription IPN handler)', true );
			swpm_handle_subsc_cancel_stand_alone( $this->ipn_data );
			return true;
		} else {
			$cart_items = array();
			$this->debug_log( 'Transaction Type: Buy Now/Subscribe', true );
			$item_number = $this->ipn_data['item_number'];
			$item_name   = $this->ipn_data['item_name'];
			$quantity    = $this->ipn_data['quantity'];
			$mc_gross    = $this->ipn_data['mc_gross'];
			$mc_currency = $this->ipn_data['mc_currency'];

			$current_item = array(
				'item_number' => $item_number,
				'item_name'   => $item_name,
				'quantity'    => $quantity,
				'mc_gross'    => $mc_gross,
				'mc_currency' => $mc_currency,
			);

			array_push( $cart_items, $current_item );
		}

        /*** Duplicate IPN check ***/
		// Query the DB to check if we have already processed this transaction or not
        $txn_row = SwpmTransactions::get_transaction_row_by_txn_id($txn_id);
		// And if we have already processed it, do nothing and return true
		if (!empty($txn_row)) {
			$this->debug_log( "This transaction has already been processed (".$txn_id."). Nothing to do here.", true );
			return true;
		}
        /*** End of duplicate IPN check ***/

		$counter = 0;
		foreach ( $cart_items as $current_cart_item ) {
			$cart_item_data_num      = $current_cart_item['item_number'];
			$cart_item_data_name     = trim( $current_cart_item['item_name'] );
			$cart_item_data_quantity = $current_cart_item['quantity'];
			$cart_item_data_total    = $current_cart_item['mc_gross'];
			$cart_item_data_currency = $current_cart_item['mc_currency'];
			if ( empty( $cart_item_data_quantity ) ) {
				$cart_item_data_quantity = 1;
			}
			$this->debug_log( 'Item Number: ' . $cart_item_data_num, true );
			$this->debug_log( 'Item Name: ' . $cart_item_data_name, true );
			$this->debug_log( 'Item Quantity: ' . $cart_item_data_quantity, true );
			$this->debug_log( 'Item Total: ' . $cart_item_data_total, true );
			$this->debug_log( 'Item Currency: ' . $cart_item_data_currency, true );

			// Get the button id
			$pp_hosted_button    = false;
			$button_id           = $cart_item_data_num;// Button id is the item number.

			// Price check
			$check_price = true;
			$msg         = '';
			$msg         = apply_filters( 'swpm_before_price_check_filter', $msg, $current_cart_item );
			if ( ! empty( $msg ) && $msg == 'price-check-override' ) {// This filter allows an extension to do a customized version of price check (if needed)
				$check_price = false;
				$this->debug_log( 'Price and currency check has been overridden by an addon/extension.', true );
			}
			if ( $check_price && ! $pp_hosted_button ) {
				// Check according to buy now payment or subscription payment.
				$button_type = get_post_meta( $button_id, 'button_type', true );
				if ( $button_type == 'pp_buy_now' ) {// This is a PayPal buy now type button
					$expected_amount = ( get_post_meta( $button_id, 'payment_amount', true ) ) * $cart_item_data_quantity;
					$expected_amount = round( $expected_amount, 2 );
					$expected_amount = apply_filters( 'swpm_payment_amount_filter', $expected_amount, $button_id );
					$received_amount = $cart_item_data_total;

                                        if ( $received_amount < $expected_amount ) {
                                                // Error! amount received is less than expected. This is invalid.
                                                $this->debug_log( 'Expected amount: ' . $expected_amount, true );
                                                $this->debug_log( 'Received amount: ' . $received_amount, true );
                                                $this->debug_log( 'Price check failed. Amount received is less than the amount expected. This payment will not be processed.', false );
                                                return false;
                                        }

				} elseif ( $button_type == 'pp_subscription' ) {// This is a PayPal subscription type button
                                        //This is a "subscr_payment" type payment notification. The "subscr_signup" type gets handled before.
                                        $trial_billing_cycle = get_post_meta( $button_id, 'trial_billing_cycle', true );
					$trial_billing_amount = get_post_meta( $button_id, 'trial_billing_amount', true );
					$billing_amount = get_post_meta( $button_id, 'billing_amount', true );

                                        if ( empty( $trial_billing_cycle ) ){
                                            //No trial billing. Check main billing amount. Only need to check "mc_gross" which should cointain the "amount3" value.
                                            $this->debug_log( 'Trial billing is not enabled for this button.', true );
                                            $expected_amount = round( $billing_amount, 2 );

                                        } else {
                                            //Trial billing is specified for this button
                                            $this->debug_log( 'Trial billing is enabled for this button.', true );
                                            if ( swpm_is_paypal_recurring_payment($this->ipn_data) ){
                                                //This is a recurring payment of a subscription.
                                                $expected_amount = round( $billing_amount, 2 );
                                            } else {
                                                //This is a trial payment of a subscription
                                                $expected_amount = round( $trial_billing_amount, 2 );
                                            }

                                        }
					$received_amount = $cart_item_data_total;

                                        if ( $received_amount < $expected_amount ) {
                                                // Error! amount received is less than expected. This is invalid.
                                                $this->debug_log( 'Expected amount: ' . $expected_amount, true );
                                                $this->debug_log( 'Received amount: ' . $received_amount, true );
                                                $this->debug_log( 'Price check failed. Amount received is less than the amount expected. This payment will not be processed.', false );
                                                return false;
                                        }

				} else {
					$this->debug_log( 'Error! Unexpected button type: ' . $button_type, false );
					return false;
				}

				// Currency check: the amount is only meaningful in the button's currency (for example, 49 JPY is not 49 USD).
				$expected_currency = (string) get_post_meta( $button_id, 'payment_currency', true );
				if ( '' !== $expected_currency && strtoupper( (string) $cart_item_data_currency ) !== strtoupper( $expected_currency ) ) {
					$this->debug_log( 'Expected currency: ' . $expected_currency, true );
					$this->debug_log( 'Received currency: ' . $cart_item_data_currency, true );
					$this->debug_log( 'Currency check failed. The payment is not in the currency of the button. This payment will not be processed.', false );
					return false;
				}
			}

			// *** Handle Membership Payment ***
			// --------------------------------------------------------------------------------------
			// ========= Need to find the (level ID) in the custom variable ============
			$subsc_ref = $customvariables['subsc_ref'];// Membership level ID
			$this->debug_log( 'Membership payment paid for membership level ID: ' . $subsc_ref, true );
			if ( ! empty( $subsc_ref ) ) {
				$swpm_id = '';
				if ( isset( $customvariables['swpm_id'] ) ) {
					$swpm_id = SwpmMemberUtils::get_valid_member_id( $customvariables['swpm_id'] );
				}
				if ( $transaction_type == 'web_accept' ) {
					$this->debug_log( 'Transaction type: web_accept. Creating member account...', true );
					swpm_handle_subsc_signup_stand_alone( $this->ipn_data, $subsc_ref, $this->ipn_data['txn_id'], $swpm_id );
					// For a new member: save the checkout token of the buyer's browser, so the paid registration link is only shown in it.
					// Only for a member created by this checkout (never for an existing member found by the swpm_id or email).
					if ( ! empty( $this->ipn_data['new_member_created'] ) ) {
						SwpmUtils::save_paid_registration_browser_token( isset( $this->ipn_data['member_id'] ) ? $this->ipn_data['member_id'] : '', isset( $customvariables['swpm_pp_ct'] ) ? $customvariables['swpm_pp_ct'] : '' );
					}
				} elseif ( $transaction_type == 'subscr_payment' ) {
					$this->debug_log( 'Transaction type: subscr_payment. Checking if the member profile needed to be updated', true );
					swpm_update_member_subscription_start_date_if_applicable( $this->ipn_data );
				}
			} else {
				$this->debug_log( 'Membership level ID is missing in the payment notification! Cannot process this notification.', false );
			}
			// == End of Membership payment handling ==
			$counter++;
		}

		/*** Do Post payment operation and cleanup */
		// Save the transaction data
		$this->debug_log( 'Saving transaction data to the database table.', true );
		$this->ipn_data['gateway'] = 'paypal';
		$this->ipn_data['payment_button_id'] = $button_id;
		$this->ipn_data['status']  = $this->ipn_data['payment_status'];

		// If the value ipn_data['ip'] is empty, try to detect the customer IP address using the variable custom['user_ip']
		if (empty($this->ipn_data['ip']) && filter_var($customvariables['user_ip'], FILTER_VALIDATE_IP)) {
			$this->ipn_data['ip'] = $customvariables['user_ip'];
		}

		SwpmTransactions::save_txn_record( $this->ipn_data, $cart_items );
		$this->debug_log( 'Transaction data saved.', true );

		// Trigger the PayPal IPN processed action hook (so other plugins can can listen for this event).
		do_action( 'swpm_paypal_ipn_processed', $this->ipn_data );

		do_action( 'swpm_payment_ipn_processed', $this->ipn_data );

		return true;
	}

	/**
	 * Compares the terms of a subscription signup (txn_type=subscr_signup) with the button: the currency, the regular amount,
	 * the billing period, the number of payments and the trial. The subscribe form is plain HTML, so a buyer can change these
	 * before PayPal gets the form (for example 0.01 a month, or a free trial added). The member is created at signup, before any
	 * payment, so the signup itself must match the button.
	 *
	 * @return string An error message, or an empty string when the signup matches the button.
	 */
	private function get_subscription_signup_terms_error( $button_id ) {
		$ipn = $this->ipn_data;
		$regular_amount = isset( $ipn['mc_amount3'] ) ? $ipn['mc_amount3'] : ( isset( $ipn['amount3'] ) ? $ipn['amount3'] : '' );

		// The same filter as the payment price check: an addon can do its own check (for example, for a discount).
		$signup_item = array(
			'item_number' => isset( $ipn['item_number'] ) ? $ipn['item_number'] : '',
			'item_name'   => isset( $ipn['item_name'] ) ? $ipn['item_name'] : '',
			'quantity'    => 1,
			'mc_gross'    => $regular_amount,
			'mc_currency' => isset( $ipn['mc_currency'] ) ? $ipn['mc_currency'] : '',
			'txn_type'    => 'subscr_signup',
		);
		$msg = apply_filters( 'swpm_before_price_check_filter', '', $signup_item );
		if ( 'price-check-override' === $msg ) {
			$this->debug_log( 'Subscription terms check has been overridden by an addon/extension.', true );
			return '';
		}

		if ( 'pp_subscription' !== get_post_meta( $button_id, 'button_type', true ) ) {
			return 'Subscription terms check failed. The button is not a PayPal subscription button.';
		}

		// Currency.
		$expected_currency = (string) get_post_meta( $button_id, 'payment_currency', true );
		$currency = isset( $ipn['mc_currency'] ) ? (string) $ipn['mc_currency'] : '';
		if ( '' !== $expected_currency && strtoupper( $currency ) !== strtoupper( $expected_currency ) ) {
			return 'Subscription terms check failed. Currency expected: ' . $expected_currency . ', received: ' . $currency . '.';
		}

		// The regular amount.
		$expected_amount = round( (float) get_post_meta( $button_id, 'billing_amount', true ), 2 );
		if ( '' === (string) $regular_amount || round( (float) $regular_amount, 2 ) < $expected_amount ) {
			return 'Subscription terms check failed. Amount expected: ' . $expected_amount . ', received: ' . $regular_amount . '.';
		}

		// The billing period (example: "1 M").
		$expected_period = self::paypal_period_value( get_post_meta( $button_id, 'billing_cycle', true ), get_post_meta( $button_id, 'billing_cycle_term', true ) );
		$period = self::paypal_period_value( isset( $ipn['period3'] ) ? $ipn['period3'] : '' );
		if ( $period !== $expected_period ) {
			return 'Subscription terms check failed. Billing period expected: ' . $expected_period . ', received: ' . $period . '.';
		}

		// The number of payments. The button sends it only for more than one payment (see paypal_button_shortcode_view.php).
		$billing_cycle_count = (int) get_post_meta( $button_id, 'billing_cycle_count', true );
		$expected_recur_times = $billing_cycle_count > 1 ? (string) $billing_cycle_count : '';
		$recur_times = isset( $ipn['recur_times'] ) ? trim( (string) $ipn['recur_times'] ) : '';
		if ( '0' === $recur_times ) {
			$recur_times = '';
		}
		if ( $recur_times !== $expected_recur_times ) {
			return 'Subscription terms check failed. Number of payments expected: ' . $expected_recur_times . ', received: ' . $recur_times . '.';
		}

		// The trial: none if the button has none; otherwise the same period and at least the trial amount.
		$trial_period = self::paypal_period_value( isset( $ipn['period1'] ) ? $ipn['period1'] : '' );
		$trial_billing_cycle = get_post_meta( $button_id, 'trial_billing_cycle', true );
		if ( empty( $trial_billing_cycle ) ) {
			if ( '' !== $trial_period ) {
				return 'Subscription terms check failed. The button has no trial, received a trial of ' . $trial_period . '.';
			}
		} else {
			$expected_trial_period = self::paypal_period_value( $trial_billing_cycle, get_post_meta( $button_id, 'trial_billing_cycle_term', true ) );
			if ( $trial_period !== $expected_trial_period ) {
				return 'Subscription terms check failed. Trial period expected: ' . $expected_trial_period . ', received: ' . $trial_period . '.';
			}
			$trial_amount = isset( $ipn['mc_amount1'] ) ? $ipn['mc_amount1'] : ( isset( $ipn['amount1'] ) ? $ipn['amount1'] : '' );
			$expected_trial_amount = round( (float) get_post_meta( $button_id, 'trial_billing_amount', true ), 2 );
			if ( '' === (string) $trial_amount || round( (float) $trial_amount, 2 ) < $expected_trial_amount ) {
				return 'Subscription terms check failed. Trial amount expected: ' . $expected_trial_amount . ', received: ' . $trial_amount . '.';
			}
		}

		return '';
	}

	/**
	 * A PayPal billing period in one format ("<number> <unit>", example "1 M"), from the IPN value ("1 M") or from the button's
	 * cycle and term ("1", "M"). Empty when there is no period.
	 */
	private static function paypal_period_value( $value, $term = null ) {
		if ( null !== $term ) {
			$value = trim( (string) $value ) . ' ' . trim( (string) $term );
		}
		$value = strtoupper( trim( preg_replace( '/\s+/', ' ', (string) $value ) ) );
		return $value;
	}

	/**
	 * Create the IPN data array for a subscription created type notification so it can be used in the save txn function.
	 */
	public function create_pp_std_sub_created_ipn_data($incoming_ipn_data){
		//Note: the save_txn_record function will get the user_ip, membership_level, member_id from the custom field data so no need to set them here.

		$sub_created_ipn_data = array();

		//Set the gateway and txn_type values.
		$sub_created_ipn_data['gateway'] = 'paypal_std_sub_checkout';
		$sub_created_ipn_data['txn_type'] = 'pp_std_subscription_new';//Can be used to find sub-created type transactions.
		
		//This is used to show the 'subscription created' status in the payments menu.
		$sub_created_ipn_data['status'] = __('subscription created', 'simple-membership');

		//The transaction ID is not available in the create/activate subscription response. So we will use the subsciption ID with a prefix here.
		$sub_created_ipn_data['txn_id'] = 'ppstd-sub-' . $incoming_ipn_data['subscr_id'];//For subscription create, the txn_id is the subscr_id with a prefix.
		$sub_created_ipn_data['subscr_id'] = $incoming_ipn_data['subscr_id'];	

		//Custom field data.
		$sub_created_ipn_data['custom'] = isset($incoming_ipn_data['custom']) ? $incoming_ipn_data['custom'] : '';
		//$customvariables = SwpmTransactions::parse_custom_var( $sub_created_ipn_data['custom']);

		//The 'item_number' contains the payment button id. This will save the button ID (in the save_txn_record function) in the swpm_transactions CPT.
		$sub_created_ipn_data['payment_button_id'] = isset($incoming_ipn_data['item_number']) ? $incoming_ipn_data['item_number'] : '';

		//If the subscription is for live mode or sandbox mode. We will use this to set the 'is_live' flag in the swpm_transactions CPT.
		$settings = SwpmSettings::get_instance();
		$sandbox_enabled = $settings->get_value( 'enable-sandbox-testing' );
		$sub_created_ipn_data['is_live'] = empty($sandbox_enabled) ? 'yes' : 'no';//We need to save the environment (live or sandbox) of the subscription.

		//Amount and currency.
		if(isset($incoming_ipn_data['amount1'])){
			$sub_created_ipn_data['mc_gross'] = $incoming_ipn_data['amount1'];
			$sub_created_ipn_data['is_trial_txn'] = 'yes';
			//The price of the trial ('0.00' for a free trial). Saved on the subscription agreement record.
			$sub_created_ipn_data['trial_amount'] = $incoming_ipn_data['amount1'];
		}else{
			$sub_created_ipn_data['mc_gross'] = isset($incoming_ipn_data['amount3']) ? $incoming_ipn_data['amount3'] : 0;
			//No trial, unless PayPal sent other trial fields (then it stays unknown).
			if ( ! isset( $incoming_ipn_data['mc_amount1'] ) && ! isset( $incoming_ipn_data['period1'] ) ) {
				$sub_created_ipn_data['is_trial_txn'] = 'no';
			}
		}
		$sub_created_ipn_data['mc_currency'] = isset($incoming_ipn_data['mc_currency']) ? $incoming_ipn_data['mc_currency'] : '';
		$sub_created_ipn_data['quantity'] = 1;

		// customer info.
		$sub_created_ipn_data['first_name'] = isset($incoming_ipn_data['first_name']) ? $incoming_ipn_data['first_name'] : '';
		$sub_created_ipn_data['last_name'] = isset($incoming_ipn_data['last_name']) ? $incoming_ipn_data['last_name'] : '';
		$sub_created_ipn_data['payer_email'] = isset($incoming_ipn_data['payer_email']) ? $incoming_ipn_data['payer_email'] : '';

		$sub_created_ipn_data['address_street'] = isset($incoming_ipn_data['address_street']) ? $incoming_ipn_data['address_street'] : '';
		$sub_created_ipn_data['address_city'] = isset($incoming_ipn_data['address_city']) ? $incoming_ipn_data['address_city'] : '';
		$sub_created_ipn_data['address_state'] = isset($incoming_ipn_data['address_state']) ? $incoming_ipn_data['address_state'] : '';
		$sub_created_ipn_data['address_zip'] = isset($incoming_ipn_data['address_zip']) ? $incoming_ipn_data['address_zip'] : '';
		$sub_created_ipn_data['address_country'] = isset($incoming_ipn_data['address_country']) ? $incoming_ipn_data['address_country'] : '';

		//Other data (not so important)
		$sub_created_ipn_data['item_number'] = isset($incoming_ipn_data['item_number']) ? $incoming_ipn_data['item_number'] : '';
		$sub_created_ipn_data['item_name'] = isset($incoming_ipn_data['item_name']) ? $incoming_ipn_data['item_name'] : '';

		return $sub_created_ipn_data;
	}

	public function swpm_validate_ipn() {
		// Generate the post string from the _POST vars aswell as load the _POST vars into an arry
		$post_string = '';
		foreach ( $_POST as $field => $value ) {
			$this->ipn_data[ "$field" ] = $value;
			$post_string               .= $field . '=' . urlencode( stripslashes( $value ) ) . '&';
		}

		$this->post_string = $post_string;
		$this->debug_log( 'Post string : ' . $this->post_string, true );

		// IPN validation check
		if ( $this->validate_ipn_using_remote_post() ) {
			// We can also use an alternative validation using the validate_ipn_using_curl() function
			return true;
		} else {
			return false;
		}

	}

	public function validate_ipn_using_remote_post() {
		$this->debug_log( 'Checking if PayPal IPN response is valid', true );

		// Get received values from post data
		$validate_ipn  = array( 'cmd' => '_notify-validate' );
		$validate_ipn += wp_unslash( $_POST );

		$receiver_email = isset( $_POST['receiver_email'] ) ? sanitize_email($_POST['receiver_email']) : '';
		$button_id = isset( $_POST['item_number'] ) ? sanitize_text_field($_POST['item_number']) : '';
		if (empty($button_id) ){
			$this->debug_log( 'Error: Empty item number received! Cannot handle this IPN data.', false );
			return false;
		}

		if ( ! SwpmMiscUtils::check_if_valid_payment_btn_cpt_id( $button_id ) ) {
			$this->debug_log( 'Error: Invalid payment button ID received: ' . $button_id . '. Cannot handle this IPN data.', false );
			return false;
		}

		$configured_paypal_email = get_post_meta($button_id, 'paypal_email', true);;

		// Check if paypal receiver email mismatch.
		if ($receiver_email !== $configured_paypal_email) {
			$this->debug_log( 'Error: PayPal receiver email mismatch! Cannot handle this IPN data.', false );
			return false;
		}

		// Send back post vars to paypal
		$params = array(
			'body'        => $validate_ipn,
			'timeout'     => 60,
			'httpversion' => '1.1',
			'compress'    => false,
			'decompress'  => false,
			'user-agent'  => 'Simple Membership Plugin',
		);

		// Post back to get a response.
		$connection_url = $this->sandbox_mode ? 'https://www.sandbox.paypal.com/cgi-bin/webscr' : 'https://www.paypal.com/cgi-bin/webscr';
		$this->debug_log( 'Connecting to: ' . $connection_url, true );
		$response = wp_safe_remote_post( $connection_url, $params );

		// The following two lines can be used for debugging
		// $this->debug_log( 'IPN Request: ' . print_r( $params, true ) , true);
		// $this->debug_log( 'IPN Response: ' . print_r( $response, true ), true);

		// Check to see if the request was valid.
		if ( ! is_wp_error( $response ) && strstr( $response['body'], 'VERIFIED' ) ) {
			$this->debug_log( 'IPN successfully verified.', true );
			return true;
		}

		// Invalid IPN transaction. Check the log for details.
		$this->debug_log( 'IPN validation failed.', false );
		if ( is_wp_error( $response ) ) {
			$this->debug_log( 'Error response: ' . $response->get_error_message(), false );
		}
		return false;
	}

	public function debug_log( $message, $success, $end = false ) {
		SwpmLog::log_simple_debug( $message, $success, $end );
	}
}

// Start of IPN handling (script execution)

$ipn_handler_instance = new swpm_paypal_ipn_handler();

$settings      = SwpmSettings::get_instance();
$debug_enabled = $settings->get_value( 'enable-debug' );
if ( ! empty( $debug_enabled ) ) {
	$debug_log = 'log.txt'; // Debug log file name
	echo esc_html( sprintf( 'Debug logging is enabled. Check the %s file for debug output.', $debug_log ) );
	$ipn_handler_instance->ipn_log      = true;
	$ipn_handler_instance->ipn_log_file = $debug_log;
	if ( empty( $_POST ) ) {
			$ipn_handler_instance->debug_log( 'This debug line was generated because you entered the URL of the ipn handling script in the browser.', true, true );
			exit;
	}
}

$sandbox_enabled = $settings->get_value( 'enable-sandbox-testing' );
if ( ! empty( $sandbox_enabled ) ) {
	$ipn_handler_instance->paypal_url   = 'https://www.sandbox.paypal.com/cgi-bin/webscr';
	$ipn_handler_instance->sandbox_mode = true;
}

$ipn_handler_instance->debug_log( 'Paypal Class Initiated by ' . $_SERVER['REMOTE_ADDR'], true );

// Validate the IPN
if ( $ipn_handler_instance->swpm_validate_ipn() ) {
	$ipn_handler_instance->debug_log( 'Creating product Information to send.', true );

	if ( ! $ipn_handler_instance->swpm_validate_and_create_membership() ) {
		$ipn_handler_instance->debug_log( 'IPN product validation failed.', false );
	}
}
$ipn_handler_instance->debug_log( 'Paypal class finished.', true, true );
