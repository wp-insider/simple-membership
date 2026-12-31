<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* 
* Note: We are passing the $ipn_data parameter by reference because we try to add the 'member_id' value to it (from our search or when we insert a new record).
* This is helpful to save the member_id reference in save transaction function later. 
*/
function swpm_handle_subsc_signup_stand_alone( &$ipn_data, $subsc_ref, $unique_ref, $swpm_id = '' ) {
	global $wpdb;
	$settings         = SwpmSettings::get_instance();
	$membership_level = $subsc_ref;

	if ( isset( $ipn_data['subscr_id'] ) && ! empty( $ipn_data['subscr_id'] ) ) {
		$subscr_id = $ipn_data['subscr_id'];
	} else {
		$subscr_id = $unique_ref;
	}

	$ipn_data['custom'] = isset( $ipn_data['custom'] ) ? $ipn_data['custom'] : ''; // Make sure the custom field is set. (It should be set by the payment gateway.
	swpm_debug_log_subsc( 'swpm_handle_subsc_signup_stand_alone(). Custom value: ' . $ipn_data['custom'] . ', Unique reference: ' . $unique_ref, true );
	parse_str( $ipn_data['custom'], $custom_vars );

	//Only a valid member ID is used (it can come from the custom field, which the buyer's browser sends). An invalid value is ignored.
	//Known behavior (by design): the member ID is not tied to the logged-in member on the server. A buyer who changes it to another
	//member's ID applies their own payment to that member's account (renewal or level change). The buyer gains nothing from it, and
	//the payment record shows which member it was applied to. If the ID is valid but the member account was deleted, the payment is
	//recorded but no member account is updated (no fallback to the email lookup).
	$given_swpm_id = $swpm_id;
	$swpm_id       = SwpmMemberUtils::get_valid_member_id( $swpm_id );
	if ( empty( $swpm_id ) && ! empty( $given_swpm_id ) ) {
		swpm_debug_log_subsc( 'The member ID in the payment data is not valid. It is ignored, the member account is looked up by the email or the reference.', false );
	}

	if ( empty( $swpm_id ) ) {
		// Lets try to find an existing user profile for this payment.
		$email = $ipn_data['payer_email'];
		$query_db = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE email = %s", $email ), OBJECT ); // db call ok; no-cache ok.
		if ( ! $query_db ) { // try to retrieve the member details based on the unique_ref.
			swpm_debug_log_subsc( 'Could not find any record using the given email address (' . $email . '). Attempting to query database using the unique reference: ' . $unique_ref, true );
			if ( ! empty( $unique_ref ) ) {
				$query_db = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE subscr_id = %s", $unique_ref ), OBJECT ); // db call ok; no-cache ok.
				if ( $query_db ) {
					$swpm_id = $query_db->member_id;
					swpm_debug_log_subsc( 'Found a match in the member database using unique reference. Member ID: ' . $swpm_id, true );
				} else {
					swpm_debug_log_subsc( 'Did not find a match for an existing member profile for the given reference. This must be a new payment from a new member.', true );
				}
			} else {
				swpm_debug_log_subsc( 'Unique reference is missing in the notification so we have to assume that this is not a payment for an existing member.', true );
			}
		} else {
			$swpm_id = $query_db->member_id;
			swpm_debug_log_subsc( 'Found a match in the member database. Member ID: ' . $swpm_id, true );
		}
	}

	if ( ! empty( $swpm_id ) ) {
		// This is payment from an existing member/user. Update the existing member account.
		swpm_debug_log_subsc( 'Modifying the existing membership profile... Member ID: ' . $swpm_id, true );

		//Add the member ID value to the $ipn_data (pass by reference will ensure that we will have it available in our save transaction function).
		$ipn_data['member_id'] = $swpm_id;

		// Upgrade the member account.
		$account_state = 'active'; // This is renewal or upgrade of a previously active account. So the status should be set to active.

		$resultset = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE member_id = %d", $swpm_id ), OBJECT );
		if ( ! $resultset ) {
			swpm_debug_log_subsc( 'ERROR! Could not find a member account record for the given Member ID: ' . $swpm_id, false );
			return;
		}
		$old_membership_level = $resultset->membership_level;
		$old_account_state = $resultset->account_state;

		// If the payment is for the same/existing membership level, then this is a renewal. Refresh the start date as appropriate.
		$args = array(
			'swpm_id'              => $swpm_id,
			'membership_level'     => $membership_level,
			'old_membership_level' => $old_membership_level,
			'old_account_state'    => $old_account_state
		);
		$subscription_starts = SwpmMemberUtils::calculate_access_start_date_for_account_update( $args );
		$subscription_starts = apply_filters( 'swpm_account_update_subscription_starts', $subscription_starts, $args );
		swpm_debug_log_subsc( 'Setting access starts date value to: ' . $subscription_starts . '. Existing account status value: ' . $old_account_state, true );

		// Check whether it is an account upgrade or renew event.
		$level_update_type = SwpmMemberUtils::get_membership_level_update_type($args);
		if ( $level_update_type == 'upgrade') {
			// This is an account upgrade event.
			swpm_debug_log_subsc( 'Updating the current membership level (' . $old_membership_level . ') of this member to the newly paid level (' . $membership_level . ')', true );
		} else {
			// This is an account renew event.
			swpm_debug_log_subsc( 'Renewing the existing level of the member. Membership level: ' . $old_membership_level, true );
		}

		// Set account status to active, update level to the newly paid level, update access start date, update subsriber ID (if applicable).
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}swpm_members_tbl SET account_state=%s, membership_level=%d,subscription_starts=%s,subscr_id=%s WHERE member_id=%d",
				$account_state,
				$membership_level,
				$subscription_starts,
				$subscr_id,
				$swpm_id
			)
		);

		// Trigger level changed/updated action hook.
		do_action(
			'swpm_membership_level_changed',
			array(
				'member_id'  => $swpm_id,
				'from_level' => $old_membership_level,
				'to_level'   => $membership_level,
			)
		);

		//Trigger the account status refreshed action hook.
		do_action(
			'swpm_account_status_refreshed',
			array(
				'member_id' => $swpm_id,
				'from'      => $old_account_state,
				'to'        => $account_state,
			)
		);

		//A new payment restores the level's default WP role, if the level uses the "WordPress Role After Expiry" option.
		SwpmMemberUtils::restore_level_role( $swpm_id );


		$email   = $ipn_data['payer_email'];
		$from_address = $settings->get_value( 'email-from' );
		$headers         = 'From: ' . $from_address . "\r\n";
		$additional_args = array();

		if ($level_update_type == 'upgrade'){
			// It is an account upgrade/update event.
			do_action( 'swpm_ipn_account_upgrade_event', $swpm_id, $ipn_data ); // Hook for account upgrade event.

			if ( $settings->get_value( 'disable-email-after-upgrade' ) ) {
				swpm_debug_log_subsc( 'The disable upgrade email settings is checked. No account upgrade/update email will be sent.', true );
				//Nothing to do.
			} else {
				// Set Email details for the account upgrade notification.
				$subject = $settings->get_value( 'upgrade-complete-mail-subject' );
				if ( empty( $subject ) ) {
					$subject = 'Member Account Upgraded';
				}
				$body = $settings->get_value( 'upgrade-complete-mail-body' );
				if ( empty( $body ) ) {
					$body = 'Your account has been upgraded successfully';
				}

				$email_body = SwpmMiscUtils::replace_dynamic_tags( $body, $swpm_id, $additional_args );

				$subject    = apply_filters( 'swpm_email_upgrade_complete_subject', $subject );
				$email_body = apply_filters( 'swpm_email_upgrade_complete_body', $email_body );

				SwpmMiscUtils::mail( $email, $subject, $email_body, $headers );
				swpm_debug_log_subsc( 'Member upgrade/update completion email successfully sent to: ' . $email, true );
			}
		} else {
			// It is an account renew event.
			do_action( 'swpm_ipn_account_renewal_event', $swpm_id, $ipn_data ); // Hook for account renewal event.

			if ( $settings->get_value( 'disable-email-after-renew' ) ) {
				swpm_debug_log_subsc( 'The disable renew email settings is checked. No account renewal email will be sent.', true );
				//Nothing to do.
			} else {
				// Set Email details for the account renew notification.
				$subject = $settings->get_value( 'renew-complete-mail-subject' );
				if ( empty( $subject ) ) {
					$subject = 'Member Account Renewed';
				}
				$body = $settings->get_value( 'renew-complete-mail-body' );
				if ( empty( $body ) ) {
					$body = 'Your account has been renewed successfully';
				}

				$email_body = SwpmMiscUtils::replace_dynamic_tags( $body, $swpm_id, $additional_args );

				$subject    = apply_filters( 'swpm_email_renew_complete_subject', $subject );
				$email_body = apply_filters( 'swpm_email_renew_complete_body', $email_body );

				SwpmMiscUtils::mail( $email, $subject, $email_body, $headers );
				swpm_debug_log_subsc( 'Member account renewal completion email successfully sent to: ' . $email, true );
			}
		}

		// End of existing user account upgrade/update/renewal process.
	} else {
		// Create a new member account for this payment.
		$default_account_status = $settings->get_value( 'default-account-status-after-payment', 'active' );
		if ( empty( $default_account_status ) ) {
			//The setting can be saved as an empty value (get_value() only uses the default when the setting is missing).
			$default_account_status = 'active';
		}

		$data = array();
		$data['user_name'] = '';
		$data['password']  = '';

		$data['first_name']       = $ipn_data['first_name'];
		$data['last_name']        = $ipn_data['last_name'];
		$data['email']            = $ipn_data['payer_email'];
		$data['membership_level'] = $membership_level;
		$data['subscr_id']        = $subscr_id;

		$data['gender']                = 'not specified';
		$data['address_street']        = $ipn_data['address_street'];
		$data['address_city']          = $ipn_data['address_city'];
		$data['address_state']         = $ipn_data['address_state'];
		$data['address_zipcode']       = isset( $ipn_data['address_zip'] ) ? $ipn_data['address_zip'] : '';
		$data['country']               = isset( $ipn_data['address_country'] ) ? $ipn_data['address_country'] : '';
		$data['member_since']          = $data['subscription_starts'] = $data['last_accessed'] = SwpmUtils::get_current_date_in_wp_zone();
		$data['account_state']         = $default_account_status;
		//The registration code of the paid registration link: random (not based on the time, so it can't be guessed).
		//Same format as before (32 lowercase hexadecimal characters).
		$data['reg_code']              = bin2hex( random_bytes( 16 ) );
		$data['referrer']              = $data['txn_id'] = '';
		$data['last_accessed_from_ip'] = isset( $custom_vars['user_ip'] ) ? $custom_vars['user_ip'] : ''; // Save the users IP address.

		swpm_debug_log_subsc( 'Creating new member account. Membership level ID: ' . $membership_level . ', Subscriber ID value: ' . $data['subscr_id'], true );

		$data = array_filter( $data ); // Remove any null values.
		$wpdb->insert( "{$wpdb->prefix}swpm_members_tbl", $data ); // Create the member record.
		$member_id = $wpdb->insert_id;
		if ( empty( $member_id ) ) {
			swpm_debug_log_subsc( 'Error! Failed to insert a new member record to the database. This request will fail.', false );
			return;
		}

		//Add the member ID value to the $ipn_data (pass by reference will ensure that we will have it available in our save transaction function).
		$ipn_data['member_id'] = $member_id;
		//This checkout created the member (not an existing member found by the swpm_id, email or reference). Only then the paying browser gets the paid registration link proof.
		$ipn_data['new_member_created'] = true;

		//Create the signup/registration complete URL for the paid membership.
		$rego_page_url = $settings->get_value( 'registration-page-url' );
		$reg_url = add_query_arg(
			array(
				'member_id' => $member_id,
				'code' => $data['reg_code'],
			),
			$rego_page_url
		);		
		swpm_debug_log_subsc( 'Member signup URL: ' . $reg_url, true );

		$subject = $settings->get_value( 'reg-prompt-complete-mail-subject' );
		if ( empty( $subject ) ) {
			$subject = 'Please complete your registration';
		}
		$body = $settings->get_value( 'reg-prompt-complete-mail-body' );
		if ( empty( $body ) ) {
			$body = "Please use the following link to complete your registration. \n {reg_link}";
		}
		$from_address = $settings->get_value( 'email-from' );
		$body = html_entity_decode( $body );

		$additional_args = array( 'reg_link' => $reg_url );
		$email_body = SwpmMiscUtils::replace_dynamic_tags( $body, $member_id, $additional_args );
		$headers = 'From: ' . $from_address . "\r\n";

		//Trigger filter hooks for prompt to complete email subject and body.
		$subject = apply_filters( 'swpm_email_complete_registration_subject', $subject );
		$email_body = apply_filters( 'swpm_email_complete_registration_body', $email_body );//Old filter hook for backward compatibility.
		$email_body = apply_filters( 'swpm_email_prompt_to_complete_registration_body', $email_body );//The new filter hook.

		if ( empty( $email_body ) ) {
			swpm_debug_log_subsc( 'Notice: Member signup (prompt to complete registration) email body has been set empty via the filter hook. No email will be sent.', true );
		} else {
			SwpmMiscUtils::mail( $email, $subject, $email_body, $headers );
			swpm_debug_log_subsc( 'Member signup (prompt to complete registration) email successfully sent to: ' . $email, true );
		}
		// End of new user account creation process.
	}

}

