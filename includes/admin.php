<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', function () {
	add_options_page( 'SIQ AI Chat', 'SIQ AI Chat', 'manage_options', 'siq-ai-chat', 'siqai_admin_page' );
} );

add_action( 'admin_init', function () {
	register_setting( 'siqai', 'siqai_settings', array( 'sanitize_callback' => 'siqai_sanitize' ) );
} );

function siqai_sanitize( $in ) {
	$old       = siqai_opts();
	$providers = siqai_providers();
	$provider  = isset( $in['provider'], $providers[ $in['provider'] ] ) ? $in['provider'] : 'openai';
	$key       = isset( $in['api_key'] ) ? trim( sanitize_text_field( $in['api_key'] ) ) : '';
	return array(
		'enabled'  => empty( $in['enabled'] ) ? 0 : 1,
		'provider' => $provider,
		'api_key'  => '' === $key ? $old['api_key'] : $key,
		'model'    => sanitize_text_field( $in['model'] ?? '' ),
		'base_url' => esc_url_raw( $in['base_url'] ?? '' ),
		'name'     => sanitize_text_field( $in['name'] ?? '' ),
		'phone'    => sanitize_text_field( $in['phone'] ?? '' ),
		'email'    => sanitize_email( $in['email'] ?? '' ),
		'greeting' => sanitize_text_field( $in['greeting'] ?? '' ),
		'per_hour' => max( 5, min( 500, (int) ( $in['per_hour'] ?? 30 ) ) ),
		'cap_usd'  => max( 0, min( 10000, round( (float) ( $in['cap_usd'] ?? 0 ), 2 ) ) ),
	);
}

add_action( 'admin_enqueue_scripts', function ( $hook ) {
	if ( 'settings_page_siq-ai-chat' !== $hook ) {
		return;
	}
	$base = plugin_dir_url( dirname( __FILE__ ) ) . 'assets/';
	wp_enqueue_style( 'siqai-admin', $base . 'admin.css', array(), SIQAI_VERSION );
	wp_enqueue_script( 'siqai-admin', $base . 'admin.js', array(), SIQAI_VERSION, true );
	wp_localize_script( 'siqai-admin', 'SIQAIADMIN', array(
		'ajax'  => admin_url( 'admin-ajax.php' ),
		'nonce' => wp_create_nonce( 'siqai_admin' ),
	) );
} );

/* ---------- the "Teach your bot" box ---------- */

// phpcs:disable WordPress.Security.NonceVerification.Missing -- every handler below calls siqai_ajax_guard() or check_admin_referer() first.

function siqai_ajax_guard() {
	check_ajax_referer( 'siqai_admin', 'nonce' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( array( 'message' => 'Not allowed.' ), 403 );
	}
}

add_action( 'wp_ajax_siqai_talk', function () {
	siqai_ajax_guard();
	$text = isset( $_POST['text'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['text'] ) ), 0, 600 ) : '';
	$mode = ( isset( $_POST['mode'] ) && 'teach' === $_POST['mode'] ) ? 'teach' : 'test';
	if ( '' === $text ) {
		wp_send_json_error( array( 'message' => 'Type something first.' ) );
	}
	if ( 'teach' === $mode ) {
		$reply = siqai_llm(
			'You turn a business owner\'s note into ONE clear, factual sentence for a customer service assistant to remember. Keep every number, price, day and time exactly as written. Do not add anything. Reply with only the sentence.',
			array( array( 'role' => 'user', 'text' => $text ) ),
			150
		);
	} else {
		$reply = siqai_llm( siqai_system_prompt( $text ), array( array( 'role' => 'user', 'text' => $text ) ) );
	}
	if ( is_wp_error( $reply ) ) {
		wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
	}
	wp_send_json_success( array( 'reply' => $reply, 'mode' => $mode ) );
} );

