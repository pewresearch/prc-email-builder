<?php
/**
 * Scoped Campaign / Transactional / Audiences DataViews admin list pages.
 *
 * @package    PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use function PRC\Platform\Wp_Admin_Dataview\plain_text;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers per-post-type DataViews list screens, rewrites Emails menu
 * destinations, and redirects bare edit.php list URLs (with ?classic=1 escape).
 */
class Email_Lists {
	public const CAMPAIGNS_PAGE_SLUG     = 'prc-email-builder-campaigns';
	public const TRANSACTIONAL_PAGE_SLUG = 'prc-email-builder-transactional';
	public const AUDIENCES_PAGE_SLUG     = 'prc-email-builder-audiences';
	public const AUDIENCE_LIST_ID        = 'prc_email_audience';
	public const SCRIPT_HANDLE           = 'prc-email-builder-admin-dataview';
	public const FIELD_MODULE            = '@prc/email-builder/admin-dataview-fields';
	private const FIELD_MODULE_PATH      = '/build/admin-dataview-fields/index.js';

	/**
	 * Bind list registration, assets, and provider localization.
	 *
	 * @param Loader $loader Plugin loader.
	 */
	public function __construct( Loader $loader ) {
		$loader->add_action( 'prc_wp_admin_dataview_register_lists', $this, 'register_lists' );
		$loader->add_action( 'prc_wp_admin_dataview_register_fields', $this, 'register_fields' );
		$loader->add_action( 'init', $this, 'register_field_module' );
		$loader->add_action( 'admin_enqueue_scripts', $this, 'enqueue_provider_assets', 20 );
		$loader->add_filter( 'prc_wp_admin_dataview_localize', $this, 'localize_provider', 10, 2 );
	}

	/**
	 * Admin URL for a scoped DataViews page.
	 *
	 * @param string $scope campaign, txn, or audience.
	 */
	public static function get_page_url( string $scope ): string {
		$page = match ( $scope ) {
			'txn' => self::TRANSACTIONAL_PAGE_SLUG,
			'audience' => self::AUDIENCES_PAGE_SLUG,
			default => self::CAMPAIGNS_PAGE_SLUG,
		};

		return admin_url(
			'edit.php?post_type=' . Post_Type::CAMPAIGN_POST_TYPE . '&page=' . $page
		);
	}

	/**
	 * Resolve scope from an admin page slug.
	 *
	 * @param string $page_slug Admin page slug.
	 */
	public static function scope_from_page_slug( string $page_slug ): ?string {
		return match ( $page_slug ) {
			self::CAMPAIGNS_PAGE_SLUG => 'campaign',
			self::TRANSACTIONAL_PAGE_SLUG => 'txn',
			self::AUDIENCES_PAGE_SLUG => 'audience',
			default => null,
		};
	}

	/**
	 * Register campaign, transactional, and audience lists with the shared shell.
	 *
	 * @param object $lists Shared list registry.
	 */
	public function register_lists( $lists ): void {
		if ( ! is_object( $lists ) || ! method_exists( $lists, 'register' ) ) {
			return;
		}

		$parent    = 'edit.php?post_type=' . Post_Type::CAMPAIGN_POST_TYPE;
		$duplicate = array(
			'includeMeta' => array(
				'prc_email_subject',
				'prc_email_preview_text',
				'prc_email_template_slug',
				'prc_email_mailchimp_audience_id',
				'prc_email_mailchimp_segment_id',
				'prc_email_delivery_mode',
				'prc_email_audience_option_key',
				'prc_email_mandrill_template',
			),
		);
		$lists->register(
			array(
				'postType'             => Post_Type::CAMPAIGN_POST_TYPE,
				'pageSlug'             => self::CAMPAIGNS_PAGE_SLUG,
				'menuTitle'            => __( 'Campaigns', 'prc-email-builder' ),
				'pageTitle'            => __( 'Campaigns', 'prc-email-builder' ),
				'restPath'             => '/prc-email-builder/v1/library',
				'menuParent'           => $parent,
				'hideDefaultNewButton' => true,
				'postTypeScope'        => 'campaign',
				'duplicate'            => $duplicate,
				'refreshIntervalMs'    => 60000,
				'activity'             => array( 'descriptionField' => 'subject' ),
			)
		);

		$lists->register(
			array(
				'postType'             => Post_Type::TRANSACTIONAL_POST_TYPE,
				'pageSlug'             => self::TRANSACTIONAL_PAGE_SLUG,
				'menuTitle'            => __( 'Transactional', 'prc-email-builder' ),
				'pageTitle'            => __( 'Transactional Emails', 'prc-email-builder' ),
				'restPath'             => '/prc-email-builder/v1/library',
				'menuParent'           => $parent,
				'hideDefaultNewButton' => true,
				'postTypeScope'        => 'txn',
				'duplicate'            => $duplicate,
			)
		);

		$lists->register(
			array(
				'postType'          => self::AUDIENCE_LIST_ID,
				'kind'              => 'collection',
				'pageSlug'          => self::AUDIENCES_PAGE_SLUG,
				'menuTitle'         => __( 'Audiences', 'prc-email-builder' ),
				'pageTitle'         => __( 'Audiences', 'prc-email-builder' ),
				'singularLabel'     => __( 'Audience', 'prc-email-builder' ),
				'restPath'          => '/prc-email-builder/v1/audiences-system/library',
				'menuParent'        => $parent,
				'menuAfter'         => 'post-new.php?post_type=' . Post_Type::TRANSACTIONAL_POST_TYPE,
				'postTypeScope'     => 'audience',
				'refreshIntervalMs' => 120000,
				'defaultSort'       => array(
					'field'     => 'builtAt',
					'direction' => 'desc',
				),
			)
		);
	}

