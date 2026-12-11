<?php
/**
 * Shared base for inline bits that print into an email.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use WP_Block;

use PRC\Platform\Block_Bits\Bit_Render_Context;

/**
 * Base class for a bit that lives as an inline span in an email paragraph or heading.
 *
 * The email converters print paragraph and heading `innerHTML` directly, so the
 * Block Bits walker (a `render_block` filter) never sees these spans. A child
 * class names its bit and renders it. This class finds each span in an email
 * fragment, renders it against the open {@see Bit_Render_Context}, and gives the
 * link the same style as other body links.
 *
 * A child that renders `''` for a span removes that span. A block that held only
 * removed spans is removed too, so the email has no stray empty line.
 */
abstract class Email_Span_Bit {
	/**
	 * The bit name, such as `prc-email-builder/confirm-link`.
	 *
	 * @return string
	 */
	abstract public function get_bit_name(): string;

	/**
	 * Print the bit, or '' to remove it from the email.
	 *
	 * @param array<string, mixed> $attributes     Bit attributes.
	 * @param array                $parsed_block   Parent block.
	 * @param WP_Block|null        $block_instance Block instance.
	 * @param array<string, mixed> $context        Render context.
	 * @return string
	 */
	abstract public function render( array $attributes, array $parsed_block = array(), ?WP_Block $block_instance = null, array $context = array() ): string;

	/**
	 * Hook the span resolver into the email paragraph and heading converters.
	 *
	 * @param Loader $loader Plugin loader.
	 */
	protected function add_email_filters( Loader $loader ): void {
		$loader->add_filter( 'prc_email_builder_email_block_core/paragraph', $this, 'resolve_in_email', 10, 1 );
		$loader->add_filter( 'prc_email_builder_email_block_core/heading', $this, 'resolve_in_email', 10, 1 );
	}

	/**
	 * Swap each span of this bit in an email fragment for its output, or for nothing.
	 *
	 * @hook prc_email_builder_email_block_core/paragraph
	 * @hook prc_email_builder_email_block_core/heading
	 * @param string $fragment Email HTML fragment for one block.
	 * @return string The fragment with the bit resolved.
	 */
	public function resolve_in_email( string $fragment ): string {
		$name = $this->get_bit_name();
		if ( ! self::content_has_bit( $fragment, $name ) ) {
			return $fragment;
		}

		$context = class_exists( Bit_Render_Context::class ) ? Bit_Render_Context::all() : array();
		$pattern = '~<span\b(?=[^>]*\sdata-prc-block-bit="' . preg_quote( $name, '~' ) . '")([^>]*)>.*?</span>~s';

		$unresolved = false;
		$resolved   = preg_replace_callback(
			$pattern,
			function ( array $m ) use ( $context, &$unresolved ): string {
				$label  = preg_match( '~\sdata-label="([^"]*)"~', $m[1], $label_match ) ? html_entity_decode( $label_match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
				$anchor = $this->render( array( 'label' => sanitize_text_field( $label ) ), array(), null, $context );
				if ( '' === $anchor ) {
					$unresolved = true;
					return '';
				}
				if ( ! class_exists( Email_Block_Integration::class ) ) {
					return $anchor;
				}
				return Email_Block_Integration::rewrite_body_links( $anchor );
			},
			$fragment
		);

		if ( ! is_string( $resolved ) ) {
			return $fragment;
		}
		if ( $unresolved && '' === trim( wp_strip_all_tags( $resolved ) ) ) {
			return '';
		}
		return $resolved;
	}

	/**
	 * Whether saved content holds a span of the named bit.
	 *
	 * @param string $content  Post content or an HTML fragment.
	 * @param string $bit_name Bit name.
	 * @return bool
	 */
	protected static function content_has_bit( string $content, string $bit_name ): bool {
		return str_contains( $content, 'data-prc-block-bit="' . $bit_name . '"' );
	}
}
