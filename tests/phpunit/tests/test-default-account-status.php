<?php
/**
 * The "Default Account Status" and "Default Account Status After Payment" settings saved as an empty value.
 * From the forum report of 2026-12 (the status is blank after a Stripe renewal): get_value() only uses its default when the setting is
 * missing, so an empty saved value was written to the member's account_state. The registration forms are tested in the endpoint tests.
 */
class Test_Default_Account_Status extends WP_UnitTestCase {

	const SETTING_KEYS = array( 'default-account-status', 'default-account-status-after-payment' );

	private $saved_settings = array();
	private $level_id;

	public function set_up() {
		parent::set_up();
		foreach ( self::SETTING_KEYS as $key ) {
			$this->saved_settings[ $key ] = SwpmSettings::get_instance()->get_value( $key, null );
		}
		$this->level_id = SWPM_Test_Factory::create_level();
	}

	public function tear_down() {
		foreach ( $this->saved_settings as $key => $value ) {
			SwpmSettings::get_instance()->set_value( $key, $value );
		}
		remove_all_filters( 'swpm_account_status_for_subscription_start_date_update' );
		parent::tear_down();
	}

	/** Sets the "after payment" setting (null: the setting is missing). */
	private function set_status_after_payment( $value ) {
		SwpmSettings::get_instance()->set_value( 'default-account-status-after-payment', $value );
	}

	/** A renewal payment for an expired member. Returns the member's new account status. */
	private function status_after_renewal() {
		$subscr_id = SWPM_Test_Factory::unique( 'sub_' );
		$member_id = SWPM_Test_Factory::create_member( array( 'subscr_id' => $subscr_id, 'membership_level' => $this->level_id, 'account_state' => 'expired' ) );
		$ipn_data  = SWPM_Test_Factory::ipn_data( array( 'subscr_id' => $subscr_id ) );
		swpm_update_member_subscription_start_date_if_applicable( $ipn_data );
		return SWPM_Test_Factory::get_member( $member_id )->account_state;
	}

	/** The first payment of a new buyer. Returns the new member's account status. */
	private function status_of_a_new_paid_member() {
		$ipn_data = SWPM_Test_Factory::ipn_data();
		swpm_handle_subsc_signup_stand_alone( $ipn_data, $this->level_id, $ipn_data['txn_id'] );
		return SWPM_Test_Factory::get_member( $ipn_data['member_id'] )->account_state;
	}

	public function data_status_after_payment() {
		return array(
			'empty'    => array( '', 'active' ),
			'missing'  => array( null, 'active' ),
			'active'   => array( 'active', 'active' ),
			'pending'  => array( 'pending', 'pending' ),
			'inactive' => array( 'inactive', 'inactive' ),
		);
	}

	/** @dataProvider data_status_after_payment */
	public function test_the_status_after_a_renewal_payment( $setting, $expected ) {
		$this->set_status_after_payment( $setting );
		$this->assertSame( $expected, $this->status_after_renewal() );
	}

	/** @dataProvider data_status_after_payment */
	public function test_the_status_of_a_new_member_created_by_a_payment( $setting, $expected ) {
		$this->set_status_after_payment( $setting );
		$this->assertSame( $expected, $this->status_of_a_new_paid_member() );
	}

	public function test_the_renewal_status_filter_gets_active_for_an_empty_setting_and_still_applies() {
		$this->set_status_after_payment( '' );
		$received = null;
		add_filter(
			'swpm_account_status_for_subscription_start_date_update',
			function ( $status ) use ( &$received ) {
				$received = $status;
				return 'pending';
			}
		);

		$this->assertSame( 'pending', $this->status_after_renewal() );
		$this->assertSame( 'active', $received );
	}

	public function data_general_settings_input() {
		return array(
			'missing'  => array( array(), 'active', 'active' ),
			'empty'    => array( array( 'default-account-status' => '', 'default-account-status-after-payment' => '' ), 'active', 'active' ),
			'selected' => array( array( 'default-account-status' => 'pending', 'default-account-status-after-payment' => 'inactive' ), 'pending', 'inactive' ),
		);
	}

	/** @dataProvider data_general_settings_input */
	public function test_the_general_settings_tab_never_saves_an_empty_status( $input, $expected_status, $expected_after_payment ) {
		$output = SwpmSettings::get_instance()->sanitize_tab_1( $input );

		$this->assertSame( $expected_status, $output['default-account-status'] );
		$this->assertSame( $expected_after_payment, $output['default-account-status-after-payment'] );
		$this->assertSame( '', $output['enable-free-membership'], 'An unchecked checkbox must still be saved as an empty value.' );
	}
}
