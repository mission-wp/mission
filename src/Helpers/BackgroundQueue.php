<?php
/**
 * Runs queued background work without waiting for WP-Cron.
 *
 * @package MissionDP
 */

namespace MissionDP\Helpers;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper around the Action Scheduler queue runner.
 */
class BackgroundQueue {

	/**
	 * Send the response, then run the Action Scheduler queue in this request.
	 *
	 * Keeps jobs moving on sites with little traffic, where nothing else would
	 * trigger the queue. Only the first call in a request counts.
	 *
	 * @param string $context Label Action Scheduler shows for the run.
	 * @return void
	 */
	public static function kick( string $context ): void {
		static $registered = false;

		if ( $registered ) {
			return;
		}

		$registered = true;

		add_action(
			'shutdown',
			static function () use ( $context ) {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best-effort; not all SAPIs support this.
					@fastcgi_finish_request();
				}

				if ( ! class_exists( '\ActionScheduler' ) ) {
					return;
				}

				try {
					\ActionScheduler::runner()->run( $context );
				} catch ( \Throwable $e ) {
					// Don't let runner failures surface; Action Scheduler records them itself.
					unset( $e );
				}
			},
			PHP_INT_MAX
		);
	}
}
