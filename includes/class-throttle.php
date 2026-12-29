<?php
if ( ! defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly

/**
 * Fixed-window counters and temporary blocks, kept in transients so they also work with a
 * persistent object cache. Bucket names are hashed, so ACIs don't end up in option names.
 */
class DT_Signal_Bot_Throttle {

    /**
     * Counts one request and says whether it's within the limit.
     *
     * @param string $bucket
     * @param array{limit:int, window:int, block:int} $rule
     */
    public static function hit( string $bucket, array $rule ): bool {
        if ( self::is_blocked( $bucket ) ) {
            return false;
        }
        $count = self::increment( $bucket, (int) $rule['window'] );
        if ( $count > (int) $rule['limit'] ) {
            self::maybe_block( $bucket, $rule );
            return false;
        }
        return true;
    }

    /**
     * Counts one failure; blocks the bucket once it reaches the limit.
     *
     * @param string $bucket
     * @param array{limit:int, window:int, block:int} $rule
     */
    public static function record_failure( string $bucket, array $rule ): void {
        $count = self::increment( $bucket, (int) $rule['window'] );
        if ( $count >= (int) $rule['limit'] ) {
            self::maybe_block( $bucket, $rule );
        }
    }

    public static function is_blocked( string $bucket ): bool {
        $until = (int) get_transient( self::block_key( $bucket ) );
        return $until > time();
    }

    public static function clear( string $bucket ): void {
        delete_transient( self::count_key( $bucket ) );
        delete_transient( self::block_key( $bucket ) );
    }

    private static function increment( string $bucket, int $window ): int {
        $now = time();
        $key = self::count_key( $bucket );
        $state = get_transient( $key );
        if ( !is_array( $state ) || (int) ( $state['reset_at'] ?? 0 ) <= $now ) {
            $state = [ 'count' => 0, 'reset_at' => $now + max( 1, $window ) ];
        }
        $state['count'] = (int) $state['count'] + 1;
        set_transient( $key, $state, max( 1, (int) $state['reset_at'] - $now ) );
        return $state['count'];
    }

    private static function maybe_block( string $bucket, array $rule ): void {
        $block = (int) ( $rule['block'] ?? 0 );
        if ( $block > 0 ) {
            set_transient( self::block_key( $bucket ), time() + $block, $block );
        }
    }

    private static function count_key( string $bucket ): string {
        return 'dt_signal_bot_rl_' . md5( $bucket );
    }

    private static function block_key( string $bucket ): string {
        return 'dt_signal_bot_bl_' . md5( $bucket );
    }
}
