<?php
/**
 * 用本外掛的切換器時，不載入 TranslatePress 內建切換器的樣式與腳本
 *
 * TranslatePress 第二版切換器在每一頁的 <head> 載入 trp-language-switcher-v2.css 與 trp-frontend-language-switcher.js，
 * 頁面上沒有它的切換器時用不到。頁面內容要到輸出完才知道放了哪些切換器，所以在整頁輸出完、送出前拿掉這兩個標籤，條件是：
 * - 頁面上有本外掛的切換器
 * - 頁面上沒有任何 TranslatePress 的切換器（短代碼、選單、浮動、頁面編輯器元件；凡是 class 以 trp- 開頭的都算）
 *
 * 其他頁面、翻譯編輯器、分段送出的內容一律原樣輸出。
 * 濾器 ys_tp_disable_native_switcher_assets 回傳 false 可以關掉這個行為。
 *
 * @package YangSheep\TPAddons\Modules\LanguageSwitcher
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Modules\LanguageSwitcher;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsNativeSwitcherAssets {

    /** TranslatePress 內建切換器的樣式與腳本標籤 */
    private const TAGS = [
        '~<link\b[^>]*\sid=(["\'])trp-language-switcher-v2-css\1[^>]*>\s*~i',
        '~<script\b[^>]*\sid=(["\'])trp-language-switcher-js-v2-js\1[^>]*>\s*</script>\s*~i',
    ];

    public function boot(): void {
        // 最晚開始緩衝：最先結束，拿到的是這一頁的完整內容，TranslatePress 與快取外掛接著處理
        add_action( 'template_redirect', [ $this, 'start' ], PHP_INT_MAX );
    }

    public function start(): void {
        if ( isset( $_REQUEST['trp-edit-translation'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 只判斷是不是翻譯編輯器，不使用請求內容。
            || is_feed() || ! apply_filters( 'ys_tp_disable_native_switcher_assets', true ) ) {
            return;
        }
        ob_start( [ $this, 'filter_buffer' ] );
    }

    /**
     * 輸出緩衝的回呼：只處理一次送出的完整頁面，分段送出或被清掉的內容原樣回傳
     *
     * @param string $html
     * @param int    $phase PHP_OUTPUT_HANDLER_* 的組合
     */
    public function filter_buffer( $html, $phase = 0 ) {
        $whole = PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL;
        return is_string( $html ) && $whole === ( $phase & $whole ) ? self::remove( $html ) : $html;
    }

    /**
     * 拿掉用不到的標籤；條件不符時原樣回傳
     */
    public static function remove( string $html ): string {
        if ( 1 !== preg_match( '~\sclass=(["\'])ystp-ls[ "\']~', $html ) ) {
            return $html;
        }
        $without = preg_replace( self::TAGS, '', $html );
        if ( ! is_string( $without ) || $without === $html
            || 1 === preg_match( '~\sclass=(?:"[^"]*(?<=["\s])trp[-_](?!wrap\b)|\'[^\']*(?<=[\'\s])trp[-_](?!wrap\b))~i', $without ) ) {
            return $html;
        }
        return $without;
    }
}
