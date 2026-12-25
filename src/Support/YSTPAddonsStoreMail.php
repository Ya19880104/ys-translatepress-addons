<?php
/**
 * 寄給店家的信維持網站的預設語言
 *
 * TranslatePress 在 wp_mail 把整封信照頁面語言翻一次，收件人是網站使用者時改照那個人的語言。顧客在英文頁下單時，
 * 店家的新訂單通知因此變成英文，信裡沒看過的字（含顧客的姓名、地址）也會存進字串表。
 *
 * 第一位收件人是網站管理員信箱、或 YS CART 設定裡的商店信箱時，寄信期間把 TranslatePress 的語言改成預設語言：
 * TranslatePress 只拿掉自己的標記，不翻、也不存。寄完還原，頁面與接著寄的顧客信照常。
 * 濾器 ys_tp_is_store_mail 可以改變一封信算不算店家信（例如另外設定的倉庫通知信箱）。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsStoreMail {

    /** 正在寄店家信 */
    private bool $sending = false;

    /** @var mixed 寄信前 TranslatePress 的頁面語言 */
    private $page_language = null;

    public function boot(): void {
        // TranslatePress 翻信掛在 1，翻完馬上還原：排在後面的外掛出錯、請求又繼續時，頁面才不會停在預設語言
        add_filter( 'wp_mail', [ $this, 'before' ], 0 );
        add_filter( 'wp_mail', [ $this, 'after' ], 2 );
    }

    /**
     * @param mixed $args wp_mail 的參數
     * @return mixed
     */
    public function before( $args ) {
        // 上一封寄到一半出錯時還沒還原
        $this->after( null );
        if ( YSTPAddonsTP::is_available() && $this->is_store_mail( $args ) ) {
            $this->sending       = true;
            $this->page_language = $GLOBALS['TRP_LANGUAGE'] ?? null;
            // TranslatePress 會依收件人、來源頁再改一次語言，所以每次翻之前最後再設一次
            add_filter( 'trp_before_translate_content', [ $this, 'use_default_language' ], PHP_INT_MAX );
            $this->use_default_language( null );
        }
        return $args;
    }

    /**
     * @param mixed $args wp_mail 的參數
     * @return mixed
     */
    public function after( $args ) {
        if ( $this->sending ) {
            $this->sending = false;
            remove_filter( 'trp_before_translate_content', [ $this, 'use_default_language' ], PHP_INT_MAX );
            $GLOBALS['TRP_LANGUAGE'] = $this->page_language;
        }
        return $args;
    }

    /**
     * @param mixed $output 要翻的內容，原樣回傳
     * @return mixed
     */
    public function use_default_language( $output ) {
        $GLOBALS['TRP_LANGUAGE'] = YSTPAddonsTP::default_language();
        return $output;
    }

    /**
     * 和 TranslatePress 一樣只看第一位收件人
     *
     * @param mixed $args
     */
    private function is_store_mail( $args ): bool {
        $to    = is_array( $args ) ? ( $args['to'] ?? '' ) : '';
        $to    = is_array( $to ) ? reset( $to ) : $to;
        $store = is_string( $to ) && 1 === preg_match( '/[^\s<>,;"]+@[^\s<>,;"]+/', $to, $found )
            && in_array( strtolower( $found[0] ), YSTPAddonsPersonalData::site_emails(), true );
        return (bool) apply_filters( 'ys_tp_is_store_mail', $store, $args );
    }
}
