<?php
/**
 * The background check that makes a lost notification survivable.
 *
 * The platform sends its payment notification exactly once and does not retry
 * it. One timeout, one deploy, one plugin conflict on the receiving end, and a
 * buyer who has paid is left with an order that says they have not — with
 * nothing in the store that would ever correct it. The reconciler closes that:
 * every unpaid order that has a session asks the platform what happened, and the
 * answer is applied through the same door as the notification itself.
 *
 * It also prunes the session index, which would otherwise grow one option row
 * per order for the life of the store.
 *
 * @package Polako Gateway for WooCommerce
 */

defined( 'ABSPATH' ) || exit();

/** Periodic settlement of orders whose notification never arrived. */
class Polako_Reconciler {

	const HOOK       = 'polako_reconcile_pending_orders';
	const PRUNE_HOOK = 'polako_prune_session_index';

	/** Orders looked at per run, so a backlog cannot exhaust a shared host. */
	const BATCH = 40;

	/** Register the schedule and the worker. */
	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::PRUNE_HOOK, array( __CLASS__, 'prune' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ), 20 );
	}

	/**
	 * Keep the schedule in step with the setting.
	 *
	 * Uses Action Scheduler, which WooCommerce ships, rather than WP-Cron: a
	 * store with a real cron and page-load cron disabled would otherwise never
	 * run this, and that is exactly the kind of store where a missed
	 * notification matters.
	 */
	public static function ensure_scheduled(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return;
		}

		$wanted = Polako_Settings::reconcile_enabled() && Polako_Settings::has_credentials();

		if ( ! $wanted ) {
			if ( function_exists( 'as_unschedule_all_actions' ) ) {
				as_unschedule_all_actions( self::HOOK );
			}
			return;
		}

		if ( ! as_has_scheduled_action( self::HOOK ) ) {
			as_schedule_recurring_action( time() + 300, 15 * MINUTE_IN_SECONDS, self::HOOK, array(), 'polako' );
		}

		if ( ! as_has_scheduled_action( self::PRUNE_HOOK ) ) {
			as_schedule_recurring_action( time() + 3600, DAY_IN_SECONDS, self::PRUNE_HOOK, array(), 'polako' );
		}
	}

	/** Drop every schedule — called when the plugin is deactivated. */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK );
			as_unschedule_all_actions( self::PRUNE_HOOK );
		}
	}

	/**
	 * Ask the platform about every unpaid order that has a session.
	 *
	 * @return int Number of orders the run changed.
	 */
	public static function run(): int {
		if ( ! Polako_Settings::has_credentials() ) {
			return 0;
		}

		$since = gmdate( 'Y-m-d H:i:s', time() - ( Polako_Settings::reconcile_days() * DAY_IN_SECONDS ) );

		$orders = wc_get_orders(
			array(
				'limit'          => self::BATCH,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'status'         => array( 'wc-pending', 'wc-on-hold', 'wc-failed' ),
				'payment_method' => 'polako',
				'date_created'   => '>' . $since,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded batch on a background job.
					array(
						'key'     => Polako_Session_Store::META_SESSION_ID,
						'compare' => 'EXISTS',
					),
				),
			)
		);

		if ( empty( $orders ) ) {
			return 0;
		}

		$changed = 0;
		foreach ( $orders as $order ) {
			if ( ! $order instanceof WC_Order ) {
				continue;
			}

			$session_id = (string) $order->get_meta( Polako_Session_Store::META_SESSION_ID );
			if ( '' === $session_id ) {
				continue;
			}

			$outcome = Polako_Status::settle( $order, $session_id, __( 'background check', 'polako-gateway-for-woocommerce' ) );
			if ( Polako_Status::PENDING !== $outcome ) {
				$changed++;
			}
		}

		Polako_Logger::info(
			'reconcile.run',
			array(
				'looked_at' => count( $orders ),
				'changed'   => $changed,
			)
		);

		return $changed;
	}

	/**
	 * Remove session-index rows for orders that are long settled.
	 *
	 * The index exists so a returning buyer can be matched to their order from a
	 * session id alone. Once the order is in a final state and old enough that
	 * no buyer is still coming back to it, the row is dead weight.
	 */
	public static function prune(): void {
		global $wpdb;

		$cutoff = time() - ( 60 * DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- options have no API for a prefix scan.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500",
				$wpdb->esc_like( 'polako_sess_' ) . '%'
			)
		);

		if ( empty( $rows ) ) {
			return;
		}

		$removed = 0;
		foreach ( $rows as $row ) {
			$order = wc_get_order( (int) $row->option_value );

			if ( ! $order instanceof WC_Order ) {
				delete_option( $row->option_name );
				$removed++;
				continue;
			}

			$created = $order->get_date_created();
			if ( null === $created || $created->getTimestamp() > $cutoff ) {
				continue;
			}

			if ( $order->is_paid() || in_array( $order->get_status(), array( 'failed', 'cancelled', 'refunded' ), true ) ) {
				delete_option( $row->option_name );
				$removed++;
			}
		}

		Polako_Logger::debug(
			'reconcile.prune',
			array(
				'scanned' => count( $rows ),
				'removed' => $removed,
			)
		);
	}
}
