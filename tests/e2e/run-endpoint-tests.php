<?php
/**
 * Endpoint tests: sends real PayPal Standard IPN and Stripe webhook requests to a running test site, then checks the database.
 * Run by the GitHub Actions "Plugin Tests" workflow (the "Endpoint tests" job sets up the site). Environment variables:
 * E2E_URL (example: http://127.0.0.1:8080), E2E_WP_PATH (the site's folder), E2E_DB_HOST, E2E_DB_NAME, E2E_DB_USER, E2E_DB_PASS,
 * E2E_STRIPE_SECRET (the Stripe webhook signing secret saved on the site by setup-site.php).
 */
$url           = rtrim( getenv( 'E2E_URL' ), '/' );
$wp_path       = getenv( 'E2E_WP_PATH' );
$stripe_secret = getenv( 'E2E_STRIPE_SECRET' );
$db            = new mysqli( getenv( 'E2E_DB_HOST' ), getenv( 'E2E_DB_USER' ), getenv( 'E2E_DB_PASS' ), getenv( 'E2E_DB_NAME' ) );
$prefix        = 'wp_';
$failures      = 0;

function check( $label, $condition ) {
	global $failures;
	if ( $condition ) {
		echo "PASS: {$label}\n";
	} else {
		$failures++;
		echo "FAIL: {$label}\n";
	}
}

function wp_cli( $command ) {
	global $wp_path;
	$output = array();
	exec( 'wp --path=' . escapeshellarg( $wp_path ) . ' ' . $command . ' 2>&1', $output, $exit_code );
	if ( 0 !== $exit_code ) {
		echo "WP-CLI command failed: wp {$command}\n" . implode( "\n", $output ) . "\n";
		exit( 1 );
	}
	return implode( "\n", $output );
}

/** Sends a POST request. Returns the HTTP status code. */
function http_post( $endpoint, $body, $headers ) {
	global $url;
	$curl = curl_init( $url . $endpoint );
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $body,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	curl_exec( $curl );
	return (int) curl_getinfo( $curl, CURLINFO_HTTP_CODE );
}

/** Sends a GET request (redirects are not followed). Returns the HTTP status code and the body. */
function http_get( $endpoint ) {
	global $url;
	$curl = curl_init( $url . $endpoint );
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	$body = (string) curl_exec( $curl );
	return array(
		'status' => (int) curl_getinfo( $curl, CURLINFO_HTTP_CODE ),
		'body'   => $body,
	);
}

/** An email activation link request. The member ID is replaced, so the responses for different members can be compared. */
function activation_response( $member_id, $token ) {
	$response = http_get( '/?swpm_email_activation=1&swpm_member_id=' . rawurlencode( $member_id ) . '&swpm_token=' . rawurlencode( $token ) );
	$response['body'] = preg_replace( '/swpm_member_id(=|&#0?61;|%3D)\d+/', 'swpm_member_id=ID', $response['body'] );
	return $response;
}

/** The response text without the HTML, shortened (printed when a comparison fails). */
function response_text( $response ) {
	$text = trim( preg_replace( '/\s+/', ' ', strip_tags( preg_replace( '#<(style|script)\b.*?</\1>#s', '', $response['body'] ) ) ) );
	return 'HTTP ' . $response['status'] . ': ' . substr( $text, 0, 300 );
}

/** Checks that two responses are the same (status code and body), and shows both when they differ. */
function check_same_response( $label, $expected, $actual ) {
	$same = $expected['status'] === $actual['status'] && $expected['body'] === $actual['body'];
	check( $label, $same );
	if ( ! $same ) {
		echo '    Expected: ' . response_text( $expected ) . "\n";
		echo '    Actual:   ' . response_text( $actual ) . "\n";
	}
}

/** The value of a hidden form field in the page (the attributes can be in any order). */
function form_field_value( $html, $name ) {
	preg_match_all( '/<input\b[^>]*>/i', $html, $inputs );
	foreach ( $inputs[0] as $input ) {
		if ( preg_match( '/\bname=["\']' . preg_quote( $name, '/' ) . '["\']/', $input ) && preg_match( '/\bvalue=["\']([^"\']*)["\']/', $input, $value ) ) {
			return html_entity_decode( $value[1], ENT_QUOTES );
		}
	}
	return null;
}

/** The level fields of the registration form on this page (what the visitor's browser would send). */
function registration_form_fields( $page_query ) {
	$page = http_get( '/?' . $page_query );
	return array(
		'swpm_membership_level' => form_field_value( $page['body'], 'swpm_membership_level' ),
		'swpm_level_hash'       => form_field_value( $page['body'], 'swpm_level_hash' ),
		'level_identifier'      => form_field_value( $page['body'], 'level_identifier' ),
	);
}

/** Submits the registration form. $level_fields are the level fields (changed by some tests). Returns the response. */
function submit_registration( $page_query, $user_name, $level_fields ) {
	global $url;
	$fields = array_merge(
		array(
			'swpm_registration_submit' => 'Register',
			'user_name'                => $user_name,
			'email'                    => $user_name . '@example.com',
			'password'                 => 'E2e-Test-Password-123!',
			'password_re'              => 'E2e-Test-Password-123!',
			'first_name'               => 'E2E',
			'last_name'                => 'Registration',
		),
		$level_fields
	);
	$curl = curl_init( $url . '/?' . $page_query );
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => http_build_query( $fields ),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	$body = (string) curl_exec( $curl );
	return array(
		'status' => (int) curl_getinfo( $curl, CURLINFO_HTTP_CODE ),
		'body'   => $body,
	);
}

/** The roles of the WP user with this username (the serialized capabilities value), or null when there is no WP user. */
function wp_user_roles( $user_name ) {
	global $prefix;
	return db_value( "SELECT um.meta_value FROM {$prefix}users u JOIN {$prefix}usermeta um ON um.user_id = u.ID AND um.meta_key = '{$prefix}capabilities' WHERE u.user_login = ?", 's', array( $user_name ) );
}

function wp_user_has_role( $user_name, $role ) {
	$roles = wp_user_roles( $user_name );
	return null !== $roles && false !== strpos( $roles, '"' . $role . '"' );
}

function member_level_by_user_name( $user_name ) {
	global $prefix;
	return db_value( "SELECT membership_level FROM {$prefix}swpm_members_tbl WHERE user_name = ?", 's', array( $user_name ) );
}

function db_value( $sql, $types = '', $params = array() ) {
	global $db;
	$statement = $db->prepare( $sql );
	if ( $types ) {
		$statement->bind_param( $types, ...$params );
	}
	$statement->execute();
	$row = $statement->get_result()->fetch_row();
	return $row ? $row[0] : null;
}

/** The number of transaction records (swpm_transactions posts) with this transaction ID. */
function txn_count( $txn_id ) {
	global $prefix;
	return (int) db_value( "SELECT COUNT(*) FROM {$prefix}postmeta pm JOIN {$prefix}posts p ON p.ID = pm.post_id WHERE p.post_type = 'swpm_transactions' AND pm.meta_key = 'txn_id' AND pm.meta_value = ?", 's', array( $txn_id ) );
}

/** A post meta value of the transaction record with this transaction ID. */
function txn_meta( $txn_id, $key ) {
	global $prefix;
	return db_value( "SELECT m2.meta_value FROM {$prefix}postmeta m1 JOIN {$prefix}postmeta m2 ON m2.post_id = m1.post_id AND m2.meta_key = ? WHERE m1.meta_key = 'txn_id' AND m1.meta_value = ? ORDER BY m1.post_id DESC LIMIT 1", 'ss', array( $key, $txn_id ) );
}

function member_value( $member_id, $column ) {
	global $prefix;
	return db_value( "SELECT {$column} FROM {$prefix}swpm_members_tbl WHERE member_id = ?", 'i', array( $member_id ) );
}

function member_count_by_email( $email ) {
	global $prefix;
	return (int) db_value( "SELECT COUNT(*) FROM {$prefix}swpm_members_tbl WHERE email = ?", 's', array( $email ) );
}

function token_hash_saved( $member_id, $token ) {
	global $prefix;
	return (int) db_value( "SELECT COUNT(*) FROM {$prefix}swpm_members_meta_tbl WHERE member_id = ? AND meta_key = 'paid_reg_browser_token_hash' AND meta_value = ?", 'is', array( $member_id, hash( 'sha256', $token ) ) ) > 0;
}

/**
 * Sends a PayPal Standard IPN made from an anonymized fixture (tests/fixtures/paypal-ipn/), with the given values.
 * The Buy Now fixtures were bought logged out (no swpm_id in the custom field). When a test gives a '{SWPM_ID}', it is added
 * to the custom field at the same place as in the subscription fixtures (bought logged in).
 */
function send_ipn( $values, $fixture_file = 'web-accept-sandbox.txt' ) {
	$fixture = trim( file_get_contents( dirname( __DIR__ ) . '/fixtures/paypal-ipn/' . $fixture_file ) );
	if ( isset( $values['{SWPM_ID}'] ) && false === strpos( $fixture, '{SWPM_ID}' ) ) {
		$fixture = str_replace( '%2526swpm_pp_ct%253D', '%2526swpm_id%253D{SWPM_ID}%2526swpm_pp_ct%253D', $fixture );
	}
	$values = array_merge(
		array(
			'{RECEIVER_EMAIL}' => rawurlencode( 'seller@example.com' ),
			'{AMOUNT}'         => '19.95',
			'{REFUND_AMOUNT}'  => '-19.95',
			'{CURRENCY}'       => 'USD',
			'{SWPM_ID}'        => '',
			'{TOKEN}'          => str_repeat( 'e5', 12 ),
		),
		$values
	);
	return http_post( '/?swpm_process_ipn=1', strtr( $fixture, $values ), array( 'Content-Type: application/x-www-form-urlencoded' ) );
}

/** A value for a placeholder inside the custom field ({SWPM_ID}): the custom field is URL-encoded twice in the IPN. */
function custom_field_value( $value ) {
	return rawurlencode( rawurlencode( $value ) );
}

