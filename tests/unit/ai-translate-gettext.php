<?php
/**
 * 單元測試：批次翻譯不處理有內建譯文的外掛的程式字串（YSTPAddonsTranslationService）
 *
 * 程式字串表有譯文時，TranslatePress 會讓 __() 在該語言的請求直接回傳譯文，寫進訂單備註的字就不是原文。
 * 有內建譯文的外掛由內建譯文顯示，不必、也不可以寫進程式字串表。
 *
 * 執行：php tests/unit/ai-translate-gettext.php
 *
 * @package YangSheep\TPAddons\Tests
 */

require __DIR__ . '/support/bootstrap.php';

use YangSheep\TPAddons\Modules\AiTranslate\YSTPAddonsTranslationService as Service;
use YangSheep\TPAddons\Support\YSTPAddonsBuiltinPacks as Packs;

define( 'YS_ECOMMERCE_VERSION', '3.0.6' );
function is_wp_error( $thing ) { return false; }

/** 資料表替身：只認得批次翻譯會用到的查詢，條件照 SQL 判斷 */
class YSTP_BatchDb {
    public string $prefix     = 'wp_';
    public string $last_error = '';
    /** @var array<string, array<int, array{original: string, translated: ?string, status: int, domain?: ?string}>> */
    public array $tables = [];
    public function get_blog_prefix() { return $this->prefix; }
    public function prepare( $sql, ...$values ) {
        $values = 1 === count( $values ) && is_array( $values[0] ) ? $values[0] : $values;
        return (string) preg_replace_callback( '/%[sd]/', static function ( $m ) use ( &$values ) {
            $value = array_shift( $values );
            return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
        }, $sql );
    }
    public function get_var( $sql ) {
        if ( 1 === preg_match( "/^SHOW TABLES LIKE '(\w+)'$/", $sql, $m ) ) {
            return isset( $this->tables[ $m[1] ] ) ? $m[1] : null;
        }
        if ( 1 === preg_match( '/^SELECT COUNT\(\*\) FROM `(\w+)` WHERE (.+)$/s', $sql, $m ) ) {
            return (string) count( $this->rows( $m[1], $m[2] ) );
        }
        throw new RuntimeException( '沒有預期的查詢：' . $sql );
    }
    public function get_results( $sql ) {
        if ( 1 !== preg_match( '/^SELECT id, original FROM `(\w+)` WHERE (.+) ORDER BY id ASC LIMIT (\d+)$/s', $sql, $m ) ) {
            throw new RuntimeException( '沒有預期的查詢：' . $sql );
        }
        $out = [];
        foreach ( array_slice( $this->rows( $m[1], $m[2] ), 0, (int) $m[3], true ) as $id => $row ) {
            $out[] = (object) [ 'id' => (string) $id, 'original' => $row['original'] ];
        }
        return $out;
    }
    public function update( $table, $data, $where, $format = null, $where_format = null ) {
        $this->tables[ $table ][ $where['id'] ] = array_merge( $this->tables[ $table ][ $where['id'] ], $data );
        return 1;
    }
    /** @return array<int, array<string, mixed>> */
    private function rows( string $table, string $where ): array {
        $done    = static fn( array $row ): bool => 0 !== $row['status'] && '' !== (string) $row['translated'];
        $domains = [];
        if ( 1 === preg_match( "/^(.+) AND \( domain IS NULL OR domain NOT IN \( ('[^']*'(?:, '[^']*')*) \) OR \( status <> 0 AND translated <> '' \) \)$/", trim( $where ), $m ) ) {
            $where   = $m[1];
            $domains = explode( "', '", trim( $m[2], "'" ) );
        }
        $match = [
            "original <> ''"                    => static fn( array $row ): bool => true,
            "status <> 0 AND translated <> ''"  => $done,
            "status = 0 AND original <> ''"     => static fn( array $row ): bool => 0 === $row['status'],
        ][ trim( $where ) ] ?? null;
        if ( null === $match ) {
            throw new RuntimeException( '沒有預期的條件：' . $where );
        }
        return array_filter( $this->tables[ $table ], static fn( $row ) => $match( $row ) && ( ! in_array( $row['domain'], $domains, true ) || $done( $row ) ) );
    }
}

