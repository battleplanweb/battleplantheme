<?php
/* Battle Plan Web Design — Site Pulse: Store Checkout Questions

/*--------------------------------------------------------------
Extra things a store needs to know from whoever checks out: "T-shirt size?",
"Any allergies?", "How did you hear about us?". An Extras feature — off until
switched on, and invisible everywhere while off.

WRITTEN ONCE, IN SETTINGS. Each question has a label, a kind of answer (a line,
a paragraph, a dropdown, a yes/no box), whether it must be answered, and which
checkouts ask it: every one, only those with a booking, or only those with a
product. Checkout shows them in an "Additional information" section between the
contact / delivery details and the order notes.

THE ANSWERS ARE A SNAPSHOT. They are stored on the order (orders.customer_answers,
JSON [ { q, a } ]) with the question as it was worded, so renaming or deleting a
question later never blanks out or rewords an old order. They show on the order
in Site Pulse and wp-admin, and in the staff "New order" email ({answers_block},
slotted in automatically when a saved template predates it).

The server decides which questions apply and re-checks the required ones; the
browser's checks only point at the empty box.

/*--------------------------------------------------------------
>>> TABLE OF CONTENTS:
----------------------------------------------------------------
# Switch & Library
# Checkout
# Reading the Record
# AJAX — Settings
--------------------------------------------------------------*/

if ( ! defined( 'ABSPATH' ) ) exit;


/*--------------------------------------------------------------
# Switch & Library
--------------------------------------------------------------*/

function sp_store_questions_on(): bool {
	return function_exists( 'sp_commerce_active' ) && sp_commerce_active() && sp_store_get_setting( 'feature_questions', '' ) === '1';
}

/** The kinds of answer a question can take. */
function sp_store_question_types(): array {
	return [ 'text' => 'Short answer', 'textarea' => 'Long answer', 'select' => 'Dropdown', 'checkbox' => 'Yes / no box' ];
}

/** Which checkouts ask a question. */
function sp_store_question_asks(): array {
	return [ 'all' => 'Every checkout', 'booking' => 'Only when the order has a booking', 'product' => 'Only when the order has a product' ];
}

/** Every question, in order: [ [ id, label, type, options[], required, ask ] ]. */
function sp_store_questions(): array {
	$raw = json_decode( sp_store_get_setting( 'questions', '' ), true );
	$out = [];
	foreach ( is_array( $raw ) ? $raw : [] as $q ) {
		$id = (int) ( $q['id'] ?? 0 );
		if ( ! $id || trim( (string) ( $q['label'] ?? '' ) ) === '' ) continue;
		$type = isset( sp_store_question_types()[ $q['type'] ?? '' ] ) ? $q['type'] : 'text';
		$out[] = [
			'id'       => $id,
			'label'    => (string) $q['label'],
			'type'     => $type,
			'options'  => array_values( array_filter( array_map( 'strval', (array) ( $q['options'] ?? [] ) ), 'strlen' ) ),
			'required' => ! empty( $q['required'] ),
			'ask'      => isset( sp_store_question_asks()[ $q['ask'] ?? '' ] ) ? $q['ask'] : 'all',
		];
	}
	return $out;
}

/** Save the whole set. New entries (id 0) get the next free id; ids never get reused. */
function sp_store_save_questions( array $list ): array {
	$have = array_column( sp_store_questions(), 'id' );
	$next = max( array_merge( [ 0, (int) sp_store_get_setting( 'questions_next_id', '0' ) ], $have ) ) + 1;
	$out  = [];
	foreach ( $list as $q ) {
		$label = trim( sanitize_text_field( (string) ( $q['label'] ?? '' ) ) );
		if ( $label === '' ) continue;
		$id   = (int) ( $q['id'] ?? 0 );
		if ( ! $id || ! in_array( $id, $have, true ) ) $id = $next++;
		$type = isset( sp_store_question_types()[ $q['type'] ?? '' ] ) ? $q['type'] : 'text';
		// Dropdown choices are typed one line or comma apart.
		$opts = $type === 'select'
			? array_values( array_unique( array_filter( array_map( static fn( $o ) => mb_substr( trim( sanitize_text_field( $o ) ), 0, 120 ), preg_split( '/[\r\n,]+/', (string) ( $q['options'] ?? '' ) ) ), 'strlen' ) ) )
			: [];
		if ( $type === 'select' && ! $opts ) $type = 'text';   // a dropdown with nothing in it is just a box
		$out[] = [
			'id'       => $id,
			'label'    => mb_substr( $label, 0, 200 ),
			'type'     => $type,
			'options'  => $opts,
			'required' => ! empty( $q['required'] ),
			'ask'      => isset( sp_store_question_asks()[ $q['ask'] ?? '' ] ) ? $q['ask'] : 'all',
		];
	}
	sp_store_set_setting( 'questions', wp_json_encode( $out ) );
	sp_store_set_setting( 'questions_next_id', (string) ( $next - 1 ) );
	return $out;
}


/*--------------------------------------------------------------
# Checkout
--------------------------------------------------------------*/

/** The questions a basket asks, in order. Empty when the feature is off. */
function sp_store_questions_for_lines( array $lines ): array {
	if ( ! sp_store_questions_on() ) return [];
	$has = [ 'booking' => false, 'product' => false ];
	foreach ( $lines as $line ) $has[ ( $line['kind'] ?? 'product' ) === 'booking' ? 'booking' : 'product' ] = true;
	return array_values( array_filter( sp_store_questions(), static fn( $q ) => $q['ask'] === 'all' || $has[ $q['ask'] ] ) );
}

