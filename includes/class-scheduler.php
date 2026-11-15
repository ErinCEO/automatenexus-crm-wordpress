<?php
/**
 * Background work: WooCommerce's Action Scheduler when it is there (every
 * store), else WP-Cron (a site without a store sends only form entries).
 *
 * @package AutomateNexus\CRM
 */

namespace AutomateNexus\CRM;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's scheduled jobs.
 */
final class Scheduler {

	const GROUP = 'automatenexus-crm';

	/** Sends what is waiting to the CRM. */
	const SEND = 'ancrm_send';

	/** Brings the next part of the store's past orders in. */
	const HISTORY = 'ancrm_history_batch';

	/** Looks at one cart once it may have been left. */
	const CART_CHECK = 'ancrm_cart_check';

	/** Looks for carts left while no check was due (hourly). */
	const CART_SWEEP = 'ancrm_cart_sweep';

	/** Asks the CRM about the site and tidies the log (daily). */
	const DAILY = 'ancrm_daily';

	/**
	 * Whether Action Scheduler can be used.
	 *
	 * @return bool
	 */
	public static function has_action_scheduler() {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! class_exists( 'ActionScheduler' ) ) {
			return false;
		}
		return method_exists( 'ActionScheduler', 'is_initialized' ) ? \ActionScheduler::is_initialized() : (bool) did_action( 'init' );
	}

	/**
	 * Makes sure the sender runs at $timestamp or sooner.
	 *
	 * @param int $timestamp When.
	 * @return void
	 */
	public static function send_at( $timestamp ) {
		$timestamp = max( time(), (int) $timestamp );
		self::single_at( self::SEND, $timestamp, array() );
		if ( $timestamp <= time() && ! self::has_action_scheduler() ) {
			// WP-Cron only runs on a later page load, which on a quiet site behind a page cache may
			// be hours away: started once this request is over.
			add_action( 'shutdown', array( __CLASS__, 'start_cron' ), 20 );
		}
	}

	/**
	 * Starts WP-Cron now, in the background (unless the site runs it from a server cron job).
	 *
	 * @return void
	 */
	public static function start_cron() {
		remove_action( 'shutdown', array( __CLASS__, 'start_cron' ), 20 );
		if ( ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) || wp_doing_cron() || ! function_exists( 'spawn_cron' ) ) {
			return;
		}
		spawn_cron();
	}

	/**
	 * Makes sure a job runs at $timestamp or sooner (one waiting copy of it).
	 *
	 * @param string $hook      The job.
	 * @param int    $timestamp When.
	 * @param array  $args      Its arguments.
	 * @return void
	 */
	public static function single_at( $hook, $timestamp, array $args ) {
		if ( self::has_action_scheduler() ) {
			$waiting = as_get_scheduled_actions(
				array(
					'hook'     => $hook,
					'args'     => $args,
					'group'    => self::GROUP,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 5,
				),
				'OBJECT'
			);
			foreach ( $waiting as $action ) {
				$date = $action->get_schedule() ? $action->get_schedule()->get_date() : null;
				if ( ! $date || $date->getTimestamp() <= $timestamp + 5 ) {
					return;
				}
			}
			if ( $waiting ) {
				as_unschedule_all_actions( $hook, $args, self::GROUP );
			}
			as_schedule_single_action( $timestamp, $hook, $args, self::GROUP );
			return;
		}

		$next = wp_next_scheduled( $hook, $args );
		if ( $next && $next <= $timestamp + 5 ) {
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, $hook, $args );
		}
		wp_schedule_single_event( $timestamp, $hook, $args );
	}

	/**
	 * Removes a job's waiting runs.
	 *
	 * @param string $hook The job.
	 * @param array  $args Its arguments, or null for every run of it.
	 * @return void
	 */
	public static function unschedule( $hook, $args = null ) {
		if ( self::has_action_scheduler() ) {
			// null arguments: every waiting run of the job, whatever its arguments.
			as_unschedule_all_actions( $hook, $args, self::GROUP );
		}
		if ( null === $args ) {
			wp_clear_scheduled_hook( $hook );
		} else {
			wp_clear_scheduled_hook( $hook, $args );
		}
	}

	/**
	 * Stops the sender (the site was disconnected).
	 *
	 * @return void
	 */
	public static function unschedule_sending() {
		self::unschedule( self::SEND );
		self::unschedule( self::HISTORY );
	}

	/**
	 * The jobs that repeat (WP-Cron, so they run with or without WooCommerce).
	 *
	 * @return void
	 */
	public static function ensure_recurring() {
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY );
		}
		if ( class_exists( 'WooCommerce' ) && ! wp_next_scheduled( self::CART_SWEEP ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'hourly', self::CART_SWEEP );
		}
	}

	/**
	 * Removes every job of this plugin.
	 *
	 * @return void
	 */
	public static function unschedule_all() {
		foreach ( array( self::SEND, self::HISTORY, self::CART_CHECK, self::CART_SWEEP, self::DAILY ) as $hook ) {
			self::unschedule( $hook );
		}
		if ( self::has_action_scheduler() ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
	}
}