/** Logs a WP user in (wp-login.php) and returns the cookie file of the session (the dashboard tests' users share one password). */
function wp_login_session( $user_name ) {
	global $url;
	$cookie_file = tempnam( sys_get_temp_dir(), 'swpm-e2e-' );
	$curl        = curl_init( $url . '/wp-login.php' );
	curl_setopt_array(
		$curl,
		array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => http_build_query( array( 'log' => $user_name, 'pwd' => 'E2e-Manager-Password-123!', 'wp-submit' => 'Log In', 'testcookie' => '1', 'redirect_to' => $url . '/wp-admin/' ) ),
			CURLOPT_COOKIE         => 'wordpress_test_cookie=WP%20Cookie%20check',
			CURLOPT_COOKIEJAR      => $cookie_file,
			CURLOPT_COOKIEFILE     => $cookie_file,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	curl_exec( $curl );
	curl_close( $curl );
	unset( $curl ); //The cookie file is written when the handle is destroyed (PHP 8).
	return $cookie_file;
}

/** A dashboard request with a logged-in session: a GET, or a POST when $fields is given. Redirects are not followed. */
function admin_request( $cookie_file, $endpoint, $fields = null ) {
	global $url;
	$curl    = curl_init( $url . $endpoint );
	$options = array(
		CURLOPT_COOKIEFILE     => $cookie_file,
		CURLOPT_COOKIEJAR      => $cookie_file,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => 30,
		//WordPress shows the visual editor (the direct email form) only to a browser it knows.
		CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36',
	);
	if ( null !== $fields ) {
		$options[ CURLOPT_POST ]       = true;
		$options[ CURLOPT_POSTFIELDS ] = http_build_query( $fields );
	}
	curl_setopt_array( $curl, $options );
	$body   = (string) curl_exec( $curl );
	$status = (int) curl_getinfo( $curl, CURLINFO_HTTP_CODE );
	curl_close( $curl );
	unset( $curl );
	return array(
		'status' => $status,
		'body'   => $body,
	);
}

/** Submits the Add Membership Level form (the way the dashboard does). */
function create_level_in_dashboard( $session, $alias, $role ) {
	$page = '/wp-admin/admin.php?page=simple_wp_membership_levels&level_action=add';
	$form = admin_request( $session, $page );
	return admin_request(
		$session,
		$page,
		array(
			'createswpmlevel'                     => '1',
			'alias'                               => $alias,
			'role'                                => $role,
			'subscription_duration_type'          => '0',
			'_wpnonce_create_swpmlevel_admin_end' => (string) form_field_value( $form['body'], '_wpnonce_create_swpmlevel_admin_end' ),
		)
	);
}

/** Submits the Edit Member form with a new membership level. */
function edit_member_level_in_dashboard( $session, $member_id, $email, $level_id ) {
	$page = '/wp-admin/admin.php?page=simple_wp_membership&member_action=edit&member_id=' . $member_id;
	$form = admin_request( $session, $page );
	return admin_request(
		$session,
		$page,
		array(
			'editswpmuser'                     => 'Save Data',
			'email'                            => $email,
			'membership_level'                 => (string) $level_id,
			'account_state'                    => 'active',
			'_wpnonce_edit_swpmuser_admin_end' => (string) form_field_value( $form['body'], '_wpnonce_edit_swpmuser_admin_end' ),
		)
	);
}

/** Submits the Edit Member form without changing the level, with the given fields (example: a new password or email). */
function edit_member_in_dashboard( $session, $member_id, $email, $level_id, $fields ) {
	$page = '/wp-admin/admin.php?page=simple_wp_membership&member_action=edit&member_id=' . $member_id;
	$form = admin_request( $session, $page );
	return admin_request(
		$session,
		$page,
		array_merge(
			array(
				'editswpmuser'                     => 'Save Data',
				'email'                            => $email,
				'membership_level'                 => (string) $level_id,
				'account_state'                    => 'active',
				'_wpnonce_edit_swpmuser_admin_end' => (string) form_field_value( $form['body'], '_wpnonce_edit_swpmuser_admin_end' ),
			),
			$fields
		)
	);
}

/** A column of the WP user with this username (user_pass, user_email), or null when there is no WP user. */
function wp_user_value( $user_name, $column ) {
	global $prefix;
	return db_value( "SELECT {$column} FROM {$prefix}users WHERE user_login = ?", 's', array( $user_name ) );
}

/** Submits the Bulk Operation > Bulk Change Membership Level form (moves every member of the "from" level). */
function bulk_change_level_in_dashboard( $session, $from_level_id, $to_level_id ) {
	$page = '/wp-admin/admin.php?page=simple_wp_membership&member_action=bulk';
	$form = admin_request( $session, $page );
	return admin_request(
		$session,
		$page,
		array(
			'swpm_bulk_change_level_process' => 'Bulk Change Membership Level',
			'swpm_bulk_change_level_nonce'   => (string) form_field_value( $form['body'], 'swpm_bulk_change_level_nonce' ),
			'swpm_bulk_change_level_from'    => (string) $from_level_id,
			'swpm_bulk_change_level_to'      => (string) $to_level_id,
		)
	);
}

/** Creates a PayPal Buy Now payment button in the dashboard (select the button type, then save the button form). */
function create_payment_button_in_dashboard( $session, $button_name, $level_id ) {
	$page   = '/wp-admin/admin.php?page=simple_wp_membership_payments&tab=create_new_button';
	$step_1 = admin_request( $session, $page );
	$step_2 = admin_request(
		$session,
		$page,
		array(
			'button_type'               => 'pp_buy_now',
			'swpm_button_type_selected' => 'Next',
			'swpm_admin_create_btns'    => (string) form_field_value( $step_1['body'], 'swpm_admin_create_btns' ),
		)
	);
	return admin_request(
		$session,
		$page,
		array(
			'swpm_pp_buy_now_save_submit'      => 'Save Payment Data',
			'swpm_admin_create_pp_buy_now_btn' => (string) form_field_value( $step_2['body'], 'swpm_admin_create_pp_buy_now_btn' ),
			'button_name'                      => $button_name,
			'button_type'                      => 'pp_buy_now',
			'membership_level_id'              => (string) $level_id,
			'payment_amount'                   => '10.00',
			'payment_currency'                 => 'USD',
			'return_url'                       => '',
			'paypal_email'                     => 'seller@example.com',
			'button_image_url'                 => '',
			'checkout_logo_image_url'          => '',
		)
	);
}

function level_role_by_alias( $alias ) {
	global $prefix;
	return db_value( "SELECT role FROM {$prefix}swpm_membership_tbl WHERE alias = ?", 's', array( $alias ) );
}

/** The number of payment buttons with this name and membership level. */
function payment_button_count( $button_name, $level_id ) {
	global $prefix;
	return (int) db_value( "SELECT COUNT(*) FROM {$prefix}posts p JOIN {$prefix}postmeta m ON m.post_id = p.ID AND m.meta_key = 'membership_level_id' WHERE p.post_type = 'swpm_payment_button' AND p.post_title = ? AND m.meta_value = ?", 'ss', array( $button_name, (string) $level_id ) );
}

function member_id_by_email( $email ) {
	global $prefix;
	return db_value( "SELECT member_id FROM {$prefix}swpm_members_tbl WHERE email = ?", 's', array( $email ) );
}

/** Sends a Stripe webhook event, signed with the site's signing secret (or a wrong one). */
function send_stripe_event( $type, $object, $previous_attributes = null, $signing_secret = null ) {
	global $stripe_secret;
	$data = array( 'object' => $object );
	if ( null !== $previous_attributes ) {
		$data['previous_attributes'] = $previous_attributes;
	}
	$payload   = json_encode(
		array(
			'id'          => 'evt_' . bin2hex( random_bytes( 8 ) ),
			'object'      => 'event',
			'type'        => $type,
			'api_version' => '2026-07-29.dahlia',
			'livemode'    => false,
			'created'     => time(),
			'data'        => $data,
		)
	);
	$timestamp = time();
	$signature = hash_hmac( 'sha256', $timestamp . '.' . $payload, null === $signing_secret ? $stripe_secret : $signing_secret );
	return http_post( '/?swpm_process_stripe_subscription=1&hook=1', $payload, array( 'Content-Type: application/json', 'Stripe-Signature: t=' . $timestamp . ',v1=' . $signature ) );
}

function renewal_invoice( $sub_id, $customer_id, $charge_id ) {
	return array(
		'id'             => 'in_' . bin2hex( random_bytes( 8 ) ),
		'object'         => 'invoice',
		'billing_reason' => 'subscription_cycle',
		'subscription'   => $sub_id,
		'customer'       => $customer_id,
		'amount_paid'    => 1995,
		'currency'       => 'usd',
		'customer_name'  => 'Test Buyer',
		'customer_email' => 'e2e-buyer@example.com',
		'charge'         => $charge_id,
	);
}

//Create the test data.
$setup_output = wp_cli( 'eval-file ' . escapeshellarg( __DIR__ . '/setup-site.php' ) );
$lines        = array_filter( array_map( 'trim', explode( "\n", $setup_output ) ) );
$ids          = json_decode( end( $lines ), true );
if ( empty( $ids['button_id'] ) ) {
	echo "Could not create the test data. Output:\n{$setup_output}\n";
	exit( 1 );
}
$button_id = (string) $ids['button_id'];
$level_id  = (string) $ids['level_id'];

echo "--- PayPal Standard IPN ---\n";

//1. A new buyer with a checkout token.
$token = str_repeat( 'c3', 12 );
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'new-buyer@example.com' ), '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-NEW-1', '{TOKEN}' => $token ) );
$new_member_id = (int) db_value( "SELECT member_id FROM {$prefix}swpm_members_tbl WHERE email = ?", 's', array( 'new-buyer@example.com' ) );
check( 'A verified IPN creates the transaction record', 1 === txn_count( 'E2E-NEW-1' ) );
check( 'A verified IPN from a new buyer creates a member who needs to complete the registration', $new_member_id > 0 && '' === member_value( $new_member_id, 'user_name' ) );
check( 'The checkout token hash is saved on the new member', $new_member_id > 0 && token_hash_saved( $new_member_id, $token ) );