add_action( 'wp_ajax_siqai_test', function () {
	siqai_ajax_guard();
	$providers = siqai_providers();
	$provider  = ( isset( $_POST['provider'] ) && isset( $providers[ sanitize_key( wp_unslash( $_POST['provider'] ) ) ] ) ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : 'openai';
	$key       = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
	$model     = isset( $_POST['model'] ) ? sanitize_text_field( wp_unslash( $_POST['model'] ) ) : '';
	$base      = isset( $_POST['base_url'] ) ? esc_url_raw( wp_unslash( $_POST['base_url'] ) ) : '';
	add_filter( 'siqai_opts', function ( $o ) use ( $provider, $key, $model, $base ) {
		$o['provider'] = $provider;
		$o['model']    = $model;
		$o['base_url'] = $base;
		if ( '' !== $key ) {
			$o['api_key'] = $key;
		}
		return $o;
	} );
	$reply = siqai_llm( 'Reply with the single word OK.', array( array( 'role' => 'user', 'text' => 'Hello' ) ), 200 );
	if ( is_wp_error( $reply ) ) {
		wp_send_json_error( array( 'message' => $reply->get_error_message() ) );
	}
	wp_send_json_success( array( 'models' => siqai_list_models() ) );
} );

add_action( 'wp_ajax_siqai_dismiss_missed', function () {
	siqai_ajax_guard();
	$id   = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
	$list = get_option( 'siqai_missed', array() );
	if ( 'all' === $id ) {
		$list = array();
	} elseif ( is_array( $list ) && isset( $list[ $id ] ) ) {
		unset( $list[ $id ] );
	}
	update_option( 'siqai_missed', $list, false );
	wp_send_json_success();
} );

add_action( 'wp_ajax_siqai_save_fact', function () {
	siqai_ajax_guard();
	$fact  = isset( $_POST['fact'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['fact'] ) ), 0, 400 ) : '';
	$facts = siqai_facts();
	if ( '' === $fact ) {
		wp_send_json_error( array( 'message' => 'Nothing to save.' ) );
	}
	if ( count( $facts ) >= siqai_fact_limit() ) {
		wp_send_json_error( array( 'message' => 'The bot keeps up to ' . siqai_fact_limit() . ' facts. Delete one on the Knowledge tab to add another.' ) );
	}
	$facts[] = $fact;
	update_option( 'siqai_facts', $facts, false );
	wp_send_json_success( array( 'count' => count( $facts ) ) );
} );

add_action( 'wp_ajax_siqai_delete_fact', function () {
	siqai_ajax_guard();
	$i     = isset( $_POST['index'] ) ? (int) $_POST['index'] : -1;
	$facts = siqai_facts();
	if ( isset( $facts[ $i ] ) ) {
		unset( $facts[ $i ] );
		update_option( 'siqai_facts', array_values( $facts ), false );
	}
	wp_send_json_success();
} );

add_action( 'admin_post_siqai_reindex', function () {
	check_admin_referer( 'siqai_reindex' );
	if ( current_user_can( 'manage_options' ) ) {
		siqai_flush_chunks();
	}
	wp_safe_redirect( admin_url( 'options-general.php?page=siq-ai-chat&tab=knowledge&reindexed=1' ) );
	exit;
} );

// phpcs:enable WordPress.Security.NonceVerification.Missing

/* ---------- the settings screen ---------- */

function siqai_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$tabs = apply_filters( 'siqai_admin_tabs', array( 'setup' => 'Setup', 'teach' => 'Teach your bot', 'missed' => 'Missed questions', 'knowledge' => 'Knowledge', 'pro' => 'Pro' ) );
	$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'setup'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! isset( $tabs[ $tab ] ) ) {
		$tab = 'setup';
	}
	echo '<div class="wrap siqai-wrap"><h1>SIQ AI Chat</h1><nav class="nav-tab-wrapper">';
	foreach ( $tabs as $id => $label ) {
		printf(
			'<a class="nav-tab%s" href="%s">%s</a>',
			$id === $tab ? ' nav-tab-active' : '',
			esc_url( admin_url( 'options-general.php?page=siq-ai-chat&tab=' . $id ) ),
			esc_html( $label )
		);
	}
	echo '</nav>';
	$fn = 'siqai_tab_' . $tab;
	if ( function_exists( $fn ) ) {
		$fn();
	} else {
		do_action( 'siqai_admin_tab_' . $tab );
	}
	echo '</div>';
}

