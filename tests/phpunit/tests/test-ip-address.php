<?php
/**
 * The visitor's IP address (SwpmUtils::get_user_ip_address()) and the failed login attempt limit that counts per IP.
 * From the terminalstate follow-up (2026-12): the Client-IP and X-Forwarded-For headers were always trusted, so a visitor
 * could avoid the limit with a new address on every attempt, or lock another visitor out by sending their address.
 * Now REMOTE_ADDR is used, unless the site owner picks a proxy header in the "Visitor IP Address Source" setting.
 */
class Test_IP_Address extends WP_UnitTestCase {

	const SERVER_KEYS  = array( 'REMOTE_ADDR', 'HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP' );
	const SETTING_KEYS = array( 'ip-address-source', 'max-failed-login-attempts', 'failed-login-attempt-lockdown-time' );

	private $saved_server   = array();
	private $saved_settings = array();

	public function set_up() {
		parent::set_up();
		foreach ( self::SERVER_KEYS as $key ) {
			$this->saved_server[ $key ] = isset( $_SERVER[ $key ] ) ? $_SERVER[ $key ] : null;
			unset( $_SERVER[ $key ] );
		}
		$settings = SwpmSettings::get_instance();
		foreach ( self::SETTING_KEYS as $key ) {
			$this->saved_settings[ $key ] = $settings->get_value( $key, null );
		}
		$settings->set_value( 'ip-address-source', 'REMOTE_ADDR' );
		$settings->set_value( 'max-failed-login-attempts', 3 );
		$settings->set_value( 'failed-login-attempt-lockdown-time', 3 );
	}

	public function tear_down() {
		foreach ( $this->saved_server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		$settings = SwpmSettings::get_instance();
		foreach ( $this->saved_settings as $key => $value ) {
			$settings->set_value( $key, $value );
		}
		remove_all_filters( 'swpm_get_user_ip_address' );
		parent::tear_down();
	}

	private function use_source( $source ) {
		SwpmSettings::get_instance()->set_value( 'ip-address-source', $source );
	}

	/** One failed login of the current visitor, through the limiter. Returns the limiter's WP_Error. */
	private function failed_login() {
		$limiter = new SwpmLimitFailedLoginAttempts();
		return $limiter->handle_login_limit_execution( new WP_Error( 'incorrect_password', 'Wrong password.' ), 'victim' );
	}

	private function is_locked_out( $wp_error ) {
		$data = $wp_error->get_error_data( 'swpm_failed_login_attempt_error' );
		return is_array( $data ) && SwpmLimitFailedLoginAttempts::ERROR_TYPE_LOCKDOWN === $data['error_type'];
	}

	public function test_by_default_the_headers_are_ignored() {
		$_SERVER['REMOTE_ADDR']          = '192.0.2.10';
		$_SERVER['HTTP_CLIENT_IP']       = '198.51.100.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.2';

		$this->assertSame( '192.0.2.10', SwpmUtils::get_user_ip_address() );
	}

	public function test_an_unknown_setting_value_uses_remote_addr() {
		$_SERVER['REMOTE_ADDR']    = '192.0.2.10';
		$_SERVER['HTTP_CLIENT_IP'] = '198.51.100.1';
		$this->use_source( 'HTTP_CLIENT_IP' );//Not one of the options.

		$this->assertSame( '192.0.2.10', SwpmUtils::get_user_ip_address() );
	}

	public function test_x_forwarded_for_uses_the_address_added_by_the_proxy() {
		//The visitor sent "203.0.113.66"; the site's proxy added the address it received the request from at the end.
		$_SERVER['REMOTE_ADDR']          = '10.0.0.5';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.66, 192.0.2.10';
		$this->use_source( 'HTTP_X_FORWARDED_FOR' );

		$this->assertSame( '192.0.2.10', SwpmUtils::get_user_ip_address() );
	}

	public function test_a_chosen_header_that_is_missing_or_not_an_ip_uses_remote_addr() {
		$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
		$this->use_source( 'HTTP_X_FORWARDED_FOR' );
		$this->assertSame( '10.0.0.5', SwpmUtils::get_user_ip_address(), 'Missing header.' );

		$_SERVER['HTTP_X_FORWARDED_FOR'] = '192.0.2.10, <script>';
		$this->assertSame( '10.0.0.5', SwpmUtils::get_user_ip_address(), 'Not an IP address.' );
	}

	public function test_cloudflare_and_x_real_ip_headers() {
		$_SERVER['REMOTE_ADDR']           = '10.0.0.5';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '2001:db8::1';
		$_SERVER['HTTP_X_REAL_IP']        = '192.0.2.20';

		$this->use_source( 'HTTP_CF_CONNECTING_IP' );
		$this->assertSame( '2001:db8::1', SwpmUtils::get_user_ip_address() );

		$this->use_source( 'HTTP_X_REAL_IP' );
		$this->assertSame( '192.0.2.20', SwpmUtils::get_user_ip_address() );
	}

	public function test_an_invalid_or_missing_remote_addr_gives_an_empty_string() {
		$this->assertSame( '', SwpmUtils::get_user_ip_address(), 'Missing (example: WP-CLI).' );

		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';
		$this->assertSame( '', SwpmUtils::get_user_ip_address() );
	}

	public function test_the_filter_still_applies() {
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';
		add_filter( 'swpm_get_user_ip_address', function () {
			return '192.0.2.99';
		} );

		$this->assertSame( '192.0.2.99', SwpmUtils::get_user_ip_address() );
	}

	public function test_a_new_forwarded_address_on_each_attempt_does_not_avoid_the_limit() {
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';

		$result = null;
		for ( $attempt = 1; $attempt <= 4; $attempt++ ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.' . $attempt;
			$_SERVER['HTTP_CLIENT_IP']       = '203.0.113.' . $attempt;
			$result                          = $this->failed_login();
		}

		$this->assertTrue( $this->is_locked_out( $result ), 'The visitor must be locked out after the allowed failed attempts.' );
	}

	public function test_sending_another_visitors_address_does_not_lock_them_out() {
		$victim_ip = '192.0.2.50';

		//The attacker fails 4 times while sending the victim's address in the headers.
		$_SERVER['REMOTE_ADDR'] = '192.0.2.66';
		for ( $attempt = 1; $attempt <= 4; $attempt++ ) {
			$_SERVER['HTTP_X_FORWARDED_FOR'] = $victim_ip;
			$_SERVER['HTTP_CLIENT_IP']       = $victim_ip;
			$this->failed_login();
		}

		//The victim connects from their own address.
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_CLIENT_IP'] );
		$_SERVER['REMOTE_ADDR'] = $victim_ip;
		$this->assertSame( 0, (int) SwpmLimitFailedLoginAttempts::get_failed_attempts_for_current_visitor() );
		$this->assertFalse( $this->is_locked_out( $this->failed_login() ) );
	}
}
