<?php
/**
 * Serving dates on the Members page (32): members tick the dates they CAN serve.
 *
 * Church Admin records only the dates someone can't serve (church_admin_not_available) and treats every other date
 * as available; its auto-fill, assignment warnings, clash emails and app all read that table. The church wants a
 * date nobody has answered to count as "can't serve", so:
 * - emerson_serving_answers keeps every answer a member saves: can_serve 1 (ticked) or 0 (left unticked).
 * - emerson_serving_sync() keeps church_admin_not_available matching it for as far ahead as auto-fill can schedule:
 *   a row for every date without a "can serve" answer, and none for dates with one.
 * Church Admin's own screen (Schedules → Not available, in wp-admin) still edits the plugin table directly, and the
 * daily sync overrides it. Admins set other people's dates with "Choose person" on the Members page instead.
 * Before removing this file, run emerson_serving_undo() (wp eval) so only real "can't serve" answers remain.
 */

declare( strict_types=1 );

const EMERSON_SERVING_DB_VERSION = '2';
// Church Admin's auto-fill offers up to 6 months ahead.
const EMERSON_SERVING_MONTHS = 6;
/** '1' = on (default). Office can turn off under Emerson Monday Filter. */
const EMERSON_MONDAY_FILTER_OPTION = 'emerson_monday_filter_on';

function emerson_serving_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'emerson_serving_answers';
}

function emerson_serving_roles_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'emerson_serving_roles';
}

/**
 * Positions a member can offer for a date. RE class topic is a subject, not a job.
 *
 * @return array<string,string>
 */
function emerson_serving_role_choices(): array {
	$roles = function_exists( 'emerson_schedule_roster_labels' )
		? emerson_schedule_roster_labels()
		: array(
			'liturgist'     => 'Liturgist',
			'tech'          => 'Tech',
			'greeter'       => 'Greeter',
			'hospitality'   => 'Hospitality',
			'board'         => 'Board person of the day',
			're_volunteers' => 'RE volunteers',
		);
	unset( $roles['re_topic'] );
	return array( 'speaker' => 'Speaker' ) + $roles;
}

function emerson_serving_ready(): bool {
	return function_exists( 'church_admin_premium_get_next_twelve' );
}

add_action(
	'init',
	static function (): void {
		if ( ! emerson_serving_ready() || get_option( 'emerson_serving_db_version' ) === EMERSON_SERVING_DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = emerson_serving_table();
		dbDelta(
			"CREATE TABLE {$table} (
  people_id int(11) NOT NULL,
  serve_date date NOT NULL,
  can_serve tinyint(1) NOT NULL,
  answered datetime NOT NULL,
  PRIMARY KEY  (people_id,serve_date)
) {$wpdb->get_charset_collate()};"
		);
		$roles = emerson_serving_roles_table();
		dbDelta(
			"CREATE TABLE {$roles} (
  people_id int(11) NOT NULL,
  serve_date date NOT NULL,
  role_key varchar(32) NOT NULL,
  PRIMARY KEY  (people_id,serve_date,role_key)
) {$wpdb->get_charset_collate()};"
		);
		// Dates saved before this change are real "can't serve" answers.
		$wpdb->query(
			"INSERT IGNORE INTO {$table} (people_id, serve_date, can_serve, answered)
			SELECT DISTINCT people_id, unavailable, 0, NOW() FROM {$wpdb->prefix}church_admin_not_available WHERE unavailable IS NOT NULL"
		);
		update_option( 'emerson_serving_db_version', EMERSON_SERVING_DB_VERSION );
		emerson_serving_sync();
	}
);

add_action( 'emerson_serving_daily_sync', static fn() => emerson_serving_sync() );
add_action(
	'init',
	static function (): void {
		if ( emerson_serving_ready() && ! wp_next_scheduled( 'emerson_serving_daily_sync' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'emerson_serving_daily_sync' );
		}
	}
);

/** Whether Emerson Monday Filter is on (default yes). */
function emerson_monday_filter_enabled(): bool {
	return get_option( EMERSON_MONDAY_FILTER_OPTION, '1' ) === '1';
}

/**
 * Emerson Monday Filter — service frequencies for Members serving dates.
 *
 * Why: Church Admin's Sites & Services list only shows services joined to a site.
 * An orphan row (local service #1, "Sunday Service", weekly Monday, site_id NULL)
 * never appears there, but still sat in wp_church_admin_services. Reading every
 * frequency doubled the checkbox list (Sun + Mon). Members who ticked both saw
 * about half their marks missing on the Sunday-only calendar.
 *
 * What (when on): Use the same site join as Sites & Services, and drop any
 * remaining "Sunday Service" wrongly set to weekly Monday (frequency 71).
 * Office can turn this off under Emerson Monday Filter. Extensible via the
 * `emerson_monday_filter` hook.
 *
 * @return list<string>
 */