/*
 * Returns the type of the refunded payment: 'one_time' or 'subscription'.
 * 1) Uses the 'refund_payment_type' value if the caller (gateway handler) has set it.
 * 2) Otherwise, checks the original transaction record (found using the parent transaction ID).
 * 3) Otherwise, uses the subscription ID in the refund data.
 * A payment is considered a subscription payment when its subscr_id is present and different from the transaction ID (one-time payments use the transaction ID as the subscr_id).
 */
function swpm_get_refund_payment_type( $ipn_data ) {
	if ( isset( $ipn_data['refund_payment_type'] ) && in_array( $ipn_data['refund_payment_type'], array( 'one_time', 'subscription' ), true ) ) {
		return $ipn_data['refund_payment_type'];
	}

	$parent_txn_id = isset( $ipn_data['parent_txn_id'] ) ? (string) $ipn_data['parent_txn_id'] : '';
	if ( $parent_txn_id !== '' ) {
		$txn_db_row = SwpmTransactions::get_transaction_row_by_txn_id( $parent_txn_id, true );
		if ( $txn_db_row ) {
			$txn_subscr_id = isset( $txn_db_row->subscr_id ) ? (string) $txn_db_row->subscr_id : '';
			return ( $txn_subscr_id !== '' && $txn_subscr_id !== $parent_txn_id ) ? 'subscription' : 'one_time';
		}
	}

	$subscr_id = isset( $ipn_data['subscr_id'] ) ? (string) $ipn_data['subscr_id'] : '';
	return ( $subscr_id !== '' && $subscr_id !== $parent_txn_id ) ? 'subscription' : 'one_time';
}

