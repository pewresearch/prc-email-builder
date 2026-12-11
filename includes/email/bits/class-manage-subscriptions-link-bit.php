<?php
/**
 * The "manage your subscriptions" bit for newsletter emails.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use WP_Block;

use PRC\Primitives\Feature_Flags\VisitorContext;

use function PRC\Platform\Block_Bits\register_block_bit;
use function PRC\Primitives\Feature_Flags\is_feature_enabled;
use function PRC\Primitives\Feature_Flags\register_feature_flag;

/**
 * `prc-email-builder/manage-subscriptions-link`: a link to the Subscription Center.
 *
 * Mailchimp's own `*|UPDATE_PROFILE|*` link opens a page that needs no sign-in
 * and can change a reader's address in Mailchimp alone. This bit links to the
 * Subscription Center in User Accounts instead. It asks User Accounts for the
 * link through the `prc_platform_subscription_link` filter and imports nothing
 * from that plugin.
 *
 * On the campaign channel the bit always prints a link. With the flag off, or
 * with no User Accounts answer, it prints `*|UPDATE_PROFILE|*`, so the email
 * keeps a preferences link in every state. On the system email channel there is
 * no Mailchimp, so the bit prints nothing without an answer.
 *
 * Unsubscribe stays Mailchimp's `*|UNSUB|*` in the template footer. There is no
 * bit for it, so an editor cannot remove it.
 */
final class Manage_Subscriptions_Link_Bit extends Email_Span_Bit {
	public const NAME = 'prc-email-builder/manage-subscriptions-link';

	public const FLAG = 'email-builder/manage-subscriptions-link';

	/**
	 * The hand-off filter that User Accounts answers while the Subscription Center is on.
	 */
	public const LINK_FILTER = 'prc_platform_subscription_link';

	public const KIND_MANAGE = 'manage';

	/**
	 * Mailchimp's own preferences link: the fallback on the campaign channel.
	 */
	public const MAILCHIMP_PROFILE_TAG = '*|UPDATE_PROFILE|*';

	/**
	 * Whether the flag was registered on this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * The flag's value for this request, read once.
	 *
	 * @var bool|null
	 */
	private static ?bool $enabled = null;

	/**
	 * Constructor.
	 *
	 * @param Loader|null $loader Plugin loader.
	 */
	public function __construct( ?Loader $loader = null ) {
		if ( null === $loader ) {
			return;
		}
		$loader->add_action( 'init', self::class, 'register_feature_flag', 5 );
		$loader->add_action( 'init', $this, 'register', 11 );
		$this->add_email_filters( $loader );
	}

	/**
	 * The bit name.
	 *
	 * @return string
	 */
	public function get_bit_name(): string {
		return self::NAME;
	}

	/**
	 * Register the flag. Nothing happens without the feature flag API.
	 *
	 * @hook init priority 5
	 */
	public static function register_feature_flag(): void {
		if ( ! function_exists( '\PRC\Primitives\Feature_Flags\register_feature_flag' ) ) {
			return;
		}

		register_feature_flag(
			self::FLAG,
			array(
				'label'       => __( 'Manage subscriptions link in emails', 'prc-email-builder' ),
				'description' => __( 'Lets a newsletter email link to the Subscription Center instead of Mailchimp\'s update profile page. Offers the Manage subscriptions bit in the editor, and uses the same link in the default template footer. Off: any saved bit and the footer keep Mailchimp\'s update profile link. Needs the Subscription Center flags in User Accounts on first, or the email keeps Mailchimp\'s link. Site-wide: only an experiment for everyone turns it on.', 'prc-email-builder' ),
				'default'     => false,
			)
		);
		self::$registered = true;
		self::$enabled    = null;
	}

	/**
	 * Whether the flag is on for the site. Read once per request.
	 *
	 * Campaigns build and send from cron and REST with no visitor, so the flag
	 * is read for an empty visitor.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		if ( null === self::$enabled ) {
			self::$enabled = self::$registered
				&& function_exists( '\PRC\Primitives\Feature_Flags\is_feature_enabled' )
				&& is_feature_enabled( self::FLAG, new VisitorContext() );
		}
		return self::$enabled;
	}

	/**
	 * Forget the flag value read on this request. For tests.
	 */
	public static function reset_cache(): void {
		self::$enabled = null;
	}

