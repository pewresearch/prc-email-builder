<?php
/**
 * Read-only email stats for the stats abilities.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder\Reports;

use PRC\Platform\Email_Builder\Audience_Analytics;
use PRC\Platform\Email_Builder\Campaign_Linkage;
use PRC\Platform\Email_Builder\Email_Subject;
use PRC\Platform\Email_Builder\Newsletter_List_Catalog;
use PRC\Platform\Email_Builder\Post_Type;
use WP_Error;

/**
 * Sent Mailchimp campaign stats, sent Mandrill transactional email stats and
 * newsletter list totals.
 *
 * Reads stored report meta, the Mandrill event ledger, term meta and transients
 * only. It never calls Mailchimp or Mandrill and never schedules a sync, so
 * every read is side-effect free.
 */
final class Stats_Query {
	public const DEFAULT_LIMIT  = 10;
	public const MAX_LIMIT      = 50;
	public const ORDERBY        = array( 'sent_at', 'open_rate', 'click_rate' );
	public const MAX_LINK_LIMIT = 50;

	public const META_MANDRILL_STATUS = 'prc_email_mandrill_send_status';

	/** Mandrill send statuses that count as sent, by channel. */
	public const TRANSACTIONAL_STATUSES = array(
		'mandrill' => array( 'sent', 'partial' ),
		'system'   => array( 'active' ),
	);

	/**
	 * Sent campaigns that match the filters, plus an aggregate over every match.
	 *
	 * @param array{list_term_id?: int|null, sent_after?: string|null, sent_before?: string|null, orderby?: string, order?: string, limit?: int, author_id?: int|null} $args Normalized filters.
	 * @return array{items: array<int, array<string, mixed>>, aggregate: array<string, mixed>}|WP_Error
	 */
	public static function campaigns( array $args ): array|WP_Error {
		$read = self::read_rows( self::campaign_rows_sql( $args ), $args );
		if ( is_wp_error( $read ) ) {
			return $read;
		}

		$items = array();
		foreach ( $read['rows'] as $row ) {
			$items[] = self::campaign_item( (int) $row['post_id'], $row );
		}

		return self::result( $items, $read['aggregate'] );
	}

	/**
	 * Sent Mandrill transactional emails that match the filters, plus an aggregate over every match.
	 *
	 * @param array{channel?: string|null, sent_after?: string|null, sent_before?: string|null, orderby?: string, order?: string, limit?: int, author_id?: int|null} $args Normalized filters.
	 * @return array{items: array<int, array<string, mixed>>, aggregate: array<string, mixed>}|WP_Error
	 */
	public static function transactional_emails( array $args ): array|WP_Error {
		$read = self::read_rows( self::transactional_rows_sql( $args ), $args );
		if ( is_wp_error( $read ) ) {
			return $read;
		}

		$items = array();
		foreach ( $read['rows'] as $row ) {
			$items[] = self::transactional_item( (int) $row['post_id'], $row );
		}

		return self::result( $items, $read['aggregate'] );
	}

	/**
	 * One page of rows and the aggregate over every row of a prepared email subquery.
	 *
	 * @param string               $emails Prepared subquery from campaign_rows_sql() or transactional_rows_sql().
	 * @param array<string, mixed> $args   Normalized filters.
	 * @return array{rows: array<int, array<string, mixed>>, aggregate: array<string, mixed>}|WP_Error
	 */
	private static function read_rows( string $emails, array $args ): array|WP_Error {
		global $wpdb;

		$orderby = in_array( $args['orderby'] ?? '', self::ORDERBY, true ) ? $args['orderby'] : 'sent_at';
		$order   = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';
		$limit   = max( 1, min( self::MAX_LIMIT, (int) ( $args['limit'] ?? self::DEFAULT_LIMIT ) ) );

		$order_sql = match ( $orderby ) {
			'open_rate'  => "c.open_rate IS NULL ASC, CAST(c.open_rate AS DECIMAL(10,6)) {$order}, c.sent_at DESC",
			'click_rate' => "c.click_rate IS NULL ASC, CAST(c.click_rate AS DECIMAL(10,6)) {$order}, c.sent_at DESC",
			default      => "c.sent_at IS NULL ASC, c.sent_at {$order}, c.post_id {$order}",
		};

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The email subquery is prepared by its builder; ORDER BY uses allowlisted values.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT c.* FROM ({$emails}) c ORDER BY {$order_sql} LIMIT %d", $limit ),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return self::data_unavailable();
		}