/*
 * Checks if the member account should be deactivated for this refund (based on the refund settings in the payment settings menu).
 * By default, the member account is deactivated when a payment is refunded.
 */
function swpm_should_deactivate_account_on_refund( $member_id, $ipn_data ) {
	$refund_payment_type = swpm_get_refund_payment_type( $ipn_data );
	$setting_key = ( $refund_payment_type === 'subscription' ) ? 'disable-deactivation-on-subscription-refund' : 'disable-deactivation-on-one-time-refund';
	$deactivate = empty( SwpmSettings::get_instance()->get_value( $setting_key ) );

	// Allow sites to apply their own refund policy. Example: deactivate only on a full refund.
	// $ipn_data['refund_data'] has the refund data when known (the swpm_payment_refunded array, plus 'repeat' => true for
	// a repeated notification).
	$deactivate = apply_filters( 'swpm_deactivate_account_on_refund', $deactivate, $member_id, $ipn_data, $refund_payment_type );

	if ( ! $deactivate ) {
		swpm_debug_log_subsc( 'Refund recorded. The member account was not deactivated due to the refund settings. Refund payment type: ' . $refund_payment_type . ', Member ID: ' . $member_id, true );
	}
	return $deactivate;
}

/*
 * Marks a refunded transaction as "Refunded" (full refund) or "Partially Refunded".
 * A transaction already marked "Refunded" is not set back to "Partially Refunded" (notifications can arrive out of order).
 */
function swpm_update_refunded_transaction_status( $txn_db_row, $is_full_refund ) {
	if ( ! $is_full_refund && isset( $txn_db_row->status ) && strtolower( $txn_db_row->status ) === 'refunded' ) {
		swpm_debug_log_subsc( 'Partial refund notification for a transaction already marked as Refunded. Status unchanged.', true );
		return;
	}
	SwpmTransactions::update_transaction_status( $txn_db_row->id, $is_full_refund ? 'Refunded' : 'Partially Refunded' );
}

/*
 * Adds a refund to the total refunded so far for a transaction ("refunded_amount" meta) and returns the new total.
 * When the gateway sends the total refunded so far ($total_refunded), it is used instead of adding the amounts up.
 * The refund ID is kept in the "refund_ids" meta, so a refund notification sent again is not counted twice (returns false).
 */
function swpm_add_refund_to_transaction( $txn_db_row, $refund_id, $refund_amount, $total_refunded = null ) {
	$refund_ids = (array) get_post_meta( $txn_db_row->id, 'refund_ids', true );
	if ( ! empty( $refund_id ) && in_array( $refund_id, $refund_ids, true ) ) {
		swpm_debug_log_subsc( 'Refund ' . $refund_id . ' was already counted for this transaction. Ignoring it.', true );
		return false;
	}

	$previous_total = (float) get_post_meta( $txn_db_row->id, 'refunded_amount', true );
	if ( null === $total_refunded ) {
		$total_refunded = round( $previous_total + abs( (float) $refund_amount ), 2 );
	} else {
		// Never lower: an older notification can arrive after a newer one.
		$total_refunded = max( $previous_total, round( (float) $total_refunded, 2 ) );
	}
	update_post_meta( $txn_db_row->id, 'refunded_amount', $total_refunded );
	if ( ! empty( $refund_id ) ) {
		$refund_ids[] = $refund_id;
		update_post_meta( $txn_db_row->id, 'refund_ids', array_values( array_filter( $refund_ids ) ) );
	}
	return $total_refunded;
}

/*
 * Saves a refund on the transaction record of the refunded payment and returns the data for the "swpm_payment_refunded"
 * action (see swpm_trigger_payment_refunded_action()). If this refund was already saved (notification sent again),
 * nothing is saved again and the data is returned with 'repeat' => true: the action is not fired again, but the
 * swpm_deactivate_account_on_refund filter still gets the refund data.
 * Used by the Stripe webhook, the PayPal webhooks and the PayPal Standard IPN.
 *
 * With a transaction record: adds the refund to the total refunded so far and marks the transaction "Refunded" or
 * "Partially Refunded". Without one ($txn_db_row empty): nothing is saved, and "is_full_refund" is a guess.
 *
 * $refund keys: gateway ('stripe' or 'paypal'), txn_id (the refunded payment), refund_id (ID of this refund, used to
 * ignore repeated notifications), refund_amount (this refund), total_refunded (total so far, when the gateway sends it),
 * currency, is_full_refund (when the gateway says it; otherwise the total is compared with the amount paid), subscr_id,
 * member_id (when the notification gives it; the member ID of the transaction record is used first).
 */
