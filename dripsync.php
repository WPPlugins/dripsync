<?php
/**
 * Plugin Name: DripSync - AI Image Sync
 * Plugin URI: https://dripsync.elytron.in
 * Description: Optional companion plugin for DripSync. Adds a fast native image-upload path and a one-click connect from your WooCommerce admin. (You can also connect to DripSync with no plugin at all.)
 * Version: 1.3.0
 * Author: Elytron Labs
 * Author URI: https://elytron.in
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dripsync
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 */

// No `Requires Plugins: woocommerce` header on purpose: the hard dependency
// block reads as "plugin doesn't work" anywhere WooCommerce isn't preinstalled
// (including the wp.org review sandbox). Instead the plugin activates on any
// site and walks the user to WooCommerce itself (notice + guided screen).

if (!defined('ABSPATH')) exit;

define('DRIPSYNC_VERSION', '1.3.0');

// Plugin location, resolved through WordPress functions (never hard-coded
// paths), so the plugin works from any plugins directory or symlink.
define('DRIPSYNC_PLUGIN_FILE', __FILE__);
define('DRIPSYNC_PLUGIN_URL', plugin_dir_url(__FILE__));
define('DRIPSYNC_PLUGIN_BASENAME', plugin_basename(__FILE__));

// DripSync hosted app URL. Defaults to production; overridable via the
// `dripsync_app_url` WP option for staging/dev installs.
define('DRIPSYNC_APP_URL', get_option('dripsync_app_url', 'https://dripsync.elytron.in'));

// Option keys
define('DRIPSYNC_OPT_CONNECTED',       'dripsync_connected');
define('DRIPSYNC_OPT_CONSUMER_KEY',    'dripsync_consumer_key');
define('DRIPSYNC_OPT_CONSUMER_SECRET', 'dripsync_consumer_secret');
define('DRIPSYNC_OPT_API_KEY_ID',      'dripsync_api_key_id');

// Translations for wp.org-hosted plugins are loaded automatically by WordPress
// (>= 4.6) from the plugin slug, so no manual load_plugin_textdomain() call is
// needed here.

// "Settings" link on the Plugins list row. The page lives under WooCommerce
// when it's active, under Settings otherwise (see dripsync_admin_menu).
add_filter('plugin_action_links_' . DRIPSYNC_PLUGIN_BASENAME, function ($links) {
    $url = dripsync_settings_url();
    array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'dripsync') . '</a>');
    return $links;
});

/* ------------------------------------------------------------------ */
/*  WooCommerce dependency: activate anywhere, guide - never block    */
/* ------------------------------------------------------------------ */

/**
 * Best next step toward a working WooCommerce, for the current user's caps:
 * install it, activate it, or ask an admin. Returns { url, label } or null.
 */
function dripsync_wc_setup_action() {
    if (class_exists('WooCommerce')) return null;

    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $installed = array_key_exists('woocommerce/woocommerce.php', get_plugins());
    if ($installed && current_user_can('activate_plugins')) {
        return array(
            'url'   => wp_nonce_url(self_admin_url('plugins.php?action=activate&plugin=woocommerce%2Fwoocommerce.php'), 'activate-plugin_woocommerce/woocommerce.php'),
            'label' => __('Activate WooCommerce', 'dripsync'),
        );
    }
    if (!$installed && current_user_can('install_plugins')) {
        return array(
            'url'   => wp_nonce_url(self_admin_url('update.php?action=install-plugin&plugin=woocommerce'), 'install-plugin_woocommerce'),
            'label' => __('Install WooCommerce', 'dripsync'),
        );
    }
    return null;
}

add_action('admin_init', 'dripsync_check_woocommerce');

function dripsync_check_woocommerce() {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', 'dripsync_wc_missing_notice');
    }
}

function dripsync_wc_missing_notice() {
    $action = dripsync_wc_setup_action();
    ?>
    <div class="notice notice-warning">
        <p>
            <strong>DripSync:</strong>
            <?php esc_html_e('DripSync syncs product images into WooCommerce, which is not active on this site yet.', 'dripsync'); ?>
            <?php if ($action): ?>
                <a href="<?php echo esc_url($action['url']); ?>"><?php echo esc_html($action['label']); ?></a>
            <?php else: ?>
                <?php esc_html_e('Ask a site administrator to install and activate WooCommerce.', 'dripsync'); ?>
            <?php endif; ?>
        </p>
    </div>
    <?php
}