function siqai_tab_setup() {
	$o   = siqai_opts();
	$err = get_option( 'siqai_last_error' );
	?>
	<p>Adds a chat button to your site. It answers visitors using only your own pages, posts and the facts you teach it. You bring your own AI key, so the questions go from your site straight to the AI service you pick, and nothing goes through SIQ Technologies.</p>
	<?php if ( is_array( $err ) ) : ?>
		<div class="notice notice-warning inline"><p><strong>Last problem seen (<?php echo esc_html( human_time_diff( $err['time'] ) ); ?> ago):</strong> <?php echo esc_html( $err['message'] ); ?></p></div>
	<?php endif; ?>
		<?php $u = siqai_usage(); ?>
		<div class="siqai-usage"><strong>This month:</strong> <?php echo esc_html( number_format_i18n( (int) $u['calls'] ) ); ?> AI calls, about <strong><?php echo ( (float) $u['usd'] < 0.01 ) ? 'under USD 0.01' : 'USD ' . esc_html( number_format_i18n( (float) $u['usd'], 2 ) ); ?></strong> (an estimate; your AI service's own bill is what counts).<?php if ( (float) $o['cap_usd'] > 0 ) : ?> Limit: USD <?php echo esc_html( number_format_i18n( (float) $o['cap_usd'], 2 ) ); ?>.<?php endif; ?></div>
	<form method="post" action="options.php">
		<?php settings_fields( 'siqai' ); ?>
		<table class="form-table" role="presentation">
			<tr><th scope="row">Turn on the chat</th><td><label><input type="checkbox" name="siqai_settings[enabled]" value="1" <?php checked( $o['enabled'], 1 ); ?>> Show the chat button on my site</label></td></tr>
			<tr><th scope="row"><label for="siqai_provider">AI service</label></th><td>
				<select id="siqai_provider" name="siqai_settings[provider]">
					<?php foreach ( siqai_providers() as $id => $p ) : ?>
						<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $o['provider'], $id ); ?>><?php echo esc_html( $p['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description" id="siqai-prov-note">Questions are sent from your site to this service using your key. Check its price and privacy terms.</p></td></tr>
			<tr><th scope="row"><label for="siqai_key">API key</label></th><td>
				<input id="siqai_key" class="regular-text" type="password" autocomplete="new-password" name="siqai_settings[api_key]" value="" placeholder="<?php echo $o['api_key'] ? esc_attr( 'Saved, ends in ' . substr( $o['api_key'], -4 ) . '. Leave blank to keep it.' ) : 'Paste your key'; ?>">
				<p class="description">Stored on your site only. Create one in your AI service's dashboard and set a spending limit there.</p></td></tr>
			<tr><th scope="row"><label for="siqai_model">Model (optional)</label></th><td><input id="siqai_model" class="regular-text" type="text" list="siqai-models" name="siqai_settings[model]" value="<?php echo esc_attr( $o['model'] ); ?>" placeholder="Leave blank for the default"><datalist id="siqai-models"></datalist>
					<p><button type="button" class="button" id="siqai-test">Test connection</button> <span id="siqai-test-result" aria-live="polite"></span></p></td></tr>
			<tr><th scope="row"><label for="siqai_base">Service address (for "My own PC" and "Other")</label></th><td><input id="siqai_base" class="regular-text" type="url" name="siqai_settings[base_url]" value="<?php echo esc_attr( $o['base_url'] ); ?>" placeholder="https://example.com/v1">
					<p class="description">For "My own PC" leave this blank to use <code>http://localhost:11434/v1</code>, which only works when WordPress runs on the same computer as Ollama. A website on web hosting needs a public address for your PC, such as a secure tunnel.</p></td></tr>
			<tr><th scope="row"><label for="siqai_name">Business name</label></th><td><input id="siqai_name" class="regular-text" type="text" name="siqai_settings[name]" value="<?php echo esc_attr( $o['name'] ); ?>"></td></tr>
			<tr><th scope="row"><label for="siqai_phone">Phone (shown to visitors)</label></th><td><input id="siqai_phone" class="regular-text" type="text" name="siqai_settings[phone]" value="<?php echo esc_attr( $o['phone'] ); ?>"></td></tr>
			<tr><th scope="row"><label for="siqai_email">Email (shown to visitors)</label></th><td><input id="siqai_email" class="regular-text" type="email" name="siqai_settings[email]" value="<?php echo esc_attr( $o['email'] ); ?>"></td></tr>
			<tr><th scope="row"><label for="siqai_greeting">Greeting (optional)</label></th><td><input id="siqai_greeting" class="large-text" type="text" name="siqai_settings[greeting]" value="<?php echo esc_attr( $o['greeting'] ); ?>"></td></tr>
			<tr><th scope="row"><label for="siqai_rate">Questions per visitor per hour</label></th><td><input id="siqai_rate" type="number" min="5" max="500" name="siqai_settings[per_hour]" value="<?php echo esc_attr( $o['per_hour'] ); ?>"><p class="description">Protects your AI bill from one person asking hundreds of questions.</p></td></tr>
				<tr><th scope="row"><label for="siqai_cap">Monthly spending limit (USD)</label></th><td><input id="siqai_cap" type="number" min="0" step="0.5" name="siqai_settings[cap_usd]" value="<?php echo esc_attr( (float) $o['cap_usd'] ? $o['cap_usd'] : '' ); ?>" placeholder="No limit"><p class="description">When this month's estimate reaches the limit, the chat stops calling the AI service and shows your contact details instead. Leave blank for no limit. Still set a limit in your AI service's dashboard.</p></td></tr>
		</table>
		<?php submit_button(); ?>
	</form>
	<p class="description"><strong>Privacy:</strong> the chat never asks visitors for a name, email or phone number, removes any email address or phone number they type before sending, and tells them not to share personal details. The plugin stores no conversations.</p>
	<?php
}

function siqai_tab_teach() {
	$o = siqai_opts();
	if ( '' === trim( (string) $o['api_key'] ) && ! in_array( $o['provider'], array( 'custom', 'local' ), true ) ) {
		echo '<p>Save your AI key on the Setup tab first, then come back and talk to your bot here.</p>';
		return;
	}
	?>
	<p>Talk to your bot here. <strong>Test</strong> asks it a question exactly as a visitor would. <strong>Teach</strong> turns what you type into a fact the bot remembers, for example "We are closed on Sundays" or "Kids classes cost 45 dollars".</p>
	<div id="siqai-box" class="siqai-box">
		<div id="siqai-log" class="siqai-log" aria-live="polite"></div>
		<form id="siqai-form" class="siqai-form">
			<div class="siqai-modes">
				<label><input type="radio" name="siqai-mode" value="test" checked> Test the bot</label>
				<label><input type="radio" name="siqai-mode" value="teach"> Teach the bot</label>
			</div>
			<div class="siqai-row">
				<input id="siqai-input" type="text" maxlength="600" placeholder="Type here" autocomplete="off">
				<button type="submit" class="button button-primary">Send</button>
			</div>
		</form>
	</div>
	<?php
}

function siqai_tab_missed() {
	$list = get_option( 'siqai_missed', array() );
	$list = is_array( $list ) ? $list : array();
	uasort( $list, function ( $a, $b ) {
		return $b['n'] <=> $a['n'];
	} );
	?>
	<p>Questions visitors asked that the bot said it was not sure about. Teach it the answer once and it will know next time. Only the question text is kept, with emails and phone numbers already removed.</p>
	<?php if ( ! $list ) : ?>
		<p>None yet. Good news, or nobody has asked a question the bot could not answer.</p>
		<?php
		return;
	endif;
	?>
	<table class="widefat striped" id="siqai-missed">
		<thead><tr><th>Question</th><th>Times asked</th><th></th></tr></thead>
		<tbody>
		<?php foreach ( $list as $id => $m ) : ?>
			<tr>
				<td><?php echo esc_html( $m['q'] ); ?></td>
				<td><?php echo esc_html( (int) $m['n'] ); ?></td>
				<td><a class="button button-small" href="<?php echo esc_url( add_query_arg( array( 'page' => 'siq-ai-chat', 'tab' => 'teach', 'q' => rawurlencode( $m['q'] ) ), admin_url( 'options-general.php' ) ) ); ?>">Teach an answer</a>
				<button type="button" class="button-link button-link-delete" data-missed="<?php echo esc_attr( $id ); ?>">Dismiss</button></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<p><button type="button" class="button-link button-link-delete" data-missed="all">Clear the whole list</button></p>
	<?php
}

function siqai_tab_knowledge() {
	$facts  = siqai_facts();
	$chunks = siqai_chunks();
	$titles = array();
	foreach ( $chunks as $c ) {
		$titles[ $c['title'] ] = true;
	}
	if ( isset( $_GET['reindexed'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="notice notice-success inline"><p>Your pages were read again.</p></div>';
	}
	?>
	<h2>Facts you taught the bot (<?php echo esc_html( count( $facts ) . ' of ' . siqai_fact_limit() ); ?>)</h2>
	<?php if ( ! $facts ) : ?>
		<p>None yet. Use the Teach tab to add some.</p>
	<?php else : ?>
		<ul class="siqai-facts" id="siqai-facts">
			<?php foreach ( $facts as $i => $f ) : ?>
				<li><span><?php echo esc_html( $f ); ?></span> <button type="button" class="button-link button-link-delete" data-index="<?php echo esc_attr( $i ); ?>">Delete</button></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<h2>Your website</h2>
	<p>The bot reads <strong><?php echo esc_html( count( $titles ) ); ?></strong> published pages and posts (<?php echo esc_html( count( $chunks ) ); ?> pieces). It updates itself when you save a page.</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="siqai_reindex">
		<?php wp_nonce_field( 'siqai_reindex' ); ?>
		<?php submit_button( 'Read my pages again', 'secondary', 'submit', false ); ?>
	</form>
	<?php
}

function siqai_tab_pro() {
	?>
	<h2>SIQ AI Chat Pro</h2>
	<p>The free version is complete for a small site. Pro is for businesses that want more from the bot:</p>
	<ul class="ul-disc">
		<li>Upload PDFs and documents for the bot to learn from</li>
		<li>WooCommerce products and prices</li>
		<li>Leads: ask for a name and phone with a consent box and email them to you, stored on your own site</li>
		<li>Saved conversations and a "questions the bot could not answer" report</li>
	</ul>
	<p>Pro is a separate add-on you install next to this plugin. Details and pricing: <a href="https://siqtechnologies.net/assistant" target="_blank" rel="noopener">siqtechnologies.net/assistant</a>.</p>
	<?php
}
