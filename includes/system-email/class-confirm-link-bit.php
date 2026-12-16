<?php
/**
 * The "confirm link" bit for system emails that offer a newsletter signup.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use WP_Block;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

use function PRC\Platform\Block_Bits\register_block_bit;

/**
 * `prc-email-builder/confirm-link`: the link that confirms a newsletter signup.
 *
 * A system email whose form has the newsletter signup box carries the reader's
 * confirmation link in its own body. The form handler puts the link in the
 * render context as `confirm_url`, and this bit prints it as a link.
 *
 * The bit prints nothing when the context has no link: the reader did not tick
 * the box, is signed in and already subscribed, was throttled, the signup
 * subscribes at once (single opt-in), or the confirmation flag is off. The editor-saved span has no text, so the email
 * has no stray placeholder in those cases.
 *
 * A system email with the signup box and no bit still works while a click is
 * needed. The form handler sends the reader a short separate confirmation email
 * instead. This class also answers the editor's question, "does this email
 * have the bit?", and "does a signup wait for a click?".
 */
class Confirm_Link_Bit extends Email_Span_Bit {
	public const NAME = 'prc-email-builder/confirm-link';

	/**
	 * The render-context key the form handler fills.
	 */
	public const CONTEXT_KEY = 'confirm_url';

	/**
	 * The hand-off filter that User Accounts answers while confirmation is on.
	 */
	public const SIGNUP_FILTER = 'prc_platform_newsletter_signup';

	/**
	 * The question filter: does a signed-out signup wait for a click?
	 *
	 * User Accounts answers it. With single opt-in on, the answer is false.
	 */
	public const REQUIRES_CLICK_FILTER = 'prc_platform_newsletter_signup_requires_click';

	public const ROUTE = '/system-email-confirm-link';

	/**
	 * Constructor.
	 *
	 * @param Loader|null $loader Plugin loader.
	 */
	public function __construct( ?Loader $loader = null ) {
		if ( null === $loader ) {
			return;
		}
		$loader->add_action( 'init', $this, 'register', 11 );
		$this->add_email_filters( $loader );
		$loader->add_action( 'rest_api_init', $this, 'register_rest_route' );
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
	 * Register the bit. Nothing happens while Block Bits is inactive.
	 *
	 * @hook init priority 11
	 */
	public function register(): void {
		if ( ! function_exists( '\PRC\Platform\Block_Bits\register_block_bit' ) ) {
			return;
		}
		register_block_bit(
			self::NAME,
			array(
				'label'               => __( 'Confirm signup link', 'prc-email-builder' ),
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
				'default_text'        => '',
			)
		);
	}

	/**
	 * Print the confirmation link, or nothing without one.
	 *
	 * @param array<string, mixed> $attributes     Bit attributes: `label`.
	 * @param array                $parsed_block   Parent block.
	 * @param WP_Block|null        $block_instance Block instance.
	 * @param array<string, mixed> $context        Render context.
	 * @return string The anchor, or '' to keep the empty editor span.
	 */
	public function render( array $attributes, array $parsed_block = array(), ?WP_Block $block_instance = null, array $context = array() ): string {
		unset( $parsed_block, $block_instance );

		$url = isset( $context[ self::CONTEXT_KEY ] ) && is_string( $context[ self::CONTEXT_KEY ] ) ? $context[ self::CONTEXT_KEY ] : '';
		if ( '' === $url ) {
			return '';
		}
		$label = isset( $attributes['label'] ) ? trim( (string) $attributes['label'] ) : '';
		if ( '' === $label ) {
			$label = __( 'Confirm your newsletter signup', 'prc-email-builder' );
		}

		return sprintf(
			'<a class="prc-block-bit prc-block-bit-confirm-link" data-prc-block-bit="%1$s" href="%2$s">%3$s</a>',
			esc_attr( self::NAME ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * Whether the email has the bit in its own content.
	 *
	 * A bit inside a synced pattern is not found. The miss is safe: the form
	 * handler then sends the separate confirmation email as well.
	 *
	 * @param WP_Post|int $post Email post.
	 * @return bool
	 */
	public static function post_has_bit( WP_Post|int $post ): bool {
		$post = $post instanceof WP_Post ? $post : get_post( $post );
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		return self::content_has_bit( (string) $post->post_content, self::NAME );
	}

	/**
	 * Whether User Accounts handles newsletter signups now.
	 *
	 * User Accounts answers the hand-off filter only while one of its signup
	 * flags is on, so an answerer is the signal, and Email Builder needs no
	 * User Accounts class. It does not say whether the reader must click.
	 *
	 * @return bool
	 */
	public static function confirmation_active(): bool {
		return false !== has_filter( self::SIGNUP_FILTER );
	}

	/**
	 * Whether a signed-out signup waits for a click on a confirm link.
	 *
	 * False while User Accounts subscribes at once (single opt-in), and false
	 * with no handler. A handler that does not answer the question counts as
	 * "waits for a click", the behavior from before single opt-in.
	 *
	 * @return bool
	 */
	public static function requires_click(): bool {
		return self::confirmation_active() && true === apply_filters( self::REQUIRES_CLICK_FILTER, true );
	}

	/**
	 * Register the editor check.
	 *
	 * @hook rest_api_init
	 */
	public function register_rest_route(): void {
		register_rest_route(
			REST_API::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'check' ),
				'permission_callback' => static fn(): bool => current_user_can( 'edit_posts' ),
				'args'                => array(
					'system_email_key' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'post_id'          => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Tell the editor whether a form's system email needs a warning.
	 *
	 * @param WP_REST_Request $request Request with `system_email_key` or `post_id`.
	 * @return WP_REST_Response|WP_Error `{ confirmation, requires_click, found, has_confirm_link }`.
	 */
	public function check( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_id = (int) $request->get_param( 'post_id' );
		$key     = (string) $request->get_param( 'system_email_key' );
		if ( $post_id <= 0 && '' !== $key ) {
			$post_id = (int) Post_Type::get_by_system_email_key( $key );
		}
		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( $post instanceof WP_Post && ! current_user_can( 'edit_post', $post->ID ) ) {
			$post = null;
		}

		return new WP_REST_Response(
			array(
				'confirmation'     => self::confirmation_active(),
				'requires_click'   => self::requires_click(),
				'found'            => $post instanceof WP_Post,
				'has_confirm_link' => $post instanceof WP_Post && self::post_has_bit( $post ),
			),
			200
		);
	}
}
