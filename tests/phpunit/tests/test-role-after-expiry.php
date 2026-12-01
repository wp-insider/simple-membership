<?php
/**
 * The "WordPress Role After Expiry" option of a membership level: the member's WP role changes to the level's expiry role when
 * the member expires, and the level's default role is restored after a payment or an admin reactivation.
 */
class Test_Role_After_Expiry extends WP_UnitTestCase {

	/** Custom roles made by the tests (removed after each test). */
	const OPTIONS_ROLE = 'swpm_test_options_manager';
	const PROMOTE_ROLE = 'swpm_test_user_promoter';
	const PLAIN_ROLE   = 'swpm_test_plain_role';

	public function set_up() {
		parent::set_up();
		//Custom roles like the ones in the 4.9.2 report: not administrator, but with admin powers.
		add_role( self::OPTIONS_ROLE, 'Test Options Manager', array( 'read' => true, 'manage_options' => true ) );
		add_role( self::PROMOTE_ROLE, 'Test User Promoter', array( 'read' => true, 'promote_users' => true ) );
		add_role( self::PLAIN_ROLE, 'Test Plain Role', array( 'read' => true ) );
	}

	public function tear_down() {
		remove_role( self::OPTIONS_ROLE );
		remove_role( self::PROMOTE_ROLE );
		remove_role( self::PLAIN_ROLE );
		unset( $_POST['role_after_expiry'] );
		parent::tear_down();
	}

	private function member_with_wp_user( $level_id, $role ) {
		$login     = SWPM_Test_Factory::unique( 'roleuser' );
		$user_id   = self::factory()->user->create( array( 'user_login' => $login, 'user_email' => $login . '@example.com', 'role' => $role ) );
		$member_id = SWPM_Test_Factory::create_member( array( 'user_name' => $login, 'email' => $login . '@example.com', 'membership_level' => $level_id ) );
		return array( $member_id, $user_id );
	}

	private function roles_of( $user_id ) {
		return array_values( ( new WP_User( $user_id ) )->roles );
	}

	public function test_expiry_role_is_applied_and_the_level_role_is_restored() {
		$level_id = SWPM_Test_Factory::create_level( array( 'role' => 'contributor' ) );
		SWPM_Test_Factory::set_level_field( $level_id, 'role_after_expiry', 'subscriber' );
		list( $member_id, $user_id ) = $this->member_with_wp_user( $level_id, 'contributor' );

		SwpmMemberUtils::apply_expiry_role( $member_id );
		$this->assertSame( array( 'subscriber' ), $this->roles_of( $user_id ) );

		SwpmMemberUtils::restore_level_role( $member_id );
		$this->assertSame( array( 'contributor' ), $this->roles_of( $user_id ) );
	}

	public function test_nothing_changes_for_a_level_without_the_option() {
		$level_id = SWPM_Test_Factory::create_level( array( 'role' => 'contributor' ) );
		list( $member_id, $user_id ) = $this->member_with_wp_user( $level_id, 'author' );

		SwpmMemberUtils::apply_expiry_role( $member_id );
		$this->assertSame( array( 'author' ), $this->roles_of( $user_id ) );

		SwpmMemberUtils::restore_level_role( $member_id );
		$this->assertSame( array( 'author' ), $this->roles_of( $user_id ) );
	}

	public function test_an_administrator_is_never_changed() {
		$level_id = SWPM_Test_Factory::create_level( array( 'role' => 'contributor' ) );
		SWPM_Test_Factory::set_level_field( $level_id, 'role_after_expiry', 'subscriber' );
		list( $member_id, $user_id ) = $this->member_with_wp_user( $level_id, 'administrator' );

		SwpmMemberUtils::apply_expiry_role( $member_id );
		$this->assertSame( array( 'administrator' ), $this->roles_of( $user_id ) );
	}