//2. The same IPN sent again.
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'new-buyer@example.com' ), '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-NEW-1', '{TOKEN}' => $token ) );
check( 'A duplicate IPN (same txn_id) is ignored', 1 === txn_count( 'E2E-NEW-1' ) && 1 === member_count_by_email( 'new-buyer@example.com' ) );

//3. A buyer with the email of an existing pending member.
$token_existing = str_repeat( 'd4', 12 );
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'existing-pending@example.com' ), '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-EXISTING-1', '{TOKEN}' => $token_existing ) );
check( 'A payment matched to an existing member by email is recorded', 1 === txn_count( 'E2E-EXISTING-1' ) && 1 === member_count_by_email( 'existing-pending@example.com' ) );
check( 'A payment matched to an existing member by email does not save the browser proof (checkout token)', ! token_hash_saved( $ids['pending_member_id'], $token_existing ) );

//4. A wrong receiver email.
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'wrong-receiver@example.com' ), '{RECEIVER_EMAIL}' => rawurlencode( 'someone-else@example.com' ), '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-RECEIVER-1', '{TOKEN}' => $token ) );
check( 'An IPN for another PayPal account (receiver email) is rejected', 0 === txn_count( 'E2E-RECEIVER-1' ) && 0 === member_count_by_email( 'wrong-receiver@example.com' ) );

//5. An amount lower than the button price.
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'underpaid@example.com' ), '{AMOUNT}' => '1.00', '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-UNDERPAID-1', '{TOKEN}' => $token ) );
check( 'An IPN with an amount lower than the price is rejected', 0 === txn_count( 'E2E-UNDERPAID-1' ) && 0 === member_count_by_email( 'underpaid@example.com' ) );

//6. PayPal answers INVALID to the verification request.
wp_cli( 'option update swpm_e2e_ipn_answer INVALID' );
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'invalid@example.com' ), '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-INVALID-1', '{TOKEN}' => $token ) );
wp_cli( 'option delete swpm_e2e_ipn_answer' );
check( 'An IPN that PayPal does not verify is rejected', 0 === txn_count( 'E2E-INVALID-1' ) && 0 === member_count_by_email( 'invalid@example.com' ) );

echo "--- Stripe webhook ---\n";

//7. A renewal of a subscription created on this site.
$status = send_stripe_event( 'invoice.payment_succeeded', renewal_invoice( 'sub_E2E_SITE', 'cus_E2E_SITE', 'ch_E2E_SITE_R1' ) );
check( 'A renewal webhook returns HTTP 200', 200 === $status );
check( 'A renewal of a subscription created on this site is recorded', 1 === txn_count( 'ch_E2E_SITE_R1' ) );
check( 'The renewal record is linked to the member', (string) $ids['site_member_id'] === (string) txn_meta( 'ch_E2E_SITE_R1', 'member_id' ) );
check( "The renewal updates the member's access start date", '2020-01-01' !== member_value( $ids['site_member_id'], 'subscription_starts' ) );

//8. A renewal of another site's subscription (same Stripe account).
$status = send_stripe_event( 'invoice.payment_succeeded', renewal_invoice( 'sub_E2E_OTHER_SITE', 'cus_E2E_OTHER_SITE', 'ch_E2E_OTHER_R1' ) );
check( "A renewal of another site's subscription returns HTTP 200 and is ignored", 200 === $status && 0 === txn_count( 'ch_E2E_OTHER_R1' ) );

//9. A renewal of a Stripe Legacy subscription (found by the customer ID).
send_stripe_event( 'invoice.payment_succeeded', renewal_invoice( 'sub_E2E_LEGACY', 'cus_E2E_LEGACY', 'ch_E2E_LEGACY_R1' ) );
check( 'A renewal of a Stripe Legacy subscription (found by the customer ID) is recorded', 1 === txn_count( 'ch_E2E_LEGACY_R1' ) );
check( 'The Stripe Legacy renewal record is linked to the member', (string) $ids['legacy_member_id'] === (string) txn_meta( 'ch_E2E_LEGACY_R1', 'member_id' ) );
check( "The Stripe Legacy renewal updates the member's access start date", '2020-01-01' !== member_value( $ids['legacy_member_id'], 'subscription_starts' ) );

//10. A webhook with a wrong signature.
$status = send_stripe_event( 'invoice.payment_succeeded', renewal_invoice( 'sub_E2E_SITE', 'cus_E2E_SITE', 'ch_E2E_BAD_SIGNATURE' ), null, 'whsec_wrong_secret' );
check( 'A webhook with a wrong signature is rejected (HTTP 400) and nothing is saved', 400 === $status && 0 === txn_count( 'ch_E2E_BAD_SIGNATURE' ) );

//11. A subscription cancellation.
send_stripe_event( 'customer.subscription.deleted', array( 'id' => 'sub_E2E_CANCEL', 'object' => 'subscription', 'customer' => 'cus_E2E_CANCEL', 'status' => 'canceled' ) );
check( 'A cancelled subscription deactivates the member of a no-expiry level', 'inactive' === member_value( $ids['cancel_member_id'], 'account_state' ) );
//The cancel handler saves 'cancelled' on the member's original checkout record and 'canceled' on the agreement record (here, the same record).
check( "The cancellation updates the subscription agreement record's status", in_array( txn_meta( 'cus_E2E_CANCEL', 'subscr_status' ), array( 'canceled', 'cancelled' ), true ) );

//12. A full refund of a one-time payment.
send_stripe_event(
	'charge.refunded',
	array( 'id' => 'ch_E2E_ONE_TIME', 'object' => 'charge', 'customer' => 'cus_E2E_ONE_TIME', 'amount' => 1000, 'amount_refunded' => 1000, 'refunded' => true, 'currency' => 'usd' ),
	array( 'amount_refunded' => 0 )
);
check( 'A full refund marks the payment record as Refunded', 'Refunded' === txn_meta( 'ch_E2E_ONE_TIME', 'status' ) );
check( 'A refund deactivates the member (default refund setting)', 'inactive' === member_value( $ids['refund_member_id'], 'account_state' ) );

//13. A Stripe Legacy subscription cancellation (the member and the checkout record have the customer ID, not the subscription ID).
send_stripe_event( 'customer.subscription.deleted', array( 'id' => 'sub_E2E_LEGACY_CANCEL', 'object' => 'subscription', 'customer' => 'cus_E2E_LEGACY_CANCEL', 'status' => 'canceled' ) );
check( 'A cancelled Stripe Legacy subscription (found by the customer ID) deactivates the member of a no-expiry level', 'inactive' === member_value( $ids['legacy_cancel_member_id'], 'account_state' ) );
check( "The Stripe Legacy cancellation updates the checkout record's subscription status", in_array( txn_meta( 'cus_E2E_LEGACY_CANCEL', 'subscr_status' ), array( 'canceled', 'cancelled' ), true ) );

//14. A full refund of a Stripe Legacy subscription's renewal payment.
send_stripe_event( 'invoice.payment_succeeded', renewal_invoice( 'sub_E2E_LEGACY_REFUND', 'cus_E2E_LEGACY_REFUND', 'ch_E2E_LEGACY_REFUND_R1' ) );
send_stripe_event(
	'charge.refunded',
	array( 'id' => 'ch_E2E_LEGACY_REFUND_R1', 'object' => 'charge', 'customer' => 'cus_E2E_LEGACY_REFUND', 'amount' => 1995, 'amount_refunded' => 1995, 'refunded' => true, 'currency' => 'usd' ),
	array( 'amount_refunded' => 0 )
);
check( 'A full refund of a Stripe Legacy renewal payment marks the payment record as Refunded', 'Refunded' === txn_meta( 'ch_E2E_LEGACY_REFUND_R1', 'status' ) );
check( 'A refund of a Stripe Legacy renewal payment (found by the customer ID) deactivates the member', 'inactive' === member_value( $ids['legacy_refund_member_id'], 'account_state' ) );

echo "--- Email activation ---\n";

//15. A wrong activation code must not show whether the member exists or is already active (member enumeration).
$wrong_code = 'wrongActivationCode0000000000000';
$pending_wrong_code = activation_response( $ids['activation_member_id'], $wrong_code );
check( 'A wrong activation code does not activate the account', 'activation_required' === member_value( $ids['activation_member_id'], 'account_state' ) );
check( 'A wrong activation code shows the invalid link message', false !== strpos( $pending_wrong_code['body'], 'This activation link is invalid or has expired' ) );
check_same_response( 'A wrong activation code for a member ID that does not exist gets the same response as for a member who needs activation', $pending_wrong_code, activation_response( 999999, $wrong_code ) );
check_same_response( 'A wrong activation code for an active member gets the same response as for a member who needs activation', $pending_wrong_code, activation_response( $ids['active_member_id'], $wrong_code ) );
check_same_response( 'An activation link without a code gets the same response as a wrong code', $pending_wrong_code, activation_response( $ids['active_member_id'], '' ) );

//16. The correct activation code, then the same link again.
activation_response( $ids['activation_member_id'], 'e2eActivationCode0123456789abcdef' );
check( 'The correct activation code activates the account', 'active' === member_value( $ids['activation_member_id'], 'account_state' ) );
check( 'The activation code is deleted once it is used', null === db_value( "SELECT option_value FROM {$prefix}options WHERE option_name = ?", 's', array( 'swpm_email_activation_data_usr_' . $ids['activation_member_id'] ) ) );
check_same_response( 'A used activation link gets the same response as a wrong code', $pending_wrong_code, activation_response( $ids['activation_member_id'], 'e2eActivationCode0123456789abcdef' ) );