		$aggregate = $wpdb->get_row(
			"SELECT COUNT(*) AS sent_count,
				AVG(CAST(c.open_rate AS DECIMAL(10,6))) AS avg_open_rate,
				AVG(CAST(c.click_rate AS DECIMAL(10,6))) AS avg_click_rate,
				MAX(c.sent_at) AS last_sent_at
			FROM ({$emails}) c",
			ARRAY_A
		);
		// phpcs:enable
		if ( '' !== $wpdb->last_error ) {
			return self::data_unavailable();
		}

		return array(
			'rows'      => is_array( $rows ) ? $rows : array(),
			'aggregate' => is_array( $aggregate ) ? $aggregate : array(),
		);
	}

	/**
	 * Items plus the normalized aggregate.
	 *
	 * @param array<int, array<string, mixed>> $items     Built items.
	 * @param array<string, mixed>             $aggregate Raw aggregate row.
	 * @return array{items: array<int, array<string, mixed>>, aggregate: array<string, mixed>}
	 */
	private static function result( array $items, array $aggregate ): array {
		return array(
			'items'     => $items,
			'aggregate' => array(
				'sent_count'     => (int) ( $aggregate['sent_count'] ?? 0 ),
				'avg_open_rate'  => self::rate( $aggregate['avg_open_rate'] ?? null, 4 ),
				'avg_click_rate' => self::rate( $aggregate['avg_click_rate'] ?? null, 4 ),
				'last_sent_at'   => self::iso_time( $aggregate['last_sent_at'] ?? null ),
			),
		);
	}

	/**
	 * Full stored report for one sent or unsent campaign.
	 *
	 * @param int $post_id    Campaign post ID.
	 * @param int $link_limit Top links to return.
	 * @return array<string, mixed>
	 */
	public static function campaign_report( int $post_id, int $link_limit = 10 ): array {
		$envelope = Email_Reports::envelope( $post_id );
		$report   = is_array( $envelope['report'] ?? null ) ? $envelope['report'] : array();
		$links    = is_array( $report['clicks_by_url'] ?? null ) ? $report['clicks_by_url'] : array();
		usort( $links, fn( $a, $b ) => (int) ( $b['clicks'] ?? 0 ) <=> (int) ( $a['clicks'] ?? 0 ) );

		$top_links = array();
		foreach ( array_slice( $links, 0, max( 0, min( self::MAX_LINK_LIMIT, $link_limit ) ) ) as $link ) {
			$top_links[] = array(
				'url'    => (string) ( $link['url'] ?? '' ),
				'clicks' => (int) ( $link['clicks'] ?? 0 ),
			);
		}

		return array_merge(
			self::campaign_item(
				$post_id,
				array(
					'open_rate'  => $envelope['open_rate'] ?? null,
					'click_rate' => $envelope['click_rate'] ?? null,
					'sent_at'    => self::report_sent_at( $post_id, $report, (bool) ( $envelope['stats_available'] ?? false ) ),
				),
				$report
			),
			array(
				'stats_available'  => (bool) ( $envelope['stats_available'] ?? false ),
				'mailchimp_status' => (string) ( $envelope['mailchimp_status'] ?? '' ),
				'summary'          => is_array( $report['summary'] ?? null ) ? $report['summary'] : null,
				'top_links'        => $top_links,
			)
		);
	}

	/**
	 * Report for one Mandrill transactional email, read from the stored report and the event ledger.
	 *
	 * Per-recipient system emails can carry personal links, so their top links are
	 * withheld. Links of bulk sends lose their query string and fragment.
	 *
	 * @param int $post_id    Transactional email post ID.
	 * @param int $link_limit Top links to return.
	 * @return array<string, mixed>
	 */
	public static function transactional_report( int $post_id, int $link_limit = 10 ): array {
		$envelope = Email_Reports::envelope( $post_id );
		$report   = is_array( $envelope['report'] ?? null ) ? $envelope['report'] : array();
		$channel  = (string) ( $envelope['channel'] ?? '' );
		$withheld = 'system' === $channel;

		return array_merge(
			self::transactional_item(
				$post_id,
				array(
					'open_rate'  => $envelope['open_rate'] ?? null,
					'click_rate' => $envelope['click_rate'] ?? null,
					'sent_at'    => $report['send_time'] ?? null,
				),
				$report
			),
			array(
				'stats_available'    => (bool) ( $envelope['stats_available'] ?? false ),
				'summary'            => is_array( $report['summary'] ?? null ) ? $report['summary'] : null,
				'coverage'           => is_array( $envelope['coverage'] ?? null ) ? $envelope['coverage'] : null,
				'top_links'          => $withheld ? array() : self::top_public_links( $report, $link_limit ),
				'top_links_withheld' => $withheld,
			)
		);
	}

	/**
	 * Most clicked links with query strings and fragments removed, so clicks on one page add up.
	 *
	 * @param array<string, mixed> $report     Normalized report.
	 * @param int                  $link_limit Links to return.
	 * @return array<int, array{url: string, clicks: int}>
	 */
	private static function top_public_links( array $report, int $link_limit ): array {
		$clicks = array();
		foreach ( is_array( $report['clicks_by_url'] ?? null ) ? $report['clicks_by_url'] : array() as $link ) {
			$parts = wp_parse_url( (string) ( $link['url'] ?? '' ) );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				continue;
			}

			$url            = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '' );
			$clicks[ $url ] = ( $clicks[ $url ] ?? 0 ) + (int) ( $link['clicks'] ?? 0 );
		}
		arsort( $clicks );

		$links = array();
		foreach ( array_slice( $clicks, 0, max( 0, min( self::MAX_LINK_LIMIT, $link_limit ) ), true ) as $url => $count ) {
			$links[] = array(
				'url'    => (string) $url,
				'clicks' => $count,
			);
		}

		return $links;
	}

	/**
	 * Campaign post ID linked to a Mailchimp campaign ID, or 0.
	 *
	 * @param string $campaign_id Mailchimp campaign ID.
	 */
	public static function find_campaign_id( string $campaign_id ): int {
		if ( '' === $campaign_id ) {
			return 0;
		}

		$ids = get_posts(
			array(
				'post_type'        => Post_Type::CAMPAIGN_POST_TYPE,
				'post_status'      => 'any',
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'meta_key'         => Campaign_Linkage::META_CAMPAIGN_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One indexed lookup by campaign ID.
				'meta_value'       => $campaign_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- One indexed lookup by campaign ID.
			)
		);

		return isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * Newsletter list term for a slug or term ID, or null.
	 *
	 * @param string|int $list_ref Slug or term ID.
	 */
	public static function resolve_list( string|int $list_ref ): ?\WP_Term {
		$field = is_int( $list_ref ) || ctype_digit( (string) $list_ref ) ? 'id' : 'slug';
		$term  = get_term_by( $field, $list_ref, Post_Type::TAXONOMY );

		return $term instanceof \WP_Term ? $term : null;
	}

	/**
	 * Newsletter lists with cached subscriber counts and sent-campaign rollups.
	 *
	 * @param int|null $term_id Only this list when set.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function newsletter_lists( ?int $term_id = null ): array|WP_Error {
		global $wpdb;

		$analytics = Audience_Analytics::for_newsletter_lists();
		if ( '' !== $wpdb->last_error ) {
			return self::data_unavailable();
		}

		$items = array();
		foreach ( Newsletter_List_Catalog::all( $analytics, false ) as $row ) {
			if ( null !== $term_id && (int) $row['termId'] !== $term_id ) {
				continue;
			}

			$term      = get_term( (int) $row['termId'], Post_Type::TAXONOMY );
			$analytics = is_array( $row['analytics'] ?? null ) ? $row['analytics'] : array();
			$items[]   = array(
				'term_id'                    => (int) $row['termId'],
				'name'                       => (string) $row['title'],
				'slug'                       => $term instanceof \WP_Term ? $term->slug : '',
				'subscriber_count'           => $row['count'],
				'subscriber_count_synced_at' => $row['countSyncedAt'],
				'mailchimp_audience_name'    => $row['mailchimpAudienceName'],
				'segment_name'               => $row['segmentName'],
				'archive_url'                => $row['viewUrl'],
				'sent_count'                 => (int) ( $analytics['sentCount'] ?? 0 ),
				'avg_open_rate'              => $analytics['avgOpenRate'] ?? null,
				'avg_click_rate'             => $analytics['avgClickRate'] ?? null,
				'last_sent_at'               => $analytics['lastSentAt'] ?? null,
			);
		}

		return $items;
	}

	/**
	 * One row per matching sent campaign (post_id, open_rate, click_rate, sent_at), prepared.
	 *
	 * @param array<string, mixed> $args Normalized filters.
	 */
	private static function campaign_rows_sql( array $args ): string {
		return self::email_rows_sql(
			$args,
			Post_Type::CAMPAIGN_POST_TYPE,
			Campaign_Linkage::META_CAMPAIGN_STATUS,
			array( 'sent' ),
			self::sent_at_sql()
		);
	}

	/**
	 * One row per matching sent Mandrill transactional email, prepared.
	 *
	 * Channel follows the delivery mode, as in Channel::for_post(). A system email has no send time,
	 * so it matches only when no date filter is set.
	 *
	 * @param array<string, mixed> $args Normalized filters.
	 */
	private static function transactional_rows_sql( array $args ): string {
		global $wpdb;

		$channel = (string) ( $args['channel'] ?? '' );
		$bulk    = $wpdb->prepare(
			"(COALESCE(delivery_mode.meta_value, '') = 'mandrill' AND status.meta_value IN (%s, %s))",
			self::TRANSACTIONAL_STATUSES['mandrill'][0],
			self::TRANSACTIONAL_STATUSES['mandrill'][1]
		);
		$system  = $wpdb->prepare(
			"(COALESCE(delivery_mode.meta_value, '') <> 'mandrill' AND status.meta_value = %s)",
			self::TRANSACTIONAL_STATUSES['system'][0]
		);

		$sent_at = "CASE WHEN COALESCE(delivery_mode.meta_value, '') = 'mandrill' THEN REPLACE(LEFT(COALESCE(NULLIF(send_time.meta_value, ''), NULLIF(CASE WHEN LOCATE('\"sent_at\":\"', send_summary.meta_value) > 0 THEN SUBSTRING_INDEX(SUBSTRING_INDEX(send_summary.meta_value, '\"sent_at\":\"', -1), '\"', 1) END, '')), 19), 'T', ' ') END";

		return self::email_rows_sql(
			$args,
			Post_Type::TRANSACTIONAL_POST_TYPE,
			self::META_MANDRILL_STATUS,
			array_merge( ...array_values( self::TRANSACTIONAL_STATUSES ) ),
			$sent_at,
			array(
				$wpdb->prepare( "LEFT JOIN {$wpdb->postmeta} delivery_mode ON delivery_mode.post_id = p.ID AND delivery_mode.meta_key = %s", 'prc_email_delivery_mode' ),
				$wpdb->prepare( "LEFT JOIN {$wpdb->postmeta} send_summary ON send_summary.post_id = p.ID AND send_summary.meta_key = %s", 'prc_email_mandrill_send_summary' ),
			),
			array(
				match ( $channel ) {
					'mandrill' => $bulk,
					'system'   => $system,
					default    => "({$bulk} OR {$system})",
				},
			)
		);
	}

	/**
	 * Shared subquery: one row per sent email post, grouped so duplicate meta rows cannot repeat it.
	 *
	 * @param array<string, mixed> $args       Normalized filters.
	 * @param string               $post_type  Email post type.
	 * @param string               $status_key Send status meta key.
	 * @param array<int, string>   $statuses   Status values that count as sent.
	 * @param string               $sent_at    SQL expression for the sortable send time.
	 * @param array<int, string>   $extra_joins  Prepared joins to add.
	 * @param array<int, string>   $extra_where  Prepared conditions to add.
	 */
	private static function email_rows_sql( array $args, string $post_type, string $status_key, array $statuses, string $sent_at, array $extra_joins = array(), array $extra_where = array() ): string {
		global $wpdb;

		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$joins        = array(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s per status, built from a fixed set.
				"INNER JOIN {$wpdb->postmeta} status ON status.post_id = p.ID AND status.meta_key = %s AND status.meta_value IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list built from a fixed set.
				$status_key,
				...$statuses
			),
			$wpdb->prepare( "LEFT JOIN {$wpdb->postmeta} open_rate ON open_rate.post_id = p.ID AND open_rate.meta_key = %s", Report_Store::META_OPEN_RATE ),
			$wpdb->prepare( "LEFT JOIN {$wpdb->postmeta} click_rate ON click_rate.post_id = p.ID AND click_rate.meta_key = %s", Report_Store::META_CLICK_RATE ),
			$wpdb->prepare( "LEFT JOIN {$wpdb->postmeta} send_time ON send_time.post_id = p.ID AND send_time.meta_key = %s", Report_Store::META_SEND_TIME ),
		);
		$joins        = array_merge( $joins, $extra_joins );
		$where        = array_merge(
			array(
				$wpdb->prepare( 'p.post_type = %s', $post_type ),
				"p.post_status NOT IN ('trash', 'auto-draft')",
			),
			$extra_where
		);

		if ( ! empty( $args['list_term_id'] ) ) {
			$joins[] = $wpdb->prepare(
				"INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = %s AND tt.term_id = %d",
				Post_Type::TAXONOMY,
				(int) $args['list_term_id']
			);
		}
		if ( ! empty( $args['author_id'] ) ) {
			$where[] = $wpdb->prepare( 'p.post_author = %d', (int) $args['author_id'] );
		}
		if ( ! empty( $args['sent_after'] ) ) {
			$where[] = $wpdb->prepare( "LEFT({$sent_at}, 10) >= %s", (string) $args['sent_after'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed expression.
		}
		if ( ! empty( $args['sent_before'] ) ) {
			$where[] = $wpdb->prepare( "LEFT({$sent_at}, 10) <= %s", (string) $args['sent_before'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed expression.
		}

		return "SELECT p.ID AS post_id,
				MAX(NULLIF(open_rate.meta_value, '')) AS open_rate,
				MAX(NULLIF(click_rate.meta_value, '')) AS click_rate,
				MAX({$sent_at}) AS sent_at
			FROM {$wpdb->posts} p\n" . implode( "\n", $joins ) . "\nWHERE " . implode( ' AND ', $where ) . "\nGROUP BY p.ID";
	}

	/**
	 * Error for a failed stats read, so callers never mistake it for no data.
	 */
	private static function data_unavailable(): WP_Error {
		return new WP_Error(
			'prc_email_builder_stats_data_unavailable',
			'Newsletter stats could not be read right now. Try again shortly.',
			array( 'status' => 500 )
		);
	}

	/**
	 * Send time from the stored report, else the post's GMT date, as sortable text.
	 */
	private static function sent_at_sql(): string {
		return "REPLACE(LEFT(COALESCE(NULLIF(send_time.meta_value, ''), p.post_date_gmt), 19), 'T', ' ')";
	}

	/**
	 * One campaign row.
	 *
	 * @param int                       $post_id Campaign post ID.
	 * @param array<string, mixed>      $row     Rates and send time.
	 * @param array<string, mixed>|null $report  Stored report, read when null.
	 * @return array<string, mixed>
	 */
	private static function campaign_item( int $post_id, array $row, ?array $report = null ): array {
		$report  = $report ?? Report_Store::get_report( $post_id ) ?? array();
		$summary = is_array( $report['summary'] ?? null ) ? $report['summary'] : array();
		$terms   = wp_get_object_terms( $post_id, Post_Type::TAXONOMY );
		$term    = is_array( $terms ) && isset( $terms[0] ) && $terms[0] instanceof \WP_Term ? $terms[0] : null;
		$post    = get_post( $post_id );
		$url     = $post instanceof \WP_Post && is_post_publicly_viewable( $post ) ? get_permalink( $post ) : false;

		return array(
			'post_id'      => $post_id,
			'title'        => $post instanceof \WP_Post ? html_entity_decode( get_the_title( $post ), ENT_QUOTES ) : '',
			'subject'      => Email_Subject::display( $post_id ),
			'list'         => $term ? array(
				'term_id' => (int) $term->term_id,
				'name'    => html_entity_decode( (string) $term->name, ENT_QUOTES ),
				'slug'    => (string) $term->slug,
			) : null,
			'channel'      => Channel::Mailchimp->value,
			'sent_at'      => self::iso_time( $row['sent_at'] ?? null ),
			'emails_sent'  => isset( $summary['emails_sent'] ) ? (int) $summary['emails_sent'] : null,
			'open_rate'    => self::rate( $row['open_rate'] ?? null ),
			'click_rate'   => self::rate( $row['click_rate'] ?? null ),
			'unsubscribes' => isset( $summary['unsubscribes'] ) ? (int) $summary['unsubscribes'] : null,
			'url'          => is_string( $url ) ? $url : null,
			'sync_state'   => Report_Store::get_sync_state( $post_id ),
			'last_synced'  => self::iso_time( Report_Store::get_last_synced( $post_id ) ),
		);
	}

	/**
	 * One transactional email row.
	 *
	 * @param int                       $post_id Email post ID.
	 * @param array<string, mixed>      $row     Rates and send time.
	 * @param array<string, mixed>|null $report  Stored report, read when null.
	 * @return array<string, mixed>
	 */
	private static function transactional_item( int $post_id, array $row, ?array $report = null ): array {
		$report   = $report ?? Report_Store::get_report( $post_id ) ?? array();
		$summary  = is_array( $report['summary'] ?? null ) ? $report['summary'] : array();
		$coverage = is_array( $report['coverage'] ?? null ) ? $report['coverage'] : array();
		$post     = get_post( $post_id );

		return array(
			'post_id'          => $post_id,
			'title'            => $post instanceof \WP_Post ? html_entity_decode( get_the_title( $post ), ENT_QUOTES ) : '',
			'subject'          => Email_Subject::display( $post_id ),
			'channel'          => Channel::for_post( $post )->value,
			'delivery_status'  => Channel::delivery_status( $post ),
			'sent_at'          => self::iso_time( $row['sent_at'] ?? null ),
			'emails_sent'      => isset( $summary['emails_sent'] ) ? (int) $summary['emails_sent'] : null,
			'open_rate'        => self::rate( $row['open_rate'] ?? null ),
			'click_rate'       => self::rate( $row['click_rate'] ?? null ),
			'unsubscribes'     => isset( $summary['unsubscribes'] ) ? (int) $summary['unsubscribes'] : null,
			'bounces'          => isset( $summary['bounces_hard'] ) ? (int) $summary['bounces_hard'] : null,
			'engagement'       => (string) ( $coverage['engagement'] ?? 'none' ),
			'engagement_since' => self::iso_time( $coverage['engagement_since'] ?? null ),
			'sync_state'       => Report_Store::get_sync_state( $post_id ),
			'last_synced'      => self::iso_time( Report_Store::get_last_synced( $post_id ) ),
		);
	}

	/**
	 * Stored send time, else the post's GMT date once the campaign has sent.
	 *
	 * @param int                  $post_id Campaign post ID.
	 * @param array<string, mixed> $report  Stored report.
	 * @param bool                 $sent    Whether Mailchimp reports the campaign as sent.
	 */
	private static function report_sent_at( int $post_id, array $report, bool $sent ): ?string {
		$send_time = (string) ( $report['send_time'] ?? '' );
		if ( '' !== $send_time ) {
			return $send_time;
		}

		$post = get_post( $post_id );

		return $sent && $post instanceof \WP_Post ? $post->post_date_gmt : null;
	}

	/**
	 * Rate between 0 and 1, or null when not tracked.
	 *
	 * @param mixed    $value     Stored or averaged rate.
	 * @param int|null $precision Round to this many places.
	 */
	private static function rate( mixed $value, ?int $precision = null ): ?float {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}

		$rate = max( 0.0, min( 1.0, (float) $value ) );

		return null === $precision ? $rate : round( $rate, $precision );
	}

	/**
	 * ISO 8601 UTC for a stored time (ISO, or MySQL GMT), or null.
	 *
	 * @param mixed $value Stored time.
	 */
	private static function iso_time( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === $value || str_starts_with( $value, '0000-00-00' ) ) {
			return null;
		}

		$timestamp = strtotime( preg_match( '/[zZ]|[+-]\d{2}:?\d{2}$/', $value ) ? $value : $value . ' UTC' );

		return false === $timestamp ? null : gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}
}