function swpm_save_payment_refund( $txn_db_row, $refund ) {
	$refund = wp_parse_args( $refund, array(
		'gateway'        => '',
		'txn_id'         => '',
		'refund_id'      => '',
		'refund_amount'  => 0,
		'total_refunded' => null,
		'currency'       => '',
		'is_full_refund' => null,
		'subscr_id'      => '',
		'member_id'      => '',
	) );
	$refund['refund_amount']   = round( abs( (float) $refund['refund_amount'] ), 2 );
	$refund['payment_amount']  = '';
	$refund['txn_record_id']   = 0;
	$refund['checkout_txn_id'] = '';

	if ( $txn_db_row ) {
		$previous_total = (float) get_post_meta( $txn_db_row->id, 'refunded_amount', true );
		$total_refunded = swpm_add_refund_to_transaction( $txn_db_row, $refund['refund_id'], $refund['refund_amount'], $refund['total_refunded'] );
		if ( false === $total_refunded ) {
			// Already saved: the total saved then already includes this refund.
			$refund['repeat'] = true;
			$total_refunded   = $previous_total;
		}
		$refund['total_refunded'] = $total_refunded;
		$refund['txn_record_id']  = (int) $txn_db_row->id;
		$refund['payment_amount'] = isset( $txn_db_row->payment_amount ) ? $txn_db_row->payment_amount : '';
		if ( ! empty( $txn_db_row->member_id ) ) {
			$refund['member_id'] = $txn_db_row->member_id;
		}
		if ( empty( $refund['subscr_id'] ) && ! empty( $txn_db_row->subscr_id ) ) {
			$refund['subscr_id'] = $txn_db_row->subscr_id;
		}

		// The first payment record of a Stripe subscription is saved at checkout, together with the subscription agreement
		// record. The checkout hooks (example: swpm_payment_ipn_processed) used the transaction ID of the agreement record
		// (the customer ID), so pass it too (example: an affiliate plugin can find the commission saved with that ID).
		if ( 'stripe_subscription_first_payment' === get_post_meta( $txn_db_row->id, 'txn_type', true ) && ! empty( $txn_db_row->subscr_id ) ) {
			$sub_agreement_cpt_id = SWPM_Utils_Subscriptions::get_subscription_agreement_cpt_id_by_subs_id( $txn_db_row->subscr_id );
			if ( ! empty( $sub_agreement_cpt_id ) ) {
				$refund['checkout_txn_id'] = (string) get_post_meta( $sub_agreement_cpt_id, 'txn_id', true );
			}
		}

		// The same for a PayPal subscription (PPCP): the checkout hooks used the order ID of the agreement record.
		// Only for the payment made at checkout (the first payment of the subscription, not the first payment after a free trial).
		if ( 'pp_subscription_sale_completed_webhook' === get_post_meta( $txn_db_row->id, 'txn_type', true ) && ! empty( $txn_db_row->subscr_id ) ) {
			$refund['checkout_txn_id'] = SWPM_PayPal_Utility_Functions::get_checkout_txn_id_if_first_sale( $txn_db_row );
		}

		// Full or partial: what the gateway says, otherwise the total refunded compared with the amount paid (full if not known).
		$paid = is_numeric( $refund['payment_amount'] ) ? round( (float) $refund['payment_amount'], 2 ) : 0;
		if ( null === $refund['is_full_refund'] ) {
			$refund['is_full_refund'] = ( $paid <= 0 || $total_refunded >= $paid );
		}
		if ( empty( $refund['repeat'] ) ) {
			swpm_update_refunded_transaction_status( $txn_db_row, $refund['is_full_refund'] );
		}

		if ( ! $refund['is_full_refund'] && isset( $txn_db_row->status ) && strtolower( $txn_db_row->status ) === 'refunded' ) {
			// The transaction stays "Refunded". If the refunds saved before already cover the amount paid, this is an older
			// notification arriving late: the payment is fully refunded. Otherwise, keep what the gateway says.
			$refund['is_full_refund'] = ( $paid > 0 && $previous_total >= $paid );
		}
	} else {
		if ( null === $refund['total_refunded'] ) {
			$refund['total_refunded'] = $refund['refund_amount'];
		}
		if ( null === $refund['is_full_refund'] ) {
			$refund['is_full_refund'] = true;
		}
	}
	$refund['total_refunded'] = round( (float) $refund['total_refunded'], 2 );
	$refund['is_full_refund'] = (bool) $refund['is_full_refund'];

	// No member ID on the transaction record or in the notification: find the member with the subscription ID
	// (one-time payments use the transaction ID). It matches subscr_id or subscr_id|123, like the member handling.
	// Never with an empty ID (it would match any member without one).
	$lookup_id = ! empty( $refund['subscr_id'] ) ? $refund['subscr_id'] : $refund['txn_id'];
	if ( empty( $refund['member_id'] ) && ! empty( $lookup_id ) ) {
		global $wpdb;
		$member = $wpdb->get_row( $wpdb->prepare( "SELECT member_id FROM {$wpdb->prefix}swpm_members_tbl WHERE subscr_id = %s OR subscr_id LIKE %s", $lookup_id, $wpdb->esc_like( $lookup_id ) . '|%' ) );
		$refund['member_id'] = isset( $member->member_id ) ? (string) $member->member_id : '';
	}

	return $refund;
}

/*
 * Fires the "swpm_payment_refunded" action, after the member account was handled (deactivated or not).
 * Only for refunds of a payment made with this plugin (a transaction record or a member account was found).
 *
 * @param array|false $refund_data The value returned by swpm_save_payment_refund() (false or a repeat: nothing to do).
 */