function emerson_monday_filter(): array {
	global $wpdb;
	$frequencies = array();
	if ( ! emerson_monday_filter_enabled() ) {
		$cols = $wpdb->get_col(
			"SELECT service_frequency FROM {$wpdb->prefix}church_admin_services ORDER BY service_day"
		);
		if ( is_array( $cols ) ) {
			foreach ( $cols as $frequency ) {
				$frequency = (string) $frequency;
				if ( '' !== $frequency ) {
					$frequencies[] = $frequency;
				}
			}
		}
	} else {
		$rows = $wpdb->get_results(
			"SELECT s.service_id, s.service_name, s.service_frequency
			FROM {$wpdb->prefix}church_admin_services s
			INNER JOIN {$wpdb->prefix}church_admin_sites site ON site.site_id = s.site_id
			ORDER BY s.service_day, s.service_id"
		);
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$frequency = (string) ( $row->service_frequency ?? '' );
				$name      = (string) ( $row->service_name ?? '' );
				if ( '71' === $frequency && false !== stripos( $name, 'Sunday' ) ) {
					continue;
				}
				if ( '' !== $frequency ) {
					$frequencies[] = $frequency;
				}
			}
		}
	}
	/**
	 * Frequencies after Emerson Monday Filter (or raw CA list when the filter is off).
	 *
	 * @param list<string> $frequencies Church Admin service_frequency values.
	 */
	return array_values( apply_filters( 'emerson_monday_filter', $frequencies ) );
}

/**
 * Orphan / hidden services that Sites & Services does not list (no site_id).
 *
 * @return list<object>
 */
function emerson_monday_filter_orphan_services(): array {
	global $wpdb;
	$rows = $wpdb->get_results(
		"SELECT service_id, service_name, service_frequency, service_day, site_id, active
		FROM {$wpdb->prefix}church_admin_services
		WHERE site_id IS NULL OR site_id = 0
		ORDER BY service_id"
	);
	return is_array( $rows ) ? $rows : array();
}

/** The dates Church Admin's form lists (its next dozen or so per service), oldest first. */
function emerson_serving_form_dates(): array {
	$days = array();
	foreach ( emerson_monday_filter() as $frequency ) {
		$next = church_admin_premium_get_next_twelve( $frequency );
		if ( is_array( $next ) ) {
			$days = $days + $next;
		}
	}
	ksort( $days );
	return array_values( $days );
}

/** The form's dates plus every weekly service date up to auto-fill's furthest reach. */
function emerson_serving_sync_dates(): array {
	$dates = emerson_serving_form_dates();
	$today = current_time( 'Y-m-d' );
	$end   = ( new DateTime( $today ) )->modify( '+' . EMERSON_SERVING_MONTHS . ' months' );
	foreach ( emerson_monday_filter() as $frequency ) {
		if ( ! preg_match( '/^7([0-6])$/', (string) $frequency, $m ) ) {
			continue;
		}
		$day = new DateTime( $today );
		while ( (int) $day->format( 'w' ) !== (int) $m[1] ) {
			$day->modify( '+1 day' );
		}
		for ( ; $day <= $end; $day->modify( '+7 days' ) ) {
			$dates[] = $day->format( 'Y-m-d' );
		}
	}
	$dates = array_values( array_unique( $dates ) );
	sort( $dates );
	return $dates;
}

/** Make Church Admin's "can't serve" table match the saved answers, for everyone or one person. */
function emerson_serving_sync( ?int $people_id = null ): void {
	global $wpdb;
	if ( ! emerson_serving_ready() ) {
		return;
	}
	$not_available = $wpdb->prefix . 'church_admin_not_available';
	$people        = $wpdb->prefix . 'church_admin_people';
	$answers       = emerson_serving_table();
	$only_na       = $people_id ? $wpdb->prepare( ' AND na.people_id = %d', $people_id ) : '';
	$only_person   = $people_id ? $wpdb->prepare( ' AND p.people_id = %d', $people_id ) : '';

	$wpdb->query(
		"DELETE na FROM {$not_available} na
		JOIN {$answers} a ON a.people_id = na.people_id AND a.serve_date = na.unavailable AND a.can_serve = 1
		WHERE 1 = 1{$only_na}"
	);
	foreach ( emerson_serving_sync_dates() as $date ) {
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$not_available} (people_id, unavailable)
				SELECT p.people_id, %s FROM {$people} p
				WHERE NOT EXISTS ( SELECT 1 FROM {$not_available} x WHERE x.people_id = p.people_id AND x.unavailable = %s )
				AND NOT EXISTS ( SELECT 1 FROM {$answers} a WHERE a.people_id = p.people_id AND a.serve_date = %s AND a.can_serve = 1 ){$only_person}",
				$date,
				$date,
				$date
			)
		);
	}
}

/** Put Church Admin back to its own rules: remove the upcoming "not answered" rows, keeping real "can't serve" answers. */
function emerson_serving_undo(): int {
	global $wpdb;
	wp_clear_scheduled_hook( 'emerson_serving_daily_sync' );
	return (int) $wpdb->query(
		$wpdb->prepare(
			"DELETE na FROM {$wpdb->prefix}church_admin_not_available na
			LEFT JOIN " . emerson_serving_table() . " a ON a.people_id = na.people_id AND a.serve_date = na.unavailable AND a.can_serve = 0
			WHERE a.people_id IS NULL AND na.unavailable >= %s",
			current_time( 'Y-m-d' )
		)
	);
}

