<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function siqai_providers() {
	return array(
		'openai'    => array( 'label' => 'OpenAI', 'model' => 'gpt-4o-mini', 'url' => 'https://api.openai.com/v1', 'kind' => 'openai' ),
		'anthropic' => array( 'label' => 'Anthropic (Claude)', 'model' => 'claude-haiku-4-5', 'url' => 'https://api.anthropic.com/v1', 'kind' => 'anthropic' ),
		'gemini'    => array( 'label' => 'Google Gemini', 'model' => 'gemini-2.5-flash', 'url' => 'https://generativelanguage.googleapis.com/v1beta', 'kind' => 'gemini' ),
		'local'     => array( 'label' => 'My own PC (Ollama or LM Studio)', 'model' => 'llama3.2:3b', 'url' => 'http://localhost:11434/v1', 'kind' => 'openai' ),
		'groq'      => array( 'label' => 'Groq', 'model' => 'openai/gpt-oss-120b', 'url' => 'https://api.groq.com/openai/v1', 'kind' => 'openai' ),
		'custom'    => array( 'label' => 'Other (OpenAI compatible)', 'model' => '', 'url' => '', 'kind' => 'openai' ),
	);
}

/** Makes the conversation start with a user turn and alternate roles, as every provider requires. */
function siqai_normalise( $messages ) {
	$out = array();
	foreach ( $messages as $m ) {
		$role = ( 'user' === $m['role'] ) ? 'user' : 'assistant';
		$text = (string) $m['text'];
		if ( '' === $text ) {
			continue;
		}
		if ( ! $out && 'user' !== $role ) {
			continue;
		}
		if ( $out && $out[ count( $out ) - 1 ]['role'] === $role ) {
			$out[ count( $out ) - 1 ]['text'] .= "\n" . $text;
			continue;
		}
		$out[] = array( 'role' => $role, 'text' => $text );
	}
	return $out;
}

/**
 * Sends the conversation to the AI service the site owner chose, using the owner's own key.
 * Returns the reply text, or a WP_Error. Nothing goes to SIQ Technologies.
 */