function swpm_trigger_payment_refunded_action( $refund_data ) {
	if ( empty( $refund_data ) || ! empty( $refund_data['repeat'] ) ) {
		return;
	}
	if ( empty( $refund_data['txn_record_id'] ) && empty( $refund_data['member_id'] ) ) {
		swpm_debug_log_subsc( 'Refund: no transaction record or member account found. Not a payment of this site, the swpm_payment_refunded action is not fired.', true );
		return;
	}

	/**
	 * Fires when a payment is refunded, fully or partially (Stripe, PayPal webhooks and PayPal Standard).
	 * A notification sent again is ignored when the payment has a transaction record. Without one, the action can fire
	 * more than once for the same refund.
	 *
	 * @param array $refund_data {
	 *     @type string $gateway        'stripe' or 'paypal'.
	 *     @type string $txn_id         Transaction ID of the refunded payment.
	 *     @type string $refund_id      ID of this refund (Stripe: the webhook event ID; PayPal: the refund ID).
	 *     @type float  $refund_amount  Amount of this refund.
	 *     @type float  $total_refunded Total refunded for this payment so far.
	 *     @type string $currency       Currency code.
	 *     @type bool   $is_full_refund True if the payment is fully refunded now (also for an older notification arriving late;
	 *                                  a guess when no transaction record was found).
	 *     @type string $payment_amount Amount of the refunded payment (empty if no transaction record was found).
	 *     @type int    $txn_record_id  ID of the transaction record (0 if none was found).
	 *     @type string $member_id      ID of the member account (empty if not found).
	 *     @type string $subscr_id      Subscription ID, when known (for one-time payments, usually the transaction ID; can be empty).
	 *     @type string $checkout_txn_id Only for the payment made at the checkout of a subscription: the transaction ID that the
	 *                                  checkout hooks (example: swpm_payment_ipn_processed) used for this payment. Stripe: the
	 *                                  first payment (the customer ID). PayPal subscription (PPCP): the first payment, when it
	 *                                  was paid at checkout (the order ID). Empty otherwise.
	 * }
	 */
	do_action( 'swpm_payment_refunded', $refund_data );
}

/*
 * This function will handle the refund notification from PayPal as long as the parent transaction ID is present.
 * It will deactivate the corresponding member account.
 * It will also mark the transaction as "Refunded" (or "Partially Refunded") in the transactions list (unless the caller
 * already saved the refund with swpm_save_payment_refund() and set 'refund_saved').
 */
function swpm_handle_refund_using_parent_txn_id( $ipn_data ){
	swpm_debug_log_subsc( 'Refund notification - lets see if a member account needs to be deactivated.', true );

	//Find the transaction record that matches the parent transaction ID.
	$parent_txn_id = isset($ipn_data['parent_txn_id']) ? $ipn_data['parent_txn_id'] : '';
	if(empty($parent_txn_id)){
		swpm_debug_log_subsc("Parent txn id field is empty. cannot process this request.", true);
		return;
	}
	$txn_db_row = SwpmTransactions::get_transaction_row_by_txn_id( $parent_txn_id, true);
	if( ! $txn_db_row ){
		swpm_debug_log_subsc("No transaction record found for the transaction id: " . $parent_txn_id, true);
		return;
	}
	//Mark the transaction as refunded. It is a full refund, unless the notification gives a total refunded lower than the amount paid.
	if ( empty( $ipn_data['refund_saved'] ) ) {
		$is_full_refund = true;
		if ( isset( $ipn_data['total_refunded'] ) && is_numeric( $ipn_data['total_refunded'] ) && is_numeric( $txn_db_row->payment_amount ) ) {
			$is_full_refund = round( (float) $ipn_data['total_refunded'], 2 ) >= round( (float) $txn_db_row->payment_amount, 2 );
		}
		swpm_update_refunded_transaction_status( $txn_db_row, $is_full_refund );
	}

	$payment_status = isset($ipn_data['payment_status']) ? sanitize_key($ipn_data['payment_status']) : '';
	if( $payment_status == 'sale_refunded'){
		// This is a subscription type order refund event
		// Webhook deliveries may use a different environment from the current plugin setting.
		$paypal_mode = isset( $ipn_data['paypal_mode'] ) ? $ipn_data['paypal_mode'] : '';
		// Optional status reconciliation; lookup failure must not interrupt the refund handling below.
		SWPM_Utils_Subscriptions::sync_canceled_subscription_record_status_with_gateway($txn_db_row->subscr_id, 'paypal', $paypal_mode);
	}

	//Get the member's ID associated with this transaction
	$member_id = isset($txn_db_row->member_id) ? $txn_db_row->member_id : '';
	if( empty ( $member_id )){
		//Lets try to retrieve the member ID using the subscr_id field.
		$subscr_id = $txn_db_row->subscr_id;//The member account can be pulled up from this subscr_id value.
		if(empty($subscr_id)){
			//If subscr_id value is empty, try using the transaction id as the subscr_id value.
			$subscr_id = $parent_txn_id;
		}
		$member_db_row = SwpmMemberUtils::get_user_by_subsriber_id( $subscr_id );
		$member_id = isset($member_db_row->member_id) ? $member_db_row->member_id : '';
	}

	if( empty ( $member_id )){
		swpm_debug_log_subsc("No associated member account found for the transaction id: " . $parent_txn_id. ". The member account may have been deleted.", true);
		return;
	}

	if ( in_array( $payment_status, array( 'sale_refunded', 'capture_refunded' ), true ) ) {
		// Refunding an old payment must not revoke access granted by a newer payment or subscription.
		$member = SwpmMemberUtils::get_user_by_id( $member_id );
		$refunded_access_id = isset( $txn_db_row->subscr_id ) ? $txn_db_row->subscr_id : '';
		// One-time payments use the original capture ID as the member's subscr_id.
		if ( $payment_status === 'capture_refunded' && empty( $refunded_access_id ) ) {
			$refunded_access_id = $parent_txn_id;
		}
		$current_subscription_id = isset( $member->subscr_id ) ? $member->subscr_id : '';
		// Member profiles may store the subscription ID with a pipe-delimited suffix.
		$current_subscription_parts = explode( '|', $current_subscription_id, 2 );
		if ( empty( $refunded_access_id ) || $current_subscription_parts[0] !== $refunded_access_id ) {
			SwpmLog::log_simple_debug( 'Refund recorded, but the member is no longer attached to the refunded payment or subscription. Account status unchanged.', true );
			return;
		}
	}

	//Check the refund settings to see if the member account should be deactivated.
	if ( ! swpm_should_deactivate_account_on_refund( $member_id, $ipn_data ) ) {
		return;
	}

	//Deactivate the member account.
	SwpmMemberUtils::update_account_state( $member_id, 'inactive' ); //Set the account status to inactive.
	swpm_debug_log_subsc( 'Member account deactivated.', true );
}