	/**
	 * Declare the Campaigns, Transactional, and Audiences list fields. Renders
	 * live in the field module.
	 *
	 * @hook prc_wp_admin_dataview_register_fields
	 *
	 * @param object $fields Entity Fields bridge.
	 */
	public function register_fields( $fields ): void {
		$newsletter_lists = array_map(
			static fn( array $term ): array => array(
				'value' => $term['slug'],
				'label' => $term['label'],
			),
			$this->get_newsletter_list_terms()
		);

		foreach ( array( 'campaign', 'txn' ) as $scope ) {
			$post_type = 'txn' === $scope ? Post_Type::TRANSACTIONAL_POST_TYPE : Post_Type::CAMPAIGN_POST_TYPE;
			$defs      = array();

			if ( 'campaign' === $scope ) {
				$defs[] = array(
					'id'            => 'newsletterLists',
					'label'         => __( 'Newsletter List', 'prc-email-builder' ),
					'elements'      => $newsletter_lists,
					'filterBy'      => array(
						'operators' => array( 'isAny' ),
						'isPrimary' => true,
					),
					'enableSorting' => false,
				);
			}

			$defs[] = array(
				'id'            => 'sendStatus',
				'label'         => __( 'Send Status', 'prc-email-builder' ),
				'elements'      => Send_Status::library_filter_options( $scope ),
				'filterBy'      => array( 'operators' => array( 'isAny' ) ),
				'enableSorting' => false,
			);
			$defs[] = array(
				'id'            => 'openRate',
				'label'         => __( 'Open rate', 'prc-email-builder' ),
				'enableSorting' => true,
			);
			$defs[] = array(
				'id'            => 'clickRate',
				'label'         => __( 'Click rate', 'prc-email-builder' ),
				'enableSorting' => true,
			);
			$defs[] = array(
				'id'            => 'stats',
				'label'         => __( 'Stats', 'prc-email-builder' ),
				'enableSorting' => false,
				'enableHiding'  => true,
			);
			$defs[] = array(
				'id'                 => 'subject',
				'type'               => 'text',
				'label'              => __( 'Subject', 'prc-email-builder' ),
				'readOnly'           => true,
				'enableGlobalSearch' => false,
				'enableSorting'      => false,
			);
			$defs[] = array(
				'id'            => 'modified',
				'type'          => 'datetime',
				'label'         => __( 'Last Modified', 'prc-email-builder' ),
				'enableSorting' => true,
			);

			$fields->register( 'prc-email-builder', $post_type, $defs, self::FIELD_MODULE );
		}

		$fields->register( 'prc-email-builder', self::AUDIENCE_LIST_ID, $this->get_audience_fields(), self::FIELD_MODULE );
	}

