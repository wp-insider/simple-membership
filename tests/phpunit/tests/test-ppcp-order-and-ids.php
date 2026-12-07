<?php
/**
 * PayPal PPCP: the order ID and subscription ID sent by the buyer's browser (security report of 2026-12-07, part 2).
 *
 * The IDs went into the PayPal API address without a check or encoding, and the replay checks compared the browser's text:
 * - "<paid order ID>#x" made PayPal see the original order (the HTTP client drops the "#x" fragment) while the plugin's
 *   duplicate check saw a new ID, so one paid order could be applied again to other members. The same for a subscription.
 * - The buy-now capture result was accepted whatever PayPal answered, so a failed capture (for example "already captured")
 *   still went on to the order check, which only looks at the order, and the member got the level again.
 * - "../../../<path>" sent the site's authenticated PayPal request to another API address.
 *
 * The PayPal API is faked with the pre_http_request filter. The fake does what a real HTTP client and PayPal do with the
 * address: it drops the "#..." fragment and resolves "../" before it picks the answer. The order answers are made from
 * PayPal's documented format (tests/fixtures/paypal-ppcp/README.md); the subscription answer is a real sandbox answer.
 */
class Test_PPCP_Order_And_IDs extends WP_UnitTestCase {

	const ORDER_ID          = '5TEST000ORDER0001';
	const CAPTURE_ID        = '3TEST00CAPTURE001';
	const ON_PAGE_BUTTON_ID = 'swpm_paypal_button_0';

	/** Every PayPal API request the plugin made: method, the address as the plugin built it, the address PayPal would get. */
	private $requests = array();

	/** The answer to the capture request: HTTP code and fixture name. */
	private $capture_answer = array( 201, 'order-captured' );