/*
* All in one function that can handle notification for refund, cancellation, end of term
*/
function swpm_handle_subsc_cancel_stand_alone( $ipn_data, $refund = false ) {

	swpm_debug_log_subsc( "Refund/Cancellation Check - Let's see if a member's profile needs to be updated or deactivated.", true );
	global $wpdb;

	$swpm_id = '';
	if ( isset( $ipn_data['custom'] ) && !empty( $ipn_data['custom'] ) ){
		$customvariables = SwpmTransactions::parse_custom_var( $ipn_data['custom'] );
		//Only a valid member ID is used (the custom field comes from the buyer's browser). An invalid value is ignored.
		$swpm_id = isset( $customvariables['swpm_id'] ) ? SwpmMemberUtils::get_valid_member_id( $customvariables['swpm_id'] ) : '';
	}

    $subscr_id = isset( $ipn_data['subscr_id'] ) && ! empty( $ipn_data['subscr_id'] ) ? $ipn_data['subscr_id'] : '';

	if ( ! empty( $swpm_id ) ) {
		// This IPN has the SWPM ID. Retrieve the member record using member ID.
		swpm_debug_log_subsc( 'Member ID is present. Retrieving member account from the database. Member ID: ' . $swpm_id, true );
		$resultset = SwpmMemberUtils::get_user_by_id( $swpm_id );
	} else if ( ! empty( $subscr_id ) ) {
		// This IPN has the subscriber ID. Retrieve the member record using subscr_id.
		swpm_debug_log_subsc( 'Subscriber ID is present. Retrieving member account from the database. Subscr_id: ' . $subscr_id, true );
		$resultset = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}swpm_members_tbl where subscr_id LIKE %s",
				'%' . $wpdb->esc_like( $subscr_id ) . '%'
			),
			OBJECT
		);
	} else if ( isset($ipn_data['parent_txn_id']) && !empty($ipn_data['parent_txn_id'] )){
		// Refund for a one time transaction. Use the parent transaction ID to retrieve the profile.
		swpm_debug_log_subsc( 'Parent transaction ID is present. Goign to search for member account that might be associated with it. Parent Transaction ID: ' . $ipn_data['parent_txn_id'], true );
		$subscr_id = $ipn_data['parent_txn_id'];
		$resultset = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}swpm_members_tbl where subscr_id LIKE %s",
				'%' . $wpdb->esc_like( $subscr_id ) . '%'
			),
			OBJECT
		);
	} else {
		// No member ID or subscriber ID or parent transaction ID found in the IPN data. Return from here.
		swpm_debug_log_subsc( 'No member ID or subscriber ID or parent transaction ID found in the IPN data. Nothing to do here.', true );
		return;
	}

	if ( $resultset ) {
		// We have found a member profile for this notification.

		$member_id = $resultset->member_id;

		// First, check if this is a refund notification.
		if ( $refund ) {
			// The lookup above permits substring matches. Refunds must match the current access ID exactly,
			// allowing only the pipe-delimited suffix used by member profiles.
			$current_access_parts = explode( '|', (string) $resultset->subscr_id, 2 );
			if ( ! empty( $ipn_data['require_exact_refund_match'] ) && ( empty( $subscr_id ) || $current_access_parts[0] !== $subscr_id ) ) {
				swpm_debug_log_subsc( 'Refund does not match the member current payment or subscription. Account status unchanged.', true );
				return;
			}
			//Check the refund settings to see if the member account should be deactivated.
			if ( ! swpm_should_deactivate_account_on_refund( $member_id, $ipn_data ) ) {
				return;
			}
			// This is a refund (not just a subscription cancellation or end). So deactivate the account and bail.
			SwpmMemberUtils::update_account_state( $member_id, 'inactive' ); // Set the account status to inactive.
			swpm_debug_log_subsc( 'Subscription refund notification received! Member account deactivated.', true );
			return;
		}

		// This is a cancellation or end of subscription term (no refund).
		// Lets retrieve the membership level and details.
		$level_id = $resultset->membership_level;
		swpm_debug_log_subsc( 'Membership level ID of the member is: ' . $level_id, true );
		$level_row          = SwpmUtils::get_membership_level_row_by_id( $level_id );
		$subs_duration_type = $level_row->subscription_duration_type;

		swpm_debug_log_subsc( 'Subscription duration type: ' . $subs_duration_type, true );

		if ( SwpmMembershipLevel::NO_EXPIRY == $subs_duration_type ) {
			// This is a level with "no expiry" or "until cancelled" duration.
			swpm_debug_log_subsc( 'This is a level with "no expiry" or "until cancelled" duration', true );

			// Deactivate this account as the membership level is "no expiry" or "until cancelled".
			$account_state = 'inactive';
			SwpmMemberUtils::update_account_state( $member_id, $account_state );
			swpm_debug_log_subsc( 'Subscription cancellation or end of term received! Member account deactivated. Member ID: ' . $member_id, true );
		} elseif ( SwpmMembershipLevel::FIXED_DATE == $subs_duration_type ) {
			// This is a level with a "fixed expiry date" duration.
			swpm_debug_log_subsc( 'This is a level with a "fixed expiry date" duration.', true );
			swpm_debug_log_subsc( 'Nothing to do here. The account will expire on the fixed set date.', true );
		} elseif ( SwpmMembershipLevel::ANNUAL_FIXED_DATE == $subs_duration_type ) {
			// This is a level with an "annual fixed date" duration.
			swpm_debug_log_subsc( 'This is a level with a "annual fixed date" duration.', true );
			swpm_debug_log_subsc( 'Nothing to do here. The account will expire on the set date.', true );
		} else {
			// This is a level with "duration" type expiry (example: 30 days, 1 year etc). subscription_period has the duration/period.
			$subs_period      = $level_row->subscription_period;
			$subs_period_unit = SwpmMembershipLevel::get_level_duration_type_string( $level_row->subscription_duration_type );

			swpm_debug_log_subsc( 'This is a level with "duration" type expiry. Duration period: ' . $subs_period . ', Unit: ' . $subs_period_unit, true );
			swpm_debug_log_subsc( 'Nothing to do here. The account will expire after the duration time is over.', true );

			// TODO Later as an improvement. If you wanted to segment the members who have unsubscribed, you can set the account status to "unsubscribed" here.
			// Make sure the cronjob to do expiry check and deactivate the member accounts treat this status as if it is "active".
		}

		//Check if subscription_id is still empty (due to it not being present in the $ipn_data array), then try to get it from the member record.
		if( empty( $subscr_id ) ){
			$subscr_id = isset($resultset->subscr_id) ? $resultset->subscr_id : '';
		}

		//Update the swpm_transactions CPT record to mark the subscription as "Cancelled".
		$swpm_txn_cpt_id = SwpmTransactions::get_original_swpm_txn_cpt_id_by_subscr_id( $subscr_id );
		if ( ! empty( $swpm_txn_cpt_id ) ) {
			swpm_debug_log_subsc( 'Updating the the swpm_transaction CPT record (Post ID: '.$swpm_txn_cpt_id.') to mark the subscription as "cancelled".', true );
			update_post_meta( $swpm_txn_cpt_id, 'subscr_status', 'cancelled' );
		}

		// Update attached subcription status.
		SwpmMemberUtils::set_subscription_data_extra_info( $member_id, 'subscription_status', 'inactive');

        // Update subscription status of the subscription agreement record in transactions cpt table.
        SWPM_Utils_Subscriptions::update_subscription_agreement_record_status_to_cancelled($subscr_id);

		// Send subscription cancel notification emails
		swpm_send_subscription_cancel_notification_email($member_id, $subscr_id);

		// Trigger hook for subscription payment cancelled.
		$ipn_data['member_id'] = $member_id;
		do_action( 'swpm_subscription_payment_cancelled', $ipn_data );

	} else {
		swpm_debug_log_subsc( 'No associated active member record found for this notification. The profile may have been updated, deleted or attached to another subscription or transaction. Nothing to do.', true );
		return;
	}
}