/** The directory row for the person who is logged in, ignoring "Choose person". */
function emerson_serving_logged_in_person(): ?object {
	global $wpdb;
	if ( ! is_user_logged_in() ) {
		return null;
	}
	$person = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}church_admin_people WHERE user_id = %d",
			get_current_user_id()
		)
	);
	return $person ?: null;
}

/**
 * "You can serve N of the M dates listed" for one person.
 * $own is the logged-in member. An admin editing someone else still gets "You" for their own list.
 */
function emerson_serving_summary_html( object $person, bool $own ): string {
	global $wpdb;
	$can_serve = $wpdb->get_col(
		$wpdb->prepare(
			'SELECT serve_date FROM ' . emerson_serving_table() . ' WHERE people_id = %d AND can_serve = 1 AND serve_date >= %s ORDER BY serve_date',
			(int) $person->people_id,
			current_time( 'Y-m-d' )
		)
	);
	$shown     = emerson_serving_form_dates();
	$available = array_values( array_intersect( $shown, $can_serve ) );
	$name      = esc_html( emerson_account_name( null, $person ) );
	if ( $available ) {
		$who     = $own ? 'You' : $name;
		$summary = sprintf( '%1$s can serve <strong>%2$d of the %3$d dates</strong> listed.', $who, count( $available ), count( $shown ) );
		$summary .= ' Available: <strong>' . esc_html( implode( ', ', array_map( static fn( $d ) => mysql2date( get_option( 'date_format' ), $d ), $available ) ) ) . '</strong>.';
	} else {
		$summary = $own
			? 'You haven&#8217;t ticked any dates yet. Until you do, you won&#8217;t be put on the serving schedule.'
			: "{$name} hasn&#8217;t ticked any dates yet, so they won&#8217;t be put on the serving schedule.";
	}
	return '<p class="emerson-unavailable-summary">' . $summary . '</p>';
}

/**
 * Positions already saved for one person, keyed by date.
 *
 * @return array<string, list<string>>
 */
function emerson_serving_saved_roles( int $people_id ): array {
	global $wpdb;
	$rows = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT serve_date, role_key FROM ' . emerson_serving_roles_table() . ' WHERE people_id = %d',
			$people_id
		)
	);
	$out = array();
	if ( ! is_array( $rows ) ) {
		return $out;
	}
	foreach ( $rows as $row ) {
		$out[ substr( (string) $row->serve_date, 0, 10 ) ][] = (string) $row->role_key;
	}
	return $out;
}

/**
 * Replace the positions for the dates on the form. Unticked dates keep none.
 *
 * @param list<string> $shown
 * @param list<string> $ticked
 */
function emerson_serving_save_roles( int $people_id, array $shown, array $ticked ): void {
	global $wpdb;
	if ( ! $shown ) {
		return;
	}
	$allowed = array_keys( emerson_serving_role_choices() );
	$table   = emerson_serving_roles_table();
	$marks   = implode( ', ', array_fill( 0, count( $shown ), '%s' ) );
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$table} WHERE people_id = %d AND serve_date IN ({$marks})",
			array_merge( array( $people_id ), $shown )
		)
	);
	$posted = isset( $_POST['serve_roles'] ) && is_array( $_POST['serve_roles'] ) ? wp_unslash( $_POST['serve_roles'] ) : array();
	foreach ( $ticked as $date ) {
		$chosen = isset( $posted[ $date ] ) ? (array) $posted[ $date ] : array();
		foreach ( array_unique( array_map( 'sanitize_key', $chosen ) ) as $key ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				continue;
			}
			$wpdb->insert(
				$table,
				array(
					'people_id'  => $people_id,
					'serve_date' => $date,
					'role_key'   => $key,
				),
				array( '%d', '%s', '%s' )
			);
		}
	}
}

/**
 * Classic Sunday checklist (pre–CA 5.10 week calendar): one row per service date,
 * optional positions, Mark all / Clear all. Used to replace ca-na-calendar markup.
 *
 * @param list<string>             $shown
 * @param list<string>             $can_serve
 * @param array<string, string>    $choices
 * @param array<string, list<string>> $saved_roles
 */
