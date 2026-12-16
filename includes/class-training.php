<?php
/**
 * Email campaign first-visit training module.
 *
 * @package PRC\Platform\Email_Builder
 */

declare( strict_types=1 );

namespace PRC\Platform\Email_Builder;

/**
 * Soft-depends on prc-wp-admin-training through its register action. The
 * steps are in `src/training/`, on the `@prc/training` package.
 */
class Training {
	public const MODULE_ID     = 'prc-email-builder/campaign-first-visit';
	public const SCRIPT_HANDLE = 'prc-email-builder-training';
	public const JS_GLOBAL     = 'prcEmailBuilderTraining';

	/**
	 * Constructor.
	 *
	 * @param Loader $loader Loader.
	 */
	public function __construct( Loader $loader ) {
		$loader->add_action( 'prc_wp_admin_training_register_modules', $this, 'register_module' );
		$loader->add_action( 'admin_enqueue_scripts', $this, 'register_script' );
	}

	/**
	 * Register the campaign first-visit module.
	 *
	 * @hook prc_wp_admin_training_register_modules
	 *
	 * @param object $registry Training module registry.
	 */
	public function register_module( $registry ): void {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}

		$registry->register( self::module_config() );
	}

	/**
	 * Module definition. It starts on the campaigns list and continues in the campaign editor.
	 *
	 * @return array<string, mixed>
	 */
	public static function module_config(): array {
		return array(
			'id'         => self::MODULE_ID,
			'title'      => __( 'Create and send a campaign', 'prc-email-builder' ),
			'version'    => 1,
			'capability' => 'edit_posts',
			'screens'    => array_values( self::screens() ),
			'script'     => self::SCRIPT_HANDLE,
			'autoStart'  => true,
		);
	}

	/**
	 * The two screens of the module. The script reads them to place each step.
	 *
	 * @return array{list: array<string, string>, editor: array<string, string>}
	 */
	public static function screens(): array {
		return array(
			'list'   => array(
				'kind'     => 'pageSlug',
				'pageSlug' => Email_Lists::CAMPAIGNS_PAGE_SLUG,
			),
			'editor' => array(
				'kind'     => 'postTypeEditor',
				'postType' => Post_Type::CAMPAIGN_POST_TYPE,
			),
		);
	}

	/**
	 * Register the training script. prc-wp-admin-training loads it on the two screens.
	 *
	 * @hook admin_enqueue_scripts
	 */
	public function register_script(): void {
		$asset_file = PRC_EMAIL_BUILDER_DIR . '/build/training/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = include $asset_file;
		wp_register_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'build/training/index.js', PRC_EMAIL_BUILDER_FILE ),
			(array) ( $asset['dependencies'] ?? array() ),
			(string) ( $asset['version'] ?? PRC_EMAIL_BUILDER_VERSION ),
			true
		);
		wp_set_script_translations( self::SCRIPT_HANDLE, 'prc-email-builder' );
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			sprintf( 'window.%s = %s;', self::JS_GLOBAL, (string) wp_json_encode( array( 'screens' => self::screens() ) ) ),
			'before'
		);
	}
}