/**
 * Sends notification email to member and admin.
 */
function swpm_send_subscription_cancel_notification_email($member_id, $subscription_id){
	$settings = SwpmSettings::get_instance();

	$member = SwpmMemberUtils::get_user_by_id( $member_id );
	if ( empty( $member ) ) {
		//can't find recipient member
		wp_die(esc_html__( "Can't find member account to send notification email.", 'simple-membership' ));
	}

	//Additional arguments for dynamic tag replacement
	$additional_args = array('subscription_id' => $subscription_id);

	// Set Email details for the notification.
	$from_address = $settings->get_value( 'email-from' );
	$headers = array();
	$headers[] = 'From: ' . $from_address . "\r\n";

	$is_html_email_enabled = $settings->get_value('email-enable-html', false);

	// Send email to Member
	$member_email_notification_enable = $settings->get_value('subscription-cancel-member-mail-enable', false);
	if(!empty($member_email_notification_enable)){
		$member_email_address = $member->email;
		$member_email_subject = $settings->get_value( 'subscription-cancel-member-mail-subject' );
		$member_email_body = $settings->get_value( 'subscription-cancel-member-mail-body' );

		$member_email_body = SwpmMiscUtils::replace_dynamic_tags($member_email_body, $member->member_id, $additional_args);
		if (!empty($is_html_email_enabled)){
			$headers[] = "Content-Type: text/html; charset=UTF-8\r\n";
			$member_email_body = nl2br($member_email_body);
		}

		wp_mail($member_email_address, $member_email_subject , $member_email_body, $headers);
		SwpmLog::log_simple_debug( 'Sending subscription payment canceled or expired notification email to: '.$member_email_address, true );
	}

	// Send email to Admin
	$admin_email_notification_enable = $settings->get_value('subscription-cancel-admin-mail-enable', false);
	if(!empty($admin_email_notification_enable)){
		$admin_email_address = $settings->get_value( 'subscription-cancel-admin-mail-address' );

		// The default email subject and body for admin
		$admin_email_subject = "A subscription payment agreement has been canceled or expired";
		$admin_email_body = "Dear Admin" .
                "\n\nA subscription payment agreement has been canceled or has expired." .
				"\n\nSubscription ID: {subscription_id}" .
                "\n\nMember ID: {member_id}" .
                "\n\nYou can view more details in the Payments menu of the plugin.";

		$admin_email_body = SwpmMiscUtils::replace_dynamic_tags($admin_email_body, $member->member_id, $additional_args);
		if (!empty($is_html_email_enabled)){
			$headers[] = "Content-Type: text/html; charset=UTF-8\r\n";
			$admin_email_body = nl2br($admin_email_body);
		}

		wp_mail($admin_email_address, $admin_email_subject , $admin_email_body, $headers);
		SwpmLog::log_simple_debug( 'Sending subscription payment canceled or expired notification email to: '.$admin_email_address, true );
	}
}

/**
 * Optional receipt for an automatic subscription payment, independent of manual renewal emails.
 * Called before the gateway saves the current transaction.
 */
function swpm_send_subscription_renewal_notification_email( $member_id, $ipn_data ) {
	$settings = SwpmSettings::get_instance();
	$notify_member = $settings->get_value( 'subscription-renewal-member-mail-enable', false );
	$notify_admin = $settings->get_value( 'subscription-renewal-admin-mail-enable', false );
	if ( empty( $notify_member ) && empty( $notify_admin ) ) {
		return;
	}

	$subscription_id = $ipn_data['subscr_id'] ?? '';
	$transaction_id = $ipn_data['txn_id'] ?? '';
	if ( empty( $subscription_id ) || empty( $transaction_id ) ) {
		return;
	}
	//Gateway retries must not send another receipt for an already recorded payment.
	if ( SwpmTransactions::get_transaction_row_by_txn_id_and_subscription_id( $transaction_id, $subscription_id ) ) {
		return;
	}
	$txn_type = $ipn_data['txn_type'] ?? '';
	if ( in_array( $txn_type, array( 'subscr_payment', 'pp_subscription_sale_completed_webhook' ), true ) ) {
		//PayPal also sends its first payment through the shared recurring-payment handler.
		$previous = SwpmTransactions::get_transaction_row_by_subscr_id( $subscription_id, true );
		$created_statuses = array( 'subscription created', strtolower( __( 'subscription created', 'simple-membership' ) ) );
		//The txn_type is also checked, in case the site language changed since the agreement record was saved.
		$agreement_txn_types = array( 'pp_subscription_new', 'pp_std_subscription_new' );
		if ( empty( $previous ) || in_array( strtolower( $previous->status ?? '' ), $created_statuses, true ) || in_array( $previous->txn_type ?? '', $agreement_txn_types, true ) ) {
			return;
		}
	} elseif ( $txn_type !== 'recurring_payment' ) {
		return;
	}

	$member = SwpmMemberUtils::get_user_by_id( $member_id );
	if ( empty( $member ) || ! apply_filters( 'swpm_send_recurring_payment_email', true, $ipn_data, $member_id ) ) {
		return;
	}
	//Keep standard member tags and supply the recurring payment details.
	$additional_args = array(
		'subscription_id' => $subscription_id,
		'transaction_id' => $transaction_id,
		'payment_amount' => $ipn_data['payment_amount'] ?? ( $ipn_data['mc_gross'] ?? '' ),
		'payment_currency' => strtoupper( $ipn_data['mc_currency'] ?? '' ),
		'membership_level' => $member->membership_level,
		'next_billing_date' => $ipn_data['next_billing_date'] ?? '',
	);

	$headers = array( 'From: ' . $settings->get_value( 'email-from' ) );
	$html = $settings->get_value( 'email-enable-html', false );
	if ( $html ) {
		$headers[] = 'Content-Type: text/html; charset=UTF-8';
	}
	$messages = array();
	if ( $notify_member ) {
		$messages['member'] = array(
			'to' => $member->email,
			'subject' => $settings->get_value( 'subscription-renewal-member-mail-subject', 'Your subscription payment has been received' ),
			'body' => $settings->get_value( 'subscription-renewal-member-mail-body', "Hi {first_name},\n\nWe have received your automatic subscription payment.\n\nMembership level: {membership_level_name}\nAccess starts: {subscription_starts}\nExpiry date: {expiry_date}\n\nThank You" ),
		);
	}
	if ( $notify_admin ) {
		$messages['admin'] = array(
			'to' => $settings->get_value( 'subscription-renewal-admin-mail-address' ),
			'subject' => 'An automatic subscription payment has been received',
			'body' => "Dear Admin,\n\nAn automatic subscription payment has been received.\n\nMember ID: {member_id}\n\nYou can view more details in the Payments menu of the plugin.",
		);
	}
	foreach ( $messages as $recipient => $message ) {
		$message['subject'] = SwpmMiscUtils::replace_dynamic_tags( $message['subject'], $member_id, $additional_args );
		$message['body'] = SwpmMiscUtils::replace_dynamic_tags( $message['body'], $member_id, $additional_args );
		if ( $html ) {
			$message['body'] = nl2br( $message['body'] );
		}
		$message['headers'] = $headers;
		//Customize the final recipient, subject, body or headers; return false to skip this recipient.
		$message = apply_filters( 'swpm_recurring_payment_email_args', $message, $recipient, $ipn_data, $member_id );
		if ( ! is_array( $message ) || empty( $message['to'] ) ) {
			continue;
		}
		$sent = wp_mail( $message['to'], $message['subject'], $message['body'], $message['headers'] );
		swpm_debug_log_subsc( 'Automatic subscription payment notification to ' . $recipient . ( $sent ? ' accepted by mailer.' : ' failed.' ), (bool) $sent );
	}
}

