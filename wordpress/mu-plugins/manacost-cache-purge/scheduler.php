<?php
/**
 * Queue fallback shared by the upload, image and cache workers.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Schedule one job without treating a running worker as its own retry. */
final class Manacost_Background_Job {
	/**
	 * Keep the WP-Cron registration at the caller so its hook stays discoverable.
	 *
	 * @param string             $hook   Worker hook.
	 * @param array              $args   Exact worker arguments.
	 * @param string             $group  Action Scheduler group.
	 * @param int                $delay  Seconds before execution, zero for async.
	 * @param callable(int):bool $cron   Fallback registration.
	 * @param bool               $unique Coalesce by hook and group only for global purges.
	 * @return string|null Confirmed queue or null on failure.
	 * @phpstan-param list<mixed> $args
	 */
	public static function schedule( string $hook, array $args, string $group, int $delay, callable $cron, bool $unique = false ): ?string {
		$due = time() + max( 1, $delay );
		if ( self::in_cron( $hook, $args ) ) {
			return 'wp_cron';
		}

		// Only coalesce global purges. Each attachment needs an independent job.
		try {
			if ( $unique && self::pending( $hook, $args, $group ) ) {
				return 'action_scheduler';
			}

			$id = 0;
			if ( 0 === $delay && function_exists( 'as_enqueue_async_action' ) ) {
				$id = as_enqueue_async_action( $hook, $args, $group, $unique );
			} elseif ( function_exists( 'as_schedule_single_action' ) ) {
				$id = as_schedule_single_action( $due, $hook, $args, $group, $unique );
			}
		} catch ( Throwable $error ) {
			// A store may throw even after inserting the job. Check its exact arguments.
			$id = 0;
		}

		if ( $id > 0 || self::pending( $hook, $args, $group ) ) {
			return 'action_scheduler';
		}

		try {
			$registered = function_exists( 'wp_schedule_single_event' ) && $cron( $due );
		} catch ( Throwable $error ) {
			$registered = false;
		}
		// Verify a concurrent registration before reporting failure.
		return $registered || self::in_cron( $hook, $args ) ? 'wp_cron' : null;
	}

	/**
	 * Determine whether a future run can still cover this change.
	 *
	 * @param string $hook  Worker hook.
	 * @param array  $args  Exact worker arguments.
	 * @param string $group Action Scheduler group.
	 * @phpstan-param list<mixed> $args
	 */
	public static function waiting( string $hook, array $args, string $group ): bool {
		return self::in_cron( $hook, $args ) || self::pending( $hook, $args, $group );
	}

	/**
	 * Check the fallback queue even when Action Scheduler has recovered.
	 *
	 * @phpstan-impure
	 *
	 * @param string $hook Worker hook.
	 * @param array  $args Exact worker arguments.
	 * @phpstan-param list<mixed> $args
	 */
	private static function in_cron( string $hook, array $args ): bool {
		try {
			return function_exists( 'wp_next_scheduled' ) && (bool) wp_next_scheduled( $hook, $args );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Only pending work can cover a new edit or a busy worker's next attempt.
	 *
	 * @phpstan-impure
	 *
	 * @param string $hook  Worker hook.
	 * @param array  $args  Exact worker arguments.
	 * @param string $group Action Scheduler group.
	 * @phpstan-param list<mixed> $args
	 */
	private static function pending( string $hook, array $args, string $group ): bool {
		try {
			if ( function_exists( 'as_get_scheduled_actions' ) ) {
				$query = array(
					'hook'     => $hook,
					'args'     => $args,
					'group'    => $group,
					'status'   => 'pending',
					'per_page' => 1,
					'orderby'  => 'none',
				);
				return (bool) as_get_scheduled_actions( $query, 'ids' );
			}
			return function_exists( 'as_has_scheduled_action' )
				&& ( ! function_exists( 'doing_action' ) || ! doing_action( $hook ) )
				&& as_has_scheduled_action( $hook, $args, $group );
		} catch ( Throwable $error ) {
			return false;
		}
	}
}
