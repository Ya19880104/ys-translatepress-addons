<?php
/**
 * 單元測試：翻譯匯入（YSTPAddonsImportExport）
 *
 * 執行：php tests/unit/import.php
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Modules\ImportExport\YSTPAddonsImportExport as Import;

/**
 * 資料表替身：比對原文時與 utf8mb4_unicode_520_ci 相同，不分大小寫、忽略句尾空白、「…」與「...」當成同一句
 */
class YSTP_ImportDb {
    public string $prefix = 'wp_';
    /** @var array<string, array<int, array<string, mixed>>> */
    public array $tables = [];
    public array $queries = [];
    public string $last_error = '';
    private array $prepared = [];
    private static function fold( string $s ): string { return strtolower( rtrim( str_replace( '…', '...', $s ) ) ); }
    public function prepare( $sql, ...$values ) {
        $values = 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : $values;
        $this->prepared[ $sql ] = $values;
        return $sql;
    }
    public function esc_like( $s ) { return $s; }
    public function get_var( $sql ) {
        $this->queries[] = $sql;
        $name            = $this->prepared[ $sql ][0] ?? '';
        return isset( $this->tables[ $name ] ) ? $name : null;
    }
    public function get_results( $sql ) {
        $this->queries[] = $sql;
        if ( 1 !== preg_match( '/^SELECT ([a-z, ]+) FROM `(\w+)` WHERE original IN \( %s(?:, %s)* \)$/', $sql, $m ) ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        $wanted = array_map( [ self::class, 'fold' ], $this->prepared[ $sql ] );
        $out    = [];
        foreach ( $this->tables[ $m[2] ] as $id => $row ) {
            if ( in_array( self::fold( $row['original'] ), $wanted, true ) ) {
                $out[] = (object) array_intersect_key( [ 'id' => (string) $id ] + $row, array_flip( explode( ', ', $m[1] ) ) );
            }
        }
        return $out;
    }
    /** 0.18.5 以前逐句 UPDATE 的寫法 */
    public function query( $sql ) {
        $this->queries[] = $sql;
        if ( 1 !== preg_match( '/^UPDATE `(\w+)` SET translated = %s, status = %d WHERE original = %s$/', $sql, $m ) ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        [ $translated, $status, $original ] = $this->prepared[ $sql ];
        $count                              = 0;
        foreach ( $this->tables[ $m[1] ] as &$row ) {
            if ( self::fold( $row['original'] ) === self::fold( $original ) ) {
                $row = array_merge( $row, [ 'translated' => $translated, 'status' => (int) $status ] );
                $count++;
            }
        }
        return $count;
    }
}

/** TranslatePress 寫回譯文的元件：依編號更新，並記下快取世代 */
class YSTP_ImportQuery extends YSTP_Query {
    public int $generation = 0;
    public array $columns = [];
    public function update_strings( $rows, $language, $columns = [] ) {
        $this->write( 'wp_trp_dictionary_zh_tw_' . strtolower( $language ), $rows, $columns );
        $this->generation++;
        return true;
    }
    public function get_query_component( $name ) {
        $query = $this;
        return 'gettext_insert_update' === $name ? new class( $query ) {
            private $query;
            public function __construct( $query ) { $this->query = $query; }
            public function update_gettext_strings( $rows, $language, $columns = [] ) {
                $this->query->write( 'wp_trp_gettext_' . strtolower( $language ), $rows, $columns );
            }
        } : null;
    }
    public function write( string $table, array $rows, array $columns ): void {
        $this->columns[] = $columns;
        foreach ( $rows as $row ) {
            $GLOBALS['wpdb']->tables[ $table ][ $row['id'] ] = array_merge( $GLOBALS['wpdb']->tables[ $table ][ $row['id'] ], array_intersect_key( $row, array_flip( [ 'translated', 'status' ] ) ) );
        }
    }
}

$start   = [
    'wp_trp_dictionary_zh_tw_en_us' => [
        1 => [ 'original' => '購物車', 'translated' => 'My basket', 'status' => 2 ],
        2 => [ 'original' => '會員中心', 'translated' => '', 'status' => 0 ],
        3 => [ 'original' => '載入中…', 'translated' => 'Loading (ellipsis)', 'status' => 2 ],
        4 => [ 'original' => '載入中...', 'translated' => null, 'status' => 0 ],
        5 => [ 'original' => '運費', 'translated' => 'Freight', 'status' => 1 ],
        6 => [ 'original' => '結帳', 'translated' => 'Checkout', 'status' => 2 ],
    ],
    'wp_trp_gettext_en_us'          => [
        1 => [ 'original' => '搜尋', 'domain' => 'ys-cart', 'translated' => '', 'status' => 0 ],
        2 => [ 'original' => '搜尋', 'domain' => 'other-plugin', 'translated' => 'Find', 'status' => 2 ],
        3 => [ 'original' => '帳號', 'domain' => 'ys-cart', 'translated' => 'ID', 'status' => 2 ],
        4 => [ 'original' => '帳號', 'domain' => 'ys-cart-blocksy', 'translated' => null, 'status' => 0 ],
        5 => [ 'original' => '日期', 'domain' => 'ys-cart', 'translated' => null, 'status' => 0 ],
    ],
];
$file    = [ 'languages' => [
    'en_US' => [
        'dictionary' => [
            [ 'original' => '購物車', 'translated' => 'Cart', 'status' => 2 ],
            [ 'original' => '會員中心', 'translated' => 'My Account', 'status' => 2 ],
            [ 'original' => '載入中...', 'translated' => 'Loading...', 'status' => 2 ],
            [ 'original' => '運費', 'translated' => 'Shipping', 'status' => 2 ],
            [ 'original' => '結帳', 'translated' => 'Checkout', 'status' => 2 ],
            [ 'original' => '還沒出現過', 'translated' => 'Not seen yet', 'status' => 2 ],
            [ 'original' => '沒有譯文', 'translated' => '', 'status' => 0 ],
        ],
        'gettext'    => [
            [ 'original' => '搜尋', 'domain' => 'ys-cart', 'translated' => 'Search', 'status' => 2 ],
            [ 'original' => '帳號', 'domain' => 'ys-cart-blocksy', 'translated' => 'Account', 'status' => 2 ],
            [ 'original' => '帳號', 'translated' => 'No domain', 'status' => 2 ],
            [ 'original' => '日期', 'translated' => 'Date', 'status' => 2 ],
        ],
    ],
    'zh_TW' => [ 'dictionary' => [ [ 'original' => '購物車', 'translated' => 'X' ] ] ],
    'fr_FR' => [ 'dictionary' => [ [ 'original' => '購物車', 'translated' => 'Panier' ] ] ],
] ];
/** 匯入一次，回傳 [ 結果, 資料表, 寫回元件 ] */
$import  = static function ( array $data, bool $override, bool $dry = false ) use ( $start ): array {
    ystp_request( 'zh_TW', '/wp-admin/admin-ajax.php' );
    $query                                                = new YSTP_ImportQuery();
    TRP_Translate_Press::$instance->components['query']   = $query;
    $GLOBALS['wpdb']                                      = new YSTP_ImportDb();
    $GLOBALS['wpdb']->tables                              = $start;
    $module                                               = new Import();
    $result = method_exists( $module, 'run' )
        ? $module->run( $data, $override, $dry )
        : ( new ReflectionMethod( $module, 'apply_import' ) )->invoke( $module, $data );
    return [ $result, $GLOBALS['wpdb']->tables, $query ];
};
$text    = static fn( array $tables, string $table, int $id ) => $tables[ $table ][ $id ]['translated'];
$dict    = 'wp_trp_dictionary_zh_tw_en_us';
$gettext = 'wp_trp_gettext_en_us';

echo "== 1. 預設：保留現有譯文 ==\n";
[ $result, $tables, $query ] = $import( $file, false );
same( '人工核可過的、自動翻譯過的都不動', [ $text( $tables, $dict, 1 ), $text( $tables, $dict, 5 ) ], [ 'My basket', 'Freight' ] );
same( '還沒翻的補上', [ $text( $tables, $dict, 2 ), $tables[ $dict ][2]['status'] ], [ 'My Account', 2 ] );
same( '「載入中...」只寫到同樣寫法的那一列，不動「載入中…」', [ $text( $tables, $dict, 3 ), $text( $tables, $dict, 4 ) ], [ 'Loading (ellipsis)', 'Loading...' ] );
same( 'Gettext 依網域寫：別的外掛的同一句不動', [ $text( $tables, $gettext, 1 ), $text( $tables, $gettext, 2 ) ], [ 'Search', 'Find' ] );
same( 'Gettext 同一句在兩個網域：只寫檔案指定的那個', [ $text( $tables, $gettext, 3 ), $text( $tables, $gettext, 4 ) ], [ 'ID', 'Account' ] );
same( '檔案沒寫網域：只有一個網域有這句時才寫', $text( $tables, $gettext, 5 ), 'Date' );
same( '筆數', array_intersect_key( $result, array_flip( [ 'updated', 'fill', 'replace', 'reviewed', 'same', 'absent' ] ) ), [ 'updated' => 5, 'fill' => 5, 'replace' => 2, 'reviewed' => 1, 'same' => 1, 'absent' => 2 ] );
same( '經過 TranslatePress 的寫入方法（會更新它的動態翻譯快取），一次寫一批、只寫譯文與狀態', [ $query->generation, array_unique( $query->columns, SORT_REGULAR ) ], [ 1, [ [ 'id', 'translated', 'status' ] ] ] );

echo "\n== 2. 用檔案裡的譯文覆蓋 ==\n";
[ $result, $tables, $query ] = $import( $file, true );
same( '不同的都換掉', [ $text( $tables, $dict, 1 ), $text( $tables, $dict, 2 ), $text( $tables, $dict, 5 ) ], [ 'Cart', 'My Account', 'Shipping' ] );
same( '寫法只差省略號的那一列還是不動；別的網域也不動', [ $text( $tables, $dict, 3 ), $text( $tables, $gettext, 2 ), $text( $tables, $gettext, 3 ) ], [ 'Loading (ellipsis)', 'Find', 'ID' ] );
same( '更新句數', $result['updated'] ?? null, 7 );

echo "\n== 3. 先算再匯入 ==\n";
foreach ( [ false, true ] as $override ) {
    [ $result, $tables, $query ] = $import( $file, $override, true );
    same( '試算不寫資料庫' . ( $override ? '（覆蓋）' : '（保留）' ), [ $tables, $query->columns, $result['updated'] ?? null ], [ $start, [], 0 ] );
}
same( '試算的說明寫出各影響幾句', [ $result['keep_text'] ?? '', $result['override_text'] ?? '' ], [ '補上還沒翻的 5 句，已經有譯文的 2 句不動。', '更新 7 句，其中 1 句是人工核可過的譯文。' ] );

echo "\n== 4. 沒有 TranslatePress 的寫入元件、資料表不存在 ==\n";
[ $result, $tables ] = $import( [ 'languages' => [ 'ja' => [ 'dictionary' => [ [ 'original' => '購物車', 'translated' => 'カート' ] ] ] ] ], true );
same( '沒有這個語言的資料表：不寫、不出錯', [ $result['updated'] ?? null, $tables ], [ 0, $start ] );
[ $result ] = $import( [ 'languages' => [ 'en_US' => [ 'dictionary' => [ 'not an entry', [ 'original' => [ 'x' ], 'translated' => 'x' ], [ 'original' => '會員中心', 'translated' => 'A', 'status' => 0 ] ], 'gettext' => 'nope' ] ] ], false );
same( '格式不對的列略過', $result['updated'] ?? null, 1 );
same( '有譯文但狀態寫「未翻譯」的：照人工核可存，才會顯示', $GLOBALS['wpdb']->tables[ $dict ][2], [ 'original' => '會員中心', 'translated' => 'A', 'status' => 2 ] );

ystp_finish();
