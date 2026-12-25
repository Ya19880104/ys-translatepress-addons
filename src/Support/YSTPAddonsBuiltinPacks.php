<?php
/**
 * 內建譯文的登記與生效條件
 *
 * 內建譯文只在顯示時使用：
 * - 目前頁面語言有內建譯文（目前只有英文），而且 TranslatePress 的預設語言是中文、不是目前頁面的語言
 * - 網站語言（WordPress「網站語言」）設成英文、但沒有用 TranslatePress 切換語言時不生效
 * - 不掛 gettext 濾器、不附語言檔：外掛執行 __() 拿到的還是中文，寫進訂單、備註、日誌與資料庫的字不會變成英文
 * - 本外掛的 AI 翻譯也不處理這些外掛的程式字串，理由相同（YSTPAddonsTranslationService）
 *
 * 預設兩包：YS CART、自選口味外掛（啟用時才用）。
 * 附加外掛可以各自登記一包（濾器 ys_tp_builtin_packs），外掛代號用它的 gettext 網域，格式：
 *   $packs['外掛代號'] = [
 *       'active'    => 是否啟用（布林值）,
 *       'languages' => [ 'en' => 資料檔完整路徑（回傳陣列的 PHP 檔）或 [ '原文' => '譯文' ] ],
 *   ];
 * 語言鍵是完整語言碼（en_US）或語言（en，涵蓋 en_US、en_GB 等）。同一句有好幾包都收錄時，用先登記的那包。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsBuiltinPacks {

    /** 內建譯文的原文語言 */
    private const SOURCE = 'zh';

    /** @var array<string, YSTPAddonsBuiltinPack|null> 語言 => 合併後的譯文（null＝沒有） */
    private static array $loaded = [];

    /** @var array<string, list<string>> 語言 => 有收錄這個語言的外掛代號 */
    private static array $domains = [];

    /**
     * 目前這個頁面要用的內建譯文；不該生效時回 null
     */
    public static function current(): ?YSTPAddonsBuiltinPack {
        if ( ! YSTPAddonsTP::is_available() ) {
            return null;
        }
        $language = YSTPAddonsTP::current_language();
        return self::is_target( $language ) ? self::for_language( $language ) : null;
    }

    /**
     * 網站啟用的語言裡，有內建譯文可用的（設定頁用）
     *
     * @return list<string>
     */
    public static function languages(): array {
        return array_values( array_filter(
            YSTPAddonsTP::published_language_codes(),
            static fn( $language ) => is_string( $language ) && self::is_target( $language ) && null !== self::for_language( $language )
        ) );
    }

    /**
     * 這個語言有內建譯文的外掛代號（與外掛的 gettext 網域相同）；內建譯文在這個語言不作用時回空陣列
     *
     * @return list<string>
     */
    public static function domains( string $language ): array {
        return self::is_target( $language ) && null !== self::for_language( $language ) ? self::$domains[ $language ] : [];
    }

    /**
     * 預設語言是中文，而且這個語言不是預設語言
     */
    private static function is_target( string $language ): bool {
        $default = YSTPAddonsTP::settings()['default-language'] ?? null;
        return is_string( $default ) && $language !== $default && self::is_language( $default, self::SOURCE );
    }

    /**
     * 某個語言的內建譯文（各包合併，每個請求載入一次）；沒有、或被濾器關閉時回 null
     */
    public static function for_language( string $language ): ?YSTPAddonsBuiltinPack {
        if ( '' === $language || ! apply_filters( 'ys_tp_builtin_translations_enabled', true, $language ) ) {
            return null;
        }
        if ( ! array_key_exists( $language, self::$loaded ) ) {
            $strings = [];
            $domains = [];
            foreach ( self::packs() as $key => $pack ) {
                $one = apply_filters( 'ys_tp_builtin_strings', self::strings( $pack, $language ), $language, (string) $key );
                if ( is_array( $one ) && [] !== $one ) {
                    $strings  += $one;
                    $domains[] = (string) $key;
                }
            }
            self::$domains[ $language ] = $domains;
            self::$loaded[ $language ]  = [] === $strings ? null : new YSTPAddonsBuiltinPack( $strings );
        }
        return self::$loaded[ $language ];
    }

    /**
     * 清掉這個請求載入過的譯文
     */
    public static function reset(): void {
        self::$loaded  = [];
        self::$domains = [];
    }

    /**
     * 已啟用的各包；YS CART 那包在最前面
     *
     * @return array<string|int, array{languages: array<string, mixed>}>
     */
    private static function packs(): array {
        $packs = apply_filters( 'ys_tp_builtin_packs', [
            'ys-cart' => [
                'active'    => defined( 'YS_ECOMMERCE_VERSION' ),
                'languages' => [ 'en' => YS_TP_PLUGIN_DIR . 'languages/builtin/ys-cart-en.php' ],
            ],
            'ys-cart-flavor-kit' => [
                'active'    => class_exists( '\YangSheep\YSCartFlavorKit\Plugin', false ),
                'languages' => [ 'en' => YS_TP_PLUGIN_DIR . 'languages/builtin/ys-cart-flavor-kit-en.php' ],
            ],
        ] );
        return is_array( $packs )
            ? array_filter( $packs, static fn( $pack ) => is_array( $pack ) && ! empty( $pack['active'] ) && is_array( $pack['languages'] ?? null ) )
            : [];
    }

    /**
     * 一包裡這個語言的譯文：先找完整語言碼，再找語言
     *
     * @param array{languages: array<string, mixed>} $pack
     * @return array<string, string>
     */
    private static function strings( array $pack, string $language ): array {
        $source = $pack['languages'][ $language ] ?? $pack['languages'][ strtolower( (string) strtok( $language, '_' ) ) ] ?? null;
        if ( is_string( $source ) ) {
            $source = is_file( $source ) ? include $source : null;
        }
        return is_array( $source ) ? $source : [];
    }

    private static function is_language( string $code, string $language ): bool {
        return 1 === preg_match( '/^' . $language . '(?:[_-]|$)/i', $code );
    }
}
