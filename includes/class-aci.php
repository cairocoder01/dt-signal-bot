<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Signal ACIs (account identifiers) are UUIDs. Signal sends them in lower case.
 */
class DT_Signal_Bot_Aci {

    public static function normalize( $aci ): ?string {
        if ( !is_string( $aci ) ) {
            return null;
        }
        $aci = strtolower( trim( $aci ) );
        if ( !preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $aci ) ) {
            return null;
        }
        return $aci;
    }

    /**
     * A short form for audit notes. The full ACI isn't secret, but there's no need to spread it.
     */
    public static function short( string $aci ): string {
        return substr( $aci, 0, 8 ) . '…';
    }
}
