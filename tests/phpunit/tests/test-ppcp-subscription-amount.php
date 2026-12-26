<?php
/**
 * PayPal PPCP subscription checkout: the amount and currency that are saved (security report of 2026-12-26 on 4.9.5).
 *
 * The onApprove request (swpm_onapprove_process_subscription) gets the subscription data from the buyer's browser. The plugin
 * checks the subscription with the PayPal API, but it saved the amount and currency the browser sent. A buyer could pay the
 * normal price and send another amount: the payment record got that amount, and so did the swpm_payment_ipn_processed hook
 * (an affiliate add-on calculates its commission from it). The saved amount and currency must be the ones from the PayPal API.
 *
 * The PayPal API is faked with real sandbox answers (tests/fixtures/paypal-ppcp/). The browser data is the same answer,
 * with the amount or the currency changed.
 */
class Test_PPCP_Subscription_Amount extends WP_UnitTestCase {

	const ON_PAGE_BUTTON_ID = 'swpm_paypal_button_0';

	/** The fixture the faked GET subscription call answers with. */
	private $subscription_answer = 'subscription-regular-approved';

	/** The IPN data the swpm_payment_ipn_processed hook got. */
	private $hook_ipn_data = null;

	private $saved_settings = array();

	public function set_up() {
		parent::set_up();

		//Sandbox mode with test credentials. The PPCP onboarding isn't done, so no access token request is made.
		$settings = SwpmSettings::get_instance();
		foreach ( array( 'enable-sandbox-testing', 'paypal-sandbox-client-id', 'paypal-sandbox-secret-key' ) as $key ) {
			$this->saved_settings[ $key ] = $settings->get_value( $key );
		}
		$settings->set_value( 'enable-sandbox-testing', 'checked="checked"' );
		$settings->set_value( 'paypal-sandbox-client-id', 'test-client-id' );
		$settings->set_value( 'paypal-sandbox-secret-key', 'test-secret' );

		add_filter( 'pre_http_request', array( $this, 'fake_paypal_api' ), 10, 3 );
		add_action( 'swpm_payment_ipn_processed', array( $this, 'record_hook_ipn_data' ) );
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_paypal_api' ), 10 );
		remove_action( 'swpm_payment_ipn_processed', array( $this, 'record_hook_ipn_data' ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_all_filters( 'wp_die_ajax_handler' );
		$_POST    = array();
		$_REQUEST = array();
		$settings = SwpmSettings::get_instance();
		foreach ( $this->saved_settings as $key => $value ) {
			$settings->set_value( $key, $value );
		}
		parent::tear_down();
	}

	public function record_hook_ipn_data( $ipn_data ) {
		$this->hook_ipn_data = $ipn_data;
	}

	private function fixture( $name ) {
		return json_decode( file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/paypal-ppcp/' . $name . '.json' ), true );
	}

	/** Answers the GET subscription call with the fixture. Any other request fails (no real HTTP request in tests). */
	public function fake_paypal_api( $preempt, $args, $url ) {
		$answer = $this->fixture( $this->subscription_answer );
		if ( false !== strpos( $url, '/v1/billing/subscriptions/' . $answer['id'] ) ) {
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( $answer ),
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		return new WP_Error( 'http_request_failed', 'Unexpected HTTP request in a test: ' . $url );
	}

	/** Stops wp_send_json() / wp_die() in the AJAX handler (instead of exiting), so the test can read the answer. */
	public function stop_ajax() {
		throw new RuntimeException( 'swpm-test-ajax-stop' );
	}

	/** Runs the onApprove AJAX handler with the given POST data. Returns its JSON answer as an array. */
	private function run_ajax( $post ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return array( $this, 'stop_ajax' );
			}
		);
		$_POST    = $post;
		$_REQUEST = $post;
		$handler  = new SWPM_PayPal_Button_Sub_Ajax_Hander();
		ob_start();
		try {
			$handler->swpm_onapprove_process_subscription();
		} catch ( RuntimeException $e ) {
			if ( 'swpm-test-ajax-stop' !== $e->getMessage() ) {
				ob_end_clean();
				throw $e;
			}
		}
		return (array) json_decode( ob_get_clean(), true );
	}

	/**
	 * A published PPCP subscription button that matches the sandbox subscription.
	 * Regular: 22 USD, no trial. Free trial: 0 USD for 1 day, then 10 USD a month.
	 */
	private function button( $level_id, $free_trial ) {
		$button_id = self::factory()->post->create( array( 'post_type' => 'swpm_payment_button', 'post_status' => 'publish', 'post_title' => 'PPCP Subscription Test' ) );
		update_post_meta( $button_id, 'button_type', 'pp_subscription_new' );
		update_post_meta( $button_id, 'membership_level_id', $level_id );
		update_post_meta( $button_id, 'payment_currency', 'USD' );
		if ( $free_trial ) {
			update_post_meta( $button_id, 'pp_subscription_plan_id', 'P-TESTTRIALPLAN0001' );
			update_post_meta( $button_id, 'recurring_billing_amount', '10' );
			update_post_meta( $button_id, 'trial_billing_amount', '0' );
			update_post_meta( $button_id, 'trial_billing_cycle', '1' );
			update_post_meta( $button_id, 'trial_billing_cycle_term', 'D' );
		} else {
			update_post_meta( $button_id, 'pp_subscription_plan_id', 'P-TESTREGULARPLAN01' );
			update_post_meta( $button_id, 'recurring_billing_amount', '22' );
		}
		return $button_id;
	}

	/**
	 * The onApprove request of a checkout, for an existing member (swpm_id), the way the button's JS code sends it.
	 * $browser_changes is applied to the browser's copy of the subscription data (txn_data).
	 * Returns array( JSON answer, the saved transaction record or null ).
	 */
	private function checkout( $fixture_name, $free_trial, $browser_changes = array() ) {
		$this->subscription_answer = $fixture_name;
		$txn_data                  = array_replace_recursive( $this->fixture( $fixture_name ), $browser_changes );

		$level_id  = SWPM_Test_Factory::create_level();
		$member_id = SWPM_Test_Factory::create_member( array( 'email' => 'buyer@example.com' ) );
		$data      = array(
			'subscriptionID'    => $txn_data['id'],
			'orderID'           => 'TESTORDER' . wp_generate_password( 6, false ),
			'button_id'         => $this->button( $level_id, $free_trial ),
			'on_page_button_id' => self::ON_PAGE_BUTTON_ID,
			'item_name'         => 'PPCP Subscription Test',
			'custom_field'      => rawurlencode( 'subsc_ref=' . $level_id . '&user_ip=127.0.0.1&swpm_id=' . $member_id ),
		);

		$answer = $this->run_ajax(
			array(
				'data'     => wp_json_encode( $data ),
				'txn_data' => wp_json_encode( $txn_data ),
				'_wpnonce' => wp_create_nonce( self::ON_PAGE_BUTTON_ID ),
			)
		);
		return array( $answer, SwpmTransactions::get_transaction_row_by_subscr_id( $txn_data['id'] ) );
	}

	private function saved_amount( $txn_post ) {
		$this->assertNotEmpty( $txn_post, 'The checkout must save a transaction record.' );
		return (float) get_post_meta( $txn_post->ID, 'payment_amount', true );
	}

	public function test_a_normal_checkout_saves_the_amount_paid() {
		//Control: the browser sends what PayPal returned. Passes before and after the fix.
		list( $answer, $txn_post ) = $this->checkout( 'subscription-regular-approved', false );

		$this->assertTrue( ! empty( $answer['success'] ), 'The checkout must succeed: ' . wp_json_encode( $answer ) );
		$this->assertSame( 22.0, $this->saved_amount( $txn_post ) );
		$this->assertSame( 22.0, (float) $this->hook_ipn_data['mc_gross'] );
		$this->assertSame( 'USD', $this->hook_ipn_data['mc_currency'] );
	}

	public function test_a_changed_amount_from_the_browser_is_not_saved() {
		//The report's "No trial" case: 22 paid at PayPal, 10000 sent by the browser.
		list( $answer, $txn_post ) = $this->checkout(
			'subscription-regular-approved',
			false,
			array( 'billing_info' => array( 'last_payment' => array( 'amount' => array( 'value' => '10000.00' ) ) ) )
		);

		$this->assertTrue( ! empty( $answer['success'] ), 'The checkout itself is real and must succeed: ' . wp_json_encode( $answer ) );
		$this->assertSame( 22.0, $this->saved_amount( $txn_post ), 'The payment record must have the amount PayPal charged, not the browser amount.' );
		$this->assertSame( 22.0, (float) $this->hook_ipn_data['mc_gross'], 'The swpm_payment_ipn_processed hook must get the amount PayPal charged.' );
	}

	public function test_a_changed_currency_from_the_browser_is_not_saved() {
		list( $answer ) = $this->checkout(
			'subscription-regular-approved',
			false,
			array( 'billing_info' => array( 'last_payment' => array( 'amount' => array( 'currency_code' => 'JPY' ) ) ) )
		);

		$this->assertTrue( ! empty( $answer['success'] ), 'The checkout itself is real and must succeed: ' . wp_json_encode( $answer ) );
		$this->assertSame( 'USD', $this->hook_ipn_data['mc_currency'], 'The swpm_payment_ipn_processed hook must get the currency PayPal charged in.' );
	}

	public function test_a_free_trial_checkout_with_an_amount_from_the_browser_saves_nothing_paid() {
		//The report's "Free trial" case: nothing paid at PayPal (no last_payment), 10000 sent by the browser.
		list( $answer, $txn_post ) = $this->checkout(
			'subscription-free-trial-approved',
			true,
			array( 'billing_info' => array( 'last_payment' => array( 'amount' => array( 'currency_code' => 'USD', 'value' => '10000.00' ) ) ) )
		);

		$this->assertTrue( ! empty( $answer['success'] ), 'The free trial checkout itself is real and must succeed: ' . wp_json_encode( $answer ) );
		$this->assertSame( 0.0, $this->saved_amount( $txn_post ), 'Nothing was paid for the free trial, so the payment record must have 0.' );
		$this->assertSame( 0.0, (float) $this->hook_ipn_data['mc_gross'], 'The swpm_payment_ipn_processed hook must get 0 for the free trial.' );
	}
}