	/**
	 * Register the bit. It is not offered in the editor while the flag is off.
	 *
	 * @hook init priority 11
	 */
	public function register(): void {
		if ( ! function_exists( '\PRC\Platform\Block_Bits\register_block_bit' ) || ! self::is_enabled() ) {
			return;
		}
		register_block_bit(
			self::NAME,
			array(
				'label'               => __( 'Manage subscriptions link', 'prc-email-builder' ),
				'category'            => 'Email',
				'allowed_block_types' => array( 'core/paragraph', 'core/heading' ),
				'attributes'          => array(
					'label' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_strategy'     => 'callback',
				'render_callback'     => array( $this, 'render' ),
				'default_text'        => self::default_label(),
			)
		);
	}

	/**
	 * The link text when an editor sets none.
	 *
	 * @return string
	 */
	public static function default_label(): string {
		return __( 'Manage your subscriptions', 'prc-email-builder' );
	}

	/**
	 * The href a channel gets: the Subscription Center link, or the fallback.
	 *
	 * @param string $channel A {@see Render_Channel} constant.
	 * @return string The URL, `*|UPDATE_PROFILE|*` (campaign channel only), or '' for no link.
	 */
	public static function resolve_url( string $channel ): string {
		if ( self::is_enabled() && false !== has_filter( self::LINK_FILTER ) ) {
			$url = apply_filters( self::LINK_FILTER, '', self::KIND_MANAGE, array( 'channel' => $channel ) );
			if ( is_string( $url ) && 1 === preg_match( '~^https?://~i', $url ) ) {
				return $url;
			}
		}

		return Render_Channel::SYSTEM_EMAIL === $channel ? '' : self::MAILCHIMP_PROFILE_TAG;
	}

	/**
	 * The link the default template footer shows, or null for no link.
	 *
	 * The footer uses the same resolver as the bit, so the two agree. The
	 * `prc_email_builder_footer_manage_preferences` filter hides only Mailchimp's
	 * own page. The Subscription Center link is not Mailchimp's page, so the
	 * filter does not hide it.
	 *
	 * @param string $channel A {@see Render_Channel} constant.
	 * @return array{ href: string, label: string }|null
	 */
	public static function footer_link( string $channel = Render_Channel::CAMPAIGN ): ?array {
		$url = self::resolve_url( $channel );
		if ( '' === $url ) {
			return null;
		}
		if ( self::MAILCHIMP_PROFILE_TAG !== $url ) {
			return array(
				'href'  => $url,
				'label' => __( 'Manage subscriptions', 'prc-email-builder' ),
			);
		}

		/**
		 * Filters whether the footer shows the Mailchimp "Manage preferences" link (`*|UPDATE_PROFILE|*`).
		 *
		 * The footer shows this link only when the Subscription Center link is not available.
		 *
		 * @param bool $show Whether to show the link. Default true.
		 */
		if ( ! (bool) apply_filters( 'prc_email_builder_footer_manage_preferences', true ) ) {
			return null;
		}
		return array(
			'href'  => $url,
			'label' => __( 'Manage preferences', 'prc-email-builder' ),
		);
	}

	/**
	 * Escape an href this class resolved.
	 *
	 * The function esc_url() would turn the merge tag into "http://*|UPDATE_PROFILE|*".
	 *
	 * @param string $url A URL or the Mailchimp merge tag.
	 * @return string Safe for a double-quoted href attribute.
	 */
	public static function escape_href( string $url ): string {
		return self::MAILCHIMP_PROFILE_TAG === $url ? esc_attr( $url ) : esc_url( $url );
	}

	/**
	 * Print the link.
	 *
	 * @param array<string, mixed> $attributes     Bit attributes: `label`.
	 * @param array                $parsed_block   Parent block.
	 * @param WP_Block|null        $block_instance Block instance.
	 * @param array<string, mixed> $context        Render context. `channel` picks the channel.
	 * @return string The anchor, or '' on the system email channel with no link.
	 */
	public function render( array $attributes, array $parsed_block = array(), ?WP_Block $block_instance = null, array $context = array() ): string {
		unset( $parsed_block, $block_instance );

		$url = self::resolve_url( Render_Channel::current( $context ) );
		if ( '' === $url ) {
			return '';
		}

		$label = isset( $attributes['label'] ) ? trim( (string) $attributes['label'] ) : '';
		if ( '' === $label ) {
			$label = self::default_label();
		}

		return sprintf(
			'<a class="prc-block-bit prc-block-bit-manage-link footer-link" data-prc-block-bit="%1$s" href="%2$s">%3$s</a>',
			esc_attr( self::NAME ),
			self::escape_href( $url ),
			esc_html( $label )
		);
	}
}
