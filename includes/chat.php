<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'siq-ai-chat/v1', '/chat', array(
		'methods'             => 'POST',
		'permission_callback' => '__return_true',
		'callback'            => 'siqai_rest_chat',
	) );
} );

function siqai_visitor_hash() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	return md5( $ip . wp_salt() );
}

/** Reads the conversation sent by the browser: last 10 turns, 400 characters each, contact details removed. */
function siqai_clean_messages( $raw ) {
	$out = array();
	if ( ! is_array( $raw ) ) {
		return $out;
	}
	foreach ( array_slice( $raw, -10 ) as $m ) {
		if ( ! is_array( $m ) ) {
			continue;
		}
		$role  = ( isset( $m['role'] ) && 'user' === $m['role'] ) ? 'user' : 'bot';
		$text  = mb_substr( sanitize_text_field( isset( $m['text'] ) ? $m['text'] : '' ), 0, 400 );
		$out[] = array( 'role' => $role, 'text' => siqai_scrub( $text ) );
	}
	return $out;
}

function siqai_rest_chat( WP_REST_Request $req ) {
	$o = siqai_opts();
	if ( ! $o['enabled'] ) {
		return new WP_REST_Response( array( 'reply' => '' ), 404 );
	}
	$msgs = siqai_clean_messages( $req->get_param( 'messages' ) );
	if ( ! $msgs || 'user' !== $msgs[ count( $msgs ) - 1 ]['role'] ) {
		return new WP_REST_Response( array( 'reply' => '' ), 400 );
	}

	// Protects the owner's AI key from being used up by one visitor.
	$key  = 'siqai_rl_' . siqai_visitor_hash();
	$hits = (int) get_transient( $key );
	if ( $hits >= max( 5, (int) $o['per_hour'] ) ) {
		return new WP_REST_Response( array( 'reply' => 'Lots of questions right now. Please use the contact details on this site.' ), 200 );
	}
	set_transient( $key, $hits + 1, HOUR_IN_SECONDS );

	// The owner's monthly spending limit: stop calling the AI service and point visitors to the contact details.
	if ( siqai_over_cap() ) {
		return new WP_REST_Response( array( 'reply' => 'I cannot answer more questions right now. Please use the contact details on this site.' ), 200 );
	}

	$last   = $msgs[ count( $msgs ) - 1 ]['text'];
	$reply  = siqai_llm( siqai_system_prompt( $last ), $msgs );
	$failed = is_wp_error( $reply );
	if ( $failed ) {
		update_option( 'siqai_last_error', array( 'time' => time(), 'message' => $reply->get_error_message() ), false );
		$reply = 'Sorry, I cannot answer right now. Please use the contact details on this site.';
	}
	if ( ! $failed && preg_match( '/(not sure|do not know|don.t know|cannot say|can.t say)/i', $reply ) ) {
		siqai_log_missed( $last );
	}
	do_action( 'siqai_chat_done', $last, $reply, ! $failed );
	return new WP_REST_Response( array( 'reply' => $reply ), 200 );
}

add_action( 'wp_enqueue_scripts', function () {
	$o = siqai_opts();
	if ( ! $o['enabled'] || is_admin() ) {
		return;
	}
	$base = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/';
	wp_enqueue_style( 'siqai', $base . 'chat.css', array(), SIQAI_VERSION );
	wp_enqueue_script( 'siqai', $base . 'chat.js', array(), SIQAI_VERSION, true );
	wp_localize_script( 'siqai', 'SIQAI', apply_filters( 'siqai_widget_config', array(
		'url'      => esc_url_raw( rest_url( 'siq-ai-chat/v1/chat' ) ),
		'name'     => $o['name'],
		'greeting' => $o['greeting'] ? $o['greeting'] : 'Hi, welcome to ' . $o['name'] . '. How can I help you today?',
		'notice'   => 'Please do not type personal details. Your questions are sent to an AI service to write the answers.',
	) ) );
} );

/** Keeps a short list of questions the bot could not answer (text only, contact details already removed). */
function siqai_log_missed( $question ) {
	$q = trim( mb_substr( $question, 0, 200 ) );
	if ( '' === $q ) {
		return;
	}
	$list = get_option( 'siqai_missed', array() );
	$list = is_array( $list ) ? $list : array();
	$id   = md5( strtolower( $q ) );
	if ( isset( $list[ $id ] ) ) {
		$list[ $id ]['n']++;
		$list[ $id ]['t'] = time();
	} else {
		$list[ $id ] = array( 'q' => $q, 'n' => 1, 't' => time() );
	}
	if ( count( $list ) > 200 ) {
		uasort( $list, function ( $a, $b ) {
			return $b['t'] <=> $a['t'];
		} );
		$list = array_slice( $list, 0, 200, true );
	}
	update_option( 'siqai_missed', $list, false );
}