	/**
	 * Audiences list fields.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_audience_fields(): array {
		$builders = array(
			array(
				'value' => 'mailchimp',
				'label' => __( 'Mailchimp', 'prc-email-builder' ),
			),
		);
		foreach ( Audience_Builder_Registry::to_js() as $builder ) {
			$builders[] = array(
				'value' => $builder['slug'],
				'label' => $builder['label'],
			);
		}
		$builders[] = array(
			'value' => 'other',
			'label' => __( 'Other', 'prc-email-builder' ),
		);

		$read_only = static fn( string $id, string $label, array $extra = array() ): array => array_merge(
			array(
				'id'            => $id,
				'label'         => $label,
				'readOnly'      => true,
				'enableSorting' => false,
				'filterBy'      => false,
			),
			$extra
		);

		return array(
			$read_only(
				'recordType',
				__( 'Type', 'prc-email-builder' ),
				array(
					'elements' => array(
						array(
							'value' => 'newsletter-list',
							'label' => __( 'Newsletter list', 'prc-email-builder' ),
						),
						array(
							'value' => 'audience',
							'label' => __( 'Recipient list', 'prc-email-builder' ),
						),
						array(
							'value' => 'job',
							'label' => __( 'Building', 'prc-email-builder' ),
						),
					),
					'filterBy' => array(
						'operators' => array( 'isAny' ),
						'isPrimary' => true,
					),
				)
			),
			$read_only( 'status', __( 'Status', 'prc-email-builder' ) ),
			$read_only(
				'count',
				__( 'Recipients', 'prc-email-builder' ),
				array(
					'type'          => 'integer',
					'enableSorting' => true,
				)
			),
			$read_only(
				'builder',
				__( 'Built from', 'prc-email-builder' ),
				array(
					'elements' => $builders,
					'filterBy' => array( 'operators' => array( 'isAny' ) ),
				)
			),
			$read_only( 'sentCount', __( 'Sent', 'prc-email-builder' ), array( 'type' => 'integer' ) ),
			$read_only( 'avgOpenRate', __( 'Avg. open', 'prc-email-builder' ) ),
			$read_only( 'avgClickRate', __( 'Avg. click', 'prc-email-builder' ) ),
			$read_only( 'lastSentAt', __( 'Last sent', 'prc-email-builder' ), array( 'type' => 'datetime' ) ),
			$read_only( 'sourceTitle', __( 'Source', 'prc-email-builder' ) ),
			$read_only( 'verification', __( 'Verification', 'prc-email-builder' ) ),
			$read_only(
				'builtAt',
				__( 'Built', 'prc-email-builder' ),
				array(
					'type'          => 'datetime',
					'enableSorting' => true,
				)
			),
			$read_only( 'referenceCount', __( 'Used by emails', 'prc-email-builder' ), array( 'type' => 'integer' ) ),
			$read_only( 'id', __( 'Key', 'prc-email-builder' ), array( 'type' => 'text' ) ),
		);
	}

	/**
	 * Register the script module with the JS parts of the list fields.
	 *
	 * @hook init
	 */
	public function register_field_module(): void {
		$path = PRC_EMAIL_BUILDER_DIR . self::FIELD_MODULE_PATH;
		if ( ! file_exists( $path ) ) {
			return;
		}

		wp_register_script_module(
			self::FIELD_MODULE,
			plugins_url( self::FIELD_MODULE_PATH, PRC_EMAIL_BUILDER_FILE ),
			array(),
			(string) filemtime( $path )
		);
	}

