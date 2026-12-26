<?php
/**
 * 後台填的秘密（AI 供應商的 API 金鑰）加密保存
 *
 * 和 YS CART 同一種封包：ys1: 接 base64（iv 12 ＋ tag 16 ＋ 密文），AES-256-GCM；金鑰取 wp-config.php 的
 * YS_ECOMMERCE_ENCRYPTION_KEY，沒有定義時取 AUTH_KEY。不依賴 YS CART，沒裝也能用。
 *
 * 參數標 #[\SensitiveParameter]：沒接住的錯誤寫進日誌時不帶內容（PHP 8.2 起有作用，之前的版本當註解）。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.7
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsSecret {

    /** 封包前綴：有這個前綴、解不開的當成沒有；沒有前綴的是還沒加密的舊值，照原值 */
    private const PREFIX = 'ys1:';

    private const CIPHER = 'aes-256-gcm';
    private const IV     = 12;
    private const TAG    = 16;

    /**
     * 主機有沒有加解密要用的函式（function_exists 不寫反斜線：測試用同命名空間的函式模擬主機缺這個擴充）
     */
    public static function ready(): bool {
        return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_decrypt' );
    }

    public static function is_sealed( #[\SensitiveParameter] string $stored ): bool {
        return str_starts_with( $stored, self::PREFIX );
    }

    /**
     * 加密；空的照存空的。沒辦法加密時丟出例外（訊息可以直接給店家看），不退回明文
     *
     * @throws \RuntimeException
     */
    public static function seal( #[\SensitiveParameter] string $plain ): string {
        if ( '' === $plain ) {
            return '';
        }
        if ( ! self::ready() ) {
            throw new \RuntimeException( __( '主機缺 PHP OpenSSL 擴充，無法加密保存 API 金鑰，這次沒有儲存。請主機商開啟這個擴充。', 'ys-translatepress-addons' ) );
        }
        $key = self::key();
        if ( null === $key ) {
            throw new \RuntimeException( __( 'wp-config.php 沒有設定 AUTH_KEY，無法加密保存 API 金鑰，這次沒有儲存。', 'ys-translatepress-addons' ) );
        }
        $tag = '';
        try {
            $iv     = random_bytes( self::IV );
            $sealed = openssl_encrypt( $plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );
        } catch ( \Throwable $e ) {
            $sealed = false;
        }
        if ( ! is_string( $sealed ) || '' === $sealed ) {
            throw new \RuntimeException( __( 'API 金鑰加密失敗，這次沒有儲存。', 'ys-translatepress-addons' ) );
        }
        return self::PREFIX . base64_encode( $iv . $tag . $sealed );
    }

    /**
     * 解開；解不開（網站的加密金鑰換過、主機缺 OpenSSL、內容被改過）回空字串
     */
    public static function open( #[\SensitiveParameter] string $stored ): string {
        if ( ! self::is_sealed( $stored ) ) {
            return $stored;
        }
        $key = self::ready() ? self::key() : null;
        $raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
        if ( null === $key || ! is_string( $raw ) || strlen( $raw ) <= self::IV + self::TAG ) {
            return '';
        }
        $plain = openssl_decrypt( substr( $raw, self::IV + self::TAG ), self::CIPHER, $key, OPENSSL_RAW_DATA, substr( $raw, 0, self::IV ), substr( $raw, self::IV, self::TAG ) );
        return is_string( $plain ) ? $plain : '';
    }

    private static function key(): ?string {
        foreach ( [ 'YS_ECOMMERCE_ENCRYPTION_KEY', 'AUTH_KEY' ] as $name ) {
            if ( defined( $name ) ) {
                $value = (string) constant( $name );
                // 核心也是有定義就用；WordPress 範例檔的預設字、空的不能當金鑰
                return '' === $value || 'put your unique phrase here' === $value ? null : hash( 'sha256', $value, true );
            }
        }
        return null;
    }
}
