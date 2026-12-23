<?php
/**
 * The email sent when a backup ends, according to the setting (never, on failure, always).
 *
 * The message is plain text and contains no secret and no download link: it tells what happened and where
 * to look.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Notifier {

	/**
	 * Sends the email if the settings ask for it.
	 *
	 * @param array<string,mixed> $state State of the finished backup.
	 * @return void
	 */
	public static function finished( array $state ) {
		$mode   = (string) $state['config']['notify'];
		$failed = 'done' !== $state['status'];

		if ( 'never' === $mode || ( 'failure' === $mode && ! $failed ) ) {
			return;
		}

		$to = (string) $state['config']['notify_email'];
		$to = '' !== $to && is_email( $to ) ? $to : (string) get_site_option( 'admin_email' );

		if ( '' === $to ) {
			return;
		}

		$site = VEFBR_Context::site_label();

		if ( 'done' === $state['status'] ) {
			/* translators: %s: site address */
			$subject = sprintf( __( 'Backup of %s completed', 'vefbackuprestore' ), $site );
		} elseif ( 'cancelled' === $state['status'] ) {
			/* translators: %s: site address */
			$subject = sprintf( __( 'Backup of %s cancelled', 'vefbackuprestore' ), $site );
		} else {
			/* translators: %s: site address */
			$subject = sprintf( __( 'Backup of %s FAILED', 'vefbackuprestore' ), $site );
		}

		$lines   = array();
		$lines[] = $subject . '.';
		$lines[] = '';
		/* translators: %s: backup identifier */
		$lines[] = sprintf( __( 'Backup: %s', 'vefbackuprestore' ), $state['id'] );
		/* translators: %s: kind of backup (full, database, files) */
		$lines[] = sprintf( __( 'Kind: %s', 'vefbackuprestore' ), self::scope_label( (string) $state['scope'] ) );
		/* translators: %s: level of the backup (frequent or long-term) */
		$lines[] = sprintf( __( 'Level: %s', 'vefbackuprestore' ), self::tier_label( VEFBR_Retention::tier_of( $state ) ) );
		/* translators: %s: size */
		$lines[] = sprintf( __( 'Size: %s', 'vefbackuprestore' ), size_format( self::total_size( $state ), 1 ) );
		/* translators: %s: number of warnings */
		$lines[] = sprintf( __( 'Warnings: %s', 'vefbackuprestore' ), number_format_i18n( (int) $state['warnings'] ) );

		foreach ( $state['config']['destinations'] as $id ) {
			$destination = VEFBR_Destinations::get( $id );

			if ( ! $destination ) {
				continue;
			}

			$status  = isset( $state['upload'][ $id ]['status'] ) ? $state['upload'][ $id ]['status'] : 'pending';
			$lines[] = $destination->label() . ': ' . ( 'done' === $status ? __( 'sent and verified', 'vefbackuprestore' ) : __( 'NOT sent', 'vefbackuprestore' ) );
		}

		if ( '' !== (string) $state['error'] ) {
			$lines[] = '';
			/* translators: %s: error message */
			$lines[] = sprintf( __( 'Reason: %s', 'vefbackuprestore' ), $state['error'] );
		}

		$lines[] = '';
		$lines[] = __( 'Details and the journal are on the Backups screen of the plugin.', 'vefbackuprestore' );

		wp_mail( $to, $subject, implode( "\n", $lines ) );
	}

	/**
	 * Tells the webmaster that a scheduled backup could not even start (so the silence is not mistaken for success).
	 *
	 * @param string $scope   "full", "db" or "files".
	 * @param string $message Reason.
	 * @return void
	 */
	public static function start_failed( $scope, $message ) {
		$settings = VEFBR_Settings::all();

		if ( 'never' === $settings['notify'] ) {
			return;
		}

		$to = '' !== $settings['notify_email'] && is_email( $settings['notify_email'] ) ? $settings['notify_email'] : (string) get_site_option( 'admin_email' );

		if ( '' === $to ) {
			return;
		}

		/* translators: %s: site address */
		$subject = sprintf( __( 'Scheduled backup of %s could NOT start', 'vefbackuprestore' ), VEFBR_Context::site_label() );
		$body    = array(
			$subject . '.',
			'',
			/* translators: %s: kind of backup */
			sprintf( __( 'Kind: %s', 'vefbackuprestore' ), self::scope_label( $scope ) ),
			/* translators: %s: error message */
			sprintf( __( 'Reason: %s', 'vefbackuprestore' ), $message ),
		);

		wp_mail( $to, $subject, implode( "\n", $body ) );
	}

	/**
	 * Readable name of a level of backup.
	 *
	 * @param string $tier "frequent" or "long".
	 * @return string
	 */
	public static function tier_label( $tier ) {
		return 'long' === $tier ? __( 'Long-term', 'vefbackuprestore' ) : __( 'Frequent', 'vefbackuprestore' );
	}

	/**
	 * Readable name of a kind of backup.
	 *
	 * @param string $scope "full", "db" or "files".
	 * @return string
	 */
	public static function scope_label( $scope ) {
		switch ( $scope ) {
			case 'db':
				return __( 'Database', 'vefbackuprestore' );
			case 'files':
				return __( 'Files', 'vefbackuprestore' );
			default:
				return __( 'Database and files', 'vefbackuprestore' );
		}
	}

	/**
	 * Total size of the pieces of a backup.
	 *
	 * @param array<string,mixed> $state State.
	 * @return int
	 */
	public static function total_size( array $state ) {
		$total = 0;

		foreach ( $state['files'] as $file ) {
			$total += (int) $file['size'];
		}

		return $total;
	}
}