/* ------------------------------------------------------------------ */
/*  WooCommerce HPOS compatibility declaration                        */
/* ------------------------------------------------------------------ */

add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            DRIPSYNC_PLUGIN_FILE,
            true
        );
    }
});

/* ------------------------------------------------------------------ */
/*  REST API: Media upload endpoint                                   */
/*  POST /wp-json/dripsync/v1/upload                                  */
/*  Authenticated via WC consumer key/secret (HTTP Basic auth).       */
/*  Accepts multipart form data with a 'file' field.                  */
/*  Returns { id, source_url, alt_text }.                             */
/* ------------------------------------------------------------------ */

add_action('rest_api_init', function () {
    register_rest_route('dripsync/v1', '/upload', array(
        'methods'             => 'POST',
        'callback'            => 'dripsync_handle_upload',
        'permission_callback' => 'dripsync_verify_wc_auth',
    ));
});

/**
 * Verify WC consumer key/secret from HTTP Basic auth header.
 */
function dripsync_verify_wc_auth(WP_REST_Request $request) {
    // The endpoint authenticates against WooCommerce API keys, so it cannot
    // exist meaningfully without WooCommerce.
    if (!class_exists('WooCommerce') || !function_exists('wc_api_hash')) {
        return new WP_Error('rest_unavailable', 'WooCommerce is not active on this site.', array('status' => 503));
    }

    $auth_header = $request->get_header('Authorization');
    if (!$auth_header || stripos($auth_header, 'Basic ') !== 0) {
        return new WP_Error('rest_forbidden', 'Missing authentication.', array('status' => 401));
    }

    // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decoding the HTTP Basic Authorization header (RFC 7617), not obfuscation.
    $decoded = base64_decode(substr($auth_header, 6));
    if (!$decoded || strpos($decoded, ':') === false) {
        return new WP_Error('rest_forbidden', 'Invalid authentication.', array('status' => 401));
    }

    list($consumer_key, $consumer_secret) = explode(':', $decoded, 2);

    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading WooCommerce's own api_keys table for live credential verification; no WC/WP API exists for it and credential lookups must not be cached.
    $key = $wpdb->get_row(
        $wpdb->prepare(
            "SELECT key_id, user_id, consumer_secret, permissions
             FROM {$wpdb->prefix}woocommerce_api_keys
             WHERE consumer_key = %s",
            wc_api_hash($consumer_key)
        )
    );

    if (!$key) {
        return new WP_Error('rest_forbidden', 'Invalid consumer key.', array('status' => 401));
    }

    if (!hash_equals($key->consumer_secret, $consumer_secret)) {
        return new WP_Error('rest_forbidden', 'Invalid consumer secret.', array('status' => 401));
    }

    if ($key->permissions === 'read') {
        return new WP_Error('rest_forbidden', 'Write permission required.', array('status' => 403));
    }

    // The key must also belong to a user allowed to create media. WooCommerce
    // API keys inherit nothing by themselves: without this check, any
    // write-capable WC key (e.g. one minted for an order-sync integration)
    // would become a media-upload credential.
    if (!$key->user_id || !user_can((int) $key->user_id, 'upload_files')) {
        return new WP_Error('rest_forbidden', 'The API key owner cannot upload media.', array('status' => 403));
    }

    $request->set_param('_dripsync_user_id', $key->user_id);
    return true;
}

/**
 * Handle image upload: receive file, create WP attachment, return media ID.
 */
