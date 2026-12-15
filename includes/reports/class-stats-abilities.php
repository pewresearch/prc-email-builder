<?php
/**
 * Read-only email stats abilities for MCP and REST callers.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder\Reports;

use PRC\Platform\Email_Builder\Post_Type;
use WP_Error;

/**
 * Registers campaign-query, campaign-report-get, newsletter-list-query,
 * transactional-email-query and transactional-email-report-get.
 *
 * Registered outside the WP AI feature gate. Agents on VIP Secure MCP reach
 * them with `blog_id` 20, where this plugin is active.
 */
class Stats_Abilities {
	public const CATEGORY = 'data-fetch';

	/**
	 * Constructor.
	 *
	 * @param \PRC\Platform\Email_Builder\Loader $loader Plugin loader.
	 */
	public function __construct( $loader ) {
		$loader->add_action( 'wp_abilities_api_init', $this, 'register_abilities' );
	}

	/**
	 * Register the stats abilities.
	 *
	 * @hook wp_abilities_api_init
	 */
	public function register_abilities(): void {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'prc-email-builder/campaign-query',
			array(
				'label'               => __( 'Query sent newsletter campaigns', 'prc-email-builder' ),
				'description'         => __( 'List sent Mailchimp newsletter campaigns with open rate, click rate, emails sent and unsubscribes, plus averages across every match. Filter by newsletter list and send date. Reads stored reports only; stats refresh daily for 30 days after send.', 'prc-email-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->campaign_query_input_schema(),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'items', 'aggregate', 'window' ),
					'properties' => array(
						'items'     => array(
							'type'  => 'array',
							'items' => $this->campaign_schema(),
						),
						'aggregate' => array(
							'type'        => 'object',
							'description' => 'Totals over every matching campaign, not only the returned items.',
							'properties'  => array(
								'sent_count'     => array( 'type' => 'integer' ),
								'avg_open_rate'  => array(
									'type'        => array( 'number', 'null' ),
									'description' => 'Average of tracked open rates (0–1). Null when no match has a stored rate.',
								),
								'avg_click_rate' => array( 'type' => array( 'number', 'null' ) ),
								'last_sent_at'   => array( 'type' => array( 'string', 'null' ) ),
							),
						),
						'window'    => array(
							'type'       => 'object',
							'properties' => array(
								'sent_after'  => array( 'type' => array( 'string', 'null' ) ),
								'sent_before' => array( 'type' => array( 'string', 'null' ) ),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_campaign_query' ),
				'permission_callback' => array( $this, 'can_read_stats' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		wp_register_ability(
			'prc-email-builder/campaign-report-get',
			array(
				'label'               => __( 'Get a newsletter campaign report', 'prc-email-builder' ),
				'description'         => __( 'Get the stored Mailchimp report for one newsletter campaign: opens, clicks, bounces, unsubscribes, abuse reports and the most clicked links. Select the campaign by post ID or Mailchimp campaign ID. Never calls Mailchimp.', 'prc-email-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'selector' ),
					'additionalProperties' => false,
					'properties'           => array(
						'selector'   => array(
							'type'        => 'object',
							'description' => 'Exactly one of post_id or mailchimp_campaign_id.',
							'oneOf'       => array(
								array(
									'type'                 => 'object',
									'required'             => array( 'post_id' ),
									'additionalProperties' => false,
									'properties'           => array(
										'post_id' => array(
											'type'        => 'integer',
											'minimum'     => 1,
											'description' => 'Campaign post ID.',
										),
									),
								),
								array(
									'type'                 => 'object',
									'required'             => array( 'mailchimp_campaign_id' ),
									'additionalProperties' => false,
									'properties'           => array(
										'mailchimp_campaign_id' => array(
											'type'        => 'string',
											'minLength'   => 1,
											'description' => 'Mailchimp campaign ID linked to the campaign post.',
										),
									),
								),
							),
						),
						'link_limit' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'maximum'     => Stats_Query::MAX_LINK_LIMIT,
							'default'     => 10,
							'description' => 'Most clicked links to return. 0 returns none.',
						),
					),
				),
				'output_schema'       => $this->campaign_report_schema(),
				'execute_callback'    => array( $this, 'execute_campaign_report_get' ),
				'permission_callback' => array( $this, 'can_read_stats' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		wp_register_ability(
			'prc-email-builder/newsletter-list-query',
			array(
				'label'               => __( 'Query newsletter lists', 'prc-email-builder' ),
				'description'         => __( 'List newsletter lists with their cached Mailchimp subscriber counts and sent-campaign averages (sent count, average open and click rate, last send). Counts can be up to 6 hours old; subscriber_count_synced_at says when each was read.', 'prc-email-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'default'              => array(),
					'additionalProperties' => false,
					'properties'           => array(
						'where' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'list' => $this->list_filter_schema(),
							),
						),
					),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'items' ),
					'properties' => array(
						'items' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'term_id'          => array( 'type' => 'integer' ),
									'name'             => array( 'type' => 'string' ),
									'slug'             => array( 'type' => 'string' ),
									'subscriber_count' => array(
										'type'        => array( 'integer', 'null' ),
										'description' => 'Cached Mailchimp subscriber count. Null before the first count sync.',
									),
									'subscriber_count_synced_at' => array( 'type' => array( 'string', 'null' ) ),
									'mailchimp_audience_name' => array( 'type' => array( 'string', 'null' ) ),
									'segment_name'     => array( 'type' => array( 'string', 'null' ) ),
									'archive_url'      => array( 'type' => array( 'string', 'null' ) ),
									'sent_count'       => array( 'type' => 'integer' ),
									'avg_open_rate'    => array( 'type' => array( 'number', 'null' ) ),
									'avg_click_rate'   => array( 'type' => array( 'number', 'null' ) ),
									'last_sent_at'     => array( 'type' => array( 'string', 'null' ) ),
								),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_newsletter_list_query' ),
				'permission_callback' => array( $this, 'can_read_stats' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		wp_register_ability(
			'prc-email-builder/transactional-email-query',
			array(
				'label'               => __( 'Query sent transactional emails', 'prc-email-builder' ),
				'description'         => __( 'List sent Mandrill transactional emails (bulk sends to a fixed recipient list, and per-recipient system emails) with emails sent, open rate, click rate, unsubscribes and bounces, plus averages across every match. Engagement is counted from Mandrill events recorded since engagement_since, so rates are over the recipients tracked in that window (coverage.tracked_emails_sent), not over emails_sent. Rates are null when no recipient was tracked, for example when the Mandrill webhook is not set up. System emails are ongoing and have no send time, so a date filter leaves them out. Reads stored reports only; never calls Mandrill.', 'prc-email-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => $this->transactional_query_input_schema(),
				'output_schema'       => array(
					'type'       => 'object',
					'required'   => array( 'items', 'aggregate', 'window' ),
					'properties' => array(
						'items'     => array(
							'type'  => 'array',
							'items' => $this->transactional_schema(),
						),
						'aggregate' => array(
							'type'        => 'object',
							'description' => 'Totals over every matching email, not only the returned items.',
							'properties'  => array(
								'sent_count'     => array( 'type' => 'integer' ),
								'avg_open_rate'  => array(
									'type'        => array( 'number', 'null' ),
									'description' => 'Average of tracked open rates (0–1). Null when no match has a stored rate.',
								),
								'avg_click_rate' => array( 'type' => array( 'number', 'null' ) ),
								'last_sent_at'   => array( 'type' => array( 'string', 'null' ) ),
							),
						),
						'window'    => array(
							'type'       => 'object',
							'properties' => array(
								'sent_after'  => array( 'type' => array( 'string', 'null' ) ),
								'sent_before' => array( 'type' => array( 'string', 'null' ) ),
							),
						),
					),
				),
				'execute_callback'    => array( $this, 'execute_transactional_email_query' ),
				'permission_callback' => array( $this, 'can_read_stats' ),
				'meta'                => $this->readonly_meta(),
			)
		);

		wp_register_ability(
			'prc-email-builder/transactional-email-report-get',
			array(
				'label'               => __( 'Get a transactional email report', 'prc-email-builder' ),
				'description'         => __( 'Get the report for one sent Mandrill transactional email: emails sent, opens, clicks, bounces, unsubscribes, abuse reports, what the engagement numbers cover and the most clicked links. Links lose their query string, and per-recipient system emails return no links. Select the email by post ID, which transactional-email-query returns. Never calls Mandrill.', 'prc-email-builder' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
					'properties'           => array(
						'post_id'    => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => 'Transactional email post ID.',
						),
						'link_limit' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'maximum'     => Stats_Query::MAX_LINK_LIMIT,
							'default'     => 10,
							'description' => 'Most clicked links to return. 0 returns none.',
						),
					),
				),
				'output_schema'       => $this->transactional_report_schema(),
				'execute_callback'    => array( $this, 'execute_transactional_email_report_get' ),
				'permission_callback' => array( $this, 'can_read_stats' ),
				'meta'                => $this->readonly_meta(),
			)
		);
	}

	/**
	 * Preflight: newsletter stats are visible to users who can edit posts.
	 */
	public function can_read_stats(): bool {
		return current_user_can( 'edit_posts' );
	}

	/**
	 * Execute campaign-query.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_campaign_query( $input = array() ): array|WP_Error {
		if ( ! $this->can_read_stats() ) {
			return $this->forbidden();
		}

		$input = is_array( $input ) ? $input : array();
		$where = is_array( $input['where'] ?? null ) ? $input['where'] : array();

		$list_term_id = null;
		if ( isset( $where['list'] ) && '' !== $where['list'] ) {
			$term = Stats_Query::resolve_list( $where['list'] );
			if ( null === $term ) {
				return new WP_Error(
					'prc_email_builder_invalid_list',
					'No newsletter list matches where.list. Call prc-email-builder/newsletter-list-query to see list slugs and IDs.',
					array( 'status' => 400 )
				);
			}
			$list_term_id = (int) $term->term_id;
		}

		$window = $this->date_window( $where );
		if ( is_wp_error( $window ) ) {
			return $window;
		}

		$post_type = get_post_type_object( Post_Type::CAMPAIGN_POST_TYPE );
		$others    = $post_type ? (string) $post_type->cap->edit_others_posts : 'edit_others_posts';

		$result = Stats_Query::campaigns(
			array(
				'list_term_id' => $list_term_id,
				'sent_after'   => $window['sent_after'],
				'sent_before'  => $window['sent_before'],
				'orderby'      => (string) ( $input['orderby'] ?? 'sent_at' ),
				'order'        => (string) ( $input['order'] ?? 'desc' ),
				'limit'        => (int) ( $input['limit'] ?? Stats_Query::DEFAULT_LIMIT ),
				'author_id'    => current_user_can( $others ) ? null : get_current_user_id(),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['window'] = $window;

		return $result;
	}

	/**
	 * Execute campaign-report-get.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_campaign_report_get( $input = array() ): array|WP_Error {
		if ( ! $this->can_read_stats() ) {
			return $this->forbidden();
		}

		$input    = is_array( $input ) ? $input : array();
		$selector = is_array( $input['selector'] ?? null ) ? $input['selector'] : array();

		if ( isset( $selector['post_id'] ) ) {
			$post_id = (int) $selector['post_id'];
		} elseif ( isset( $selector['mailchimp_campaign_id'] ) ) {
			$post_id = Stats_Query::find_campaign_id( (string) $selector['mailchimp_campaign_id'] );
		} else {
			return new WP_Error(
				'prc_email_builder_missing_selector',
				'Pass selector.post_id or selector.mailchimp_campaign_id.',
				array( 'status' => 400 )
			);
		}

		$post = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || ! Post_Type::is_campaign_post( $post ) || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'prc_email_builder_campaign_not_found',
				'No newsletter campaign you can view matches that selector. Use prc-email-builder/campaign-query to find campaign post IDs.',
				array( 'status' => 404 )
			);
		}

		return Stats_Query::campaign_report( $post_id, (int) ( $input['link_limit'] ?? 10 ) );
	}

	/**
	 * Execute newsletter-list-query.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_newsletter_list_query( $input = array() ): array|WP_Error {
		if ( ! $this->can_read_stats() ) {
			return $this->forbidden();
		}

		$input   = is_array( $input ) ? $input : array();
		$where   = is_array( $input['where'] ?? null ) ? $input['where'] : array();
		$term_id = null;
		if ( isset( $where['list'] ) && '' !== $where['list'] ) {
			$term = Stats_Query::resolve_list( $where['list'] );
			if ( null === $term ) {
				return array( 'items' => array() );
			}
			$term_id = (int) $term->term_id;
		}

		$items = Stats_Query::newsletter_lists( $term_id );

		return is_wp_error( $items ) ? $items : array( 'items' => $items );
	}

	/**
	 * Execute transactional-email-query.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_transactional_email_query( $input = array() ): array|WP_Error {
		if ( ! $this->can_read_stats() ) {
			return $this->forbidden();
		}

		$input = is_array( $input ) ? $input : array();
		$where = is_array( $input['where'] ?? null ) ? $input['where'] : array();

		$channel = isset( $where['channel'] ) ? (string) $where['channel'] : '';
		if ( '' !== $channel && ! isset( Stats_Query::TRANSACTIONAL_STATUSES[ $channel ] ) ) {
			return new WP_Error(
				'prc_email_builder_invalid_channel',
				'where.channel must be "mandrill" (bulk sends) or "system" (per-recipient system emails).',
				array( 'status' => 400 )
			);
		}

		$window = $this->date_window( $where );
		if ( is_wp_error( $window ) ) {
			return $window;
		}

		$post_type = get_post_type_object( Post_Type::TRANSACTIONAL_POST_TYPE );
		$others    = $post_type ? (string) $post_type->cap->edit_others_posts : 'edit_others_posts';

		$result = Stats_Query::transactional_emails(
			array(
				'channel'     => '' !== $channel ? $channel : null,
				'sent_after'  => $window['sent_after'],
				'sent_before' => $window['sent_before'],
				'orderby'     => (string) ( $input['orderby'] ?? 'sent_at' ),
				'order'       => (string) ( $input['order'] ?? 'desc' ),
				'limit'       => (int) ( $input['limit'] ?? Stats_Query::DEFAULT_LIMIT ),
				'author_id'   => current_user_can( $others ) ? null : get_current_user_id(),
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$result['window'] = $window;

		return $result;
	}

	/**
	 * Execute transactional-email-report-get.
	 *
	 * @param mixed $input Ability input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function execute_transactional_email_report_get( $input = array() ): array|WP_Error {
		if ( ! $this->can_read_stats() ) {
			return $this->forbidden();
		}

		$input   = is_array( $input ) ? $input : array();
		$post_id = (int) ( $input['post_id'] ?? 0 );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		if ( ! $post instanceof \WP_Post || ! Post_Type::is_transactional_post( $post ) || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'prc_email_builder_email_not_found',
				'No transactional email you can view matches that post ID. Use prc-email-builder/transactional-email-query to find transactional email post IDs.',
				array( 'status' => 404 )
			);
		}

		return Stats_Query::transactional_report( $post_id, (int) ( $input['link_limit'] ?? 10 ) );
	}

	/**
	 * Whether a value is a real YYYY-MM-DD date.
	 *
	 * @param string $value Candidate date.
	 */
	public static function is_date( string $value ): bool {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
			return false;
		}

		return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}

	/**
	 * Validated sent_after and sent_before dates from a where filter.
	 *
	 * @param array<string, mixed> $where Filters.
	 * @return array{sent_after: string|null, sent_before: string|null}|WP_Error
	 */
	private function date_window( array $where ): array|WP_Error {
		$window = array();
		foreach ( array( 'sent_after', 'sent_before' ) as $field ) {
			$value = isset( $where[ $field ] ) ? (string) $where[ $field ] : '';
			if ( '' !== $value && ! self::is_date( $value ) ) {
				return new WP_Error(
					'prc_email_builder_invalid_date',
					sprintf( 'where.%s must be a date in YYYY-MM-DD form.', $field ),
					array( 'status' => 400 )
				);
			}
			$window[ $field ] = '' !== $value ? $value : null;
		}

		return $window;
	}

	/**
	 * Input schema for transactional-email-query.
	 *
	 * @return array<string, mixed>
	 */
	private function transactional_query_input_schema(): array {
		$schema = $this->campaign_query_input_schema();

		$schema['properties']['where']['description'] = 'Filters. All supplied filters must match. Only emails Mandrill reports as sent are returned.';
		unset( $schema['properties']['where']['properties']['list'] );
		$schema['properties']['where']['properties']['channel'] = array(
			'type'        => 'string',
			'enum'        => array_keys( Stats_Query::TRANSACTIONAL_STATUSES ),
			'description' => '"mandrill" for bulk sends to a fixed recipient list, "system" for per-recipient system emails. Omit for both.',
		);
		$schema['properties']['orderby']['description']         = 'Sort key. Emails without a stored rate sort last when sorting by a rate.';

		return $schema;
	}

	/**
	 * One transactional email in transactional-email-query and transactional-email-report-get results.
	 *
	 * @return array<string, mixed>
	 */
	private function transactional_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'post_id'          => array( 'type' => 'integer' ),
				'title'            => array( 'type' => 'string' ),
				'subject'          => array( 'type' => 'string' ),
				'channel'          => array(
					'type'        => 'string',
					'enum'        => array_keys( Stats_Query::TRANSACTIONAL_STATUSES ),
					'description' => 'mandrill (bulk send) or system (per-recipient system email).',
				),
				'delivery_status'  => array(
					'type'        => 'string',
					'description' => 'Mandrill send status: sent or partial for bulk sends, active for system emails.',
				),
				'sent_at'          => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'ISO 8601 UTC send time. Null for system emails and before the first report sync.',
				),
				'emails_sent'      => array(
					'type'        => array( 'integer', 'null' ),
					'description' => 'Null until the first report sync.',
				),
				'open_rate'        => array(
					'type'        => array( 'number', 'null' ),
					'description' => 'Unique open rate, 0–1, over recipients tracked in the window (coverage.tracked_emails_sent). Null when no recipient was tracked.',
				),
				'click_rate'       => array(
					'type'        => array( 'number', 'null' ),
					'description' => 'Unique click rate, 0–1, over recipients tracked in the window (coverage.tracked_emails_sent). Null when no recipient was tracked.',
				),
				'unsubscribes'     => array( 'type' => array( 'integer', 'null' ) ),
				'bounces'          => array(
					'type'        => array( 'integer', 'null' ),
					'description' => 'Distinct recipients whose mail bounced or was rejected.',
				),
				'engagement'       => array(
					'type'        => 'string',
					'enum'        => array( 'forward_only', 'none' ),
					'description' => 'forward_only: opens and clicks are counted from engagement_since onward. none: no engagement was tracked.',
				),
				'engagement_since' => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'ISO 8601 UTC time when engagement tracking began.',
				),
				'sync_state'       => array(
					'type'        => 'string',
					'description' => 'ok, or empty before the first report sync.',
				),
				'last_synced'      => array( 'type' => array( 'string', 'null' ) ),
			),
		);
	}

	/**
	 * Output schema for transactional-email-report-get.
	 *
	 * @return array<string, mixed>
	 */
	private function transactional_report_schema(): array {
		$schema = $this->transactional_schema();

		$schema['properties']['stats_available']    = array(
			'type'        => 'boolean',
			'description' => 'Whether Mandrill reports the email as sent.',
		);
		$schema['properties']['summary']            = array(
			'type'        => array( 'object', 'null' ),
			'description' => 'emails_sent, plus opens_total, opens_unique, open_rate, clicks_total, clicks_unique, click_rate, bounces_hard, bounces_soft, unsubscribes and abuse_reports when engagement is tracked.',
		);
		$schema['properties']['coverage']           = array(
			'type'        => array( 'object', 'null' ),
			'description' => 'What the numbers cover: volume, engagement, audience, engagement_since and tracked_emails_sent (distinct recipients in the engagement window).',
		);
		$schema['properties']['top_links']          = array(
			'type'        => 'array',
			'description' => 'Most clicked pages. Query strings and fragments are removed.',
			'items'       => array(
				'type'       => 'object',
				'properties' => array(
					'url'    => array( 'type' => 'string' ),
					'clicks' => array( 'type' => 'integer' ),
				),
			),
		);
		$schema['properties']['top_links_withheld'] = array(
			'type'        => 'boolean',
			'description' => 'True for per-recipient system emails, whose links can carry personal tokens.',
		);

		return $schema;
	}

	/**
	 * Input schema for campaign-query.
	 *
	 * @return array<string, mixed>
	 */
	private function campaign_query_input_schema(): array {
		return array(
			'type'                 => 'object',
			'default'              => array(),
			'additionalProperties' => false,
			'properties'           => array(
				'where'   => array(
					'type'                 => 'object',
					'description'          => 'Filters. All supplied filters must match. Only campaigns Mailchimp reports as sent are returned.',
					'additionalProperties' => false,
					'properties'           => array(
						'list'        => $this->list_filter_schema(),
						'sent_after'  => array(
							'type'        => 'string',
							'format'      => 'date',
							'description' => 'Sent on or after this UTC date (YYYY-MM-DD).',
						),
						'sent_before' => array(
							'type'        => 'string',
							'format'      => 'date',
							'description' => 'Sent on or before this UTC date (YYYY-MM-DD).',
						),
					),
				),
				'orderby' => array(
					'type'        => 'string',
					'enum'        => Stats_Query::ORDERBY,
					'default'     => 'sent_at',
					'description' => 'Sort key. Campaigns without a stored rate sort last when sorting by a rate.',
				),
				'order'   => array(
					'type'    => 'string',
					'enum'    => array( 'desc', 'asc' ),
					'default' => 'desc',
				),
				'limit'   => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => Stats_Query::MAX_LIMIT,
					'default' => Stats_Query::DEFAULT_LIMIT,
				),
			),
		);
	}

	/**
	 * Newsletter list filter schema.
	 *
	 * @return array<string, mixed>
	 */
	private function list_filter_schema(): array {
		return array(
			'type'        => array( 'string', 'integer' ),
			'description' => 'Newsletter list slug or term ID. Omit for all lists.',
		);
	}

	/**
	 * One campaign in campaign-query and campaign-report-get results.
	 *
	 * @return array<string, mixed>
	 */
	private function campaign_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'post_id'      => array( 'type' => 'integer' ),
				'title'        => array( 'type' => 'string' ),
				'subject'      => array( 'type' => 'string' ),
				'list'         => array(
					'type'       => array( 'object', 'null' ),
					'properties' => array(
						'term_id' => array( 'type' => 'integer' ),
						'name'    => array( 'type' => 'string' ),
						'slug'    => array( 'type' => 'string' ),
					),
				),
				'channel'      => array(
					'type' => 'string',
					'enum' => array( 'mailchimp' ),
				),
				'sent_at'      => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'ISO 8601 UTC send time.',
				),
				'emails_sent'  => array(
					'type'        => array( 'integer', 'null' ),
					'description' => 'Null until the first report sync.',
				),
				'open_rate'    => array(
					'type'        => array( 'number', 'null' ),
					'description' => 'Unique open rate, 0–1. Null until the first report sync.',
				),
				'click_rate'   => array(
					'type'        => array( 'number', 'null' ),
					'description' => 'Unique click rate, 0–1. Null until the first report sync.',
				),
				'unsubscribes' => array( 'type' => array( 'integer', 'null' ) ),
				'url'          => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'Public archive URL, or null when the campaign is not public.',
				),
				'sync_state'   => array(
					'type'        => 'string',
					'description' => 'ok, unavailable (Mailchimp has no report), or empty before the first sync.',
				),
				'last_synced'  => array( 'type' => array( 'string', 'null' ) ),
			),
		);
	}

	/**
	 * Output schema for campaign-report-get.
	 *
	 * @return array<string, mixed>
	 */
	private function campaign_report_schema(): array {
		$schema = $this->campaign_schema();

		$schema['properties']['stats_available']  = array(
			'type'        => 'boolean',
			'description' => 'Whether Mailchimp reports the campaign as sent.',
		);
		$schema['properties']['mailchimp_status'] = array( 'type' => 'string' );
		$schema['properties']['summary']          = array(
			'type'        => array( 'object', 'null' ),
			'description' => 'Stored Mailchimp summary: emails_sent, opens_total, opens_unique, open_rate, clicks_total, clicks_unique, click_rate, bounces_hard, bounces_soft, unsubscribes, abuse_reports. Null before the first sync.',
		);
		$schema['properties']['top_links']        = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => array(
					'url'    => array( 'type' => 'string' ),
					'clicks' => array( 'type' => 'integer' ),
				),
			),
		);

		return $schema;
	}

	/**
	 * Read-only ability meta, public over MCP.
	 *
	 * @return array<string, mixed>
	 */
	private function readonly_meta(): array {
		return array(
			'annotations'  => array(
				'instructions' => 'Reads stored Mailchimp and Mandrill report data for newsletter campaigns and transactional emails. On VIP Secure MCP, call with blog_id 20.',
				'readonly'     => true,
				'destructive'  => false,
				'idempotent'   => true,
			),
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}

	/**
	 * Error for callers without edit_posts.
	 */
	private function forbidden(): WP_Error {
		return new WP_Error(
			'prc_email_builder_forbidden',
			'You need permission to edit posts on this site to read newsletter stats.',
			array( 'status' => 403 )
		);
	}
}
