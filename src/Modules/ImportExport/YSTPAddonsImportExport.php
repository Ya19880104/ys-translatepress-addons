<?php
/**
 * 模組：翻譯匯出／匯入
 *
 * 將 TranslatePress 的 dictionary／gettext 翻譯匯出為 JSON，外部編修後再匯入。
 *
 * @package YangSheep\TPAddons\Modules\ImportExport
 * @since   0.4.0
 */

namespace YangSheep\TPAddons\Modules\ImportExport;

use YangSheep\TPAddons\Modules\YSTPAddonsModuleInterface;
use YangSheep\TPAddons\Support\YSTPAddonsTP;
use YangSheep\TPAddons\Modules\AiTranslate\YSTPAddonsTranslationService;

defined( 'ABSPATH' ) || exit;

class YSTPAddonsImportExport implements YSTPAddonsModuleInterface {

    public function boot(): void {
        if ( is_admin() ) {
            add_action( 'wp_ajax_ys_tp_io_export', [ $this, 'export' ] );
            add_action( 'wp_ajax_ys_tp_io_import', [ $this, 'import' ] );
        }
    }

    /* ───────────── 匯出 ───────────── */

    public function export(): void {
        if ( ! current_user_can( 'manage_options' )
            || ! wp_verify_nonce( isset( $_GET['nonce'] ) ? sanitize_key( wp_unslash( $_GET['nonce'] ) ) : '', 'ys_tp_io' ) ) {
            wp_die( esc_html__( '安全驗證失敗', 'ys-translatepress-addons' ), 403 );
        }

        $only_translated = ! empty( $_GET['only_translated'] );
        $data            = $this->build_export( $only_translated );
        $json            = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

        nocache_headers();
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="ys-tp-translations-' . gmdate( 'Ymd-His' ) . '.json"' );
        header( 'Content-Length: ' . strlen( (string) $json ) );
        echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /**
     * 組裝匯出資料
     *
     * @return array<string, mixed>
     */
    private function build_export( bool $only_translated ): array {
        global $wpdb;
        $source = YSTPAddonsTP::default_language();

        $out = [
            'plugin'       => 'ys-translatepress-addons',
            'version'      => YS_TP_VERSION,
            'site'         => home_url( '/' ),
            'source_lang'  => $source,
            'exported_at'  => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
            'languages'    => [],
        ];

        foreach ( YSTPAddonsTranslationService::target_languages() as $target ) {
            $cond = $only_translated ? " AND status <> 0 AND translated <> ''" : '';

            $dict_table = YSTPAddonsTranslationService::dictionary_table( $source, $target );
            $gx_table   = YSTPAddonsTranslationService::gettext_table( $target );

            $dictionary = [];
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $dict_table ) ) ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $rows = $wpdb->get_results( "SELECT original, translated, status FROM `$dict_table` WHERE original <> ''{$cond}", ARRAY_A );
                foreach ( (array) $rows as $r ) {
                    $dictionary[] = [ 'original' => $r['original'], 'translated' => $r['translated'], 'status' => (int) $r['status'] ];
                }
            }