function siqai_llm( $system, $messages, $max_tokens = 400 ) {
	$o         = siqai_opts();
	$providers = siqai_providers();
	$p         = isset( $providers[ $o['provider'] ] ) ? $providers[ $o['provider'] ] : $providers['openai'];
	$key       = trim( (string) $o['api_key'] );
	$model     = $o['model'] ? $o['model'] : $p['model'];
	$own       = in_array( $o['provider'], array( 'custom', 'local' ), true );
	$base      = untrailingslashit( ( $own && $o['base_url'] ) ? $o['base_url'] : ( 'custom' === $o['provider'] ? '' : $p['url'] ) );
	$msgs      = siqai_normalise( $messages );
	if ( ! $msgs || ! $model || ! $base ) {
		return new WP_Error( 'siqai_setup', 'The AI service is not set up yet.' );
	}
	if ( '' === $key && ! $own ) {
		return new WP_Error( 'siqai_nokey', 'No API key saved yet.' );
	}

	$headers = array( 'Content-Type' => 'application/json' );
	if ( 'anthropic' === $p['kind'] ) {
		$headers['x-api-key']         = $key;
		$headers['anthropic-version'] = '2023-06-01';
		$url                          = $base . '/messages';
		$body                         = array(
			'model'      => $model,
			'max_tokens' => $max_tokens,
			'system'     => $system,
			'messages'   => array_map( function ( $m ) {
				return array( 'role' => $m['role'], 'content' => $m['text'] );
			}, $msgs ),
		);
	} elseif ( 'gemini' === $p['kind'] ) {
		$headers['x-goog-api-key'] = $key;
		$url                       = $base . '/models/' . rawurlencode( $model ) . ':generateContent';
		$body                      = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => $system ) ) ),
			'contents'          => array_map( function ( $m ) {
				return array( 'role' => 'user' === $m['role'] ? 'user' : 'model', 'parts' => array( array( 'text' => $m['text'] ) ) );
			}, $msgs ),
			'generationConfig'  => array( 'maxOutputTokens' => $max_tokens, 'temperature' => 0.3 ),
		);
	} else {
		if ( '' !== $key ) {
			$headers['Authorization'] = 'Bearer ' . $key;
		}
		$url  = $base . '/chat/completions';
		$list = array( array( 'role' => 'system', 'content' => $system ) );
		foreach ( $msgs as $m ) {
			$list[] = array( 'role' => $m['role'], 'content' => $m['text'] );
		}
		$body = array( 'model' => $model, 'messages' => $list );
		if ( 'openai' === $o['provider'] ) {
			$body['max_completion_tokens'] = $max_tokens;
		} else {
			$body['max_tokens']  = $max_tokens;
			$body['temperature'] = 0.3;
			if ( 'groq' === $o['provider'] && false !== strpos( $model, 'gpt-oss' ) ) {
				$body['reasoning_effort'] = 'low';
			}
		}
	}

	$res = wp_remote_post( $url, array(
		'timeout' => 'local' === $o['provider'] ? 90 : 25,
		'headers' => $headers,
		'body'    => wp_json_encode( $body ),
	) );
	if ( is_wp_error( $res ) ) {
		$where = wp_parse_url( $url, PHP_URL_HOST );
		return new WP_Error( 'siqai_net', 'Could not reach ' . ( $where ? $where : 'the AI service' ) . '. Check the address, that the service or program is running, and that your website can reach it. (' . wp_strip_all_tags( $res->get_error_message() ) . ')' );
	}
	$code = (int) wp_remote_retrieve_response_code( $res );
	$data = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( $code < 200 || $code >= 300 ) {
		$msg = '';
		if ( is_array( $data ) ) {
			$msg = isset( $data['error']['message'] ) ? $data['error']['message'] : ( isset( $data['message'] ) ? $data['message'] : '' );
		}
		return new WP_Error( 'siqai_http', siqai_friendly_error( $code, wp_strip_all_tags( (string) $msg ) ) );
	}

	$text = '';
	if ( 'anthropic' === $p['kind'] ) {
		foreach ( (array) ( $data['content'] ?? array() ) as $part ) {
			if ( isset( $part['text'] ) ) {
				$text .= $part['text'];
			}
		}
	} elseif ( 'gemini' === $p['kind'] ) {
		foreach ( (array) ( $data['candidates'][0]['content']['parts'] ?? array() ) as $part ) {
			if ( isset( $part['text'] ) ) {
				$text .= $part['text'];
			}
		}
	} else {
		$text = (string) ( $data['choices'][0]['message']['content'] ?? '' );
	}
	$text = trim( wp_strip_all_tags( $text ) );
	if ( 'anthropic' === $p['kind'] ) {
		$tin  = (int) ( $data['usage']['input_tokens'] ?? 0 );
		$tout = (int) ( $data['usage']['output_tokens'] ?? 0 );
	} elseif ( 'gemini' === $p['kind'] ) {
		$tin  = (int) ( $data['usageMetadata']['promptTokenCount'] ?? 0 );
		$tout = (int) ( $data['usageMetadata']['candidatesTokenCount'] ?? 0 );
	} else {
		$tin  = (int) ( $data['usage']['prompt_tokens'] ?? 0 );
		$tout = (int) ( $data['usage']['completion_tokens'] ?? 0 );
	}
	siqai_record_usage( $o['provider'], $model, $tin, $tout );
	if ( '' === $text ) {
		return new WP_Error( 'siqai_empty', 'The AI service sent an empty answer.' );
	}
	return $text;
}

/** Rough price per million tokens in US dollars (input, output). Estimates only; the AI service's own bill is what counts. */
function siqai_price( $provider, $model ) {
	if ( 'local' === $provider ) {
		return array( 0, 0 );
	}
	$m = strtolower( (string) $model );
	if ( 'openai' === $provider ) {
		return false !== strpos( $m, 'mini' ) || false !== strpos( $m, 'nano' ) ? array( 0.15, 0.6 ) : array( 2.5, 10 );
	}
	if ( 'anthropic' === $provider ) {
		return false !== strpos( $m, 'haiku' ) ? array( 1, 5 ) : array( 3, 15 );
	}
	if ( 'gemini' === $provider ) {
		return false !== strpos( $m, 'pro' ) ? array( 1.25, 10 ) : array( 0.3, 2.5 );
	}
	if ( 'groq' === $provider ) {
		return array( 0.15, 0.75 );
	}
	return array( 1, 3 );
}

