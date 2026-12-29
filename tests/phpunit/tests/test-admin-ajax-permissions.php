<?php
/**
 * Admin AJAX actions: the nonce and permission checks (WordPress.org security report of 2026-12-28 on 4.9.5).
 *
 * The feedback notice dismissal had no check at all, so any logged-in user could dismiss the administrators' notice. The other admin
 * actions only checked a nonce. A nonce isn't a permission: the plugin prints some of them on every wp-admin page, also on a
 * Subscriber's profile page. So the Subscriber in these tests always sends a valid nonce.
 *
 * SWPM_MANAGEMENT_PERMISSION is manage_options here (the default). A delegated manager is tested in the endpoint tests.
 */
class Test_Admin_Ajax_Permissions extends WP_UnitTestCase {

	/** The number of HTTP requests the plugin tried to send. */
	private $http_requests = 0;

	private $saved_debug_setting;

	public function set_up() {
		parent::set_up();
		$this->saved_debug_setting = SwpmSettings::get_instance()->get_value( 'enable-debug' );
		add_filter( 'pre_http_request', array( $this, 'block_http_request' ) );

		//The feedback class is loaded and its hooks are added on admin_init.
		require_once SIMPLE_WP_MEMBERSHIP_PATH . 'classes/admin-includes/class.swpm-admin-user-feedback.php';
		remove_all_actions( 'wp_ajax_swpm_feedback_notice_dismiss' );
		$feedback = new SWPM_Admin_User_Feedback();
		$feedback->init();
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'block_http_request' ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_all_filters( 'wp_die_ajax_handler' );
		$_POST    = array();
		$_REQUEST = array();
		SwpmSettings::get_instance()->set_value( 'enable-debug', $this->saved_debug_setting );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function block_http_request() {
		$this->http_requests++;
		return new WP_Error( 'http_request_failed', 'No HTTP requests in tests.' );
	}

	/** Stops wp_send_json() / wp_die() (instead of exiting), so the test can read the answer. */
	public function stop_ajax() {
		throw new RuntimeException( 'swpm-test-ajax-stop' );
	}

	private function log_in_as( $role ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/** Runs an AJAX action for the current user. Returns true when the answer is a success. */
	private function run_ajax( $action, $post = array() ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return array( $this, 'stop_ajax' );
			}
		);
		$_POST    = array_merge( array( 'action' => $action ), $post );
		$_REQUEST = $_POST;
		$this->assertNotFalse( has_action( 'wp_ajax_' . $action ), "The {$action} action must be registered." );
		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
		} catch ( RuntimeException $e ) {
			if ( 'swpm-test-ajax-stop' !== $e->getMessage() ) {
				ob_end_clean();
				throw $e;
			}
		}
		$answer = json_decode( ob_get_clean(), true );
		return is_array( $answer ) && ! empty( $answer['success'] );
	}

	// --- The feedback notice (the report) ---

	private function reset_feedback_notice() {
		update_option( 'swpm_plugin_user_feedback_notice', array( 'time' => 1, 'dismissed' => false ) );
	}

	private function feedback_notice_dismissed() {
		$option = get_option( 'swpm_plugin_user_feedback_notice' );
		return $option['dismissed'];
	}

	public function test_a_subscriber_cannot_dismiss_the_feedback_notice() {
		$this->reset_feedback_notice();
		$this->log_in_as( 'subscriber' );

		$this->assertFalse( $this->run_ajax( 'swpm_feedback_notice_dismiss' ), 'Without a nonce (the report).' );
		$this->assertFalse( $this->run_ajax( 'swpm_feedback_notice_dismiss', array( 'nonce' => wp_create_nonce( 'swpm_feedback_notice_dismiss' ) ) ), 'With a valid nonce.' );
		$this->assertFalse( $this->feedback_notice_dismissed() );
	}

	public function test_an_administrator_needs_the_nonce_to_dismiss_the_feedback_notice() {
		//Cross-site request forgery: another site can make the administrator's browser send the request, but without the nonce.
		$this->reset_feedback_notice();
		$this->log_in_as( 'administrator' );

		$this->assertFalse( $this->run_ajax( 'swpm_feedback_notice_dismiss' ) );
		$this->assertFalse( $this->feedback_notice_dismissed() );
	}

	public function test_an_administrator_can_dismiss_the_feedback_notice_with_the_nonce_from_the_notice() {
		SWPM_Test_Factory::create_level();
		update_option( 'swpm_plugin_activated_time', time() - 30 * DAY_IN_SECONDS );
		$this->reset_feedback_notice();
		$this->log_in_as( 'administrator' );

		$feedback = new SWPM_Admin_User_Feedback();
		ob_start();
		$feedback->maybe_display();
		$notice = ob_get_clean();
		$this->assertStringContainsString( 'swpm-plugin-review-notice', $notice );
		$this->assertSame( 1, preg_match( "/action: 'swpm_feedback_notice_dismiss', nonce: '([a-z0-9]+)'/", $notice, $match ), "The notice's script must send a nonce." );

		$this->assertTrue( $this->run_ajax( 'swpm_feedback_notice_dismiss', array( 'nonce' => $match[1] ) ) );
		$this->assertTrue( $this->feedback_notice_dismissed() );
	}

	// --- The debug log reset ---

	/** Writes a line to the debug log and returns it. */
	private function write_log_marker() {
		SwpmSettings::get_instance()->set_value( 'enable-debug', 'checked="checked"' );
		$marker = SWPM_Test_Factory::unique( 'swpm-test-log-marker-' );
		SwpmLog::log_simple_debug( $marker, true );
		$this->assertTrue( $this->log_has( $marker ), 'The debug log must have the line before the request.' );
		return $marker;
	}

	private function log_has( $marker ) {
		foreach ( glob( SIMPLE_WP_MEMBERSHIP_PATH . 'logs/log-*.txt' ) as $file ) {
			if ( false !== strpos( file_get_contents( $file ), $marker ) ) {
				return true;
			}
		}
		return false;
	}

	public function test_a_subscriber_cannot_reset_the_debug_logs() {
		$marker = $this->write_log_marker();
		$this->log_in_as( 'subscriber' );

		$this->assertFalse( $this->run_ajax( 'swpm_reset_log_action', array( 'nonce' => wp_create_nonce( 'swpm_reset_log_action' ) ) ) );
		$this->assertTrue( $this->log_has( $marker ), 'The debug log must be unchanged.' );
	}

	public function test_an_administrator_can_reset_the_debug_logs() {
		$marker = $this->write_log_marker();
		$this->log_in_as( 'administrator' );

		$this->assertTrue( $this->run_ajax( 'swpm_reset_log_action', array( 'nonce' => wp_create_nonce( 'swpm_reset_log_action' ) ) ) );
		$this->assertFalse( $this->log_has( $marker ) );
	}

	// --- The old Stripe API version notice ---

	public function test_a_subscriber_cannot_dismiss_the_stripe_api_version_notice() {
		update_option( 'swpm_stripe_received_api_old_version', '2020-01-01' );
		$this->log_in_as( 'subscriber' );

		$this->assertFalse( $this->run_ajax( 'swpm_old_stripe_api_notice_dismiss', array( '_wpnonce' => wp_create_nonce( 'swpm_admin_script_nonce' ) ) ) );
		$this->assertSame( '2020-01-01', get_option( 'swpm_stripe_received_api_old_version' ) );
	}

	public function test_an_administrator_can_dismiss_the_stripe_api_version_notice() {
		update_option( 'swpm_stripe_received_api_old_version', '2020-01-01' );
		$this->log_in_as( 'administrator' );

		$this->assertTrue( $this->run_ajax( 'swpm_old_stripe_api_notice_dismiss', array( '_wpnonce' => wp_create_nonce( 'swpm_admin_script_nonce' ) ) ) );
		$this->assertFalse( get_option( 'swpm_stripe_received_api_old_version' ) );
	}

	// --- The login events reset ---

	private function add_login_event() {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'swpm_events_tbl',
			array(
				'event_type'      => SwpmEventLogger::EVENT_TYPE_LOGIN_SUCCESS,
				'event_date_time' => gmdate( 'Y-m-d H:i:s' ),
				'username'        => 'test-login-event',
				'user_agent'      => '',
			)
		);
	}

	private function login_event_count() {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}swpm_events_tbl WHERE event_type = %s", SwpmEventLogger::EVENT_TYPE_LOGIN_SUCCESS ) );
	}

	public function test_a_subscriber_cannot_reset_the_login_events() {
		$this->add_login_event();
		$count = $this->login_event_count();
		$this->log_in_as( 'subscriber' );

		$this->assertFalse( $this->run_ajax( 'swpm_reset_login_events', array( 'nonce' => wp_create_nonce( 'swpm_reset_login_events' ) ) ) );
		$this->assertSame( $count, $this->login_event_count() );
	}

	public function test_an_administrator_can_reset_the_login_events() {
		$this->add_login_event();
		$this->log_in_as( 'administrator' );

		$this->assertTrue( $this->run_ajax( 'swpm_reset_login_events', array( 'nonce' => wp_create_nonce( 'swpm_reset_login_events' ) ) ) );
		$this->assertSame( 0, $this->login_event_count() );
	}

	// --- The PayPal onboarding callback (saves the site's PayPal API credentials) ---

	private function onboarding_request() {
		return $this->run_ajax(
			'swpm_handle_onboarded_callback_data',
			array(
				'data'     => wp_json_encode( array( 'environment' => 'sandbox', 'sharedId' => 'test-shared-id', 'authCode' => 'test-auth-code' ) ),
				'_wpnonce' => wp_create_nonce( SWPM_PayPal_PPCP_Onboarding::$account_connect_string ),
			)
		);
	}

	public function test_a_subscriber_cannot_run_the_paypal_onboarding_callback() {
		$this->log_in_as( 'subscriber' );

		$this->assertFalse( $this->onboarding_request() );
		$this->assertSame( 0, $this->http_requests, 'The request must be refused before the PayPal API is called.' );
	}

	public function test_an_administrator_can_run_the_paypal_onboarding_callback() {
		//The PayPal API isn't reachable in the test, so the answer is an error, but the request got as far as the API call.
		$this->log_in_as( 'administrator' );

		$this->onboarding_request();
		$this->assertGreaterThan( 0, $this->http_requests );
	}
}