            $gettext = [];
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $gx_table ) ) ) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $rows = $wpdb->get_results( "SELECT original, translated, domain, status FROM `$gx_table` WHERE original <> ''{$cond}", ARRAY_A );
                foreach ( (array) $rows as $r ) {
                    $gettext[] = [ 'original' => $r['original'], 'translated' => $r['translated'], 'domain' => $r['domain'], 'status' => (int) $r['status'] ];
                }
            }

            $out['languages'][ $target ] = [ 'dictionary' => $dictionary, 'gettext' => $gettext ];
        }

        return $out;
    }

    /* ───────────── 匯入 ───────────── */

    /** TranslatePress「人工核可」的狀態值 */
    private const STATUS_HUMAN = 2;

    /** 一次查詢、一次寫入的句數 */
    private const BATCH = 200;

    /**
     * 匯入（AJAX）；dry_run＝1 時只算各影響幾句，不寫資料庫
     */
    public function import(): void {
        if ( ! check_ajax_referer( 'ys_tp_nonce', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( '安全驗證失敗', 'ys-translatepress-addons' ) ], 403 );
        }
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( '權限不足', 'ys-translatepress-addons' ) ], 403 );
        }
        if ( empty( $_FILES['file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['file']['tmp_name'] ) ) {
            wp_send_json_error( [ 'message' => __( '未收到檔案', 'ys-translatepress-addons' ) ] );
        }

        $raw  = file_get_contents( $_FILES['file']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $data = json_decode( (string) $raw, true );

        if ( ! is_array( $data ) || empty( $data['languages'] ) || ! is_array( $data['languages'] ) ) {
            wp_send_json_error( [ 'message' => __( 'JSON 格式不正確或無翻譯資料', 'ys-translatepress-addons' ) ] );
        }

        $override = 'override' === sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) );
        wp_send_json_success( $this->run( $data, $override, ! empty( $_POST['dry_run'] ) ) );
    }

    /**
     * 套用匯入
     *
     * @param array<string, mixed> $data     匯出檔的內容
     * @param bool                 $override 已經有譯文的也換成檔案裡的；預設只補還沒翻的
     * @param bool                 $dry_run  只算句數，不寫資料庫
     * @return array<string, int|string> updated 更新幾句；fill 還沒翻的、replace 已經有不同譯文的（其中 reviewed 人工核可過）、
     *                                   same 譯文已經相同、absent 網站上還沒出現過；message、keep_text、override_text 顯示用
     */
    public function run( array $data, bool $override, bool $dry_run ): array {
        global $wpdb;
        $source = YSTPAddonsTP::default_language();
        $valid  = YSTPAddonsTP::published_language_codes();
        $counts = [ 'updated' => 0, 'fill' => 0, 'replace' => 0, 'reviewed' => 0, 'same' => 0, 'absent' => 0 ];

        foreach ( is_array( $data['languages'] ?? null ) ? $data['languages'] : [] as $target => $payload ) {
            $target = (string) $target;
            if ( ! in_array( $target, $valid, true ) || $target === $source || ! is_array( $payload ) ) {
                continue;
            }

            $map = [
                'dictionary' => YSTPAddonsTranslationService::dictionary_table( $source, $target ),
                'gettext'    => YSTPAddonsTranslationService::gettext_table( $target ),
            ];

            foreach ( $map as $kind => $table ) {
                if ( empty( $payload[ $kind ] ) || ! is_array( $payload[ $kind ] ) || ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
                    continue;
                }
                $entries = array_values( array_filter( $payload[ $kind ], [ self::class, 'is_entry' ] ) );
                foreach ( array_chunk( $entries, self::BATCH ) as $batch ) {
                    $write = $this->compare( $batch, $table, 'gettext' === $kind, $override, $counts );
                    if ( ! $dry_run && [] !== $write ) {
                        $counts['updated'] += $this->write( $write, $table, $target, 'gettext' === $kind );
                    }
                }
            }
        }

        $total = $counts['fill'] + $counts['replace'];
        return $counts + [
            /* translators: %d: 句數 */
            'message'       => sprintf( __( '匯入完成，更新 %d 句。', 'ys-translatepress-addons' ), $counts['updated'] ),
            /* translators: 1: 還沒翻的句數 2: 已經有譯文的句數 */
            'keep_text'     => sprintf( __( '補上還沒翻的 %1$d 句，已經有譯文的 %2$d 句不動。', 'ys-translatepress-addons' ), $counts['fill'], $counts['replace'] ),
            /* translators: 1: 會更新的句數 2: 其中人工核可過的句數 */
            'override_text' => sprintf( __( '更新 %1$d 句，其中 %2$d 句是人工核可過的譯文。', 'ys-translatepress-addons' ), $total, $counts['reviewed'] ),
            /* translators: 1: 譯文相同的句數 2: 網站上沒有的句數 */
            'other_text'    => sprintf( __( '另外 %1$d 句的譯文已經相同，%2$d 句還沒在網站上出現過，不處理。', 'ys-translatepress-addons' ), $counts['same'], $counts['absent'] ),
        ];
    }

    /**
     * @param mixed $entry
     */
    private static function is_entry( $entry ): bool {
        return is_array( $entry )
            && is_string( $entry['original'] ?? null ) && '' !== $entry['original']
            && is_string( $entry['translated'] ?? null ) && '' !== $entry['translated'];
    }

    /**
     * 一批檔案裡的譯文與資料表比對，回傳要寫的列（編號 => 列），句數加進 $counts
     *
     * 資料表的定序把「…」與「...」、大小寫當成同一句，所以查出來之後再逐位元比對；gettext 的同一句可能屬於好幾個外掛，
     * 還要比對網域（檔案沒寫網域時，只有一個網域有這句才算）。
     *
     * @param list<array<string, mixed>> $entries
     * @param array<string, int>         $counts
     * @return array<int, array{id: int, translated: string, status: int}>
     */
    private function compare( array $entries, string $table, bool $gettext, bool $override, array &$counts ): array {
        global $wpdb;
        $originals    = array_values( array_unique( array_column( $entries, 'original' ) ) );
        $placeholders = implode( ', ', array_fill( 0, count( $originals ), '%s' ) );
        $columns      = 'id, original, translated, status' . ( $gettext ? ', domain' : '' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- 表名由語言碼組成並已確認存在，佔位符數量與值相同。
        $found = $wpdb->get_results( $wpdb->prepare( "SELECT {$columns} FROM `{$table}` WHERE original IN ( {$placeholders} )", $originals ) );
        $rows  = [];
        foreach ( is_array( $found ) ? $found : [] as $row ) {
            $rows[ (string) $row->original ][] = $row;
        }

        $write = [];
        foreach ( $entries as $entry ) {
            $matched = $rows[ $entry['original'] ] ?? [];
            if ( $gettext ) {
                $domain  = is_string( $entry['domain'] ?? null ) ? $entry['domain'] : '';
                $domains = array_unique( array_map( static fn( $row ) => (string) $row->domain, $matched ) );
                $matched = '' === $domain
                    ? ( 1 === count( $domains ) ? $matched : [] )
                    : array_filter( $matched, static fn( $row ) => (string) $row->domain === $domain );
            }
            if ( [] === $matched ) {
                $counts['absent']++;
                continue;
            }

            $is = [ 'fill' => false, 'replace' => false, 'reviewed' => false ];
            foreach ( $matched as $row ) {
                $empty = '' === (string) $row->translated || 0 === (int) $row->status;
                if ( ! $empty && (string) $row->translated === $entry['translated'] ) {
                    continue;
                }
                $is[ $empty ? 'fill' : 'replace' ] = true;
                $is['reviewed']                    = $is['reviewed'] || ( ! $empty && self::STATUS_HUMAN === (int) $row->status );
                if ( $empty || $override ) {
                    $write[ (int) $row->id ] = [
                        'id'         => (int) $row->id,
                        'translated' => $entry['translated'],
                        'status'     => (int) ( $entry['status'] ?? 0 ) ?: self::STATUS_HUMAN,
                    ];
                }
            }
            $counts[ $is['fill'] ? 'fill' : ( $is['replace'] ? 'replace' : 'same' ) ]++;
            $counts['reviewed'] += $is['reviewed'] ? 1 : 0;
        }
        return $write;
    }

    /**
     * 寫回譯文；用 TranslatePress 自己的方法，它的動態翻譯快取才會跟著更新
     *
     * @param array<int, array{id: int, translated: string, status: int}> $rows
     * @return int 寫了幾句
     */
    private function write( array $rows, string $table, string $target, bool $gettext ): int {
        global $wpdb;
        $query  = YSTPAddonsTP::component( 'query' );
        $writer = $gettext && is_object( $query ) && method_exists( $query, 'get_query_component' ) ? $query->get_query_component( 'gettext_insert_update' ) : $query;
        $method = $gettext ? 'update_gettext_strings' : 'update_strings';
        if ( is_object( $writer ) && method_exists( $writer, $method ) ) {
            $writer->$method( array_values( $rows ), $target, [ 'id', 'translated', 'status' ] );
            return '' === (string) $wpdb->last_error ? count( $rows ) : 0;
        }
        $done = 0;
        foreach ( $rows as $id => $row ) {
            $done += false !== $wpdb->update( $table, [ 'translated' => $row['translated'], 'status' => $row['status'] ], [ 'id' => $id ], [ '%s', '%d' ], [ '%d' ] ) ? 1 : 0;
        }
        return $done;
    }
}