//Note: $ipn_data is passed by reference so the caller gets the 'member_id' value (used when saving the transaction record).
function swpm_update_member_subscription_start_date_if_applicable( &$ipn_data ) {
	global $wpdb;
	$email = isset( $ipn_data['payer_email'] ) ? $ipn_data['payer_email'] : '';
	$subscr_id = isset( $ipn_data['subscr_id'] ) ? $ipn_data['subscr_id'] : '';
	$account_state = SwpmSettings::get_instance()->get_value( 'default-account-status-after-payment', 'active' );
	if ( empty( $account_state ) ) {
		//The setting can be saved as an empty value. Without this, the renewal would make the member's account status blank.
		$account_state = 'active';
	}
    $account_state = apply_filters( 'swpm_account_status_for_subscription_start_date_update', $account_state );

	if( empty( $subscr_id ) ) {
		swpm_debug_log_subsc( 'Subscription ID is empty in the IPN data. A Subscription ID value is required to update the access start date of a profile.', false );
		return;
	}
	swpm_debug_log_subsc( 'Updating the access start date if applicable for this subscription payment. Subscriber ID: ' . $subscr_id . ', Email: ' . $email . ', Account status: ' . $account_state, true );

	// We can also query using the email address or SWPM ID (if present in custom var).

    //Try to find the profile with the given subscr_id. It will exact match subscr_id or match subscr_id|123
    $query_db = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE subscr_id = %s OR subscr_id LIKE %s", $subscr_id, $subscr_id.'|%' ), OBJECT );
	if ( $query_db ) {
		$swpm_id               = $query_db->member_id;
		$current_primary_level = $query_db->membership_level;
		swpm_debug_log_subsc( 'Found a record in the member table. The Member ID of the account to check is: ' . $swpm_id . ' Membership Level: ' . $current_primary_level, true );

		$ipn_data['member_id'] = $swpm_id;
		do_action( 'swpm_recurring_payment_received', $ipn_data ); // Hook for recurring payment received.

		$subscription_starts = SwpmUtils::get_current_date_in_wp_zone();

		$update_result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}swpm_members_tbl SET account_state=%s,subscription_starts=%s WHERE member_id=%d",
				$account_state,
				$subscription_starts,
				$swpm_id
			)
		);
		swpm_debug_log_subsc( 'Updated the member profile with current date as the subscription start date.', true );
		// Lets check to see if the subscriber ID and the subscription start date value was updated correctly.
		$member_record = SwpmMemberUtils::get_user_by_id( $swpm_id );
		swpm_debug_log_subsc( 'Value after update - Subscriber ID: ' . $member_record->subscr_id . ', Start Date: ' . $member_record->subscription_starts, true );
		if ( $update_result !== false ) {
			//A new payment restores the level's default WP role, if the level uses the "WordPress Role After Expiry" option.
			SwpmMemberUtils::restore_level_role( $swpm_id );

			swpm_send_subscription_renewal_notification_email( $swpm_id, $ipn_data );
		}
	} else {
		swpm_debug_log_subsc( 'Did not find an existing record in the members table for subscriber ID: ' . $subscr_id, true );
		swpm_debug_log_subsc( 'This could be a new subscription payment for a new subscription agreement.', true );
	}
}

function swpm_is_paypal_recurring_payment($payment_data){
    $recurring_payment = false;
    $transaction_type = $payment_data['txn_type'];

    if ($transaction_type == "recurring_payment") {
        $recurring_payment = true;

    } else if ($transaction_type == "subscr_payment") {
        $item_number = $payment_data['item_number'];
        $subscr_id = $payment_data['subscr_id'];
        swpm_debug_log_subsc('Is recurring payment check debug data: ' . $item_number . "|" . $subscr_id, true);

        $result = SwpmTransactions::get_transaction_row_by_subscr_id($subscr_id, true);
        //The subscription agreement record is not a payment. Its status is saved translated, so the txn_type is checked too.
        $is_sub_agreement_record = isset($result) && ( strtolower($result->status) == 'subscription created' || ( isset($result->txn_type) && $result->txn_type == 'pp_std_subscription_new' ) );
        if (isset($result) && !$is_sub_agreement_record) {
            swpm_debug_log_subsc('This subscr_id exists in the transactions db. Recurring payment check flag value is true.', true);
            $recurring_payment = true;
            return $recurring_payment;
        }
    }
    if ($recurring_payment) {
        swpm_debug_log_subsc('Recurring payment check flag value is true.', true);
    }
    return $recurring_payment;
}

function swpm_debug_log_subsc( $message, $success, $end = false ) {
	SwpmLog::log_simple_debug( $message, $success, $end);
}