//17. The resend activation email request shows the same message for every account (already protected, this keeps it that way).
$resend_missing = http_get( '/?swpm_resend_activation_email=1&swpm_member_id=999998' );
$resend_active  = http_get( '/?swpm_resend_activation_email=1&swpm_member_id=' . $ids['active_member_id'] );
check( 'The resend activation email request shows the general message', false !== strpos( $resend_missing['body'], 'If this account needs activation' ) );
check_same_response( 'The resend activation email request gets the same response for a missing member and an active member', $resend_missing, $resend_active );

echo "--- Registration form ---\n";

$free_page   = 'page_id=' . $ids['reg_free_page_id'];
$free_level  = (string) $ids['reg_free_level_id'];
$editor      = (string) $ids['reg_editor_level_id'];
$free_fields = registration_form_fields( $free_page );
check( 'The level-specific registration form has the level fields', $free_level === $free_fields['swpm_membership_level'] && ! empty( $free_fields['swpm_level_hash'] ) && ! empty( $free_fields['level_identifier'] ) );

//18. A normal registration with the level-specific form.
submit_registration( $free_page, 'e2e_reg_free', $free_fields );
check( "A registration with the level-specific form creates a member of the form's level", $free_level === (string) member_level_by_user_name( 'e2e_reg_free' ) );
check( "The new member's WP user gets the level's role (Subscriber)", wp_user_has_role( 'e2e_reg_free', 'subscriber' ) );

//19. The form's level changed to the Editor level (the level hash of the free level is kept).
$response = submit_registration( $free_page, 'e2e_reg_tampered', array_merge( $free_fields, array( 'swpm_membership_level' => $editor, 'level_identifier' => md5( $editor ) ) ) );
check( 'A registration with a changed level is rejected', false !== strpos( $response['body'], 'Security check failed for membership level validation' ) );
check( 'A registration with a changed level creates no member and no WP user', null === member_level_by_user_name( 'e2e_reg_tampered' ) && null === wp_user_roles( 'e2e_reg_tampered' ) );

//20. The level hash made with the old method (MD5 of the site's swpm_private_key_one and the level), as in the security report.
//The test reads the key from the database. In the report, the attacker recovers it by brute force, because uniqid() makes it predictable.
$old_key  = trim( wp_cli( 'option get swpm_private_key_one' ) );
$response = submit_registration( $free_page, 'e2e_reg_forged', array( 'swpm_membership_level' => $editor, 'swpm_level_hash' => md5( $old_key . '|' . $editor ), 'level_identifier' => md5( $editor ) ) );
check( 'A level hash made with the old method (MD5 of the key and the level) is rejected', false !== strpos( $response['body'], 'Security check failed for membership level validation' ) );
check( 'A forged level hash creates no member and no Editor WP user', null === member_level_by_user_name( 'e2e_reg_forged' ) && ! wp_user_has_role( 'e2e_reg_forged', 'editor' ) );

//21. Two different level values: the signed one ("membership_level", the free level) and "swpm_membership_level" (the Editor level).
submit_registration( $free_page, 'e2e_reg_two_levels', array_merge( $free_fields, array( 'membership_level' => $free_level, 'swpm_membership_level' => $editor ) ) );
check( 'With two different level values, the member is not added to the Editor level', $editor !== (string) member_level_by_user_name( 'e2e_reg_two_levels' ) );
check( 'With two different level values, the WP user does not get the Editor role', ! wp_user_has_role( 'e2e_reg_two_levels', 'editor' ) );

//22. A level-specific form for a level with the Administrator role.
$admin_page   = 'page_id=' . $ids['reg_admin_page_id'];
$admin_fields = registration_form_fields( $admin_page );
submit_registration( $admin_page, 'e2e_reg_admin', $admin_fields );
check( 'A registration for a level with the Administrator role does not create an administrator', ! wp_user_has_role( 'e2e_reg_admin', 'administrator' ) );

//23. Completing a paid registration (the link sent after the payment) for the Editor level.
$paid_page   = $free_page . '&member_id=' . $ids['reg_paid_member_id'] . '&code=' . $ids['reg_paid_code'];
$paid_fields = registration_form_fields( $paid_page );
check( "The paid registration form shows the paid member's level", $editor === $paid_fields['swpm_membership_level'] );
submit_registration( $paid_page, 'e2e_reg_paid', $paid_fields );
check( 'Completing a paid registration saves the username on the paid member record', 'e2e_reg_paid' === member_value( $ids['reg_paid_member_id'], 'user_name' ) );
check( "Completing a paid registration keeps the paid level and gives the level's role (Editor)", $editor === (string) member_value( $ids['reg_paid_member_id'], 'membership_level' ) && wp_user_has_role( 'e2e_reg_paid', 'editor' ) );

echo "--- PayPal Standard: member ID (swpm_id) in the custom field ---\n";

//The custom field is sent by the buyer's browser, so its swpm_id can be changed. This value is from the security report (stored XSS in the payments list).
$bad_member_id = custom_field_value( '0"><svg/onload=confirm(4893)>' );
$sub_button    = (string) $ids['sub_button_id'];
$buynow_member = (string) $ids['pp_buynow_member_id'];
$sub_member    = (string) $ids['pp_sub_member_id'];
$bad_refund    = (string) $ids['pp_bad_id_refund_member_id'];
$bad_cancel    = (string) $ids['pp_bad_id_cancel_member_id'];

//24. Buy Now by a logged-in member (their member ID is in the custom field, the PayPal email is different).
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'pp-payer-buynow@example.com' ), '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-MEMBER-BUYNOW-1', '{SWPM_ID}' => $buynow_member ) );
check( 'Buy Now with the member ID of a logged-in member: the member is renewed (active)', 'active' === member_value( $buynow_member, 'account_state' ) );
check( 'Buy Now with the member ID of a logged-in member: the payment record has that member ID, and no other member is created', $buynow_member === (string) txn_meta( 'E2E-MEMBER-BUYNOW-1', 'member_id' ) && 0 === member_count_by_email( 'pp-payer-buynow@example.com' ) );

//25. Buy Now with an invalid member ID (from the security report).
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'bad-id-buynow@example.com' ), '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-BAD-ID-BUYNOW-1', '{SWPM_ID}' => $bad_member_id ) );
$bad_buynow_member = (string) member_id_by_email( 'bad-id-buynow@example.com' );
check( 'Buy Now with an invalid member ID: the payment is recorded', 1 === txn_count( 'E2E-BAD-ID-BUYNOW-1' ) );
check( 'Buy Now with an invalid member ID: the invalid ID is ignored and the buyer gets a member account', '' !== $bad_buynow_member );
check( 'Buy Now with an invalid member ID: the payment record has the member ID of that account (not the invalid value)', '' !== $bad_buynow_member && $bad_buynow_member === (string) txn_meta( 'E2E-BAD-ID-BUYNOW-1', 'member_id' ) );

//26. A subscription by a logged-in member, in the order PayPal sent it in the fixtures: the first payment, then the signup.
$sub_values = array( '{PAYER_EMAIL}' => rawurlencode( 'pp-payer-sub@example.com' ), '{BUTTON_ID}' => $sub_button, '{LEVEL_ID}' => $level_id, '{SUBSCR_ID}' => 'I-E2E-MEMBER', '{SWPM_ID}' => $sub_member );
send_ipn( array_merge( $sub_values, array( '{TXN_ID}' => 'E2E-MEMBER-SUBPAY-1' ) ), 'subscr-payment-live.txt' );
check( "A subscription's first payment with the member ID of a logged-in member is recorded with that member ID", $sub_member === (string) txn_meta( 'E2E-MEMBER-SUBPAY-1', 'member_id' ) );
send_ipn( $sub_values, 'subscr-signup-live.txt' );
check( 'A subscription signup with the member ID of a logged-in member renews that member (active, with the subscription ID)', 'active' === member_value( $sub_member, 'account_state' ) && 'I-E2E-MEMBER' === member_value( $sub_member, 'subscr_id' ) );
check( 'The subscription agreement record has that member ID, and no other member is created', $sub_member === (string) txn_meta( 'ppstd-sub-I-E2E-MEMBER', 'member_id' ) && 0 === member_count_by_email( 'pp-payer-sub@example.com' ) );

//27. A full refund of that first payment, then the cancellation of the subscription.
wp_cli( 'option update swpm_e2e_last_refund_member_id none' );
send_ipn( array_merge( $sub_values, array( '{TXN_ID}' => 'E2E-MEMBER-SUBREFUND-1', '{PARENT_TXN_ID}' => 'E2E-MEMBER-SUBPAY-1' ) ), 'subscr-refund-live.txt' );
check( 'A refund of a subscription payment marks the payment record as Refunded', 'Refunded' === txn_meta( 'E2E-MEMBER-SUBPAY-1', 'status' ) );
check( 'A refund of a subscription payment deactivates the member (default refund setting)', 'inactive' === member_value( $sub_member, 'account_state' ) );
check( 'The refund passes the member ID to the swpm_payment_refunded action', $sub_member === trim( wp_cli( 'option get swpm_e2e_last_refund_member_id' ) ) );
send_ipn( $sub_values, 'subscr-cancel-live.txt' );
check( "A subscription cancellation updates the agreement record's status", in_array( txn_meta( 'ppstd-sub-I-E2E-MEMBER', 'subscr_status' ), array( 'canceled', 'cancelled' ), true ) );

//28. A subscription signup with an invalid member ID, from a new buyer.
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'bad-id-sub@example.com' ), '{BUTTON_ID}' => $sub_button, '{LEVEL_ID}' => $level_id, '{SUBSCR_ID}' => 'I-E2E-BAD-SIGNUP', '{SWPM_ID}' => $bad_member_id ), 'subscr-signup-live.txt' );
$bad_sub_member = (string) member_id_by_email( 'bad-id-sub@example.com' );
check( 'A subscription signup with an invalid member ID: the invalid ID is ignored and the buyer gets a member account', '' !== $bad_sub_member );
check( 'A subscription signup with an invalid member ID: the agreement record has the member ID of that account (not the invalid value)', '' !== $bad_sub_member && $bad_sub_member === (string) txn_meta( 'ppstd-sub-I-E2E-BAD-SIGNUP', 'member_id' ) );

