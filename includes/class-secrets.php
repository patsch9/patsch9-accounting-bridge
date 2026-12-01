<?php
/** Authenticated encryption bound to this installation and option name. */
defined( 'ABSPATH' ) || exit;

final class PATSACBR_Secrets {
    private const PREFIX = 'p9-secret-v1:';

    public static function read( $option ) {
        $stored = (string) get_option( $option, '' );
        if ( ! str_starts_with( $stored, self::PREFIX ) ) {
            return $stored;
        }
        if ( ! function_exists( 'openssl_decrypt' ) ) {
            return '';
        }
        $bytes = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
        if ( false === $bytes || strlen( $bytes ) < 29 ) {
            return '';
        }
        $key = hash( 'sha256', 'patsch9|' . $option . '|' . wp_salt( 'auth' ), true );
        $plain = openssl_decrypt( substr( $bytes, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $bytes, 0, 12 ), substr( $bytes, 12, 16 ), $option );
        return false === $plain ? '' : $plain;
    }

    public static function encrypt( $value, $option ) {
        if ( '' === $value ) {
            return '';
        }
        if ( ! function_exists( 'openssl_encrypt' ) ) {
            return new WP_Error( 'p9_secret_unavailable', __( 'Secure key storage is unavailable. Configure the API key in wp-config.php.', 'patsch9-accounting-bridge' ) );
        }
        try {
            $nonce = random_bytes( 12 );
            $tag = '';
            $key = hash( 'sha256', 'patsch9|' . $option . '|' . wp_salt( 'auth' ), true );
            $cipher = openssl_encrypt( $value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $option );
            if ( false === $cipher || strlen( $tag ) !== 16 ) {
                throw new RuntimeException( 'Encryption failed.' );
            }
            return self::PREFIX . base64_encode( $nonce . $tag . $cipher );
        } catch ( Throwable $error ) {
            return new WP_Error( 'p9_secret_unavailable', __( 'Secure key storage is unavailable. Configure the API key in wp-config.php.', 'patsch9-accounting-bridge' ) );
        }
    }

    public static function migrate( $option ) {
        $stored = (string) get_option( $option, '' );
        if ( '' === $stored ) {
            return;
        }
        if ( ! str_starts_with( $stored, self::PREFIX ) ) {
            $encrypted = self::encrypt( $stored, $option );
            if ( ! is_wp_error( $encrypted ) ) {
                update_option( $option, $encrypted, false );
                return;
            }
        } elseif ( '' !== self::read( $option ) ) {
            return;
        }
        add_action( 'admin_notices', static function () {
            if ( current_user_can( 'manage_woocommerce' ) ) {
                echo '<div class="notice notice-error"><p>' . esc_html__( 'The saved API key needs attention. Check encryption support and re-enter the key after changing WordPress salts, or configure it in wp-config.php.', 'patsch9-accounting-bridge' ) . '</p></div>';
            }
        } );
    }
}
