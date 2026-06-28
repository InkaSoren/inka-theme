<?php
/**
 * Inka Theme – child theme til Hello Elementor.
 *
 * @package InkaTheme
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/* ==========================================================================
   1. Enqueue styles og scripts
   ========================================================================== */

function inka_enqueue_assets() {
    $parent_theme = wp_get_theme()->parent();
    if ( $parent_theme ) {
        wp_enqueue_style(
            'hello-parent',
            get_template_directory_uri() . '/style.css',
            array(),
            $parent_theme->get( 'Version' )
        );
    }

    wp_enqueue_style(
        'inka-style',
        get_stylesheet_directory_uri() . '/assets/css/main.css',
        array( 'hello-parent' ),
        wp_get_theme()->get( 'Version' )
    );

    wp_enqueue_script(
        'inka-main',
        get_stylesheet_directory_uri() . '/assets/js/main.js',
        array(),
        wp_get_theme()->get( 'Version' ),
        array( 'strategy' => 'defer', 'in_footer' => true )
    );
}
add_action( 'wp_enqueue_scripts', 'inka_enqueue_assets' );


/* ==========================================================================
   2. Afvikl brugerdefineret PHP-kode gemt i databasen
   Kodes gemmes via indstillingssiden og overlever temaopdateringer.
   ========================================================================== */

function inka_execute_custom_code() {
    $code = get_option( 'inka_custom_code', '' );

    if ( empty( trim( $code ) ) ) {
        return;
    }

    // Fjern eventuelle <?php-tags så eval() ikke fejler
    $code = preg_replace( '/^\s*<\?php\s*/i', '', $code );
    $code = preg_replace( '/\?>\s*$/', '', $code );

    ob_start();
    try {
        // phpcs:ignore Squiz.PHP.Eval.Discouraged
        eval( $code );
    } catch ( \Throwable $e ) {
        ob_end_clean();
        if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            error_log( 'Inka custom code error: ' . $e->getMessage() );
        }
        return;
    }
    ob_end_clean();
}
add_action( 'after_setup_theme', 'inka_execute_custom_code', 99 );


/* ==========================================================================
   3. Skjul andre temaer i WordPress admin
   ========================================================================== */

function inka_hide_other_themes( $themes ) {
    // Kun på themes.php — undgå at forstyrre Elementors AJAX og REST-kald
    global $pagenow;
    if ( ! is_admin() || $pagenow !== 'themes.php' ) {
        return $themes;
    }

    $current = get_option( 'stylesheet' );
    $parent  = get_option( 'template' );

    foreach ( $themes as $slug => $theme ) {
        if ( $slug !== $current && $slug !== $parent ) {
            unset( $themes[ $slug ] );
        }
    }

    return $themes;
}
add_filter( 'wp_get_themes', 'inka_hide_other_themes' );


/* ==========================================================================
   4. Admin-indstillingsside
   ========================================================================== */

// Registrér indstillinger
function inka_register_settings() {
    register_setting(
        'inka_settings_group',
        'inka_custom_code',
        array(
            'type'              => 'string',
            // Ingen sanitering af kode — kun administratorer har adgang
            'sanitize_callback' => function( $input ) {
                return $input;
            },
            'default'           => '',
        )
    );
}
add_action( 'admin_init', 'inka_register_settings' );

// Registrér GitHub-token til opdateringstjek af privat repo
function inka_register_github_token_setting() {
    register_setting(
        'inka_settings_group',
        'inka_github_token',
        array(
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        )
    );
}
add_action( 'admin_init', 'inka_register_github_token_setting' );

// Tilføj menupunkt under Udseende
function inka_add_settings_page() {
    add_theme_page(
        __( 'Inka Indstillinger', 'inka-theme' ),
        __( 'Inka Indstillinger', 'inka-theme' ),
        'manage_options',
        'inka-settings',
        'inka_render_settings_page'
    );
}
add_action( 'admin_menu', 'inka_add_settings_page' );

// Render indstillingssiden
function inka_render_settings_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Inka Indstillinger', 'inka-theme' ); ?></h1>
        <form method="post" action="options.php">
            <?php settings_fields( 'inka_settings_group' ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">
                        <label for="inka_custom_code">
                            <?php esc_html_e( 'Brugerdefineret PHP-kode', 'inka-theme' ); ?>
                        </label>
                    </th>
                    <td>
                        <textarea
                            id="inka_custom_code"
                            name="inka_custom_code"
                            rows="20"
                            cols="80"
                            class="large-text code"
                            spellcheck="false"
                            placeholder="// Skriv PHP-kode her uden <?php ?>
// Eksempel:
// add_action( 'init', function() { ... } );"
                        ><?php echo esc_textarea( get_option( 'inka_custom_code', '' ) ); ?></textarea>
                        <p class="description">
                            <?php esc_html_e( 'PHP-kode uden <?php ?>-tags. Gemmes i databasen og overskrives ikke ved temaopdateringer.', 'inka-theme' ); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">
                        <label for="inka_github_token">
                            <?php esc_html_e( 'GitHub Access Token', 'inka-theme' ); ?>
                        </label>
                    </th>
                    <td>
                        <input
                            type="password"
                            id="inka_github_token"
                            name="inka_github_token"
                            class="regular-text code"
                            autocomplete="off"
                            value="<?php echo esc_attr( get_option( 'inka_github_token', '' ) ); ?>"
                        />
                        <p class="description">
                            <?php esc_html_e( 'Valgfrit. inka-theme-repoet er offentligt, så opdateringstjek virker uden token. Udfyld kun dette felt hvis repoet senere gøres privat, eller hvis GitHub\'s rate limit for uautentificerede kald (60/time) bliver et problem. Kan i stedet defineres som konstanten INKA_GITHUB_TOKEN i wp-config.php, hvilket har forrang over dette felt.', 'inka-theme' ); ?>
                        </p>
                    </td>
                </tr>
            </table>
            <?php submit_button( __( 'Gem indstillinger', 'inka-theme' ) ); ?>
        </form>
    </div>
    <?php
}


/* ==========================================================================
   5. Automatisk opdateringstjek mod GitHub
   Temaet ligger i et offentligt repo (github.com/InkaSoren/inka-theme).
   Plugin Update Checker (inc/plugin-update-checker/) tjekker repo'et og
   tilbyder opdatering via WordPress' indbyggede "Udseende → Temaer"-UI,
   når style.css' Version-nummer bliver bumpet og en ny tag pushes.
   Da repo'et er offentligt, kræves intet token — tjekket virker uautentificeret
   lige efter installation. Token (wp-config.php eller feltet i Inka
   Indstillinger) er kun relevant hvis repo'et senere gøres privat igen,
   eller hvis GitHub's rate limit for uautentificerede kald (60/time pr. IP)
   bliver et problem (autentificeret: 5000/time).
   ========================================================================== */

require_once get_stylesheet_directory() . '/inc/plugin-update-checker/plugin-update-checker.php';

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

function inka_init_update_checker() {
    $update_checker = PucFactory::buildUpdateChecker(
        'https://github.com/InkaSoren/inka-theme/',
        __FILE__,
        'inka-theme'
    );

    $update_checker->setBranch( 'main' );

    // wp-config.php-konstanten har forrang over feltet i Inka Indstillinger
    $github_token = defined( 'INKA_GITHUB_TOKEN' )
        ? INKA_GITHUB_TOKEN
        : get_option( 'inka_github_token', '' );

    if ( ! empty( $github_token ) ) {
        $update_checker->setAuthentication( $github_token );
    }
}
inka_init_update_checker();