function emerson_serving_list_markup( array $shown, array $can_serve, array $choices, array $saved_roles ): string {
	$html  = '<p class="emerson-serve-help">Tick the Sundays you can serve. Clear all means you cannot serve on any of these Sundays. After you tick a Sunday, you can offer positions under it.</p>';
	$html .= '<p class="emerson-serve-bulk">'
		. '<button type="button" data-emerson-serve-all="mark">Mark all</button> '
		. '<button type="button" data-emerson-serve-all="clear">Clear all</button>'
		. '</p>';
	$html .= '<div class="emerson-serve-list">';
	foreach ( $shown as $date ) {
		$id      = 'can-serve-' . $date;
		$open    = in_array( $date, $can_serve, true );
		$checked = $open ? ' checked="checked"' : '';
		$label   = mysql2date( get_option( 'date_format' ), $date );
		$note    = '';
		if ( function_exists( 'emerson_sunday_exception' ) ) {
			$ex = emerson_sunday_exception( $date );
			if ( is_array( $ex ) ) {
				$mark = 'cancelled' === ( $ex['status'] ?? '' ) ? 'service cancelled' : ( 'moved' === ( $ex['status'] ?? '' ) ? 'moved' : '' );
				if ( $mark !== '' ) {
					$note = ' <em>(' . esc_html( $mark ) . ')</em>';
				}
			}
		}
		$html .= '<div class="church-admin-form-group emerson-serve-date">';
		$html .= '<input type="checkbox" name="can_serve[]" id="' . esc_attr( $id ) . '" value="' . esc_attr( $date ) . '"' . $checked . ' /> ';
		$html .= '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' . $note;
		$picked = $saved_roles[ $date ] ?? array();
		$html  .= '<div class="emerson-serve-roles"' . ( $open ? '' : ' hidden' ) . '>';
		foreach ( $choices as $key => $role_label ) {
			$role_id = 'serve-role-' . $date . '-' . $key;
			$html   .= '<label class="emerson-serve-roles__item" for="' . esc_attr( $role_id ) . '">';
			$html   .= '<input type="checkbox" name="serve_roles[' . esc_attr( $date ) . '][]" id="' . esc_attr( $role_id ) . '" value="' . esc_attr( $key ) . '"';
			if ( in_array( $key, $picked, true ) ) {
				$html .= ' checked="checked"';
			}
			if ( ! $open ) {
				$html .= ' disabled="disabled"';
			}
			$html .= '> ' . esc_html( $role_label ) . '</label>';
		}
		$html .= '</div></div>';
	}
	if ( ! $shown ) {
		$html .= '<p class="emerson-serve-empty">No upcoming service dates are listed right now.</p>';
	}
	$html .= '</div>';
	return $html;
}

/** The person Church Admin's form is for: someone an admin picked with "Choose person", otherwise the member. */
function emerson_serving_person(): ?object {
	global $wpdb;
	$people = $wpdb->prefix . 'church_admin_people';
	if ( ! empty( $_REQUEST['people_id'] ) && function_exists( 'church_admin_premium_level_check' ) && church_admin_premium_level_check( 'Rota' ) ) {
		$person = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$people} WHERE people_id = %d", (int) $_REQUEST['people_id'] ) );
		if ( $person ) {
			return $person;
		}
	}
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$people} WHERE user_id = %d", get_current_user_id() ) ) ?: null;
}

// On Save, record the answers and hand Church Admin the unticked dates as "can't serve", before it saves them.
add_filter(
	'pre_do_shortcode_tag',
	static function ( $return, $tag, $attr ) {
		global $wpdb;
		if ( 'church_admin' !== $tag || 'not-available' !== ( $attr['type'] ?? '' ) || empty( $_POST['not-available'] ) || ! is_user_logged_in() || ! emerson_serving_ready() ) {
			return $return;
		}
		$nonce = isset( $_POST['emerson_serving_nonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['emerson_serving_nonce'] ) ) : '';
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'emerson_serving_save' ) ) {
			unset( $_POST['not-available'], $_POST['dates'], $_POST['can_serve'] );
			$GLOBALS['emerson_serving_nonce_failed'] = true;
			return $return;
		}
		$person = emerson_serving_person();
		if ( ! $person ) {
			return $return;
		}
		$shown  = emerson_serving_form_dates();
		$ticked = array_intersect( $shown, array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['can_serve'] ?? array() ) ) );
		$_POST['dates'] = array_values( array_diff( $shown, $ticked ) );
		foreach ( $shown as $date ) {
			$wpdb->replace(
				emerson_serving_table(),
				array(
					'people_id'  => (int) $person->people_id,
					'serve_date' => $date,
					'can_serve'  => in_array( $date, $ticked, true ) ? 1 : 0,
					'answered'   => current_time( 'mysql' ),
				)
			);
		}
		emerson_serving_save_roles( (int) $person->people_id, $shown, $ticked );
		$GLOBALS['emerson_serving_saved_for'] = (int) $person->people_id;
		return $return;
	},
	10,
	3
);

