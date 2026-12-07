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

/**
 * Er kodekørslen slået fra?
 * Manuelt: define( 'INKA_DISABLE_CUSTOM_CODE', true ); i wp-config.php.
 * Automatisk: efter en fejl i koden, indtil den gemmes igen.
 */
function inka_custom_code_is_disabled() {
    if ( defined( 'INKA_DISABLE_CUSTOM_CODE' ) && INKA_DISABLE_CUSTOM_CODE ) {
        return true;
    }
    return (bool) get_option( 'inka_custom_code_disabled', false );
}

// Fjern eventuelle <?php-tags så eval() ikke fejler
function inka_strip_php_tags( $code ) {
    $code = preg_replace( '/^\s*<\?php\s*/i', '', (string) $code );
    $code = preg_replace( '/\?>\s*$/', '', $code );
    return $code;
}

// Gem fejlen og slå koden fra, indtil den er rettet og gemt igen
function inka_disable_custom_code( $message, $line ) {
    update_option( 'inka_custom_code_error', sprintf( '%s (linje %d)', $message, $line ), false );
    update_option( 'inka_custom_code_disabled', 1 );
}

/**
 * Nødbremse: fanger fatale fejl fra den brugerdefinerede kode, som try/catch
 * ikke kan fange — også fejl i hooks, koden har registreret, og som først
 * fejler senere i requesten.
 */
function inka_custom_code_shutdown_handler() {
    $error = error_get_last();
    if ( ! $error ) {
        return;
    }

    $fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    if ( ! ( $error['type'] & $fatal_types ) ) {
        return;
    }

    // Kun fejl fra eval() i denne fil — ikke fra andre plugins, der bruger eval()
    $pattern = '/' . preg_quote( __FILE__, '/' ) . '\\(\\d+\\) : eval\\(\\)\'d code/';
    if ( ! preg_match( $pattern, $error['file'] . "\n" . $error['message'] ) ) {
        return;
    }

    // Kun første linje — resten er stack trace
    $message = strtok( $error['message'], "\n" );
    inka_disable_custom_code( $message, $error['line'] );
}

function inka_execute_custom_code() {
    if ( inka_custom_code_is_disabled() ) {
        return;
    }

    $code = inka_strip_php_tags( get_option( 'inka_custom_code', '' ) );

    if ( '' === trim( $code ) ) {
        return;
    }

    register_shutdown_function( 'inka_custom_code_shutdown_handler' );

    ob_start();
    try {
        // phpcs:ignore Squiz.PHP.Eval.Discouraged
        eval( $code );
    } catch ( \Throwable $e ) {
        ob_end_clean();
        inka_disable_custom_code( $e->getMessage(), $e->getLine() );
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

function inka_hide_other_themes( $prepared_themes ) {
    $current = get_stylesheet();
    $parent  = get_template();

    foreach ( $prepared_themes as $slug => $theme ) {
        if ( $slug !== $current && $slug !== $parent ) {
            unset( $prepared_themes[ $slug ] );
        }
    }

    return $prepared_themes;
}
// Filteret bruges kun til temaoversigten (Udseende → Temaer og Customizer),
// så Elementors AJAX- og REST-kald påvirkes ikke.
add_filter( 'wp_prepare_themes_for_js', 'inka_hide_other_themes' );


/* ==========================================================================
   4. Admin-indstillingsside
   ========================================================================== */

/**
 * Syntakstjek ved gem. Ved syntaksfejl beholdes den gamle kode.
 * Et vellykket gem slår koden til igen efter en tidligere fejl.
 */
function inka_sanitize_custom_code( $input ) {
    // WordPress kan kalde sanitize-callbacket to gange i samme request
    static $reported = false;

    $input = (string) $input;

    try {
        token_get_all( '<?php ' . inka_strip_php_tags( $input ), TOKEN_PARSE );
    } catch ( \Throwable $e ) {
        if ( ! $reported ) {
            $reported = true;
            add_settings_error(
                'inka_custom_code',
                'inka_custom_code_syntax',
                sprintf(
                    /* translators: 1: fejlbesked, 2: linjenummer */
                    __( 'Koden blev ikke gemt på grund af en syntaksfejl: %1$s (linje %2$d).', 'inka-theme' ),
                    $e->getMessage(),
                    $e->getLine()
                )
            );
        }
        return get_option( 'inka_custom_code', '' );
    }

    delete_option( 'inka_custom_code_error' );
    delete_option( 'inka_custom_code_disabled' );

    return $input;
}

// Vis en advarsel i admin, når koden er slået fra
function inka_custom_code_admin_notice() {
    if ( ! current_user_can( 'manage_options' ) ) {
        return;
    }

    if ( defined( 'INKA_DISABLE_CUSTOM_CODE' ) && INKA_DISABLE_CUSTOM_CODE ) {
        $message = __( 'Inka: Brugerdefineret PHP-kode er slået fra med INKA_DISABLE_CUSTOM_CODE i wp-config.php.', 'inka-theme' );
    } elseif ( get_option( 'inka_custom_code_disabled', false ) ) {
        $message = sprintf(
            /* translators: %s: fejlbesked */
            __( 'Inka: Brugerdefineret PHP-kode er slået fra på grund af en fejl: %s. Ret koden under Udseende → Inka Indstillinger og gem for at slå den til igen.', 'inka-theme' ),
            get_option( 'inka_custom_code_error', '' )
        );
    } else {
        return;
    }

    printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $message ) );
}
add_action( 'admin_notices', 'inka_custom_code_admin_notice' );

