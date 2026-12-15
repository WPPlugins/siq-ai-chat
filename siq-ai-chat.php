<?php
/**
 * Plugin Name:       SIQ AI Chat
 * Plugin URI:        https://siqtechnologies.net/assistant
 * Description:       An AI chat assistant for your website that answers from your own content. Bring your own AI key (OpenAI, Claude, Gemini, Groq or any OpenAI compatible service) and teach the bot by simply talking to it.
 * Version:           2.1.2
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            SIQ Technologies
 * Author URI:        https://siqtechnologies.net
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       siq-ai-chat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SIQAI_VERSION', '2.1.2' );
define( 'SIQAI_DIR', plugin_dir_path( __FILE__ ) );
define( 'SIQAI_FREE_FACTS', 500 );

require_once SIQAI_DIR . 'includes/settings.php';
require_once SIQAI_DIR . 'includes/providers.php';
require_once SIQAI_DIR . 'includes/knowledge.php';
require_once SIQAI_DIR . 'includes/chat.php';
if ( is_admin() ) {
	require_once SIQAI_DIR . 'includes/admin.php';
}