// Turn Church Admin's "dates I can't serve" form into "dates I can serve", list the answers, and return to the section.
add_filter(
	'do_shortcode_tag',
	static function ( $output, $tag ) {
		global $wpdb;
		if ( 'church_admin' !== $tag || ! is_string( $output ) || false === strpos( $output, 'name="not-available"' ) || ! emerson_serving_ready() ) {
			return $output;
		}
		$person = emerson_serving_person();
		if ( ! $person ) {
			return $output;
		}
		// Church Admin's save cleared the person's dates beyond the form; restore them from the answers.
		if ( ( $GLOBALS['emerson_serving_saved_for'] ?? 0 ) === (int) $person->people_id ) {
			emerson_serving_sync( (int) $person->people_id );
		}

		$can_serve = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT serve_date FROM ' . emerson_serving_table() . ' WHERE people_id = %d AND can_serve = 1 AND serve_date >= %s ORDER BY serve_date',
				(int) $person->people_id,
				current_time( 'Y-m-d' )
			)
		);
		$saved_roles = emerson_serving_saved_roles( (int) $person->people_id );
		$name = esc_html( emerson_account_name( null, $person ) );

		$form_open = '<form action="' . esc_url( get_permalink() . '#dates-unavailable' ) . '" method="POST">'
			. wp_nonce_field( 'emerson_serving_save', 'emerson_serving_nonce', true, false );
		// CA 5.10+ save form uses class="ca-na-form"; older markup was a plain POST form.
		if ( str_contains( $output, 'class="ca-na-form"' ) ) {
			$output = preg_replace(
				'#<form action="" method="POST" class="ca-na-form">#',
				'<form action="' . esc_url( get_permalink() . '#dates-unavailable' ) . '" method="POST" class="ca-na-form">'
				. wp_nonce_field( 'emerson_serving_save', 'emerson_serving_nonce', true, false ),
				$output,
				1
			) ?? $output;
		} else {
			$output = str_replace( '<form action="" method="POST">', $form_open, $output );
		}
		$output = str_replace(
			array( '<h2>Non availability</h2>', '<h2>Unavailable dates saved</h2>', '<h3>Please choose dates you are NOT available to serve on service schedules</h3>' ),
			array( '<h2 id="dates-unavailable">Serving dates</h2>', '<h2 id="dates-unavailable">Your serving dates are saved</h2>', '<h3>Tick the dates you can serve</h3>' ),
			$output
		);
		if ( ! empty( $GLOBALS['emerson_serving_nonce_failed'] ) ) {
			unset( $GLOBALS['emerson_serving_nonce_failed'] );
			$notice = '<div class="emerson-serving-notice" role="alert"><p>Your serving dates were not saved. Reload the page and try again.</p></div>';
			$output = preg_replace( '#<h2 id="dates-unavailable">#', $notice . '<h2 id="dates-unavailable">', $output, 1 ) ?? $output;
		}
		if ( '' !== $name ) {
			$output = preg_replace( '#<h3>Set non availability for (.*?)</h3>#', '<h3>Tick the dates ' . $name . ' can serve</h3>', $output );
		} else {
			$output = preg_replace( '#<h3>Set non availability for (.*?)</h3>#', '<h3>Tick the dates $1 can serve</h3>', $output );
		}

		// Summary must match the person on this form (Choose person), not only the login.
		$logged_in   = emerson_serving_logged_in_person();
		$form_is_own = $logged_in && (int) $logged_in->people_id === (int) $person->people_id;
		$form_summary = emerson_serving_summary_html( $person, (bool) $form_is_own );
		if ( ! $form_is_own ) {
			$form_summary = '<p class="emerson-serving-editing-note"><strong>Editing someone else.</strong> The list under My serving schedule above is still <em>your</em> dates. These boxes and the line below are for <strong>' . $name . '</strong>.</p>' . $form_summary;
		}
		$output = preg_replace(
			'#(<h3>Tick the dates .*?</h3>)#',
			'$1' . $form_summary,
			$output,
			1
		) ?? $output;

		$directory = $wpdb->get_results( 'SELECT people_id, first_name, last_name, user_id FROM ' . $wpdb->prefix . 'church_admin_people' );
		$labels    = array();
		foreach ( $directory as $row ) {
			$label = emerson_account_name( null, $row );
			if ( '' !== $label ) {
				$labels[ (int) $row->people_id ] = $label;
			}
		}
		$output = preg_replace_callback(
			'#(<select name="people_id"[^>]*>)(.*?)(</select>)#s',
			static function ( array $select ) use ( $labels ): string {
				$inner = preg_replace_callback(
					'#<option value="(\d+)"([^>]*)>(.*?)</option>#',
					static function ( array $opt ) use ( $labels ): string {
						$id    = (int) $opt[1];
						$label = $labels[ $id ] ?? html_entity_decode( $opt[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
						return '<option value="' . $id . '"' . $opt[2] . '>' . esc_html( $label ) . '</option>';
					},
					$select[2]
				);
				return $select[1] . $inner . $select[3];
			},
			$output
		);

		$shown   = emerson_serving_form_dates();
		$choices = emerson_serving_role_choices();
		$bulk    = '<p class="emerson-serve-bulk">'
			. '<button type="button" data-emerson-serve-all="mark">Mark all</button> '
			. '<button type="button" data-emerson-serve-all="clear">Clear all</button>'
			. '</p>';

		/*
		 * Church Admin Premium 5.10+ ships a week calendar (tick = can't serve). Emerson
		 * keeps the classic Sunday checklist (tick = can serve) and swaps the calendar out.
		 */
		if ( str_contains( $output, 'ca-na-calendar' ) ) {
			$list = emerson_serving_list_markup( $shown, $can_serve, $choices, $saved_roles );
			$replaced = preg_replace(
				'#<p class="ca-na-help">.*?</script>#s',
				$list,
				$output,
				1
			);
			if ( is_string( $replaced ) && $replaced !== $output ) {
				return $replaced;
			}
			// Fallback if CA changes the help/script wrapper: drop the calendar block.
			$replaced = preg_replace(
				'#<div class="ca-na-scroll">.*?</div>\s*<p class="ca-na-key">.*?</p>\s*<style>.*?</style>\s*<script>.*?</script>#s',
				$list,
				$output,
				1
			);
			return is_string( $replaced ) ? $replaced : $output;
		}

		$output = preg_replace_callback(
			'#<input type="checkbox" name="dates\[\]"\s*(?:checked="checked"\s*)?value="(\d{4}-\d{2}-\d{2})" /> <label>#',
			static function ( array $m ) use ( $can_serve ): string {
				$id = 'can-serve-' . $m[1];
				return sprintf(
					'<input type="checkbox" name="can_serve[]" id="%1$s" value="%2$s"%3$s /> <label for="%1$s">',
					esc_attr( $id ),
					esc_attr( $m[1] ),
					in_array( $m[1], $can_serve, true ) ? ' checked="checked"' : ''
				);
			},
			$output
		);
		// Church Admin still prints every service (including orphan Mondays). When
		// the filter is on, drop dates it does not allow before role boxes are added.
		if ( emerson_monday_filter_enabled() ) {
			$output = preg_replace_callback(
				'#<div class="church-admin-form-group"><input type="checkbox" name="can_serve\[\]" id="can-serve-(\d{4}-\d{2}-\d{2})"[^>]*> <label for="can-serve-\1">.*?</label></div>#s',
				static function ( array $m ) use ( $shown ): string {
					return in_array( $m[1], $shown, true ) ? $m[0] : '';
				},
				$output
			) ?? $output;
		}
		if ( function_exists( 'emerson_sunday_exception' ) ) {
			foreach ( $shown as $serve_date ) {
				$ex = emerson_sunday_exception( $serve_date );
				if ( ! is_array( $ex ) ) {
					continue;
				}
				$mark = 'cancelled' === ( $ex['status'] ?? '' ) ? 'service cancelled' : ( 'moved' === ( $ex['status'] ?? '' ) ? 'moved' : '' );
				if ( '' === $mark ) {
					continue;
				}
				$output = preg_replace(
					'#(id="can-serve-' . preg_quote( $serve_date, '#' ) . '"[^>]*>.*?</label>)#s',
					'$1 <em>(' . $mark . ')</em>',
					$output,
					1
				);
			}
		}

		$output = preg_replace_callback(
			'#(<div class="church-admin-form-group"><input type="checkbox" name="can_serve\[\]" id="can-serve-(\d{4}-\d{2}-\d{2})"[^>]*> <label for="can-serve-\2">.*?</label>)#s',
			static function ( array $match ) use ( $choices, $saved_roles, $can_serve ): string {
				$date   = $match[2];
				$open   = in_array( $date, $can_serve, true );
				$picked = $saved_roles[ $date ] ?? array();
				$roles  = '<div class="emerson-serve-roles"' . ( $open ? '' : ' hidden' ) . '>';
				foreach ( $choices as $key => $label ) {
					$id = 'serve-role-' . $date . '-' . $key;
					$roles .= '<label class="emerson-serve-roles__item" for="' . esc_attr( $id ) . '">';
					$roles .= '<input type="checkbox" name="serve_roles[' . esc_attr( $date ) . '][]" id="' . esc_attr( $id ) . '" value="' . esc_attr( $key ) . '"';
					if ( in_array( $key, $picked, true ) ) {
						$roles .= ' checked="checked"';
					}
					if ( ! $open ) {
						$roles .= ' disabled="disabled"';
					}
					$roles .= '> ' . esc_html( $label ) . '</label>';
				}
				$roles .= '</div>';
				return $match[1] . $roles;
			},
			$output
		);

		$output = preg_replace( '#(<div class="church-admin-form-group"><input type="checkbox" name="can_serve\[\]")#', $bulk . '$1', $output, 1 );

		return $output;
	},
	12,
	2
);