	/**
	 * Add email options to the shell boot data.
	 *
	 * @param array  $localize Localized shell data.
	 * @param string $post_type Current post type.
	 * @return array
	 */
	public function localize_provider( $localize, $post_type ) {
		if ( self::AUDIENCE_LIST_ID === $post_type ) {
			$localize['email'] = array(
				'postTypeScope'               => 'audience',
				'postEditUrl'                 => esc_url_raw( admin_url( 'post.php' ) ),
				'transactionalPostType'       => Post_Type::TRANSACTIONAL_POST_TYPE,
				'campaignPostType'            => Post_Type::CAMPAIGN_POST_TYPE,
				'newsletterListTaxonomy'      => Post_Type::TAXONOMY,
				'campaignPatternCategorySlug' => Patterns::CAMPAIGN_CATEGORY_SLUG,
				'canManageLists'              => current_user_can( 'manage_categories' ),
				'mailchimpConnected'          => ( new Mailchimp() )->is_connected(),
				'audienceBuilders'            => Audience_Builder_Registry::to_js(),
			);
			return $localize;
		}

		if ( ! Post_Type::is_email_post_type( $post_type ) ) {
			return $localize;
		}

		$scope                = Post_Type::TRANSACTIONAL_POST_TYPE === $post_type ? 'txn' : 'campaign';
		$localize['statuses'] = array(
			array(
				'value' => 'publish',
				'label' => __( 'Published', 'prc-email-builder' ),
			),
			array(
				'value' => 'draft',
				'label' => __( 'Draft', 'prc-email-builder' ),
			),
			array(
				'value' => 'private',
				'label' => __( 'Private', 'prc-email-builder' ),
			),
		);
		$localize['email']    = array(
			'postEditUrl'                 => esc_url_raw( admin_url( 'post.php' ) ),
			'campaignNewUrl'              => esc_url_raw( admin_url( 'post-new.php?post_type=' . Post_Type::CAMPAIGN_POST_TYPE ) ),
			'transactionalNewUrl'         => esc_url_raw( admin_url( 'post-new.php?post_type=' . Post_Type::TRANSACTIONAL_POST_TYPE ) ),
			'postTypeScope'               => $scope,
			'newsletterLists'             => $this->get_newsletter_list_terms(),
			'researchTeams'               => $this->get_research_team_options(),
			'campaignPostType'            => Post_Type::CAMPAIGN_POST_TYPE,
			'transactionalPostType'       => Post_Type::TRANSACTIONAL_POST_TYPE,
			'newsletterListTaxonomy'      => Post_Type::TAXONOMY,
			'campaignPatternCategorySlug' => Patterns::CAMPAIGN_CATEGORY_SLUG,
		);

		return $localize;
	}

	/**
	 * Enqueue the email provider after the shared shell.
	 *
	 * @param string $hook_suffix Current admin hook.
	 */
	public function enqueue_provider_assets( string $hook_suffix ): void {
		unset( $hook_suffix );

		if ( ! wp_script_is( 'prc-wp-admin-dataview', 'enqueued' ) ) {
			return;
		}

		$asset_file = PRC_EMAIL_BUILDER_DIR . '/build/admin-dataview/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}

		$asset = require $asset_file;
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'build/admin-dataview/index.js', PRC_EMAIL_BUILDER_FILE ),
			array_merge( $asset['dependencies'], array( 'prc-wp-admin-dataview' ) ),
			$asset['version'],
			true
		);

		if ( file_exists( PRC_EMAIL_BUILDER_DIR . '/build/admin-dataview/style-index.css' ) ) {
			$style_deps = array( 'wp-components' );
			if ( in_array( 'prc-components', $asset['dependencies'], true ) ) {
				$style_deps[] = 'prc-components';
			}

			wp_enqueue_style(
				self::SCRIPT_HANDLE,
				plugins_url( 'build/admin-dataview/style-index.css', PRC_EMAIL_BUILDER_FILE ),
				$style_deps,
				$asset['version']
			);
		}
	}

	/**
	 * Newsletter list taxonomy terms for filter dropdowns and campaign create.
	 *
	 * @return array<int, array{termId: int, slug: string, label: string, campaignPattern: string}>
	 */
	private function get_newsletter_list_terms(): array {
		$terms = get_terms(
			array(
				'taxonomy'   => Post_Type::TAXONOMY,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		$formatted = array_map(
			static function ( \WP_Term $term ) {
				$pattern = Newsletter_List::sanitize_campaign_pattern(
					(string) get_term_meta(
						$term->term_id,
						Newsletter_List::CAMPAIGN_PATTERN_META_KEY,
						true
					)
				);

				return array(
					'termId'          => (int) $term->term_id,
					'slug'            => $term->slug,
					'label'           => plain_text( (string) $term->name ),
					'campaignPattern' => $pattern,
				);
			},
			$terms
		);

		usort(
			$formatted,
			static fn( array $a, array $b ) => strcmp( $a['label'], $b['label'] )
		);

		return $formatted;
	}

	/**
	 * Research team taxonomy terms for the links newsletter generator.
	 *
	 * @return array<int, array{termId: int, slug: string, label: string}>
	 */
	private function get_research_team_options(): array {
		if ( ! taxonomy_exists( 'research-teams' ) ) {
			return array();
		}

		$terms = get_terms(
			array(
				'taxonomy'   => 'research-teams',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return array();
		}

		$formatted = array_map(
			static fn( \WP_Term $term ) => array(
				'termId' => (int) $term->term_id,
				'slug'   => $term->slug,
				'label'  => plain_text( (string) $term->name ),
			),
			$terms
		);

		usort(
			$formatted,
			static fn( array $a, array $b ) => strcmp( $a['label'], $b['label'] )
		);

		return $formatted;
	}
}
