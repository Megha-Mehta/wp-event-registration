<?php
/**
 * Plugin Name: SE Event Registration
 * Description: Event registration handler (REST API) with duplicate prevention and race-safe capacity checks.
 * Version:     1.0.0
 * Author:      Your Name
 * License:     GPL-2.0-or-later
 * Text Domain: se-event-registration
 *
 * @package SE_Event_Registration
 */

defined( 'ABSPATH' ) || exit;

define( 'SER_VERSION', '1.0.0' );
define( 'SER_DB_VERSION', '1' );

/**
 * Get the registrations table name.
 *
 * @return string
 */
function ser_table_name() {
	global $wpdb;
	return $wpdb->prefix . 'event_registrations';
}

/* -------------------------------------------------------------------------
 * 1. Database
 * ---------------------------------------------------------------------- */

/**
 * Create the registrations table.
 *
 * The UNIQUE key (event_id, user_id) is the final safety net against duplicates,
 * even if the application-level check is bypassed by a race condition.
 * The `status` column is already in place so a waiting list can be added later
 * without a schema change ('confirmed', 'waitlisted', 'cancelled').
 *
 * @return void
 */
function ser_install() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$charset = $wpdb->get_charset_collate();
	$table   = ser_table_name();

	$sql = "CREATE TABLE {$table} (
		id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
		event_id BIGINT UNSIGNED NOT NULL,
		user_id BIGINT UNSIGNED NOT NULL,
		status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
		created_at DATETIME NOT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY event_user (event_id,user_id),
		KEY event_status (event_id,status)
	) ENGINE=InnoDB {$charset};";

	dbDelta( $sql );
	update_option( 'ser_db_version', SER_DB_VERSION );
}
register_activation_hook( __FILE__, 'ser_install' );

/* -------------------------------------------------------------------------
 * 2. Local-testing convenience: register the `event` CPT + meta if the
 *    real site does not already provide them.
 * ---------------------------------------------------------------------- */

add_action(
	'init',
	function () {
		if ( ! post_type_exists( 'event' ) ) {
			register_post_type(
				'event',
				array(
					'label'        => __( 'Events', 'se-event-registration' ),
					'public'       => true,
					'show_in_rest' => true,
					'supports'     => array( 'title', 'editor', 'custom-fields' ),
				)
			);
		}

		register_post_meta(
			'event',
			'event_capacity',
			array(
				'type'              => 'integer',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => 'absint',
			)
		);
		register_post_meta(
			'event',
			'event_date',
			array(
				'type'         => 'string',
				'single'       => true,
				'show_in_rest' => true,
			)
		);
	},
	20
);

/* -------------------------------------------------------------------------
 * 3. REST API route
 * ---------------------------------------------------------------------- */

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'event-registration/v1',
			'/events/(?P<id>\d+)/register',
			array(
				'methods'             => WP_REST_Server::CREATABLE, // POST.
				'callback'            => 'ser_rest_register',
				// Cookie auth + X-WP-Nonce header is verified by core before this runs.
				'permission_callback' => function () {
					return is_user_logged_in()
						? true
						: new WP_Error(
							'ser_not_logged_in',
							__( 'You must be logged in to register for an event.', 'se-event-registration' ),
							array( 'status' => 401 )
						);
				},
				'args'                => array(
					'id' => array(
						'required'          => true,
						'validate_callback' => function ( $value ) {
							return is_numeric( $value ) && (int) $value > 0;
						},
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}
);

/**
 * REST callback: register the CURRENT user for an event.
 *
 * The user id is never accepted from the client.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function ser_rest_register( WP_REST_Request $request ) {
	$result = ser_register_user_for_event( (int) $request['id'], get_current_user_id() );

	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return new WP_REST_Response(
		array(
			'success'         => true,
			'message'         => __( 'You are registered for this event.', 'se-event-registration' ),
			'registration_id' => $result,
			'seats_left'      => ser_seats_left( (int) $request['id'] ),
		),
		201
	);
}

/* -------------------------------------------------------------------------
 * 4. Core business logic
 * ---------------------------------------------------------------------- */

/**
 * Count confirmed registrations for an event.
 *
 * @param int $event_id Event ID.
 * @return int
 */
function ser_count_confirmed( $event_id ) {
	global $wpdb;
	$table = ser_table_name();

	return (int) $wpdb->get_var(
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE event_id = %d AND status = 'confirmed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$event_id
		)
	);
}

/**
 * Seats left for an event (null = unlimited).
 *
 * @param int $event_id Event ID.
 * @return int|null
 */
function ser_seats_left( $event_id ) {
	$capacity = (int) get_post_meta( $event_id, 'event_capacity', true );
	if ( $capacity <= 0 ) {
		return null; // Assumption: empty/0 capacity means unlimited.
	}
	return max( 0, $capacity - ser_count_confirmed( $event_id ) );
}

/**
 * Register a user for an event, safely.
 *
 * Concurrency strategy: inside an InnoDB transaction we take a row lock on the
 * event's wp_posts row (SELECT ... FOR UPDATE). Any other request registering for
 * the same event waits at that line until we commit, so "count then insert" is
 * effectively atomic per event. The UNIQUE key is a second line of defence.
 *
 * @param int $event_id Event ID.
 * @param int $user_id  User ID.
 * @return int|WP_Error Registration row ID on success.
 */
