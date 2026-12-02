<?php
/**
 * Plugin Name: wecom – מאגר ידע פנימי
 * Description: פלטפורמת הידע לנציגי שירות ותמיכה של wecom. מוסיף תבנית עמוד "wecom – מאגר ידע" ושומר את הספרייה, סל המיחזור והיסטוריית הגרסאות במסד הנתונים של WordPress.
 * Version:     1.7.1
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: wecom-kb
 */

defined( 'ABSPATH' ) || exit;

define( 'WECOM_KB_VERSION', '1.7.1' );
define( 'WECOM_KB_FILE', __FILE__ );
define( 'WECOM_KB_DIR', plugin_dir_path( __FILE__ ) );
define( 'WECOM_KB_URL', plugin_dir_url( __FILE__ ) );
define( 'WECOM_KB_TEMPLATE', 'wecom-kb-app' );

require_once WECOM_KB_DIR . 'includes/class-store.php';
require_once WECOM_KB_DIR . 'includes/class-sanitizer.php';
require_once WECOM_KB_DIR . 'includes/class-rest.php';
require_once WECOM_KB_DIR . 'includes/class-admin.php';
require_once WECOM_KB_DIR . 'includes/class-importer.php';

/**
 * Capability needed to open the knowledge base (agents).
 * Filter `wecom_kb_view_cap` to tighten it, e.g. to a custom role.
 */
function wecom_kb_view_cap() {
	return apply_filters( 'wecom_kb_view_cap', 'read' );
}

/**
 * Capability needed to create, edit, delete and restore items.
 * Users without it get a read-only version of the app.
 */
function wecom_kb_edit_cap() {
	return apply_filters( 'wecom_kb_edit_cap', 'edit_posts' );
}

/**
 * Permissions by role (Tools → wecom מאגר ידע → הרשאות).
 * Every signed-in user can read everything. Per role, an administrator chooses
 * "עריכה" (create, edit, approve) or "צפייה" (read only). A role not set on the
 * screen yet follows its WordPress capability: it edits if it can edit posts.
 * Administrators (manage_options) always have full access.
 */
const WECOM_KB_ROLE_OPTION = 'wecom_kb_role_access';

function wecom_kb_role_access( $role_name ) {
	$saved = get_option( WECOM_KB_ROLE_OPTION, array() );
	if ( is_array( $saved ) && isset( $saved[ $role_name ] ) && in_array( $saved[ $role_name ], array( 'read', 'edit' ), true ) ) {
		return $saved[ $role_name ];
	}
	$role = get_role( $role_name );
	return ( $role && $role->has_cap( wecom_kb_edit_cap() ) ) ? 'edit' : 'read';
}

