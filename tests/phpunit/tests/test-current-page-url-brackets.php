<?php
/**
 * The current page address (SwpmMiscUtils::get_current_page_url()) and the Stripe payment buttons shown by the payment button block.
 * From the 2026-12 Patchstack report (4.9.1): the Stripe Buy Now and Stripe subscription buttons print the current page address
 * in their script. The address had the raw query string of the request, with its square brackets. The block's output goes back
 * through the_content, where WordPress runs the shortcodes in it, so a visitor could run any shortcode with ?x=[shortcode].
 * The address must never have raw [ or ] (they are encoded as %5B and %5D, which is the same address for a browser).
 */
class Test_Current_Page_Url_Brackets extends WP_UnitTestCase {

	const SERVER_KEYS = array( 'SCRIPT_URI', 'SERVER_NAME', 'SERVER_PORT', 'HTTPS', 'REQUEST_URI', 'REMOTE_ADDR' );

	/** The shortcode a visitor tries to run. */
	const CANARY_TAG    = 'swpm_test_canary';
	const CANARY_OUTPUT = 'SWPM_TEST_CANARY_FIRED';

	private $saved_server = array();
	private $canary_runs  = 0;

	public function set_up() {
		parent::set_up();
		foreach ( self::SERVER_KEYS as $key ) {
			$this->saved_server[ $key ] = isset( $_SERVER[ $key ] ) ? $_SERVER[ $key ] : null;
			unset( $_SERVER[ $key ] );
		}
		$_SERVER['SERVER_NAME'] = 'example.org';
		$_SERVER['SERVER_PORT'] = '80';
		$_SERVER['REMOTE_ADDR'] = '192.0.2.10';

		//The Stripe button view is loaded once (include_once) and adds its filters then. The test library removes the filters
		//added during a test, so add them again for each test (a real page view loads the view and its filters every time).
		include_once SIMPLE_WP_MEMBERSHIP_PATH . 'views/payments/payment-gateway/stripe_sca_button_shortcode_view.php';
		if ( ! has_filter( 'swpm_payment_button_shortcode_for_stripe_sca_buy_now', 'swpm_render_stripe_sca_buy_now_button_sc_output' ) ) {
			add_filter( 'swpm_payment_button_shortcode_for_stripe_sca_buy_now', 'swpm_render_stripe_sca_buy_now_button_sc_output', 10, 2 );
		}
		if ( ! has_filter( 'swpm_payment_button_shortcode_for_stripe_sca_subscription', 'swpm_render_stripe_sca_subscription_button_sc_output' ) ) {
			add_filter( 'swpm_payment_button_shortcode_for_stripe_sca_subscription', 'swpm_render_stripe_sca_subscription_button_sc_output', 10, 2 );
		}

		$this->canary_runs = 0;
		$test              = $this;
		add_shortcode(
			self::CANARY_TAG,
			function () use ( $test ) {
				$test->canary_ran();
				return self::CANARY_OUTPUT;
			}
		);
	}

	public function tear_down() {
		foreach ( $this->saved_server as $key => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}
		remove_shortcode( self::CANARY_TAG );
		remove_all_filters( 'swpm_get_current_page_url_filter' );
		parent::tear_down();
	}

	public function canary_ran() {
		$this->canary_runs++;
	}

	/** A published Stripe payment button of the given type, for a new level. Returns its ID. */
	private function create_stripe_button( $button_type ) {
		$level_id  = SWPM_Test_Factory::create_level();
		$button_id = self::factory()->post->create(
			array(
				'post_type'   => 'swpm_payment_button',
				'post_status' => 'publish',
				'post_title'  => 'Test Stripe button',
			)
		);
		update_post_meta( $button_id, 'button_type', $button_type );
		update_post_meta( $button_id, 'membership_level_id', $level_id );
		update_post_meta( $button_id, 'payment_amount', '9.99' );
		update_post_meta( $button_id, 'payment_currency', 'USD' );
		update_post_meta( $button_id, 'stripe_use_global_keys', '1' );
		if ( 'stripe_sca_subscription' === $button_type ) {
			update_post_meta( $button_id, 'stripe_plan_id', 'price_test123' );
		}
		return $button_id;
	}

