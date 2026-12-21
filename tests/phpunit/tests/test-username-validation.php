<?php
/**
 * The username check of the registration and add member forms (SwpmMemberUtils::is_valid_user_name()).
 * WordPress removes every character it doesn't allow in a login when it creates a user (sanitize_user() in strict mode).
 * So the check must only accept names WordPress keeps as they are. Otherwise the member record and its WP user get
 * different usernames (member "jo*hn", WP user "john"), and the plugin can no longer find the member's WP user.
 * The asterisk (*) isn't allowed in the browser's check since 4.5.8; the server's check has to refuse it too.
 */
class Test_Username_Validation extends WP_UnitTestCase {

	public function test_a_username_with_an_asterisk_is_refused() {
		foreach ( array( 'jo*hn', '*john', 'john*', '****' ) as $user_name ) {
			$this->assertFalse( SwpmMemberUtils::is_valid_user_name( $user_name ), 'A username with an asterisk was accepted: ' . $user_name );
		}
	}

	public function test_the_other_allowed_characters_are_still_accepted() {
		foreach ( array( 'john', 'John.Smith', 'john-smith', 'john_smith', 'john@example.com', 'user123', '1234' ) as $user_name ) {
			$this->assertTrue( SwpmMemberUtils::is_valid_user_name( $user_name ), 'A valid username was refused: ' . $user_name );
		}
	}

	public function test_an_accepted_username_is_not_changed_by_wordpress() {
		//Every character the check accepts, at least once.
		$user_names = array( 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', '0123456789', 'a.b-c_d@e' );
		foreach ( $user_names as $user_name ) {
			$this->assertTrue( SwpmMemberUtils::is_valid_user_name( $user_name ), 'A valid username was refused: ' . $user_name );
			$this->assertSame( $user_name, sanitize_user( $user_name, true ), 'WordPress would save a different login for this accepted username: ' . $user_name );
		}
	}

	public function test_an_empty_username_and_other_characters_are_refused() {
		foreach ( array( '', 'john smith', "john'smith", 'john<b>', 'john%20' ) as $user_name ) {
			$this->assertFalse( SwpmMemberUtils::is_valid_user_name( $user_name ), 'An invalid username was accepted: ' . $user_name );
		}
	}

	//WordPress refuses a login longer than 60 characters. The member record is saved before the WP user is created,
	//so the form must refuse such a name first. Otherwise registration dies and leaves a member without a WP user.
	public function test_wordpress_refuses_a_login_longer_than_60_characters() {
		$result = wp_create_user( str_repeat( 'a', 61 ), 'Test-Password-123!', 'too-long@example.com' );
		$this->assertWPError( $result );
		$this->assertSame( 'user_login_too_long', $result->get_error_code() );
	}

	public function test_the_form_refuses_a_username_longer_than_60_characters() {
		$_POST['user_name'] = str_repeat( 'a', 61 );
		$_POST['email']     = 'too-long@example.com';
		$form               = new SwpmForm( array( 'user_name' => '' ) );
		unset( $_POST['user_name'], $_POST['email'] );
		$this->assertFalse( $form->is_valid(), 'A 61-character username was accepted by the form.' );
		$this->assertArrayHasKey( 'user_name', $form->get_errors() );
	}

	public function test_the_form_accepts_a_username_of_60_characters() {
		$_POST['user_name'] = str_repeat( 'a', 60 );
		$_POST['email']     = 'sixty@example.com';
		$form               = new SwpmForm( array( 'user_name' => '' ) );
		unset( $_POST['user_name'], $_POST['email'] );
		$this->assertTrue( $form->is_valid(), 'A 60-character username was refused: ' . print_r( $form->get_errors(), true ) );
	}
}