/** Adds one call to this month's usage counters. */
function siqai_record_usage( $provider, $model, $in, $out ) {
	$month = gmdate( 'Y-m' );
	$u     = get_option( 'siqai_usage', array() );
	if ( ! is_array( $u ) || ! isset( $u['month'] ) || $u['month'] !== $month ) {
		$u = array( 'month' => $month, 'calls' => 0, 'in' => 0, 'out' => 0, 'usd' => 0 );
	}
	list( $pi, $po ) = siqai_price( $provider, $model );
	$u['calls']     += 1;
	$u['in']        += (int) $in;
	$u['out']       += (int) $out;
	$u['usd']        = round( $u['usd'] + ( $in * $pi + $out * $po ) / 1000000, 6 );
	update_option( 'siqai_usage', $u, false );
}

/** This month's usage: calls, tokens and estimated dollars. */
function siqai_usage() {
	$u = get_option( 'siqai_usage', array() );
	if ( ! is_array( $u ) || ! isset( $u['month'] ) || gmdate( 'Y-m' ) !== $u['month'] ) {
		return array( 'month' => gmdate( 'Y-m' ), 'calls' => 0, 'in' => 0, 'out' => 0, 'usd' => 0 );
	}
	return $u;
}

/** True when the owner set a monthly limit and the estimate has reached it. */
function siqai_over_cap() {
	$o = siqai_opts();
	$c = (float) $o['cap_usd'];
	if ( $c <= 0 ) {
		return false;
	}
	$u = siqai_usage();
	return (float) $u['usd'] >= $c;
}

/** Turns a failed AI response into a sentence a shop owner understands. */
function siqai_friendly_error( $code, $msg ) {
	if ( 401 === $code || 403 === $code ) {
		return 'The AI service did not accept the key. Check that you pasted the whole key and that it belongs to this service.';
	}
	if ( 404 === $code ) {
		return 'The AI service did not find that model or address. Check the model name and the service address.';
	}
	if ( 429 === $code ) {
		return 'The AI service says you are out of credit or asking too fast. Check your balance and limits in its dashboard.';
	}
	if ( $code >= 500 ) {
		return 'The AI service is having trouble right now. Try again in a few minutes.';
	}
	return 'The AI service answered with an error (' . $code . '). ' . $msg;
}

/** Asks the AI service which models it offers. Returns an array of names, or an empty array. */
function siqai_list_models() {
	$o         = siqai_opts();
	$providers = siqai_providers();
	$p         = isset( $providers[ $o['provider'] ] ) ? $providers[ $o['provider'] ] : $providers['openai'];
	$own       = in_array( $o['provider'], array( 'custom', 'local' ), true );
	$base      = untrailingslashit( ( $own && $o['base_url'] ) ? $o['base_url'] : $p['url'] );
	$key       = trim( (string) $o['api_key'] );
	if ( ! $base ) {
		return array();
	}
	$headers = array();
	if ( 'anthropic' === $p['kind'] ) {
		$headers['x-api-key']         = $key;
		$headers['anthropic-version'] = '2023-06-01';
	} elseif ( 'gemini' === $p['kind'] ) {
		$headers['x-goog-api-key'] = $key;
	} elseif ( '' !== $key ) {
		$headers['Authorization'] = 'Bearer ' . $key;
	}
	$res = wp_remote_get( $base . '/models', array( 'timeout' => 12, 'headers' => $headers ) );
	if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
		return array();
	}
	$data  = json_decode( wp_remote_retrieve_body( $res ), true );
	$names = array();
	foreach ( (array) ( $data['data'] ?? $data['models'] ?? array() ) as $m ) {
		$n = is_array( $m ) ? ( $m['id'] ?? $m['name'] ?? '' ) : '';
		$n = preg_replace( '#^models/#', '', (string) $n );
		if ( '' !== $n ) {
			$names[] = $n;
		}
	}
	sort( $names );
	return array_slice( array_unique( $names ), 0, 200 );
}
