<?php
/**
 * YS CART 結構化資料（JSON-LD）裡的名稱與說明
 *
 * JSON-LD 寫在 <script> 裡，TranslatePress 不翻，所以英文頁給搜尋引擎的商品名、說明、分類名稱還是中文。
 * YS CART 3.0.6 起輸出前會經過 ys_ec_seo_text 濾器（$text 是資料庫存的原值，說明可能含 HTML），這裡換成
 * 目前頁面語言的譯文：先用店家在 TranslatePress 填的（與頁面上同一筆），再用內建譯文，都沒有時回原值。
 *
 * - 只處理 schema。標題與 meta 標籤（context 為 title、meta）由 TranslatePress 處理，原樣回傳
 * - 說明依標籤與換行分段，一段一段查（TranslatePress 也是這樣收錄頁面文字的）；沒有譯文的段落照原文
 * - 預設語言頁、TranslatePress 不可用、出錯時回原值
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsSchemaText {

    /** YS CART 的濾器名稱 */
    public const FILTER = 'ys_ec_seo_text';

    /** @var array<string, string> 「語言|原文」 => 結果（同一頁常重複用到同一段） */
    private array $cache = [];

    public function boot(): void {
        add_filter( self::FILTER, [ $this, 'translate' ], 10, 3 );
    }

    /**
     * ys_ec_seo_text
     *
     * @param mixed $text    資料庫存的原值
     * @param mixed $context schema、meta、title
     * @param mixed $args    object_type、object_id、field、locale（不使用）
     * @return mixed
     */
    public function translate( $text, $context = '', $args = [] ) {
        if ( ! is_string( $text ) || 'schema' !== $context || '' === trim( $text ) || ! YSTPAddonsTP::is_available() ) {
            return $text;
        }
        $language = YSTPAddonsTP::current_language();
        if ( $language === YSTPAddonsTP::default_language() || ! in_array( $language, YSTPAddonsTP::published_language_codes(), true ) ) {
            return $text;
        }
        $key = $language . '|' . $text;
        if ( ! isset( $this->cache[ $key ] ) ) {
            try {
                $this->cache[ $key ] = $this->segments( $text, $language );
            } catch ( \Throwable $e ) {
                return $text;
            }
        }
        return $this->cache[ $key ];
    }

    /**
     * 依標籤與換行分段，各段換成譯文
     */
    private function segments( string $text, string $language ): string {
        $parts = preg_split( '/(<[^>]*>|\s*\R\s*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            return $text;
        }
        $wanted = [];
        foreach ( $parts as $i => $part ) {
            if ( 0 === $i % 2 && 1 === preg_match( '/\p{L}/u', $part ) ) {
                $wanted[ $i ] = trim( $part );
            }
        }
        $store = YSTPAddonsStoreTranslations::find( $wanted, $language );
        $pack  = YSTPAddonsBuiltinPacks::current();
        foreach ( $wanted as $i => $part ) {
            $found = $store[ $part ] ?? $store[ esc_html( $part ) ] ?? ( null === $pack ? null : $pack->translate( $part, YSTPAddonsBuiltinPack::PAGE ) );
            $plain = null === $found ? '' : YSTPAddonsStoreTranslations::plain( $found );
            if ( '' !== $plain ) {
                // YS CART 之後會去掉標籤：譯文裡的 < 要保留成文字
                $parts[ $i ] = str_replace( $part, 1 === count( $parts ) ? $plain : str_replace( '<', '&lt;', $plain ), $parts[ $i ] );
            }
        }
        return implode( '', $parts );
    }
}
