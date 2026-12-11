<?php
/**
 * Production-only gate for real email delivery.
 *
 * Staging, preprod, test slots, and local dev-envs carry copies of the
 * production database and the Mailchimp / Mandrill keys. Every code path that
 * delivers to a real audience calls this guard so those environments never
 * email subscribers on their own. The non-production exceptions are Preview
 * test sends (not guarded) and Mailchimp campaigns that a person sends by hand.
 * Mailchimp auto-send never runs outside production.
 *
 * One flag relaxes the guard for system email only. See
 * {@see self::SYSTEM_EMAIL_FLAG}. Bulk Mandrill, automations, and Mailchimp
 * auto-send stay production-only whatever the flag says.
 *
 * @package PRC\Platform\Email_Builder
 */

declare(strict_types=1);

namespace PRC\Platform\Email_Builder;

use WP_Error;

use function PRC\Primitives\Feature_Flags\is_feature_enabled;
use function PRC\Primitives\Feature_Flags\register_feature_flag;

/**
 * Send Guard class.
 */
class Send_Guard {
	public const ERROR_CODE = 'email_send_blocked_non_production';

	/**
	 * Flag that lets non-production environments send system email.
	 */
	public const SYSTEM_EMAIL_FLAG = 'email-builder/allow-system-email-non-production';

	/**
	 * Environment type pinned by standalone tests; null reads WordPress.
	 *
	 * @var string|null
	 */
	private static ?string $environment_type_override = null;

	/**
	 * Whether this request runs on production. Fails closed.
	 *
	 * @return bool
	 */
	public static function is_production(): bool {
		if ( null !== self::$environment_type_override ) {
			return 'production' === self::$environment_type_override;
		}

		if ( ! function_exists( 'wp_get_environment_type' ) ) {
			return false;
		}

		return 'production' === wp_get_environment_type();
	}

	/**
	 * Error returned when a send is refused on non-production.
	 *
	 * @param string $detail Optional reason appended to the message.
	 * @return WP_Error
	 */
	public static function blocked_error( string $detail = '' ): WP_Error {
		$message = sprintf(
			'Email sends are disabled on the %s environment; only production sends email. Here, only Preview test sends and manually sent Mailchimp campaigns are delivered.',
			self::environment_name()
		);
		if ( '' !== $detail ) {
			$message .= ' ' . $detail;
		}

		return new WP_Error( self::ERROR_CODE, $message, array( 'status' => 403 ) );
	}

	/**
	 * Error for public form submissions, worded for the person who filled in the form.
	 *
	 * @return WP_Error
	 */
	public static function form_blocked_error(): WP_Error {
		return new WP_Error(
			self::ERROR_CODE,
			sprintf(
				'This is the %s site, and sending email is turned off here. No email was sent. Emails are only sent from the production site.',
				self::environment_name()
			),
			array( 'status' => 403 )
		);
	}

	/**
	 * Human-readable name of the current environment, e.g. "staging" or "test1".
	 *
	 * Prefers the VIP environment name, which tells preprod and test slots apart
	 * where the WordPress environment type does not.
	 *
	 * @return string
	 */
	public static function environment_name(): string {
		if ( null !== self::$environment_type_override ) {
			return self::$environment_type_override;
		}

		if ( defined( 'VIP_GO_APP_ENVIRONMENT' ) && '' !== (string) constant( 'VIP_GO_APP_ENVIRONMENT' ) ) {
			return (string) constant( 'VIP_GO_APP_ENVIRONMENT' );
		}

		if ( function_exists( 'wp_get_environment_type' ) ) {
			return (string) wp_get_environment_type();
		}

		return 'non-production';
	}

	/**
	 * Refuse the send on non-production.
	 *
	 * @return true|WP_Error
	 */
	public static function assert_can_send(): true|WP_Error {
		return self::is_production() ? true : self::blocked_error();
	}

	/**
	 * Register the system email flag. It defaults off.
	 *
	 * @hook init 5
	 */
	public static function register_feature_flags(): void {
		if ( ! function_exists( '\PRC\Primitives\Feature_Flags\register_feature_flag' ) ) {
			return;
		}

		register_feature_flag(
			self::SYSTEM_EMAIL_FLAG,
			array(
				'label'       => __( 'Allow system email on non-production', 'prc-email-builder' ),
				'description' => __( 'Lets staging, test slots, and local dev-envs send Send System Email forms and other single system emails through Mandrill. Production ignores this flag. Bulk Mandrill sends, automations, and Mailchimp auto-send stay blocked. A live Mandrill key sends real mail, so use a test-tagged key.', 'prc-email-builder' ),
			)
		);
	}

	/**
	 * Whether the system email flag is on for this request.
	 *
	 * Always false on production, where the guard already allows sends. Fails
	 * closed when the feature flag API is missing.
	 *
	 * @return bool
	 */
	public static function system_email_flag_is_on(): bool {
		if ( self::is_production() ) {
			return false;
		}

		if ( ! function_exists( '\PRC\Primitives\Feature_Flags\is_feature_enabled' ) ) {
			return false;
		}

		return is_feature_enabled( self::SYSTEM_EMAIL_FLAG );
	}

	/**
	 * Whether a system email may go to Mandrill on this environment.
	 *
	 * @return bool
	 */
	public static function can_send_system_email(): bool {
		return self::is_production() || self::system_email_flag_is_on();
	}

	/**
	 * Refuse a system email send unless production or the system email flag allows it.
	 *
	 * @return true|WP_Error
	 */
	public static function assert_can_send_system_email(): true|WP_Error {
		return self::can_send_system_email() ? true : self::blocked_error();
	}

	/**
	 * Refuse an automatic Mailchimp send (publish or scheduled publish) on non-production.
	 *
	 * @return true|WP_Error
	 */
	public static function assert_can_auto_send(): true|WP_Error {
		return self::is_production()
			? true
			: self::blocked_error( 'Auto-send is only available on production.' );
	}

	/**
	 * Pin the environment type in standalone tests. Pass null to restore.
	 *
	 * @param string|null $environment_type Environment type, or null.
	 */
	public static function set_environment_type_for_tests( ?string $environment_type ): void {
		self::$environment_type_override = $environment_type;
	}
}