	/** The page content with the payment button block, run through the_content like a page view. */
	private function render_block_page( $button_id ) {
		$content = '<!-- wp:simple-membership/payment-button {"btnId":"' . $button_id . '"} /-->';
		return apply_filters( 'the_content', $content );
	}

	/* --- get_current_page_url() --- */

	public function test_normal_address_is_unchanged() {
		$_SERVER['REQUEST_URI'] = '/buy/?x=hello&y=1';
		$this->assertSame( 'http://example.org/buy/?x=hello&y=1', SwpmMiscUtils::get_current_page_url() );
	}

	public function test_brackets_are_encoded_on_the_default_port() {
		$_SERVER['REQUEST_URI'] = '/buy/?x=[' . self::CANARY_TAG . ']';
		$this->assertSame( 'http://example.org/buy/?x=%5B' . self::CANARY_TAG . '%5D', SwpmMiscUtils::get_current_page_url() );
	}

	public function test_brackets_are_encoded_with_https() {
		$_SERVER['HTTPS']       = 'on';
		$_SERVER['SERVER_PORT'] = '443';
		$_SERVER['REQUEST_URI'] = '/buy/?a[]=1&x=[/' . self::CANARY_TAG . ']';
		$this->assertSame( 'https://example.org/buy/?a%5B%5D=1&x=%5B/' . self::CANARY_TAG . '%5D', SwpmMiscUtils::get_current_page_url() );
	}

	public function test_brackets_are_encoded_on_another_port() {
		$_SERVER['SERVER_PORT'] = '8430';
		$_SERVER['REQUEST_URI'] = '/buy/?x=[' . self::CANARY_TAG . ']';
		$this->assertSame( 'http://example.org:8430/buy/?x=%5B' . self::CANARY_TAG . '%5D', SwpmMiscUtils::get_current_page_url() );
	}

	public function test_brackets_are_encoded_in_script_uri() {
		$_SERVER['SCRIPT_URI']  = 'https://example.org/buy/[' . self::CANARY_TAG . ']';
		$_SERVER['REQUEST_URI'] = '/buy/[' . self::CANARY_TAG . ']';
		$this->assertSame( 'https://example.org/buy/%5B' . self::CANARY_TAG . '%5D', SwpmMiscUtils::get_current_page_url() );
	}

	/* --- The payment button block --- */

	public function test_block_with_stripe_buy_now_button_does_not_run_a_shortcode_from_the_request() {
		$button_id              = $this->create_stripe_button( 'stripe_sca_buy_now' );
		$_SERVER['REQUEST_URI'] = '/buy/?x=[' . self::CANARY_TAG . ']';

		$output = $this->render_block_page( $button_id );

		$this->assertSame( 0, $this->canary_runs, 'The shortcode from the request ran.' );
		$this->assertStringNotContainsString( self::CANARY_OUTPUT, $output );
		$this->assertStringContainsString( "swpm_page_url: 'http://example.org/buy/?x=%5B" . self::CANARY_TAG . "%5D'", $output );
	}

	public function test_block_with_stripe_subscription_button_does_not_run_a_shortcode_from_the_request() {
		$button_id              = $this->create_stripe_button( 'stripe_sca_subscription' );
		$_SERVER['REQUEST_URI'] = '/buy/?x=[' . self::CANARY_TAG . ']';

		$output = $this->render_block_page( $button_id );

		$this->assertSame( 0, $this->canary_runs, 'The shortcode from the request ran.' );
		$this->assertStringNotContainsString( self::CANARY_OUTPUT, $output );
		$this->assertStringContainsString( "swpm_page_url: 'http://example.org/buy/?x=%5B" . self::CANARY_TAG . "%5D'", $output );
	}

	public function test_block_with_a_normal_request_shows_the_button_with_the_page_address() {
		$button_id              = $this->create_stripe_button( 'stripe_sca_buy_now' );
		$_SERVER['REQUEST_URI'] = '/buy/?x=hello';

		$output = $this->render_block_page( $button_id );

		$this->assertStringContainsString( 'swpm-stripe-buy-now-wrapper', $output );
		$this->assertStringContainsString( "swpm_page_url: 'http://example.org/buy/?x=hello'", $output );
		//The button's own script still has its brackets (a selector), so the fix must not change the whole output.
		$this->assertStringContainsString( 'input[type="image"]', $output );
	}
}
