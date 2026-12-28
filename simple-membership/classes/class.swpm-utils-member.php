<?php

/**
 * SwpmMemberUtils
 * All the utility functions related to member records should be added to this class
 */
class SwpmMemberUtils {

	public static function create_swpm_member_entry_from_array_data( $fields ) {
		global $wpdb;
		$res = $wpdb->insert( $wpdb->prefix . 'swpm_members_tbl', $fields );

		if ( ! $res ) {
			//DB error occurred
			$error_msg = 'create_swpm_member_entry_from_array_data() - DB error occurred: ' . json_encode( $wpdb->last_result );
			SwpmLog::log_simple_debug( $error_msg, false );
		}

		$member_id = $wpdb->insert_id;
		SwpmLog::log_simple_debug( 'create_swpm_member_entry_from_array_data() - SWPM member entry created successfully. Member ID: ' . $member_id, true );
		return $member_id;
	}

	public static function is_member_logged_in() {
		$auth = SwpmAuth::get_instance();
		if ( $auth->is_logged_in() ) {
			return true;
		} else {
			return false;
		}
	}

	public static function get_logged_in_members_id() {
		$auth = SwpmAuth::get_instance();
		if ( ! $auth->is_logged_in() ) {
			return SwpmUtils::_( 'User is not logged in.' );
		}
		return $auth->get( 'member_id' );
	}

	public static function get_logged_in_members_username() {
		$auth = SwpmAuth::get_instance();
		if ( ! $auth->is_logged_in() ) {
			return SwpmUtils::_( 'User is not logged in.' );
		}
		return $auth->get( 'user_name' );
	}

	public static function get_logged_in_members_level() {
		$auth = SwpmAuth::get_instance();
		if ( ! $auth->is_logged_in() ) {
			return SwpmUtils::_( 'User is not logged in.' );
		}
		return $auth->get( 'membership_level' );
	}

	public static function get_logged_in_members_level_name() {
		$auth = SwpmAuth::get_instance();
		if ( $auth->is_logged_in() ) {
			return $auth->get( 'alias' );
		}
		return SwpmUtils::_( 'User is not logged in.' );
	}

	public static function get_logged_in_members_email() {
		$auth = SwpmAuth::get_instance();
		if ( ! $auth->is_logged_in() ) {
			return SwpmUtils::_( 'User is not logged in.' );
		}
		return $auth->get( 'email' );
	}