function dripsync_handle_upload(WP_REST_Request $request) {
    $files = $request->get_file_params();
    if (empty($files['file'])) {
        return new WP_Error('no_file', 'No file provided.', array('status' => 400));
    }

    $file = $files['file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return new WP_Error('upload_error', 'File upload error: ' . $file['error'], array('status' => 400));
    }

    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';

    $upload = wp_handle_upload($file, array('test_form' => false));
    if (isset($upload['error'])) {
        return new WP_Error('upload_failed', $upload['error'], array('status' => 500));
    }

    $user_id  = $request->get_param('_dripsync_user_id') ?: get_current_user_id();
    $alt_text = sanitize_text_field($request->get_param('alt_text') ?: '');

    $attachment = array(
        'post_mime_type' => $upload['type'],
        'post_title'     => sanitize_file_name(pathinfo($file['name'], PATHINFO_FILENAME)),
        'post_content'   => '',
        'post_status'    => 'inherit',
        'post_author'    => $user_id,
    );

    $attach_id = wp_insert_attachment($attachment, $upload['file']);
    if (is_wp_error($attach_id)) {
        return $attach_id;
    }

    $metadata = wp_generate_attachment_metadata($attach_id, $upload['file']);
    wp_update_attachment_metadata($attach_id, $metadata);

    if ($alt_text) {
        update_post_meta($attach_id, '_wp_attachment_image_alt', $alt_text);
    }

    return array(
        'id'         => $attach_id,
        'source_url' => wp_get_attachment_url($attach_id),
        'alt_text'   => $alt_text,
    );
}

/* ------------------------------------------------------------------ */
/*  Admin menu                                                        */
/* ------------------------------------------------------------------ */

add_action('admin_menu', 'dripsync_admin_menu');

function dripsync_admin_menu() {
    if (class_exists('WooCommerce')) {
        $hook = add_submenu_page(
            'woocommerce',
            __('DripSync', 'dripsync'),
            __('DripSync', 'dripsync'),
            'manage_woocommerce',
            'dripsync',
            'dripsync_settings_page'
        );
    } else {
        // No WooCommerce menu to live under yet - park under Settings so the
        // plugin's Settings link still lands somewhere helpful.
        $hook = add_options_page(
            __('DripSync', 'dripsync'),
            __('DripSync', 'dripsync'),
            'manage_options',
            'dripsync',
            'dripsync_settings_page'
        );
    }
    // Load the branded stylesheet only on the DripSync settings page.
    add_action('admin_print_styles-' . $hook, 'dripsync_enqueue_admin_assets');
}

function dripsync_enqueue_admin_assets() {
    wp_enqueue_style(
        'dripsync-admin',
        DRIPSYNC_PLUGIN_URL . 'assets/dripsync-admin.css',
        array(),
        DRIPSYNC_VERSION
    );
}

/* ------------------------------------------------------------------ */
/*  Confirm connection callback — DripSync redirects back here        */
/* ------------------------------------------------------------------ */

add_action('admin_init', 'dripsync_check_callback');

function dripsync_check_callback() {
    // DripSync sends the browser back to wp-admin with ?dripsync_connected=1
    // after a successful handoff. The return URL was built by
    // dripsync_handle_connect() with a nonce for this user and action, so the
    // flag only flips for the admin who started the connection.
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only, to route the request; the nonce is verified below before anything changes.
    if (!isset($_GET['dripsync_connected'])) {
        return;
    }
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html__('Unauthorized', 'dripsync'));
    }
    check_admin_referer('dripsync_connected');

    if (sanitize_text_field(wp_unslash($_GET['dripsync_connected'])) === '1' && get_option(DRIPSYNC_OPT_API_KEY_ID)) {
        update_option(DRIPSYNC_OPT_CONNECTED, true);
    }
    wp_safe_redirect(dripsync_settings_url(array('connected' => '1')));
    exit;
}

/**
 * URL of the DripSync settings screen (under WooCommerce when it is active,
 * under Settings otherwise), with optional extra query args.
 */
function dripsync_settings_url($args = array()) {
    $base = class_exists('WooCommerce')
        ? admin_url('admin.php?page=dripsync')
        : admin_url('options-general.php?page=dripsync');
    return $args ? add_query_arg($args, $base) : $base;
}

/**
 * Whether DripSync's servers can reach this site over the internet.
 *
 * DripSync is a hosted service: after connecting it reads products and
 * uploads images through this store's REST API. Sites that only exist in the
 * visitor's browser (WordPress Playground) or on a private network
 * (localhost, *.local, private IPs) can never complete that handshake, so the
 * connect screen explains this instead of sending the user off-site to an
 * error. Hosts can override the answer with the
 * `dripsync_site_is_publicly_reachable` filter.
 */