$row    = static fn( string $original, ?string $translated = null, int $status = 0, ?string $domain = 'ys-cart' ) => compact( 'original', 'translated', 'status', 'domain' );
$tables = [
    'wp_trp_dictionary_zh_tw_en_us' => [ 1 => $row( '關於我們' ), 2 => $row( '首頁', 'Home', 2 ) ],
    'wp_trp_gettext_en_us'          => [
        1 => $row( '信用卡', '' ),
        2 => $row( '訂單已建立，等待付款' ),
        3 => $row( '免運費', 'Shipping is on us', 2 ),
        4 => $row( '閱讀全文', null, 0, 'some-theme' ),
        5 => $row( '超商代碼繳費', null, 0, 'ys-cart-extra' ),
        6 => $row( '沒有網域的字', null, 0, null ),
    ],
    'wp_trp_dictionary_zh_tw_ja'    => [],
    'wp_trp_gettext_ja'             => [ 1 => $row( '信用卡' ) ],
];

/** 一次後台請求 */
$request = static function ( array $settings = [] ) use ( $tables ): void {
    $GLOBALS['ystp_addon_settings'] = [ 'ai_provider' => 'mock' ];
    ystp_request( $settings['default-language'] ?? 'zh_TW', '/wp-admin/admin-ajax.php', $settings );
    Packs::reset();
    $GLOBALS['wpdb']         = new YSTP_BatchDb();
    $GLOBALS['wpdb']->tables = $tables;
    TRP_Translate_Press::$instance->components['languages'] = new class() {
        public function get_language_names( $codes, $type = '' ) { return array_combine( $codes, $codes ); }
    };
};
/** 一批一批翻到沒有進度為止，與後台的「開始全站翻譯」、排程相同 */
$run = static function (): array {
    $rounds = 0;
    do {
        $step = ( new Service() )->run_step( 2 );
    } while ( ++$rounds < 20 && empty( $step['error'] ) && $step['remaining'] > 0 && $step['translated'] > 0 );
    return $step;
};
$translated = static fn( string $table ): array => array_map( static fn( $r ) => (string) $r['translated'], $GLOBALS['wpdb']->tables[ $table ] );

echo "== 1. 有內建英文的外掛 ==\n";
$request();
$before = Service::stats()['en_US'];
$step   = $run();
same( '那個外掛的程式字串不翻：清掉的、還沒有譯文的都留白，店家自己填的不動；其他外掛與佈景主題照翻', $translated( 'wp_trp_gettext_en_us' ), [ 1 => '', 2 => '', 3 => 'Shipping is on us', 4 => '[EN] 閱讀全文', 5 => '[EN] 超商代碼繳費', 6 => '[EN] 沒有網域的字' ] );
same( '頁面上的字（一般字串）照翻', $translated( 'wp_trp_dictionary_zh_tw_en_us' ), [ 1 => '[EN] 關於我們', 2 => 'Home' ] );
same( '沒有內建譯文的語言照翻', $translated( 'wp_trp_gettext_ja' ), [ 1 => '[JA] 信用卡' ] );
same( '待翻譯的數字不含不翻的，全部翻完是 0', [ $before['pending'], $before['total'], $before['done'], $step['remaining'] ], [ 4, 6, 2, 0 ] );

echo "\n== 2. 其他外掛登記自己的內建譯文 ==\n";
$request();
add_filter( 'ys_tp_builtin_packs', static fn( $packs ) => $packs + [ 'ys-cart-extra' => [ 'active' => true, 'languages' => [ 'en' => [ '超商代碼繳費' => 'Pay by store code' ] ] ] ] );
$run();
same( '登記的外掛一樣不翻', $translated( 'wp_trp_gettext_en_us' ), [ 1 => '', 2 => '', 3 => 'Shipping is on us', 4 => '[EN] 閱讀全文', 5 => '', 6 => '[EN] 沒有網域的字' ] );

echo "\n== 3. 內建譯文沒有作用時：照舊全部翻 ==\n";
$all = [ 1 => '[EN] 信用卡', 2 => '[EN] 訂單已建立，等待付款', 3 => 'Shipping is on us', 4 => '[EN] 閱讀全文', 5 => '[EN] 超商代碼繳費', 6 => '[EN] 沒有網域的字' ];
$request();
add_filter( 'ys_tp_builtin_translations_enabled', '__return_false' );
$run();
same( '關掉內建譯文', $translated( 'wp_trp_gettext_en_us' ), $all );
$request();
add_filter( 'ys_tp_builtin_packs', static fn( $packs ) => array_map( static fn( $pack ) => [ 'active' => false ] + $pack, $packs ) );
$run();
same( '那個外掛沒有啟用', $translated( 'wp_trp_gettext_en_us' ), $all );
$request( [ 'default-language' => 'ja', 'publish-languages' => [ 'ja', 'en_US' ], 'translation-languages' => [ 'ja', 'en_US' ] ] );
$run();
same( '網站預設語言不是中文', $translated( 'wp_trp_gettext_en_us' ), $all );

ystp_finish();
