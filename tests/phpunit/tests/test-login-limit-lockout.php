<?php
/**
 * The failed login attempt limit during the lockout period.
 * A locked out visitor must be refused also when the password is correct, or the lockout doesn't pause password guessing:
 * a wrong password got the lockout message and a correct password still logged in (and cleared the failed attempts).
 * Checked on the WordPress login (the 'authenticate' filter) and on the plugin's own member login (SwpmAuth).
 */
class Test_Login_Limit_Lockout extends WP_UnitTestCase {

	const VISITOR_IP   = '192.0.2.30';
	const PASSWORD     = 'Correct-Horse-7';
	const SETTING_KEYS = array( 'enable-failed-login-attempt-limiter', 'ip-address-source', 'max-failed-login-attempts', 'failed-login-attempt-lockdown-time' );

	private $saved_remote_addr = null;
	private $saved_settings    = array();

	/** @var SwpmLimitFailedLoginAttempts The limiter with its filters added (the setting is off when the plugin loads). */
	private $limiter;

	public function set_up() {
		parent::set_up();
		$this->saved_remote_addr = isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : null;
		$_SERVER['REMOTE_ADDR']  = self::VISITOR_IP;

		$settings = SwpmSettings::get_instance();
		foreach ( self::SETTING_KEYS as $key ) {
			$this->saved_settings[ $key ] = $settings->get_value( $key, null );
		}
		$settings->set_value( 'enable-failed-login-attempt-limiter', 'checked="checked"' );
		$settings->set_value( 'ip-address-source', null );
		$settings->set_value( 'max-failed-login-attempts', 3 );
		$settings->set_value( 'failed-login-attempt-lockdown-time', 3 );

		$this->limiter = new SwpmLimitFailedLoginAttempts();
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		remove_filter( 'authenticate', array( $this->limiter, 'handle_authenticate' ), 30 );
		remove_filter( 'swpm_authenticate_failed', array( $this->limiter, 'handle_swpm_authenticate_failed' ), 10 );

		if ( null === $this->saved_remote_addr ) {
			unset( $_SERVER['REMOTE_ADDR'] );
		} else {
			$_SERVER['REMOTE_ADDR'] = $this->saved_remote_addr;
		}
		$settings = SwpmSettings::get_instance();
		foreach ( $this->saved_settings as $key => $value ) {
			$settings->set_value( $key, $value );
		}
		parent::tear_down();
	}

	/** Failed logins of the current visitor, through the limiter (as after a wrong password). */
	private function fail_logins( $count ) {
		for ( $attempt = 1; $attempt <= $count; $attempt++ ) {
			$this->limiter->handle_login_limit_execution( new WP_Error( 'incorrect_password', 'Wrong password.' ), 'someone' );
		}
	}

	private function failed_attempts() {
		return (int) SwpmLimitFailedLoginAttempts::get_failed_attempts_for_current_visitor();
	}

	private function is_lockout_error( $result ) {
		if ( ! is_wp_error( $result ) ) {
			return false;
		}
		$data = $result->get_error_data( 'swpm_failed_login_attempt_error' );
		return is_array( $data ) && SwpmLimitFailedLoginAttempts::ERROR_TYPE_LOCKDOWN === $data['error_type'];
	}

