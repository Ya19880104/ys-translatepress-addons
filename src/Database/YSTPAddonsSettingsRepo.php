<?php
/**
 * 設定值存取（自訂資料表，非 wp_options）
 *
 * @package YangSheep\TPAddons\Database
 * @since   0.1.0
 */

namespace YangSheep\TPAddons\Database;

use YangSheep\TPAddons\Support\YSTPAddonsSecret;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsSettingsRepo {

    /** @var array<string, mixed> 記憶體快取 */
    private static array $cache = [];

    /** 快取「查無此鍵」的哨兵值（避免未設定的鍵每次都打 DB） */
    private const MISS = "\0ystp_miss\0";

    /** 加密保存的設定（AI 供應商的 API 金鑰）的鍵名開頭 */
    private const SECRET = 'ai_key_';

    public static function is_secret( string $key ): bool {
        return str_starts_with( $key, self::SECRET );
    }

    /**
     * 取得加密保存的設定；解不開時是空字串
     */
    public static function get_secret( string $key ): string {
        return YSTPAddonsSecret::open( (string) self::get( $key, '' ) );
    }

    /**
     * 把還沒加密的秘密加密（升級時跑一次）；沒辦法加密時舊值留著照用
     */
    public static function seal_secrets(): void {
        global $wpdb;
        $table = YSTPAddonsTableMaker::settings_table();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT setting_key, setting_val FROM {$table} WHERE setting_key LIKE %s", $wpdb->esc_like( self::SECRET ) . '%' ) );
        foreach ( is_array( $rows ) ? $rows : [] as $row ) {
            if ( '' === $row->setting_val || YSTPAddonsSecret::is_sealed( $row->setting_val ) ) {
                continue;
            }
            try {
                $sealed = YSTPAddonsSecret::seal( $row->setting_val );
            } catch ( \RuntimeException $e ) {
                return;
            }
            // 條件帶舊值：這時店家剛好存了新的，不蓋掉
            $wpdb->update( $table, [ 'setting_val' => $sealed ], [ 'setting_key' => $row->setting_key, 'setting_val' => $row->setting_val ], [ '%s' ], [ '%s', '%s' ] );
            unset( self::$cache[ $row->setting_key ] );
        }
    }

    /**
     * 取得設定值
     *
     * @param string $key     設定鍵名
     * @param mixed  $default 預設值
     * @return mixed
     */
    public static function get( string $key, mixed $default = null ): mixed {
        if ( array_key_exists( $key, self::$cache ) ) {
            $cached = self::$cache[ $key ];
            return ( self::MISS === $cached ) ? $default : $cached;
        }

        global $wpdb;
        $table = YSTPAddonsTableMaker::settings_table();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $value = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT setting_val FROM {$table} WHERE setting_key = %s LIMIT 1",
                $key
            )
        );

        if ( null === $value ) {
            self::$cache[ $key ] = self::MISS; // 快取 miss，後續同鍵不再查 DB
            return $default;
        }

        $decoded = json_decode( $value, true );
        $result  = ( json_last_error() === JSON_ERROR_NONE ) ? $decoded : $value;

        self::$cache[ $key ] = $result;
        return $result;
    }

    /**
     * 儲存設定值（UPSERT）
     *
     * @param string $key   設定鍵名
     * @param mixed  $value 設定值
     */
    public static function set( string $key, mixed $value ): bool {
        global $wpdb;
        $table = YSTPAddonsTableMaker::settings_table();

        $encoded = is_string( $value ) ? $value : wp_json_encode( $value );

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = $wpdb->query(
            $wpdb->prepare(
                "INSERT INTO {$table} (setting_key, setting_val) VALUES (%s, %s)
                 ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)",
                $key,
                $encoded
            )
        );

        if ( false !== $result ) {
            self::$cache[ $key ] = $value;
            return true;
        }

        return false;
    }

    /**
     * 刪除設定值
     */
    public static function delete( string $key ): bool {
        global $wpdb;
        $table = YSTPAddonsTableMaker::settings_table();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = $wpdb->delete( $table, [ 'setting_key' => $key ], [ '%s' ] );

        unset( self::$cache[ $key ] );

        return false !== $result;
    }

    /**
     * 清除記憶體快取
     */
    public static function flush_cache(): void {
        self::$cache = [];
    }
}
