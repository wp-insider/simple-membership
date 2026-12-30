<?php
/**
 * The amount check after a Stripe Buy Now checkout (StripeUtilFunctions::is_expected_payment_amount()).
 * With Stripe's automatic tax, the tax is either added on top of the price (exclusive) or already in it (inclusive).
 * Stripe reports a tax amount in both cases, so the check has to accept the price and the price plus the tax, and nothing else.
 * Before the fix, a payment with tax added on top was refused after the customer had paid (4.9.5 forum report).
 */
class Test_Stripe_Payment_Amount extends WP_UnitTestCase {

	public static function set_up_before_class() {
		parent::set_up_before_class();
		require_once SIMPLE_WP_MEMBERSHIP_PATH . 'lib/stripe-util-functions.php';
	}

	/**
	 * @dataProvider data_payments
	 */
	public function test_payment_amount_check( $price, $discount, $tax, $paid, $accepted ) {
		$this->assertSame( $accepted, StripeUtilFunctions::is_expected_payment_amount( $paid, $price - $discount, $tax ) );
	}

	public static function data_payments() {
		//Price, discount, tax, paid, accepted.
		return array(
			'no tax'                                  => array( 60.0, 0, 0, 60.0, true ),
			'exclusive tax'                           => array( 60.0, 0, 4.92, 64.92, true ),
			'inclusive tax'                           => array( 60.0, 0, 10.0, 60.0, true ),
			'promo code and exclusive tax'            => array( 60.0, 10.0, 4.10, 54.10, true ),
			'full discount'                           => array( 60.0, 60.0, 0, 0.0, true ),
			'zero-decimal currency, exclusive tax'    => array( 6000.0, 0, 600.0, 6600.0, true ),
			'less than the price'                     => array( 60.0, 0, 4.92, 50.0, false ),
			'between the price and the price and tax' => array( 60.0, 0, 4.92, 62.0, false ),
			'more than the price, without tax'        => array( 60.0, 0, 0, 64.92, false ),
		);
	}
}