function dripsync_site_is_publicly_reachable() {
    $host = strtolower((string) wp_parse_url(site_url(), PHP_URL_HOST));
    $path = (string) wp_parse_url(site_url(), PHP_URL_PATH);
    $reachable = true;

    if ($host === '' || strpos($path, '/scope:') === 0) {
        // WordPress Playground serves each sandbox under a /scope:<id>/ path.
        $reachable = false;
    } elseif (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
        $reachable = (bool) filter_var(trim($host, '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    } else {
        $private_suffixes = array('playground.wordpress.net', 'wpsandbox.wordpress.net', 'localhost', 'local', 'test', 'invalid', 'example', 'internal', 'lan', 'home.arpa');
        if (strpos($host, '.') === false) {
            $reachable = false;
        }
        foreach ($private_suffixes as $suffix) {
            if ($host === $suffix || substr($host, -strlen('.' . $suffix)) === '.' . $suffix) {
                $reachable = false;
                break;
            }
        }
    }

    return (bool) apply_filters('dripsync_site_is_publicly_reachable', $reachable, $host);
}

/**
 * Let wp_safe_redirect() send the browser to the DripSync app host (and only
 * that host) when finishing a connection.
 */
function dripsync_allow_app_redirect_host($hosts) {
    $app_host = wp_parse_url(DRIPSYNC_APP_URL, PHP_URL_HOST);
    if ($app_host) {
        $hosts[] = $app_host;
    }
    return $hosts;
}

/* ------------------------------------------------------------------ */
/*  Handle actions (connect / disconnect) via admin-post              */
/* ------------------------------------------------------------------ */

add_action('admin_post_dripsync_connect',    'dripsync_handle_connect');
add_action('admin_post_dripsync_disconnect', 'dripsync_handle_disconnect');

/**
 * Generate WC REST API keys and redirect to the DripSync web app.
 */
function dripsync_handle_connect() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html__('Unauthorized', 'dripsync'));
    }
    check_admin_referer('dripsync_connect');

    if (!class_exists('WooCommerce')) {
        wp_die(esc_html__('WooCommerce is not active.', 'dripsync'));
    }

    // Nothing to hand over if DripSync could never call this site back.
    if (!dripsync_site_is_publicly_reachable()) {
        wp_safe_redirect(dripsync_settings_url(array('error' => 'unreachable')));
        exit;
    }

    global $wpdb;

    // Generate key pair
    $consumer_key    = 'ck_' . wc_rand_hash();
    $consumer_secret = 'cs_' . wc_rand_hash();

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Inserting into WooCommerce's own api_keys table; no WC/WP API exists for programmatic key creation.
    $wpdb->insert(
        $wpdb->prefix . 'woocommerce_api_keys',
        array(
            'user_id'         => get_current_user_id(),
            'description'     => 'DripSync - AI Image Sync',
            'permissions'     => 'read_write',
            'consumer_key'    => wc_api_hash($consumer_key),
            'consumer_secret' => $consumer_secret,
            'truncated_key'   => substr($consumer_key, -7),
        ),
        array('%d', '%s', '%s', '%s', '%s', '%s')
    );

    $key_id = (int) $wpdb->insert_id;

    // Store keys but do NOT mark as connected yet.
    // Connection is confirmed when DripSync redirects back with ?dripsync_connected=1
    update_option(DRIPSYNC_OPT_CONNECTED,       false);
    update_option(DRIPSYNC_OPT_CONSUMER_KEY,    $consumer_key);
    update_option(DRIPSYNC_OPT_CONSUMER_SECRET, $consumer_secret);
    update_option(DRIPSYNC_OPT_API_KEY_ID,      $key_id);

    // Hand the credentials to DripSync SERVER-TO-SERVER (never in a browser
    // URL — v1.1.0 leaked them into browser history via GET params). DripSync
    // parks them behind a short-lived one-time state token and returns the
    // browser URL to continue on; only that opaque token travels via the
    // browser.
    $response = wp_remote_post(
        DRIPSYNC_APP_URL . '/wc/connect/plugin-handoff',
        array(
            'timeout' => 30,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array(
                'site_url'         => site_url(),
                'consumer_key'     => $consumer_key,
                'consumer_secret'  => $consumer_secret,
                'plugin_version'   => DRIPSYNC_VERSION,
                'admin_return_url' => add_query_arg(
                    array(
                        'dripsync_connected' => '1',
                        '_wpnonce'           => wp_create_nonce('dripsync_connected'),
                    ),
                    admin_url('admin.php?page=dripsync')
                ),
            )),
        )
    );

    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $body = is_wp_error($response) ? null : json_decode(wp_remote_retrieve_body($response), true);
    $return_url = (is_array($body) && !empty($body['return_url'])) ? $body['return_url'] : '';

    // Only follow a return URL that points at the DripSync app we posted to.
    if ($code !== 200 || strpos($return_url, DRIPSYNC_APP_URL . '/') !== 0) {
        // Roll back the just-created key so retries don't accumulate orphans.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deleting the plugin's own row from WooCommerce's api_keys table to revoke access; no WC/WP API exists for it.
        $wpdb->delete(
            $wpdb->prefix . 'woocommerce_api_keys',
            array('key_id' => $key_id),
            array('%d')
        );
        delete_option(DRIPSYNC_OPT_CONSUMER_KEY);
        delete_option(DRIPSYNC_OPT_CONSUMER_SECRET);
        delete_option(DRIPSYNC_OPT_API_KEY_ID);

        wp_safe_redirect(dripsync_settings_url(array('error' => 'connect_failed')));
        exit;
    }

    // Off-site hop to the DripSync app: allow exactly its host, nothing else.
    add_filter('allowed_redirect_hosts', 'dripsync_allow_app_redirect_host');
    wp_safe_redirect(esc_url_raw($return_url), 302, 'DripSync');
    exit;
}