// The logged-in person's dates replace "My schedule". Choosing another person does not change this list.
add_filter(
	'do_shortcode_tag',
	static function ( $output, $tag ) {
		if ( 'church_admin' !== $tag || ! is_string( $output ) || ! str_contains( $output, 'church-admin-my-rota' ) ) {
			return $output;
		}
		$person = emerson_serving_logged_in_person();
		if ( ! $person ) {
			return $output;
		}
		$summary = '<p class="emerson-serving-own-label"><strong>Your serving dates</strong> (always this login — Choose person does not change this block)</p>'
			. emerson_serving_summary_html( $person, true );
		$updated = preg_replace( '#<h2>\s*My schedule\s*</h2>#', $summary, $output, 1, $count );
		return $count ? $updated : $output;
	},
	13,
	2
);

/**
 * Church Admin → Serving sign-ups. Offers from the Members page, not rota assignments.
 */
function emerson_serving_signups_page(): void {
	if ( ! function_exists( 'emerson_schedule_can_view_roster' ) || ! emerson_schedule_can_view_roster() ) {
		wp_die( esc_html__( 'You do not have permission to view serving sign-ups.' ) );
	}
	$from  = current_time( 'Y-m-d' );
	$until = gmdate( 'Y-m-d', strtotime( $from . ' +' . EMERSON_SERVING_MONTHS . ' months' ) );
	$rows  = function_exists( 'emerson_schedule_service_requests' ) ? emerson_schedule_service_requests( $from, $until ) : array();
	ksort( $rows );

	echo '<div class="wrap"><h1>Serving sign-ups</h1>';
	echo '<p>People who ticked a Sunday on the Members page, and any positions they offered. This is not the rota. Assign someone on <strong>Church Admin → Schedule</strong>.</p>';
	if ( ! $rows ) {
		echo '<p>No one has signed up for an upcoming Sunday yet.</p></div>';
		return;
	}
	echo '<table class="widefat striped"><thead><tr><th>Sunday</th><th>Signed up</th></tr></thead><tbody>';
	foreach ( $rows as $ymd => $people ) {
		echo '<tr><td><strong>' . esc_html( mysql2date( 'l, F j, Y', $ymd ) ) . '</strong></td><td>';
		$lines = array();
		foreach ( $people as $person ) {
			$roles = $person['roles'] ?? array();
			$lines[] = esc_html( $person['name'] ) . ( $roles ? ': ' . esc_html( implode( ', ', $roles ) ) : ': No position chosen' );
		}
		echo implode( '<br>', $lines );
		echo '</td></tr>';
	}
	echo '</tbody></table></div>';
}

