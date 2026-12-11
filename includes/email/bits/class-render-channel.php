<?php
/**
 * The delivery channel an email renders for.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use PRC\Platform\Block_Bits\Bit_Render_Context;

/**
 * Names the channel in the Block Bits render context.
 *
 * A Mailchimp campaign is built once and every recipient gets the same HTML,
 * so it can hold only links that are the same for every reader and Mailchimp
 * merge tags. A system email is built once per recipient and goes through
 * Mandrill, which does not fill Mailchimp merge tags.
 *
 * A render with no channel in its context is a Mailchimp campaign render.
 */
final class Render_Channel {
	public const CAMPAIGN = 'mailchimp-campaign';

	public const SYSTEM_EMAIL = 'system-email';

	public const CONTEXT_KEY = 'channel';

	/**
	 * Open the render context with a channel set. Keeps any values already in it.
	 *
	 * @param string $channel A channel constant of this class.
	 * @return array<string, mixed>|null The previous context for {@see Render_Channel::close()}, or null when none was open.
	 */
	public static function open( string $channel ): ?array {
		if ( ! class_exists( Bit_Render_Context::class ) ) {
			return null;
		}

		$previous = Bit_Render_Context::is_active() ? Bit_Render_Context::all() : null;
		Bit_Render_Context::set( array_merge( $previous ?? array(), array( self::CONTEXT_KEY => $channel ) ) );
		return $previous;
	}

	/**
	 * Put the render context back the way {@see Render_Channel::open()} found it.
	 *
	 * @param array<string, mixed>|null $previous The value open() returned.
	 */
	public static function close( ?array $previous ): void {
		if ( ! class_exists( Bit_Render_Context::class ) ) {
			return;
		}

		if ( null === $previous ) {
			Bit_Render_Context::clear();
			return;
		}
		Bit_Render_Context::set( $previous );
	}

	/**
	 * The channel of the open render context.
	 *
	 * @param array<string, mixed>|null $context A context array, or null to read the open one.
	 * @return string A channel constant of this class.
	 */
	public static function current( ?array $context = null ): string {
		if ( null === $context ) {
			$context = class_exists( Bit_Render_Context::class ) ? Bit_Render_Context::all() : array();
		}

		$channel = $context[ self::CONTEXT_KEY ] ?? '';
		return self::SYSTEM_EMAIL === $channel ? self::SYSTEM_EMAIL : self::CAMPAIGN;
	}
}
