<?php
/**
 * Plugin Name:  Simple Reset
 * Description:  Lightweight nuclear reset — wipes all content, uploads, plugins & themes while preserving administrator accounts.
 * Version:      1.0.0
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * Author:       LOFTNINE GmbH
 * Author URI:   https://www.loftnine.ch
 * License:      GPL-2.0-or-later
 * License URI:  https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:  simple-reset
 */

defined( 'ABSPATH' ) || exit;

/* ─────────────────────────────────────────────────────────────
 *  Admin menu — bottom of main sidebar (position 100)
 * ───────────────────────────────────────────────────────────── */
add_action( 'admin_menu', function () {
    add_menu_page(
        'Simple Reset',
        'Simple Reset',
        'manage_options',
        'simple-reset',
        'simple_reset_page',
        'dashicons-trash',
        100
    );
} );

/* ─────────────────────────────────────────────────────────────
 *  Handle the POST
 * ───────────────────────────────────────────────────────────── */
add_action( 'admin_init', function () {
    if ( empty( $_POST['simple_reset_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked below
        return;
    }
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Forbidden', 403 );
    }
    check_admin_referer( 'simple_reset_fire', 'simple_reset_nonce' );

    if ( sanitize_text_field( wp_unslash( $_POST['confirm'] ?? '' ) ) !== 'RESET' ) {
        set_transient( 'simple_reset_error', 'wrong_confirm', 30 );
        wp_safe_redirect( admin_url( 'admin.php?page=simple-reset' ) );
        exit;
    }

    simple_reset_execute();
} );

/* ─────────────────────────────────────────────────────────────
 *  The nuclear strike
 *
 *  Strategy: instead of dropping ALL tables (which requires
 *  install.php to rebuild WordPress — and many managed hosts
 *  remove that file), we keep the tables WordPress needs to
 *  boot and authenticate:
 *
 *    KEPT:     wp_users (admins only), wp_usermeta (admins only), wp_options
 *    EMPTIED:  wp_posts, wp_postmeta, wp_comments,
 *              wp_commentmeta, wp_terms, wp_termmeta,
 *              wp_term_taxonomy, wp_term_relationships, wp_links
 *    DROPPED:  everything else (plugin/theme custom tables)
 *
 *  The user can then log in with their existing credentials
 *  and see a clean WordPress dashboard.
 * ───────────────────────────────────────────────────────────── */
function simple_reset_execute(): void {
    global $wpdb;

    // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- necessary for large sites
    @set_time_limit( 0 );

    // ── Initialize WP_Filesystem for safe file operations ───────────────────
    if ( ! function_exists( 'WP_Filesystem' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    WP_Filesystem();
    global $wp_filesystem;

    // ── Capture values we'll need after DB changes ──────────────────────────
    $uploads_basedir = wp_upload_dir()['basedir'];
    $theme_root      = get_theme_root();
    $login_url       = wp_login_url();
    $this_dir        = realpath( plugin_dir_path( __FILE__ ) );
    $this_file       = realpath( __FILE__ );

    // ── Flush persistent object cache ───────────────────────────────────────
    wp_cache_flush();

    // ── Kill auth cookies while DB is alive ─────────────────────────────────
    wp_clear_auth_cookie();
    $past    = time() - YEAR_IN_SECONDS;
    $cookies = [ AUTH_COOKIE, SECURE_AUTH_COOKIE, LOGGED_IN_COOKIE ];
    $paths   = array_unique( [ '/', '/wp-admin', COOKIEPATH, SITECOOKIEPATH ] );
    $domains = array_unique( [ '', COOKIE_DOMAIN, '.' . $_SERVER['HTTP_HOST'], $_SERVER['HTTP_HOST'] ] );
    foreach ( $cookies as $c ) {
        foreach ( $paths as $p ) {
            foreach ( $domains as $d ) {
                setcookie( $c, '', $past, $p, $d, true, true );
            }
        }
    }

    // ── Core tables to keep (structure + data) ──────────────────────────────
    $keep_tables = [
        $wpdb->prefix . 'users',
        $wpdb->prefix . 'usermeta',
        $wpdb->prefix . 'options',
    ];

    // ── Content tables to empty (TRUNCATE — keep structure) ─────────────────
    $truncate_tables = [
        $wpdb->prefix . 'posts',
        $wpdb->prefix . 'postmeta',
        $wpdb->prefix . 'comments',
        $wpdb->prefix . 'commentmeta',
        $wpdb->prefix . 'terms',
        $wpdb->prefix . 'termmeta',
        $wpdb->prefix . 'term_taxonomy',
        $wpdb->prefix . 'term_relationships',
        $wpdb->prefix . 'links',
    ];

    // 1 ── Get all tables for this install ────────────────────────────────────
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- intentional: resetting the database
    $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' );

    $all_tables = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s',
            DB_NAME,
            $wpdb->esc_like( $wpdb->prefix ) . '%'
        )
    );

    // 2 ── Truncate content tables ───────────────────────────────────────────
    foreach ( $truncate_tables as $table ) {
        if ( in_array( $table, $all_tables, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from known safe list
            $wpdb->query( "TRUNCATE TABLE `{$table}`" );
        }
    }

    // 3 ── Drop custom tables (added by plugins/themes) ──────────────────────
    $protected = array_merge( $keep_tables, $truncate_tables );
    foreach ( $all_tables as $table ) {
        if ( ! in_array( $table, $protected, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from information_schema
            $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" );
        }
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' );

    // 4 ── Clean up wp_options ────────────────────────────────────────────────
    $default_themes = [
        'hello-elementor',
        'twentytwentyfive', 'twentytwentyfour', 'twentytwentythree',
        'twentytwentytwo',  'twentytwentyone',  'twentytwenty',
    ];
    $active_theme = '';
    foreach ( $default_themes as $theme_slug ) {
        if ( is_dir( $theme_root . '/' . $theme_slug ) ) {
            $active_theme = $theme_slug;
            break;
        }
    }

    $active = (array) get_option( 'active_plugins', [] );
    $keep_active = array_values( array_filter( $active, function ( $p ) {
        return strpos( $p, 'all-in-one-wp-migration' ) === 0;
    } ) );
    update_option( 'active_plugins', $keep_active );

    if ( $active_theme ) {
        update_option( 'template',   $active_theme );
        update_option( 'stylesheet', $active_theme );
    }

    update_option( 'sidebars_widgets', [ 'wp_inactive_widgets' => [] ] );

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bulk transient cleanup
    $wpdb->query(
        "DELETE FROM `{$wpdb->options}`
          WHERE option_name LIKE '\_transient\_%'
             OR option_name LIKE '\_site\_transient\_%'"
    );

    update_option( 'cron', [] );
    update_option( 'permalink_structure', '' );
    update_option( 'rewrite_rules', '' );

    // 5 ── Remove non-administrator users ───────────────────────────────────
    $cap_key   = $wpdb->prefix . 'capabilities';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $admin_ids = $wpdb->get_col( $wpdb->prepare(
        "SELECT user_id FROM `{$wpdb->usermeta}` WHERE meta_key = %s AND meta_value LIKE %s",
        $cap_key,
        '%\"administrator\"%'
    ) );

    if ( ! empty( $admin_ids ) ) {
        $admin_ids_int = array_map( 'absint', $admin_ids );
        $safe_ids      = implode( ',', $admin_ids_int );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- IDs are cast to int via absint()
        $wpdb->query( "DELETE FROM `{$wpdb->usermeta}` WHERE user_id NOT IN ({$safe_ids})" );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- IDs are cast to int via absint()
        $wpdb->query( "DELETE FROM `{$wpdb->users}` WHERE ID NOT IN ({$safe_ids})" );
    }

    // 6 ── Wipe uploads (keep folder) ────────────────────────────────────────
    simple_reset_rmdir( $wp_filesystem, $uploads_basedir, false );

    // 7 ── Remove plugins — keep this plugin + All-in-One WP Migration ───────
    foreach ( (array) glob( WP_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) as $dir ) {
        $slug = basename( $dir );
        if ( realpath( $dir ) === $this_dir )                       continue; // Simple Reset
        if ( strpos( $slug, 'all-in-one-wp-migration' ) === 0 )    continue; // AI1WM + extensions
        simple_reset_rmdir( $wp_filesystem, $dir );
    }
    foreach ( (array) glob( WP_PLUGIN_DIR . '/*.php' ) as $file ) {
        if ( realpath( $file ) !== $this_file ) {
            wp_delete_file( $file );
        }
    }

    // 8 ── Remove themes — keep one default ──────────────────────────────────
    $kept = false;
    foreach ( (array) glob( $theme_root . '/*', GLOB_ONLYDIR ) as $dir ) {
        $slug = basename( $dir );
        if ( ! $kept && in_array( $slug, $default_themes, true ) ) { $kept = true; continue; }
        simple_reset_rmdir( $wp_filesystem, $dir );
    }

    // 9 ── Reset .htaccess ───────────────────────────────────────────────────
    $htaccess_content =
        "# BEGIN WordPress\n" .
        "<IfModule mod_rewrite.c>\n" .
        "RewriteEngine On\n" .
        "RewriteBase /\n" .
        "RewriteRule ^index\\.php$ - [L]\n" .
        "RewriteCond %{REQUEST_FILENAME} !-f\n" .
        "RewriteCond %{REQUEST_FILENAME} !-d\n" .
        "RewriteRule . /index.php [L]\n" .
        "</IfModule>\n" .
        "# END WordPress\n";
    // phpcs:ignore PluginCheck.CodeAnalysis.WriteFile.ABSPATHDetected -- resetting .htaccess is intentional
    $wp_filesystem->put_contents( ABSPATH . '.htaccess', $htaccess_content, FS_CHMOD_FILE );

    // 10 ── Serve the confirmation page ──────────────────────────────────────
    while ( ob_get_level() ) {
        ob_end_clean();
    }
    header( 'Content-Type: text/html; charset=utf-8' );
    header( 'Cache-Control: no-store, no-cache, must-revalidate' );

    // phpcs:disable
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reset Complete — Simple Reset</title>
<style>
  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    min-height: 100vh;
    display: flex; align-items: center; justify-content: center;
    background: #f4f4f5;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    padding: 24px;
  }
  .card {
    background: #fff; border: 1px solid #e0e0e0; border-radius: 12px;
    padding: 44px 48px; max-width: 520px; width: 100%;
    text-align: center; box-shadow: 0 4px 24px rgba(0,0,0,.08);
  }
  .icon {
    width: 64px; height: 64px; background: #FF2244; border-radius: 16px;
    display: flex; align-items: center; justify-content: center; margin: 0 auto 20px;
  }
  .icon svg { width: 32px; height: 32px; }
  h1  { font-size: 22px; font-weight: 700; color: #111; margin-bottom: 8px; }
  .lead { font-size: 14px; color: #777; line-height: 1.6; margin-bottom: 24px; }
  .checklist {
    list-style: none; text-align: left; background: #f9f9f9;
    border: 1px solid #eee; border-radius: 8px;
    padding: 16px 20px; margin-bottom: 28px; font-size: 13px; color: #555;
  }
  .checklist li { padding: 4px 0; }
  .checklist li::before { content: "\2713 "; color: #22bb66; font-weight: 700; }
  .btn {
    display: inline-block; background: #FF2244; color: #fff;
    font-size: 15px; font-weight: 700; padding: 13px 32px;
    border-radius: 8px; text-decoration: none; letter-spacing: .4px;
    transition: background .15s;
  }
  .btn:hover { background: #e01535; }
  .hint { margin-top: 14px; font-size: 12px; color: #bbb; }
  .brand { margin-top: 28px; font-size: 11px; color: #ddd; letter-spacing: .3px; }
  .brand a { color: #FF2244; text-decoration: none; }
  .brand a:hover { text-decoration: underline; }
</style>
</head>
<body>
<div class="card">
  <div class="icon">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none">
      <circle cx="10" cy="10" r="9"   stroke="white" stroke-width="1.8"/>
      <circle cx="10" cy="10" r="4"   stroke="white" stroke-width="1.8"/>
      <circle cx="10" cy="10" r="1.8" fill="white"/>
      <path d="M10 1 V4.5 M10 15.5 V19 M1 10 H4.5 M15.5 10 H19"
            stroke="white" stroke-width="1.8" stroke-linecap="round"/>
    </svg>
  </div>
  <h1>Reset complete.</h1>
  <p class="lead">Administrator accounts are intact — log in and start fresh.</p>
  <ul class="checklist">
    <li>All posts, pages &amp; media deleted</li>
    <li>All comments deleted</li>
    <li>Uploads wiped</li>
    <li>Non-administrator users removed</li>
    <li>Plugins removed (All-in-One WP Migration &amp; backups kept)</li>
    <li>Themes removed (Hello Elementor or default kept)</li>
    <li>Administrator accounts preserved</li>
  </ul>
  <a class="btn" href="<?php echo esc_url( $login_url ); ?>">
    Log In to WordPress
  </a>
  <p class="hint">Use your existing username and password.</p>
  <p class="brand">Simple Reset by <a href="https://www.loftnine.ch" target="_blank" rel="noopener noreferrer">LOFTNINE GmbH</a></p>
</div>
<script>
  var s = 5;
  var el = document.querySelector('.hint');
  el.textContent = 'Redirecting to login in ' + s + '\u2026';
  setInterval(function(){
    if(--s <= 0) window.location.href = <?php echo wp_json_encode( $login_url ); ?>;
    else el.textContent = 'Redirecting to login in ' + s + '\u2026';
  }, 1000);
</script>
</body>
</html>
    <?php
    // phpcs:enable
    exit;
}

/* ─────────────────────────────────────────────────────────────
 *  Recursive directory removal via WP_Filesystem
 * ───────────────────────────────────────────────────────────── */
function simple_reset_rmdir( WP_Filesystem_Base $fs, string $path, bool $remove_root = true ): void {
    if ( ! $fs->exists( $path ) ) {
        return;
    }

    if ( $fs->is_file( $path ) ) {
        $fs->delete( $path );
        return;
    }

    $fs->delete( $path, true );

    if ( ! $remove_root ) {
        wp_mkdir_p( $path );
    }
}

/* ─────────────────────────────────────────────────────────────
 *  Admin page
 * ───────────────────────────────────────────────────────────── */
function simple_reset_page(): void {
    $error = get_transient( 'simple_reset_error' );
    delete_transient( 'simple_reset_error' );
    ?>
    <style>
        .sr-wrap *, .sr-wrap *::before, .sr-wrap *::after { box-sizing: border-box; }
        .sr-wrap { max-width: 580px; margin: 48px auto 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        .sr-card { background: #fff; border: 1px solid #e0e0e0; border-radius: 10px; padding: 36px 40px 32px; box-shadow: 0 4px 20px rgba(0,0,0,.07); }
        .sr-header { display: flex; align-items: center; gap: 14px; margin-bottom: 6px; }
        .sr-icon { width: 42px; height: 42px; background: #FF2244; border-radius: 10px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .sr-icon svg { width: 22px; height: 22px; }
        .sr-title { font-size: 22px; font-weight: 700; color: #111; margin: 0; }
        .sr-sub { color: #888; font-size: 13px; margin: 2px 0 28px 56px; }
        .sr-danger { background: #fff5f6; border: 1px solid #ffd0d6; border-left: 4px solid #FF2244; border-radius: 6px; padding: 15px 18px; margin-bottom: 28px; }
        .sr-danger strong { color: #FF2244; display: block; margin-bottom: 8px; font-size: 12px; text-transform: uppercase; letter-spacing: .5px; }
        .sr-danger ul { margin: 0; padding: 0 0 0 18px; }
        .sr-danger li { margin-bottom: 5px; color: #555; font-size: 13.5px; }
        .sr-danger li em { color: #999; font-style: normal; }
        .sr-danger p { margin: 10px 0 0; font-size: 12.5px; color: #cc0022; font-weight: 600; }
        .sr-error-notice { background: #fff0f2; border: 1px solid #ffb3bd; border-radius: 6px; padding: 10px 14px; margin-bottom: 18px; color: #cc0022; font-size: 13px; }
        .sr-label { display: block; font-weight: 600; font-size: 13px; color: #444; margin-bottom: 7px; }
        .sr-label code { background: #f4f4f4; padding: 2px 6px; border-radius: 4px; font-size: 12px; color: #FF2244; }
        .sr-input { width: 100%; padding: 10px 13px; font-size: 15px; border: 2px solid #ddd; border-radius: 7px; transition: border-color .15s; color: #111; letter-spacing: .5px; }
        .sr-input:focus { border-color: #FF2244; outline: none; }
        .sr-btn { display: block; width: 100%; padding: 13px; font-size: 15px; font-weight: 700; letter-spacing: .8px; text-transform: uppercase; border: none; border-radius: 7px; cursor: pointer; margin-top: 14px; transition: background .15s, transform .1s; }
        .sr-btn[disabled] { background: #ebebeb; color: #bbb; cursor: not-allowed; }
        .sr-btn:not([disabled]) { background: #FF2244; color: #fff; }
        .sr-btn:not([disabled]):hover  { background: #e01535; }
        .sr-btn:not([disabled]):active { transform: scale(.98); }
        .sr-footer { display: flex; justify-content: space-between; align-items: center; margin-top: 22px; padding-top: 16px; border-top: 1px solid #f0f0f0; }
        .sr-footer-hint { font-size: 11.5px; color: #bbb; }
        .sr-brand { font-size: 11.5px; color: #ccc; font-weight: 500; letter-spacing: .3px; }
        .sr-brand a { color: #FF2244; text-decoration: none; }
        .sr-brand a:hover { text-decoration: underline; }
    </style>

    <div class="sr-wrap">
        <div class="sr-card">
            <div class="sr-header">
                <div class="sr-icon">
                    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none">
                        <circle cx="10" cy="10" r="9"   stroke="white" stroke-width="1.8"/>
                        <circle cx="10" cy="10" r="4"   stroke="white" stroke-width="1.8"/>
                        <circle cx="10" cy="10" r="1.8" fill="white"/>
                        <path d="M10 1 V4.5 M10 15.5 V19 M1 10 H4.5 M15.5 10 H19"
                              stroke="white" stroke-width="1.8" stroke-linecap="round"/>
                    </svg>
                </div>
                <h1 class="sr-title">Simple Reset</h1>
            </div>
            <p class="sr-sub">Nuclear reset for your WordPress installation.</p>

            <?php if ( $error === 'wrong_confirm' ) : ?>
                <div class="sr-error-notice">Type exactly <strong>RESET</strong> (all caps) to confirm.</div>
            <?php endif; ?>

            <div class="sr-danger">
                <strong>Permanently deleted on detonation</strong>
                <ul>
                    <li>All posts, pages, custom post types &amp; revisions</li>
                    <li>All comments</li>
                    <li>All categories, tags &amp; custom taxonomies</li>
                    <li>All media &amp; uploads in <code>/wp-content/uploads/</code></li>
                    <li>All non-administrator user accounts</li>
                    <li>All plugins <em>(except Simple Reset &amp; All-in-One WP Migration)</em></li>
                    <li>All themes <em>(Hello Elementor or a default Twenty* theme is kept)</em></li>
                    <li>All plugin/theme database tables</li>
                </ul>
                <p style="color: #22aa55; margin-top: 14px;">Administrator accounts, All-in-One WP Migration &amp; its backups are preserved.</p>
                <p>This cannot be undone.</p>
            </div>

            <form method="post">
                <?php wp_nonce_field( 'simple_reset_fire', 'simple_reset_nonce' ); ?>
                <input type="hidden" name="simple_reset_action" value="1">
                <label class="sr-label" for="sr-confirm">
                    Type <code>RESET</code> to arm the detonator:
                </label>
                <input class="sr-input" type="text" id="sr-confirm" name="confirm"
                       autocomplete="off" spellcheck="false" placeholder="RESET">
                <button class="sr-btn" type="submit" id="sr-btn" disabled>
                    Detonate
                </button>
            </form>

            <div class="sr-footer">
                <span class="sr-footer-hint">Admins, AI1WM backups &amp; wp-config.php preserved.</span>
                <span class="sr-brand">by <a href="https://www.loftnine.ch" target="_blank" rel="noopener noreferrer">LOFTNINE GmbH</a></span>
            </div>
        </div>
    </div>

    <script>
    ( function () {
        var input = document.getElementById( 'sr-confirm' );
        var btn   = document.getElementById( 'sr-btn' );
        input.addEventListener( 'input', function () {
            btn.disabled = this.value.trim() !== 'RESET';
        });
        input.closest( 'form' ).addEventListener( 'submit', function ( e ) {
            if ( ! window.confirm( 'FINAL WARNING\n\nPermanently erase all content, uploads, non-admin users, plugins, and themes?\n\nAdministrator accounts will be kept. This cannot be undone.' ) ) {
                e.preventDefault();
            }
        });
    } )();
    </script>
    <?php
}
