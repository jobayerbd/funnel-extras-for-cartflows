<?php
/**
 * Funnel insights: lightweight visit tracking and the "Top Performing Funnels" dashboard data.
 *
 * @package CartFlows
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Funnel insights.
 *
 * A visit is recorded for every funnel step view (frontend, non-staff, non-bot). Each row also
 * records whether it started a new funnel session (is_entry) and whether it was the visitor's
 * first visit to the funnel in 30 days (is_unique), so funnel level numbers are not inflated by
 * a buyer moving landing -> checkout -> thank you.
 */
class Cartflows_Funnel_Insights {

	/**
	 * DB schema version.
	 */
	const DB_VERSION = '2';

	/**
	 * Option holding the installed schema version.
	 */
	const DB_VERSION_OPTION = 'cartflows_funnel_visits_db_version';

	/**
	 * Days a visitor stays "known" for unique visit counting.
	 */
	const UNIQUE_DAYS = 30;

	/**
	 * Member Variable
	 *
	 * @var object instance
	 */
	private static $instance;

	/**
	 *  Initiator
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	public function __construct() {

		// CartFlows Pro (pro plan) has its own visit tracking and analytics.
		if ( self::is_pro_handling() ) {
			return;
		}

		add_action( 'init', array( $this, 'maybe_create_table' ) );
		add_action( 'template_redirect', array( $this, 'track_visit' ) );

		// Funnel editor: per-step stats and the "View Analytics" panel.
		add_filter( 'cartflows_admin_flow_data', array( $this, 'add_flow_analytics' ), 20, 2 );
		add_filter( 'cartflows_admin_localized_vars', array( $this, 'add_admin_vars' ) );
		add_action( 'wp_ajax_cartflows_funnel_step_analytics', array( $this, 'ajax_flow_analytics' ) );

		// Analytics > Funnels page.
		add_action( 'wp_ajax_cartflows_funnel_analytics_page', array( $this, 'ajax_analytics_page' ) );
	}

	/**
	 * Whether CartFlows Pro provides the analytics.
	 *
	 * @return bool
	 */
	public static function is_pro_handling() {
		return _is_cartflows_pro() && function_exists( 'is_wcf_pro_plan' ) && is_wcf_pro_plan();
	}