	/** Moves the visitor's failed attempts into the past, as if the lockout period was over. */
	private function age_failed_attempts( $minutes ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->prefix}swpm_events_tbl SET event_date_time = %s WHERE event_type = %s AND ip_address = %s",
				gmdate( 'Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS ),
				SwpmEventLogger::EVENT_TYPE_LOGIN_FAILED,
				self::VISITOR_IP
			)
		);
	}

	private function create_wp_user() {
		$user_id = self::factory()->user->create(
			array(
				'user_login' => 'lockout_' . wp_generate_password( 6, false ),
				'user_pass'  => self::PASSWORD,
			)
		);
		return get_userdata( $user_id )->user_login;
	}

	/** The plugin's member login (SwpmAuth::authenticate() with a username and password). Returns its result. */
	private function member_login( $user_name, $password ) {
		$method = new ReflectionMethod( 'SwpmAuth', 'authenticate' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );//Needed before PHP 8.1 (deprecated in PHP 8.5).
		}
		return $method->invoke( SwpmAuth::get_instance(), $user_name, $password );
	}

	public function test_a_correct_password_is_refused_during_the_lockout() {
		$user_login = $this->create_wp_user();
		$this->fail_logins( 3 );

		$result = wp_authenticate( $user_login, self::PASSWORD );

		$this->assertTrue( $this->is_lockout_error( $result ), 'A locked out visitor must get the lockout error, also with the correct password.' );
		$this->assertSame( 3, $this->failed_attempts(), 'The refused login must not clear (or add to) the failed attempts.' );
	}

	public function test_a_wrong_password_is_refused_during_the_lockout() {
		$user_login = $this->create_wp_user();
		$this->fail_logins( 3 );

		$this->assertTrue( $this->is_lockout_error( wp_authenticate( $user_login, 'wrong-password' ) ) );
	}

	public function test_a_correct_password_before_the_limit_logs_in_and_clears_the_failed_attempts() {
		$user_login = $this->create_wp_user();
		$this->fail_logins( 2 );

		$result = wp_authenticate( $user_login, self::PASSWORD );

		$this->assertInstanceOf( 'WP_User', $result );
		$this->assertSame( 0, $this->failed_attempts() );
	}

	public function test_a_correct_password_after_the_lockout_period_logs_in() {
		$user_login = $this->create_wp_user();
		$this->fail_logins( 3 );
		$this->age_failed_attempts( 10 );

		$result = wp_authenticate( $user_login, self::PASSWORD );

		$this->assertInstanceOf( 'WP_User', $result );
		$this->assertSame( 0, $this->failed_attempts() );
	}

	public function test_another_visitor_is_not_locked_out() {
		$user_login = $this->create_wp_user();
		$this->fail_logins( 3 );

		$_SERVER['REMOTE_ADDR'] = '192.0.2.31';
		$this->assertInstanceOf( 'WP_User', wp_authenticate( $user_login, self::PASSWORD ) );
	}

	public function test_no_lockout_when_the_limiter_is_off() {
		$this->fail_logins( 3 );
		SwpmSettings::get_instance()->set_value( 'enable-failed-login-attempt-limiter', '' );

		$this->assertNull( SwpmLimitFailedLoginAttempts::get_lockout_error_for_current_visitor() );
	}

	/**
	 * A member with an inactive account: a login with the correct password gets past the password check and stops at
	 * the account status ("Account is inactive."), so the test sees whether the password was checked without setting a login cookie.
	 */
	private function create_inactive_member() {
		$user_name = 'lockout_member_' . wp_generate_password( 6, false );
		SWPM_Test_Factory::create_member(
			array(
				'user_name'     => $user_name,
				'password'      => wp_hash_password( self::PASSWORD ),
				'account_state' => 'inactive',
			)
		);
		return $user_name;
	}

	public function test_the_member_login_with_a_correct_password_is_refused_during_the_lockout() {
		$user_name = $this->create_inactive_member();
		$this->fail_logins( 3 );

		$this->assertFalse( $this->member_login( $user_name, self::PASSWORD ) );
		$message = SwpmAuth::get_instance()->get_message();
		$this->assertStringContainsString( 'maximum number of login attempts', $message, 'The password must not be checked during the lockout.' );
		$this->assertStringNotContainsString( 'Account is inactive', $message );
		$this->assertSame( 3, $this->failed_attempts() );
	}

	public function test_the_member_login_checks_the_password_when_not_locked_out() {
		$user_name = $this->create_inactive_member();
		$this->fail_logins( 2 );

		$this->assertFalse( $this->member_login( $user_name, self::PASSWORD ) );
		$message = SwpmAuth::get_instance()->get_message();
		$this->assertStringNotContainsString( 'maximum number of login attempts', $message );
		$this->assertStringContainsString( 'Account is inactive', $message );
	}
}
