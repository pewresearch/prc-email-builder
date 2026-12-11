<?php
/**
 * Pre-send check that a Mailchimp campaign holds Mailchimp's unsubscribe link.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use WP_Error;

/**
 * Mailchimp requires a clickable `*|UNSUB|*` link in every campaign and allows
 * no other unsubscribe process. When the link is missing, Mailchimp adds its own
 * footer to the email. This check stops a campaign whose final HTML has no such
 * link before the HTML reaches Mailchimp.
 *
 * The link has to stay Mailchimp's tag. The default template prints it in the
 * footer, and no bit can remove it.
 */
final class Unsubscribe_Check {
	public const MERGE_TAG = '*|UNSUB|*';

	/**
	 * Whether the HTML has an anchor whose href is the unsubscribe merge tag.
	 *
	 * @param string $html Final email HTML.
	 * @return bool
	 */
	public static function has_link( string $html ): bool {
		return 1 === preg_match( '~<a\b[^>]*\shref\s*=\s*(["\'])\s*' . preg_quote( self::MERGE_TAG, '~' ) . '\s*\1~i', $html );
	}

	/**
	 * Stop a send when the HTML has no clickable unsubscribe link.
	 *
	 * @param string $html Final email HTML.
	 * @return true|WP_Error
	 */
	public static function assert_in_html( string $html ): true|WP_Error {
		if ( self::has_link( $html ) ) {
			return true;
		}

		return new WP_Error(
			'missing_unsubscribe_link',
			'The email has no clickable unsubscribe link. Mailchimp needs a link to *|UNSUB|* in every campaign. Use a template that has it, such as the default template.',
			array( 'status' => 400 )
		);
	}
}
