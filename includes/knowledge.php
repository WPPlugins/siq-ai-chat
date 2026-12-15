<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Splits the site's published pages and posts into small searchable pieces. Cached for a day. */
function siqai_chunks() {
	$cached = get_transient( 'siqai_chunks' );
	if ( is_array( $cached ) ) {
		return $cached;
	}
	$chunks = array();
	$posts  = get_posts( array(
		'post_type'      => array( 'page', 'post' ),
		'post_status'    => 'publish',
		'has_password'   => false,
		'posts_per_page' => 150,
		'orderby'        => 'menu_order title',
		'order'          => 'ASC',
	) );
	foreach ( $posts as $p ) {
		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( $p->post_content ) ) ) );
		if ( strlen( $text ) < 40 ) {
			continue;
		}
		$text = mb_substr( $text, 0, 12000 );
		for ( $i = 0, $n = mb_strlen( $text ); $i < $n; $i += 650 ) {
			$chunks[] = array( 'title' => $p->post_title, 'text' => mb_substr( $text, $i, 700 ) );
		}
	}
	// Add-ons can add their own pieces of knowledge here (documents, products).
	$chunks = apply_filters( 'siqai_chunks', $chunks );
	set_transient( 'siqai_chunks', $chunks, DAY_IN_SECONDS );
	return $chunks;
}

function siqai_flush_chunks() {
	delete_transient( 'siqai_chunks' );
}
add_action( 'save_post', 'siqai_flush_chunks' );
add_action( 'deleted_post', 'siqai_flush_chunks' );

function siqai_words( $text ) {
	static $stop = array( 'the', 'and', 'for', 'are', 'you', 'your', 'with', 'what', 'when', 'how', 'can', 'does', 'have', 'this', 'that', 'from', 'about', 'there', 'will', 'any', 'get', 'who', 'where', 'which', 'would', 'could', 'please' );
	$words = preg_split( '/[^a-z0-9]+/', strtolower( remove_accents( $text ) ), -1, PREG_SPLIT_NO_EMPTY );
	return array_values( array_unique( array_diff( array_filter( $words, function ( $w ) {
		return strlen( $w ) > 2;
	} ), $stop ) ) );
}

/** Picks the pieces of the site that best match the question, plus every fact the owner taught the bot. */
function siqai_retrieve( $question ) {
	$out = array();
	foreach ( siqai_facts() as $f ) {
		$out[] = 'FACT: ' . $f;
	}
	$terms = siqai_words( $question );
	$best  = array();
	foreach ( siqai_chunks() as $i => $c ) {
		$hay   = strtolower( remove_accents( $c['title'] . ' ' . $c['text'] ) );
		$score = 0;
		foreach ( $terms as $t ) {
			$score += substr_count( $hay, $t );
			if ( false !== strpos( strtolower( $c['title'] ), $t ) ) {
				$score += 3;
			}
		}
		if ( $score > 0 ) {
			$best[ $i ] = $score;
		}
	}
	arsort( $best );
	$chunks = siqai_chunks();
	foreach ( array_slice( array_keys( $best ), 0, 6 ) as $i ) {
		$out[] = '[' . $chunks[ $i ]['title'] . '] ' . $chunks[ $i ]['text'];
	}
	if ( ! $best && $chunks ) {
		foreach ( array_slice( $chunks, 0, 3 ) as $c ) {
			$out[] = '[' . $c['title'] . '] ' . $c['text'];
		}
	}
	return mb_substr( implode( "\n", $out ), 0, 7000 );
}