	/**
	 * Visits table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cartflows_funnel_visits';
	}

	/**
	 * Create / upgrade the visits table.
	 */
	public function maybe_create_table() {

		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}

		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				flow_id bigint(20) unsigned NOT NULL,
				step_id bigint(20) unsigned NOT NULL,
				is_entry tinyint(1) NOT NULL DEFAULT 0,
				is_unique tinyint(1) NOT NULL DEFAULT 0,
				is_step_unique tinyint(1) NOT NULL DEFAULT 0,
				converted tinyint(1) NOT NULL DEFAULT 0,
				date_visited datetime NOT NULL,
				PRIMARY KEY  (id),
				KEY flow_date (flow_id, date_visited)
			) {$charset};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Should the current request be counted.
	 *
	 * @return bool
	 */
	private function should_track() {

		if ( is_admin() || wp_doing_ajax() || is_preview() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return false;
		}

		if ( ! is_singular( CARTFLOWS_STEP_POST_TYPE ) ) {
			return false;
		}

		// Store staff browsing their own funnels.
		if ( current_user_can( 'cartflows_manage_flows_steps' ) ) {
			return false;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only checks.
		foreach ( array( 'elementor-preview', 'fl_builder', 'bricks', 'et_fb', 'customize_changeset_uuid' ) as $builder_param ) {
			if ( isset( $_GET[ $builder_param ] ) ) {
				return false;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( 'GET' !== $method ) {
			return false;
		}

		// Browser prefetch / prerender.
		$purpose = isset( $_SERVER['HTTP_SEC_PURPOSE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_PURPOSE'] ) ) : ( isset( $_SERVER['HTTP_PURPOSE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_PURPOSE'] ) ) : '' );

		if ( false !== stripos( $purpose, 'prefetch' ) ) {
			return false;
		}

		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';

		if ( '' === $agent || preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|preview|headless|lighthouse|pingdom|curl|wget|python|monitor/i', $agent ) ) {
			return false;
		}

		return (bool) apply_filters( 'cartflows_funnel_insights_track_visit', true );
	}

	/**
	 * Record a funnel step visit.
	 */
	public function track_visit() {

		if ( ! $this->should_track() ) {
			return;
		}

		$step_id = get_queried_object_id();
		$flow_id = absint( wcf()->utils->get_flow_id_from_step_id( $step_id ) );

		if ( ! $flow_id || self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			return;
		}

		// Cookies (all per funnel):
		// - session: step ids viewed in this browser session (session cookie).
		// - visitor: step ids viewed in the last 30 days.
		// - last:    "visit row id:step id" of the last step viewed in this session.
		$session_cookie = 'wcf_fi_session_' . $flow_id;
		$visitor_cookie = 'wcf_fi_visitor_' . $flow_id;
		$last_cookie    = 'wcf_fi_last_' . $flow_id;

		$session_steps = $this->read_id_list_cookie( $session_cookie );
		$visitor_steps = $this->read_id_list_cookie( $visitor_cookie );

		// Refreshing a step in the same session is not a new view.
		if ( in_array( $step_id, $session_steps, true ) ) {
			return;
		}

		global $wpdb;

		$this->maybe_mark_previous_step_converted( $flow_id, $step_id, $last_cookie );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table insert.
		$wpdb->insert(
			self::table(),
			array(
				'flow_id'        => $flow_id,
				'step_id'        => $step_id,
				'is_entry'       => empty( $session_steps ) ? 1 : 0,
				'is_unique'      => empty( $visitor_steps ) ? 1 : 0,
				'is_step_unique' => in_array( $step_id, $visitor_steps, true ) ? 0 : 1,
				'date_visited'   => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%d', '%d', '%s' )
		);

		$visit_id = (int) $wpdb->insert_id;

		if ( headers_sent() ) {
			return;
		}

		$session_steps[] = $step_id;

		if ( ! in_array( $step_id, $visitor_steps, true ) ) {
			$visitor_steps[] = $step_id;
		}

		$path = COOKIEPATH ? COOKIEPATH : '/';

		// phpcs:disable WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
		setcookie( $session_cookie, implode( '-', $session_steps ), 0, $path, COOKIE_DOMAIN, is_ssl(), true );
		setcookie( $visitor_cookie, implode( '-', $visitor_steps ), time() + self::UNIQUE_DAYS * DAY_IN_SECONDS, $path, COOKIE_DOMAIN, is_ssl(), true );
		setcookie( $last_cookie, $visit_id . '-' . $step_id, 0, $path, COOKIE_DOMAIN, is_ssl(), true );
		// phpcs:enable WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
	}

	/**
	 * Read a cookie holding "1-2-3" step ids.
	 *
	 * @param string $name cookie name.
	 * @return int[]
	 */
	private function read_id_list_cookie( $name ) {

		if ( empty( $_COOKIE[ $name ] ) ) {
			return array();
		}

		$value = sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );

		return array_values( array_filter( array_map( 'absint', explode( '-', $value ) ) ) );
	}

	/**
	 * A visitor moving forward in the funnel converts the step they came from.
	 *
	 * @param int    $flow_id     funnel id.
	 * @param int    $step_id     step being viewed.
	 * @param string $last_cookie cookie with the previous visit.
	 */
	private function maybe_mark_previous_step_converted( $flow_id, $step_id, $last_cookie ) {

		$last = $this->read_id_list_cookie( $last_cookie );

		if ( 2 !== count( $last ) ) {
			return;
		}

		list( $last_visit_id, $last_step_id ) = $last;

		$order = wp_list_pluck( (array) get_post_meta( $flow_id, 'wcf-steps', true ), 'id' );
		$order = array_map( 'intval', $order );

		$from = array_search( $last_step_id, $order, true );
		$to   = array_search( $step_id, $order, true );

		if ( false === $from || false === $to || $to <= $from ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table update.
		$wpdb->update(
			self::table(),
			array( 'converted' => 1 ),
			array(
				'id'      => $last_visit_id,
				'flow_id' => $flow_id,
				'step_id' => $last_step_id,
			),
			array( '%d' ),
			array( '%d', '%d', '%d' )
		);
	}

	/**
	 * Visits per funnel in a date range.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @return array flow_id => [ total_visits, unique_visits ]
	 */
	private function get_visits( $start_gmt, $end_gmt ) {

		global $wpdb;

		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			return array();
		}

		$table = self::table();

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT flow_id, SUM(is_entry) AS total_visits, SUM(is_unique) AS unique_visits
				FROM {$table}
				WHERE date_visited >= %s AND date_visited <= %s
				GROUP BY flow_id",
				$start_gmt,
				$end_gmt
			),
			ARRAY_A
		);
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$visits = array();

		foreach ( (array) $rows as $row ) {
			$visits[ intval( $row['flow_id'] ) ] = array(
				'total_visits'  => intval( $row['total_visits'] ),
				'unique_visits' => intval( $row['unique_visits'] ),
			);
		}

		return $visits;
	}

	/**
	 * Paid orders grouped by the value of an order meta key.
	 *
	 * @param string[] $meta_keys  meta keys to group by (an order matches if it has any of them).
	 * @param string   $count_key  only orders having this key are counted (the rest only add revenue).
	 * @param string   $start_gmt  start (Y-m-d H:i:s, GMT).
	 * @param string   $end_gmt    end (Y-m-d H:i:s, GMT).
	 * @return array meta value (int) => [ conversions, revenue ]
	 */
	private function get_order_totals( $meta_keys, $count_key, $start_gmt, $end_gmt ) {

		global $wpdb;

		$hpos         = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );
		$args         = array_merge( array( $count_key ), $meta_keys, array( $start_gmt, $end_gmt ) );

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( $hpos ) {
			$orders = $wpdb->prefix . 'wc_orders';
			$meta   = $wpdb->prefix . 'wc_orders_meta';

			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT om.meta_value AS group_id,
						SUM( CASE WHEN om.meta_key = %s THEN 1 ELSE 0 END ) AS conversions,
						SUM( o.total_amount ) AS revenue
					FROM {$orders} o
					INNER JOIN {$meta} om ON o.id = om.order_id AND om.meta_key IN ( {$placeholders} )
					WHERE o.type = 'shop_order'
						AND o.status IN ( 'wc-completed', 'wc-processing' )
						AND o.date_created_gmt >= %s
						AND o.date_created_gmt <= %s
					GROUP BY om.meta_value",
					$args
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT om.meta_value AS group_id,
						SUM( CASE WHEN om.meta_key = %s THEN 1 ELSE 0 END ) AS conversions,
						SUM( total.meta_value ) AS revenue
					FROM {$wpdb->posts} o
					INNER JOIN {$wpdb->postmeta} om ON o.ID = om.post_id AND om.meta_key IN ( {$placeholders} )
					INNER JOIN {$wpdb->postmeta} total ON o.ID = total.post_id AND total.meta_key = '_order_total'
					WHERE o.post_type = 'shop_order'
						AND o.post_status IN ( 'wc-completed', 'wc-processing' )
						AND o.post_date_gmt >= %s
						AND o.post_date_gmt <= %s
					GROUP BY om.meta_value",
					$args
				),
				ARRAY_A
			);
		}
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$totals = array();

		foreach ( (array) $rows as $row ) {
			$id = absint( $row['group_id'] );

			if ( ! $id ) {
				continue;
			}

			if ( ! isset( $totals[ $id ] ) ) {
				$totals[ $id ] = array(
					'conversions' => 0,
					'revenue'     => 0.0,
				);
			}

			$totals[ $id ]['conversions'] += intval( $row['conversions'] );
			$totals[ $id ]['revenue']     += floatval( $row['revenue'] );
		}

		return $totals;
	}

	/**
	 * Orders and revenue per funnel in a date range.
	 *
	 * Conversions count the funnel's own orders; revenue also includes separate offer orders
	 * linked through _cartflows_parent_flow_id.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @return array flow_id => [ conversions, revenue ]
	 */
	private function get_orders( $start_gmt, $end_gmt ) {
		return $this->get_order_totals( array( '_wcf_flow_id', '_cartflows_parent_flow_id' ), '_wcf_flow_id', $start_gmt, $end_gmt );
	}

	/**
	 * Convert dashboard dates (Y-m-d) to a GMT range, same as the rest of the CartFlows stats.
	 *
	 * @param string $start_date start date.
	 * @param string $end_date   end date.
	 * @return string[] [ start_gmt, end_gmt ]
	 */
	private function get_gmt_range( $start_date, $end_date ) {

		$start_date = $start_date ? $start_date : gmdate( 'Y-m-d' );
		$end_date   = $end_date ? $end_date : gmdate( 'Y-m-d' );

		return array(
			gmdate( 'Y-m-d H:i:s', strtotime( $start_date . ' 00:00:00' ) ),
			gmdate( 'Y-m-d H:i:s', strtotime( $end_date . ' 23:59:59' ) ),
		);
	}

	/**
	 * Funnel analytics in the shape the funnel editor uses (same as CartFlows Pro).
	 *
	 * @param int    $flow_id    funnel id.
	 * @param string $start_date start date (Y-m-d).
	 * @param string $end_date   end date (Y-m-d).
	 * @return array
	 */
	public function get_flow_analytics( $flow_id, $start_date, $end_date ) {

		global $wpdb;

		list( $start_gmt, $end_gmt ) = $this->get_gmt_range( $start_date, $end_date );

		$steps = get_post_meta( $flow_id, 'wcf-steps', true );
		$steps = is_array( $steps ) ? $steps : array();

		// Step views, unique views and "moved to a later step" conversions.
		$step_visits = array();

		if ( self::DB_VERSION === get_option( self::DB_VERSION_OPTION ) ) {
			$table = self::table();

			//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT step_id, COUNT(*) AS total_visits, SUM(is_step_unique) AS unique_visits, SUM(converted) AS conversions
					FROM {$table}
					WHERE flow_id = %d AND date_visited >= %s AND date_visited <= %s
					GROUP BY step_id",
					$flow_id,
					$start_gmt,
					$end_gmt
				),
				ARRAY_A
			);
			//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			foreach ( (array) $rows as $row ) {
				$step_visits[ intval( $row['step_id'] ) ] = array_map( 'intval', $row );
			}
		}

		// Checkout steps convert through orders.
		$checkout_orders = $this->get_order_totals( array( '_wcf_checkout_id' ), '_wcf_checkout_id', $start_gmt, $end_gmt );

		// Offer steps convert through accepted offer items added to the order.
		$flow_order_ids = wp_list_pluck( $this->get_order_rows( $start_gmt, $end_gmt, $flow_id ), 'id' );
		$offer_items    = $this->get_offer_item_totals( $flow_order_ids );

		$all_steps   = array();
		$total_views = 0;

		foreach ( $steps as $step ) {

			$step_id = isset( $step['id'] ) ? intval( $step['id'] ) : 0;
			$type    = isset( $step['type'] ) ? $step['type'] : '';

			if ( ! $step_id ) {
				continue;
			}

			$views  = isset( $step_visits[ $step_id ] ) ? $step_visits[ $step_id ]['total_visits'] : 0;
			$unique = isset( $step_visits[ $step_id ] ) ? $step_visits[ $step_id ]['unique_visits'] : 0;

			$total_views += $views;

			if ( 'thankyou' === $type ) {
				$conversions = '-';
				$rate        = '-';
				$revenue     = '-';
			} elseif ( 'checkout' === $type ) {
				$orders      = isset( $checkout_orders[ $step_id ] ) ? $checkout_orders[ $step_id ] : array(
					'conversions' => 0,
					'revenue'     => 0.0,
				);
				$conversions = $orders['conversions'];
				$rate        = $views > 0 ? number_format( min( 100, $conversions / $views * 100 ), 1 ) : '0.0';
				$revenue     = wc_price( $orders['revenue'] );
			} elseif ( in_array( $type, array( 'upsell', 'downsell' ), true ) ) {
				$accepted    = isset( $offer_items['steps'][ $step_id ] ) ? $offer_items['steps'][ $step_id ] : array(
					'orders'  => 0,
					'revenue' => 0.0,
				);
				$conversions = $accepted['orders'];
				$rate        = $views > 0 ? number_format( min( 100, $conversions / $views * 100 ), 1 ) : '0.0';
				$revenue     = wc_price( $accepted['revenue'] );
			} else {
				$conversions = isset( $step_visits[ $step_id ] ) ? $step_visits[ $step_id ]['conversions'] : 0;
				$rate        = $views > 0 ? number_format( min( 100, $conversions / $views * 100 ), 1 ) : '0.0';
				$revenue     = '-';
			}

			$all_steps[] = array(
				'id'     => $step_id,
				'type'   => $type,
				'visits' => array(
					'title'           => isset( $step['title'] ) ? html_entity_decode( $step['title'], ENT_QUOTES, 'UTF-8' ) : get_the_title( $step_id ),
					'total_visits'    => number_format_i18n( $views ),
					'unique_visits'   => number_format_i18n( $unique ),
					'conversions'     => is_int( $conversions ) ? number_format_i18n( $conversions ) : $conversions,
					'conversion_rate' => $rate,
					'revenue'         => $revenue,
				),
			);
		}

		// Funnel totals.
		$flow_orders  = $this->get_orders( $start_gmt, $end_gmt );
		$offer_orders = $this->get_order_totals( array( '_cartflows_parent_flow_id' ), '_cartflows_parent_flow_id', $start_gmt, $end_gmt );
		$visits       = $this->get_visits( $start_gmt, $end_gmt );

		$order_count   = isset( $flow_orders[ $flow_id ] ) ? $flow_orders[ $flow_id ]['conversions'] : 0;
		$gross         = isset( $flow_orders[ $flow_id ] ) ? $flow_orders[ $flow_id ]['revenue'] : 0.0;
		$offer_revenue = ( isset( $offer_orders[ $flow_id ] ) ? $offer_orders[ $flow_id ]['revenue'] : 0.0 ) + array_sum( $offer_items['orders'] );
		$entries       = isset( $visits[ $flow_id ] ) ? $visits[ $flow_id ]['total_visits'] : 0;
		$unique        = isset( $visits[ $flow_id ] ) ? $visits[ $flow_id ]['unique_visits'] : 0;
		$bump_revenue  = array_sum( $this->get_bump_totals( $flow_order_ids ) );

		return array(
			'revenue'      => array(
				'order_count'               => number_format_i18n( $order_count ),
				'gross_sale'                => wc_price( $gross ),
				'avg_order_value'           => wc_price( $order_count > 0 ? $gross / $order_count : 0 ),
				'bump_offer'                => wc_price( $bump_revenue ),
				'upsell_revenue'            => wc_price( $offer_revenue ),
				'revenue_per_visit'         => wc_price( $entries > 0 ? $gross / $entries : 0 ),
				'revenue_per_unique_visits' => wc_price( $unique > 0 ? $gross / $unique : 0 ),
			),
			'all_steps'    => $all_steps,
			'total_visits' => number_format_i18n( $total_views ),
			'currency'     => get_woocommerce_currency_symbol(),
			'date_from'    => $start_date,
			'date_to'      => $end_date,
		);
	}

	/**
	 * Step views per day (all funnels).
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @return array [ [ VisitDate, VisitCount ] ]
	 */
	private function get_visits_by_date( $start_gmt, $end_gmt ) {

		global $wpdb;

		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			return array();
		}

		$table = self::table();

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE_FORMAT(date_visited, '%%Y-%%m-%%d') AS VisitDate, COUNT(*) AS VisitCount
				FROM {$table}
				WHERE date_visited >= %s AND date_visited <= %s
				GROUP BY VisitDate
				ORDER BY VisitDate ASC",
				$start_gmt,
				$end_gmt
			),
			ARRAY_A
		);
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (array) $rows;
	}

	/**
	 * Offer (upsell / downsell) order revenue per day. Offer orders carry _cartflows_parent_flow_id.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @return array [ [ OrderDate, Revenue ] ]
	 */
	private function get_offer_revenue_by_date( $start_gmt, $end_gmt ) {

		global $wpdb;

		$hpos     = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$decimals = wc_get_price_decimals();

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $hpos ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DATE_FORMAT(o.date_created_gmt, '%%Y-%%m-%%d') AS OrderDate, ROUND(SUM(o.total_amount), %d) AS Revenue
					FROM {$wpdb->prefix}wc_orders o
					INNER JOIN {$wpdb->prefix}wc_orders_meta om ON o.id = om.order_id AND om.meta_key = '_cartflows_parent_flow_id'
					WHERE o.type = 'shop_order'
						AND o.status IN ( 'wc-completed', 'wc-processing' )
						AND o.date_created_gmt >= %s
						AND o.date_created_gmt <= %s
					GROUP BY OrderDate
					ORDER BY OrderDate ASC",
					$decimals,
					$start_gmt,
					$end_gmt
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DATE_FORMAT(o.post_date_gmt, '%%Y-%%m-%%d') AS OrderDate, ROUND(SUM(total.meta_value), %d) AS Revenue
					FROM {$wpdb->posts} o
					INNER JOIN {$wpdb->postmeta} om ON o.ID = om.post_id AND om.meta_key = '_cartflows_parent_flow_id'
					INNER JOIN {$wpdb->postmeta} total ON o.ID = total.post_id AND total.meta_key = '_order_total'
					WHERE o.post_type = 'shop_order'
						AND o.post_status IN ( 'wc-completed', 'wc-processing' )
						AND o.post_date_gmt >= %s
						AND o.post_date_gmt <= %s
					GROUP BY OrderDate
					ORDER BY OrderDate ASC",
					$decimals,
					$start_gmt,
					$end_gmt
				),
				ARRAY_A
			);
		}
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (array) $rows;
	}

	/**
	 * Offer revenue per day: separate offer orders plus offers added to the main order.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @return array [ [ OrderDate, Revenue ] ]
	 */
	private function get_all_offer_revenue_by_date( $start_gmt, $end_gmt ) {

		$days = array();

		foreach ( $this->get_offer_revenue_by_date( $start_gmt, $end_gmt ) as $row ) {
			$days[ $row['OrderDate'] ] = floatval( $row['Revenue'] );
		}

		$rows  = $this->get_order_rows( $start_gmt, $end_gmt );
		$items = $this->get_offer_item_totals( wp_list_pluck( $rows, 'id' ) )['orders'];

		foreach ( $rows as $row ) {
			if ( isset( $items[ $row['id'] ] ) ) {
				$days[ $row['day'] ] = ( isset( $days[ $row['day'] ] ) ? $days[ $row['day'] ] : 0 ) + $items[ $row['id'] ];
			}
		}

		ksort( $days );

		$result = array();

		foreach ( $days as $day => $revenue ) {
			$result[] = array(
				'OrderDate' => $day,
				'Revenue'   => round( $revenue, wc_get_price_decimals() ),
			);
		}

		return $result;
	}

	/**
	 * Funnel-wide totals for a GMT range.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @return array orders, revenue, views, offer_revenue
	 */
	private function get_period_totals( $start_gmt, $end_gmt ) {

		$totals = array(
			'orders'        => 0,
			'revenue'       => 0.0,
			'views'         => 0,
			'offer_revenue' => 0.0,
		);

		foreach ( $this->get_orders( $start_gmt, $end_gmt ) as $flow ) {
			$totals['orders']  += $flow['conversions'];
			$totals['revenue'] += $flow['revenue'];
		}

		foreach ( $this->get_order_totals( array( '_cartflows_parent_flow_id' ), '_cartflows_parent_flow_id', $start_gmt, $end_gmt ) as $flow ) {
			$totals['offer_revenue'] += $flow['revenue'];
		}

		// Accepted offers added to the main order.
		$totals['offer_revenue'] += array_sum( $this->get_offer_item_totals( wp_list_pluck( $this->get_order_rows( $start_gmt, $end_gmt ), 'id' ) )['orders'] );

		foreach ( $this->get_visits_by_date( $start_gmt, $end_gmt ) as $day ) {
			$totals['views'] += intval( $day['VisitCount'] );
		}

		return $totals;
	}

	/**
	 * Growth label for the overview cards. The card always renders it as a green "up" pill,
	 * so only increases are reported.
	 *
	 * @param float $current  current period value.
	 * @param float $previous previous period value.
	 * @return string|null
	 */
	private function growth_label( $current, $previous ) {

		if ( $previous <= 0 || $current <= $previous ) {
			return null;
		}

		return '+' . number_format_i18n( ( $current - $previous ) / $previous * 100, 1 ) . '%';
	}

	/**
	 * Dashboard "Overview" data that the free version leaves locked: views, offer revenue
	 * and the change against the previous period of the same length.
	 *
	 * @param string $start_date start date (Y-m-d).
	 * @param string $end_date   end date (Y-m-d).
	 * @return array keys to merge into flow_stats.
	 */
	public function get_dashboard_overview( $start_date, $end_date ) {

		list( $start_gmt, $end_gmt ) = $this->get_gmt_range( $start_date, $end_date );

		$length         = max( 1, strtotime( $end_gmt ) - strtotime( $start_gmt ) + 1 );
		$prev_end_gmt   = gmdate( 'Y-m-d H:i:s', strtotime( $start_gmt ) - 1 );
		$prev_start_gmt = gmdate( 'Y-m-d H:i:s', strtotime( $start_gmt ) - $length );

		$current  = $this->get_period_totals( $start_gmt, $end_gmt );
		$previous = $this->get_period_totals( $prev_start_gmt, $prev_end_gmt );

		return array(
			'total_visits'                => $current['views'],
			'visits_by_date'              => $this->get_visits_by_date( $start_gmt, $end_gmt ),
			'total_offers_revenue'        => $current['offer_revenue'] > 0 ? str_replace( '&nbsp;', '', wc_price( $current['offer_revenue'] ) ) : '0',
			'offers_revenue_by_date'      => $this->get_all_offer_revenue_by_date( $start_gmt, $end_gmt ),
			'total_revenue_change'        => $this->growth_label( $current['revenue'], $previous['revenue'] ),
			'total_orders_change'         => $this->growth_label( $current['orders'], $previous['orders'] ),
			'total_visits_change'         => $this->growth_label( $current['views'], $previous['views'] ),
			'total_offers_revenue_change' => $this->growth_label( $current['offer_revenue'], $previous['offer_revenue'] ),
		);
	}

	/**
	 * Paid orders per day, optionally for one funnel.
	 *
	 * @param string[] $meta_keys order meta keys holding the funnel id.
	 * @param string   $count_key only orders with this key are counted.
	 * @param string   $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string   $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @param int      $flow_id   funnel id, 0 for all funnels.
	 * @return array Y-m-d => [ conversions, revenue ]
	 */
	private function get_order_series( $meta_keys, $count_key, $start_gmt, $end_gmt, $flow_id = 0 ) {

		global $wpdb;

		$hpos         = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$placeholders = implode( ', ', array_fill( 0, count( $meta_keys ), '%s' ) );
		$flow_where   = $flow_id ? $wpdb->prepare( ' AND om.meta_value = %s', (string) $flow_id ) : '';
		$args         = array_merge( array( $count_key ), $meta_keys, array( $start_gmt, $end_gmt ) );

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( $hpos ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DATE_FORMAT(o.date_created_gmt, '%%Y-%%m-%%d') AS day,
						SUM( CASE WHEN om.meta_key = %s THEN 1 ELSE 0 END ) AS conversions,
						SUM( o.total_amount ) AS revenue
					FROM {$wpdb->prefix}wc_orders o
					INNER JOIN {$wpdb->prefix}wc_orders_meta om ON o.id = om.order_id AND om.meta_key IN ( {$placeholders} )
					WHERE o.type = 'shop_order'
						AND o.status IN ( 'wc-completed', 'wc-processing' )
						AND o.date_created_gmt >= %s
						AND o.date_created_gmt <= %s
						{$flow_where}
					GROUP BY day",
					$args
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DATE_FORMAT(o.post_date_gmt, '%%Y-%%m-%%d') AS day,
						SUM( CASE WHEN om.meta_key = %s THEN 1 ELSE 0 END ) AS conversions,
						SUM( total.meta_value ) AS revenue
					FROM {$wpdb->posts} o
					INNER JOIN {$wpdb->postmeta} om ON o.ID = om.post_id AND om.meta_key IN ( {$placeholders} )
					INNER JOIN {$wpdb->postmeta} total ON o.ID = total.post_id AND total.meta_key = '_order_total'
					WHERE o.post_type = 'shop_order'
						AND o.post_status IN ( 'wc-completed', 'wc-processing' )
						AND o.post_date_gmt >= %s
						AND o.post_date_gmt <= %s
						{$flow_where}
					GROUP BY day",
					$args
				),
				ARRAY_A
			);
		}
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		$series = array();

		foreach ( (array) $rows as $row ) {
			$series[ $row['day'] ] = array(
				'conversions' => intval( $row['conversions'] ),
				'revenue'     => floatval( $row['revenue'] ),
			);
		}

		return $series;
	}

	/**
	 * Funnel visits per day, optionally for one funnel.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @param int    $flow_id   funnel id, 0 for all funnels.
	 * @return array Y-m-d => [ visits, unique ]
	 */
	private function get_visit_series( $start_gmt, $end_gmt, $flow_id = 0 ) {

		global $wpdb;

		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			return array();
		}

		$table      = self::table();
		$flow_where = $flow_id ? $wpdb->prepare( ' AND flow_id = %d', $flow_id ) : '';

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE_FORMAT(date_visited, '%%Y-%%m-%%d') AS day, SUM(is_entry) AS visits, SUM(is_unique) AS uniq
				FROM {$table}
				WHERE date_visited >= %s AND date_visited <= %s {$flow_where}
				GROUP BY day",
				$start_gmt,
				$end_gmt
			),
			ARRAY_A
		);
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$series = array();

		foreach ( (array) $rows as $row ) {
			$series[ $row['day'] ] = array(
				'visits' => intval( $row['visits'] ),
				'unique' => intval( $row['uniq'] ),
			);
		}

		return $series;
	}

	/**
	 * Funnel orders in a range, one row per order.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @param int    $flow_id   funnel id, 0 for all funnels.
	 * @param bool   $paid_only only processing / completed orders.
	 * @return array[] id, day, status, total, device, optin_id, is_offer
	 */
	private function get_order_rows( $start_gmt, $end_gmt, $flow_id = 0, $paid_only = true ) {

		global $wpdb;

		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		if ( $hpos ) {
			$t = array(
				'orders' => $wpdb->prefix . 'wc_orders',
				'meta'   => $wpdb->prefix . 'wc_orders_meta',
				'id'     => 'id',
				'ref'    => 'order_id',
				'date'   => 'date_created_gmt',
				'status' => 'status',
				'type'   => 'type',
				'total'  => 'o.total_amount',
				'join'   => '',
			);
		} else {
			$t = array(
				'orders' => $wpdb->posts,
				'meta'   => $wpdb->postmeta,
				'id'     => 'ID',
				'ref'    => 'post_id',
				'date'   => 'post_date_gmt',
				'status' => 'post_status',
				'type'   => 'post_type',
				'total'  => 'tot.meta_value',
				'join'   => "LEFT JOIN {$wpdb->postmeta} tot ON o.ID = tot.post_id AND tot.meta_key = '_order_total'",
			);
		}

		$status_where = $paid_only
			? " AND o.{$t['status']} IN ( 'wc-completed', 'wc-processing' )"
			: " AND o.{$t['status']} NOT IN ( 'trash', 'auto-draft', 'draft', 'wc-checkout-draft' )";
		$flow_where   = $flow_id ? $wpdb->prepare( ' AND fm.meta_value = %s', (string) $flow_id ) : '';

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT o.{$t['id']} AS id,
					DATE_FORMAT(o.{$t['date']}, '%%Y-%%m-%%d') AS day,
					o.{$t['status']} AS status,
					MAX({$t['total']}) AS total,
					MAX(dev.meta_value) AS device,
					MAX(opt.meta_value) AS optin_id,
					MAX( CASE WHEN fm.meta_key = '_cartflows_parent_flow_id' THEN 1 ELSE 0 END ) AS is_offer
				FROM {$t['orders']} o
				INNER JOIN {$t['meta']} fm ON o.{$t['id']} = fm.{$t['ref']} AND fm.meta_key IN ( '_wcf_flow_id', '_cartflows_parent_flow_id' )
				LEFT JOIN {$t['meta']} dev ON o.{$t['id']} = dev.{$t['ref']} AND dev.meta_key = '_wc_order_attribution_device_type'
				LEFT JOIN {$t['meta']} opt ON o.{$t['id']} = opt.{$t['ref']} AND opt.meta_key = '_wcf_optin_id'
				{$t['join']}
				WHERE o.{$t['type']} = 'shop_order'
					AND o.{$t['date']} >= %s
					AND o.{$t['date']} <= %s
					{$status_where}
					{$flow_where}
				GROUP BY o.{$t['id']}, day, o.{$t['status']}
				ORDER BY o.{$t['id']} DESC
				LIMIT 5000",
				$start_gmt,
				$end_gmt
			),
			ARRAY_A
		);
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return (array) $rows;
	}

	/**
	 * Opt-in step ids, optionally of one funnel.
	 *
	 * @param int $flow_id funnel id, 0 for all funnels.
	 * @return int[]
	 */
	private function get_optin_step_ids( $flow_id = 0 ) {

		$args = array(
			'post_type'      => CARTFLOWS_STEP_POST_TYPE,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'   => 'wcf-step-type',
					'value' => 'optin',
				),
			),
		);

		if ( $flow_id ) {
			$args['meta_query'][] = array(
				'key'   => 'wcf-flow-id',
				'value' => $flow_id,
			);
		}

		return array_map( 'intval', get_posts( $args ) );
	}

	/**
	 * Step views per day for a set of steps.
	 *
	 * @param int[]  $step_ids  step ids.
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @return array Y-m-d => views
	 */
	private function get_step_views_series( $step_ids, $start_gmt, $end_gmt ) {

		global $wpdb;

		if ( empty( $step_ids ) || self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			return array();
		}

		$table = self::table();
		$ids   = implode( ',', array_map( 'absint', $step_ids ) );

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE_FORMAT(date_visited, '%%Y-%%m-%%d') AS day, COUNT(*) AS views
				FROM {$table}
				WHERE step_id IN ( {$ids} ) AND date_visited >= %s AND date_visited <= %s
				GROUP BY day",
				$start_gmt,
				$end_gmt
			),
			ARRAY_A
		);
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return wp_list_pluck( (array) $rows, 'views', 'day' );
	}

	/**
	 * Accepted offer items added to orders (items carry the _wcf_offer_step_id item meta).
	 *
	 * @param int[] $order_ids order ids.
	 * @return array [ 'orders' => order id => total, 'steps' => step id => [ orders, revenue ] ]
	 */
	private function get_offer_item_totals( $order_ids ) {

		global $wpdb;

		$result = array(
			'orders' => array(),
			'steps'  => array(),
		);

		$order_ids = array_filter( array_map( 'absint', (array) $order_ids ) );

		if ( empty( $order_ids ) ) {
			return $result;
		}

		$ids = implode( ',', $order_ids );

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT oi.order_id, step.meta_value AS step_id, SUM( total.meta_value ) AS offer_total
			FROM {$wpdb->prefix}woocommerce_order_items oi
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta step ON oi.order_item_id = step.order_item_id AND step.meta_key = '_wcf_offer_step_id'
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta total ON oi.order_item_id = total.order_item_id AND total.meta_key = '_line_total'
			WHERE oi.order_id IN ( {$ids} ) AND oi.order_item_type = 'line_item'
			GROUP BY oi.order_id, step.meta_value",
			ARRAY_A
		);
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		foreach ( (array) $rows as $row ) {
			$order_id = intval( $row['order_id'] );
			$step_id  = intval( $row['step_id'] );
			$total    = floatval( $row['offer_total'] );

			$result['orders'][ $order_id ] = ( isset( $result['orders'][ $order_id ] ) ? $result['orders'][ $order_id ] : 0 ) + $total;

			if ( ! isset( $result['steps'][ $step_id ] ) ) {
				$result['steps'][ $step_id ] = array(
					'orders'  => 0,
					'revenue' => 0.0,
				);
			}

			++$result['steps'][ $step_id ]['orders'];
			$result['steps'][ $step_id ]['revenue'] += $total;
		}

		return $result;
	}

	/**
	 * Order bump revenue per order (bump items carry the _wcf_order_bump_id item meta).
	 *
	 * @param int[] $order_ids order ids.
	 * @return array order id => bump line total
	 */
	private function get_bump_totals( $order_ids ) {

		global $wpdb;

		$order_ids = array_filter( array_map( 'absint', (array) $order_ids ) );

		if ( empty( $order_ids ) ) {
			return array();
		}

		$ids = implode( ',', $order_ids );

		//phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			"SELECT oi.order_id, SUM( total.meta_value ) AS bump_total
			FROM {$wpdb->prefix}woocommerce_order_items oi
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta bump ON oi.order_item_id = bump.order_item_id AND bump.meta_key = '_wcf_order_bump_id'
			INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta total ON oi.order_item_id = total.order_item_id AND total.meta_key = '_line_total'
			WHERE oi.order_id IN ( {$ids} ) AND oi.order_item_type = 'line_item'
			GROUP BY oi.order_id",
			ARRAY_A
		);
		//phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$totals = array();

		foreach ( (array) $rows as $row ) {
			$totals[ intval( $row['order_id'] ) ] = floatval( $row['bump_total'] );
		}

		return $totals;
	}

	/**
	 * Daily metric values plus totals for a range.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @param int    $flow_id   funnel id, 0 for all funnels.
	 * @return array [ 'days' => [ Y-m-d => metrics ], 'totals' => metrics ]
	 */
	private function get_period_metrics( $start_gmt, $end_gmt, $flow_id ) {

		$visits      = $this->get_visit_series( $start_gmt, $end_gmt, $flow_id );
		$optin_views = $this->get_step_views_series( $this->get_optin_step_ids( $flow_id ), $start_gmt, $end_gmt );

		$empty = array(
			'visits'        => 0,
			'unique'        => 0,
			'orders'        => 0,
			'revenue'       => 0.0,
			'offers'        => 0.0,
			'offer_orders'  => 0,
			'desktop'       => 0,
			'mobile'        => 0,
			'optin_entries' => 0,
			'optin_views'   => 0,
			'bump_revenue'  => 0.0,
			'bump_orders'   => 0,
		);

		$days = array();

		for ( $day = strtotime( gmdate( 'Y-m-d', strtotime( $start_gmt ) ) ); $day <= strtotime( $end_gmt ); $day += DAY_IN_SECONDS ) {
			$key = gmdate( 'Y-m-d', $day );

			$days[ $key ]                = $empty;
			$days[ $key ]['visits']      = isset( $visits[ $key ] ) ? $visits[ $key ]['visits'] : 0;
			$days[ $key ]['unique']      = isset( $visits[ $key ] ) ? $visits[ $key ]['unique'] : 0;
			$days[ $key ]['optin_views'] = isset( $optin_views[ $key ] ) ? intval( $optin_views[ $key ] ) : 0;
		}

		$order_rows = $this->get_order_rows( $start_gmt, $end_gmt, $flow_id );
		$bumps      = $this->get_bump_totals( wp_list_pluck( $order_rows, 'id' ) );
		$offer_item = $this->get_offer_item_totals( wp_list_pluck( $order_rows, 'id' ) )['orders'];

		foreach ( $order_rows as $order ) {

			if ( ! isset( $days[ $order['day'] ] ) ) {
				continue;
			}

			$d     = &$days[ $order['day'] ];
			$total = floatval( $order['total'] );

			$d['revenue'] += $total;

			if ( isset( $offer_item[ $order['id'] ] ) ) {
				$d['offers'] += $offer_item[ $order['id'] ];
				++$d['offer_orders'];
			}

			if ( isset( $bumps[ $order['id'] ] ) ) {
				$d['bump_revenue'] += $bumps[ $order['id'] ];
				++$d['bump_orders'];
			}

			if ( ! empty( $order['is_offer'] ) ) {
				$d['offers'] += $total;
				++$d['offer_orders'];
			} else {
				++$d['orders'];

				// WooCommerce order attribution: Desktop / Mobile / Tablet.
				if ( 'Desktop' === $order['device'] ) {
					++$d['desktop'];
				} elseif ( in_array( $order['device'], array( 'Mobile', 'Tablet' ), true ) ) {
					++$d['mobile'];
				}
			}

			if ( ! empty( $order['optin_id'] ) ) {
				++$d['optin_entries'];
			}

			unset( $d );
		}

		$totals = $empty;

		foreach ( $days as $metrics ) {
			foreach ( $metrics as $name => $value ) {
				$totals[ $name ] += $value;
			}
		}

		return array(
			'days'   => $days,
			'totals' => $totals,
		);
	}

	/**
	 * Value of a card metric from raw period metrics.
	 *
	 * @param string $metric metric key.
	 * @param array  $m      raw metrics.
	 * @return float|int
	 */
	private function metric_value( $metric, $m ) {

		$per = function ( $a, $b ) {
			return $b > 0 ? $a / $b : 0;
		};

		switch ( $metric ) {
			case 'zero':
				return 0;
			case 'avg_order':
				return $per( $m['revenue'], $m['orders'] );
			case 'per_visit':
				return $per( $m['revenue'], $m['visits'] );
			case 'per_unique':
				return $per( $m['revenue'], $m['unique'] );
			case 'optin_rate':
				return min( 100, $per( $m['optin_entries'], $m['optin_views'] ) * 100 );
			default:
				return isset( $m[ $metric ] ) ? $m[ $metric ] : 0;
		}
	}

	/**
	 * Card definitions per analytics page: graphType => [ label, format, tooltip, metric key ].
	 *
	 * @param string $page flows|conversion|optin.
	 * @return array
	 */
	private function get_card_definitions( $page ) {

		if ( 'conversion' === $page ) {
			return array(
				'total_visitors'         => array( __( 'Total Visitors', 'cartflows' ), 'number', __( 'Visits to your funnels. A visitor moving through several steps counts once per session.', 'cartflows' ), 'visits' ),
				'total_conversions'      => array( __( 'Total Conversions', 'cartflows' ), 'number', __( 'Paid funnel orders (processing or completed), including opt-in submissions.', 'cartflows' ), 'orders' ),
				'total_bump_conversions' => array( __( 'Bump Conversions', 'cartflows' ), 'number', __( 'Paid orders that included an order bump.', 'cartflows' ), 'bump_orders' ),
				'offer_conversions'      => array( __( 'Offer Conversions', 'cartflows' ), 'number', __( 'Accepted upsell / downsell offers placed as separate orders.', 'cartflows' ), 'offer_orders' ),
				'laptop_conversion_rate' => array( __( 'Laptop Conversions', 'cartflows' ), 'number', __( 'Funnel orders placed from a desktop or laptop (WooCommerce order attribution).', 'cartflows' ), 'desktop' ),
				'mobile_conversion_rate' => array( __( 'Mobile Conversions', 'cartflows' ), 'number', __( 'Funnel orders placed from a phone or tablet (WooCommerce order attribution).', 'cartflows' ), 'mobile' ),
			);
		}

		if ( 'optin' === $page ) {
			return array(
				'total_submissions' => array( __( 'Total Submissions', 'cartflows' ), 'number', __( 'Opt-in forms submitted.', 'cartflows' ), 'optin_entries' ),
				'conversion_rate'   => array( __( 'Conversion Rate', 'cartflows' ), 'percent', __( 'Submissions divided by opt-in step views.', 'cartflows' ), 'optin_rate' ),
			);
		}

		return array(
			'total_visitors'             => array( __( 'Total Visitors', 'cartflows' ), 'number', __( 'Visits to your funnels. A visitor moving through several steps counts once per session.', 'cartflows' ), 'visits' ),
			'total_orders'               => array( __( 'Total Orders', 'cartflows' ), 'number', __( 'Paid orders (processing or completed) placed through your funnels.', 'cartflows' ), 'orders' ),
			'total_revenue'              => array( __( 'Total Revenue', 'cartflows' ), 'money', __( 'Total of all funnel orders, including separate offer orders.', 'cartflows' ), 'revenue' ),
			'avg_revenue'                => array( __( 'Avg. Order Value', 'cartflows' ), 'money', __( 'Total revenue divided by the number of orders.', 'cartflows' ), 'avg_order' ),
			'bump_revenue'               => array( __( 'Bump Revenue', 'cartflows' ), 'money', __( 'Revenue from order bumps added at checkout.', 'cartflows' ), 'bump_revenue' ),
			'offer_revenue'              => array( __( 'Offer Revenue', 'cartflows' ), 'money', __( 'Revenue from separate upsell and downsell offer orders.', 'cartflows' ), 'offers' ),
			'per_visit_revenue'          => array( __( 'Revenue Per Visit', 'cartflows' ), 'money', __( 'Total revenue divided by visits.', 'cartflows' ), 'per_visit' ),
			'per_unique_visitor_revenue' => array( __( 'RPUV', 'cartflows' ), 'money', __( 'Revenue per unique visitor.', 'cartflows' ), 'per_unique' ),
		);
	}

	/**
	 * Products sold through funnels: orders containing the product, paid ones, completion rate, revenue.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @param int    $flow_id   funnel id, 0 for all funnels.
	 * @return array
	 */
	private function get_product_rows( $start_gmt, $end_gmt, $flow_id ) {

		$products = array();

		foreach ( $this->get_order_rows( $start_gmt, $end_gmt, $flow_id, false ) as $row ) {

			$order = wc_get_order( $row['id'] );

			if ( ! $order ) {
				continue;
			}

			$paid = in_array( $row['status'], array( 'wc-completed', 'wc-processing' ), true );
			$type = ! empty( $row['optin_id'] ) ? 'optin' : ( ! empty( $row['is_offer'] ) ? 'offer' : 'checkout' );

			foreach ( $order->get_items() as $item ) {

				$product_id = $item->get_variation_id() ? $item->get_variation_id() : $item->get_product_id();
				$item_type  = $item->get_meta( '_wcf_order_bump_id' ) ? 'bump' : $type;
				$key        = $product_id . '|' . $item_type;

				if ( ! isset( $products[ $key ] ) ) {
					$products[ $key ] = array(
						'id'            => $key,
						'product_title' => html_entity_decode( $item->get_name(), ENT_QUOTES, 'UTF-8' ),
						'product_type'  => $item_type,
						'total_orders'  => 0,
						'conversions'   => 0,
						'revenue_raw'   => 0.0,
					);
				}

				++$products[ $key ]['total_orders'];

				if ( $paid ) {
					++$products[ $key ]['conversions'];
					$products[ $key ]['revenue_raw'] += (float) $item->get_total();
				}
			}
		}

		usort(
			$products,
			function ( $a, $b ) {
				return $b['revenue_raw'] <=> $a['revenue_raw'] ?: $b['conversions'] <=> $a['conversions'];
			}
		);

		foreach ( $products as &$product ) {
			$product['conversion_rate'] = $product['total_orders'] > 0 ? number_format( $product['conversions'] / $product['total_orders'] * 100, 1 ) : '0.0';
			$product['revenue']         = wc_price( $product['revenue_raw'] );
		}
		unset( $product );

		return array_slice( $products, 0, 50 );
	}

	/**
	 * Opt-in steps: submissions and conversion rate.
	 *
	 * @param string $start_gmt start (Y-m-d H:i:s, GMT).
	 * @param string $end_gmt   end (Y-m-d H:i:s, GMT).
	 * @param int    $flow_id   funnel id, 0 for all funnels.
	 * @return array
	 */
	private function get_optin_rows( $start_gmt, $end_gmt, $flow_id ) {

		$submissions = array();

		foreach ( $this->get_order_rows( $start_gmt, $end_gmt, $flow_id ) as $order ) {
			if ( ! empty( $order['optin_id'] ) ) {
				$id                 = intval( $order['optin_id'] );
				$submissions[ $id ] = isset( $submissions[ $id ] ) ? $submissions[ $id ] + 1 : 1;
			}
		}

		$rows = array();

		foreach ( $this->get_optin_step_ids( $flow_id ) as $step_id ) {

			$views = array_sum( $this->get_step_views_series( array( $step_id ), $start_gmt, $end_gmt ) );
			$count = isset( $submissions[ $step_id ] ) ? $submissions[ $step_id ] : 0;

			if ( ! $views && ! $count ) {
				continue;
			}

			$step_flow = intval( get_post_meta( $step_id, 'wcf-flow-id', true ) );

			$rows[] = array(
				'id'              => $step_id,
				'flow_title'      => html_entity_decode( get_the_title( $step_flow ), ENT_QUOTES, 'UTF-8' ),
				'step_title'      => html_entity_decode( get_the_title( $step_id ), ENT_QUOTES, 'UTF-8' ),
				'optin_form'      => number_format_i18n( $count ),
				'conversion_rate' => $views > 0 ? number_format( min( 100, $count / $views * 100 ), 1 ) : '0.0',
				'submissions'     => $count,
			);
		}

		usort(
			$rows,
			function ( $a, $b ) {
				return $b['submissions'] <=> $a['submissions'];
			}
		);

		return $rows;
	}

	/**
	 * Data for the Analytics pages (Funnels, Conversions, Opt-ins).
	 *
	 * @param string $page       flows|conversion|optin.
	 * @param int    $flow_id    funnel id, 0 for all funnels.
	 * @param string $start_date start date (Y-m-d).
	 * @param string $end_date   end date (Y-m-d).
	 * @param string $compare    previous-period|previous-year.
	 * @return array
	 */
	public function get_analytics_page( $page, $flow_id, $start_date, $end_date, $compare ) {

		list( $start_gmt, $end_gmt ) = $this->get_gmt_range( $start_date, $end_date );

		if ( 'previous-year' === $compare ) {
			$prev_start_gmt = gmdate( 'Y-m-d H:i:s', strtotime( $start_gmt . ' -1 year' ) );
			$prev_end_gmt   = gmdate( 'Y-m-d H:i:s', strtotime( $end_gmt . ' -1 year' ) );
		} else {
			$length         = strtotime( $end_gmt ) - strtotime( $start_gmt ) + 1;
			$prev_end_gmt   = gmdate( 'Y-m-d H:i:s', strtotime( $start_gmt ) - 1 );
			$prev_start_gmt = gmdate( 'Y-m-d H:i:s', strtotime( $start_gmt ) - $length );
		}

		$current  = $this->get_period_metrics( $start_gmt, $end_gmt, $flow_id );
		$previous = $this->get_period_metrics( $prev_start_gmt, $prev_end_gmt, $flow_id );

		$cards  = array();
		$series = array();

		foreach ( $this->get_card_definitions( $page ) as $type => $definition ) {
			list( $name, $format, $tooltip, $metric ) = $definition;

			$value = $this->metric_value( $metric, $current['totals'] );
			$prev  = $this->metric_value( $metric, $previous['totals'] );

			if ( 'money' === $format ) {
				$stat = str_replace( '&nbsp;', ' ', wc_price( $value ) );
			} elseif ( 'percent' === $format ) {
				$stat = number_format_i18n( $value, 1 ) . '%';
			} else {
				$stat = number_format_i18n( $value );
			}

			$cards[] = array(
				'name'      => $name,
				'stat'      => $stat,
				'stat_raw'  => 'money' === $format ? round( $value, 2 ) : null,
				'tooltip'   => $tooltip,
				'graphType' => $type,
				'trend'     => $prev > 0 && $value != $prev ? array( // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
					'percentage' => round( abs( $value - $prev ) / $prev * 100, 1 ),
					'isIncrease' => $value > $prev,
				) : null,
			);

			$points = array();

			foreach ( $current['days'] as $day => $metrics ) {
				$points[] = array(
					'date'  => wp_date( 'M j', strtotime( $day . ' 12:00:00' ), new DateTimeZone( 'UTC' ) ),
					'value' => round( $this->metric_value( $metric, $metrics ), 2 ),
				);
			}

			$series[ $type ] = $points;
		}

		$tables = array();

		if ( 'optin' === $page ) {
			$tables['optins'] = $this->get_optin_rows( $start_gmt, $end_gmt, $flow_id );
		} else {
			// Every funnel with activity, or the steps of the selected funnel.
			if ( $flow_id ) {
				$rows = array();

				foreach ( $this->get_flow_analytics( $flow_id, $start_date, $end_date )['all_steps'] as $step ) {
					$rows[] = array(
						'id'              => $step['id'],
						'step_title'      => $step['visits']['title'],
						'total_visits'    => $step['visits']['total_visits'],
						'unique_visits'   => $step['visits']['unique_visits'],
						'conversions'     => $step['visits']['conversions'],
						'conversion_rate' => $step['visits']['conversion_rate'],
						'revenue'         => $step['visits']['revenue'],
					);
				}
			} else {
				$rows = $this->get_top_performing_funnels( $start_date, $end_date, 100 );
			}

			$tables['funnels'] = $rows;

			if ( 'conversion' === $page ) {
				$tables['products'] = $this->get_product_rows( $start_gmt, $end_gmt, $flow_id );
			}
		}

		$flows = array();

		foreach ( get_posts(
			array(
				'post_type'      => CARTFLOWS_FLOW_POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'fields'         => 'ids',
			)
		) as $id ) {
			$flows[] = array(
				'value' => (string) $id,
				'label' => html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ),
			);
		}

		return array(
			'cards'  => $cards,
			'series' => $series,
			'tables' => $tables,
			'rows'   => isset( $tables['funnels'] ) ? $tables['funnels'] : array(),
			'flows'  => $flows,
		);
	}

	/**
	 * AJAX: Analytics page data.
	 */
	public function ajax_analytics_page() {

		if ( ! current_user_can( 'cartflows_manage_flows_steps' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this action.', 'cartflows' ) ) );
		}

		if ( ! check_ajax_referer( 'cartflows_funnel_step_analytics', 'security', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Nonce validation failed', 'cartflows' ) ) );
		}

		$page    = isset( $_POST['page'] ) ? sanitize_key( wp_unslash( $_POST['page'] ) ) : 'flows';
		$page    = in_array( $page, array( 'flows', 'conversion', 'optin' ), true ) ? $page : 'flows';
		$flow_id = isset( $_POST['flow_id'] ) ? absint( $_POST['flow_id'] ) : 0;
		$from    = isset( $_POST['date_from'] ) ? sanitize_text_field( wp_unslash( $_POST['date_from'] ) ) : '';
		$to      = isset( $_POST['date_to'] ) ? sanitize_text_field( wp_unslash( $_POST['date_to'] ) ) : '';
		$compare = isset( $_POST['compare'] ) && 'previous-year' === $_POST['compare'] ? 'previous-year' : 'previous-period';

		$valid_date = '/^\d{4}-\d{2}-\d{2}$/';

		if ( ( $flow_id && CARTFLOWS_FLOW_POST_TYPE !== get_post_type( $flow_id ) ) || ! preg_match( $valid_date, $from ) || ! preg_match( $valid_date, $to ) || $from > $to ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'cartflows' ) ) );
		}

		wp_send_json_success( $this->get_analytics_page( $page, $flow_id, $from, $to, $compare ) );
	}

	/**
	 * Add analytics to the funnel editor data (last 7 days, like CartFlows Pro).
	 *
	 * @param array $flow_data funnel data.
	 * @param int   $flow_id   funnel id.
	 * @return array
	 */
	public function add_flow_analytics( $flow_data, $flow_id ) {

		if ( ! wcf()->is_woo_active || ! empty( $flow_data['flow_analytics'] ) ) {
			return $flow_data;
		}

		$flow_data['flow_analytics'] = $this->get_flow_analytics(
			$flow_id,
			wp_date( 'Y-m-d', strtotime( '-6 days' ) ),
			wp_date( 'Y-m-d' )
		);

		return $flow_data;
	}

	/**
	 * Nonce for the funnel analytics date filter.
	 *
	 * @param array $vars localized admin vars.
	 * @return array
	 */
	public function add_admin_vars( $vars ) {
		$vars['funnel_insights_nonce'] = wp_create_nonce( 'cartflows_funnel_step_analytics' );
		return $vars;
	}

	/**
	 * AJAX: funnel analytics for a date range.
	 */
	public function ajax_flow_analytics() {

		if ( ! current_user_can( 'cartflows_manage_flows_steps' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to do this action.', 'cartflows' ) ) );
		}

		if ( ! check_ajax_referer( 'cartflows_funnel_step_analytics', 'security', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Nonce validation failed', 'cartflows' ) ) );
		}

		$flow_id = isset( $_POST['flow_id'] ) ? absint( $_POST['flow_id'] ) : 0;
		$from    = isset( $_POST['date_from'] ) ? sanitize_text_field( wp_unslash( $_POST['date_from'] ) ) : '';
		$to      = isset( $_POST['date_to'] ) ? sanitize_text_field( wp_unslash( $_POST['date_to'] ) ) : '';

		$valid_date = '/^\d{4}-\d{2}-\d{2}$/';

		if ( CARTFLOWS_FLOW_POST_TYPE !== get_post_type( $flow_id ) || ! preg_match( $valid_date, $from ) || ! preg_match( $valid_date, $to ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid request.', 'cartflows' ) ) );
		}

		wp_send_json_success( $this->get_flow_analytics( $flow_id, $from, $to ) );
	}

	/**
	 * Top performing funnels for the dashboard.
	 *
	 * @param string $start_date start date (Y-m-d) as sent by the dashboard.
	 * @param string $end_date   end date (Y-m-d) as sent by the dashboard.
	 * @param int    $limit      number of funnels.
	 * @return array
	 */
	public function get_top_performing_funnels( $start_date, $end_date, $limit = 5 ) {

		$start_date = $start_date ? $start_date : gmdate( 'Y-m-d' );
		$end_date   = $end_date ? $end_date : gmdate( 'Y-m-d' );

		// Same date handling as the rest of the dashboard stats.
		$start_gmt = gmdate( 'Y-m-d H:i:s', strtotime( $start_date . ' 00:00:00' ) );
		$end_gmt   = gmdate( 'Y-m-d H:i:s', strtotime( $end_date . ' 23:59:59' ) );

		$visits = $this->get_visits( $start_gmt, $end_gmt );
		$orders = $this->get_orders( $start_gmt, $end_gmt );

		$funnels = array();

		foreach ( array_unique( array_merge( array_keys( $visits ), array_keys( $orders ) ) ) as $flow_id ) {

			if ( CARTFLOWS_FLOW_POST_TYPE !== get_post_type( $flow_id ) ) {
				continue;
			}

			$total_visits  = isset( $visits[ $flow_id ] ) ? $visits[ $flow_id ]['total_visits'] : 0;
			$unique_visits = isset( $visits[ $flow_id ] ) ? $visits[ $flow_id ]['unique_visits'] : 0;
			$conversions   = isset( $orders[ $flow_id ] ) ? $orders[ $flow_id ]['conversions'] : 0;
			$revenue       = isset( $orders[ $flow_id ] ) ? $orders[ $flow_id ]['revenue'] : 0.0;

			$funnels[] = array(
				'id'              => $flow_id,
				'flow_title'      => html_entity_decode( get_the_title( $flow_id ), ENT_QUOTES, 'UTF-8' ),
				'total_visits'    => $total_visits,
				'unique_visits'   => $unique_visits,
				'conversions'     => $conversions,
				'conversion_rate' => $total_visits > 0 ? number_format( min( 100, $conversions / $total_visits * 100 ), 1 ) : '0.0',
				'revenue_raw'     => $revenue,
				'revenue'         => wc_price( $revenue ),
			);
		}

		usort(
			$funnels,
			function ( $a, $b ) {
				if ( $a['revenue_raw'] !== $b['revenue_raw'] ) {
					return $b['revenue_raw'] <=> $a['revenue_raw'];
				}
				if ( $a['conversions'] !== $b['conversions'] ) {
					return $b['conversions'] <=> $a['conversions'];
				}
				return $b['total_visits'] <=> $a['total_visits'];
			}
		);

		return array_slice( $funnels, 0, $limit );
	}
}

Cartflows_Funnel_Insights::get_instance();