add_action(
	'admin_menu',
	static function (): void {
		add_submenu_page(
			'premium_church_admin',
			'Serving sign-ups',
			'Serving sign-ups',
			'read',
			'emerson-serving-signups',
			'emerson_serving_signups_page'
		);
		add_menu_page(
			'Emerson Monday Filter',
			'Emerson Monday Filter',
			'edit_pages',
			'emerson-monday-filter',
			'emerson_monday_filter_admin_page',
			'dashicons-calendar-alt',
			57.6
		);
	},
	20
);

/**
 * Save On/Off for Emerson Monday Filter. Returns a notice string, or null.
 */
function emerson_monday_filter_admin_save(): ?string {
	if ( ! current_user_can( 'edit_pages' ) || empty( $_POST['emerson_monday_filter_save'] ) ) {
		return null;
	}
	check_admin_referer( 'emerson_monday_filter_save' );
	$on = ! empty( $_POST['emerson_monday_filter_on'] );
	update_option( EMERSON_MONDAY_FILTER_OPTION, $on ? '1' : '0', false );
	if ( function_exists( 'emerson_serving_sync' ) ) {
		emerson_serving_sync();
	}
	return $on
		? 'Emerson Monday Filter is on. Members → Dates I can serve uses site-linked services only.'
		: 'Emerson Monday Filter is off. The form again follows every Church Admin service row (including orphans).';
}

/**
 * Admin screen for Emerson Monday Filter — toggle, status, orphans, dates in use.
 */