//29. A subscription payment with an invalid member ID, for an existing subscription (the member has the subscription ID).
$bad_refund_values = array( '{PAYER_EMAIL}' => rawurlencode( 'pp-bad-refund@example.com' ), '{BUTTON_ID}' => $sub_button, '{LEVEL_ID}' => $level_id, '{SUBSCR_ID}' => 'I-E2E-BAD-REFUND', '{SWPM_ID}' => $bad_member_id );
send_ipn( array_merge( $bad_refund_values, array( '{TXN_ID}' => 'E2E-BAD-ID-SUBPAY-1' ) ), 'subscr-payment-live.txt' );
check( 'A subscription payment with an invalid member ID is recorded with the member ID of the subscription (not the invalid value)', $bad_refund === (string) txn_meta( 'E2E-BAD-ID-SUBPAY-1', 'member_id' ) );

//30. A refund of that payment, with the invalid member ID.
wp_cli( 'option update swpm_e2e_last_refund_member_id none' );
send_ipn( array_merge( $bad_refund_values, array( '{TXN_ID}' => 'E2E-BAD-ID-SUBREFUND-1', '{PARENT_TXN_ID}' => 'E2E-BAD-ID-SUBPAY-1' ) ), 'subscr-refund-live.txt' );
check( 'A refund with an invalid member ID marks the payment record as Refunded', 'Refunded' === txn_meta( 'E2E-BAD-ID-SUBPAY-1', 'status' ) );
check( 'A refund with an invalid member ID still deactivates the member of the subscription', 'inactive' === member_value( $bad_refund, 'account_state' ) );
check( 'A refund with an invalid member ID passes the member ID of the subscription to the swpm_payment_refunded action', $bad_refund === trim( wp_cli( 'option get swpm_e2e_last_refund_member_id' ) ) );

//31. A cancellation with an invalid member ID (no-expiry level: the member is deactivated).
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'pp-bad-cancel@example.com' ), '{BUTTON_ID}' => $sub_button, '{LEVEL_ID}' => $level_id, '{SUBSCR_ID}' => 'I-E2E-BAD-CANCEL', '{SWPM_ID}' => $bad_member_id ), 'subscr-cancel-live.txt' );
check( 'A cancellation with an invalid member ID still deactivates the member of the subscription (no-expiry level)', 'inactive' === member_value( $bad_cancel, 'account_state' ) );

echo "--- Admin roles: delegated managers (the plugin's dashboard opened to Contributors) ---\n";

//The site's "Admin Dashboard Access Permission" is lowered to Contributors (setup-site.php), like in the two security reports.
//A delegated manager must not be able to give anyone (themselves included) a WordPress role with admin powers.
$owner_admin_level = (string) $ids['owner_admin_level_id'];
$mgr_target_level  = (string) $ids['mgr_target_level_id'];

//32. Creating membership levels (report 1, step 1: a level with the administrator role).
$session = wp_login_session( 'e2e_mgr_level' );
$form    = admin_request( $session, '/wp-admin/admin.php?page=simple_wp_membership_levels&level_action=add' );
check( 'A delegated manager (Contributor) can log in and open the Add Membership Level form', null !== form_field_value( $form['body'], '_wpnonce_create_swpmlevel_admin_end' ) );
create_level_in_dashboard( $session, 'E2E Manager Admin Role Level', 'administrator' );
check( 'A delegated manager cannot create a level with the administrator role', null === level_role_by_alias( 'E2E Manager Admin Role Level' ) );
create_level_in_dashboard( $session, 'E2E Manager Custom Admin Role Level', 'e2e_user_manager' );
check( 'A delegated manager cannot create a level with a role that has an admin power (promote_users)', null === level_role_by_alias( 'E2E Manager Custom Admin Role Level' ) );
create_level_in_dashboard( $session, 'E2E Manager Editor Level', 'editor' );
check( 'A delegated manager can still create a level with a normal role (Editor)', 'editor' === level_role_by_alias( 'E2E Manager Editor Level' ) );

//33. Editing a member's level (report 1, step 2: the manager edits their own member record).
$session  = wp_login_session( 'e2e_mgr_edit' );
$mgr_edit = $ids['mgr_edit_member_id'];
edit_member_level_in_dashboard( $session, $mgr_edit, 'e2e_mgr_edit@example.com', $mgr_target_level );
check( 'A delegated manager can still move a member to a normal level', $mgr_target_level === (string) member_value( $mgr_edit, 'membership_level' ) );
edit_member_level_in_dashboard( $session, $mgr_edit, 'e2e_mgr_edit@example.com', $owner_admin_level );
check( 'A delegated manager cannot move a member to a level with the administrator role', $mgr_target_level === (string) member_value( $mgr_edit, 'membership_level' ) );
check( "The delegated manager's WP user does not become an administrator (member edit)", ! wp_user_has_role( 'e2e_mgr_edit', 'administrator' ) );

//34. The bulk level change (report 2: to level 1, the built-in level with the administrator role).
$session = wp_login_session( 'e2e_mgr_bulk_one' );
bulk_change_level_in_dashboard( $session, $ids['mgr_bulk_one_level_id'], 1 );
check( 'A delegated manager cannot bulk move members to level 1 (administrator role)', (string) $ids['mgr_bulk_one_level_id'] === (string) member_value( $ids['mgr_bulk_one_member_id'], 'membership_level' ) && ! wp_user_has_role( 'e2e_mgr_bulk_one', 'administrator' ) );
$session = wp_login_session( 'e2e_mgr_bulk_owner' );
bulk_change_level_in_dashboard( $session, $ids['mgr_bulk_owner_level_id'], $owner_admin_level );
check( "A delegated manager cannot bulk move members to the site owner's level with the administrator role", (string) $ids['mgr_bulk_owner_level_id'] === (string) member_value( $ids['mgr_bulk_owner_member_id'], 'membership_level' ) && ! wp_user_has_role( 'e2e_mgr_bulk_owner', 'administrator' ) );
bulk_change_level_in_dashboard( $session, $ids['mgr_bulk_normal_level_id'], $mgr_target_level );
check( 'A delegated manager can still bulk move members to a normal level', $mgr_target_level === (string) member_value( $ids['mgr_bulk_normal_member_id'], 'membership_level' ) );

//35. Payment buttons: a payment for a level gives the level's role, so a manager must not sell (or buy) a level with an admin role.
$session = wp_login_session( 'e2e_mgr_button' );
create_payment_button_in_dashboard( $session, 'E2E Manager Owner Level Button', $owner_admin_level );
check( 'A delegated manager cannot create a payment button for a level with the administrator role', 0 === payment_button_count( 'E2E Manager Owner Level Button', $owner_admin_level ) );
create_payment_button_in_dashboard( $session, 'E2E Manager Level 1 Button', 1 );
check( 'A delegated manager cannot create a payment button for level 1 (administrator role)', 0 === payment_button_count( 'E2E Manager Level 1 Button', 1 ) );
create_payment_button_in_dashboard( $session, 'E2E Manager Normal Button', $mgr_target_level );
check( 'A delegated manager can still create a payment button for a normal level', 1 === payment_button_count( 'E2E Manager Normal Button', $mgr_target_level ) );

//36. The site owner (administrator) keeps full control: a level with the administrator role is the owner's choice.
$session = wp_login_session( 'e2e_owner' );
create_level_in_dashboard( $session, 'E2E Owner New Admin Level', 'administrator' );
check( 'The site owner can still create a level with the administrator role', 'administrator' === level_role_by_alias( 'E2E Owner New Admin Level' ) );
edit_member_level_in_dashboard( $session, $ids['admin_edit_member_id'], 'admin-edit@example.com', $owner_admin_level );
check( 'The site owner can still move a member to a level with the administrator role', $owner_admin_level === (string) member_value( $ids['admin_edit_member_id'], 'membership_level' ) );
bulk_change_level_in_dashboard( $session, $ids['admin_bulk_one_level_id'], 1 );
check( 'Nobody can bulk move members to level 1, not even the site owner (the plugin never puts members in level 1)', (string) $ids['admin_bulk_one_level_id'] === (string) member_value( $ids['admin_bulk_one_member_id'], 'membership_level' ) );

echo "--- PayPal Standard: the subscription terms and the currency (security report of 2026-12-07, part 1) ---\n";

//The subscribe form is plain HTML, so the buyer can change the amount, the billing period, the number of payments, the trial
//and the currency before PayPal gets it. The signup IPN must match the button. Payments must be in the button's currency.
$trial_sub_button = (string) $ids['trial_sub_button_id'];
$price_victim     = (string) $ids['pp_price_victim_member_id'];
$victim_level     = (string) member_value( $price_victim, 'membership_level' );
//The signup fixture: 19.95 a month ({AMOUNT}), 2 payments, no trial. The extra keys change other values of the fixture.
$add_trial = function ( $amount, $period ) {
	return array( 'recurring=1&' => 'recurring=1&amount1=' . $amount . '&mc_amount1=' . $amount . '&period1=' . $period . '&' );
};
$signup = function ( $email, $subscr_id, $changes = array(), $button = null ) use ( $sub_button, $level_id ) {
	send_ipn( array_merge( array( '{PAYER_EMAIL}' => rawurlencode( $email ), '{BUTTON_ID}' => null === $button ? $sub_button : $button, '{LEVEL_ID}' => $level_id, '{SUBSCR_ID}' => $subscr_id ), $changes ), 'subscr-signup-live.txt' );
};
$signup_rejected = function ( $email, $subscr_id ) {
	return 0 === member_count_by_email( $email ) && 0 === txn_count( 'ppstd-sub-' . $subscr_id );
};

