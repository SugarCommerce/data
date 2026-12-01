<?php
/**
 * The daily job: listen(), schedule(), unschedule().
 *
 * @package     SugarCommerce\Data
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 */

declare( strict_types=1 );

namespace SugarCommerce\Data\Traits\Retention;

defined( 'ABSPATH' ) || exit;

/**
 * The daily WP-Cron job, and catching up a minute later when a run was cut
 * short.
 *
 * @since 1.0.0
 */
trait Schedule {

	/**
	 * Hook the daily job and keep it scheduled: a site restored without its
	 * cron, or updated without reactivating, still gets its clear-out.
	 *
	 * @param callable|null $run What the job runs; sweep().
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function listen( ?callable $run = null ): void {
		$this->listening = true;

		add_action( $this->job(), $run ?? [ $this, 'sweep' ] );
		add_action( 'admin_init', [ $this, 'schedule' ] );
	}

	/**
	 * The daily job's hook.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function job(): string {
		return (string) ( $this->config['job'] ?? $this->prefix . '_retention' );
	}

	/**
	 * Start the daily run, if it is not already.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function schedule(): void {
		if ( ! wp_next_scheduled( $this->job() ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $this->job() );
		}
	}

	/**
	 * Stop the daily run, and any catching up.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function unschedule(): void {
		wp_clear_scheduled_hook( $this->job() );
		wp_clear_scheduled_hook( $this->job(), [ 'more' ] );
	}

	/**
	 * Ask for the job again in a minute, when it is hooked and a run was
	 * cut short.
	 *
	 * @param bool $behind Whether a run stopped with a full batch.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	private function more( bool $behind ): void {
		if ( $behind && $this->listening && ! wp_next_scheduled( $this->job(), [ 'more' ] ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, $this->job(), [ 'more' ] );
		}
	}
}