/**
 * Remove the stored API key and clear connection state.
 */
function dripsync_handle_disconnect() {
    if (!current_user_can('manage_woocommerce')) {
        wp_die(esc_html__('Unauthorized', 'dripsync'));
    }
    check_admin_referer('dripsync_disconnect');

    global $wpdb;

    // Delete the WC API key row
    $key_id = (int) get_option(DRIPSYNC_OPT_API_KEY_ID, 0);
    if ($key_id) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deleting the plugin's own row from WooCommerce's api_keys table to revoke access; no WC/WP API exists for it.
        $wpdb->delete(
            $wpdb->prefix . 'woocommerce_api_keys',
            array('key_id' => $key_id),
            array('%d')
        );
    }

    // Clear options
    delete_option(DRIPSYNC_OPT_CONNECTED);
    delete_option(DRIPSYNC_OPT_CONSUMER_KEY);
    delete_option(DRIPSYNC_OPT_CONSUMER_SECRET);
    delete_option(DRIPSYNC_OPT_API_KEY_ID);

    wp_safe_redirect(dripsync_settings_url(array('disconnected' => '1')));
    exit;
}

/* ------------------------------------------------------------------ */
/*  Plugin deactivation: clean up API key and options                 */
/* ------------------------------------------------------------------ */

register_deactivation_hook(DRIPSYNC_PLUGIN_FILE, 'dripsync_deactivate');

function dripsync_deactivate() {
    global $wpdb;

    $key_id = (int) get_option(DRIPSYNC_OPT_API_KEY_ID, 0);
    if ($key_id) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deleting the plugin's own row from WooCommerce's api_keys table to revoke access; no WC/WP API exists for it.
        $wpdb->delete(
            $wpdb->prefix . 'woocommerce_api_keys',
            array('key_id' => $key_id),
            array('%d')
        );
    }

    delete_option(DRIPSYNC_OPT_CONNECTED);
    delete_option(DRIPSYNC_OPT_CONSUMER_KEY);
    delete_option(DRIPSYNC_OPT_CONSUMER_SECRET);
    delete_option(DRIPSYNC_OPT_API_KEY_ID);
}

/* ------------------------------------------------------------------ */
/*  Settings page                                                     */
/* ------------------------------------------------------------------ */

