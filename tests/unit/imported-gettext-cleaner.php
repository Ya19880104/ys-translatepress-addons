<?php
/**
 * 單元測試：清掉匯入的程式字串英文（YSTPAddonsImportedGettextCleaner）
 *
 * 英文頁結帳時 __() 拿到的字會寫進訂單備註，所以用真正的 TranslatePress 程式確認清掉前後 __() 的結果。
 *
 * 執行：php tests/unit/imported-gettext-cleaner.php --tp=<translatepress-multilingual 目錄>
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks as Packs;
use YangSheep\TPAddons\Support\YSTPAddonsBuiltinTranslation as Builtin;
use YangSheep\TPAddons\Support\YSTPAddonsImportedGettextCleaner as Cleaner;

define( 'YS_ECOMMERCE_VERSION', '3.0.6' );

if ( ! class_exists( Cleaner::class ) ) {
    t( 'YSTPAddonsImportedGettextCleaner 存在', false );
    ystp_finish();
}

/** 資料表替身：原文比對不分大小寫、「…」與「...」當成同一句，與 utf8mb4_unicode_520_ci 相同 */
class YSTP_GettextDb {
    public string $prefix     = 'wp_';
    public string $last_error = '';
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [];
    public int $reads    = 0;
    private array $prepared = [];
    private static function fold( string $s ): string { return strtolower( rtrim( str_replace( '…', '...', $s ) ) ); }
    public function get_blog_prefix() { return $this->prefix; }
    public function prepare( $sql, ...$values ) {
        $this->prepared[ $sql ] = 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : $values;
        return $sql;
    }
    public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
    public function get_col( $sql ) {
        if ( 'SHOW TABLES LIKE %s' !== $sql ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        return array_values( preg_grep( '/^' . str_replace( [ '%', '\_' ], [ '.*', '_' ], $this->prepared[ $sql ][0] ) . '$/', array_keys( $this->tables ) ) );
    }
    public function get_var( $sql ) {
        if ( 1 !== preg_match( '/^SELECT MAX\( id \) FROM `(\w+)`$/', $sql, $m ) ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        return [] === $this->tables[ $m[1] ] ? null : (string) max( array_keys( $this->tables[ $m[1] ] ) );
    }
    public function get_results( $sql ) {
        $this->reads++;
        $values = $this->prepared[ $sql ] ?? [];
        if ( 1 === preg_match( "/^SELECT id, original, translated FROM `(\w+)` WHERE id > %d AND translated <> '' AND status IN \( 1, 2 \) ORDER BY id ASC LIMIT %d$/", $sql, $m ) ) {
            $match = static fn( $id, $row ) => $id > $values[0];
            $limit = $values[1];
        } elseif ( 1 === preg_match( "/^SELECT id, original, translated FROM `(\w+)` WHERE original IN \( %s(?:, %s)* \) AND translated <> '' AND status IN \( 1, 2 \)$/", $sql, $m ) ) {
            $wanted = array_map( [ self::class, 'fold' ], $values );
            $match  = static fn( $id, $row ) => in_array( self::fold( $row['original'] ), $wanted, true );
            $limit  = PHP_INT_MAX;
        } else {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        $out = [];
        foreach ( $this->tables[ $m[1] ] as $id => $row ) {
            if ( count( $out ) < $limit && '' !== (string) $row['translated'] && in_array( $row['status'], [ 1, 2 ], true ) && $match( $id, $row ) ) {
                $out[] = (object) [ 'id' => (string) $id, 'original' => $row['original'], 'translated' => $row['translated'] ];
            }
        }
        return $out;
    }
}

/** TranslatePress 讀寫程式字串的元件；讀出來的欄位與 TRP_Query::get_all_gettext_strings() 相同 */
class YSTP_GettextQuery extends YSTP_Query {
    /** @var list<array<string, mixed>> */
    public array $written = [];
    /** @var list<string> */
    public array $columns = [];
    public function get_all_gettext_strings( $language, $from = null, $size = null ) {
        $out = [];
        foreach ( $GLOBALS['wpdb']->tables[ 'wp_trp_gettext_' . strtolower( $language ) ] ?? [] as $id => $row ) {
            $out[] = [ 'id' => (string) $id, 'tt_original' => null, 'translated' => $row['translated'], 'tt_domain' => $row['domain'], 'plural_form' => (string) $row['plural'], 'tt_original_id' => (string) $id, 'original' => $row['original'], 'domain' => $row['domain'], 'context' => null ];
        }
        return $out;
    }
    public function get_runtime_gettext_strings( $language ) {
        return array_values( array_filter( $this->get_all_gettext_strings( $language ), static function ( $row ) use ( $language ) {
            return '' !== (string) $row['translated'] && in_array( $GLOBALS['wpdb']->tables[ 'wp_trp_gettext_' . strtolower( $language ) ][ $row['id'] ]['status'], [ 1, 2 ], true );
        } ) );
    }
    public function get_query_component( $name ) {
        $query = $this;
        return 'gettext_insert_update' === $name ? new class( $query ) {
            private $query;
            public function __construct( $query ) { $this->query = $query; }
            public function insert_gettext_strings( $rows, $language ) { return ''; }
            public function update_gettext_strings( $rows, $language, $columns = [] ) {
                $this->query->columns = $columns;
                foreach ( $rows as $row ) {
                    $this->query->written[] = [ $language, $row['id'] ];
                    $table                  = 'wp_trp_gettext_' . strtolower( $language );
                    $GLOBALS['wpdb']->tables[ $table ][ $row['id'] ] = array_merge( $GLOBALS['wpdb']->tables[ $table ][ $row['id'] ], array_intersect_key( $row, array_flip( [ 'translated', 'status' ] ) ) );
                }
                return true;
            }
        } : null;
    }
}

$row  = static fn( string $original, ?string $translated, int $status = 2, string $domain = 'ys-cart', int $plural = 0 ) => compact( 'original', 'translated', 'status', 'domain', 'plural' );
$rows = [
    1  => $row( '信用卡', 'Credit card' ),
    2  => $row( '訂單備註', 'Order notes' ),
    3  => $row( '處理中…', 'Processing…' ),
    4  => $row( '處理中...', 'Processing…' ),
    5  => $row( '訂單完成', 'Completed' ),
    6  => $row( '免運費', 'We pay the shipping' ),
    7  => $row( '共 %d 件', '%d items', 2, 'ys-cart', 0 ),
    8  => $row( '共 %d 件', '%d items', 2, 'ys-cart', 1 ),
    9  => $row( '共 %d 件', '%d pcs', 2, 'ys-cart', 1 ),
    10 => $row( '信用卡', 'Credit card', 2, 'ys-pay' ),
    11 => $row( '下一頁', 'Next', 4 ),
    12 => $row( '上一頁', null, 0 ),
    13 => $row( '信用卡 ', 'Credit card' ),
    14 => $row( '店家自己的外掛字', 'Own plugin text' ),
];
$listed = [ '信用卡', '訂單備註', '處理中…', '處理中...', '訂單完成', '共 %d 件' ];

/** 一次請求：語言、資料表、寫回元件 */
$request = static function ( string $lang, ?array $table = null, array $settings = [], array $boot = [] ) use ( $rows ): YSTP_GettextQuery {
    ystp_request( $lang, 'zh_TW' === $lang ? '/wp-admin/admin-ajax.php' : '/en/checkout/', $settings, $boot );
    Packs::reset();
    if ( null !== $table ) {
        $GLOBALS['wpdb']         = new YSTP_GettextDb();
        $GLOBALS['wpdb']->tables = $table;
    }
    TRP_Translate_Press::$instance->components['languages'] = new class() {
        public function get_iso_codes( $codes ) { return array_combine( $codes, array_map( static fn( $c ) => substr( $c, 0, 2 ), $codes ) ); }
        public function get_language_names( $codes, $type = '' ) { return array_combine( $codes, array_map( static fn( $c ) => [ 'zh_TW' => '繁體中文', 'en_US' => 'English', 'ja' => '日本語' ][ $c ], $codes ) ); }
    };
    return TRP_Translate_Press::$instance->components['query'] = new YSTP_GettextQuery();
};
$start = [ 'wp_trp_gettext_en_us' => $rows, 'wp_trp_gettext_ja' => [ 1 => $row( '信用卡', 'Credit card' ) ], 'wp_trp_dictionary_zh_tw_en_us' => [ 1 => $row( '信用卡', 'Credit card' ) ] ];
$scan  = static function (): array {
    $items  = [];
    $cursor = '';
    do {
        $step   = ( new Cleaner() )->scan( $cursor );
        $items  = array_merge( $items, $step['items'] );
        $cursor = $step['cursor'];
    } while ( '' !== $cursor );
    return $items;
};

echo "== 1. 列出 ==\n";
$query = $request( 'zh_TW', $start );
$items = $scan();
same( '列出原文與譯文都和匯入檔相同的；改過的、別句話、語言檔來的、還沒翻的、句尾多空白的不列；單複數兩列算一筆', array_column( $items, 'text' ), $listed );
same( '每一筆有原文、譯文、原因', $items[0] ?? null, [ 'text' => '信用卡', 'translations' => [ [ 'language' => 'English', 'text' => 'Credit card' ] ], 'reason' => '原文與譯文都和匯入檔相同', 'checked' => true ] );
same( '只列出，不寫資料', [ $query->written, $GLOBALS['wpdb']->tables ], [ [], $start ] );

echo "\n== 2. 清掉 ==\n";
$removed = ( new Cleaner() )->remove( [ '信用卡', '處理中…', '共 %d 件', '免運費', '店家自己的外掛字' ] );
$table   = $GLOBALS['wpdb']->tables['wp_trp_gettext_en_us'];
same( '清掉勾選的句數；沒有列出的句子（店家改過的）就算送來也不清', $removed, 3 );
same( '譯文清空、改回未翻譯，列留著', [ $table[1], $table[3], $table[7], $table[8], $table[10] ], array_map( static fn( $id ) => array_merge( $rows[ $id ], [ 'translated' => '', 'status' => 0 ] ), [ 1, 3, 7, 8, 10 ] ) );
same( '沒勾選的、店家改過的、相近的句子都不動', array_intersect_key( $table, array_flip( [ 2, 4, 5, 6, 9, 11, 12, 13, 14 ] ) ), array_intersect_key( $rows, array_flip( [ 2, 4, 5, 6, 9, 11, 12, 13, 14 ] ) ) );
same( '其他語言與一般字串表不動', [ $GLOBALS['wpdb']->tables['wp_trp_gettext_ja'], $GLOBALS['wpdb']->tables['wp_trp_dictionary_zh_tw_en_us'] ], [ $start['wp_trp_gettext_ja'], $start['wp_trp_dictionary_zh_tw_en_us'] ] );
same( '用 TranslatePress 的寫入方法，只寫譯文與狀態', [ array_unique( array_column( $query->written, 0 ) ), $query->columns ], [ [ 'en_US' ], [ 'id', 'translated', 'status' ] ] );
same( '再列一次：剩下沒清的', array_column( $scan(), 'text' ), [ '訂單備註', '處理中...', '訂單完成' ] );

echo "\n== 3. 用不到的時候 ==\n";
$request( 'zh_TW', [ 'wp_options' => [] ] );
same( '沒有程式字串表', [ $scan(), ( new Cleaner() )->remove( [ '信用卡' ] ) ], [ [], 0 ] );
$request( 'zh_TW', $start, [ 'publish-languages' => [ 'zh_TW', 'ja' ], 'translation-languages' => [ 'zh_TW', 'ja' ] ] );
same( '網站沒有英文', [ $scan(), ( new Cleaner() )->remove( [ '信用卡' ] ) ], [ [], 0 ] );
$request( 'zh_TW', $start );
add_filter( 'ys_tp_builtin_translations_enabled', '__return_false' );
same( '關掉內建譯文（清掉就沒有英文了）：不列、不清', [ $scan(), ( new Cleaner() )->remove( [ '信用卡' ] ) ], [ [], 0 ] );

echo "\n== 4. 分批 ==\n";
$many = [];
for ( $i = 1; $i <= 4500; $i++ ) {
    $many[ $i ] = 0 === $i % 1500 ? $row( [ '信用卡', '訂單備註', '訂單完成' ][ $i / 1500 - 1 ], [ 'Credit card', 'Order notes', 'Completed' ][ $i / 1500 - 1 ] ) : $row( "句子 {$i}", "Text {$i}" );
}
$request( 'zh_TW', [ 'wp_trp_gettext_en_us' => $many ] );
same( '大量程式字串分批讀，一筆不漏', [ array_column( $scan(), 'text' ), $GLOBALS['wpdb']->reads > 2 ], [ [ '信用卡', '訂單備註', '訂單完成' ], true ] );

echo "\n== 5. 清單檔 ==\n";
$hashes = include YS_TP_PLUGIN_DIR . 'languages/builtin/ys-cart-en-imported.php';
$pack   = Packs::for_language( 'en_US' );
t( '清單是 md5，沒有重複', is_array( $hashes ) && 1429 === count( array_unique( $hashes ) ) && [] === preg_grep( '/^[0-9a-f]{32}$/', $hashes, PREG_GREP_INVERT ) );
same( '清掉之後英文頁由內建譯文補上：列出的每一句內建都有', array_map( static fn( $text ) => null !== $pack && null !== $pack->literal( $text ), $listed ), array_fill( 0, count( $listed ), true ) );

if ( ! $GLOBALS['ystp_has_tp'] ) {
    echo "SKIP  沒有 TranslatePress 原始碼，略過第 6 節\n";
    ystp_finish();
}

echo "\n== 6. 英文頁結帳：寫進訂單備註的字 ==\n";
foreach ( [ 'class-plural-forms.php', 'class-process-gettext.php', 'class-gettext-manager.php' ] as $file ) {
    foreach ( [ '/includes/gettext/', '/includes/', '/includes/queries/' ] as $dir ) {
        if ( is_file( $GLOBALS['ystp_args']['tp'] . $dir . $file ) ) {
            require_once $GLOBALS['ystp_args']['tp'] . $dir . $file;
            break;
        }
    }
}
if ( ! class_exists( 'TRP_Woocommerce_Emails' ) ) {
    class TRP_Woocommerce_Emails {
        public static function is_translating_email() { return false; }
        public static function is_order_email() { return false; }
    }
}
if ( ! function_exists( 'wp_doing_cron' ) ) {
    function wp_doing_cron() { return false; }
}
/** 英文頁的一次請求：TranslatePress 載入程式字串譯文、掛上濾器，回傳這個請求裡的 __() */
$checkout = static function () use ( $request ): callable {
    $request( 'en_US', null, [], [ Builtin::class ] );
    $GLOBALS['ystp_options']['WPLANG'] = 'en_US';
    $GLOBALS['ystp_options']['trp_db_stored_data'] = [ 'gettext_plural_forms_header' => array_fill_keys( [ 'zh_TW', 'en_US', 'ja' ], 'nplurals=2; plural=n != 1;' ) ];
    unset( $GLOBALS['trp_translated_gettext_texts'], $GLOBALS['trp_all_gettext_texts'], $GLOBALS['tp_last_gettext_processed'], $GLOBALS['tp_gettext_is_ajax_on_frontend'] );
    $GLOBALS['trp_output_buffer_started'] = false;
    $manager                              = new TRP_Gettext_Manager( $GLOBALS['ystp_options']['trp_settings'] );
    $components                           = &TRP_Translate_Press::$instance->components;
    $components['gettext_manager']        = $manager;
    $components['machine_translator']     = new class() {
        public function is_available( $languages = [] ) { return false; }
        public function get_lock_skipped_strings() { return []; }
    };
    $manager->create_gettext_translated_global();
    do_action( 'init' );
    $process = $manager->get_gettext_component( 'process_gettext' );
    return static fn( string $text ): string => trim( TRP_Gettext_Manager::strip_gettext_tags( $process->process_gettext_strings( $text, $text, 'ys-cart' ) ) );
};
$sentences = [ '信用卡', '訂單備註', '處理中…', '處理中...', '訂單完成', '共 %d 件' ];
$note      = static fn( callable $gettext ): array => array_map( $gettext, $sentences );

$request( 'zh_TW', $start );
same( '清掉之前：匯入的英文會寫進備註（要解決的問題）', $note( $checkout() ), [ 'Credit card', 'Order notes', 'Processing…', 'Processing…', 'Completed', '%d items' ] );
$request( 'zh_TW' );
( new Cleaner() )->remove( array_column( $scan(), 'text' ) );
$gettext = $checkout();
same( '清掉之後：寫進備註的字是中文', $note( $gettext ), $sentences );
same( '店家改過的譯文照舊使用', $gettext( '免運費' ), 'We pay the shipping' );
$GLOBALS['ystp_options']['WPLANG'] = 'zh_TW';
$page = TRP_Translate_Press::$instance->get_component( 'translation_render' )->translate_page( '<html><body><p>' . ystp_gt( '信用卡', 1 ) . '</p><p>' . ystp_gt( '共 3 件', 7 ) . '</p></body></html>' );
same( '英文頁顯示的還是英文（內建譯文）', [ false !== strpos( $page, 'Credit card' ), false !== strpos( $page, '3 items' ), 1 === preg_match( '/信用卡|共 3 件/u', $page ) ], [ true, true, false ] );

ystp_finish();
