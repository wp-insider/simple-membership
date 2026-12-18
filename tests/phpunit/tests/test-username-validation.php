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
}