//37. A signup for 0.01 a month on the 19.95 a month button (from the report).
$signup( 'price-low@example.com', 'I-E2E-PRICE-LOW', array( '{AMOUNT}' => '0.01' ) );
check( 'A subscription signup with a lower amount than the button creates no member', $signup_rejected( 'price-low@example.com', 'I-E2E-PRICE-LOW' ) );

//38. The same with the member ID of another member (from the report: that member got the level, then lost it when the buyer cancelled).
$signup( 'price-low-other@example.com', 'I-E2E-PRICE-LOW-OTHER', array( '{AMOUNT}' => '0.01', '{SWPM_ID}' => $price_victim ) );
check( 'A subscription signup with a lower amount does not change the member in the custom field', $victim_level === (string) member_value( $price_victim, 'membership_level' ) && '' === (string) member_value( $price_victim, 'subscr_id' ) );

//39. The right amount in another currency.
$signup( 'currency-sub@example.com', 'I-E2E-CURRENCY', array( '{CURRENCY}' => 'JPY' ) );
check( "A subscription signup in another currency than the button's creates no member", $signup_rejected( 'currency-sub@example.com', 'I-E2E-CURRENCY' ) );

//40. The right amount, but per year instead of per month.
$signup( 'period-sub@example.com', 'I-E2E-PERIOD', array( 'period3=1+M' => 'period3=1+Y' ) );
check( 'A subscription signup with a longer billing period than the button creates no member', $signup_rejected( 'period-sub@example.com', 'I-E2E-PERIOD' ) );

//41. One payment instead of the button's two.
$signup( 'recur-sub@example.com', 'I-E2E-RECUR', array( 'recur_times=2' => 'recur_times=1' ) );
check( 'A subscription signup with fewer payments than the button creates no member', $signup_rejected( 'recur-sub@example.com', 'I-E2E-RECUR' ) );

//42. A free trial added to a button without a trial (the buyer could cancel before the first payment).
$signup( 'added-trial@example.com', 'I-E2E-ADDED-TRIAL', $add_trial( '0.00', '1+M' ) );
check( 'A subscription signup with a trial the button does not have creates no member', $signup_rejected( 'added-trial@example.com', 'I-E2E-ADDED-TRIAL' ) );

//43. The button with a paid trial (5.00 for 7 days): the right trial is accepted.
$signup( 'trial-ok@example.com', 'I-E2E-TRIAL-OK', $add_trial( '5.00', '7+D' ), $trial_sub_button );
check( "A subscription signup with the button's trial creates the member", 1 === member_count_by_email( 'trial-ok@example.com' ) && 1 === txn_count( 'ppstd-sub-I-E2E-TRIAL-OK' ) );

//44. A cheaper trial.
$signup( 'trial-cheap@example.com', 'I-E2E-TRIAL-CHEAP', $add_trial( '0.00', '7+D' ), $trial_sub_button );
check( 'A subscription signup with a cheaper trial than the button creates no member', $signup_rejected( 'trial-cheap@example.com', 'I-E2E-TRIAL-CHEAP' ) );

//45. A longer trial.
$signup( 'trial-long@example.com', 'I-E2E-TRIAL-LONG', $add_trial( '5.00', '1+Y' ), $trial_sub_button );
check( 'A subscription signup with a longer trial than the button creates no member', $signup_rejected( 'trial-long@example.com', 'I-E2E-TRIAL-LONG' ) );

//46. Buy Now: the right amount in another currency (from the report: 49 JPY for a 49.00 USD level).
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'currency-buynow@example.com' ), '{CURRENCY}' => 'JPY', '{BUTTON_ID}' => $button_id, '{LEVEL_ID}' => $level_id, '{TXN_ID}' => 'E2E-CURRENCY-BUYNOW-1' ) );
check( "A Buy Now payment in another currency than the button's is rejected", 0 === txn_count( 'E2E-CURRENCY-BUYNOW-1' ) && 0 === member_count_by_email( 'currency-buynow@example.com' ) );

//47. A subscription payment in another currency.
send_ipn( array( '{PAYER_EMAIL}' => rawurlencode( 'currency-subpay@example.com' ), '{CURRENCY}' => 'JPY', '{BUTTON_ID}' => $sub_button, '{LEVEL_ID}' => $level_id, '{SUBSCR_ID}' => 'I-E2E-CURRENCY-PAY', '{TXN_ID}' => 'E2E-CURRENCY-SUBPAY-1' ), 'subscr-payment-live.txt' );
check( "A subscription payment in another currency than the button's is not recorded", 0 === txn_count( 'E2E-CURRENCY-SUBPAY-1' ) );

//48. A subscription with unlimited payments (PayPal sends no recur_times) by a logged-out buyer, in the order PayPal sent it: the first payment, then the signup.
$unlimited_values = array( '{PAYER_EMAIL}' => rawurlencode( 'unlimited-sub@example.com' ), '{BUTTON_ID}' => (string) $ids['unlimited_sub_button_id'], '{LEVEL_ID}' => $level_id, '{SUBSCR_ID}' => 'I-E2E-UNLIMITED' );
send_ipn( array_merge( $unlimited_values, array( '{TXN_ID}' => 'E2E-UNLIMITED-SUBPAY-1' ) ), 'subscr-payment-unlimited-live.txt' );
check( 'The first payment of a subscription with unlimited payments is recorded', 1 === txn_count( 'E2E-UNLIMITED-SUBPAY-1' ) );
send_ipn( $unlimited_values, 'subscr-signup-unlimited-live.txt' );
$unlimited_member = (string) member_id_by_email( 'unlimited-sub@example.com' );
check( 'A subscription signup with unlimited payments creates the member, with the subscription ID', '' !== $unlimited_member && 'I-E2E-UNLIMITED' === member_value( $unlimited_member, 'subscr_id' ) );
check( 'The agreement record of a subscription with unlimited payments has the new member ID', '' !== $unlimited_member && $unlimited_member === (string) txn_meta( 'ppstd-sub-I-E2E-UNLIMITED', 'member_id' ) );

//49. A number of payments added to the button with unlimited payments.
send_ipn( array_merge( $unlimited_values, array( '{PAYER_EMAIL}' => rawurlencode( 'unlimited-limited@example.com' ), '{SUBSCR_ID}' => 'I-E2E-UNLIMITED-LIMITED', 'recurring=1&' => 'recurring=1&recur_times=2&' ) ), 'subscr-signup-unlimited-live.txt' );
check( 'A subscription signup with a number of payments on a button with unlimited payments creates no member', $signup_rejected( 'unlimited-limited@example.com', 'I-E2E-UNLIMITED-LIMITED' ) );

//50. A renewal payment of the subscription of test 48, for an expired member. PayPal's renewal IPN has the same fields as the first payment, with a new txn_id.
$db->query( "UPDATE {$prefix}swpm_members_tbl SET subscription_starts = '2020-01-01', account_state = 'expired' WHERE member_id = " . (int) $unlimited_member );
send_ipn( array_merge( $unlimited_values, array( '{TXN_ID}' => 'E2E-UNLIMITED-SUBPAY-2' ) ), 'subscr-payment-unlimited-live.txt' );
check( 'A PayPal Standard renewal payment is recorded with the member ID of the subscription', '' !== $unlimited_member && 1 === txn_count( 'E2E-UNLIMITED-SUBPAY-2' ) && $unlimited_member === (string) txn_meta( 'E2E-UNLIMITED-SUBPAY-2', 'member_id' ) );
check( "A PayPal Standard renewal payment updates the member's access start date and activates the account", '2020-01-01' !== member_value( $unlimited_member, 'subscription_starts' ) && 'active' === member_value( $unlimited_member, 'account_state' ) );
check( 'A PayPal Standard renewal payment creates no other member', 1 === member_count_by_email( 'unlimited-sub@example.com' ) );

echo "--- Registration form: the paid form's level hash (security report of 2026-12-23) ---\n";

//The paid registration form (the link sent after the payment) has a level hash. Posted again without the link's member_id and code,
//the registration was handled like a level-specific form, so one purchase gave any number of new accounts on the paid level.
//The level-specific form of test 18 and the paid registrations of tests 23 and 52 must keep working.
$no_new_editor = function ( $user_name ) {
	return null === member_level_by_user_name( $user_name ) && ! wp_user_has_role( $user_name, 'editor' );
};

//51. The level fields of the paid form of test 23 (the buyer has completed the registration), posted again without the link.
$response = submit_registration( $free_page, 'e2e_reg_reuse_used', $paid_fields );
check( "The level hash of a used paid registration form, posted without the link, is rejected", false !== strpos( $response['body'], 'Security check failed for membership level validation' ) );
check( "The level hash of a used paid registration form creates no member and no Editor WP user", $no_new_editor( 'e2e_reg_reuse_used' ) );

//52. A buyer who hasn't completed the registration yet posts the paid form's level fields without the link, then completes the registration normally.
$pending_paid_page   = $free_page . '&member_id=' . $ids['reg_paid_pending_member_id'] . '&code=' . $ids['reg_paid_pending_code'];
$pending_paid_fields = registration_form_fields( $pending_paid_page );
$response            = submit_registration( $free_page, 'e2e_reg_reuse_pending', $pending_paid_fields );
check( "The level hash of a paid registration form, posted without the link, is rejected", false !== strpos( $response['body'], 'Security check failed for membership level validation' ) );
check( "The level hash of a paid registration form creates no member and no Editor WP user", $no_new_editor( 'e2e_reg_reuse_pending' ) );
submit_registration( $pending_paid_page, 'e2e_reg_paid_pending', $pending_paid_fields );
check( "The buyer can still complete the paid registration with the link afterwards (Editor level and role)", 'e2e_reg_paid_pending' === member_value( $ids['reg_paid_pending_member_id'], 'user_name' ) && $editor === (string) member_value( $ids['reg_paid_pending_member_id'], 'membership_level' ) && wp_user_has_role( 'e2e_reg_paid_pending', 'editor' ) );