/** The "Additional information" section of the checkout page, or '' when the basket asks nothing. */
function sp_store_questions_checkout_html( array $lines ): string {
	$list = sp_store_questions_for_lines( $lines );
	if ( ! $list ) return '';

	$out  = '<section class="store-checkout-section store-questions" data-store-questions>';
	$out .= '<h2>Additional information</h2>';
	foreach ( $list as $q ) {
		$id    = 'sp-co-q-' . (int) $q['id'];
		$req   = $q['required'] ? ' required' : '';
		$data  = ' data-store-q="' . (int) $q['id'] . '"' . ( $q['required'] ? ' data-store-q-req="1"' : '' );
		$label = $q['label'] . ( $q['required'] ? '' : ' (optional)' );

		if ( $q['type'] === 'checkbox' ) {
			$out .= '<label class="store-question-check"><input type="checkbox" id="' . esc_attr( $id ) . '" value="Yes"' . $data . $req . '> ' . esc_html( $q['label'] ) . '</label>';
		} elseif ( $q['type'] === 'select' ) {
			$opts = '<option value="">Choose&hellip;</option>';
			foreach ( $q['options'] as $o ) $opts .= '<option value="' . esc_attr( $o ) . '">' . esc_html( $o ) . '</option>';
			$out .= sp_store_field( $id, $label, 'user-question', 'select', '<select id="' . esc_attr( $id ) . '"' . $data . $req . '>' . $opts . '</select>' );
		} elseif ( $q['type'] === 'textarea' ) {
			$out .= sp_store_field( $id, $label, 'user-question', 'textarea', '<textarea id="' . esc_attr( $id ) . '" rows="3" maxlength="1000" placeholder=" "' . $data . $req . '></textarea>' );
		} else {
			$out .= sp_store_field( $id, $label, 'user-question', 'text', '<input type="text" id="' . esc_attr( $id ) . '" maxlength="300" placeholder=" "' . $data . $req . '>' );
		}
	}
	return $out . '</section>';
}

/**
 * Check what was posted against what the basket asks. Returns the answers as stored on the order
 * ([ { q, a } ], unanswered optional ones left out), or a WP_Error naming the first required gap.
 */
function sp_store_questions_check( array $lines, array $posted ) {
	$answers = [];
	foreach ( sp_store_questions_for_lines( $lines ) as $q ) {
		$raw = wp_unslash( (string) ( $posted[ $q['id'] ] ?? '' ) );
		$a   = $q['type'] === 'textarea' ? trim( sanitize_textarea_field( $raw ) ) : trim( sanitize_text_field( $raw ) );
		if ( $q['type'] === 'checkbox' ) $a = $a !== '' ? 'Yes' : '';
		if ( $q['type'] === 'select' && $a !== '' && ! in_array( $a, $q['options'], true ) ) $a = '';
		if ( $a === '' ) {
			if ( $q['required'] ) return new WP_Error( 'sp_store_q', $q['type'] === 'checkbox' ? 'Please tick "' . $q['label'] . '" to continue.' : 'Please answer "' . $q['label'] . '".' );
			continue;
		}
		$answers[] = [ 'q' => $q['label'], 'a' => mb_substr( $a, 0, $q['type'] === 'textarea' ? 1000 : 300 ) ];
	}
	return $answers;
}

/** Write the answers onto a just-created order. */
function sp_store_questions_record( int $order_id, array $answers ): void {
	if ( ! $order_id || ! $answers ) return;
	global $wpdb;
	$wpdb->update( sp_store_table( 'orders' ), [ 'customer_answers' => wp_json_encode( $answers ) ], [ 'id' => $order_id ] );
}


/*--------------------------------------------------------------
# Reading the Record
--------------------------------------------------------------*/

/** An order's answers: [ { q, a } ]. Read whether or not the feature is still on — it's the order's record. */
function sp_store_order_answers( array $order ): array {
	$list = json_decode( (string) ( $order['customer_answers'] ?? '' ), true );
	return array_values( array_filter( is_array( $list ) ? $list : [], static fn( $r ) => is_array( $r ) && isset( $r['q'], $r['a'] ) ) );
}

/** The {answers_block} email token: "Question: answer" per line, or nothing. */
function sp_store_answers_email_block( array $order ): string {
	$rows = sp_store_order_answers( $order );
	if ( ! $rows ) return '';
	$out = "Additional information:\n";
	foreach ( $rows as $r ) $out .= $r['q'] . ': ' . $r['a'] . "\n";
	return $out . "\n";
}


/*--------------------------------------------------------------
# AJAX — Settings
--------------------------------------------------------------*/

add_action( 'wp_ajax_site_pulse_store_questions', 'sp_store_ajax_questions' );
function sp_store_ajax_questions(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_store_settings' ) ) return;
	wp_send_json_success( [
		'on'        => sp_store_questions_on(),
		'questions' => sp_store_questions(),
		'types'     => sp_store_question_types(),
		'asks'      => sp_store_question_asks(),
	] );
}

add_action( 'wp_ajax_site_pulse_store_save_questions', 'sp_store_ajax_save_questions' );
function sp_store_ajax_save_questions(): void {
	check_ajax_referer( 'site_pulse_nonce', 'nonce' );
	if ( ! site_pulse_admin_check( 'manage_store_settings' ) ) return;
	$list = json_decode( wp_unslash( (string) ( $_POST['questions'] ?? '[]' ) ), true );
	sp_store_save_questions( is_array( $list ) ? $list : [] );
	wp_send_json_success( [ 'message' => 'Questions saved. Past orders keep the questions as they were asked.' ] );
}