	public static function get_member_field_by_id( $id, $field, $default = '' ) {
		global $wpdb;
		
		$userData = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . $wpdb->prefix . 'swpm_members_tbl WHERE member_id = %d', $id ) );
		if ( isset( $userData->$field ) ) {
			return $userData->$field;
		}

		return apply_filters( 'swpm_get_member_field_by_id', $default, $id, $field );
	}

	public static function get_formatted_expiry_date_by_user_id( $swpm_id ) {
		$expiry_timestamp = self::get_expiry_date_timestamp_by_user_id( $swpm_id );
		if ( $expiry_timestamp == PHP_INT_MAX ) {
			//No Expiry Setting
			$formatted_expiry_date = SwpmUtils::_( 'No Expiry' );
		} else {
			$expiry_date           = gmdate( 'Y-m-d', $expiry_timestamp );
			$formatted_expiry_date = SwpmUtils::get_formatted_date_according_to_wp_settings( $expiry_date );
		}
		return $formatted_expiry_date;
	}

	public static function get_expiry_date_timestamp_by_user_id( $swpm_id ) {
		$swpm_user = self::get_user_by_id( $swpm_id );
		$expiry_timestamp = SwpmUtils::get_expiration_timestamp( $swpm_user );
		return $expiry_timestamp;
	}

	/**
	 * Returns the member ID if the value is a valid member ID (a positive whole number), otherwise an empty string.
	 * Use it for a member ID from payment data (example: the swpm_id of the custom field, which the buyer's browser sends).
	 * An invalid value is treated as no member ID, so the normal lookup (email, subscription ID) is used.
	 */
	public static function get_valid_member_id( $value ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		if ( ! preg_match( '/^\d+$/', $value ) || (int) $value <= 0 ) {
			return '';
		}
		return (string) (int) $value;
	}

	public static function member_record_exists( $swpm_id ) {
		// Checks if the SWPM user record exists for the given member ID.
		global $wpdb;
		
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}swpm_members_tbl WHERE member_id = %d", $swpm_id ) );
		return $count > 0;
	}
	
	public static function get_user_by_id( $swpm_id ) {
		//Retrieves the SWPM user record for the given member ID
		global $wpdb;
		
		$result = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE member_id = %d", $swpm_id ) );
		return $result;
	}

	public static function get_user_by_user_name( $swpm_user_name ) {
		//Retrieves the SWPM user record for the given member username
		global $wpdb;
		
		$result = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE user_name = %s", $swpm_user_name ) );
		return $result;
	}

	public static function get_user_by_email( $swpm_email ) {
		//Retrieves the SWPM user record for the given member email address
		global $wpdb;
		
		$result = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE email = %s", $swpm_email ) );
		return $result;
	}

	public static function get_user_by_subsriber_id( $subsc_id ) {
		//Retrieves the SWPM user record for the given Subscription ID.
		//(Subscriber ID = Subscription ID)
		global $wpdb;
		
		$result = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE subscr_id = %s", $subsc_id ) );
		return $result;
	}

	/*
	 * Retrieves the last SWPM user record for the given IP address. This method is not robust as multiple users can have the same IP address.
	 */
	public static function get_user_by_ip_address( $user_ip = '') {
		if( empty($user_ip) ){
			//Get the user's IP address if not provided
			$user_ip = SwpmUtils::get_user_ip_address();
		}

		if ( ! empty( $user_ip ) ) {
			//Lets check if a member profile exists with this IP address.
			global $wpdb;
			$result = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE last_accessed_from_ip = %s ORDER BY member_id DESC", $user_ip ) );
			return $result;
		}
		return null;
	}	

	public static function get_wp_user_from_swpm_user_id( $swpm_id ) {
		//Retrieves the WP user record for the given SWPM member ID.
		$swpm_user_row = self::get_user_by_id( $swpm_id );
		$username      = $swpm_user_row->user_name;
		$wp_user       = get_user_by( 'login', $username );
		return $wp_user;
	}

	public static function get_membership_level_id_of_a_member( $member_id ) {
		$user_row = SwpmMemberUtils::get_user_by_id( $member_id );
		$level_id = $user_row->membership_level;
		return $level_id;
	}

	public static function get_account_status_of_a_member( $member_id ) {
		$user_row = SwpmMemberUtils::get_user_by_id( $member_id );
		$account_status = $user_row->account_state;
		return $account_status;
	}	

	public static function get_all_members_of_a_level( $level_id ) {
		//Retrieves all the SWPM user records for the given membership level
		global $wpdb;
		
		$result = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE membership_level = %s", $level_id ) );
		return $result;
	}

	public static function get_all_members_of_account_status( $status ) {
		//Retrieves all the SWPM user records for the given account status
		global $wpdb;
		
		$result = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE account_state = %s", $status ) );
		return $result;
	}

	/**
	 * Retrieves all members with a given membership level id and a given account state
	 * '-1' as $level_id represents all membership levels.
	 * 'all' as $account_state represents all account states.
	 * 
	 * @param int|string $level_id Membership level id.
	 * @param string $account_state Account state.
	 * @return object Members
	 */
	public static function get_all_members_of_a_level_and_a_state($level_id, $account_state) {
		global $wpdb;

		if ( $level_id != -1 && $account_state != 'all' ) {
            $result = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE membership_level = %d AND account_state = %s",
                $level_id, $account_state
            ) );
        } elseif ( $level_id != -1 ) {
            $result = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE membership_level = %d", $level_id
            ) );
        } elseif ( $account_state != 'all' ) {
            $result = $wpdb->get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}swpm_members_tbl WHERE account_state = %s", $account_state
            ) );
        } else {
            $result = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}swpm_members_tbl" );
        }

		return $result;
	}

	public static function delete_member_and_wp_user( $member_id ) {
		//Deletes the SWPM user record and the associated WP user record.
		//The WP user record will be deleted only if the user is not an administrator user.
		SwpmMembers::delete_user_by_id( $member_id );
	}

	/*
	 * Use this function to update or set membership level of a member easily.
	 */
	public static function update_membership_level( $member_id, $target_membership_level ) {
		global $wpdb;
		$members_table_name = $wpdb->prefix . 'swpm_members_tbl';
		
		$resultset          = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}swpm_members_tbl SET membership_level=%s WHERE member_id=%s", $target_membership_level, $member_id ) );
	}

	/*
	 * Use this function to update or set membership level of a member and also update the role (according to the role specified in the new level).
	 */
	public static function update_membership_level_and_role( $member_id, $target_membership_level ) {
		//Get the old (before update) membership level.
		$old_membership_level = self::get_membership_level_id_of_a_member( $member_id );

		//Update the membership level.
		self::update_membership_level($member_id, $target_membership_level );

		//Trigger the level changed/updated action hook.
		do_action(
			'swpm_membership_level_changed',
			array(
				'member_id'  => $member_id,
				'from_level' => $old_membership_level,
				'to_level'   => $target_membership_level,
			)
		);
	}

	/*
	 * Use this function to update or set account status of a member easily.
	 */
	public static function update_account_state( $member_id, $new_status = 'active' ) {
		//Get the existing account status of the member.
		$existing_status = self::get_account_status_of_a_member( $member_id );

		global $wpdb;
		$members_table_name = $wpdb->prefix . 'swpm_members_tbl';

		SwpmLog::log_simple_debug( 'Updating the account status value of member (ID: ' . $member_id . ') to: ' . $new_status, true );
		
		$resultset = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}swpm_members_tbl SET account_state=%s WHERE member_id=%s", $new_status, $member_id ) );

		//Trigger the account status updated action hook. It doesn't matter if the status is not changed. 
		//The function listening to this hook can decide what to do.
		do_action(
			'swpm_account_status_updated',
			array(
				'member_id' => $member_id,
				'from_status' => $existing_status,
				'to_status' => $new_status,
			)
		);

	}

	/*
	 * Use this function to update or set access starts date of a member easily.
	 */
	public static function update_access_starts_date( $member_id, $new_date ) {
		global $wpdb;
		$members_table_name = $wpdb->prefix . 'swpm_members_tbl';
		
		$resultset          = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}swpm_members_tbl SET subscription_starts=%s WHERE member_id=%s", $new_date, $member_id ) );
	}

	/*
	 * Use this function to update or set extra_info array data of a profile easily.
	 */
	public static function update_account_extra_info( $member_id, $extra_info = array() ) {
		//Example $extra_info value: array('last_webhook_status' => 'expired', 'plan_id' => '1234');
		global $wpdb;
		$members_table_name = $wpdb->prefix . 'swpm_members_tbl';
		$extra_info_serialized = serialize( $extra_info );
		//SwpmLog::log_simple_debug( 'Updating the extra_info value of member (' . $member_id . ') to: ' . $extra_info_serialized, true );
		
		$resultset = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}swpm_members_tbl SET extra_info=%s WHERE member_id=%s", $extra_info_serialized, $member_id ) );
	}

	/*
	 * Use this function to get extra_info array data of a profile easily.
	 */	
	public static function get_account_extra_info( $member_id ){
		$member_record = self::get_user_by_id( $member_id );
		$extra_info = maybe_unserialize( $member_record->extra_info );
		return $extra_info;
	}

	/*
	 * Use this function to get extra_info array data of a profile using the subscr_id.
	 */	
	public static function get_account_extra_info_by_subscr_id( $subscr_id ){
		$member_record = self::get_user_by_subsriber_id( $subscr_id );
		if( !$member_record ){
			return false;
		}
		$extra_info = maybe_unserialize( $member_record->extra_info );
		return $extra_info;
	}

	/*
	 * Calculates the Access Starts date value considering the level and current expiry. Useful for after payment member profile update.
	 */
	public static function calculate_access_start_date_for_account_update( $args ) {
		$swpm_id              = $args['swpm_id'];
		$membership_level     = $args['membership_level'];
		$old_membership_level = $args['old_membership_level'];
		$old_account_state    = isset($args['old_account_state']) ? $args['old_account_state'] : '';

		//Start with default current date.
		$access_starts = SwpmUtils::get_current_date_in_wp_zone();//( gmdate( 'Y-m-d' ) );

		//Check if the membership level is the same as the old level.
		if ( $membership_level == $old_membership_level ) {
			//Payment for the same membership level (renewal).
			//Algorithm - ONLY set the $access_starts date to current expiry date if the current expiry date is in the future AND account state is 'active'.
			//Otherwise set $access_starts to TODAY.
			SwpmLog::log_simple_debug( 'This is a payment for the same membership level (renewal scenario).', true );

			$expiry_timestamp = self::get_expiry_date_timestamp_by_user_id( $swpm_id );
			if ( $expiry_timestamp > time() && $old_account_state == 'active' ) {
				//Account is not expired or inactive AND the expiry date is in the future.
				SwpmLog::log_simple_debug( 'The account is active AND the expiry date is in the future.', true );
				$level_row = SwpmUtils::get_membership_level_row_by_id( $membership_level );
				$subs_duration_type = $level_row->subscription_duration_type;
				if ( $subs_duration_type == SwpmMembershipLevel::NO_EXPIRY ) {
					//No expiry type level.
					//Use todays date for $access_starts date parameter.
					SwpmLog::log_simple_debug( 'This is a NO EXPIRY level. Use todays date for Access Starts.', true );
				} elseif ( $subs_duration_type == SwpmMembershipLevel::FIXED_DATE ) {
					//Fixed date expiry level.
					//Use todays date for $access_starts date parameter.
					SwpmLog::log_simple_debug( 'This is a FIXED DATE expiry level. Use todays date for Access Starts.', true );
				} else {
					//Duration expiry level.
					//Set the $access_starts date to the current expiry date so the renewal time starts from then.
					$access_starts = gmdate( 'Y-m-d', $expiry_timestamp );
					SwpmLog::log_simple_debug( 'This is a DURATION expiry level. Use the current expiry date for the Access Starts date.', true );
				}
			} else {
				//Account is already expired or inactive.
				//Use the standard todays date for $access_starts date parameter.
				SwpmLog::log_simple_debug( 'Account is already expired or inactive. Use todays date for Access Starts date.', true );
			}
		} else {
			//Payment for a NEW membership level (upgrade).
			//Use todays date for $access_starts date parameter.
			SwpmLog::log_simple_debug( 'This is a payment for a NEW membership level (upgrade scenario). Use todays date for Access Starts to begin the new level immediately.', true );
		}

		return $access_starts;
	}

	public static function is_valid_user_name( $user_name ) {
		//Only characters that WordPress keeps in a user login (see sanitize_user() in strict mode). The asterisk (*) is not one of them:
		//WordPress removes it when it creates the WP user, so the member record and the WP user would get different usernames.
		return preg_match( '/^[a-zA-Z0-9.\-_@]+$/', $user_name ) == 1;
	}

	public static function is_user_name_too_long( $user_name ) {
		//WordPress refuses a user login longer than 60 characters (wp_insert_user(): 'user_login_too_long').
		//The member record is saved before the WP user is created, so a longer name would leave a member without a WP user.
		return mb_strlen( $user_name ) > 60;
	}

        public static function check_and_die_if_email_belongs_to_admin_user( $email_to_check ){
			//Check if the email belongs to an existing wp user account.
			$wp_user_id = email_exists( $email_to_check );
			if ( $wp_user_id ) {
                //A wp user account exist with this email.
                //Check if the user has admin role.
                $admin_user = SwpmMemberUtils::wp_user_has_admin_role( $wp_user_id );
                if ( $admin_user ) {
                    //This email belongs to an admin user. Cannot use/register using an admin user's email from front-end. Show error message then exit.
                    $error_msg = '<p>'.sprintf(
                /* translators: %s: email address associated with an existing WordPress account. */
                __('This email address (%s) belongs to an admin user. This email cannot be used to register a new account on this site for security reasons. Contact site admin.', 'simple-membership'), $email_to_check).'</p>';
                    $error_msg .= '<p>'.__('For testing purpose, you can create another user account that is completely separate from the admin user account of this site.', 'simple-membership').'</p>';
                    wp_die( wp_kses_post( $error_msg ));
                }
			}
        }

        public static function check_and_die_if_username_belongs_to_admin_user( $username_to_check ){
            //Check if the username belongs to an existing wp user account.
            $wp_user_id = username_exists( $username_to_check );
            if ( $wp_user_id ) {
                //A wp user account exists with this username.
                //Check if the user has admin role.
                $admin_user = SwpmMemberUtils::wp_user_has_admin_role( $wp_user_id );
                if ( $admin_user ) {
                    //This Username belongs to an admin user. Cannot use/register using an existing admin user's username from front-end. Show error message then exit.
                    $error_msg = '<p>'.sprintf(
                /* translators: %s: username associated with an existing WordPress account. */
                __('This username (%s) belongs to an admin user. It cannot be used to register a new account on this site for security reasons. Contact site admin.', 'simple-membership'), $username_to_check).'</p>';
                    $error_msg .= '<p>'.__('For testing purpose, you can create another user account that is completely separate from the admin user account of this site.', 'simple-membership').'</p>';
                    wp_die( wp_kses_post( $error_msg ));
                }
            }
        }
	
	/**
	 * Find a WordPress user by email or username.
	 *
	 * @param array $member_email_and_username Array containing 'email' and 'user_name' keys.
	 * 
	 * @return array Array containing 'wp_user_id', 'identified_by', and 'identifier_value' if a user is found, empty array otherwise.
	 */
	public static function find_wp_user_by_email_or_username($member_email_and_username){
		// Check if the member_info belongs to any existing wp user account.
		$wp_user_id = isset($member_email_and_username['email']) && !empty($member_email_and_username['email']) ? email_exists( $member_email_and_username['email'] ) : 0;
		if (!empty($wp_user_id)) {
			return array(
				'wp_user_id' => $wp_user_id,
				'identified_by' => 'email',
				'identifier_value' => $member_email_and_username['email'],
			);
		}
		
		$wp_user_id = isset($member_email_and_username['user_name']) && !empty($member_email_and_username['user_name']) ? username_exists( $member_email_and_username['user_name'] ) : 0;
		if (!empty($wp_user_id)) {
			return array(
				'wp_user_id' => $wp_user_id,
				'identified_by' => 'username',
				'identifier_value' => $member_email_and_username['user_name'],
			);
		}
		
		return array();
	}

	public static function check_and_die_if_existing_wp_user_exists($member_email_and_username){
		$found_wp_user = SwpmMemberUtils::find_wp_user_by_email_or_username($member_email_and_username);

		if ( empty($found_wp_user) ) {
			return;
		}

		list(
			'wp_user_id' => $wp_user_id,
			'identified_by' => $identified_by,
			'identifier_value' => $identifier_value
		) = $found_wp_user;

		$allow_binding = apply_filters('swpm_allow_existing_wp_user_registration', false, $found_wp_user, $member_email_and_username);
		if ( $allow_binding ) {
			return;
		}

		if ( $identified_by === 'email' ) {
			$error_msg = '<p>' . sprintf( 
                /* translators: %s: email address associated with an existing WordPress account. */
                __( 'This email address (%s) is already associated with an existing WordPress user account on this site.', 'simple-membership' ), $identifier_value ) . '</p>';
		} else {
			$error_msg = '<p>' . sprintf( 
                /* translators: %s: username associated with an existing WordPress account. */
                __( 'This username (%s) is already associated with an existing WordPress user account on this site.', 'simple-membership' ), $identifier_value ) . '</p>';
		}
		$error_msg .= '<p>' . __( 'For security reasons, a new membership account cannot be automatically linked to an existing WordPress user account. Please use a different email address/username to register.', 'simple-membership' ) . '</p>';
		$error_msg .= '<p>' . __( 'If this is your existing account, please contact the site admin so they can link it to a membership from the admin dashboard.', 'simple-membership' ) . '</p>';
		SwpmLog::log_simple_debug( 'Registration prevented: Attempted to bind the member account to an existing WordPress user (ID: ' . $wp_user_id . ') account using ' . $identified_by . ': ' . $identifier_value . '.', true );
		wp_die( wp_kses_post( $error_msg ));
	}

        /**
         * Get wp user roles by user ID.
         *
         * @param int $id
         * @return array
         */
        public static function get_wp_user_roles_by_id( $wp_user_id )
        {
            $user = new WP_User( $wp_user_id );
            if ( empty ( $user->roles ) or ! is_array( $user->roles ) ){
                return array ();
            }
            $wp_roles = new WP_Roles;
            $names = $wp_roles->get_names();
            $out = array ();
            foreach ( $user->roles as $role ) {
                if ( isset ( $names[ $role ] ) ){
                    $out[ $role ] = $names[ $role ];
                }
            }

            return $out;
        }

	public static function wp_user_has_admin_role( $wp_user_id ) {
		$caps = get_user_meta( $wp_user_id, 'wp_capabilities', true );
		if ( is_array( $caps ) && in_array( 'administrator', array_keys( (array) $caps ) ) ) {
			//This wp user has "administrator" role in the current site.
			return true;
		}
		
		//Check if $caps was empty (It can happen on sites with customized roles and capbilities). If yes, then perform an additional role check.
		if ( empty ( $caps ) ){
			//Try to retrieve roles from the user object.
			SwpmLog::log_simple_debug( 'Empty caps. Calling get_wp_user_roles_by_id() to retrieve role.', true );
			$roles = self::get_wp_user_roles_by_id($wp_user_id);
			if ( is_array( $roles ) && in_array( 'administrator', array_keys( (array) $roles ) ) ) {
				//This wp user has "administrator" role.
				return true;
			}
		}

		// If this is a multisite install, check network-level and per-site roles as well.
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			// Network super-admins should always be treated as admins.
			if ( function_exists( 'is_super_admin' ) && is_super_admin( $wp_user_id ) ) {
				return true;
			}

			// Try to enumerate sites the user belongs to and inspect their roles on those sites.
			if ( function_exists( 'get_blogs_of_user' ) ) {
				$blogs = get_blogs_of_user( $wp_user_id );
				if ( is_array( $blogs ) && ! empty( $blogs ) ) {
					foreach ( $blogs as $blog ) {
						// Support different shapes returned by WP versions.
						$blog_id = null;
						if ( is_object( $blog ) ) {
							if ( isset( $blog->userblog_id ) ) {
								$blog_id = $blog->userblog_id; // older WP versions
							} elseif ( isset( $blog->blog_id ) ) {
								$blog_id = $blog->blog_id;
							}
						} elseif ( is_array( $blog ) && isset( $blog['blog_id'] ) ) {
							$blog_id = $blog['blog_id'];
						}

						if ( empty( $blog_id ) ) {
							continue;
						}

						// Switch to that blog context and check capabilities/roles there.
						switch_to_blog( $blog_id );
						$local_caps = get_user_meta( $wp_user_id, 'wp_capabilities', true );
						if ( is_array( $local_caps ) && array_key_exists( 'administrator', (array) $local_caps ) ) {
							restore_current_blog();
							return true;
						}
						$user_local = get_userdata( $wp_user_id );
						if ( $user_local && ! empty( $user_local->roles ) && is_array( $user_local->roles ) && in_array( 'administrator', $user_local->roles ) ) {
							restore_current_blog();
							return true;
						}

						restore_current_blog();
					}
				}
			}
		}

		return false;
	}

	public static function update_wp_user_role_with_level_id( $wp_user_id, $level_id ) {
		$level_row = SwpmUtils::get_membership_level_row_by_id( $level_id );
		$user_role = $level_row->role;
		self::update_wp_user_role( $wp_user_id, $user_role );
	}

	public static function update_wp_user_role( $wp_user_id, $role ) {
		if ( SwpmUtils::is_multisite_install() ) {//Multi-Site install 
			//TODO - don't do this for MS install.
			return; 
		}
	
		$admin_user = self::wp_user_has_admin_role( $wp_user_id ); 
		if ( $admin_user ) { 
			SwpmLog::log_simple_debug( 'This user has admin role. No role modification will be done.', true ); 
			return; 
		} 
	
		//We will use 'remove_role' and 'add_role' functions to do a clean role update of the core WP user role only. 
		//The 'add_role()' function does not wipe other roles (any role we don't remove first won't be modified/updated so bbPress forum role remains as is). 
	
		// 1. Get the user object 
		$user = get_userdata( $wp_user_id ); 
		if ( ! $user ) { 
			SwpmLog::log_simple_debug( 'WP user not found. User ID: ' . $wp_user_id, true );
			return;
		} 
		
		// 2. Remove the old core roles (recommended for a clean swap) 
		// Most sites only have one core role, like 'subscriber' or 'contributor' 
		foreach ( $user->roles as $old_role ) { 
			// We check to make sure we aren't removing bbPress roles  
			// bbPress roles usually start with 'bbp_' 
			if ( strpos( $old_role, 'bbp_' ) === false ) { 
				$user->remove_role( $old_role ); 
			} 
		} 
	
		// 3. Add the new specific WordPress role  
		// This does not trigger the 'set_user_role' action hook, so it won't cause other plugins to run their code that is hooked to that action (which is what we want in this case). 
		$user->add_role( $role ); 
	
		SwpmLog::log_simple_debug( 'WP user role updated. Role: ' . $role . ', User email: ' . $user->user_email, true );
	}

	/**
	 * Returns the WP roles that can be selected for the "WordPress Role After Expiry" option of a membership level.
	 * A role with admin powers (see is_admin_capable_role(): the administrator role, or a custom role that can manage the
	 * site's options or change user roles) is never offered, to anyone. Saving and applying the option both check this
	 * list, so such a role is never saved, and one saved before is never given to a user.
	 *
	 * @return array Role key => role name.
	 */
	public static function get_roles_for_role_after_expiry() {
		$roles = wp_roles()->get_names();
		foreach ( array_keys( $roles ) as $role_key ) {
			if ( self::is_admin_capable_role( $role_key ) ) {
				unset( $roles[ $role_key ] );
			}
		}
		return $roles;
	}

	/**
	 * True if the WordPress role has admin powers: the administrator role, or a role that can manage the site's
	 * options (manage_options) or change user roles (promote_users).
	 *
	 * @param string $role The role key.
	 * @return bool
	 */
	public static function is_admin_capable_role( $role ) {
		$role = is_string( $role ) ? trim( $role ) : '';
		if ( '' === $role ) {
			return false;
		}
		if ( 'administrator' === $role ) {
			return true;
		}
		$role_object = get_role( $role );
		return $role_object && ( $role_object->has_cap( 'manage_options' ) || $role_object->has_cap( 'promote_users' ) );
	}

	/**
	 * True if the current user can give a membership level this WordPress role.
	 * A role with admin powers can only be used by a site administrator (manage_options). The "Admin Dashboard Access
	 * Permission" setting can open the plugin's dashboard to other users (example: Editors), who must not be able to
	 * give anyone (themselves included) admin powers.
	 *
	 * @param string $role The role key.
	 * @return bool
	 */
	public static function current_user_can_use_role( $role ) {
		return current_user_can( 'manage_options' ) || ! self::is_admin_capable_role( $role );
	}

	/**
	 * True if the current user can put members in this membership level (or sell it with a payment button), from the
	 * admin dashboard. Only a site administrator (manage_options) can use a level whose WordPress role has admin powers
	 * (level 1, and levels the site owner gave such a role). A level that doesn't exist is not checked here.
	 * Payments for a level are not checked: the site owner set up the level and its payment button.
	 *
	 * @param int|string $level_id The membership level ID.
	 * @return bool
	 */
	public static function current_user_can_use_level( $level_id ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$level = SwpmUtils::get_membership_level_row_by_id( absint( $level_id ) );
		if ( ! $level ) {
			return true;
		}
		return ! self::is_admin_capable_role( $level->role );
	}

	/**
	 * Stops the request if the current user can't use the membership level (see current_user_can_use_level()).
	 *
	 * @param int|string $level_id The membership level ID.
	 */
	public static function check_and_die_if_level_not_allowed_for_current_user( $level_id ) {
		if ( ! self::current_user_can_use_level( $level_id ) ) {
			wp_die( esc_html__( 'Error! Only a site administrator can use a membership level whose WordPress role has administrator permissions.', 'simple-membership' ) );
		}
	}

	/**
	 * True if the current user can edit this member from the admin dashboard.
	 * The edit also changes the member's WP user (the one with the member's username): its email and password. So only a site
	 * administrator (manage_options) can edit a member whose WP user has admin powers, or a member of a level whose WordPress
	 * role has admin powers. Otherwise a user the plugin's dashboard is opened to (example: Editors, see the "Admin Dashboard
	 * Access Permission" setting) could set a new password on an administrator's account and log in with it.
	 *
	 * @param array|object $member The member record (membership_level and user_name are used).
	 * @return bool
	 */
	public static function current_user_can_edit_member( $member ) {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		$member = (array) $member;
		if ( ! empty( $member['membership_level'] ) && ! self::current_user_can_use_level( $member['membership_level'] ) ) {
			return false;
		}
		$user_name = isset( $member['user_name'] ) ? (string) $member['user_name'] : '';
		if ( '' !== $user_name ) {
			$wp_user = get_user_by( 'login', $user_name );
			if ( $wp_user && self::wp_user_has_admin_powers( $wp_user ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * True if the WP user has admin powers: the administrator role, a role with admin powers (see is_admin_capable_role()),
	 * or the manage_options or promote_users capability.
	 *
	 * @param WP_User $wp_user The WP user.
	 * @return bool
	 */
	public static function wp_user_has_admin_powers( $wp_user ) {
		if ( self::wp_user_has_admin_role( $wp_user->ID ) ) {
			return true;
		}
		foreach ( (array) $wp_user->roles as $role ) {
			if ( self::is_admin_capable_role( $role ) ) {
				return true;
			}
		}
		return user_can( $wp_user, 'manage_options' ) || user_can( $wp_user, 'promote_users' );
	}

	/**
	 * Returns the "WordPress Role After Expiry" value of a membership level.
	 * An empty value means the feature is not used for that level (no role change on expiry or payment).
	 *
	 * @param int $level_id The membership level ID.
	 * @return string The role key or an empty string.
	 */
	public static function get_role_after_expiry_of_level( $level_id ) {
		if ( empty( $level_id ) ) {
			return '';
		}
		return sanitize_text_field( SwpmMembershipLevelCustom::get_value_by_key( $level_id, 'role_after_expiry' ) );
	}

	/**
	 * Finds the WP user of a member record (by username, then by email, the same way the level change handler does it).
	 *
	 * @param object $member The member record (row of the members table).
	 * @return WP_User|null
	 */
	private static function get_wp_user_of_member_record( $member ) {
		$wp_user = ! empty( $member->user_name ) ? get_user_by( 'login', $member->user_name ) : false;
		if ( ! $wp_user instanceof WP_User && ! empty( $member->email ) ) {
			$wp_user = get_user_by( 'email', $member->email );
		}
		return $wp_user instanceof WP_User ? $wp_user : null;
	}

	/**
	 * Applies the "WordPress Role After Expiry" role of the member's level to the member's WP user.
	 * Does nothing if the option is not set for the member's level.
	 *
	 * @param int $member_id The member ID.
	 */
	public static function apply_expiry_role( $member_id ) {
		$member = self::get_user_by_id( $member_id );
		if ( ! $member ) {
			return;
		}

		$role_after_expiry = self::get_role_after_expiry_of_level( $member->membership_level );
		if ( empty( $role_after_expiry ) ) {
			//The option is not used for this level. Nothing to do.
			return;
		}

		if ( ! array_key_exists( $role_after_expiry, self::get_roles_for_role_after_expiry() ) ) {
			//The role may have been deleted after the level was saved.
			SwpmLog::log_simple_debug( 'Role after expiry (' . $role_after_expiry . ') of level ID ' . $member->membership_level . ' is not a valid role. No role change for member ID: ' . $member_id, false );
			return;
		}

		$wp_user = self::get_wp_user_of_member_record( $member );
		if ( ! $wp_user ) {
			SwpmLog::log_simple_debug( 'Role after expiry - WP user not found for member ID: ' . $member_id . '. No role change.', true );
			return;
		}

		SwpmLog::log_simple_debug( 'Role after expiry - Membership expired. Changing the WP user role to: ' . $role_after_expiry . '. Member ID: ' . $member_id, true );
		self::update_wp_user_role( $wp_user->ID, $role_after_expiry );
	}

	/**
	 * Applies the "Default WordPress Role" of the member's current level to the member's WP user.
	 * Used after a payment or an admin reactivation. Only does something when the member's level uses the "WordPress Role After Expiry" option.
	 *
	 * @param int $member_id The member ID.
	 */
	public static function restore_level_role( $member_id ) {
		$member = self::get_user_by_id( $member_id );
		if ( ! $member ) {
			return;
		}

		$role_after_expiry = self::get_role_after_expiry_of_level( $member->membership_level );
		if ( empty( $role_after_expiry ) ) {
			//The option is not used for this level. Nothing to do.
			return;
		}

		$level_row = SwpmUtils::get_membership_level_row_by_id( $member->membership_level );
		if ( ! $level_row || empty( $level_row->role ) ) {
			return;
		}

		$wp_user = self::get_wp_user_of_member_record( $member );
		if ( ! $wp_user ) {
			SwpmLog::log_simple_debug( 'Role after expiry - WP user not found for member ID: ' . $member_id . '. Could not restore the level role.', true );
			return;
		}

		SwpmLog::log_simple_debug( 'Role after expiry - Restoring the default WP role of the level: ' . $level_row->role . '. Member ID: ' . $member_id, true );
		self::update_wp_user_role( $wp_user->ID, $level_row->role );
	}

	//if a username is provided, it will return sanitized email of the user
	//if no username is found, empty is returned
	public static function get_sanitized_email($username_or_email_address)
	{		
		if(is_email($username_or_email_address))
		{
			return sanitize_email($username_or_email_address);
		}
		else{
			$user_row = SwpmMemberUtils::get_user_by_user_name( $username_or_email_address );
						
			if ( $user_row ) {				
				//found a profile
				return $user_row->email;
			} 
		}
		return "";
	}

	/**
	 * Get subscription data by key from the member's extra info column.
	 *
	 * @param $member_id int The ID of the member.
	 * @param $key string The field to retrieve
	 * @param $default string Default value if result not found.
	 *
	 * @return string The value of provided key.
	 */
	public static function get_subscription_data_extra_info($member_id, $key, $default = ''){
		// Attached subsrc_id to members table.
		$sub_id = self::get_member_field_by_id( $member_id, 'subscr_id' );

		// Check if subscr_id not present.
		if (empty($sub_id)){
			return $default;
		}

		// Retrieve the extra_info column.
		$extra_info = self::get_account_extra_info( $member_id );

		// Check if target key value pair exists, then return it.
		if ( is_array($extra_info) && isset( $extra_info['subscription_details'][$sub_id][$key] ) ) {
			return $extra_info['subscription_details'][$sub_id][$key];
		}

		// Target key value pair not set, return default value.
		return $default;
	}

	/**
	 * Set subscription data by key in the member's extra info column.
	 *
	 * @param $member_id int The ID of the member.
	 * @param $key string The field to retrieve.
	 * @param $value string The value of the field.
	 * @param $subscr_id string The subscription id to retrieve data of.
	 *
	 * @return void
	*/
	public static function set_subscription_data_extra_info($member_id, $key, $value,  $subscr_id = ''){
		if (!empty($subscr_id)){
			$sub_id = $subscr_id;
		} else {
			// get attached subs id to members account.
			$sub_id = SwpmMemberUtils::get_member_field_by_id($member_id, 'subscr_id');
		}

		if (empty($sub_id)){
			// No subscription id found, so nothing to set.
			return;
		}

		$extra_info = SwpmMemberUtils::get_account_extra_info( $member_id );

		// Initialize an array if not set.
		if ( ! is_array( $extra_info ) ) {
			$extra_info = array();
		}

		// Check whether subscription_details array exists. If not, create one first.
		if ( !array_key_exists('subscription_details', $extra_info) || !is_array($extra_info['subscription_details'])){
			$extra_info['subscription_details'] = array();
		}

		// Check whether the array value of subscription_details exists. If not, create one first.
		if ( ! array_key_exists($sub_id, $extra_info['subscription_details']) ){
			$extra_info['subscription_details'][$sub_id] = array();
		}

		$extra_info['subscription_details'][$sub_id][$key] = $value;

		SwpmMemberUtils::update_account_extra_info( $member_id, $extra_info );
	}

	public static function get_membership_level_update_type( $args ){
		//Checks if the membership level is being upgraded or renewed.
		//If the membership level is being changed, it is considered an upgrade, otherwise it is considered a renewal.
		$membership_level = isset($args['membership_level']) ? $args['membership_level'] : '';
		$old_membership_level = isset($args['old_membership_level']) ? $args['old_membership_level'] : '';

		if ($membership_level != $old_membership_level){
			return 'upgrade';
		}

		//If the membership level is not being changed, it is considered a renewal.
		return 'renew';
	}
}