function wecom_kb_can_edit( $user = null ) {
	$user = $user ? $user : wp_get_current_user();
	if ( ! $user || ! $user->exists() ) {
		return false;
	}
	if ( user_can( $user, 'manage_options' ) ) {
		return true;
	}
	foreach ( (array) $user->roles as $role_name ) {
		if ( 'edit' === wecom_kb_role_access( $role_name ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Temporary bridge (Tools → wecom מאגר ידע → "גישה זמנית מהרשת הפנימית").
 * When an administrator switches it on, a visitor who is NOT signed in can read the
 * knowledge base, read-only and published items only, but only from an internal
 * network address (office / VPN). Meant for times when the Microsoft sign-in is
 * down. Off by default; nothing is saved or edited by guests.
 * The address is the connection's own (REMOTE_ADDR); forwarded headers are not
 * trusted, because a visitor can set them.
 */
const WECOM_KB_GUEST_OPTION = 'wecom_kb_guest_internal';

function wecom_kb_guest_ranges() {
	return apply_filters( 'wecom_kb_guest_ranges', array( '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16' ) );
}

function wecom_kb_ip_in_range( $ip, $cidr ) {
	list( $net, $bits ) = array_pad( explode( '/', $cidr ), 2, '32' );
	$ip_long  = ip2long( $ip );
	$net_long = ip2long( $net );
	$bits     = (int) $bits;
	if ( false === $ip_long || false === $net_long || $bits < 0 || $bits > 32 ) {
		return false;
	}
	$mask = 0 === $bits ? 0 : ( -1 << ( 32 - $bits ) ) & 0xFFFFFFFF;
	return ( $ip_long & $mask ) === ( $net_long & $mask );
}

function wecom_kb_client_is_internal() {
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
		return false;
	}
	foreach ( wecom_kb_guest_ranges() as $cidr ) {
		if ( wecom_kb_ip_in_range( $ip, $cidr ) ) {
			return true;
		}
	}
	return false;
}

/** A visitor who is not signed in, allowed in by the temporary bridge. */
function wecom_kb_is_guest() {
	return ! is_user_logged_in() && (bool) get_option( WECOM_KB_GUEST_OPTION ) && wecom_kb_client_is_internal();
}

/** Whoever may read the knowledge base: signed-in users with the view capability, or a bridge guest. */
function wecom_kb_can_view() {
	return current_user_can( wecom_kb_view_cap() ) || wecom_kb_is_guest();
}

register_activation_hook( __FILE__, 'wecom_kb_activate' );
function wecom_kb_activate() {
	Wecom_KB_Store::install();

	// Create the app page once so the plugin works right after activation.
	$page_id = (int) get_option( 'wecom_kb_page_id' );
	if ( ! $page_id || ! get_post( $page_id ) ) {
		$page_id = wp_insert_post(
			array(
				'post_title'  => 'מאגר ידע',
				'post_name'   => 'kb',
				'post_status' => 'publish',
				'post_type'   => 'page',
			)
		);
		if ( $page_id && ! is_wp_error( $page_id ) ) {
			update_post_meta( $page_id, '_wp_page_template', WECOM_KB_TEMPLATE );
			update_option( 'wecom_kb_page_id', $page_id );
		}
	}
}

add_action( 'plugins_loaded', array( 'Wecom_KB_Store', 'maybe_upgrade' ) );
add_action( 'rest_api_init', array( 'Wecom_KB_Rest', 'register_routes' ) );
add_action( 'rest_api_init', array( 'Wecom_KB_Importer', 'register_routes' ) );
Wecom_KB_Admin::init();

// ── Page template ───────────────────────────────────────────────────────────
// Any page can be turned into the knowledge base by picking this template.
// The app is rendered full-screen, without the theme's header/footer.

add_filter( 'theme_page_templates', function ( $templates ) {
	$templates[ WECOM_KB_TEMPLATE ] = 'wecom – מאגר ידע (מסך מלא)';
	return $templates;
} );

add_filter( 'template_include', function ( $template ) {
	if ( is_singular( 'page' ) && get_page_template_slug() === WECOM_KB_TEMPLATE ) {
		return WECOM_KB_DIR . 'templates/app.php';
	}
	return $template;
}, 99 );

// ── Readable addresses ──────────────────────────────────────────────────────
// Every address under the knowledge base page (/kb/O-50-sim-activation,
// /kb/topic/no-mobile-data, /kb/tracking …) opens that same page; the app reads
// the rest of the address and shows the item. Needs pretty permalinks; with
// plain permalinks the app keeps using #item=… addresses.

add_filter( 'query_vars', function ( $vars ) {
	$vars[] = 'wecom_kb_path';
	return $vars;
} );

add_action( 'init', 'wecom_kb_add_rewrite_rules' );
function wecom_kb_add_rewrite_rules() {
	$page_id = (int) get_option( 'wecom_kb_page_id' );
	if ( ! $page_id || 'publish' !== get_post_status( $page_id ) ) {
		return;
	}
	$uri = get_page_uri( $page_id );
	if ( ! $uri ) {
		return;
	}
	add_rewrite_rule(
		'^' . preg_quote( $uri, '#' ) . '/(.+?)/?$',
		'index.php?page_id=' . $page_id . '&wecom_kb_path=$matches[1]',
		'top'
	);
	// Refresh WordPress's stored rules once when the plugin version or the page's address changes.
	$signature = WECOM_KB_VERSION . '|' . $page_id . '|' . $uri;
	if ( get_option( 'wecom_kb_rewrite_signature' ) !== $signature ) {
		flush_rewrite_rules( false );
		update_option( 'wecom_kb_rewrite_signature', $signature );
	}
}

// WordPress would "correct" /kb/O-50-sim-activation back to /kb/; keep the address as typed.
add_filter( 'redirect_canonical', function ( $redirect_url ) {
	return get_query_var( 'wecom_kb_path' ) ? false : $redirect_url;
} );

// The page itself is published (the template sends logged-out visitors to
// the login screen and holds no content of its own); keep it out of the
// public sitemap.
add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $post_type ) {
	if ( 'page' === $post_type ) {
		$args['meta_query']   = isset( $args['meta_query'] ) ? $args['meta_query'] : array();
		$args['meta_query'][] = array(
			'relation' => 'OR',
			array(
				'key'     => '_wp_page_template',
				'value'   => WECOM_KB_TEMPLATE,
				'compare' => '!=',
			),
			array(
				'key'     => '_wp_page_template',
				'compare' => 'NOT EXISTS',
			),
		);
	}
	return $args;
}, 10, 2 );

/**
 * Everything the front-end needs on first paint, inlined into the page so
 * the existing synchronous start-up code keeps working unchanged.
 */
function wecom_kb_boot_data() {
	$current = Wecom_KB_Store::current();
	$user    = wp_get_current_user();

	return array(
		'restUrl'   => esc_url_raw( rest_url( 'wecom-kb/v1/' ) ),
		'nonce'     => wp_create_nonce( 'wp_rest' ),
		'canEdit'   => wecom_kb_can_edit(),
		// Source-document conversion is available (an API key is configured).
		'canImport' => wecom_kb_can_edit() && current_user_can( 'upload_files' ) && Wecom_KB_Importer::enabled(),
		'user'      => array(
			'id'   => $user->ID,
			'name' => $user->display_name,
		),
		'version'   => $current ? (int) $current['id'] : 0,
		'library'   => $current ? $current['data'] : null,
		// Guests (temporary bridge) don't see the version history: it names editors.
		'history'   => wecom_kb_is_guest() ? array() : Wecom_KB_Store::history_list(),
		'guest'     => wecom_kb_is_guest(),
		'logoutUrl' => wp_logout_url( get_permalink() ),
		// The knowledge base page's address; the app builds readable item addresses under it.
		'baseUrl'   => get_permalink( get_queried_object_id() ),
	);
}

function wecom_kb_asset_url( $file ) {
	$path = WECOM_KB_DIR . 'assets/' . $file;
	$ver  = file_exists( $path ) ? filemtime( $path ) : WECOM_KB_VERSION;
	return WECOM_KB_URL . 'assets/' . $file . '?ver=' . $ver;
}
