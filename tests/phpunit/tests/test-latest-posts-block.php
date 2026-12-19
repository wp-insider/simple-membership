<?php
/**
 * The core Latest Posts block in full content mode prints the raw post_content (no the_content filter).
 * A visitor must not see the content of a protected post there. From the 2026-12 report on 4.9.4.
 */
class Test_Latest_Posts_Block extends WP_UnitTestCase {

	const PROTECTED_MARKER   = 'SWPM-PROTECTED-MARKER';
	const UNPROTECTED_MARKER = 'SWPM-PUBLIC-MARKER';

	private function post( $content, $protected ) {
		$post_id = self::factory()->post->create(
			array(
				'post_content' => $content,
				'post_status'  => 'publish',
			)
		);
		if ( $protected ) {
			$level_id = SWPM_Test_Factory::create_level();
			SwpmProtection::apply_protection_to_post( $post_id, array( $level_id ) );
		}
		return $post_id;
	}

	private function render_latest_posts( $mode ) {
		$attrs = wp_json_encode(
			array(
				'displayPostContent'      => true,
				'displayPostContentRadio' => $mode,
			)
		);
		return do_blocks( '<!-- wp:latest-posts ' . $attrs . ' /-->' );
	}

	public function test_full_content_of_a_protected_post_is_hidden_from_a_visitor() {
		$this->post( 'Members only ' . self::PROTECTED_MARKER, true );
		$this->post( 'Public post ' . self::UNPROTECTED_MARKER, false );

		$output = $this->render_latest_posts( 'full_post' );

		$this->assertStringNotContainsString( self::PROTECTED_MARKER, $output );
		$this->assertStringContainsString( self::UNPROTECTED_MARKER, $output );
	}

	public function test_excerpt_mode_of_a_protected_post_is_hidden_from_a_visitor() {
		$this->post( 'Members only ' . self::PROTECTED_MARKER, true );

		$this->assertStringNotContainsString( self::PROTECTED_MARKER, $this->render_latest_posts( 'excerpt' ) );
	}

	public function test_post_password_required_is_unchanged_outside_the_block() {
		$post_id = $this->post( 'Members only ' . self::PROTECTED_MARKER, true );

		$this->render_latest_posts( 'full_post' );

		//The filter is only on while the block renders.
		$this->assertFalse( post_password_required( $post_id ) );
	}
}