	public function test_admin_account_status_changes_apply_and_restore_the_roles() {
		$level_id = SWPM_Test_Factory::create_level( array( 'role' => 'contributor' ) );
		SWPM_Test_Factory::set_level_field( $level_id, 'role_after_expiry', 'subscriber' );
		list( $member_id, $user_id ) = $this->member_with_wp_user( $level_id, 'contributor' );

		do_action( 'swpm_admin_account_status_updated', array( 'member_id' => $member_id, 'from_status' => 'active', 'to_status' => 'expired' ) );
		$this->assertSame( array( 'subscriber' ), $this->roles_of( $user_id ), 'Setting the member to expired must apply the expiry role.' );

		do_action( 'swpm_admin_account_status_updated', array( 'member_id' => $member_id, 'from_status' => 'expired', 'to_status' => 'active' ) );
		$this->assertSame( array( 'contributor' ), $this->roles_of( $user_id ), 'Reactivating an expired member must restore the level role.' );
	}

	public function test_activating_a_member_that_was_not_expired_keeps_its_role() {
		$level_id = SWPM_Test_Factory::create_level( array( 'role' => 'contributor' ) );
		SWPM_Test_Factory::set_level_field( $level_id, 'role_after_expiry', 'subscriber' );
		list( $member_id, $user_id ) = $this->member_with_wp_user( $level_id, 'subscriber' );

		do_action( 'swpm_admin_account_status_updated', array( 'member_id' => $member_id, 'from_status' => 'pending', 'to_status' => 'active' ) );
		$this->assertSame( array( 'subscriber' ), $this->roles_of( $user_id ) );
	}

	public function test_roles_with_admin_powers_are_not_offered_as_expiry_role() {
		$roles = SwpmMemberUtils::get_roles_for_role_after_expiry();

		$this->assertArrayNotHasKey( 'administrator', $roles );
		$this->assertArrayNotHasKey( self::OPTIONS_ROLE, $roles, 'A custom role with manage_options must not be offered.' );
		$this->assertArrayNotHasKey( self::PROMOTE_ROLE, $roles, 'A custom role with promote_users must not be offered.' );
		$this->assertArrayHasKey( self::PLAIN_ROLE, $roles, 'A custom role without admin powers is still offered.' );
		$this->assertArrayHasKey( 'subscriber', $roles );
	}

	public function test_a_role_with_admin_powers_is_not_saved_as_expiry_role() {
		$save = new ReflectionMethod( 'SwpmMembershipLevel', 'get_role_after_expiry_meta_from_request' );
		if ( PHP_VERSION_ID < 80100 ) {
			$save->setAccessible( true );//Needed before PHP 8.1 (deprecated in PHP 8.5).
		}

		$_POST['role_after_expiry'] = self::OPTIONS_ROLE;
		$meta = $save->invoke( null, 5 );
		$this->assertSame( '', $meta['meta_value'], 'A role with admin powers must be saved as empty (no role change).' );

		$_POST['role_after_expiry'] = self::PLAIN_ROLE;
		$meta = $save->invoke( null, 5 );
		$this->assertSame( self::PLAIN_ROLE, $meta['meta_value'] );
	}

	public function test_a_saved_expiry_role_with_admin_powers_is_never_applied() {
		//A level saved before the fix (or changed in the database) with such a role: the member keeps their role.
		foreach ( array( self::OPTIONS_ROLE, self::PROMOTE_ROLE ) as $admin_powers_role ) {
			$level_id = SWPM_Test_Factory::create_level( array( 'role' => 'editor' ) );
			SWPM_Test_Factory::set_level_field( $level_id, 'role_after_expiry', $admin_powers_role );
			list( $member_id, $user_id ) = $this->member_with_wp_user( $level_id, 'editor' );

			SwpmMemberUtils::apply_expiry_role( $member_id );

			$this->assertSame( array( 'editor' ), $this->roles_of( $user_id ), 'The expiry role ' . $admin_powers_role . ' must not be given.' );
			$this->assertFalse( user_can( $user_id, 'manage_options' ) );
		}
	}

	public function test_a_custom_expiry_role_without_admin_powers_is_applied() {
		$level_id = SWPM_Test_Factory::create_level( array( 'role' => 'contributor' ) );
		SWPM_Test_Factory::set_level_field( $level_id, 'role_after_expiry', self::PLAIN_ROLE );
		list( $member_id, $user_id ) = $this->member_with_wp_user( $level_id, 'contributor' );

		SwpmMemberUtils::apply_expiry_role( $member_id );
		$this->assertSame( array( self::PLAIN_ROLE ), $this->roles_of( $user_id ) );
	}
}