//53. A level hash in the 4.9.4 format (HMAC-SHA256 of the level only, with the site's key): the hash every paid form showed until now.
//Buyers already have these, so they must stop working (the key itself is not changed).
$key      = trim( wp_cli( 'option get swpm_private_key_one' ) );
$response = submit_registration( $free_page, 'e2e_reg_old_hmac', array( 'swpm_membership_level' => $editor, 'swpm_level_hash' => hash_hmac( 'sha256', $editor, $key ), 'level_identifier' => md5( $editor ) ) );
check( 'A level hash in the 4.9.4 format (HMAC of the level only) is rejected', false !== strpos( $response['body'], 'Security check failed for membership level validation' ) );
check( 'A level hash in the 4.9.4 format creates no member and no Editor WP user', $no_new_editor( 'e2e_reg_old_hmac' ) );

echo "--- Admin roles: a delegated manager edits a member without changing the level (security report of 2026-12-28) ---\n";

//The member edit only checked the level when it changed. With the same level, a delegated manager (the dashboard is opened to
//Contributors, see setup-site.php) could set a new password or email on a member linked to an administrator, then log in as that administrator.
//The member's WP user is the one with the member's username (see SwpmUtils::update_wp_user()).
$pass_level   = (string) $ids['mgr_pass_level_id'];
$new_password = array( 'password' => 'E2e-Taken-Over-456!', 'password_re' => 'E2e-Taken-Over-456!' );
//True when the WP user and the member record still have the same password and email as before the request.
$unchanged = function ( $user_name, $member_id, $before ) {
	return $before === array( wp_user_value( $user_name, 'user_pass' ), wp_user_value( $user_name, 'user_email' ), member_value( $member_id, 'password' ), member_value( $member_id, 'email' ) );
};
$values = function ( $user_name, $member_id ) {
	return array( wp_user_value( $user_name, 'user_pass' ), wp_user_value( $user_name, 'user_email' ), member_value( $member_id, 'password' ), member_value( $member_id, 'email' ) );
};
$session = wp_login_session( 'e2e_mgr_pass' );

//54. A member linked to an administrator: a new password (the report), then a new email (the next step to a password reset).
$target = $ids['pass_admin_target_member_id'];
$before = $values( 'e2e_pass_admin', $target );
edit_member_in_dashboard( $session, $target, 'e2e_pass_admin@example.com', $pass_level, $new_password );
check( "A delegated manager cannot set a new password on a member linked to an administrator (the administrator's password is unchanged)", $unchanged( 'e2e_pass_admin', $target, $before ) );
edit_member_in_dashboard( $session, $target, 'taken-over-admin@example.com', $pass_level, array() );
check( "A delegated manager cannot change the email of a member linked to an administrator (the administrator's email is unchanged)", $unchanged( 'e2e_pass_admin', $target, $before ) );

//55. A member linked to a WP user with an admin power (custom role with promote_users), and a member on a level with the administrator role.
$target = $ids['pass_usermgr_target_member_id'];
$before = $values( 'e2e_pass_usermgr', $target );
edit_member_in_dashboard( $session, $target, 'e2e_pass_usermgr@example.com', $pass_level, $new_password );
check( 'A delegated manager cannot set a new password on a member linked to a WP user with an admin power (promote_users)', $unchanged( 'e2e_pass_usermgr', $target, $before ) );
$target = $ids['pass_admin_level_target_member_id'];
$before = $values( 'e2e_pass_admin_level', $target );
edit_member_in_dashboard( $session, $target, 'e2e_pass_admin_level@example.com', $owner_admin_level, $new_password );
check( 'A delegated manager cannot set a new password on a member of a level with the administrator role (level unchanged)', $unchanged( 'e2e_pass_admin_level', $target, $before ) );

//56. Still allowed: the delegated manager edits a normal member, and the site owner edits the member linked to an administrator.
$target = $ids['pass_normal_target_member_id'];
$before = $values( 'e2e_pass_normal', $target );
edit_member_in_dashboard( $session, $target, 'e2e_pass_normal@example.com', $pass_level, $new_password );
check( "A delegated manager can still set a new password on a normal member (the member's WP user password changes too)", ! $unchanged( 'e2e_pass_normal', $target, $before ) && $before[0] !== wp_user_value( 'e2e_pass_normal', 'user_pass' ) );
$session = wp_login_session( 'e2e_owner' );
$target  = $ids['pass_admin_target_member_id'];
$before  = $values( 'e2e_pass_admin', $target );
edit_member_in_dashboard( $session, $target, 'e2e_pass_admin@example.com', $pass_level, $new_password );
check( 'The site owner can still set a new password on a member linked to an administrator', $before[0] !== wp_user_value( 'e2e_pass_admin', 'user_pass' ) );

echo "--- Admin AJAX actions: the debug log reset (WordPress.org security report of 2026-12-28) ---\n";

//The debug log reset only checked its nonce, and the plugin prints that nonce on most wp-admin pages, also on a Subscriber's profile page.
//The other admin AJAX actions are tested in tests/phpunit/tests/test-admin-ajax-permissions.php.
//Opens a wp-admin page, takes the reset nonce from it (when it has one) and sends the reset request. Returns the response.
$reset_logs = function ( $session, $page ) {
	$html  = admin_request( $session, $page );
	$nonce = preg_match( '/swpm_reset_logs_vars = \{[^}]*"nonce":"([a-z0-9]+)"/', $html['body'], $match ) ? $match[1] : '';
	return admin_request( $session, '/wp-admin/admin-ajax.php', array( 'action' => 'swpm_reset_log_action', 'nonce' => $nonce ) );
};
$log_file = $wp_path . '/wp-content/plugins/simple-membership/logs/log-' . trim( wp_cli( 'option pluck swpm-settings log-file-suffix' ) ) . '.txt';
$log_has  = function ( $marker ) use ( $log_file ) {
	return false !== strpos( (string) file_get_contents( $log_file ), $marker );
};
file_put_contents( $log_file, "e2e-log-marker\n", FILE_APPEND );
check( 'The debug log has the test line before the reset requests', $log_has( 'e2e-log-marker' ) );

//57. A Subscriber, with the nonce from their own profile page.
$session  = wp_login_session( 'e2e_ajax_subscriber' );
$response = admin_request( $session, '/wp-admin/profile.php' );
check( 'The Subscriber is logged in and can open their profile page', 200 === $response['status'] );
$response = $reset_logs( $session, '/wp-admin/profile.php' );
check( 'A Subscriber cannot reset the debug logs', false === strpos( $response['body'], '"success":true' ) && $log_has( 'e2e-log-marker' ) );

//58. Still allowed: a delegated manager, from the plugin's settings page.
$response = $reset_logs( wp_login_session( 'e2e_ajax_mgr' ), '/wp-admin/admin.php?page=simple_wp_membership_settings' );
check( 'A delegated manager can still reset the debug logs', false !== strpos( $response['body'], '"success":true' ) && ! $log_has( 'e2e-log-marker' ) );

echo "--- The default account status settings saved as an empty value (forum report of 2026-12) ---\n";

//The renewal payments and the new paid members are tested in tests/phpunit/tests/test-default-account-status.php.
//Changes plugin settings directly in the database (null removes the setting). WP-CLI doesn't run the settings page's sanitize callback.
$change_settings = function ( $changes ) {
	$code = '$s = get_option( \'swpm-settings\' );';
	foreach ( $changes as $key => $value ) {
		$code .= null === $value ? " unset( \$s['{$key}'] );" : " \$s['{$key}'] = '{$value}';";
	}
	wp_cli( 'eval ' . escapeshellarg( $code . ' update_option( \'swpm-settings\', $s );' ) );
};
$saved_setting = function ( $key ) {
	global $prefix;
	$settings = unserialize( db_value( "SELECT option_value FROM {$prefix}options WHERE option_name = 'swpm-settings'" ) );
	return isset( $settings[ $key ] ) ? $settings[ $key ] : null;
};
$status_by_user_name = function ( $user_name ) {
	global $prefix;
	return db_value( "SELECT account_state FROM {$prefix}swpm_members_tbl WHERE user_name = ?", 's', array( $user_name ) );
};

//59. The first wp-admin page of a new install: no Stripe signing secret and no status settings yet. The Stripe notice check saves the settings.
$change_settings( array( 'default-account-status' => null, 'default-account-status-after-payment' => null, 'stripe-webhook-signing-secret' => null, 'stripe_webhook_signing_key_config_required' => null ) );
$session = wp_login_session( 'e2e_owner' );
admin_request( $session, '/wp-admin/profile.php' );
check( 'The first wp-admin page of a new install saves the plugin settings (the Stripe notice check)', 'no' === $saved_setting( 'stripe_webhook_signing_key_config_required' ) );
check( 'The first wp-admin page of a new install does not save the status settings as empty', 'active' === $saved_setting( 'default-account-status' ) && 'active' === $saved_setting( 'default-account-status-after-payment' ) );

//60. A front-end registration with the setting empty, then Pending.
$change_settings( array( 'default-account-status' => '' ) );
submit_registration( $free_page, 'e2e_status_empty', $free_fields );
check( 'A registration with an empty Default Account Status setting creates an active member', 'active' === $status_by_user_name( 'e2e_status_empty' ) );
$change_settings( array( 'default-account-status' => 'pending' ) );
submit_registration( $free_page, 'e2e_status_pending', $free_fields );
check( 'A registration with the Default Account Status setting on Pending creates a pending member', 'pending' === $status_by_user_name( 'e2e_status_pending' ) );

