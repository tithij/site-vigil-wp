<?php
/**
 * CMS Plugin Connector v2 — authenticated, scoped, read-only client of the
 * get-site-summary Edge Function, reached via the connect handshake
 * (create-connect-session / exchange-connect-code). No self-check, no
 * ping/visit history stored here — Cloudflare originates every check, this
 * plugin only displays a cached summary.
 *
 * Settings-screen markup/styling follows site-vigil-wp-settings-v2.html
 * (the shared connector-contract mockup) — keep in lockstep with the Joomla
 * port when either changes.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Site_Vigil_Connector {

    const API_BASE = 'https://phypjtigarnygtfvsseh.supabase.co/functions/v1';
    const APP_URL   = 'https://app.site-vigil.com';
    const TERMS_URL   = 'https://docs.site-vigil.com/terms';
    const PRIVACY_URL = 'https://docs.site-vigil.com/privacy';

    const TOKEN_OPTION      = 'site_vigil_plugin_token';
    const WEBSITE_ID_OPTION = 'site_vigil_website_id';
    const SUMMARY_TRANSIENT = 'site_vigil_summary_cache';
    // The backend has no rate limit of its own — this TTL is the only thing
    // controlling call frequency, so it's set to a value that keeps polling
    // light without making the widget feel stale.
    const SUMMARY_TTL       = 240; // seconds

    public static function init() {
        add_action( 'admin_post_site_vigil_connect_callback', [ __CLASS__, 'handle_redirect_callback' ] );
        add_action( 'admin_post_site_vigil_connect_manual', [ __CLASS__, 'handle_manual_code' ] );
        add_action( 'admin_post_site_vigil_disconnect', [ __CLASS__, 'handle_disconnect' ] );
        add_action( 'admin_post_site_vigil_refresh_summary', [ __CLASS__, 'handle_refresh' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
        add_action( 'wp_dashboard_setup', [ __CLASS__, 'register_dashboard_widget' ] );
    }

    /** Only the two screens that show the connector need these. */
    public static function enqueue_assets( $hook_suffix ) {
        if ( ! in_array( $hook_suffix, [ 'settings_page_site-vigil', 'index.php' ], true ) ) {
            return;
        }
        $base = plugin_dir_url( __DIR__ ) . 'assets/';
        wp_enqueue_style( 'site-vigil-admin', $base . 'admin.css', [], SITE_VIGIL_VERSION );
        wp_enqueue_script( 'site-vigil-admin', $base . 'admin.js', [], SITE_VIGIL_VERSION, true );
    }

    public static function is_connected() {
        return (bool) get_option( self::TOKEN_OPTION, '' );
    }

    private static function callback_url() {
        return admin_url( 'admin-post.php?action=site_vigil_connect_callback' );
    }

    public static function connect_url() {
        // CSRF/account-linking guard: the redirect callback below is a real
        // off-site browser redirect, so it can't use check_admin_referer()
        // like the manual/disconnect/refresh actions do. Without this, a
        // crafted admin_post.php?...&code=<attacker-owned-code> link would
        // silently re-pair this site to the attacker's Site Vigil account —
        // the `code` alone doesn't prove the callback followed a real
        // connect_url() click by this admin. This state value does.
        $state = wp_generate_password( 32, false );
        set_transient( 'site_vigil_connect_state', $state, 5 * MINUTE_IN_SECONDS );

        $params = [
            'return_url'     => self::callback_url(),
            'site_url'       => home_url( '/' ),
            'plugin'         => 'wordpress',
            'plugin_version' => SITE_VIGIL_VERSION,
            'state'          => $state,
        ];
        return self::APP_URL . '/connect?' . http_build_query( $params );
    }

    /** Redirect-flow callback — the dashboard's /connect page sends the browser here with ?code=&state=. */
    public static function handle_redirect_callback() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Forbidden', 403 );
        }

        $expected_state = get_transient( 'site_vigil_connect_state' );
        delete_transient( 'site_vigil_connect_state' );
        $state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';

        if ( '' === $state || ! is_string( $expected_state ) || '' === $expected_state || ! hash_equals( $expected_state, $state ) ) {
            set_transient( 'site_vigil_connect_error', 'Connect request expired or could not be verified — click "Connect automatically" again.', 60 );
            wp_safe_redirect( admin_url( 'options-general.php?page=site-vigil' ) );
            exit;
        }

        $code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
        self::exchange_and_store( $code );
        wp_safe_redirect( admin_url( 'options-general.php?page=site-vigil' ) );
        exit;
    }

    /**
     * "Connect manually" form submit (spec §3a) — a single pairing-code
     * field. The Tracking ID is never typed by hand: exchange_and_store()
     * populates it from the bundled exchange-connect-code response, so a
     * separate Tracking ID input would just be a value the user watches get
     * silently overwritten.
     */
    public static function handle_manual_code() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Forbidden', 403 );
        }
        check_admin_referer( 'site_vigil_connect_manual' );

        $code = isset( $_POST['site_vigil_pairing_code'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['site_vigil_pairing_code'] ) ) ) : '';
        self::exchange_and_store( $code );

        wp_safe_redirect( admin_url( 'options-general.php?page=site-vigil' ) );
        exit;
    }

    private static function exchange_and_store( $code ) {
        $code = trim( $code );
        if ( '' === $code ) {
            set_transient( 'site_vigil_connect_error', 'No pairing code was provided.', 60 );
            return;
        }

        $response = wp_remote_post(
            self::API_BASE . '/exchange-connect-code',
            [
                'timeout' => 15,
                'headers' => [ 'Content-Type' => 'application/json' ],
                'body'    => wp_json_encode( [ 'code' => $code ] ),
            ]
        );

        if ( is_wp_error( $response ) ) {
            set_transient( 'site_vigil_connect_error', 'Could not reach Site Vigil: ' . $response->get_error_message(), 60 );
            return;
        }

        $status = wp_remote_retrieve_response_code( $response );
        $body   = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 !== $status || empty( $body['plugin_token'] ) ) {
            $message = isset( $body['error'] ) ? $body['error'] : 'Connection code expired or invalid — generate a new one and try again.';
            set_transient( 'site_vigil_connect_error', $message, 60 );
            return;
        }

        update_option( self::TOKEN_OPTION, $body['plugin_token'] );
        update_option( self::WEBSITE_ID_OPTION, $body['website_id'] );
        // Bundled response (spec §3/§3a) — this is the only place the
        // Tracking ID gets set from the manual flow; there's no UI field for
        // it, so nothing here can conflict with a manually typed value.
        if ( ! empty( $body['tracking_id'] ) ) {
            update_option( SITE_VIGIL_OPTION_KEY, sanitize_text_field( $body['tracking_id'] ) );
        }
        delete_transient( self::SUMMARY_TRANSIENT );
    }

    /**
     * Stops visitor tracking (no tracking ID, no snippet) and forgets the stored token. The authoritative server-side
     * revoke is the dashboard's own Disconnect action (Admin → Site
     * Management) — this plugin holds a plugin_token, not a user session, so
     * it can't call admin-actions itself.
     */
    public static function handle_disconnect() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Forbidden', 403 );
        }
        check_admin_referer( 'site_vigil_disconnect' );
        delete_option( SITE_VIGIL_OPTION_KEY );
        delete_option( self::TOKEN_OPTION );
        delete_option( self::WEBSITE_ID_OPTION );
        delete_transient( self::SUMMARY_TRANSIENT );
        wp_safe_redirect( self::redirect_back_url() );
        exit;
    }

    public static function handle_refresh() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Forbidden', 403 );
        }
        check_admin_referer( 'site_vigil_refresh_summary' );
        delete_transient( self::SUMMARY_TRANSIENT );
        wp_safe_redirect( self::redirect_back_url() );
        exit;
    }

    /**
     * Refresh/Disconnect are now triggered from two admin screens (the
     * settings page and the Dashboard widget) — send the user back to
     * whichever one they clicked from instead of always landing on Settings.
     * wp_safe_redirect() already falls back to admin_url() if the referer
     * isn't an allowed host, so this stays safe with no extra validation.
     */
    private static function redirect_back_url() {
        return wp_get_referer() ?: admin_url( 'options-general.php?page=site-vigil' );
    }

    private static function fetch_summary() {
        $token = get_option( self::TOKEN_OPTION, '' );
        if ( ! $token ) {
            return null;
        }

        $cached = get_transient( self::SUMMARY_TRANSIENT );
        if ( false !== $cached ) {
            return $cached;
        }

        $response = wp_remote_post(
            self::API_BASE . '/get-site-summary',
            [
                'timeout' => 15,
                'headers' => [ 'Authorization' => 'Bearer ' . $token ],
            ]
        );

        if ( is_wp_error( $response ) ) {
            return [ 'error' => 'Could not reach Site Vigil: ' . $response->get_error_message() ];
        }

        $status = wp_remote_retrieve_response_code( $response );
        $body   = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 401 === $status || 404 === $status ) {
            // Token revoked, or the site was deleted from the dashboard —
            // forget the stale connection rather than keep showing it as live.
            delete_option( self::TOKEN_OPTION );
            delete_option( self::WEBSITE_ID_OPTION );
            delete_transient( self::SUMMARY_TRANSIENT );
            return [ 'disconnected' => true ];
        }

        if ( 200 !== $status ) {
            return [ 'error' => isset( $body['error'] ) ? $body['error'] : 'Unexpected error fetching summary.' ];
        }

        set_transient( self::SUMMARY_TRANSIENT, $body, self::SUMMARY_TTL );
        return $body;
    }

    private static function deep_link_url() {
        $website_id = get_option( self::WEBSITE_ID_OPTION, '' );
        // v1 fallback per spec §4 — no SSO magic-link precedent exists
        // anywhere in the dashboard yet, so this defers to a plain login redirect.
        return self::APP_URL . '/login?redirect=' . rawurlencode( '/site/' . $website_id );
    }

    // ---- small inline icon set, mirrors the mockup's line-icon style ----
    private static function icon( $name ) {
        $icons = [
            'shield'    => '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="10" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>',
            'connect'   => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><path d="M15 3h6v6"/><path d="M10 14 21 3"/></svg>',
            'chev'      => '<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M9 6l6 6-6 6"/></svg>',
            'warn'      => '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 9v4M12 17h.01M10.3 3.9 2 18a2 2 0 0 0 1.7 3h16.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>',
            'active'    => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="12" cy="12" r="3"/><circle cx="12" cy="12" r="9"/></svg>',
            'sessions'  => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><circle cx="9" cy="7" r="3.2"/><path d="M2.5 20c0-3.5 3-6 6.5-6s6.5 2.5 6.5 6"/></svg>',
            'uptime'    => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 20a8 8 0 1 0 0-16 8 8 0 0 0 0 16z"/><path d="M12 8v4l3 3"/></svg>',
            'domain'    => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>',
            'ssl'       => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M12 22s8-4.5 8-11V5l-8-3-8 3v6c0 6.5 8 11 8 11z"/></svg>',
            'response'  => '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3"><path d="M13 2 3 14h8l-1 8 10-12h-8l1-8z"/></svg>',
            'check'     => '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>',
            'arrow'     => '<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12h14M13 6l6 6-6 6"/></svg>',
        ];
        return isset( $icons[ $name ] ) ? $icons[ $name ] : '';
    }

    private static function the_icon( $name ) {
        $shape = [ 'd' => true, 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'cx' => true, 'cy' => true, 'r' => true ];
        echo wp_kses(
            self::icon( $name ),
            [
                'svg'    => [
                    'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true,
                    'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true,
                ],
                'path'   => $shape,
                'rect'   => $shape,
                'circle' => $shape,
            ]
        );
    }

    /** wp_dashboard_setup callback — only registers the widget for users who could act on it. */
    public static function register_dashboard_widget() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        wp_add_dashboard_widget( 'site_vigil_dashboard_widget', 'Site Vigil', [ __CLASS__, 'render_dashboard_widget' ] );
    }

    /**
     * Second call site for render_widget() — same cached summary (fetch_summary()
     * reads/writes the one SUMMARY_TRANSIENT regardless of which screen asks),
     * same status/stat/incident markup. Only the not-connected and
     * disconnected states get their own (minimal, prompt-only) rendering here,
     * since duplicating the full connect flow (§4) into the Dashboard isn't
     * wanted — that stays on the settings page.
     */
    public static function render_dashboard_widget() {
        echo '<div id="site-vigil-connector" class="svc-dash">';
        if ( ! self::is_connected() ) {
            self::render_dashboard_prompt(
                "Connect this site to see live status here.",
                'Connect Site Vigil'
            );
        } else {
            $summary = self::fetch_summary();
            if ( ! empty( $summary['disconnected'] ) ) {
                self::render_dashboard_prompt(
                    'Disconnected from Site Vigil — the connection was reset.',
                    'Reconnect'
                );
            } else {
                self::render_widget( $summary );
            }
        }
        echo '</div>';
    }

    private static function render_dashboard_prompt( $message, $cta_label ) {
        ?>
        <p class="svc-lede" style="margin-top:0;"><?php echo esc_html( $message ); ?></p>
        <p style="margin-bottom:0;">
            <a href="<?php echo esc_url( admin_url( 'options-general.php?page=site-vigil' ) ); ?>" class="button button-primary"><?php echo esc_html( $cta_label ); ?></a>
        </p>
        <?php
    }

    public static function render_settings_section() {
        $error = get_transient( 'site_vigil_connect_error' );
        if ( $error ) {
            delete_transient( 'site_vigil_connect_error' );
        }
        $summary = self::is_connected() ? self::fetch_summary() : null;
        $show_connect_hero = ! self::is_connected() || ! empty( $summary['disconnected'] );
        ?>
        <div id="site-vigil-connector" class="svc-card">
            <div class="svc-brandbar">
                <div class="svc-brandmark">
                    <?php // Pulse-line mark from site-vigil-shared/brand/site-vigil-mark.svg, scaled to this 24x24 icon grid (replaces the earlier placeholder shield). ?>
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><polyline points="21.6,12 18,12 15,21 9,3 6,12 2.4,12"/></svg>
                </div>
                <span class="svc-brand-name">Site Vigil</span>
                <?php if ( self::is_connected() && ! $show_connect_hero ) : ?>
                    <span class="svc-brand-meta">Tracking ID: <span class="svc-mono"><?php echo esc_html( get_option( SITE_VIGIL_OPTION_KEY, '' ) ); ?></span></span>
                <?php endif; ?>
            </div>

            <div class="svc-body">
                <?php if ( $error ) : ?>
                    <div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
                <?php endif; ?>

                <?php if ( $show_connect_hero ) : ?>
                    <?php if ( ! empty( $summary['disconnected'] ) ) : ?>
                        <div class="notice notice-warning inline"><p>Disconnected from Site Vigil — the connection was reset. Reconnect below.</p></div>
                    <?php endif; ?>
                    <?php self::render_tracking_still_on(); ?>
                    <?php self::render_connect_hero(); ?>
                <?php else : ?>
                    <?php self::render_widget( $summary ); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /** Shown before connecting: connecting is what turns visitor tracking on. */
    private static function render_data_notice() {
        ?>
        <div class="svc-data-notice">
            <strong>Connecting turns on visitor tracking.</strong>
            Your public pages will send Site Vigil the page visited, the referring page, a random session ID, and browser details. Site Vigil uses the visitor's IP address to work out an approximate location and an anonymous visitor ID, but doesn't store the address. No cookies are used. You can stop this at any time with Disconnect.
            <a href="<?php echo esc_url( self::TERMS_URL ); ?>" target="_blank" rel="noopener noreferrer">Terms</a> ·
            <a href="<?php echo esc_url( self::PRIVACY_URL ); ?>" target="_blank" rel="noopener noreferrer">Privacy policy</a>
        </div>
        <?php
    }

    /**
     * A site can have a tracking ID but no connection (reset from the dashboard,
     * or set up before 0.4.0). Say so, and offer a way to turn tracking off.
     */
    private static function render_tracking_still_on() {
        if ( '' === get_option( SITE_VIGIL_OPTION_KEY, '' ) ) {
            return;
        }
        ?>
        <div class="notice notice-info inline">
            <p>Visitor tracking is still on for this site, even though it isn't connected.</p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0 0 10px;">
                <?php wp_nonce_field( 'site_vigil_disconnect' ); ?>
                <input type="hidden" name="action" value="site_vigil_disconnect" />
                <button type="submit" class="button">Stop visitor tracking</button>
            </form>
        </div>
        <?php
    }

    private static function render_connect_hero() {
        ?>
        <div class="svc-connect-hero">
            <h2>Let's connect this site</h2>
            <p>Link this site to your Site Vigil dashboard to see uptime, SSL, domain, and visitor stats right here in wp&#8209;admin. One step sets up tracking and monitoring together — no separate tracking ID to copy.</p>
            <?php self::render_data_notice(); ?>
            <p class="svc-connect-primary">
                <a href="<?php echo esc_url( self::connect_url() ); ?>" class="button button-primary button-hero svc-btn-icon" target="_blank" rel="noopener noreferrer">
                    <?php self::the_icon( 'connect' ); ?> Connect automatically
                </a>
            </p>
            <div class="svc-trust-line"><?php self::the_icon( 'shield' ); ?> No password required — you'll approve this from your Site Vigil dashboard.</div>

            <details class="svc-manual">
                <summary><?php self::the_icon( 'chev' ); ?> Connect manually</summary>

                <div class="svc-fallback-note">
                    <?php self::the_icon( 'warn' ); ?>
                    <div>Get these from Site Vigil (Administration → Sites → this site → CMS Plugin → "Connect manually") — you're already logged in there.</div>
                </div>

                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'site_vigil_connect_manual' ); ?>
                    <input type="hidden" name="action" value="site_vigil_connect_manual" />

                    <div class="svc-field-row">
                        <label for="site_vigil_pairing_code">Pairing code</label>
                        <input type="text" id="site_vigil_pairing_code" name="site_vigil_pairing_code" class="svc-mono" placeholder="XXXX-XXXX" />
                    </div>
                    <div class="svc-fallback-actions">
                        <?php submit_button( 'Save', 'secondary', 'submit', false ); ?>
                    </div>
                    <p class="svc-pairing-hint">Your Tracking ID is set automatically from this — no need to copy it separately.</p>
                </form>
            </details>
        </div>
        <?php
    }

    private static function render_widget( $summary ) {
        if ( ! $summary || ! empty( $summary['error'] ) ) {
            $message = $summary['error'] ?? 'Unexpected error fetching summary.';
            echo '<div class="notice notice-error inline"><p>' . esc_html( $message ) . '</p></div>';
            // Disconnect stops visitor tracking, so it must work while the API is down.
            self::render_actions();
            return;
        }

        $status_meta = [
            'ONLINE'   => [ 'label' => 'Online',   'class' => 'svc-online' ],
            'DEGRADED' => [ 'label' => 'Degraded', 'class' => 'svc-degraded' ],
            'OFFLINE'  => [ 'label' => 'Down',      'class' => 'svc-down' ],
        ];
        $status = isset( $summary['status'] ) ? $summary['status'] : 'ONLINE';
        $meta   = isset( $status_meta[ $status ] ) ? $status_meta[ $status ] : [ 'label' => ucfirst( strtolower( $status ) ), 'class' => 'svc-online' ];

        $last_incident = $summary['last_incident'] ?? null;
        ?>
        <div class="svc-status-row">
            <span class="svc-pulse-dot <?php echo esc_attr( $meta['class'] ); ?>"></span>
            <span class="svc-status-text <?php echo esc_attr( $meta['class'] ); ?>"><?php echo esc_html( $meta['label'] ); ?></span>
            <span class="svc-status-meta">
                <?php if ( 'OFFLINE' === $status && $last_incident ) : ?>
                    Since <?php echo esc_html( human_time_diff( strtotime( $last_incident['started_at'] ), time() ) ); ?> ago
                <?php elseif ( ! empty( $summary['generated_at'] ) ) : ?>
                    Checked <?php echo esc_html( human_time_diff( strtotime( $summary['generated_at'] ), time() ) ); ?> ago
                <?php endif; ?>
            </span>
        </div>

        <?php if ( 'OFFLINE' === $status ) : ?>
            <p class="svc-lede">We're watching closely and will alert you the moment it recovers.</p>
            <div class="svc-alert-banner">
                <?php self::the_icon( 'warn' ); ?>
                <div><b>Confirmed before alerting</b> — this isn't a one&#8209;off blip. Site owners have been notified.</div>
            </div>
        <?php elseif ( 'DEGRADED' === $status ) : ?>
            <p class="svc-lede">Responding, but with some failed or slow checks recently.</p>
        <?php else : ?>
            <p class="svc-lede">Everything's healthy — monitored from Site Vigil's own regions.</p>
        <?php endif; ?>

        <div class="svc-stats">
            <div class="svc-stat">
                <span class="svc-stat__label"><?php self::the_icon( 'active' ); ?>Active now</span>
                <span class="svc-stat__value"><?php echo esc_html( $summary['active_now'] ?? 0 ); ?></span>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php self::the_icon( 'sessions' ); ?>Sessions today</span>
                <span class="svc-stat__value"><?php echo esc_html( $summary['sessions_today'] ?? 0 ); ?></span>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php self::the_icon( 'response' ); ?>Avg response</span>
                <?php if ( isset( $summary['avg_response_ms'] ) && null !== $summary['avg_response_ms'] ) : ?>
                    <span class="svc-stat__value"><?php echo esc_html( $summary['avg_response_ms'] ); ?><span class="svc-stat__unit">ms</span></span>
                <?php else : ?>
                    <span class="svc-stat__value svc-stat__value--muted">—</span>
                <?php endif; ?>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php self::the_icon( 'uptime' ); ?>Uptime (30d)</span>
                <span class="svc-stat__value <?php echo isset( $summary['uptime_pct_30d'] ) && $summary['uptime_pct_30d'] < 99 ? 'svc-stat__value--warn' : ''; ?>">
                    <?php echo isset( $summary['uptime_pct_30d'] ) ? esc_html( $summary['uptime_pct_30d'] ) . '%' : '—'; ?>
                </span>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php self::the_icon( 'domain' ); ?>Domain expires</span>
                <?php if ( isset( $summary['domain_days_remaining'] ) && null !== $summary['domain_days_remaining'] ) : ?>
                    <span class="svc-stat__value"><?php echo esc_html( $summary['domain_days_remaining'] ); ?> <span class="svc-stat__unit">days</span></span>
                <?php else : ?>
                    <span class="svc-stat__value svc-stat__value--muted">Not watched yet</span>
                <?php endif; ?>
            </div>
            <div class="svc-stat">
                <span class="svc-stat__label"><?php self::the_icon( 'ssl' ); ?>SSL certificate</span>
                <?php if ( isset( $summary['ssl_days_remaining'] ) && null !== $summary['ssl_days_remaining'] ) : ?>
                    <span class="svc-stat__value"><?php echo esc_html( $summary['ssl_days_remaining'] ); ?> <span class="svc-stat__unit">days</span></span>
                <?php else : ?>
                    <span class="svc-stat__value svc-stat__value--muted">Not watched yet</span>
                <?php endif; ?>
            </div>
        </div>

        <?php if ( 'OFFLINE' !== $status ) : ?>
        <div class="svc-incident-line <?php echo $last_incident ? '' : 'svc-none'; ?>">
            <?php self::the_icon( 'check' ); ?>
            <?php if ( $last_incident ) : ?>
                <?php $ended_at = strtotime( $last_incident['started_at'] ) + ( (int) $last_incident['duration_minutes'] * 60 ); ?>
                All clear for <b><?php echo esc_html( human_time_diff( $ended_at, time() ) ); ?></b>
                — last issue was a <?php echo esc_html( $last_incident['duration_minutes'] ); ?>&#8209;minute outage.
            <?php else : ?>
                No incidents in the last 30 days.
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php
        self::render_actions( $status );
    }

    private static function render_actions( $status = '' ) {
        ?>
        <div class="svc-actions" id="svc-actions">
            <a href="<?php echo esc_url( self::deep_link_url() ); ?>" class="button button-primary<?php echo 'OFFLINE' === $status ? ' svc-btn-danger' : ''; ?>" target="_blank" rel="noopener noreferrer">
                <?php echo 'OFFLINE' === $status ? 'View incident' : 'View full dashboard'; ?> <?php self::the_icon( 'arrow' ); ?>
            </a>
            <a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=site_vigil_refresh_summary' ), 'site_vigil_refresh_summary' ) ); ?>" class="button">Refresh</a>
            <button type="button" class="button-link svc-danger-link" onclick="svcShowDisconnectConfirm();">Disconnect</button>
        </div>
        <div class="svc-confirm" id="svc-confirm" style="display:none;">
            <p>Disconnect this site from Site Vigil? Visitor tracking on this site stops, and status is no longer shown here until you reconnect. Uptime checks continue until you remove the site from your Site Vigil dashboard.</p>
            <div class="svc-confirm__actions">
                <button type="button" class="button" onclick="svcHideDisconnectConfirm();">Cancel</button>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
                    <?php wp_nonce_field( 'site_vigil_disconnect' ); ?>
                    <input type="hidden" name="action" value="site_vigil_disconnect" />
                    <button type="submit" class="button button-primary">Disconnect</button>
                </form>
            </div>
        </div>
        <?php
    }
}