	/** The answer to GET subscription (fixture name). */
	private $subscription_answer = 'subscription-regular-approved';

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
		wp_set_current_user( 0 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_paypal_api' ), 10 );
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

	private function fixture( $name ) {
		return file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/paypal-ppcp/' . $name . '.json' );
	}

	/** The address PayPal would get: without the "#..." fragment, and with the "./" and "../" path segments resolved. */
	private function address_sent( $url ) {
		$url   = preg_replace( '/#.*$/s', '', $url );
		$parts = wp_parse_url( $url );
		$path  = isset( $parts['path'] ) ? $parts['path'] : '/';
		$out   = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '..' === $segment ) {
				array_pop( $out );
			} elseif ( '.' !== $segment ) {
				$out[] = $segment;
			}
		}
		$path = implode( '/', $out );
		return $path . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	private function http_answer( $code, $fixture_name ) {
		return array(
			'headers'  => array(),
			'body'     => $this->fixture( $fixture_name ),
			'response' => array( 'code' => $code, 'message' => '' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/** Fakes the PayPal API. Records each request, then answers like PayPal would for the address it gets. */
	public function fake_paypal_api( $preempt, $args, $url ) {
		if ( false === strpos( $url, 'paypal.com' ) ) {
			return new WP_Error( 'http_request_failed', 'Unexpected HTTP request in a test: ' . $url );
		}
		$method           = isset( $args['method'] ) ? strtoupper( $args['method'] ) : 'GET';
		$sent             = $this->address_sent( $url );
		$this->requests[] = array( 'method' => $method, 'url' => $url, 'sent' => $sent );

		if ( 'POST' === $method && preg_match( '#^/v2/checkout/orders/' . self::ORDER_ID . '/capture$#', $sent ) ) {
			return $this->http_answer( $this->capture_answer[0], $this->capture_answer[1] );
		}
		if ( 'GET' === $method && '/v2/checkout/orders/' . self::ORDER_ID === $sent ) {
			return $this->http_answer( 200, 'order-captured' );
		}
		$subscription = json_decode( $this->fixture( $this->subscription_answer ), true );
		if ( 'GET' === $method && '/v1/billing/subscriptions/' . $subscription['id'] === $sent ) {
			return $this->http_answer( 200, $this->subscription_answer );
		}
		return $this->http_answer( 404, 'api-error-not-found' );
	}

	/** A published PPCP Buy Now button for a paid level (19.95 USD). Returns array( button ID, level ID ). */
	private function buy_now_button() {
		$level_id  = SWPM_Test_Factory::create_level();
		$button_id = self::factory()->post->create( array( 'post_type' => 'swpm_payment_button', 'post_status' => 'publish', 'post_title' => 'PPCP Buy Now Test' ) );
		update_post_meta( $button_id, 'button_type', 'pp_buy_now_new' );
		update_post_meta( $button_id, 'membership_level_id', $level_id );
		update_post_meta( $button_id, 'payment_amount', '19.95' );
		update_post_meta( $button_id, 'payment_currency', 'USD' );
		return array( $button_id, $level_id );
	}

	/** Stops wp_send_json() / wp_die() in the AJAX handler (instead of exiting), so the test can read the answer. */
	public function stop_ajax() {
		throw new RuntimeException( 'swpm-test-ajax-stop' );
	}

	/** Runs an AJAX handler method with the given POST data. Returns its JSON answer as an array. */
	private function run_ajax( $callable, $post ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return array( $this, 'stop_ajax' );
			}
		);
		$_POST    = $post;
		$_REQUEST = $post;
		ob_start();
		try {
			call_user_func( $callable );
		} catch ( RuntimeException $e ) {
			if ( 'swpm-test-ajax-stop' !== $e->getMessage() ) {
				ob_end_clean();
				throw $e;
			}
		}
		$output = ob_get_clean();
		return (array) json_decode( $output, true );
	}

	/** The buy-now capture request (onApprove of a PPCP Buy Now button), for the member in swpm_id. */
	private function capture( $order_id, $button_id, $level_id, $member_id ) {
		$data = array(
			'order_id'          => $order_id,
			'button_id'         => $button_id,
			'on_page_button_id' => self::ON_PAGE_BUTTON_ID,
			'item_name'         => 'PPCP Buy Now Test',
			'custom_field'      => rawurlencode( 'subsc_ref=' . $level_id . '&user_ip=127.0.0.1&swpm_id=' . $member_id ),
		);
		$handler = new SWPM_PayPal_Button_Ajax_Hander();
		return $this->run_ajax(
			array( $handler, 'swpm_pp_capture_order' ),
			array(
				'data'     => wp_json_encode( $data ),
				'_wpnonce' => wp_create_nonce( self::ON_PAGE_BUTTON_ID ),
			)
		);
	}

	private function member_level( $member_id ) {
		return (int) SWPM_Test_Factory::get_member( $member_id )->membership_level;
	}

	/** True when a request reached PayPal with an address that the plugin did not mean (a fragment, a query or "../"). */
	private function any_request_with_a_changed_address() {
		foreach ( $this->requests as $request ) {
			if ( preg_match( '/[#?]|\/\.\.?\//', $request['url'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** A member who has paid for the order (the genuine purchase). Returns array( button ID, level ID ). */
	private function genuine_purchase() {
		list( $button_id, $level_id ) = $this->buy_now_button();
		$buyer                        = SWPM_Test_Factory::create_member( array( 'email' => 'buyer@example.com' ) );
		$answer                       = $this->capture( self::ORDER_ID, $button_id, $level_id, $buyer );
		$this->assertTrue( ! empty( $answer['success'] ), 'The genuine purchase must succeed: ' . wp_json_encode( $answer ) );
		$this->assertSame( $level_id, $this->member_level( $buyer ), 'The genuine purchase gives the buyer the paid level.' );
		return array( $button_id, $level_id );
	}

	public function test_a_paid_order_gives_the_level() {
		$this->genuine_purchase();
		$this->assertNotEmpty( SwpmTransactions::get_transaction_row_by_txn_id( self::CAPTURE_ID ), 'The payment is saved with the capture ID.' );
	}

	public function test_the_same_order_again_does_not_give_another_member_the_level() {
		//Control: PayPal answers a repeated capture request (same PayPal-Request-Id) with the same capture.
		list( $button_id, $level_id ) = $this->genuine_purchase();
		$other                        = SWPM_Test_Factory::create_member();

		$this->capture( self::ORDER_ID, $button_id, $level_id, $other );

		$this->assertNotSame( $level_id, $this->member_level( $other ) );
	}

	public function test_an_order_id_with_a_fragment_is_rejected() {
		list( $button_id, $level_id ) = $this->genuine_purchase();
		$other                        = SWPM_Test_Factory::create_member();
		$this->requests               = array();

		$answer = $this->capture( self::ORDER_ID . '#x', $button_id, $level_id, $other );

		$this->assertTrue( empty( $answer['success'] ), 'The request must fail: ' . wp_json_encode( $answer ) );
		$this->assertNotSame( $level_id, $this->member_level( $other ), 'The paid order must not give another member the level.' );
		$this->assertFalse( $this->any_request_with_a_changed_address(), 'No PayPal request may be made with the changed ID.' );
	}

	public function test_a_failed_capture_is_not_accepted() {
		//The order was already captured (for example the same order ID once PayPal no longer treats it as a repeated request).
		list( $button_id, $level_id ) = $this->genuine_purchase();
		$other                        = SWPM_Test_Factory::create_member();
		$this->capture_answer         = array( 422, 'order-capture-error-already-captured' );

		$answer = $this->capture( self::ORDER_ID, $button_id, $level_id, $other );

		$this->assertTrue( empty( $answer['success'] ), 'A failed capture must fail the request: ' . wp_json_encode( $answer ) );
		$this->assertNotSame( $level_id, $this->member_level( $other ), 'A failed capture must not give the level.' );
	}

	public function test_an_order_id_with_a_path_makes_no_paypal_request() {
		list( $button_id, $level_id ) = $this->buy_now_button();
		$member                       = SWPM_Test_Factory::create_member();

		$answer = $this->capture( '../../../v1/test-marker/no-such-endpoint?x=', $button_id, $level_id, $member );

		$this->assertTrue( empty( $answer['success'] ) );
		$this->assertSame( array(), $this->requests, 'No PayPal request may be made for an order ID that is not a PayPal ID.' );
	}

	public function test_the_card_checkout_capture_makes_no_paypal_request_for_an_order_id_with_a_path() {
		$acdc   = new SWPM_PayPal_ACDC_Related();
		$answer = $this->run_ajax(
			array( $acdc, 'swpm_acdc_capture_order' ),
			array(
				'order_id'          => '../../../v1/test-marker/no-such-endpoint?x=',
				'on_page_button_id' => self::ON_PAGE_BUTTON_ID,
				'_wpnonce'          => wp_create_nonce( self::ON_PAGE_BUTTON_ID ),
			)
		);

		$this->assertTrue( empty( $answer['success'] ) );
		$this->assertSame( array(), $this->requests );
	}

	/** A published PPCP subscription button that matches the regular sandbox subscription (22 USD, no trial). */
	private function subscription_button() {
		$button_id = self::factory()->post->create( array( 'post_type' => 'swpm_payment_button', 'post_status' => 'publish' ) );
		update_post_meta( $button_id, 'payment_currency', 'USD' );
		update_post_meta( $button_id, 'membership_level_id', 2 );
		update_post_meta( $button_id, 'pp_subscription_plan_id', 'P-TESTREGULARPLAN01' );
		update_post_meta( $button_id, 'recurring_billing_amount', '22' );
		return $button_id;
	}

	private function validate_subscription( $subscription_id ) {
		$answer = json_decode( $this->fixture( $this->subscription_answer ), true );
		$data   = array(
			'subscriptionID'    => $subscription_id,
			'orderID'           => 'TESTORDER' . wp_generate_password( 6, false ),
			'button_id'         => $this->subscription_button(),
			'on_page_button_id' => 'swpm_paypal_button_1',
			'custom_field'      => 'subsc_ref=2&user_ip=127.0.0.1',
		);
		$handler = new SWPM_PayPal_Button_Sub_Ajax_Hander();
		return $handler->validate_subscription_checkout_txn_data( $data, $answer );
	}

	public function test_a_used_subscription_id_with_a_fragment_is_rejected() {
		//The subscription was already used to create a member (the replay guard knows its ID).
		SWPM_Test_Factory::save_txn( array( 'subscr_id' => 'I-TESTREGULAR001', 'gateway' => 'paypal_subscription_checkout' ) );
		$this->assertNotTrue( $this->validate_subscription( 'I-TESTREGULAR001' ), 'Control: the same ID again is rejected.' );

		$this->requests = array();
		$result         = $this->validate_subscription( 'I-TESTREGULAR001#1' );

		$this->assertNotTrue( $result, 'The same subscription with "#1" must be rejected too.' );
		$this->assertFalse( $this->any_request_with_a_changed_address() );
	}

	public function test_a_subscription_id_with_a_path_makes_no_paypal_request() {
		$result = $this->validate_subscription( '../../../v1/test-marker/no-such-endpoint?x=' );

		$this->assertNotTrue( $result );
		$this->assertSame( array(), $this->requests );
	}

	public function test_a_valid_subscription_id_is_still_accepted() {
		$this->assertTrue( $this->validate_subscription( 'I-TESTREGULAR001' ) );
	}

	public function test_the_api_addresses_encode_the_id() {
		//Defense in depth: even an ID that was not checked can't change the address of the request.
		$injector = new SWPM_PayPal_Request_API_Injector();
		$id       = 'A/B#C?D';
		$encoded  = rawurlencode( $id );

		$injector->get_paypal_subscription_details( $id );
		$injector->get_paypal_order_details( $id );
		$injector->capture_paypal_order( $id, array( 'return_response_body' => true ) );
		$injector->cancel_paypal_subscription( $id );

		$this->assertCount( 4, $this->requests );
		foreach ( $this->requests as $request ) {
			$this->assertStringContainsString( '/' . $encoded, $request['url'], 'The ID must be encoded in ' . $request['url'] );
			$this->assertStringNotContainsString( $id, $request['url'] );
		}
	}
}
