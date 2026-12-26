<?php
/**
 * 後台 AJAX 處理器
 *
 * - ys_tp_save_settings  ：通用設定儲存（存自訂資料表）
 * - ys_tp_toggle_module  ：啟用／停用功能模組
 * - ys_tp_cleanup        ：清理翻譯資料（檢查列出每一筆、清除勾選的）
 *
 * @package YangSheep\TPAddons\Admin
 * @since   0.1.0
 */

namespace YangSheep\TPAddons\Admin;

use YangSheep\TPAddons\Database\YSTPAddonsSettingsRepo;
use YangSheep\TPAddons\Support\YSTPAddonsModules;
use YangSheep\TPAddons\Support\YSTPAddonsMigration;
use YangSheep\TPAddons\Support\YSTPAddonsCompat;
use YangSheep\TPAddons\Support\YSTPAddonsImportedGettextCleaner;
use YangSheep\TPAddons\Support\YSTPAddonsPersonalDataCleaner;
use YangSheep\TPAddons\Support\YSTPAddonsSecret;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsAjaxHandler {

    public function __construct() {
        add_action( 'wp_ajax_ys_tp_save_settings', [ $this, 'save_settings' ] );
        add_action( 'wp_ajax_ys_tp_toggle_module', [ $this, 'toggle_module' ] );
        add_action( 'wp_ajax_ys_tp_migrate', [ $this, 'migrate' ] );
        add_action( 'wp_ajax_ys_tp_cleanup', [ $this, 'cleanup' ] );
    }

    /**
     * 共用安全檢查（nonce + 權限）
     */
    private function guard(): void {
        if ( ! check_ajax_referer( 'ys_tp_nonce', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( '安全驗證失敗', 'ys-translatepress-addons' ) ], 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( '權限不足', 'ys-translatepress-addons' ) ], 403 );
        }
    }

    /**
     * 遞迴清理輸入
     *
     * @param mixed $data
     * @return mixed
     */
    private function clean( $data ) {
        if ( is_array( $data ) ) {
            return array_map( [ $this, 'clean' ], $data );
        }
        return sanitize_text_field( $data );
    }

    /**
     * 儲存設定（AJAX）
     */
    public function save_settings(): void {
        $this->guard();

        // 取原始值（已 unslash，尚未清理）以便依欄位型別分別清理
        $raw = isset( $_POST['settings'] ) && is_array( $_POST['settings'] )
            ? wp_unslash( $_POST['settings'] )
            : [];

        if ( empty( $raw ) ) {
            wp_send_json_error( [ 'message' => __( '沒有收到設定資料', 'ys-translatepress-addons' ) ] );
        }

        // 多行欄位（保留換行）
        $multiline = [ 'ai_prompt' ];

        $values = [];
        foreach ( $raw as $key => $value ) {
            $safe_key = sanitize_key( $key );
            if ( '' === $safe_key ) {
                continue;
            }
            // API 金鑰加密保存；留空表示「保留既有」，不覆寫
            if ( YSTPAddonsSettingsRepo::is_secret( $safe_key ) ) {
                $secret = is_string( $value ) ? sanitize_text_field( $value ) : '';
                if ( '' !== $secret ) {
                    try {
                        $values[ $safe_key ] = YSTPAddonsSecret::seal( $secret );
                    } catch ( \RuntimeException $e ) {
                        wp_send_json_error( [ 'message' => $e->getMessage() ] );
                    }
                }
                continue;
            }

            if ( is_array( $value ) ) {
                $clean = $this->clean( $value );
            } elseif ( in_array( $safe_key, $multiline, true ) ) {
                $clean = sanitize_textarea_field( (string) $value );
            } else {
                $clean = sanitize_text_field( (string) $value );
            }

            $values[ $safe_key ] = $clean;
        }

        $saved_keys = array_keys( array_filter( $values, static fn( $value, $key ) => YSTPAddonsSettingsRepo::set( (string) $key, $value ), ARRAY_FILTER_USE_BOTH ) );

        /**
         * 設定已儲存（供模組據此失效快取，如內容語言規則的隱藏清單）
         *
         * @param string[] $saved_keys 本次儲存的鍵名
         */
        do_action( 'ys_tp_settings_saved', $saved_keys );

        if ( count( $saved_keys ) < count( $values ) ) {
            wp_send_json_error( [ 'message' => __( '設定沒有寫進資料庫，請再按一次儲存。', 'ys-translatepress-addons' ) ] );
        }
        wp_send_json_success( [ 'message' => __( '已儲存', 'ys-translatepress-addons' ) ] );
    }

    /**
     * 啟用／停用模組（AJAX）
     */
    public function toggle_module(): void {
        $this->guard();

        $module  = isset( $_POST['module'] ) ? sanitize_key( wp_unslash( $_POST['module'] ) ) : '';
        $enabled = isset( $_POST['enabled'] ) ? (bool) absint( $_POST['enabled'] ) : false;

        $meta = YSTPAddonsModules::get( $module );
        if ( ! $meta ) {
            wp_send_json_error( [ 'message' => __( '未知的模組', 'ys-translatepress-addons' ) ] );
        }

        YSTPAddonsModules::set_status( $module, $enabled );

        // 停用 AI 翻譯模組時清除背景排程
        if ( 'ai_translate' === $module && ! $enabled
            && class_exists( '\YangSheep\TPAddons\Modules\AiTranslate\YSTPAddonsCron' ) ) {
            \YangSheep\TPAddons\Modules\AiTranslate\YSTPAddonsCron::clear();
        }

        wp_send_json_success( [
            'message' => $enabled
                ? __( '模組已啟用', 'ys-translatepress-addons' )
                : __( '模組已停用', 'ys-translatepress-addons' ),
            'module'  => $module,
            'enabled' => $enabled,
            'page'    => (string) ( $meta['page'] ?? '' ),
        ] );
    }

    /**
     * 清理翻譯資料（AJAX）
     *
     * kind＝要清理的項目。送 cursor 時往下檢查一段，回傳這一段找到的每一筆與接下去的位置；送 texts（JSON 陣列）時清除這些原文。
     */
    public function cleanup(): void {
        $this->guard();

        $kind = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
        if ( 'personal' === $kind ) {
            $cleaner = new YSTPAddonsPersonalDataCleaner();
        } elseif ( 'imported' === $kind ) {
            $cleaner = new YSTPAddonsImportedGettextCleaner();
        } else {
            wp_send_json_error( [ 'message' => __( '沒有這個項目', 'ys-translatepress-addons' ) ] );
        }

        if ( isset( $_POST['texts'] ) ) {
            // 原文要一字不差才對得上資料表，不做清理；只拿來比對，不會輸出
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $texts = json_decode( (string) wp_unslash( $_POST['texts'] ), true );
            wp_send_json_success( [ 'removed' => $cleaner->remove( is_array( $texts ) ? array_values( array_filter( $texts, 'is_string' ) ) : [] ) ] );
        }

        try {
            $result = $cleaner->scan( isset( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '' );
        } catch ( \RuntimeException $e ) {
            $result = null;
            $error  = $e->getMessage();
        }
        if ( null === $result ) {
            wp_send_json_error( [ 'message' => $error ] );
        }
        wp_send_json_success( $result );
    }

    /**
     * 沿用既有翻譯設定（AJAX）
     *
     * 偵測既有的翻譯網址 slug 與選單語言資料，轉為本外掛欄位並啟用對應模組。
     */
    public function migrate(): void {
        $this->guard();

        $report  = YSTPAddonsMigration::run();
        $summary = YSTPAddonsCompat::format_report( $report );

        wp_send_json_success( [
            'message' => '' !== $summary
                ? sprintf(
                    /* translators: %s: 沿用結果摘要 */
                    __( '已沿用既有設定：%s', 'ys-translatepress-addons' ),
                    $summary
                )
                : __( '未偵測到可沿用的既有翻譯網址 slug 或選單語言設定。', 'ys-translatepress-addons' ),
            'report'  => $report,
        ] );
    }
}
