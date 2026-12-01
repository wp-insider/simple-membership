<?php
/**
 * PayPal PPCP subscription checkout: validate_subscription_checkout_txn_data() decides if the onApprove request may create
 * or renew a member. It gets the subscription from the PayPal API; the test fakes that call with real sandbox answers
 * (tests/fixtures/paypal-ppcp/). From the two 2026-11/12 reports: a free-trial subscription that was never approved,
 * or was cancelled before the onApprove request was sent, must not create a member.
 */
class Test_PPCP_Subscription_Validation extends WP_UnitTestCase {

	const TRIAL_PLAN_ID   = 'P-TESTTRIALPLAN0001';
	const REGULAR_PLAN_ID = 'P-TESTREGULARPLAN01';

	/** The PayPal API answer (JSON) the faked GET subscription call returns. */
	private $api_answer = '';

	/** The settings this test changes, with their values before the test. */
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
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_paypal_api' ), 10 );
		$settings = SwpmSettings::get_instance();
		foreach ( $this->saved_settings as $key => $value ) {
			$settings->set_value( $key, $value );
		}
		parent::tear_down();
	}

	/** Answers the GET subscription call with $this->api_answer. Any other request fails (no real HTTP request in tests). */
	public function fake_paypal_api( $preempt, $args, $url ) {
		if ( false !== strpos( $url, '/v1/billing/subscriptions/' ) ) {
			return array(
				'headers'  => array(),
				'body'     => $this->api_answer,
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		return new WP_Error( 'http_request_failed', 'Unexpected HTTP request in a test: ' . $url );
	}

	private function fixture( $name ) {
		return file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/paypal-ppcp/' . $name . '.json' );
	}

	/** A published PPCP subscription button. Free trial: 0 USD for 1 day, then 10 USD a month. Regular: 22 USD. */
	private function button( $free_trial ) {
		$button_id = self::factory()->post->create( array( 'post_type' => 'swpm_payment_button', 'post_status' => 'publish' ) );
		update_post_meta( $button_id, 'payment_currency', 'USD' );
		update_post_meta( $button_id, 'membership_level_id', 2 );
		if ( $free_trial ) {
			update_post_meta( $button_id, 'pp_subscription_plan_id', self::TRIAL_PLAN_ID );
			update_post_meta( $button_id, 'recurring_billing_amount', '10' );
			update_post_meta( $button_id, 'trial_billing_amount', '0' );
			update_post_meta( $button_id, 'trial_billing_cycle', '1' );
			update_post_meta( $button_id, 'trial_billing_cycle_term', 'D' );
		} else {
			update_post_meta( $button_id, 'pp_subscription_plan_id', self::REGULAR_PLAN_ID );
			update_post_meta( $button_id, 'recurring_billing_amount', '22' );
		}
		return $button_id;
	}

	/**
	 * Runs the validation for a PayPal API answer, the way the onApprove request does. The browser data (txn_data) is
	 * the API answer itself, as in the captured onApprove requests (the buyer's own browser sends what PayPal returned).
	 */
	private function validate( $fixture_name, $free_trial, $api_answer_changes = array() ) {
		$answer           = array_replace_recursive( json_decode( $this->fixture( $fixture_name ), true ), $api_answer_changes );
		$this->api_answer = wp_json_encode( $answer );

		$data = array(
			'subscriptionID'    => $answer['id'],
			'orderID'           => 'TESTORDER' . wp_generate_password( 6, false ),
			'button_id'         => $this->button( $free_trial ),
			'on_page_button_id' => 'swpm_paypal_button_1',
			'custom_field'      => 'subsc_ref=2&user_ip=127.0.0.1',
		);

		$handler = new SWPM_PayPal_Button_Sub_Ajax_Hander();
		$result  = $handler->validate_subscription_checkout_txn_data( $data, $answer );
		return array( $result, $handler );
	}

	public function test_approved_free_trial_subscription_is_accepted() {
		list( $result, $handler ) = $this->validate( 'subscription-free-trial-approved', true );

		$this->assertTrue( $result );
		$this->assertSame( array( 'is_trial_txn' => 'yes', 'trial_amount' => '0' ), $handler->verified_trial_info );
	}

	public function test_approved_regular_subscription_is_accepted() {
		list( $result, $handler ) = $this->validate( 'subscription-regular-approved', false );

		$this->assertTrue( $result );
		$this->assertSame( array( 'is_trial_txn' => 'no' ), $handler->verified_trial_info );
	}

	public function test_cancelled_free_trial_subscription_is_rejected() {
		//Second report: approved, then cancelled before the onApprove request was sent. Same billing_info as when it was active.
		list( $result ) = $this->validate( 'subscription-free-trial-cancelled', true );

		$this->assertNotTrue( $result );
		$this->assertIsString( $result );
	}

	public function test_unapproved_free_trial_subscription_is_rejected() {
		//First report: the buyer never approved it (APPROVAL_PENDING, no billing_info).
		list( $result ) = $this->validate( 'subscription-free-trial-unapproved', true );

		$this->assertNotTrue( $result );
		$this->assertIsString( $result );
	}

	public function test_other_inactive_statuses_are_rejected() {
		foreach ( array( 'SUSPENDED', 'EXPIRED', 'APPROVED', '' ) as $status ) {
			list( $result ) = $this->validate( 'subscription-free-trial-approved', true, array( 'status' => $status ) );
			$this->assertNotTrue( $result, 'Status "' . $status . '" must be rejected.' );
		}
	}

	public function test_cancelled_regular_subscription_is_rejected() {
		list( $result ) = $this->validate( 'subscription-regular-approved', false, array( 'status' => 'CANCELLED' ) );

		$this->assertNotTrue( $result );
	}
}
