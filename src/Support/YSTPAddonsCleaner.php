<?php
/**
 * 清理 TranslatePress 翻譯資料的共用部分
 *
 * 總覽頁的清理工具分兩段：先 scan() 列出每一筆（原文、譯文、原因），店家取消不要清的，再把留下的原文交給 remove()。
 * 資料可能很多，scan() 每次請求只做大約一秒，回傳接下去的位置，由頁面接著呼叫；全程只讀，不影響網站。
 *
 * @package YangSheep\TPAddons\Support
 * @since   0.18.6
 */

namespace YangSheep\TPAddons\Support;

defined( 'ABSPATH' ) || exit;

abstract class YSTPAddonsCleaner {

    /** 每次請求大約做幾秒 */
    protected const SECONDS = 1.0;

    /** 一次寫幾列、一次查幾個值 */
    protected const BATCH = 500;

    /** TranslatePress 的狀態值：未翻譯、人工核可 */
    protected const STATUS_NONE  = 0;
    protected const STATUS_HUMAN = 2;

    /**
     * 往下檢查一段
     *
     * @param string $cursor 上一次回傳的位置；空字串＝從頭開始
     * @return array{items: list<array{text: string, translations: list<array{language: string, text: string}>, reason: string, checked: bool}>, cursor: string, percent: int} cursor 是空字串＝做完了
     * @throws \RuntimeException 位置過期或不對，訊息可以直接給店家看
     */
    abstract public function scan( string $cursor ): array;

    /**
     * 清掉這些原文的資料
     *
     * @param list<string> $texts
     * @return int 清了幾筆（同一段原文算一筆）
     */
    abstract public function remove( array $texts ): int;

    /**
     * 存在的資料表
     *
     * @return list<string>
     */
    protected function tables( string $name, bool $prefix = false ): array {
        global $wpdb;
        $found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . $name ) . ( $prefix ? '%' : '' ) ) );
        return array_values( array_filter( is_array( $found ) ? $found : [], static fn( $table ) => is_string( $table ) && 1 === preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) );
    }

    /**
     * 查原文是這幾句的資料列；資料表的定序把「…」與「...」、大小寫當成同一句，所以查回來再逐位元比對
     *
     * @param list<string> $texts
     * @param string       $columns 要讀的欄位，含 id 與 original
     * @param string       $where   其他條件（本外掛的固定字串）
     * @return list<object>
     */
    protected function rows_of( string $table, array $texts, string $columns, string $where = '' ): array {
        global $wpdb;
        $wanted = array_fill_keys( $texts, true );
        $out    = [];
        foreach ( array_chunk( array_map( 'strval', array_keys( $wanted ) ), self::BATCH ) as $batch ) {
            $in = implode( ', ', array_fill( 0, count( $batch ), '%s' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名來自 SHOW TABLES 並檢查過字元，佔位符數量與值相同。
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM `{$table}` WHERE original IN ( {$in} ){$where}", $batch ) );
            foreach ( is_array( $rows ) ? $rows : [] as $row ) {
                if ( isset( $wanted[ (string) $row->original ] ) ) {
                    $out[] = $row;
                }
            }
        }
        return $out;
    }

    /**
     * 資料表最大的編號（算進度用）
     */
    protected function last_id( string $table, string $id = 'id' ): int {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- 表名與欄位名都是本外掛組成的。
        return (int) $wpdb->get_var( "SELECT MAX( {$id} ) FROM `{$table}`" );
    }

    /**
     * 字串表的語言名稱
     *
     * @param string $suffix 表名結尾的語言碼（小寫）
     */
    protected static function language_name( string $suffix ): string {
        foreach ( YSTPAddonsTP::languages() as $code => $name ) {
            if ( strtolower( (string) $code ) === $suffix ) {
                return (string) $name;
            }
        }
        return $suffix;
    }

    /**
     * 直接改資料表不會經過 TranslatePress 的寫入方法，它的動態翻譯快取要另外更新
     */
    protected function refresh_translatepress(): void {
        if ( class_exists( 'TRP_Dynamic_Cache' ) && method_exists( 'TRP_Dynamic_Cache', 'invalidate' ) ) {
            \TRP_Dynamic_Cache::invalidate();
        }
    }
}
