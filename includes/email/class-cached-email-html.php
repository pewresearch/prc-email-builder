<?php
/**
 * Resolves email HTML for newsletter sends.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use WP_Error;

/**
 * Shared helper for Mandrill send flows (REST, WP-CLI).
 *
 * Email HTML is rendered synchronously via Email_Block_Converter.
 */
class Cached_Email_Html {

	/**
	 * Returns wrapped email HTML from the deterministic block converter.
	 *
	 * The render context names the channel, so bits know what the HTML is for.
	 * A campaign is built once and every recipient gets the same HTML.
	 *
	 * @param int    $post_id Newsletter post ID.
	 * @param string $channel A {@see Render_Channel} constant. Default is a Mailchimp campaign.
	 * @return string|WP_Error Full email HTML document, or WP_Error.
	 */
	public static function resolve( int $post_id, string $channel = Render_Channel::CAMPAIGN ): string|WP_Error {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error(
				'post_not_found',
				sprintf( 'Post %d not found.', $post_id )
			);
		}

		$previous = Render_Channel::open( $channel );
		try {
			$content = ( new Email_Block_Converter() )->convert( $post );
			$html    = '' !== $content ? Email_Template::wrap( $content, $post_id ) : '';
		} finally {
			Render_Channel::close( $previous );
		}

		if ( '' === $content ) {
			return new WP_Error(
				'empty_content',
				sprintf( 'Newsletter post %d has no renderable block content.', $post_id )
			);
		}

		return $html;
	}

	/**
	 * Returns the email HTML for a Mailchimp campaign, checked for the unsubscribe link.
	 *
	 * Use this for every step that puts campaign HTML in Mailchimp. A missing
	 * `*|UNSUB|*` link stops the step. Mailchimp would add its own footer.
	 *
	 * @param int $post_id Newsletter post ID.
	 * @return string|WP_Error Full email HTML document, or WP_Error.
	 */
	public static function resolve_for_campaign( int $post_id ): string|WP_Error {
		$html = self::resolve( $post_id, Render_Channel::CAMPAIGN );
		if ( is_wp_error( $html ) || '' === $html ) {
			return $html;
		}

		$checked = Unsubscribe_Check::assert_in_html( $html );
		return is_wp_error( $checked ) ? $checked : $html;
	}
}
