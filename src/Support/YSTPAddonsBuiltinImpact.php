<?php
/**
 * 內建譯文與站上譯文的差別：設定頁「保留現有／用內建覆蓋」各影響幾句
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

use YangSheep\TPAddons\Modules\AiTranslate\YSTPAddonsTranslationService;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsBuiltinImpact {

    /** 一次查詢的句數 */
    private const BATCH = 500;

    /** TranslatePress「機器翻譯」「人工核可」的狀態值 */
    private const STATUS_MACHINE = 1;
    private const STATUS_HUMAN   = 2;

    /**
     * @return array{total: int, store: int, different: int, reviewed: int, imported: int}|null
     *         total 內建收錄幾句；store 站上已經有譯文的；different 站上的寫法和內建不同的，其中 reviewed 人工核可過；
     *         imported 以前匯入、還沒清掉的 Gettext（見 YSTPAddonsImportedGettextCleaner）。
     *         這個語言沒有內建譯文時回 null
     */
    public static function for_language( string $language ): ?array {
        $pack = YSTPAddonsBuiltinPacks::for_language( $language );
        if ( null === $pack ) {
            return null;
        }
        global $wpdb;
        $originals = $pack->originals();
        $store     = [];
        $different = [];
        $reviewed  = [];
        $imported  = [];
        $compare   = static function ( $rows ) use ( $pack, &$store, &$different, &$reviewed ): void {
            foreach ( is_array( $rows ) ? $rows : [] as $row ) {
                $original = (string) $row->original;
                $builtin  = $pack->literal( $original );
                if ( null === $builtin || (string) $row->translated === $original ) {
                    continue;
                }
                $store[ $original ] = true;
                if ( trim( html_entity_decode( (string) $row->translated, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) !== trim( $builtin ) ) {
                    $different[ $original ] = true;
                    if ( self::STATUS_HUMAN === (int) $row->status ) {
                        $reviewed[ $original ] = true;
                    }
                }
            }
        };

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名由語言碼組成並先確認存在，佔位符數量與值相同。
        $table = YSTPAddonsTranslationService::dictionary_table( YSTPAddonsTP::default_language(), $language );
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
            foreach ( array_chunk( $originals, self::BATCH ) as $batch ) {
                $in = implode( ', ', array_fill( 0, count( $batch ), '%s' ) );
                $compare( $wpdb->get_results( $wpdb->prepare( "SELECT original, translated, status FROM `{$table}` WHERE original IN ( {$in} ) AND status <> 0 AND translated <> ''", $batch ) ) );
            }
        }
        $table = YSTPAddonsTranslationService::gettext_table( $language );
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT original, translated, status FROM `{$table}` WHERE domain LIKE %s AND status <> 0 AND translated <> ''", YSTPAddonsBuiltinTranslation::DOMAIN_PREFIX . '%' ) );
            $compare( $rows );
            foreach ( YSTPAddonsImportedGettextCleaner::LANGUAGE === $language && is_array( $rows ) ? $rows : [] as $row ) {
                if ( in_array( (int) $row->status, [ self::STATUS_MACHINE, self::STATUS_HUMAN ], true ) && YSTPAddonsImportedGettextCleaner::matches( (string) $row->original, (string) $row->translated ) ) {
                    $imported[ (string) $row->original ] = true;
                }
            }
        }
        // phpcs:enable

        return [
            'total'     => count( $originals ),
            'store'     => count( $store ),
            'different' => count( $different ),
            'reviewed'  => count( $reviewed ),
            'imported'  => count( $imported ),
        ];
    }
}