//61. A member added in the dashboard with the setting empty.
$add_page = '/wp-admin/admin.php?page=simple_wp_membership&member_action=add';
$form     = admin_request( $session, $add_page );
$change_settings( array( 'default-account-status' => '' ) );
admin_request(
	$session,
	$add_page,
	array(
		'createswpmuser'                     => 'Add New Member',
		'user_name'                          => 'e2e_status_admin_add',
		'email'                              => 'e2e_status_admin_add@example.com',
		'password'                           => 'E2e-Test-Password-123!',
		'password_re'                        => 'E2e-Test-Password-123!',
		'membership_level'                   => $free_level,
		'_wpnonce_create_swpmuser_admin_end' => (string) form_field_value( $form['body'], '_wpnonce_create_swpmuser_admin_end' ),
	)
);
check( 'A member added in the dashboard with an empty Default Account Status setting is active', 'active' === $status_by_user_name( 'e2e_status_admin_add' ) );

//62. Saving the General Settings tab keeps the selected values.
$settings_page = '/wp-admin/admin.php?page=simple_wp_membership_settings';
$form          = admin_request( $session, $settings_page );
$form_html     = (string) strstr( $form['body'], '<form action="options.php"' );
admin_request(
	$session,
	'/wp-admin/options.php',
	array(
		'tab'           => '1',
		'option_page'   => 'swpm-settings-tab-1',
		'action'        => 'update',
		'_wpnonce'      => (string) form_field_value( $form_html, '_wpnonce' ),
		'swpm-settings' => array( 'default-account-status' => 'pending', 'default-account-status-after-payment' => 'inactive' ),
	)
);
check( 'Saving the General Settings tab keeps the selected status settings', 'pending' === $saved_setting( 'default-account-status' ) && 'inactive' === $saved_setting( 'default-account-status-after-payment' ) );

echo "--- HTML saved from the dashboard forms: the direct email and the subscription buttons' warning message (WordPress 7.2, 2026-12) ---\n";

//WordPress adds slashes to the request data. The slashed HTML was passed to wp_kses_post(), and WordPress 7.2 damages attributes with slashed quotes.
//WordPress 7.2 can also change the order of the attributes, so the checks look for each attribute.
$has_all = function ( $html, $parts ) {
	$html = html_entity_decode( (string) $html, ENT_QUOTES | ENT_HTML5 );
	foreach ( $parts as $part ) {
		if ( false === strpos( $html, $part ) ) {
			echo "    Missing: {$part}\n    In:      {$html}\n";
			return false;
		}
	}
	return true;
};
$session = wp_login_session( 'e2e_owner' );

//63. The direct email body. "View Recipient List" saves the body the same way as the send button, but sends no email.
$email_page = '/wp-admin/admin.php?page=simple_wp_membership&member_action=send_direct_email';
$save_email = function ( $body ) use ( $session, $email_page, $saved_setting ) {
	$form = admin_request( $session, $email_page );
	admin_request(
		$session,
		$email_page,
		array(
			'send_email_menu_target_recipients' => 'members_id',
			'send_email_members_id'             => '1',
			'send_email_subject'                => 'E2E direct email',
			'send_email_enable_html'            => 'on',
			'send_email_body'                   => $body,
			'list_recipient_list'               => 'View Recipient List',
			'swpm_send_email_nonce'             => (string) form_field_value( $form['body'], 'swpm_send_email_nonce' ),
		)
	);
	$data = $saved_setting( 'send_email_menu_data' );
	return isset( $data['send_email_body'] ) ? $data['send_email_body'] : '';
};
$email_parts = array( 'style="color: red', 'href="https://example.com/page?a=1&b=2"', 'src="https://example.com/photo.jpg"', 'alt="Dad\'s "best" photo"', 'It\'s "quoted"', 'C:\folder' );
$saved_email = $save_email( '<p style="color: red">It\'s "quoted" <a href="https://example.com/page?a=1&amp;b=2">link</a> C:\folder</p><img src="https://example.com/photo.jpg" alt="Dad\'s &quot;best&quot; photo" onerror="alert(1)" /><script>alert(1)</script>' );
check( 'A direct email keeps its image, link, inline style, quotes and backslash', $has_all( $saved_email, $email_parts ) );
check( 'A direct email has no extra backslashes, and the script tag and the onerror attribute are removed', 1 === substr_count( $saved_email, '\\' ) && false === stripos( $saved_email, '<script' ) && false === stripos( $saved_email, 'onerror' ) );
$form   = admin_request( $session, $email_page );
$editor = preg_match( '#<textarea[^>]*name="send_email_body"[^>]*>(.*?)</textarea>#s', $form['body'], $match ) ? html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5 ) : '';
check( 'Saving the direct email again from the editor changes nothing', '' !== $saved_email && $saved_email === $save_email( $editor ) );

//64. The warning message for an existing subscription: a Stripe button (created, then edited twice) and a new PayPal button (edited twice).
$warning_message  = 'You\'re "subscribed" <a href="https://example.com/cancel?x=1" title="Cancel &quot;it&quot; now">here</a> C:\folder';
$warning_parts    = array( 'You\'re "subscribed"', 'href="https://example.com/cancel?x=1"', 'title="Cancel "it" now"', ' C:\folder' );
$button_id_by_name = function ( $button_name ) {
	global $prefix;
	return (string) db_value( "SELECT ID FROM {$prefix}posts WHERE post_type = 'swpm_payment_button' AND post_title = ?", 's', array( $button_name ) );
};
$saved_warning = function ( $button_id ) {
	global $prefix;
	return (string) db_value( "SELECT meta_value FROM {$prefix}postmeta WHERE post_id = ? AND meta_key = 'warning_msg_for_existing_sub'", 's', array( $button_id ) );
};
//Saves the button's edit form. Without a message, the message in the form is sent back (what the browser does).
$edit_button = function ( $button_id, $type, $nonce_name, $fields, $message = null ) use ( $session, $level_id ) {
	$page = '/wp-admin/admin.php?page=simple_wp_membership_payments&tab=edit_button&button_id=' . $button_id . '&button_type=' . $type;
	$form = admin_request( $session, $page );
	admin_request(
		$session,
		$page,
		array_merge(
			array(
				'button_id'                    => $button_id,
				'membership_level_id'          => $level_id,
				'return_url'                   => '',
				'warning_msg_for_existing_sub' => null === $message ? (string) form_field_value( $form['body'], 'warning_msg_for_existing_sub' ) : $message,
				$nonce_name                    => (string) form_field_value( $form['body'], $nonce_name ),
			),
			$fields
		)
	);
};

$create_page   = '/wp-admin/admin.php?page=simple_wp_membership_payments&tab=create_new_button';
$stripe_nonce  = 'swpm_admin_add_edit_stripe_sca_subs_btn';
$stripe_fields = array( 'button_name' => 'E2E Stripe Warning Button', 'button_image_url' => '', 'stripe_plan_id' => 'price_e2e', 'stripe_trial_period' => '' );
$step_1        = admin_request( $session, $create_page );
$step_2        = admin_request( $session, $create_page, array( 'button_type' => 'stripe_sca_subscription', 'swpm_button_type_selected' => 'Next', 'swpm_admin_create_btns' => (string) form_field_value( $step_1['body'], 'swpm_admin_create_btns' ) ) );
admin_request(
	$session,
	$create_page,
	array_merge(
		$stripe_fields,
		array(
			'swpm_stripe_sca_subscription_save_submit' => 'Save Payment Data',
			$stripe_nonce                              => (string) form_field_value( $step_2['body'], $stripe_nonce ),
			'button_type'                              => 'stripe_sca_subscription',
			'membership_level_id'                      => $level_id,
			'return_url'                               => '',
			'warning_msg_for_existing_sub'             => $warning_message,
		)
	)
);
$stripe_button = $button_id_by_name( 'E2E Stripe Warning Button' );
$first_message = $saved_warning( $stripe_button );
check( "A new Stripe subscription button keeps the warning message's link, quotes and backslash", $has_all( $first_message, $warning_parts ) );
$stripe_fields['swpm_stripe_sca_subscription_edit_submit'] = 'Save Payment Data';
$edit_button( $stripe_button, 'stripe_sca_subscription', $stripe_nonce, $stripe_fields );
$edit_button( $stripe_button, 'stripe_sca_subscription', $stripe_nonce, $stripe_fields );
check( 'Editing the Stripe subscription button twice does not change the warning message', '' !== $first_message && $first_message === $saved_warning( $stripe_button ) );

//The PayPal button is not created with the form, because that sends webhook requests to PayPal. The form needs a PayPal client ID to open.
$change_settings( array( 'paypal-sandbox-client-id' => 'e2e-client-id' ) );
wp_cli( 'eval ' . escapeshellarg( 'wp_insert_post( array( \'post_type\' => \'swpm_payment_button\', \'post_status\' => \'publish\', \'post_title\' => \'E2E PayPal Warning Button\' ) );' ) );
$paypal_button = $button_id_by_name( 'E2E PayPal Warning Button' );
$paypal_nonce  = 'swpm_admin_add_edit_pp_subscription_new_btn';
$paypal_fields = array(
	'swpm_pp_subscription_new_edit_submit' => 'Save Payment Data',
	'button_name'                          => 'E2E PayPal Warning Button',
	'payment_currency'                     => 'USD',
	'recurring_billing_amount'             => '10',
	'recurring_billing_cycle'              => '1',
	'recurring_billing_cycle_term'         => 'M',
	'recurring_billing_cycle_count'        => '',
	'trial_billing_amount'                 => '',
	'trial_billing_cycle'                  => '',
	'trial_billing_cycle_term'             => 'D',
);
$edit_button( $paypal_button, 'pp_subscription_new', $paypal_nonce, $paypal_fields, $warning_message );
$first_message = $saved_warning( $paypal_button );
check( "A new PayPal subscription button keeps the warning message's link, quotes and backslash", $has_all( $first_message, $warning_parts ) );
$edit_button( $paypal_button, 'pp_subscription_new', $paypal_nonce, $paypal_fields );
check( 'Editing the PayPal subscription button again does not change the warning message', '' !== $first_message && $first_message === $saved_warning( $paypal_button ) );

echo "\n" . ( 0 === $failures ? 'All endpoint tests passed.' : "{$failures} endpoint test(s) failed." ) . "\n";
exit( 0 === $failures ? 0 : 1 );