function emerson_monday_filter_admin_page(): void {
	if ( ! current_user_can( 'edit_pages' ) ) {
		wp_die( esc_html__( 'You do not have permission to view Emerson Monday Filter.' ) );
	}
	$notice      = emerson_monday_filter_admin_save();
	$enabled     = emerson_monday_filter_enabled();
	$frequencies = emerson_monday_filter();
	$form_dates  = emerson_serving_form_dates();
	$orphans     = emerson_monday_filter_orphan_services();

	echo '<div class="wrap"><h1>Emerson Monday Filter</h1>';
	if ( $notice ) {
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $notice ) . '</p></div>';
	}
	echo '<p>Keeps <strong>Members → Dates I can serve</strong> aligned with <strong>Sites &amp; Services</strong>. Church Admin can leave an orphan “Sunday Service” on Mondays (no site) in the database; that row never appears under Sites &amp; Services but used to double the checkbox list. The public calendar only marks Sundays, so about half of a member’s ticks looked missing.</p>';
	echo '<p><strong>When on:</strong> only site-linked service frequencies feed the form and the 6-month sync; any “Sunday Service” on weekly Monday (frequency <code>71</code>) is skipped; Monday checkboxes Church Admin still prints are stripped from the Members form.</p>';

	echo '<h2>On or off</h2>';
	echo '<div class="notice notice-warning inline"><p><strong>Leave this on</strong> unless you have fixed or removed the orphan Monday service in Church Admin, or you intentionally want Mondays on the Members form again. Turning it off can bring back “I ticked dates that do not show on the Sunday calendar.” Prefer adding a real Monday service with a site under Sites &amp; Services if you need Monday volunteers.</p></div>';
	echo '<form method="post" action="">';
	wp_nonce_field( 'emerson_monday_filter_save' );
	echo '<p><label><input type="checkbox" name="emerson_monday_filter_on" value="1"' . checked( $enabled, true, false ) . '> Emerson Monday Filter is <strong>on</strong></label></p>';
	echo '<p class="description">Unchecked = off (use every row in <code>church_admin_services</code>, same as Church Admin’s own list).</p>';
	echo '<p><button type="submit" class="button button-primary" name="emerson_monday_filter_save" value="1">Save</button></p>';
	echo '</form>';
	echo '<p>Status: <strong>' . ( $enabled ? 'On' : 'Off' ) . '</strong></p>';

	echo '<h2>Frequencies in use</h2>';
	if ( $frequencies ) {
		echo '<ul>';
		foreach ( $frequencies as $frequency ) {
			echo '<li><code>' . esc_html( (string) $frequency ) . '</code></li>';
		}
		echo '</ul>';
	} else {
		echo '<p>None — check that a service is linked to a site under Sites &amp; Services' . ( $enabled ? '' : ', or that services exist in Church Admin' ) . '.</p>';
	}

	echo '<h2>Dates on the Members form (' . count( $form_dates ) . ')</h2>';
	if ( $form_dates ) {
		echo '<ol>';
		foreach ( $form_dates as $ymd ) {
			echo '<li>' . esc_html( mysql2date( get_option( 'date_format' ), $ymd ) ) . ' <code>' . esc_html( $ymd ) . '</code></li>';
		}
		echo '</ol>';
	} else {
		echo '<p>No dates.</p>';
	}

	echo '<h2>Orphan services (hidden from Sites &amp; Services)</h2>';
	if ( $orphans ) {
		echo '<p>These rows have no site, so the Church Admin list hides them.' . ( $enabled ? ' Emerson ignores them for serving dates while the filter is on.' : ' The filter is off, so their frequencies may appear on Members again.' ) . ' Optional cleanup: back up the database, then delete the row in phpMyAdmin / SQL if you are sure nothing else needs it.</p>';
		echo '<table class="widefat striped"><thead><tr><th>ID</th><th>Name</th><th>Frequency</th><th>Day</th><th>Active</th></tr></thead><tbody>';
		foreach ( $orphans as $row ) {
			echo '<tr><td>' . (int) $row->service_id . '</td><td>' . esc_html( (string) $row->service_name ) . '</td><td><code>' . esc_html( (string) $row->service_frequency ) . '</code></td><td>' . esc_html( (string) ( $row->service_day ?? '' ) ) . '</td><td>' . ( (int) $row->active === 1 ? 'Yes' : 'No' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	} else {
		echo '<p>None found. The filter still guards the form if an orphan appears later (when on).</p>';
	}
	echo '</div>';
}

add_action(
	'admin_menu',
	static function (): void {
		if ( function_exists( 'emerson_schedule_can_view_roster' ) && emerson_schedule_can_view_roster() ) {
			return;
		}
		remove_submenu_page( 'premium_church_admin', 'emerson-serving-signups' );
	},
	99
);

add_action(
	'admin_bar_menu',
	static function ( $bar ): void {
		if ( ! $bar instanceof WP_Admin_Bar || ! function_exists( 'emerson_schedule_can_view_roster' ) || ! emerson_schedule_can_view_roster() ) {
			return;
		}
		$bar->add_node(
			array(
				'parent' => 'church_admin',
				'id'     => 'emerson-serving-signups',
				'title'  => 'Serving sign-ups',
				'href'   => admin_url( 'admin.php?page=emerson-serving-signups' ),
			)
		);
	},
	100
);

add_action(
	'admin_notices',
	static function (): void {
		if ( ! is_admin() || ! function_exists( 'emerson_schedule_can_view_roster' ) || ! emerson_schedule_can_view_roster() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'premium_church_admin' !== $page || ! empty( $_GET['section'] ) || ! empty( $_GET['task'] ) ) {
			return;
		}
		$url = admin_url( 'admin.php?page=emerson-serving-signups' );
		echo '<div class="notice notice-info"><p>Who has signed up to serve is not in Calendar or Schedule. Open <a href="' . esc_url( $url ) . '">Serving sign-ups</a>.</p></div>';
	}
);

// "Dates I can serve" is the same list, so the heading goes. The form below keeps #dates-unavailable.
add_filter(
	'the_content',
	static function ( $content ) {
		if ( ! is_string( $content ) || ( ! is_page( 32 ) && ! is_page( 'members' ) ) ) {
			return $content;
		}
		return (string) preg_replace( '#<h4[^>]*\bid="dates-unavailable"[^>]*>.*?</h4>#s', '', $content );
	},
	9
);