function ser_register_user_for_event( $event_id, $user_id ) {
	global $wpdb;

	if ( $user_id <= 0 ) {
		return new WP_Error( 'ser_not_logged_in', __( 'You must be logged in.', 'se-event-registration' ), array( 'status' => 401 ) );
	}

	// Cheap validation first (no lock needed).
	$event = get_post( $event_id );
	if ( ! $event || 'event' !== $event->post_type || 'publish' !== $event->post_status ) {
		return new WP_Error( 'ser_invalid_event', __( 'This event does not exist.', 'se-event-registration' ), array( 'status' => 404 ) );
	}

	$event_date = get_post_meta( $event_id, 'event_date', true );
	if ( $event_date ) {
		$timestamp = strtotime( $event_date );
		// Assumption: registration closes once the event date has passed.
		if ( $timestamp && $timestamp < strtotime( 'today', current_time( 'timestamp' ) ) ) { // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
			return new WP_Error( 'ser_event_past', __( 'Registration for this event is closed.', 'se-event-registration' ), array( 'status' => 400 ) );
		}
	}

	$table    = ser_table_name();
	$capacity = (int) get_post_meta( $event_id, 'event_capacity', true );

	$wpdb->query( 'START TRANSACTION' );

	// Serialise all registrations for THIS event.
	$wpdb->get_var(
		$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID = %d FOR UPDATE", $event_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	);

	// Duplicate check.
	$existing = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT id FROM {$table} WHERE event_id = %d AND user_id = %d AND status IN ('confirmed','waitlisted')", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$event_id,
			$user_id
		)
	);
	if ( $existing ) {
		$wpdb->query( 'ROLLBACK' );
		return new WP_Error( 'ser_already_registered', __( 'You are already registered for this event.', 'se-event-registration' ), array( 'status' => 409 ) );
	}

	// Capacity check.
	if ( $capacity > 0 && ser_count_confirmed( $event_id ) >= $capacity ) {
		$wpdb->query( 'ROLLBACK' );
		return new WP_Error( 'ser_event_full', __( 'Sorry, this event is full.', 'se-event-registration' ), array( 'status' => 409 ) );
	}

	$inserted = $wpdb->insert(
		$table,
		array(
			'event_id'   => $event_id,
			'user_id'    => $user_id,
			'status'     => 'confirmed',
			'created_at' => current_time( 'mysql', true ),
		),
		array( '%d', '%d', '%s', '%s' )
	);

	if ( false === $inserted ) {
		$wpdb->query( 'ROLLBACK' );
		error_log( 'SE Event Registration insert failed: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		return new WP_Error( 'ser_db_error', __( 'Could not complete registration. Please try again.', 'se-event-registration' ), array( 'status' => 500 ) );
	}

	$registration_id = (int) $wpdb->insert_id;
	$wpdb->query( 'COMMIT' );

	/**
	 * Fires after a successful registration (hook the confirmation email here).
	 *
	 * @param int $event_id        Event ID.
	 * @param int $user_id         User ID.
	 * @param int $registration_id Registration row ID.
	 */
	do_action( 'ser_user_registered', $event_id, $user_id, $registration_id );

	return $registration_id;
}

/* -------------------------------------------------------------------------
 * 5. Admin: list registered users on the event edit screen
 * ---------------------------------------------------------------------- */

add_action(
	'add_meta_boxes',
	function () {
		add_meta_box(
			'ser_registrations',
			__( 'Registered Users', 'se-event-registration' ),
			'ser_render_registrations_metabox',
			'event',
			'normal',
			'default'
		);
	}
);

/**
 * Render the metabox.
 *
 * @param WP_Post $post Event post.
 * @return void
 */
function ser_render_registrations_metabox( $post ) {
	global $wpdb;
	$table = ser_table_name();

	$rows = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT user_id, status, created_at FROM {$table} WHERE event_id = %d ORDER BY created_at ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$post->ID
		)
	);

	$capacity = (int) get_post_meta( $post->ID, 'event_capacity', true );
	printf(
		'<p><strong>%s</strong> %d / %s</p>',
		esc_html__( 'Confirmed:', 'se-event-registration' ),
		(int) ser_count_confirmed( $post->ID ),
		$capacity > 0 ? esc_html( $capacity ) : esc_html__( 'unlimited', 'se-event-registration' )
	);

	if ( empty( $rows ) ) {
		echo '<p>' . esc_html__( 'No registrations yet.', 'se-event-registration' ) . '</p>';
		return;
	}

	echo '<table class="widefat striped"><thead><tr>';
	echo '<th>' . esc_html__( 'User', 'se-event-registration' ) . '</th>';
	echo '<th>' . esc_html__( 'Email', 'se-event-registration' ) . '</th>';
	echo '<th>' . esc_html__( 'Status', 'se-event-registration' ) . '</th>';
	echo '<th>' . esc_html__( 'Registered (UTC)', 'se-event-registration' ) . '</th>';
	echo '</tr></thead><tbody>';

	foreach ( $rows as $row ) {
		$user = get_userdata( (int) $row->user_id );
		echo '<tr>';
		echo '<td>' . ( $user ? esc_html( $user->display_name ) : esc_html__( '(deleted user)', 'se-event-registration' ) ) . '</td>';
		echo '<td>' . ( $user ? esc_html( $user->user_email ) : '&mdash;' ) . '</td>';
		echo '<td>' . esc_html( $row->status ) . '</td>';
		echo '<td>' . esc_html( $row->created_at ) . '</td>';
		echo '</tr>';
	}

	echo '</tbody></table>';
}

/* -------------------------------------------------------------------------
 * 6. Housekeeping: remove registrations when an event or a user is deleted
 * ---------------------------------------------------------------------- */

add_action(
	'before_delete_post',
	function ( $post_id ) {
		if ( 'event' === get_post_type( $post_id ) ) {
			global $wpdb;
			$wpdb->delete( ser_table_name(), array( 'event_id' => (int) $post_id ), array( '%d' ) );
		}
	}
);

add_action(
	'delete_user',
	function ( $user_id ) {
		global $wpdb;
		$wpdb->delete( ser_table_name(), array( 'user_id' => (int) $user_id ), array( '%d' ) );
	}
);