// Registrér indstillinger
function inka_register_settings() {
    register_setting(
        'inka_settings_group',
        'inka_custom_code',
        array(
            'type'              => 'string',
            // Ingen sanitering af kode — kun administratorer har adgang.
            // Syntaksen tjekkes dog, før koden gemmes.
            'sanitize_callback' => 'inka_sanitize_custom_code',
            'default'           => '',
        )
    );
}
add_action( 'admin_init', 'inka_register_settings' );

/**
 * Tokenet skrives aldrig ud i HTML'en. Et tomt felt beholder derfor det gemte
 * token; det fjernes kun via afkrydsningsfeltet "Fjern det gemte token".
 */
function inka_sanitize_github_token( $input ) {
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php har tjekket nonce
    if ( ! empty( $_POST['inka_github_token_remove'] ) ) {
        return '';
    }

    $input = sanitize_text_field( (string) $input );

    if ( '' === $input ) {
        return get_option( 'inka_github_token', '' );
    }

    return $input;
}

// Registrér GitHub-token til opdateringstjek af privat repo
function inka_register_github_token_setting() {
    register_setting(
        'inka_settings_group',
        'inka_github_token',
        array(
            'type'              => 'string',
            'sanitize_callback' => 'inka_sanitize_github_token',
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

    $has_token = '' !== (string) get_option( 'inka_github_token', '' );
    ?>
    <div class="wrap">
        <h1><?php esc_html_e( 'Inka Indstillinger', 'inka-theme' ); ?></h1>
        <?php settings_errors(); ?>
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
                            placeholder="<?php echo esc_attr( "// Skriv PHP-kode her uden <?php ?>\n// Eksempel:\n// add_action( 'init', function() { ... } );" ); ?>"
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
                            autocomplete="new-password"
                            value=""
                            placeholder="<?php echo esc_attr( $has_token ? __( 'Et token er gemt – skriv et nyt for at erstatte det', 'inka-theme' ) : '' ); ?>"
                        />
                        <?php if ( $has_token ) : ?>
                            <p>
                                <label>
                                    <input type="checkbox" name="inka_github_token_remove" value="1" />
                                    <?php esc_html_e( 'Fjern det gemte token', 'inka-theme' ); ?>
                                </label>
                            </p>
                        <?php endif; ?>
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