function dripsync_settings_page() {
    // Without WooCommerce there is nothing to connect yet - show a guided
    // setup step instead of the connect screen.
    if (!class_exists('WooCommerce')) {
        $logo   = DRIPSYNC_PLUGIN_URL . 'assets/dripsync-logo.png';
        $action = dripsync_wc_setup_action();
        ?>
        <div class="wrap dripsync-wrap">
            <div class="dripsync-card">
                <div class="dripsync-hero">
                    <img class="dripsync-logo" src="<?php echo esc_url($logo); ?>" alt="DripSync" width="74" height="74" />
                    <p class="dripsync-eyebrow"><?php esc_html_e('DripSync', 'dripsync'); ?></p>
                    <h1 class="dripsync-h1"><?php esc_html_e('One step first: WooCommerce', 'dripsync'); ?></h1>
                    <p class="dripsync-sub"><?php esc_html_e('DripSync matches images from your Google Drive to your WooCommerce products and syncs them into your store. That needs WooCommerce installed and active - then come back here to connect.', 'dripsync'); ?></p>
                </div>
                <div class="dripsync-body">
                    <?php if ($action): ?>
                        <a href="<?php echo esc_url($action['url']); ?>" class="dripsync-cta">
                            <?php echo esc_html($action['label']); ?>
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                        </a>
                    <?php else: ?>
                        <p class="dripsync-fine"><?php esc_html_e('Ask a site administrator to install and activate WooCommerce, then revisit this page.', 'dripsync'); ?></p>
                    <?php endif; ?>
                    <p class="dripsync-fine"><?php esc_html_e('Once WooCommerce is active, this page becomes the one-click connect to DripSync.', 'dripsync'); ?></p>
                </div>
            </div>
        </div>
        <?php
        return;
    }

    $is_connected   = (bool) get_option(DRIPSYNC_OPT_CONNECTED, false);
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flags from our own post-action redirects; used only to show a notice, no state change.
    $disconnected   = isset($_GET['disconnected']);
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display flag from our own post-action redirect; used only to show a notice, no state change.
    $error_flag     = isset($_GET['error']) ? sanitize_key(wp_unslash($_GET['error'])) : '';
    $connect_failed = $error_flag === 'connect_failed';
    $reachable      = dripsync_site_is_publicly_reachable();

    $logo  = DRIPSYNC_PLUGIN_URL . 'assets/dripsync-logo.png';
    $check = '<span class="dripsync-check"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg></span>';

    $features = array(
        array(
            __('AI-powered image matching', 'dripsync'),
            __('Automatically pairs your Drive images with the right products using visual and text analysis.', 'dripsync'),
        ),
        array(
            __('Google Drive sync', 'dripsync'),
            __('Connect any folder and keep images in sync as you add new files.', 'dripsync'),
        ),
        array(
            __('One-click push', 'dripsync'),
            __('Upload matched images straight into your WooCommerce products.', 'dripsync'),
        ),
        array(
            __('Hero image selection', 'dripsync'),
            __('AI picks the best product image for the primary position.', 'dripsync'),
        ),
    );
    ?>
    <div class="wrap dripsync-wrap">

        <?php if ($disconnected): ?>
            <div class="notice notice-info is-dismissible">
                <p><?php esc_html_e('DripSync has been disconnected from your store.', 'dripsync'); ?></p>
            </div>
        <?php endif; ?>

        <?php if ($connect_failed): ?>
            <div class="notice notice-error is-dismissible">
                <p><?php esc_html_e('Could not reach DripSync to complete the connection. Please check that your site can make outbound HTTPS requests and try again.', 'dripsync'); ?></p>
            </div>
        <?php endif; ?>

        <?php if (!$is_connected && !$reachable): ?>
            <!-- This site cannot be reached by DripSync's servers -->
            <div class="dripsync-card">
                <div class="dripsync-hero">
                    <img class="dripsync-logo" src="<?php echo esc_url($logo); ?>" alt="DripSync" width="74" height="74" />
                    <p class="dripsync-eyebrow"><?php esc_html_e('DripSync', 'dripsync'); ?></p>
                    <h1 class="dripsync-h1"><?php esc_html_e('Connect from a live store', 'dripsync'); ?></h1>
                    <p class="dripsync-sub"><?php
                        printf(
                            /* translators: %s: this site's host name, e.g. playground.wordpress.net or localhost. */
                            esc_html__('DripSync is a hosted service. After you connect, its servers read your products and upload matched images through your store\'s REST API, so the store must be reachable from the internet. This site (%s) runs only in your browser or on a private network, so DripSync cannot reach it.', 'dripsync'),
                            '<code>' . esc_html((string) wp_parse_url(site_url(), PHP_URL_HOST)) . '</code>'
                        );
                    ?></p>
                </div>
                <div class="dripsync-body">
                    <a href="<?php echo esc_url(DRIPSYNC_APP_URL); ?>" class="dripsync-cta" target="_blank" rel="noopener">
                        <?php esc_html_e('See how DripSync works', 'dripsync'); ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
                    </a>
                    <p class="dripsync-fine"><?php esc_html_e('To connect, install this plugin on a live WooCommerce store with a public address. Nothing has been sent to DripSync from this site.', 'dripsync'); ?></p>
                </div>
            </div>

        <?php elseif ($is_connected): ?>
            <!-- Connected state -->
            <div class="dripsync-card">
                <div class="dripsync-hero">
                    <img class="dripsync-logo" src="<?php echo esc_url($logo); ?>" alt="DripSync" width="74" height="74" />
                    <div class="dripsync-status">
                        <span class="dripsync-status-badge"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg></span>
                        <h2><?php esc_html_e('Connected', 'dripsync'); ?></h2>
                    </div>
                    <p class="dripsync-sub"><?php esc_html_e('Your store is connected to DripSync. Manage your image matching and sync from the DripSync dashboard.', 'dripsync'); ?></p>
                </div>
                <div class="dripsync-body">
                    <a href="<?php echo esc_url(DRIPSYNC_APP_URL . '/wc'); ?>" class="dripsync-cta" target="_blank" rel="noopener">
                        <?php esc_html_e('Open DripSync Dashboard', 'dripsync'); ?>
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 17 17 7M9 7h8v8"/></svg>
                    </a>

                    <hr class="dripsync-divider">

                    <div class="dripsync-disconnect">
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="dripsync_disconnect">
                            <?php wp_nonce_field('dripsync_disconnect'); ?>
                            <button type="submit" class="dripsync-link-danger" onclick="return confirm('<?php echo esc_js(__('Disconnect DripSync? The API keys will be revoked.', 'dripsync')); ?>');">
                                <?php esc_html_e('Disconnect DripSync', 'dripsync'); ?>
                            </button>
                            <p class="dripsync-fine"><?php esc_html_e('Disconnecting revokes the API keys used by DripSync. You can reconnect at any time.', 'dripsync'); ?></p>
                        </form>
                    </div>
                </div>
            </div>

        <?php else: ?>
            <!-- Not connected state -->
            <div class="dripsync-card">
                <div class="dripsync-hero">
                    <img class="dripsync-logo" src="<?php echo esc_url($logo); ?>" alt="DripSync" width="74" height="74" />
                    <p class="dripsync-eyebrow"><?php esc_html_e('DripSync', 'dripsync'); ?></p>
                    <h1 class="dripsync-h1"><?php
                        /* translators: %s is an emphasized phrase rendered in the brand accent colour. */
                        printf(esc_html__('Sync your product images with %s', 'dripsync'), '<em>' . esc_html__('AI', 'dripsync') . '</em>');
                    ?></h1>
                    <p class="dripsync-sub"><?php esc_html_e('DripSync matches product images from your Google Drive to the right WooCommerce products and syncs them for you. Connect your store to get started.', 'dripsync'); ?></p>
                    <span class="dripsync-pill"><?php esc_html_e('Free image audit + 25 product credits, no card required', 'dripsync'); ?></span>
                </div>
                <div class="dripsync-body">
                    <ul class="dripsync-features">
                        <?php foreach ($features as $f): ?>
                            <li>
                                <?php echo wp_kses($check, array('span' => array('class' => array()), 'svg' => array('viewbox' => array(), 'aria-hidden' => array()), 'path' => array('d' => array()))); ?>
                                <span>
                                    <span class="dripsync-feat-t"><?php echo esc_html($f[0]); ?></span>
                                    <span class="dripsync-feat-d"><?php echo esc_html($f[1]); ?></span>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="dripsync_connect">
                        <?php wp_nonce_field('dripsync_connect'); ?>
                        <button type="submit" class="dripsync-cta">
                            <?php esc_html_e('Connect Now', 'dripsync'); ?>
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg>
                        </button>
                    </form>
                    <p class="dripsync-fine"><?php esc_html_e('Connecting generates WooCommerce REST API keys and sends you to DripSync to finish setup. No plugin is required to connect, this just makes it a single click from your admin.', 'dripsync'); ?></p>
                </div>
            </div>
        <?php endif; ?>
    </div>
    <?php
}
